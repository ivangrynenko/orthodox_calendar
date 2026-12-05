<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Drush\Commands;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\orthodox_calendar\Service\IconRelocator;
use Drupal\orthodox_calendar\Service\IconSyncManager;
use Drush\Attributes as CLI;
use Drush\Commands\AutowireTrait;
use Drush\Commands\DrushCommands;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Drush commands for Orthodox Calendar icon sync operations.
 *
 * @SuppressWarnings(PHPMD.TooManyPublicMethods)
 */
final class OrthodoxCalendarIconSyncCommands extends DrushCommands {

  use AutowireTrait;

  /**
   * Constructs the command handler.
   *
   * @param \Drupal\orthodox_calendar\Service\IconSyncManager $syncManager
   *   The icon sync manager.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \Drupal\orthodox_calendar\Service\IconRelocator $relocator
   *   The icon relocator.
   */
  public function __construct(
    #[Autowire(service: 'orthodox_calendar.icon_sync_manager')]
    private readonly IconSyncManager $syncManager,
    #[Autowire(service: 'config.factory')]
    private readonly ConfigFactoryInterface $configFactory,
    #[Autowire(service: 'datetime.time')]
    private readonly TimeInterface $time,
    #[Autowire(service: 'orthodox_calendar.icon_relocator')]
    private readonly IconRelocator $relocator,
  ) {
    parent::__construct();
  }

  /**
   * Rechecks icons for today.
   */
  #[CLI\Command(name: 'orthodox-calendar:icons-recheck-today')]
  #[CLI\Usage(name: 'drush orthodox-calendar:icons-recheck-today', description: 'Queue icon discovery for the current date.')]
  public function recheckToday(): void {
    $today = (new \DateTimeImmutable('@' . $this->time->getRequestTime()))
      ->setTimezone($this->getSiteTimezone());
    $count = $this->syncManager->discoverDay($today->format('Y-m-d'));
    $this->logger()->success(dt('Queued @count icon sync items for today.', ['@count' => $count]));
  }

  /**
   * Returns the configured site timezone with UTC fallback.
   */
  private function getSiteTimezone(): \DateTimeZone {
    $timezoneName = $this->configFactory->get('system.date')->get('timezone.default');
    try {
      return new \DateTimeZone(is_string($timezoneName) && $timezoneName !== ''
        ? $timezoneName
        : 'UTC');
    }
    catch (\Exception) {
      return new \DateTimeZone('UTC');
    }
  }

  /**
   * Rechecks icons for one day.
   */
  #[CLI\Command(name: 'orthodox-calendar:icons-recheck-day')]
  #[CLI\Argument(name: 'date', description: 'The day to recheck, in YYYY-MM-DD format.')]
  #[CLI\Usage(name: 'drush orthodox-calendar:icons-recheck-day 2026-01-07', description: 'Queue icon discovery for 7 January 2026.')]
  public function recheckDay(string $date): void {
    $count = $this->syncManager->discoverDay($date);
    $this->logger()->success(dt('Queued @count icon sync items for @date.', ['@count' => $count, '@date' => $date]));
  }

  /**
   * Rechecks icons for one month.
   */
  #[CLI\Command(name: 'orthodox-calendar:icons-recheck-month')]
  #[CLI\Argument(name: 'year', description: 'The four digit year.')]
  #[CLI\Argument(name: 'month', description: 'The month number, 1 to 12.')]
  #[CLI\Usage(name: 'drush orthodox-calendar:icons-recheck-month 2026 1', description: 'Queue icon discovery for January 2026.')]
  public function recheckMonth(int $year, int $month): void {
    $count = 0;
    $days = (int) (new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month)))->format('t');
    for ($day = 1; $day <= $days; $day++) {
      $count += $this->syncManager->discoverDay(sprintf('%04d-%02d-%02d', $year, $month, $day));
    }
    $this->logger()->success(dt('Queued @count icon sync items for @year-@month.', [
      '@count' => $count,
      '@year' => sprintf('%04d', $year),
      '@month' => sprintf('%02d', $month),
    ]));
  }

  /**
   * Purges icons removed from one day in the upstream API.
   */
  #[CLI\Command(name: 'orthodox-calendar:icons-purge-removed-day')]
  #[CLI\Argument(name: 'date', description: 'The day to purge, in YYYY-MM-DD format.')]
  #[CLI\Usage(name: 'drush orthodox-calendar:icons-purge-removed-day 2026-01-07', description: 'Purge icons no longer served for 7 January 2026.')]
  public function purgeRemovedDay(string $date): void {
    $deleted = $this->syncManager->purgeRemovedDay($date);
    $this->logger()->success(dt('Purged @count removed icon rows for @date.', [
      '@count' => $deleted,
      '@date' => $date,
    ]));
  }

  /**
   * Purges icons removed from one month in the upstream API.
   */
  #[CLI\Command(name: 'orthodox-calendar:icons-purge-removed-month')]
  #[CLI\Argument(name: 'year', description: 'The four digit year.')]
  #[CLI\Argument(name: 'month', description: 'The month number, 1 to 12.')]
  #[CLI\Usage(name: 'drush orthodox-calendar:icons-purge-removed-month 2026 1', description: 'Purge icons no longer served for January 2026.')]
  public function purgeRemovedMonth(int $year, int $month): void {
    $deleted = $this->syncManager->purgeRemovedMonth($year, $month);
    $this->logger()->success(dt('Purged @count removed icon rows for @year-@month.', [
      '@count' => $deleted,
      '@year' => sprintf('%04d', $year),
      '@month' => sprintf('%02d', $month),
    ]));
  }

  /**
   * Requeues all registered icons.
   */
  #[CLI\Command(name: 'orthodox-calendar:icons-recheck-all')]
  #[CLI\Usage(name: 'drush orthodox-calendar:icons-recheck-all', description: 'Requeue every icon already present in the registry.')]
  public function recheckAll(): void {
    $count = $this->syncManager->requeueAllRegistryIcons();
    $this->logger()->success(dt('Requeued @count registered icon rows.', ['@count' => $count]));
  }

  /**
   * Requeues one known icon.
   */
  #[CLI\Command(name: 'orthodox-calendar:icons-recheck-icon')]
  #[CLI\Argument(name: 'sourceType', description: 'The icon source type, for example saint or feast.')]
  #[CLI\Argument(name: 'sourceId', description: 'The icon source identifier.')]
  #[CLI\Usage(name: 'drush orthodox-calendar:icons-recheck-icon saint 123', description: 'Requeue the registry rows for saint 123.')]
  public function recheckIcon(string $sourceType, string $sourceId): void {
    $success = $this->syncManager->requeueIcon($sourceType, $sourceId);
    if ($success) {
      $this->logger()->success(dt('Requeued @type:@id.', ['@type' => $sourceType, '@id' => $sourceId]));
      return;
    }
    $this->logger()->warning(dt('Registry row @type:@id was not found.', ['@type' => $sourceType, '@id' => $sourceId]));
  }

  /**
   * Processes pending queue items immediately.
   */
  #[CLI\Command(name: 'orthodox-calendar:icons-process-queue')]
  #[CLI\Argument(name: 'limit', description: 'Maximum number of queue items to process.')]
  #[CLI\Usage(name: 'drush orthodox-calendar:icons-process-queue 50', description: 'Process up to 50 queued icon downloads.')]
  public function processQueue(int $limit = 10): void {
    $processed = $this->syncManager->processQueue($limit);
    $this->logger()->success(dt('Processed @count queued icon sync items.', ['@count' => $processed]));
  }

  /**
   * Prunes old activity rows.
   */
  #[CLI\Command(name: 'orthodox-calendar:icons-prune-logs')]
  #[CLI\Usage(name: 'drush orthodox-calendar:icons-prune-logs', description: 'Delete icon sync activity rows older than the configured retention period.')]
  public function pruneLogs(): void {
    $deleted = $this->syncManager->pruneActivity();
    $this->logger()->success(dt('Deleted @count old icon sync activity rows.', ['@count' => $deleted]));
  }

  /**
   * Moves stored icons to the current sha256-suffixed directories.
   *
   * @param array{apply: bool} $options
   *   Command options.
   */
  #[CLI\Command(name: 'orthodox-calendar:icons-relocate')]
  #[CLI\Option(name: 'apply', description: 'Move files and update the registry. Without it the command only reports.')]
  #[CLI\Usage(name: 'drush orthodox-calendar:icons-relocate', description: 'Report which icon files would move.')]
  #[CLI\Usage(name: 'drush orthodox-calendar:icons-relocate --apply', description: 'Move icon files and update their registry rows.')]
  public function relocate(array $options = ['apply' => FALSE]): void {
    $apply = (bool) $options['apply'];
    $counts = $this->relocator->relocate($apply);
    $arguments = [];
    foreach ($counts as $key => $count) {
      $arguments['@' . $key] = $count;
    }
    if (!$apply) {
      $this->logger()->success(dt('Dry run. Checked @checked icon rows: @relocated would move, @missing are missing locally, @unchanged already in place, @skipped without a valid path. Run again with --apply to make the changes.', $arguments));
      return;
    }

    $this->logger()->success(dt('Checked @checked icon rows: @relocated moved, @missing missing locally (marked for download), @failed failed, @unchanged already in place, @skipped without a valid path.', $arguments));
    if ($counts['failed'] > 0) {
      $this->logger()->warning(dt('@count icon files could not be moved; see the file system permissions.', ['@count' => $counts['failed']]));
    }
  }

  /**
   * Resets local files and icon sync database state.
   */
  #[CLI\Command(name: 'orthodox-calendar:icons-hard-reset')]
  #[CLI\Usage(name: 'drush orthodox-calendar:icons-hard-reset', description: 'Delete every downloaded icon file and reset all icon sync database state.')]
  public function hardReset(): void {
    $this->syncManager->hardReset();
    $this->logger()->success(dt('Reset all local Orthodox Calendar icon sync state.'));
  }

}
