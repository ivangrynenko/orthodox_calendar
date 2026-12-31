<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Service;

use GuzzleHttp\Exception\RequestException;
use Psr\Http\Message\ResponseInterface;

/**
 * Isolates the saint IDs that make a batched API request fail.
 *
 * The calendar API accepts up to ten saint IDs per call. A single unhealthy ID
 * makes the whole request fail, which would otherwise discard the payloads of
 * every healthy saint in the same batch.
 */
trait CalendarBatchIsolationTrait {

  /**
   * Upstream statuses that an individual saint ID can be responsible for.
   *
   * Splitting a batch only helps when one of the requested IDs caused the
   * failure. Transport errors, authentication rejections, rate limits and
   * gateway errors fail identically for every subset, so they are answered by
   * giving up rather than by issuing the whole retry tree.
   */
  private const ID_SPECIFIC_FAILURE_STATUSES = [400, 404, 422, 500];

  /**
   * Performs one saint-keyed API request.
   *
   * @param string $url
   *   Fully built request URL.
   * @param string $context
   *   Logical request context used for logging.
   *
   * @return array<string, mixed>
   *   Request outcome with the keys "map" (NULL when the request failed),
   *   "status", "cf_ray", "url", "context" and "exception".
   */
  private function requestSaintMap(string $url, string $context): array {
    try {
      $response = $this->httpClient->request('GET', $url, [
        'verify' => TRUE,
        'timeout' => 10,
        'headers' => $this->buildApiRequestHeaders($this->getApiBaseUrl()),
      ]);

      $payload = json_decode($response->getBody()->getContents(), TRUE);
      $items = is_array($payload) && is_array($payload['data'] ?? NULL) ? $payload['data'] : [];

      return $this->buildRequestOutcome($url, $context, $this->mapSaintKeyedItems($items), $response);
    }
    catch (RequestException $e) {
      return $this->buildRequestOutcome($url, $context, NULL, $this->requestExceptionResponse($e), $e);
    }
    catch (\Exception $e) {
      return $this->buildRequestOutcome($url, $context, NULL, NULL, $e);
    }
  }

  /**
   * Builds the outcome array shared by successful and failed requests.
   *
   * @param string $url
   *   Fully built request URL.
   * @param string $context
   *   Logical request context used for logging.
   * @param array<string, array<string, mixed>>|null $map
   *   Payloads keyed by saint ID, or NULL when the request failed.
   * @param \Psr\Http\Message\ResponseInterface|null $response
   *   Upstream response, when one was received.
   * @param \Exception|null $exception
   *   Thrown exception, when the request failed.
   *
   * @return array<string, mixed>
   *   Request outcome.
   */
  private function buildRequestOutcome(
    string $url,
    string $context,
    ?array $map,
    ?ResponseInterface $response,
    ?\Exception $exception = NULL,
  ): array {
    return [
      'map' => $map,
      'status' => $response instanceof ResponseInterface ? $response->getStatusCode() : NULL,
      'cf_ray' => $response instanceof ResponseInterface && $response->hasHeader('cf-ray')
        ? $response->getHeaderLine('cf-ray')
        : 'n/a',
      'url' => $url,
      'context' => $context,
      'exception' => $exception,
    ];
  }

  /**
   * Fetches one batch, isolating the IDs that make the upstream request fail.
   *
   * The batched happy path stays a single upstream call. When a multi-ID
   * request fails in a way an individual ID can cause, the batch is halved and
   * retried so healthy IDs survive; an ID that fails on its own terminates
   * isolation instead of being retried.
   *
   * @param callable $fetch
   *   Callable accepting the ID subset to request and returning the outcome
   *   produced by ::requestSaintMap().
   * @param array<int, string> $ids
   *   Normalized saint IDs for this batch.
   * @param array<string, array<string, mixed>> $failures
   *   Collects the IDs this batch could not resolve.
   *
   * @return array<string, array<string, mixed>>
   *   Payloads keyed by saint ID for every ID that resolved successfully.
   */
  private function fetchMapWithFailureIsolation(callable $fetch, array $ids, array &$failures): array {
    $ids = array_values($ids);
    if ($ids === []) {
      return [];
    }

    // Binary splitting needs at most 2n-1 requests for n IDs, and at most one
    // liveness probe is added on top. Passing that bound in as an explicit
    // budget keeps request growth deterministic.
    $state = [
      'budget' => 2 * count($ids),
      'alive' => FALSE,
    ];

    return $this->resolveSubset($fetch, $ids, $this->runRequest($fetch, $ids, $state), $failures, $state);
  }

  /**
   * Issues one upstream request and records what it proves about the endpoint.
   *
   * @param callable $fetch
   *   Callable accepting the ID subset to request.
   * @param array<int, string> $ids
   *   Normalized saint IDs to request.
   * @param array<string, mixed> $state
   *   Isolation state carrying the remaining budget and the liveness flag.
   *
   * @return array<string, mixed>|null
   *   Request outcome, or NULL when the request budget is exhausted.
   */
  private function runRequest(callable $fetch, array $ids, array &$state): ?array {
    if ($state['budget'] <= 0) {
      return NULL;
    }

    $state['budget']--;
    $outcome = $fetch(array_values($ids));
    if (is_array($outcome['map'] ?? NULL)) {
      $state['alive'] = TRUE;
    }

    return $outcome;
  }

  /**
   * Turns one subset's outcome into payloads, splitting the subset if useful.
   *
   * @param callable $fetch
   *   Callable accepting the ID subset to request.
   * @param array<int, string> $ids
   *   Normalized saint IDs this outcome belongs to.
   * @param array<string, mixed>|null $outcome
   *   Outcome of requesting those IDs, or NULL when the budget ran out.
   * @param array<string, array<string, mixed>> $failures
   *   Collects the IDs this subset could not resolve.
   * @param array<string, mixed> $state
   *   Isolation state carrying the remaining budget and the liveness flag.
   *
   * @return array<string, array<string, mixed>>
   *   Payloads keyed by saint ID for every ID that resolved successfully.
   *
   * @SuppressWarnings(PHPMD.CyclomaticComplexity)
   */
  private function resolveSubset(
    callable $fetch,
    array $ids,
    ?array $outcome,
    array &$failures,
    array &$state,
  ): array {
    if ($outcome === NULL) {
      $this->recordFailedIds($failures, $ids, NULL, 'n/a', FALSE);
      return [];
    }

    if (is_array($outcome['map'] ?? NULL)) {
      return $outcome['map'];
    }

    $status = $outcome['status'] ?? NULL;
    $cfRay = (string) ($outcome['cf_ray'] ?? 'n/a');

    // No subset can succeed when the endpoint itself is unavailable, so log
    // the failure once and stop. Splitting here would turn a single timeout
    // into a tree of them and multiply an upstream incident.
    if (!$this->isIdSpecificFailure($status)) {
      $this->logEndpointFailure($outcome);
      $this->recordFailedIds($failures, $ids, $status, $cfRay, FALSE);
      return [];
    }

    if (count($ids) === 1) {
      // A lone ID that still fails is the culprit; stop retrying it.
      $this->recordFailedIds($failures, $ids, $status, $cfRay, TRUE);
      return [];
    }

    $half = intdiv(count($ids), 2);
    $leftIds = array_slice($ids, 0, $half);
    $rightIds = array_slice($ids, $half);

    // Request both halves before descending into either. A status the API
    // returns for a bad ID is the same status it returns when the origin is
    // broken, so the only reliable evidence that splitting can help is a
    // request that actually succeeds.
    $leftOutcome = $this->runRequest($fetch, $leftIds, $state);
    $rightOutcome = $this->runRequest($fetch, $rightIds, $state);

    if (!$state['alive'] && !$this->probeEndpoint($fetch, $leftIds, $state)) {
      // Nothing has answered yet, so descending would replay one uniform
      // failure once per subset instead of narrowing anything down.
      $this->logEndpointFailure($outcome);
      $this->recordFailedIds($failures, $ids, $status, $cfRay, FALSE);
      return [];
    }

    $map = $this->resolveSubset($fetch, $leftIds, $leftOutcome, $failures, $state);
    return $map + $this->resolveSubset($fetch, $rightIds, $rightOutcome, $failures, $state);
  }

  /**
   * Tests whether the endpoint answers at all, using one single-ID request.
   *
   * This runs at most once per batch, when both halves failed and nothing has
   * succeeded yet. A single ID is the cheapest request that can distinguish a
   * broken origin from a batch that happens to hold a bad ID in each half. If
   * the probed ID is itself unhealthy the batch is abandoned, which is the
   * behaviour isolation replaced rather than a new failure mode.
   *
   * @param callable $fetch
   *   Callable accepting the ID subset to request.
   * @param array<int, string> $ids
   *   Subset to take the probed ID from.
   * @param array<string, mixed> $state
   *   Isolation state carrying the remaining budget and the liveness flag.
   *
   * @return bool
   *   TRUE when the endpoint is answering requests.
   */
  private function probeEndpoint(callable $fetch, array $ids, array &$state): bool {
    $probeId = reset($ids);
    if ($probeId === FALSE) {
      return $state['alive'];
    }

    $this->runRequest($fetch, [$probeId], $state);

    return $state['alive'];
  }

  /**
   * Determines whether one of the requested IDs can explain the failure.
   *
   * @param int|null $status
   *   Upstream status code, or NULL when no response was received.
   *
   * @return bool
   *   TRUE when splitting the batch can narrow the failure down.
   */
  private function isIdSpecificFailure(?int $status): bool {
    return $status !== NULL && in_array($status, self::ID_SPECIFIC_FAILURE_STATUSES, TRUE);
  }

  /**
   * Records the IDs a request could not resolve.
   *
   * @param array<string, array<string, mixed>> $failures
   *   Collected failures, keyed by saint ID.
   * @param array<int, string> $ids
   *   Saint IDs the request could not resolve.
   * @param int|null $status
   *   Upstream status code, or NULL when no response was received.
   * @param string $cfRay
   *   Cloudflare ray ID of the failing response.
   * @param bool $isolated
   *   TRUE when the ID was narrowed down to an individual failing request.
   */
  private function recordFailedIds(array &$failures, array $ids, ?int $status, string $cfRay, bool $isolated): void {
    foreach ($ids as $id) {
      $failures[$id] = [
        'status' => $status,
        'cf_ray' => $cfRay,
        'isolated' => $isolated,
      ];
    }
  }

  /**
   * Logs a failure that no subset of the batch could have avoided.
   *
   * @param array<string, mixed> $outcome
   *   Request outcome produced by ::requestSaintMap().
   */
  private function logEndpointFailure(array $outcome): void {
    $exception = $outcome['exception'] ?? NULL;
    $context = (string) ($outcome['context'] ?? '');
    $url = (string) ($outcome['url'] ?? '');

    if ($exception instanceof RequestException) {
      $this->logApiRequestException($context, $url, $exception);
      return;
    }

    if ($exception instanceof \Exception) {
      $this->logApiGeneralException($context, $url, $exception);
    }
  }

  /**
   * Logs the IDs dropped by failure isolation as one aggregated entry.
   *
   * Endpoint-wide failures are logged where they occur, so only the IDs that
   * isolation actually narrowed down are reported here. Only saint IDs and
   * upstream response metadata are logged; request headers, including the
   * bypass token, are never included.
   *
   * @param string $context
   *   Logical request context.
   * @param array<string, array<string, mixed>> $failures
   *   Collected failures, keyed by saint ID.
   */
  private function logIsolatedFailures(string $context, array $failures): void {
    $descriptions = [];
    foreach ($failures as $id => $failure) {
      if (($failure['isolated'] ?? FALSE) !== TRUE) {
        continue;
      }

      $status = $failure['status'] ?? NULL;
      $descriptions[] = sprintf(
        '%s (status: %s, cf-ray: %s)',
        $id,
        $status === NULL ? 'n/a' : (string) $status,
        (string) ($failure['cf_ray'] ?? 'n/a'),
      );
    }

    if ($descriptions === []) {
      return;
    }

    $this->logger->warning(
      '@context isolated @count failing saint id(s) and returned the remaining results: @ids',
      [
        '@context' => $context,
        '@count' => count($descriptions),
        '@ids' => implode(', ', $descriptions),
      ],
    );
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
  private function mapSaintKeyedItems(array $items): array {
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
