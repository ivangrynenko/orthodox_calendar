<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Service;

use GuzzleHttp\Exception\RequestException;

/**
 * Adds fault-isolating hymnography endpoint access to the calendar API service.
 */
trait CalendarHymnographyApiTrait {

  /**
   * Resolves one hymnography batch, isolating IDs the upstream cannot serve.
   *
   * The happy path is a single upstream request for the whole batch. Only when
   * that request fails with a status a single ID can be responsible for is the
   * batch bisected, so one broken saint ID can no longer suppress the
   * hymnography of every other saint in the batch. Transport failures and
   * global upstream statuses still degrade the whole batch in one request.
   *
   * @param array<int, string> $batchIds
   *   Normalized saint IDs belonging to one upstream batch.
   * @param string $lang
   *   Normalized language code.
   * @param array{budget: int, deadline: float|null, isolated: int, lock: bool|null, recorded: int} $passState
   *   Isolation state shared by every batch of the current lookup.
   *
   * @return array{map: array<string, array<string, mixed>>, isolated: array<string, string>, complete: bool}
   *   Resolved payloads keyed by saint ID, upstream statuses keyed by isolated
   *   saint ID, and whether every requested ID was resolved.
   */
  private function resolveHymnographyBatch(array $batchIds, string $lang, array &$passState): array {
    // The request budget is structural, so it is per batch: bisecting N IDs
    // visits at most 2N-1 nodes (N leaves plus N-1 internal nodes), and a node
    // is only visited when its parent request failed. It therefore bounds the
    // shape of one tree without ever truncating a legitimate pass. The
    // occurrence and elapsed breakers deliberately span the whole lookup.
    $passState['budget'] = max(1, 2 * count($batchIds) - 1);

    return $this->isolateHymnographyBatch($batchIds, $lang, $passState, TRUE);
  }

  /**
   * Creates the isolation state shared by every batch of one lookup.
   *
   * @param int $alreadyIsolated
   *   Saint IDs the ledger already holds for this lookup. They count towards
   *   the occurrence cap so it holds across the ledger's lifetime rather than
   *   resetting on every cache miss.
   *
   * @return array{budget: int, deadline: float|null, isolated: int, lock: bool|null, recorded: int}
   *   Fresh pass state. The budget is set per batch by
   *   resolveHymnographyBatch(); the breakers below span the whole lookup.
   */
  private function createHymnographyIsolationState(int $alreadyIsolated = 0): array {
    return [
      'budget' => 0,
      // Armed at the first failure rather than up front, so a large healthy
      // lookup — the sitemap generator sends a hundred IDs — is never cut
      // short just for taking a while.
      'deadline' => NULL,
      'isolated' => $alreadyIsolated,
      // NULL until this lookup first needs to classify an ID; TRUE or FALSE
      // once the per-language isolation lock has been contended for.
      'lock' => NULL,
      // Isolations already counted for this language, as read under the lock.
      'recorded' => 0,
    ];
  }

  /**
   * Recursively bisects a failing hymnography batch around the broken IDs.
   *
   * @param array<int, string> $batchIds
   *   Normalized saint IDs to request together.
   * @param string $lang
   *   Normalized language code.
   * @param array{budget: int, deadline: float|null, isolated: int, lock: bool|null, recorded: int} $passState
   *   Mutable state shared by the whole isolation pass: the remaining request
   *   budget, the wall-clock deadline, and how many IDs have been isolated.
   * @param bool $isRoot
   *   TRUE for the request every batch is entitled to make. It is exempt from
   *   the circuit breakers, so a healthy batch is never skipped because an
   *   earlier batch tripped them, and it is the only request that logs its own
   *   failure — bisection would otherwise multiply one failure in watchdog.
   *   The exemption covers making the request, not blaming an ID for it.
   *
   * @return array{map: array<string, array<string, mixed>>, isolated: array<string, string>, complete: bool}
   *   Resolved payloads, isolated IDs with upstream status, and completeness.
   */
  private function isolateHymnographyBatch(array $batchIds, string $lang, array &$passState, bool $isRoot): array {
    if ($batchIds === []) {
      return ['map' => [], 'isolated' => [], 'complete' => TRUE];
    }

    // The elapsed breaker is a hard latency cap, so once armed it applies to
    // every request including the one each batch is entitled to. Without this
    // a slow global failure would still cost one request timeout per batch.
    // Each request is also given only the time left in the window, or the cap
    // would be overshot by however long the last request in flight takes.
    $timeout = $this->hymnographyRequestTimeout($passState);
    if ($timeout === NULL) {
      return ['map' => [], 'isolated' => [], 'complete' => FALSE];
    }

    if (!$isRoot && !$this->hymnographyIsolationMayContinue($passState)) {
      return ['map' => [], 'isolated' => [], 'complete' => FALSE];
    }

    $passState['budget']--;
    $result = $this->requestHymnographyMap($batchIds, $lang, $isRoot, $timeout);
    if ($result['map'] !== NULL) {
      return ['map' => $result['map'], 'isolated' => [], 'complete' => TRUE];
    }

    $passState['deadline'] ??= $this->currentTime() + self::HYMNOGRAPHY_ISOLATION_TIME_LIMIT;

    return $this->isolateFailedHymnographyBatch($batchIds, $lang, $passState, $result);
  }

  /**
   * Resolves a failed hymnography batch after its isolation deadline is armed.
   *
   * @param array<int, string> $batchIds
   *   Normalized saint IDs to request together.
   * @param string $lang
   *   Normalized language code.
   * @param array{budget: int, deadline: float|null, isolated: int, lock: bool|null, recorded: int} $passState
   *   Mutable state shared by the whole isolation pass.
   * @param array{map: array<string, array<string, mixed>>|null, status: string, isolatable: bool} $result
   *   The failed upstream response outcome.
   *
   * @return array{map: array<string, array<string, mixed>>, isolated: array<string, string>, complete: bool}
   *   Resolved payloads, isolated IDs with upstream status, and completeness.
   */
  private function isolateFailedHymnographyBatch(array $batchIds, string $lang, array &$passState, array $result): array {
    // The upstream failed for a reason no single ID can be blamed for, so the
    // whole batch degrades at once. Bisecting here would re-run a connection
    // timeout up to 2N-1 times and pile load onto an already failing upstream.
    if (!$result['isolatable'] || $this->hymnographyBreakerIsOpen($passState)) {
      return ['map' => [], 'isolated' => [], 'complete' => FALSE];
    }

    // Classifying an ID — whether by bisecting towards it or by blaming this
    // request outright — has to be reserved before the fact, or concurrent
    // lookups each isolate their own ID before any sees the others' evidence.
    if (
      !$this->reserveHymnographyIsolation($passState, $lang)
      || $this->hymnographyBreakerIsOpen($passState)
    ) {
      return ['map' => [], 'isolated' => [], 'complete' => FALSE];
    }

    // A request already reduced to a single ID is terminal: the ID itself is
    // broken upstream, so retrying it would only loop.
    if (count($batchIds) === 1) {
      $passState['isolated']++;

      return [
        'map' => [],
        'isolated' => [(string) reset($batchIds) => $result['status']],
        'complete' => FALSE,
      ];
    }

    $half = intdiv(count($batchIds), 2);
    $lower = $this->isolateHymnographyBatch(array_slice($batchIds, 0, $half), $lang, $passState, FALSE);
    $upper = $this->isolateHymnographyBatch(array_slice($batchIds, $half), $lang, $passState, FALSE);

    return [
      'map' => $lower['map'] + $upper['map'],
      'isolated' => $lower['isolated'] + $upper['isolated'],
      'complete' => $lower['complete'] && $upper['complete'],
    ];
  }

  /**
   * Performs a single hymnography request and reports the upstream outcome.
   *
   * @param array<int, string> $normalizedIds
   *   Normalized saint IDs.
   * @param string $lang
   *   Normalized language code.
   * @param bool $logFailure
   *   TRUE to log upstream failures for this request.
   * @param float $timeout
   *   Seconds this request may take.
   *
   * @return array{map: array<string, array<string, mixed>>|null, status: string, isolatable: bool}
   *   Hymnography payloads keyed by saint ID (NULL on failure), the upstream
   *   status describing the failure, and whether the failure is specific
   *   enough to a saint ID to justify bisecting the batch.
   */
  private function requestHymnographyMap(array $normalizedIds, string $lang, bool $logFailure, float $timeout): array {
    $url = $this->buildHymnographyUrl($normalizedIds, $lang);

    try {
      $response = $this->httpClient->request('GET', $url, [
        'verify' => TRUE,
        'timeout' => $timeout,
        'headers' => $this->buildApiRequestHeaders($this->getApiBaseUrl()),
      ]);

      $payload = json_decode($response->getBody()->getContents(), TRUE);
      $items = is_array($payload['data'] ?? NULL) ? $payload['data'] : [];
      return [
        'map' => $this->mapHymnographyItems($items),
        'status' => '',
        'isolatable' => FALSE,
      ];
    }
    catch (RequestException $e) {
      if ($logFailure) {
        $this->logApiRequestException('Orthodox Calendar hymnography API', $url, $e);
      }
      $errorResponse = $this->requestExceptionResponse($e);

      // No response at all means a transport failure such as DNS, TLS or the
      // 10 second timeout: nothing about it points at an individual ID.
      if ($errorResponse === NULL) {
        return ['map' => NULL, 'status' => 'n/a', 'isolatable' => FALSE];
      }

      $status = $errorResponse->getStatusCode();

      return [
        'map' => NULL,
        'status' => (string) $status,
        'isolatable' => in_array($status, self::HYMNOGRAPHY_ISOLATABLE_STATUSES, TRUE),
      ];
    }
    catch (\Exception $e) {
      if ($logFailure) {
        $this->logApiGeneralException('Orthodox Calendar hymnography API', $url, $e);
      }

      return ['map' => NULL, 'status' => 'error', 'isolatable' => FALSE];
    }
  }

  /**
   * Determines whether an isolation pass may issue another request.
   *
   * @param array{budget: int, deadline: float|null, isolated: int, lock: bool|null, recorded: int} $passState
   *   Isolation pass state.
   *
   * @return bool
   *   TRUE while the pass is within its request, isolated-ID and time bounds.
   */
  private function hymnographyIsolationMayContinue(array $passState): bool {
    return $passState['budget'] >= 1 && !$this->hymnographyBreakerIsOpen($passState);
  }

  /**
   * Determines whether an invocation-wide isolation breaker has tripped.
   *
   * Separate from the per-batch request budget, which bounds the shape of one
   * bisection tree rather than saying anything about the upstream's health.
   * The isolated count is seeded from the ledger, so a lookup can start with
   * this breaker already open.
   *
   * @param array{budget: int, deadline: float|null, isolated: int, lock: bool|null, recorded: int} $passState
   *   Isolation pass state.
   *
   * @return bool
   *   TRUE once the lookup has isolated too many IDs or run too long.
   */
  private function hymnographyBreakerIsOpen(array $passState): bool {
    if ($passState['isolated'] >= self::HYMNOGRAPHY_MAX_ISOLATED_IDS) {
      return TRUE;
    }

    return $this->hymnographyDeadlinePassed($passState);
  }

  /**
   * Returns the time a request may take within the isolation deadline.
   *
   * Enforcing the elapsed breaker only between requests would let the last one
   * started inside the window run its full timeout past it, so the advertised
   * cap has to be handed to the request itself.
   *
   * @param array{budget: int, deadline: float|null, isolated: int, lock: bool|null, recorded: int} $passState
   *   Isolation pass state.
   *
   * @return float|null
   *   Seconds the request may take, or NULL when too little of the window is
   *   left to be worth another request.
   */
  private function hymnographyRequestTimeout(array $passState): ?float {
    if ($passState['deadline'] === NULL) {
      return self::HYMNOGRAPHY_REQUEST_TIMEOUT;
    }

    $remaining = $passState['deadline'] - $this->currentTime();
    if ($remaining < self::HYMNOGRAPHY_MIN_REQUEST_TIMEOUT) {
      return NULL;
    }

    return min(self::HYMNOGRAPHY_REQUEST_TIMEOUT, $remaining);
  }

  /**
   * Determines whether the elapsed breaker is armed and has expired.
   *
   * @param array{budget: int, deadline: float|null, isolated: int, lock: bool|null, recorded: int} $passState
   *   Isolation pass state.
   *
   * @return bool
   *   TRUE once the lookup has spent its failure-handling time budget.
   */
  private function hymnographyDeadlinePassed(array $passState): bool {
    return $passState['deadline'] !== NULL && $this->currentTime() >= $passState['deadline'];
  }

  /**
   * Returns the current Unix timestamp.
   *
   * Wrapped so tests can drive the isolation time limit without sleeping.
   *
   * @return float
   *   Seconds since the Unix epoch.
   */
  protected function currentTime(): float {
    return microtime(TRUE);
  }

  /**
   * Builds the cache ID recording one isolated saint ID.
   *
   * One entry per saint ID rather than a shared ledger: concurrent lookups
   * isolating different IDs would otherwise read the same value and the last
   * writer would discard the other's entries.
   *
   * @param string $isolatedId
   *   Isolated saint ID.
   * @param string $lang
   *   Normalized language code.
   */
  private function buildIsolatedHymnographyCacheId(string $isolatedId, string $lang): string {
    return sprintf('orthodox_calendar:hymnography_isolated:%s:%s', $lang, rawurlencode($isolatedId));
  }

  /**
   * Returns which of the requested saint IDs are currently isolated.
   *
   * @param array<string, string> $normalizedIds
   *   Normalized saint IDs being looked up.
   * @param string $lang
   *   Normalized language code.
   *
   * @return array{isolated: array<string, string>, fault_count: int}
   *   Upstream status keyed by isolated saint ID, limited to the requested
   *   set, and how many IDs have been isolated language-wide in the current
   *   window.
   */
  private function getHymnographyIsolationStatus(array $normalizedIds, string $lang): array {
    $cidsById = [];
    foreach ($normalizedIds as $normalizedId) {
      $cidsById[(string) $normalizedId] = $this->buildIsolatedHymnographyCacheId((string) $normalizedId, $lang);
    }

    if ($cidsById === []) {
      return ['isolated' => [], 'fault_count' => 0];
    }

    // One round trip regardless of how many IDs the caller passed, with the
    // language-wide fault count folded into the same lookup.
    $faultCid = $this->buildHymnographyFaultCacheId($lang);
    $lookupCids = array_values($cidsById);
    $lookupCids[] = $faultCid;
    $cached = $this->cache->getMultiple($lookupCids);

    $isolated = [];
    foreach ($cidsById as $isolatedId => $cid) {
      $entry = $cached[$cid] ?? NULL;
      if ($entry === NULL || !is_scalar($entry->data ?? NULL)) {
        continue;
      }
      $isolated[$isolatedId] = (string) $entry->data;
    }

    $faultEntry = $cached[$faultCid] ?? NULL;

    return [
      'isolated' => $isolated,
      'fault_count' => $faultEntry === NULL ? 0 : (int) $faultEntry->data,
    ];
  }

  /**
   * Builds the cache ID counting language-wide isolations.
   *
   * Read and written only under the isolation lock, so the plain
   * read-modify-write below cannot lose an update.
   *
   * @param string $lang
   *   Normalized language code.
   */
  private function buildHymnographyFaultCacheId(string $lang): string {
    return sprintf('orthodox_calendar:hymnography_fault:%s', $lang);
  }

  /**
   * Names the lock serializing isolation passes for one language.
   *
   * @param string $lang
   *   Normalized language code.
   */
  private function buildHymnographyIsolationLockName(string $lang): string {
    return sprintf('orthodox_calendar:hymnography_isolation:%s', $lang);
  }

  /**
   * Reserves the right to classify saint IDs for this lookup.
   *
   * Concurrency-safe evidence writes are not enough on their own: lookups that
   * all read before any of them writes would each still isolate and ledger
   * their own ID. The reservation has to happen before an ID is classified,
   * not after, so isolation is serialized per language and the count is
   * re-read once the lock is held — another pass may have isolated IDs between
   * this lookup's cache read and now.
   *
   * Taken lazily, so a healthy lookup never touches the lock at all.
   *
   * @param array{budget: int, deadline: float|null, isolated: int, lock: bool|null, recorded: int} $passState
   *   Isolation pass state.
   * @param string $lang
   *   Normalized language code.
   *
   * @return bool
   *   TRUE when this lookup may classify saint IDs.
   */
  private function reserveHymnographyIsolation(array &$passState, string $lang): bool {
    if ($passState['lock'] === NULL) {
      $passState['lock'] = $this->lock->acquire(
        $this->buildHymnographyIsolationLockName($lang),
        self::HYMNOGRAPHY_ISOLATION_LOCK_TIMEOUT
      );

      if ($passState['lock']) {
        $recorded = $this->cache->get($this->buildHymnographyFaultCacheId($lang));
        $passState['recorded'] = $recorded === FALSE ? 0 : (int) $recorded->data;
        $passState['isolated'] = max($passState['isolated'], $passState['recorded']);
      }
    }

    return $passState['lock'];
  }

  /**
   * Releases the isolation lock if this lookup holds it.
   *
   * @param array{budget: int, deadline: float|null, isolated: int, lock: bool|null, recorded: int} $passState
   *   Isolation pass state.
   * @param string $lang
   *   Normalized language code.
   */
  private function releaseHymnographyIsolation(array $passState, string $lang): void {
    if ($passState['lock'] === TRUE) {
      $this->lock->release($this->buildHymnographyIsolationLockName($lang));
    }
  }

  /**
   * Records isolated saint IDs so the next cache miss can skip them.
   *
   * Entries lapse after a few minutes, so an upstream fix is picked up without
   * anyone having to clear caches.
   *
   * @param array<string, string> $isolatedIds
   *   Upstream status keyed by isolated saint ID.
   * @param int $recordedCount
   *   Isolations already counted for this language, as read under the lock.
   * @param string $lang
   *   Normalized language code.
   */
  private function rememberIsolatedHymnographyIds(array $isolatedIds, int $recordedCount, string $lang): void {
    if ($isolatedIds === []) {
      return;
    }

    // Each ID is written independently, so two lookups isolating different IDs
    // cannot clobber one another, and the backend handles expiry.
    $expire = (int) ceil($this->currentTime()) + self::HYMNOGRAPHY_ISOLATION_TTL;
    $items = [];
    foreach ($isolatedIds as $isolatedId => $status) {
      $cid = $this->buildIsolatedHymnographyCacheId((string) $isolatedId, $lang);
      $items[$cid] = [
        'data' => $status,
        'expire' => $expire,
        'tags' => [self::CACHE_TAG, $cid],
      ];

    }

    // Language-wide evidence, so the cap also constrains lookups over other
    // IDs. Written here — and only here — so it records exactly what this
    // lookup isolated itself, meaning a lookup that starts with the breaker
    // already open cannot renew the window and keep bisection switched off
    // indefinitely. Only the isolation lock holder reaches this, so the count
    // read at reservation time is still current.
    $faultCid = $this->buildHymnographyFaultCacheId($lang);
    $items[$faultCid] = [
      'data' => $recordedCount + count($isolatedIds),
      'expire' => $expire,
      'tags' => [self::CACHE_TAG, $faultCid],
    ];

    $this->cache->setMultiple($items);
  }

  /**
   * Logs saint IDs that were isolated out of hymnography batches.
   *
   * Only the saint IDs and the upstream status are recorded; request URLs and
   * headers (which carry the optional bypass token) are never logged here.
   *
   * @param array<string, string> $isolatedIds
   *   Upstream status keyed by isolated saint ID.
   * @param string $lang
   *   Normalized language code.
   * @param int $resolvedCount
   *   Saint IDs the lookup returned payloads for.
   * @param int $requestedCount
   *   Saint IDs the lookup asked the upstream about.
   */
  private function logIsolatedHymnographyIds(array $isolatedIds, string $lang, int $resolvedCount, int $requestedCount): void {
    if ($isolatedIds === []) {
      return;
    }

    $summary = [];
    foreach ($isolatedIds as $isolatedId => $status) {
      $summary[] = sprintf('%s (status: %s)', $isolatedId, $status === '' ? 'n/a' : $status);
    }

    // Report what was actually resolved rather than claiming the rest of the
    // batch was fine: a circuit breaker can abandon whole branches without
    // ever requesting them, and outage diagnosis depends on knowing that.
    $this->logger->warning(
      'Orthodox Calendar hymnography API isolated @count failing saint ID(s) for lang @lang: @ids. @resolved of @requested requested saint ID(s) were resolved.',
      [
        '@count' => count($isolatedIds),
        '@lang' => $lang,
        '@ids' => implode(', ', $summary),
        '@resolved' => $resolvedCount,
        '@requested' => $requestedCount,
      ],
    );
  }

  /**
   * Builds the hymnography API URL.
   *
   * @param array<int, string> $normalizedIds
   *   Normalized saint IDs.
   * @param string $lang
   *   Normalized language code.
   */
  private function buildHymnographyUrl(array $normalizedIds, string $lang): string {
    $query = $this->buildHymnographyQuery($normalizedIds, $lang);
    return sprintf('%s/api/v1/hymnography?%s', $this->getApiBaseUrl(), $query);
  }

  /**
   * Maps API hymnography items by normalized saint ID.
   *
   * @param array<int|string, mixed> $items
   *   Raw hymnography items.
   *
   * @return array<string, array<string, mixed>>
   *   Hymnography map by saint ID.
   */
  private function mapHymnographyItems(array $items): array {
    $map = [];
    foreach ($items as $item) {
      if (!is_array($item)) {
        continue;
      }
      $itemId = trim((string) ($item['id'] ?? ''));
      if ($itemId === '') {
        continue;
      }
      $item['id'] = $itemId;
      $map[$itemId] = $item;
    }

    return $map;
  }

}
