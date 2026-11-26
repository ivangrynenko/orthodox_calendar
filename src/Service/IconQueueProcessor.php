<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Service;

use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Queue\QueueWorkerInterface;
use Drupal\Core\Queue\QueueWorkerManagerInterface;
use Drupal\orthodox_calendar\Plugin\QueueWorker\OrthodoxCalendarIconSyncQueueWorker;
use Psr\Log\LoggerInterface;

/**
 * Queues and processes icon download work items.
 */
class IconQueueProcessor {

  /**
   * Logger channel for queue processing failures.
   *
   * @var \Psr\Log\LoggerInterface
   */
  private readonly LoggerInterface $logger;

  /**
   * Constructs the queue processor.
   */
  public function __construct(
    private readonly QueueFactory $queueFactory,
    private readonly QueueWorkerManagerInterface $queueWorkerManager,
    LoggerChannelFactoryInterface $loggerFactory,
  ) {
    $this->logger = $loggerFactory->get('orthodox_calendar');
  }

  /**
   * Enqueues one source key for processing.
   */
  public function enqueue(string $sourceType, string $sourceId, int $iconDelta): void {
    $queue = $this->queueFactory->get(OrthodoxCalendarIconSyncQueueWorker::QUEUE_NAME);
    $queue->createQueue();
    $queue->createItem([
      'source_type' => $sourceType,
      'source_id' => $sourceId,
      'icon_delta' => $iconDelta,
    ]);
  }

  /**
   * Returns the current queue depth.
   */
  public function count(): int {
    return (int) $this->queueFactory->get(OrthodoxCalendarIconSyncQueueWorker::QUEUE_NAME)->numberOfItems();
  }

  /**
   * Processes up to the requested number of queued items.
   *
   * @return int
   *   Number of processed queue items.
   */
  public function process(int $limit): int {
    $queue = $this->queueFactory->get(OrthodoxCalendarIconSyncQueueWorker::QUEUE_NAME);
    $queue->createQueue();
    $worker = $this->queueWorkerManager->createInstance(OrthodoxCalendarIconSyncQueueWorker::QUEUE_NAME);
    if (!$worker instanceof QueueWorkerInterface) {
      return 0;
    }
    $processed = 0;

    while ($processed < $limit && ($item = $queue->claimItem())) {
      if (!is_object($item)) {
        continue;
      }
      if (!property_exists($item, 'data')) {
        $queue->deleteItem($item);
        continue;
      }

      try {
        $worker->processItem($item->data);
        $queue->deleteItem($item);
        $processed++;
      }
      catch (\Throwable $exception) {
        $this->logger->warning('Queue worker crashed for Orthodox Calendar icon sync: {message}', [
          'message' => $exception->getMessage(),
        ]);
        $queue->releaseItem($item);
        break;
      }
    }

    return $processed;
  }

  /**
   * Deletes all queued icon sync items.
   */
  public function clear(): void {
    $this->queueFactory->get(OrthodoxCalendarIconSyncQueueWorker::QUEUE_NAME)->deleteQueue();
  }

}
