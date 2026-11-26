<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Plugin\QueueWorker;

use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\orthodox_calendar\Service\IconDownloadManager;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Processes queued Orthodox Calendar icon downloads.
 */
#[QueueWorker(
  id: "orthodox_calendar_icon_sync",
  title: new TranslatableMarkup("Orthodox Calendar icon sync"),
)]
final class OrthodoxCalendarIconSyncQueueWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  public const QUEUE_NAME = 'orthodox_calendar_icon_sync';

  /**
   * Constructs the queue worker.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    private readonly IconDownloadManager $downloadManager,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('orthodox_calendar.icon_download_manager'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function processItem($data): void {
    if (!is_array($data) || empty($data['source_type']) || empty($data['source_id']) || !isset($data['icon_delta'])) {
      return;
    }

    $this->downloadManager->processQueuedItem(
      (string) $data['source_type'],
      (string) $data['source_id'],
      (int) $data['icon_delta'],
    );
  }

}
