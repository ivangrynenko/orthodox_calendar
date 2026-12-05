<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Service;

use Drupal\Core\Batch\BatchBuilder;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * Creates and executes batch operations for icon sync UI actions.
 *
 * @SuppressWarnings(PHPMD.TooManyPublicMethods)
 */
final class IconBatchManager {

  use StringTranslationTrait;

  /**
   * Constructs the batch manager.
   */
  public function __construct(
    private readonly IconStagingRepository $stagingRepository,
    private readonly IconRegistryRepository $registryRepository,
    private readonly IconQueueProcessor $queueProcessor,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly MessengerInterface $messenger,
  ) {}

  /**
   * Starts a batch for today's discovery.
   */
  public function startTodayBatch(): void {
    $timezoneName = $this->configFactory->get('system.date')->get('timezone.default');
    $timezone = new \DateTimeZone(is_string($timezoneName) && $timezoneName !== ''
      ? $timezoneName
      : 'UTC');
    $today = new \DateTimeImmutable('today', $timezone);
    $this->startBatch(
      $this->t('Queue icon discovery for today'),
      [
        [
          'operation' => 'discover_day',
          'payload' => [
            'date' => $today->format('Y-m-d'),
            'force_refresh' => TRUE,
          ],
        ],
      ],
    );
  }

  /**
   * Starts a batch for a single day.
   */
  public function startDayBatch(string $date): void {
    $this->startBatch(
      $this->t('Queue icon discovery for @date', ['@date' => $date]),
      [
        [
          'operation' => 'discover_day',
          'payload' => [
            'date' => $date,
            'force_refresh' => TRUE,
          ],
        ],
      ],
    );
  }

  /**
   * Starts a batch for a month discovery sweep.
   */
  public function startMonthBatch(int $year, int $month): void {
    $days = $this->getDaysInMonth($year, $month);
    $items = [];
    for ($day = 1; $day <= $days; $day++) {
      $items[] = [
        'operation' => 'discover_day',
        'payload' => [
          'date' => sprintf('%04d-%02d-%02d', $year, $month, $day),
          'force_refresh' => TRUE,
        ],
      ];
    }

    $this->startBatch(
      $this->t('Queue icon discovery for @year-@month', [
        '@year' => sprintf('%04d', $year),
        '@month' => sprintf('%02d', $month),
      ]),
      $items,
    );
  }

  /**
   * Starts a batch that purges removed icons for one day.
   */
  public function startPurgeRemovedDayBatch(string $date): void {
    $this->startBatch(
      $this->t('Purge icons removed from @date', ['@date' => $date]),
      [
        [
          'operation' => 'purge_removed_day',
          'payload' => [
            'date' => $date,
          ],
        ],
      ],
    );
  }

  /**
   * Starts a batch that purges removed icons for one month.
   */
  public function startPurgeRemovedMonthBatch(int $year, int $month): void {
    $days = $this->getDaysInMonth($year, $month);
    $items = [];
    for ($day = 1; $day <= $days; $day++) {
      $items[] = [
        'operation' => 'purge_removed_day',
        'payload' => [
          'date' => sprintf('%04d-%02d-%02d', $year, $month, $day),
        ],
      ];
    }

    $this->startBatch(
      $this->t('Purge icons removed from @year-@month', [
        '@year' => sprintf('%04d', $year),
        '@month' => sprintf('%02d', $month),
      ]),
      $items,
    );
  }

  /**
   * Starts a batch that requeues all registered icons.
   */
  public function startAllBatch(): void {
    $items = [];
    foreach ($this->registryRepository->loadAllRegistryKeys() as $row) {
      $items[] = [
        'operation' => 'requeue_icon',
        'payload' => [
          'source_type' => (string) $row['source_type'],
          'source_id' => (string) $row['source_id'],
        ],
      ];
    }

    if ($items === []) {
      $this->messenger->addWarning($this->t('There are no registered icons to requeue yet. Recheck a day or month first to discover icons.'));
      return;
    }

    $this->startBatch($this->t('Requeue all registered icons'), $items);
  }

  /**
   * Starts a batch that processes the current queue backlog.
   */
  public function startProcessQueueBatch(): void {
    $backlog = $this->queueProcessor->count();
    if ($backlog < 1) {
      $this->messenger->addWarning($this->t('There are no queued icon sync items to process yet. Recheck a day or month first, or wait for discovery to populate the queue.'));
      return;
    }

    $chunk = max(1, (int) ($this->configFactory->get('orthodox_calendar.settings')->get('icon_sync_batch_chunk') ?? 25));
    $items = [];
    $iterations = (int) ceil($backlog / $chunk);
    for ($index = 0; $index < $iterations; $index++) {
      $items[] = [
        'operation' => 'process_queue',
        'payload' => [
          'limit' => $chunk,
        ],
      ];
    }

    $this->startBatch($this->t('Process queued Orthodox Calendar icons'), $items);
  }

  /**
   * Starts a batch that requeues one icon.
   */
  public function startIconBatch(string $sourceType, string $sourceId): void {
    $this->startBatch(
      $this->t('Requeue icon @type:@id', ['@type' => $sourceType, '@id' => $sourceId]),
      [
        [
          'operation' => 'requeue_icon',
          'payload' => [
            'source_type' => $sourceType,
            'source_id' => $sourceId,
          ],
        ],
      ],
    );
  }

  /**
   * Starts a batch that performs a hard reset.
   */
  public function startHardResetBatch(): void {
    $this->startBatch(
      $this->t('Reset all local icon sync state'),
      [
        [
          'operation' => 'hard_reset',
          'payload' => [],
        ],
      ],
    );
  }

  /**
   * Batch callback that processes one staged work unit per request.
   *
   * @SuppressWarnings(PHPMD.CyclomaticComplexity)
   */
  public static function processBatch(string $batchId, array &$context): void {
    /** @var \Drupal\orthodox_calendar\Service\IconStagingRepository $stagingRepository */
    $stagingRepository = call_user_func('Drupal::service', 'orthodox_calendar.icon_staging_repository');
    /** @var \Drupal\orthodox_calendar\Service\IconSyncManager $syncManager */
    $syncManager = call_user_func('Drupal::service', 'orthodox_calendar.icon_sync_manager');
    if (!isset($context['sandbox']['total'])) {
      $context['sandbox']['total'] = $stagingRepository->countAll($batchId);
      $context['results']['title'] = sprintf('orthodox_calendar_icon_batch:%s', $batchId);
    }

    $rows = $stagingRepository->loadPending($batchId, 1);
    if ($rows === []) {
      $context['finished'] = 1;
      $stagingRepository->deleteBatch($batchId);
      return;
    }

    $processedIds = [];
    foreach ($rows as $row) {
      $payload = json_decode((string) ($row['payload'] ?? ''), TRUE) ?: [];
      switch ((string) $row['operation']) {
        case 'discover_day':
          $syncManager->discoverFreshDay((string) ($payload['date'] ?? ''));
          break;

        case 'purge_removed_day':
          $syncManager->purgeRemovedDay((string) ($payload['date'] ?? ''));
          break;

        case 'requeue_icon':
          $syncManager->requeueIcon((string) ($payload['source_type'] ?? ''), (string) ($payload['source_id'] ?? ''));
          break;

        case 'process_queue':
          $syncManager->processQueue((int) ($payload['limit'] ?? 1));
          break;

        case 'hard_reset':
          $syncManager->hardReset();
          break;
      }

      $processedIds[] = (int) $row['id'];
    }

    $stagingRepository->markProcessed($processedIds);
    $processed = $stagingRepository->countProcessed($batchId);
    $total = max(1, (int) $context['sandbox']['total']);
    $context['finished'] = min(1, $processed / $total);
    if ($processed >= $total) {
      $stagingRepository->deleteBatch($batchId);
    }
    $context['message'] = t('Processed @processed of @total icon sync batch items.', [
      '@processed' => $processed,
      '@total' => $total,
    ]);
  }

  /**
   * Batch completion callback.
   */
  public static function finished(bool $success, array $results, array $operations): void {
    unset($results, $operations);
    $messenger = call_user_func('Drupal::messenger');
    if ($success) {
      $messenger->addStatus(t('Icon sync batch completed.'));
      return;
    }

    $messenger->addError(t('Icon sync batch finished with an error.'));
  }

  /**
   * Stages rows and starts a Drupal batch.
   *
   * @param string $title
   *   The batch title shown in the UI.
   * @param array<int, array{operation: string, payload: array<string, mixed>}> $items
   *   Batch work items.
   */
  private function startBatch(string|\Stringable $title, array $items): void {
    $batchId = bin2hex(random_bytes(16));
    $this->stagingRepository->stage($batchId, $items);

    $batch = (new BatchBuilder())
      ->setTitle((string) $title)
      ->setInitMessage($this->t('Preparing icon sync batch...'))
      ->setProgressMessage($this->t('Processed @current out of @total icon sync items.'))
      ->setErrorMessage($this->t('The icon sync batch encountered an error.'))
      ->addOperation([self::class, 'processBatch'], [$batchId])
      ->setFinishCallback([self::class, 'finished'])
      ->toArray();

    batch_set($batch);
  }

  /**
   * Returns the number of days in a Gregorian month without ext/calendar.
   */
  private function getDaysInMonth(int $year, int $month): int {
    $date = new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month));
    return (int) $date->format('t');
  }

}
