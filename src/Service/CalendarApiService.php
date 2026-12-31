<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Service;

use Psr\Http\Message\ResponseInterface;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\State\StateInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\RequestException;
use Psr\Log\LoggerInterface;

/**
 * Provides cached access to the Orthodox Calendar API.
 *
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity)
 */
class CalendarApiService {

  use CalendarBatchIsolationTrait;
  use CalendarLiturgicalTextApiTrait;
  use CalendarHymnographyApiTrait;

  /**
   * Environment variable containing the optional live API bypass token.
   */
  private const API_BYPASS_TOKEN_ENV_VAR = 'ORTHODOX_CALENDAR_API_BYPASS_TOKEN';

  /**
   * Header name sent to the live API when a bypass token is configured.
   */
  private const API_BYPASS_TOKEN_HEADER = 'X-Ispovednik-CI-Bypass';

  /**
   * Canonical host allowed to receive the live API bypass header.
   */
  private const API_BYPASS_HOST = 'api.ispovednik.org';

  /**
   * Cache tag for all calendar data.
   */
  const CACHE_TAG = 'orthodox_calendar:data';

  /**
   * Lifetime of date-specific API payloads.
   */
  public const DAY_CACHE_TTL = 900;

  /**
   * Minimum Gregorian year accepted by proxy/service.
   */
  public const MIN_YEAR = 1900;

  /**
   * Maximum Gregorian year accepted by proxy/service.
   */
  public const MAX_YEAR = 2200;

  /**
   * Allowed API languages for calendar payloads.
   */
  private const ALLOWED_LANGUAGES = ['ru', 'cu', 'en'];

  /**
   * Maximum number of saint IDs to request in one hymnography API call.
   */
  private const HYMNOGRAPHY_BATCH_SIZE = 10;

  /**
   * Maximum number of saint IDs to request in one liturgical text API call.
   */
  private const LITURGICAL_TEXT_BATCH_SIZE = 10;

  /**
   * Upstream statuses that a single saint ID can plausibly be responsible for.
   *
   * Only these justify bisecting a failing hymnography batch. Transport
   * failures (no response at all, including timeouts) and global statuses such
   * as 401, 403, 429 and 5xx gateway errors say nothing about any individual
   * ID, so retrying subsets of the batch would only amplify load and multiply
   * the request timeout during an upstream outage.
   */
  private const HYMNOGRAPHY_ISOLATABLE_STATUSES = [400, 404, 409, 422, 500];

  /**
   * Individually failing IDs tolerated before a batch fault is called global.
   *
   * 400, 404 and 500 are isolatable but also global-capable: a globally broken
   * upstream, or a misconfigured API base path, returns them for every subset
   * alike. A day realistically carries one or two broken saints, so once this
   * many IDs have failed on their own the fault is the upstream's rather than
   * any ID's and the pass stops instead of walking the rest of the tree.
   */
  private const HYMNOGRAPHY_MAX_ISOLATED_IDS = 3;

  /**
   * Seconds one isolation pass may spend on upstream requests.
   *
   * A circuit breaker for slow failures: an upstream that takes seconds to
   * return an isolatable status would otherwise multiply that latency by the
   * whole bisection tree while a visitor waits for the page.
   */
  private const HYMNOGRAPHY_ISOLATION_TIME_LIMIT = 15.0;

  /**
   * Seconds an isolated saint ID stays excluded from hymnography requests.
   *
   * Short enough that a fixed upstream recovers on its own, long enough that a
   * broken ID does not re-run the isolation pass on every cache miss.
   */
  private const HYMNOGRAPHY_ISOLATION_TTL = 300;

  /**
   * Seconds a single hymnography request may take.
   */
  private const HYMNOGRAPHY_REQUEST_TIMEOUT = 10.0;

  /**
   * Least remaining isolation time worth spending another request on.
   */
  private const HYMNOGRAPHY_MIN_REQUEST_TIMEOUT = 1.0;

  /**
   * Seconds an isolation pass may hold the per-language isolation lock.
   *
   * Isolation is serialized per language so that concurrent lookups cannot
   * each classify their own saint ID before any of them sees the others'
   * evidence. Comfortably above HYMNOGRAPHY_ISOLATION_TIME_LIMIT so a pass
   * never outlives its own lock.
   */
  private const HYMNOGRAPHY_ISOLATION_LOCK_TIMEOUT = 30.0;

  /**
   * Month/day loader mode that allows cached data.
   */
  private const CACHE_MODE_ALLOW = 'allow';

  /**
   * Month/day loader mode that bypasses cached data.
   */
  private const CACHE_MODE_REFRESH = 'refresh';

  /**
   * State key used by Behat to override the API endpoint without config writes.
   */
  public const API_URL_OVERRIDE_STATE_KEY = 'orthodox_calendar.api_url_override';

  /**
   * The logger channel.
   */
  protected LoggerInterface $logger;

  /**
   * Constructs a CalendarApiService object.
   *
   * @param \GuzzleHttp\ClientInterface $httpClient
   *   The HTTP client.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache
   *   The cache backend.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\Core\Logger\LoggerChannelFactoryInterface $loggerFactory
   *   The logger factory.
   * @param \Drupal\Core\State\StateInterface $state
   *   The state service.
   * @param \Drupal\Core\Cache\CacheTagsInvalidatorInterface $cacheTagsInvalidator
   *   The cache tags invalidator.
   * @param \Drupal\Core\Lock\LockBackendInterface $lock
   *   The lock backend, used to serialize hymnography isolation passes.
   * @param \Drupal\Core\Language\LanguageManagerInterface|null $languageManager
   *   The current interface language, when the service container supplies it.
   */
  public function __construct(
    protected ClientInterface $httpClient,
    protected CacheBackendInterface $cache,
    protected ConfigFactoryInterface $configFactory,
    LoggerChannelFactoryInterface $loggerFactory,
    protected StateInterface $state,
    protected CacheTagsInvalidatorInterface $cacheTagsInvalidator,
    protected LockBackendInterface $lock,
    protected ?LanguageManagerInterface $languageManager = NULL,
  ) {
    $this->logger = $loggerFactory->get('orthodox_calendar');
  }

  /**
   * Returns month data keyed by YYYY-MM-DD, or NULL on failure.
   *
   * @param int|string $year
   *   Gregorian year.
   * @param int|string $month
   *   Month number (1-12).
   * @param string $lang
   *   Language code supported by the API (default: ru).
   *
   * @return array<string, mixed>|null
   *   Month data keyed by date or NULL on failure.
   */
  public function getMonthData(int|string $year, int|string $month, string $lang = 'ru'): ?array {
    return $this->loadMonthData($year, $month, $lang);
  }

  /**
   * Returns freshly fetched month data keyed by YYYY-MM-DD, or NULL on failure.
   *
   * @param int|string $year
   *   Gregorian year.
   * @param int|string $month
   *   Month number (1-12).
   * @param string $lang
   *   Language code supported by the API (default: ru).
   *
   * @return array<string, mixed>|null
   *   Month data keyed by date or NULL on failure.
   */
  public function getFreshMonthData(int|string $year, int|string $month, string $lang = 'ru'): ?array {
    return $this->loadMonthData($year, $month, $lang, self::CACHE_MODE_REFRESH);
  }

  /**
   * Loads month data from cache or the API.
   *
   * @return array<string, mixed>|null
   *   Month data keyed by date or NULL on failure.
   */
  private function loadMonthData(int|string $year, int|string $month, string $lang = 'ru', string $cacheMode = self::CACHE_MODE_ALLOW): ?array {
    $year = (int) $year;
    $month = (int) $month;
    $lang = self::normalizeLanguage($lang);

    if (!self::isValidYearMonth($year, $month)) {
      return NULL;
    }

    $cid = sprintf('orthodox_calendar:month:%s:%04d:%02d', $lang, $year, $month);

    // Check cache first.
    $cached = $cacheMode === self::CACHE_MODE_REFRESH ? NULL : $this->getCachedMonthData($year, $month, $lang);
    if ($cached !== NULL) {
      return $cached;
    }

    // Fetch from API.
    $data = $this->fetchFromApi($year, $month, $lang);

    if ($data !== NULL) {
      // Cache permanently with tag for invalidation.
      $this->cache->set(
        $cid,
        $data,
        CacheBackendInterface::CACHE_PERMANENT,
        [self::CACHE_TAG, $cid]
      );
    }

    return $data;
  }

  /**
   * Returns cached month data without fetching from the remote API.
   *
   * @param int|string $year
   *   Gregorian year.
   * @param int|string $month
   *   Month number (1-12).
   * @param string $lang
   *   Language code supported by the API (default: ru).
   *
   * @return array<string, mixed>|null
   *   Cached month data keyed by date or NULL when absent.
   */
  public function getCachedMonthData(int|string $year, int|string $month, string $lang = 'ru'): ?array {
    $year = (int) $year;
    $month = (int) $month;
    $lang = self::normalizeLanguage($lang);

    if (!self::isValidYearMonth($year, $month)) {
      return NULL;
    }

    $cid = sprintf('orthodox_calendar:month:%s:%04d:%02d', $lang, $year, $month);

    return $this->getCachedArray($cid);
  }

  /**
   * Fetches day data for a specific date.
   *
   * @param string $year
   *   The year (YYYY).
   * @param string $month
   *   The month (MM).
   * @param string $day
   *   The day (DD).
   * @param string|null $lang
   *   API language, or NULL to use the current interface language.
   *
   * @return array<string, mixed>|null
   *   The day data, or NULL if not found.
   */
  public function getDayData(string $year, string $month, string $day, ?string $lang = NULL): ?array {
    return $this->loadDayData($year, $month, $day, $lang);
  }

  /**
   * Fetches fresh day data for a specific date.
   *
   * @param string $year
   *   The year (YYYY).
   * @param string $month
   *   The month (MM).
   * @param string $day
   *   The day (DD).
   * @param string|null $lang
   *   API language, or NULL to use the current interface language.
   *
   * @return array<string, mixed>|null
   *   The day data, or NULL if not found.
   */
  public function getFreshDayData(string $year, string $month, string $day, ?string $lang = NULL): ?array {
    return $this->loadDayData($year, $month, $day, $lang, self::CACHE_MODE_REFRESH);
  }

  /**
   * Loads day data from cache or the API.
   *
   * @return array<string, mixed>|null
   *   Day data, or NULL if not found.
   */
  private function loadDayData(
    string $year,
    string $month,
    string $day,
    ?string $lang = NULL,
    string $cacheMode = self::CACHE_MODE_ALLOW,
  ): ?array {
    $dateParts = $this->normalizeDateParts($year, $month, $day);
    if ($dateParts === NULL) {
      return NULL;
    }

    [$yearInt, $monthInt, $dayInt] = $dateParts;
    $lang = self::normalizeLanguage(
      $lang ?? $this->languageManager?->getCurrentLanguage()->getId(),
    );
    $dateKey = sprintf('%04d-%02d-%02d', $yearInt, $monthInt, $dayInt);
    $cid = sprintf('orthodox_calendar:day:%s:%s', $lang, $dateKey);

    $cachedDayData = $this->loadCachedDayData($cid, $cacheMode);
    if ($cachedDayData !== NULL) {
      return $cachedDayData;
    }

    $dayData = $this->fetchDayFromApi($dateKey, $lang);
    if ($dayData !== NULL) {
      $this->cacheDayData($cid, $dayData);
      return $dayData;
    }

    $monthData = $cacheMode === self::CACHE_MODE_REFRESH
      ? $this->getFreshMonthData($yearInt, $monthInt, $lang)
      : $this->getMonthData($yearInt, $monthInt, $lang);
    if (!$monthData || !isset($monthData[$dateKey]) || !is_array($monthData[$dateKey])) {
      return NULL;
    }

    $this->cacheDayData($cid, $monthData[$dateKey]);

    return $monthData[$dateKey];
  }

  /**
   * Normalizes and validates date fragments.
   *
   * @return array{0: int, 1: int, 2: int}|null
   *   Year, month, and day, or NULL for invalid input.
   */
  private function normalizeDateParts(string $year, string $month, string $day): ?array {
    $yearInt = (int) $year;
    $monthInt = (int) $month;
    $dayInt = (int) $day;

    if (!self::isValidYearMonth($yearInt, $monthInt) || !checkdate($monthInt, $dayInt, $yearInt)) {
      return NULL;
    }

    return [$yearInt, $monthInt, $dayInt];
  }

  /**
   * Loads cached day data unless refresh mode is requested.
   *
   * @return array<string, mixed>|null
   *   Cached day data, or NULL.
   */
  private function loadCachedDayData(string $cid, string $cacheMode): ?array {
    if ($cacheMode === self::CACHE_MODE_REFRESH) {
      return NULL;
    }

    $cached = $this->cache->get($cid);
    if ($cached === FALSE || !isset($cached->data) || !is_array($cached->data)) {
      return NULL;
    }

    return $cached->data;
  }

  /**
   * Stores day data in the cache.
   *
   * @param string $cid
   *   Cache ID.
   * @param array<string, mixed> $dayData
   *   Day payload.
   */
  private function cacheDayData(string $cid, array $dayData): void {
    $this->cache->set(
      $cid,
      $dayData,
      $this->getDayCacheExpiration(time()),
      [self::CACHE_TAG, $cid]
    );
  }

  /**
   * Returns the next shared day-cache refresh boundary.
   */
  public function getDayCacheExpiration(int $timestamp): int {
    return $timestamp - ($timestamp % self::DAY_CACHE_TTL) + self::DAY_CACHE_TTL;
  }

  /**
   * Returns the remaining lifetime of the shared day-cache boundary.
   */
  public function getDayCacheMaxAge(int $timestamp): int {
    return max(1, $this->getDayCacheExpiration($timestamp) - $timestamp);
  }

  /**
   * Applies a timezone to a calendar date without shifting its civil date.
   */
  public function reinterpretCalendarDate(
    \DateTimeInterface $date,
    \DateTimeZone $timezone,
  ): \DateTimeImmutable {
    return new \DateTimeImmutable($date->format('Y-m-d'), $timezone);
  }

  /**
   * Fetches hymnography payloads keyed by saint ID.
   *
   * @param array $ids
   *   Saint IDs from day payload.
   * @param string $lang
   *   Language code supported by the API (default: ru).
   *
   * @return array<string, array<string, mixed>>
   *   Hymnography payloads keyed by normalized string ID.
   *
   * @SuppressWarnings(PHPMD.CyclomaticComplexity)
   * @SuppressWarnings(PHPMD.NPathComplexity)
   */
  public function getHymnographyByIds(array $ids, string $lang = 'ru'): array {
    $normalizedIds = $this->normalizeHymnographyIds($ids);
    if ($normalizedIds === []) {
      return [];
    }

    $normalizedLang = self::normalizeLanguage($lang);
    $cachedMap = $this->getCachedArray($this->buildHymnographyCacheId($normalizedIds, $normalizedLang));
    if (!empty($cachedMap)) {
      return $cachedMap;
    }

    // Saint IDs the upstream refused on their own a moment ago are dropped up
    // front, so a day with a broken saint does not re-run the isolation pass
    // on every cache miss.
    $isolationStatus = $this->getHymnographyIsolationStatus($normalizedIds, $normalizedLang);
    $skippedIds = $isolationStatus['isolated'];
    $requestIds = array_diff_key($normalizedIds, $skippedIds);
    if ($requestIds === []) {
      return [];
    }

    // The healthy remainder carries its own aggregate cache entry, so repeat
    // misses cost one lookup rather than re-fetching every healthy ID.
    if ($skippedIds !== []) {
      $remainderMap = $this->getCachedArray($this->buildHymnographyCacheId($requestIds, $normalizedLang));
      if (!empty($remainderMap)) {
        return $remainderMap;
      }
    }

    $fetchedMap = [];
    $isolatedIds = [];
    $allBatchesSucceeded = TRUE;

    // One set of circuit breakers for the whole lookup. Callers such as the
    // sitemap generator pass a hundred IDs at once, and per-batch breakers
    // would let a globally broken upstream run the isolation pass, and ledger
    // healthy IDs, once per internal batch. IDs already isolated count towards
    // the cap, so repeated cache misses cannot ratchet through the whole set
    // three at a time while an upstream is globally broken. The ledger only
    // covers IDs this lookup asked about, so the language-wide tally is used
    // as well — otherwise callers walking disjoint ID sets, whether the
    // sitemap generator's chunks or ordinary traffic across different days,
    // would each start from zero. The tally already counts ledgered IDs, so
    // the two are alternatives rather than cumulative.
    $passState = $this->createHymnographyIsolationState(
      max(count($skippedIds), $isolationStatus['fault_count'])
    );

    // Everything that can hold the isolation lock runs inside the try, so an
    // upstream or cache failure cannot leave the lock held until it expires,
    // blocking isolation for every other lookup meanwhile.
    try {
      $batchSize = max(1, $this->getHymnographyBatchSize());
      foreach (array_chunk(array_values($requestIds), $batchSize) as $idBatch) {
        $batchResult = $this->resolveHymnographyBatch($idBatch, $normalizedLang, $passState);
        if (!$batchResult['complete']) {
          $allBatchesSucceeded = FALSE;
        }
        $fetchedMap += $batchResult['map'];
        $isolatedIds += $batchResult['isolated'];
      }

      $this->rememberIsolatedHymnographyIds($isolatedIds, $passState['recorded'], $normalizedLang);
    }
    finally {
      $this->releaseHymnographyIsolation($passState, $normalizedLang);
    }

    $this->logIsolatedHymnographyIds(
      $isolatedIds,
      $normalizedLang,
      count($fetchedMap),
      count($requestIds)
    );

    // Cache only a complete result, and only under the aggregate key of the ID
    // set actually requested. With nothing skipped that is the original
    // full-set key, so successful aggregate caching is unchanged; a partial
    // result is never written under it.
    if ($fetchedMap !== [] && $allBatchesSucceeded) {
      $cid = $this->buildHymnographyCacheId($requestIds, $normalizedLang);
      $this->cache->set(
        $cid,
        $fetchedMap,
        CacheBackendInterface::CACHE_PERMANENT,
        [self::CACHE_TAG, $cid]
      );
    }

    return $fetchedMap;
  }

  /**
   * Returns cached hymnography payloads without fetching from the remote API.
   *
   * @param array<int|string, mixed> $ids
   *   Saint IDs from day payload.
   * @param string $lang
   *   Language code supported by the API (default: ru).
   *
   * @return array<string, array<string, mixed>>
   *   Cached hymnography payloads keyed by normalized saint ID.
   */
  public function getCachedHymnographyByIds(array $ids, string $lang = 'ru'): array {
    $normalizedIds = $this->normalizeHymnographyIds($ids);
    if ($normalizedIds === []) {
      return [];
    }

    $normalizedLang = self::normalizeLanguage($lang);
    $cachedMap = $this->getCachedArray($this->buildHymnographyCacheId($normalizedIds, $normalizedLang));
    if (!empty($cachedMap)) {
      return $cachedMap;
    }

    // Mirror the fetch path: while a saint ID is isolated, the healthy
    // remainder is what was cached, so read it under its own aggregate key.
    $skippedIds = $this->getHymnographyIsolationStatus($normalizedIds, $normalizedLang)['isolated'];
    if ($skippedIds === []) {
      return [];
    }

    $requestIds = array_diff_key($normalizedIds, $skippedIds);
    if ($requestIds === []) {
      return [];
    }

    return $this->getCachedArray($this->buildHymnographyCacheId($requestIds, $normalizedLang)) ?? [];
  }

  /**
   * Returns the Pascha (Orthodox Easter) date for a given Gregorian year.
   *
   * This searches the API month payloads for an event with id "easter".
   *
   * @param int $year
   *   Gregorian year.
   * @param string $lang
   *   Language code supported by the API (default: ru).
   *
   * @return \DateTimeImmutable|null
   *   Pascha date in Gregorian calendar, or NULL when not found.
   */
  public function getEasterDate(int $year, string $lang = 'ru'): ?\DateTimeImmutable {
    // Orthodox Pascha falls between March 22 and May 8 (Gregorian).
    foreach ([3, 4, 5] as $month) {
      $monthData = $this->getMonthData($year, $month, $lang);
      if (empty($monthData) || !is_array($monthData)) {
        continue;
      }

      foreach ($monthData as $date => $dayData) {
        foreach (($dayData['events'] ?? []) as $event) {
          if (($event['id'] ?? '') === 'easter') {
            try {
              return new \DateTimeImmutable((string) $date);
            }
            catch (\Exception) {
              return NULL;
            }
          }
        }
      }
    }

    // Algorithmic fallback using the Julian Paschalion (Oudin/Meeus).
    return self::calculateOrthodoxEaster($year);
  }

  /**
   * Computes Orthodox Easter date algorithmically.
   *
   * Uses the Julian Paschalion (Oudin/Meeus) algorithm and converts the
   * Julian calendar result to the Gregorian calendar.
   *
   * @param int $year
   *   Gregorian year.
   *
   * @return \DateTimeImmutable|null
   *   Pascha date in Gregorian calendar, or NULL on error.
   */
  public static function calculateOrthodoxEaster(int $year): ?\DateTimeImmutable {
    try {
      $g = $year % 19;
      $i = (19 * $g + 15) % 30;
      $j = ($year + intdiv($year, 4) + $i) % 7;
      $l = $i - $j;

      $month = 3 + intdiv($l + 40, 44);
      $day = $l + 28 - (31 * intdiv($month, 4));

      // Convert Julian to Gregorian by adding the century offset.
      $julianLike = new \DateTimeImmutable(
        sprintf('%04d-%02d-%02d', $year, $month, $day),
        new \DateTimeZone('UTC'),
      );
      $deltaDays = intdiv($year, 100) - intdiv($year, 400) - 2;

      return $julianLike->modify('+' . $deltaDays . ' days');
    }
    catch (\Exception) {
      return NULL;
    }
  }

  /**
   * Invalidates all calendar cache.
   */
  public function invalidateCache(): void {
    $this->cacheTagsInvalidator->invalidateTags([self::CACHE_TAG]);
    $this->logger->notice('Orthodox Calendar cache invalidated.');
  }

  /**
   * Returns the cache tag for calendar data.
   *
   * @return string
   *   The cache tag.
   */
  public static function getCacheTag(): string {
    return self::CACHE_TAG;
  }

  /**
   * Returns the cache tag for calendar data (instance alias).
   *
   * @return string
   *   The cache tag.
   */
  public function cacheTag(): string {
    return self::CACHE_TAG;
  }

  /**
   * Returns the effective API base URL, including any Behat runtime override.
   */
  public function getApiBaseUrl(): string {
    $override = trim((string) $this->state->get(self::API_URL_OVERRIDE_STATE_KEY, ''));
    if ($override !== '') {
      return rtrim($override, '/');
    }

    $config = $this->configFactory->get('orthodox_calendar.settings');
    $apiUrl = trim((string) ($config->get('api_url') ?: 'https://api.ispovednik.org'));
    return rtrim($apiUrl !== '' ? $apiUrl : 'https://api.ispovednik.org', '/');
  }

  /**
   * Normalizes user-supplied language to an allowlisted value.
   *
   * @param string|null $lang
   *   Raw language code from request/UI.
   *
   * @return string
   *   A safe language code supported by the API.
   */
  public static function normalizeLanguage(?string $lang): string {
    $normalized = mb_strtolower(trim((string) $lang));
    return in_array($normalized, self::ALLOWED_LANGUAGES, TRUE) ? $normalized : 'ru';
  }

  /**
   * Instance alias for request language normalization.
   */
  public function normalizeRequestedLanguage(?string $lang): string {
    return self::normalizeLanguage($lang);
  }

  /**
   * Validates supported calendar year/month bounds.
   *
   * @param int $year
   *   Gregorian year.
   * @param int $month
   *   Month number.
   *
   * @return bool
   *   TRUE when the request is in supported bounds.
   */
  public static function isValidYearMonth(int $year, int $month): bool {
    return $year >= self::MIN_YEAR
      && $year <= self::MAX_YEAR
      && $month >= 1
      && $month <= 12;
  }

  /**
   * Instance alias for supported year/month validation.
   */
  public function isSupportedYearMonth(int $year, int $month): bool {
    return self::isValidYearMonth($year, $month);
  }

  /**
   * Fetches data from the external API.
   *
   * @param int $year
   *   The year.
   * @param int $month
   *   The month.
   * @param string $lang
   *   The language.
   *
   * @return array<string, mixed>|null
   *   The month data, or NULL on error.
   */
  protected function fetchFromApi(int $year, int $month, string $lang = 'ru'): ?array {
    $apiUrl = $this->getApiBaseUrl();
    $query = http_build_query(['lang' => self::normalizeLanguage($lang)], '', '&', PHP_QUERY_RFC3986);
    $url = sprintf('%s/api/v1/calendar/month/%04d/%02d?%s', $apiUrl, $year, $month, $query);

    try {
      $response = $this->httpClient->request('GET', $url, [
        'verify' => TRUE,
        'timeout' => 10,
        'headers' => $this->buildApiRequestHeaders($apiUrl),
      ]);

      $data = json_decode($response->getBody()->getContents(), TRUE);
      return $data['data'] ?? NULL;
    }
    catch (RequestException $e) {
      $this->logApiRequestException('Orthodox Calendar month API', $url, $e);
      return NULL;
    }
    catch (\Exception $e) {
      $this->logApiGeneralException('Orthodox Calendar month API', $url, $e);
      return NULL;
    }
  }

  /**
   * Fetches a single day payload from the external API.
   *
   * @param string $date
   *   Gregorian date in YYYY-MM-DD format.
   * @param string $lang
   *   The language.
   *
   * @return array<string, mixed>|null
   *   The day data, or NULL on error.
   */
  protected function fetchDayFromApi(string $date, string $lang = 'ru'): ?array {
    $apiUrl = $this->getApiBaseUrl();
    $query = http_build_query(['lang' => self::normalizeLanguage($lang)], '', '&', PHP_QUERY_RFC3986);
    $url = sprintf('%s/api/v1/calendar/day/%s?%s', $apiUrl, rawurlencode($date), $query);

    try {
      $response = $this->httpClient->request('GET', $url, [
        'verify' => TRUE,
        'timeout' => 10,
        'headers' => $this->buildApiRequestHeaders($apiUrl),
      ]);

      $data = json_decode($response->getBody()->getContents(), TRUE);
      if (!isset($data['data'][$date]) || !is_array($data['data'][$date])) {
        return NULL;
      }

      return $data['data'][$date];
    }
    catch (RequestException $e) {
      $this->logApiRequestException('Orthodox Calendar day API', $url, $e);
      return NULL;
    }
    catch (\Exception $e) {
      $this->logApiGeneralException('Orthodox Calendar day API', $url, $e);
      return NULL;
    }
  }

  /**
   * Builds a hymnography query string with repeated id arguments.
   *
   * @param array<int|string, string> $ids
   *   Unique saint IDs keyed by value.
   * @param string $lang
   *   Request language.
   *
   * @return string
   *   RFC3986-compliant query string.
   */
  protected function buildHymnographyQuery(array $ids, string $lang): string {
    $parts = [
      sprintf('lang=%s', rawurlencode(self::normalizeLanguage($lang))),
    ];

    foreach ($ids as $id) {
      $parts[] = sprintf('id=%s', rawurlencode($id));
    }

    return implode('&', $parts);
  }

  /**
   * Returns the configured hymnography batch size.
   */
  protected function getHymnographyBatchSize(): int {
    return self::HYMNOGRAPHY_BATCH_SIZE;
  }

  /**
   * Returns cached array data for the provided cache ID when available.
   *
   * @param string $cid
   *   Cache ID.
   *
   * @return array<string, mixed>|null
   *   Cached array data or NULL.
   */
  private function getCachedArray(string $cid): ?array {
    $cached = $this->cache->get($cid);
    if ($cached === FALSE || !is_array($cached->data)) {
      return NULL;
    }

    return $cached->data;
  }

  /**
   * Normalizes and de-duplicates saint IDs for hymnography requests.
   *
   * @param array<int|string, mixed> $ids
   *   Raw saint IDs.
   *
   * @return array<string, string>
   *   Normalized IDs keyed by value.
   */
  private function normalizeHymnographyIds(array $ids): array {
    $normalizedIds = [];
    foreach ($ids as $id) {
      $idValue = trim((string) $id);
      if ($idValue === '') {
        continue;
      }
      $normalizedIds[$idValue] = $idValue;
    }

    ksort($normalizedIds, SORT_STRING);
    return $normalizedIds;
  }

  /**
   * Builds cache ID for hymnography responses.
   *
   * @param array<string, string> $normalizedIds
   *   Normalized saint IDs.
   * @param string $lang
   *   Normalized language code.
   */
  private function buildHymnographyCacheId(array $normalizedIds, string $lang): string {
    return sprintf('orthodox_calendar:hymnography:%s:%s', $lang, hash('sha256', implode(',', $normalizedIds)));
  }

  /**
   * Builds standard outbound headers for live API requests.
   *
   * @param string $apiBaseUrl
   *   Effective API base URL.
   *
   * @return array<string, string>
   *   Request headers.
   */
  private function buildApiRequestHeaders(string $apiBaseUrl): array {
    $headers = [
      'User-Agent' => 'OrthodoxCalendar/1.0',
      'Accept' => 'application/json',
    ];

    $token = $this->getApiBypassToken();
    if ($token !== '' && $this->isLiveApiBypassHost($apiBaseUrl)) {
      $headers[self::API_BYPASS_TOKEN_HEADER] = $token;
    }

    return $headers;
  }

  /**
   * Returns the configured live API bypass token from the environment.
   */
  private function getApiBypassToken(): string {
    $value = getenv(self::API_BYPASS_TOKEN_ENV_VAR);
    if (is_string($value) && trim($value) !== '') {
      return trim($value);
    }

    foreach ([$_ENV[self::API_BYPASS_TOKEN_ENV_VAR] ?? NULL, $_SERVER[self::API_BYPASS_TOKEN_ENV_VAR] ?? NULL] as $candidate) {
      if (is_string($candidate) && trim($candidate) !== '') {
        return trim($candidate);
      }
    }

    return '';
  }

  /**
   * Determines if the configured API host should receive the bypass header.
   *
   * @param string $apiBaseUrl
   *   Effective API base URL.
   *
   * @return bool
   *   TRUE when the configured API host is the live API host.
   */
  private function isLiveApiBypassHost(string $apiBaseUrl): bool {
    $host = parse_url($apiBaseUrl, PHP_URL_HOST);
    return is_string($host) && mb_strtolower($host) === self::API_BYPASS_HOST;
  }

  /**
   * Guzzle 8 exposes getResponse() only on exceptions with an HTTP response.
   */
  private function requestExceptionResponse(RequestException $exception): ?ResponseInterface {
    return method_exists($exception, 'getResponse') ? $exception->getResponse() : NULL;
  }

  /**
   * Logs a request failure with URL path, status code, and Cloudflare metadata.
   *
   * @param string $context
   *   Logical request context.
   * @param string $url
   *   Requested URL.
   * @param \GuzzleHttp\Exception\RequestException $exception
   *   Request exception.
   */
  private function logApiRequestException(string $context, string $url, RequestException $exception): void {
    $response = $this->requestExceptionResponse($exception);
    $status = $response instanceof ResponseInterface ? (string) $response->getStatusCode() : 'n/a';
    $cfRay = $response instanceof ResponseInterface && $response->hasHeader('cf-ray')
      ? $response->getHeaderLine('cf-ray')
      : 'n/a';
    $path = parse_url($url, PHP_URL_PATH);

    $this->logger->error(
      '@context request failed for @path (status: @status, cf-ray: @cf_ray): @message',
      [
        '@context' => $context,
        '@path' => is_string($path) && $path !== '' ? $path : $url,
        '@status' => $status,
        '@cf_ray' => $cfRay,
        '@message' => $exception->getMessage(),
      ],
    );
  }

  /**
   * Logs a non-request failure against the live API.
   *
   * @param string $context
   *   Logical request context.
   * @param string $url
   *   Requested URL.
   * @param \Exception $exception
   *   Thrown exception.
   */
  private function logApiGeneralException(string $context, string $url, \Exception $exception): void {
    $path = parse_url($url, PHP_URL_PATH);

    $this->logger->error(
      '@context error for @path: @message',
      [
        '@context' => $context,
        '@path' => is_string($path) && $path !== '' ? $path : $url,
        '@message' => $exception->getMessage(),
      ],
    );
  }

}
