<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Service;

use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use GuzzleHttp\ClientInterface;
use Psr\Log\LoggerInterface;

/**
 * Handles queued icon downloads.
 */
final class IconDownloadManager {

  /**
   * Logger channel for icon sync events.
   */
  private readonly LoggerInterface $logger;

  /**
   * Constructs the download manager.
   */
  public function __construct(
    private readonly ClientInterface $httpClient,
    private readonly IconRegistryRepository $registryRepository,
    private readonly IconActivityRepository $activityRepository,
    private readonly IconPathResolver $pathResolver,
    LoggerChannelFactoryInterface $loggerFactory,
    private readonly CacheTagsInvalidatorInterface $cacheTagsInvalidator,
  ) {
    $this->logger = $loggerFactory->get('orthodox_calendar');
  }

  /**
   * Processes one queued icon.
   */
  public function processQueuedItem(string $sourceType, string $sourceId, int $iconDelta): void {
    $row = $this->registryRepository->find($sourceType, $sourceId, $iconDelta);
    if ($row === NULL) {
      $this->activityRepository->log('queue_skip', 'Skipped missing registry row.', NULL, $sourceType, $sourceId, ['icon_delta' => $iconDelta]);
      return;
    }

    $localUri = trim((string) ($row['local_uri'] ?? ''));
    $remoteUrl = trim((string) ($row['remote_url'] ?? ''));
    $status = (string) ($row['status'] ?? '');

    if ($localUri === '' || $remoteUrl === '') {
      $message = 'Registry row is missing local or remote path.';
      $this->registryRepository->markFailed($sourceType, $sourceId, $iconDelta, $message);
      $this->activityRepository->log('sync_failed', $message, IconSyncStatus::FAILED, $sourceType, $sourceId, ['icon_delta' => $iconDelta]);
      return;
    }

    if ($status === IconSyncStatus::READY && $this->pathResolver->fileExists($localUri)) {
      $this->registryRepository->markReady($sourceType, $sourceId, $iconDelta);
      $this->activityRepository->log('sync_ready', 'Local file already exists.', IconSyncStatus::READY, $sourceType, $sourceId, ['icon_delta' => $iconDelta]);
      $this->cacheTagsInvalidator->invalidateTags([IconRegistryRepository::ICON_CACHE_TAG]);
      return;
    }

    $this->registryRepository->markProcessing($sourceType, $sourceId, $iconDelta);
    $this->activityRepository->log('sync_started', 'Started queued icon download.', IconSyncStatus::PROCESSING, $sourceType, $sourceId, ['icon_delta' => $iconDelta]);

    try {
      $response = $this->httpClient->request('GET', $remoteUrl, ['timeout' => 20]);
      $statusCode = (int) $response->getStatusCode();
      if ($statusCode >= 400) {
        throw new \RuntimeException(sprintf('Icon download failed with HTTP %d.', $statusCode));
      }

      $contents = (string) $response->getBody()->getContents();
      if ($contents === '') {
        throw new \RuntimeException('Icon download returned an empty body.');
      }

      $this->pathResolver->saveFile($localUri, $contents);
      $this->registryRepository->markReady($sourceType, $sourceId, $iconDelta);
      $this->activityRepository->log('sync_ready', 'Icon downloaded successfully.', IconSyncStatus::READY, $sourceType, $sourceId, ['icon_delta' => $iconDelta]);
      $this->cacheTagsInvalidator->invalidateTags([IconRegistryRepository::ICON_CACHE_TAG]);
    }
    catch (\Throwable $exception) {
      $message = $exception->getMessage();
      $this->registryRepository->markFailed($sourceType, $sourceId, $iconDelta, $message);
      $this->activityRepository->log('sync_failed', $message, IconSyncStatus::FAILED, $sourceType, $sourceId, ['icon_delta' => $iconDelta]);
      $this->logger->warning(
        'Icon sync failed for {source_type}:{source_id}:{icon_delta}: {message}',
        [
          'source_type' => $sourceType,
          'source_id' => $sourceId,
          'icon_delta' => $iconDelta,
          'message' => $message,
        ],
      );
    }
  }

}
