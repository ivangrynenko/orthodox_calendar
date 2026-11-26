<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\State\StateInterface;
use Psr\Log\LoggerInterface;

/**
 * Coordinates discovery, queueing, cron sync, and hard reset operations.
 *
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity)
 * @SuppressWarnings(PHPMD.TooManyPublicMethods)
 */
final class IconSyncManager {

  /**
   * State key storing the next Gregorian date cron should discover.
   */
  public const STATE_NEXT_CRON_DATE = 'orthodox_calendar.icon_sync_next_date';

  /**
   * Default date where cron discovery should begin when no state exists yet.
   */
  private const INITIAL_CRON_DATE = '2026-03-15';

  /**
   * State key storing the date that is currently failing during cron discovery.
   */
  public const STATE_CRON_FAILURE_DATE = 'orthodox_calendar.icon_sync_failure_date';

  /**
   * State key storing consecutive cron discovery failures for one date.
   */
  public const STATE_CRON_FAILURE_COUNT = 'orthodox_calendar.icon_sync_failure_count';

  /**
   * Prefix for per-date icon source snapshots used by removal detection.
   */
  public const STATE_SOURCE_SNAPSHOT_PREFIX = 'orthodox_calendar.icon_source_snapshot_v2.';

  /**
   * Index of dates that currently have a stored icon source snapshot.
   */
  public const STATE_SOURCE_SNAPSHOT_DATES = 'orthodox_calendar.icon_source_snapshot_v2_dates';

  /**
   * Maximum consecutive failures before cron skips a blocked date.
   */
  private const MAX_CRON_DISCOVERY_FAILURES = 3;

  /**
   * Constructs the manager.
   */
  public function __construct(
    private readonly CalendarApiService $calendarApi,
    mixed $firstDependency,
    mixed ...$dependencies,
  ) {
    if ($firstDependency instanceof IconActivityRepository) {
      $this->activityRepository = $firstDependency;
      $this->stagingRepository = $dependencies[0];
      $this->queueProcessor = $dependencies[1];
      $this->discoveryRegistrar = $dependencies[2];
      $this->sourceExtractor = $dependencies[3];
      $this->state = $dependencies[4];
      $this->configFactory = $dependencies[5];
      $this->time = $dependencies[6];
      $this->currentDateProvider = NULL;
      $this->logger = ($dependencies[7] ?? NULL) instanceof LoggerChannelFactoryInterface
        ? $dependencies[7]->get('orthodox_calendar')
        : NULL;
      return;
    }

    $this->initializeLegacyDependencies($firstDependency, array_values($dependencies));
  }

  /**
   * Activity repository.
   */
  private IconActivityRepository $activityRepository;

  /**
   * Batch staging repository.
   */
  private IconStagingRepository $stagingRepository;

  /**
   * Queue processor.
   */
  private IconQueueProcessor $queueProcessor;

  /**
   * Discovery registrar.
   */
  private IconDiscoveryRegistrar $discoveryRegistrar;

  /**
   * Source extractor.
   */
  private IconSourceExtractor $sourceExtractor;

  /**
   * State service.
   */
  private StateInterface $state;

  /**
   * Config factory.
   */
  private ConfigFactoryInterface $configFactory;

  /**
   * Time service.
   */
  private TimeInterface $time;

  /**
   * Optional test seam for overriding the current Gregorian date.
   */
  private mixed $currentDateProvider;

  /**
   * Optional legacy logger.
   */
  private ?LoggerInterface $logger;

  /**
   * Initializes compatibility for the previous constructor shape.
   *
   * @param mixed $registryRepository
   *   Legacy registry repository.
   * @param array<int, mixed> $dependencies
   *   Legacy constructor arguments after the registry repository.
   */
  private function initializeLegacyDependencies(mixed $registryRepository, array $dependencies): void {
    $this->activityRepository = $dependencies[0];
    $this->stagingRepository = $dependencies[1];
    $this->queueProcessor = $dependencies[3];
    $this->state = $dependencies[4];
    $this->configFactory = $dependencies[5];
    $this->time = $dependencies[8];
    $this->currentDateProvider = $dependencies[9] ?? NULL;
    $this->logger = $dependencies[7]->get('orthodox_calendar');
    $this->sourceExtractor = new IconSourceExtractor();
    $this->discoveryRegistrar = new IconDiscoveryRegistrar(
      $registryRepository,
      $this->activityRepository,
      $dependencies[2],
      $this->queueProcessor,
      $dependencies[6],
      NULL,
      $dependencies[7],
    );
  }

  /**
   * Discovers and queues icons for a single Gregorian day.
   *
   * @return int
   *   Number of queued items.
   */
  public function discoverDay(string $date): int {
    return $this->discoverFreshDay($date);
  }

  /**
   * Discovers and queues icons for a single Gregorian day from fresh API data.
   *
   * @return int
   *   Number of queued items.
   */
  public function discoverFreshDay(string $date): int {
    return $this->discoverDayInternal($date, 'fresh') ?? 0;
  }

  /**
   * Discovers and queues icons for a single Gregorian day from cached data.
   *
   * @return int
   *   Number of queued items.
   */
  public function discoverCachedDay(string $date): int {
    return $this->discoverDayInternal($date, 'cached') ?? 0;
  }

  /**
   * Discovers and queues icons for a single Gregorian day.
   *
   * @return int|null
   *   Number of queued items, or NULL when discovery failed.
   */
  private function discoverDayInternal(string $date, string $cacheMode = 'fresh'): ?int {
    $dayData = $this->loadDayDataForDiscovery($date, $cacheMode);
    if (!is_array($dayData)) {
      return NULL;
    }

    $queued = $this->discoverDayData($dayData);
    $this->storeSourceSnapshot($date, $dayData);

    return $queued;
  }

  /**
   * Loads day data for discovery operations.
   *
   * @return array<string, mixed>|null
   *   Day payload, or NULL when the date is invalid or unavailable.
   */
  private function loadDayDataForDiscovery(string $date, string $cacheMode): ?array {
    if (!$this->isValidGregorianDate($date)) {
      return NULL;
    }

    [$year, $month, $day] = explode('-', $date);
    $dayData = $cacheMode === 'fresh'
      ? $this->calendarApi->getFreshDayData($year, $month, $day)
      : $this->calendarApi->getDayData($year, $month, $day);
    if (is_array($dayData)) {
      return $dayData;
    }

    $message = sprintf('No calendar payload available for %s.', $date);
    $this->activityRepository->log('discovery_failed', $message, IconSyncStatus::FAILED);
    $this->logger?->warning($message);

    return NULL;
  }

  /**
   * Discovers and queues icon sources from already-loaded day data.
   *
   * @param array<string, mixed> $dayData
   *   Day payload.
   *
   * @return int
   *   Number of queued items.
   */
  private function discoverDayData(array $dayData): int {
    $queued = 0;
    foreach ($this->sourceExtractor->extract($dayData) as $item) {
      if ($this->discoveryRegistrar->register($item)) {
        $queued++;
      }
    }

    return $queued;
  }

  /**
   * Purges registered icons no longer present in fresh data for one day.
   *
   * Current icons are also rediscovered before purge so changed URLs keep using
   * the normal sync flow.
   *
   * @return int
   *   Number of registry rows removed.
   */
  public function purgeRemovedDay(string $date): int {
    $dayData = $this->loadDayDataForDiscovery($date, 'fresh');
    if (!is_array($dayData)) {
      return 0;
    }

    $previousDateSnapshot = $this->loadSourceSnapshot($date);
    $currentDateSnapshot = $this->sourceExtractor->extractSourceSnapshot($dayData);
    $otherDatesSnapshot = $this->loadOtherDatesSnapshot($date);
    $previousGlobalSnapshot = $this->mergeSourceSnapshots(
      $otherDatesSnapshot,
      $previousDateSnapshot,
    );
    $currentGlobalSnapshot = $this->mergeSourceSnapshots(
      $otherDatesSnapshot,
      $currentDateSnapshot,
    );
    $this->discoverDayData($dayData);

    $deleted = $this->discoveryRegistrar->purgeRemovedFromSnapshot(
      $currentGlobalSnapshot,
      array_keys($previousGlobalSnapshot),
    );
    $this->storeSourceSnapshotData($date, $currentDateSnapshot);

    return $deleted;
  }

  /**
   * Purges registered icons no longer present in fresh data for one month.
   *
   * @return int
   *   Number of registry rows removed.
   */
  public function purgeRemovedMonth(int $year, int $month): int {
    if (!$this->isValidGregorianMonth($year, $month)) {
      return 0;
    }

    $deleted = 0;
    $days = (int) (new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month)))->format('t');
    for ($day = 1; $day <= $days; $day++) {
      $deleted += $this->purgeRemovedDay(sprintf('%04d-%02d-%02d', $year, $month, $day));
    }

    return $deleted;
  }

  /**
   * Requeues one icon from the registry.
   */
  public function requeueIcon(string $sourceType, string $sourceId): bool {
    return $this->discoveryRegistrar->requeueIcon($sourceType, $sourceId);
  }

  /**
   * Requeues all current registry rows.
   *
   * @return int
   *   Number of queued rows.
   */
  public function requeueAllRegistryIcons(): int {
    $count = 0;
    foreach ($this->discoveryRegistrar->loadAllRegistryKeys() as $row) {
      if ($this->requeueIcon((string) $row['source_type'], (string) $row['source_id'])) {
        $count++;
      }
    }
    return $count;
  }

  /**
   * Processes queued icon downloads.
   */
  public function processQueue(?int $limit = NULL): int {
    return $this->queueProcessor->process($limit ?? $this->getCronLimit());
  }

  /**
   * Runs cron discovery and queue processing.
   */
  public function runCron(): void {
    $date = $this->getNextCronDate();
    $currentDate = $this->getCurrentGregorianDate();

    if ($date > $currentDate) {
      $date = $currentDate;
    }

    if ($currentDate !== $date) {
      $this->discoverDayInternal($currentDate);
    }

    $discovered = $date === $currentDate
      ? $this->discoverDayInternal($date)
      : $this->discoverDayInternal($date, 'cached');

    if ($discovered !== NULL) {
      $this->advanceNextCronDate($date);
      $this->processQueue($this->getCronLimit());
      $this->pruneActivity();
      return;
    }

    $attempts = $this->recordCronFailure($date);
    if ($attempts >= self::MAX_CRON_DISCOVERY_FAILURES) {
      $message = sprintf('Skipped cron discovery for %s after %d failed attempts.', $date, $attempts);
      $this->activityRepository->log('discovery_skipped_after_retries', $message, IconSyncStatus::FAILED, NULL, NULL, [
        'attempts' => $attempts,
      ]);
      $this->clearCronFailureState();
      $this->advanceNextCronDate($date);
    }

    $this->processQueue($this->getCronLimit());
    $this->pruneActivity();
  }

  /**
   * Removes files, queue items, and database state.
   */
  public function hardReset(): void {
    $this->queueProcessor->clear();
    $this->discoveryRegistrar->deleteAllFiles();
    $this->discoveryRegistrar->truncateRegistry();
    $this->activityRepository->truncateActivity();
    $this->stagingRepository->truncateStaging();
    $this->state->delete(self::STATE_NEXT_CRON_DATE);
    $this->clearSourceSnapshots();
    $this->clearCronFailureState();
    $this->activityRepository->log('hard_reset', 'Performed a full icon sync hard reset.');
    $this->discoveryRegistrar->invalidateIconCache();
  }

  /**
   * Prunes activity rows older than the configured retention window.
   */
  public function pruneActivity(): int {
    $days = (int) ($this->configFactory->get('orthodox_calendar.settings')->get('icon_sync_log_retention_days') ?? 30);
    $threshold = time() - max($days, 1) * 86400;
    return $this->activityRepository->pruneOlderThan($threshold);
  }

  /**
   * Returns status summary data for the control panel.
   *
   * @return array<string, mixed>
   *   Summary values.
   */
  public function getStatusSummary(): array {
    return [
      'counts' => $this->discoveryRegistrar->getSummaryCounts(),
      'queue_backlog' => $this->queueProcessor->count(),
      'retention_days' => (int) ($this->configFactory->get('orthodox_calendar.settings')->get('icon_sync_log_retention_days') ?? 30),
      'cron_limit' => $this->getCronLimit(),
      'next_cron_date' => $this->getNextCronDate(),
    ];
  }

  /**
   * Returns the configured cron processing limit.
   */
  private function getCronLimit(): int {
    return max(1, (int) ($this->configFactory->get('orthodox_calendar.settings')->get('icon_sync_cron_limit') ?? 10));
  }

  /**
   * Returns the next Gregorian date cron should discover.
   */
  private function getNextCronDate(): string {
    $stored = trim((string) $this->state->get(self::STATE_NEXT_CRON_DATE, ''));
    return $this->isValidGregorianDate($stored) ? $stored : self::INITIAL_CRON_DATE;
  }

  /**
   * Returns today's Gregorian date for rolling rediscovery checks.
   */
  private function getCurrentGregorianDate(): string {
    if ($this->currentDateProvider !== NULL) {
      return (string) ($this->currentDateProvider)();
    }

    $timestamp = $this->time->getRequestTime();
    $date = new \DateTimeImmutable('@' . $timestamp);
    $date = $date->setTimezone($this->getSiteTimezone());

    return $date->format('Y-m-d');
  }

  /**
   * Returns the site timezone with UTC fallback.
   */
  private function getSiteTimezone(): \DateTimeZone {
    $timezoneName = (string) ($this->configFactory->get('system.date')->get('timezone.default') ?: date_default_timezone_get());

    try {
      return new \DateTimeZone($timezoneName);
    }
    catch (\Exception) {
      return new \DateTimeZone('UTC');
    }
  }

  /**
   * Advances the saved cron cursor to the next Gregorian day.
   */
  private function advanceNextCronDate(string $date): void {
    try {
      $nextDate = (new \DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d');
      $this->state->set(self::STATE_NEXT_CRON_DATE, $nextDate);
    }
    catch (\Exception) {
      $this->state->set(self::STATE_NEXT_CRON_DATE, self::INITIAL_CRON_DATE);
    }
  }

  /**
   * Records one failed cron discovery attempt for the provided date.
   */
  private function recordCronFailure(string $date): int {
    $failedDate = trim((string) $this->state->get(self::STATE_CRON_FAILURE_DATE, ''));
    $attempts = $failedDate === $date
      ? (int) $this->state->get(self::STATE_CRON_FAILURE_COUNT, 0)
      : 0;

    $attempts++;
    $this->state->set(self::STATE_CRON_FAILURE_DATE, $date);
    $this->state->set(self::STATE_CRON_FAILURE_COUNT, $attempts);

    return $attempts;
  }

  /**
   * Clears any stored cron discovery failure state.
   */
  private function clearCronFailureState(): void {
    $this->state->delete(self::STATE_CRON_FAILURE_DATE);
    $this->state->delete(self::STATE_CRON_FAILURE_COUNT);
  }

  /**
   * Stores the source keys discovered for one Gregorian date.
   *
   * @param string $date
   *   Gregorian date in YYYY-MM-DD form.
   * @param array<string, mixed> $dayData
   *   Fresh or cached calendar payload.
   */
  private function storeSourceSnapshot(string $date, array $dayData): void {
    $snapshot = $this->sourceExtractor->extractSourceSnapshot($dayData);
    $this->storeSourceSnapshotData($date, $snapshot);
  }

  /**
   * Stores one date's normalized source snapshot and indexes its date.
   *
   * @param string $date
   *   Gregorian date in YYYY-MM-DD form.
   * @param array<string, array{source_type: string, source_id: string, icons: array<int, string>}> $snapshot
   *   Source snapshots keyed by source type and ID.
   */
  private function storeSourceSnapshotData(string $date, array $snapshot): void {
    ksort($snapshot);
    $this->state->set(self::STATE_SOURCE_SNAPSHOT_PREFIX . $date, $snapshot);

    $dates = $this->state->get(self::STATE_SOURCE_SNAPSHOT_DATES, []);
    $dates = is_array($dates) ? $dates : [];
    $dates[$date] = TRUE;
    ksort($dates);
    $this->state->set(self::STATE_SOURCE_SNAPSHOT_DATES, $dates);
  }

  /**
   * Loads the source snapshot previously discovered for one Gregorian date.
   *
   * @return array<string, array{source_type: string, source_id: string, icons: array<int, string>}>
   *   Stored source snapshot.
   */
  private function loadSourceSnapshot(string $date): array {
    $snapshot = $this->state->get(self::STATE_SOURCE_SNAPSHOT_PREFIX . $date, []);
    if (!is_array($snapshot)) {
      return [];
    }

    return array_filter(
      $snapshot,
      static fn (mixed $source): bool => is_array($source)
        && isset($source['source_type'], $source['source_id'], $source['icons'])
        && is_array($source['icons']),
    );
  }

  /**
   * Loads and merges every stored date snapshot except the selected date.
   *
   * @return array<string, array{source_type: string, source_id: string, icons: array<int, string>}>
   *   Aggregate snapshot still referenced by other dates.
   */
  private function loadOtherDatesSnapshot(string $excludedDate): array {
    $dates = $this->state->get(self::STATE_SOURCE_SNAPSHOT_DATES, []);
    if (!is_array($dates)) {
      return [];
    }

    $snapshots = [];
    foreach (array_keys($dates) as $date) {
      if (is_string($date) && $date !== $excludedDate) {
        $snapshots[] = $this->loadSourceSnapshot($date);
      }
    }

    return $this->mergeSourceSnapshots(...$snapshots);
  }

  /**
   * Merges source snapshots while retaining every referenced icon delta.
   *
   * @param array<string, array{source_type: string, source_id: string, icons: array<int, string>}> ...$snapshots
   *   Source snapshots to merge.
   *
   * @return array<string, array{source_type: string, source_id: string, icons: array<int, string>}>
   *   Aggregate source snapshot.
   */
  private function mergeSourceSnapshots(array ...$snapshots): array {
    $merged = [];
    foreach ($snapshots as $snapshot) {
      foreach ($snapshot as $sourceKey => $source) {
        if (!isset($merged[$sourceKey])) {
          $merged[$sourceKey] = $source;
          continue;
        }

        $merged[$sourceKey]['icons'] = $source['icons'] + $merged[$sourceKey]['icons'];
        ksort($merged[$sourceKey]['icons']);
      }
    }
    ksort($merged);

    return $merged;
  }

  /**
   * Removes all per-date source snapshots during a hard reset.
   */
  private function clearSourceSnapshots(): void {
    $dates = $this->state->get(self::STATE_SOURCE_SNAPSHOT_DATES, []);
    if (is_array($dates)) {
      foreach (array_keys($dates) as $date) {
        if (is_string($date)) {
          $this->state->delete(self::STATE_SOURCE_SNAPSHOT_PREFIX . $date);
        }
      }
    }

    $this->state->delete(self::STATE_SOURCE_SNAPSHOT_DATES);
  }

  /**
   * Validates a Gregorian date string.
   */
  private function isValidGregorianDate(string $date): bool {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
      return FALSE;
    }

    [$year, $month, $day] = array_map('intval', explode('-', $date));
    return checkdate($month, $day, $year);
  }

  /**
   * Validates a Gregorian month supported by the calendar API.
   */
  private function isValidGregorianMonth(int $year, int $month): bool {
    return $year >= CalendarApiService::MIN_YEAR
      && $year <= CalendarApiService::MAX_YEAR
      && checkdate($month, 1, $year);
  }

}
