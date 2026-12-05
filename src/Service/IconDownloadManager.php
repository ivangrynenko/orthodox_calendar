<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Service;

use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use GuzzleHttp\ClientInterface;
use Psr\Log\LoggerInterface;
use Psr\Http\Message\StreamInterface;

/**
 * Handles queued icon downloads.
 */
final readonly class IconDownloadManager {

  /**
   * Maximum accepted icon payload size.
   */
  private const MAX_ICON_BYTES = 8 * 1024 * 1024;

  /**
   * Image MIME types accepted from the calendar API.
   */
  private const ALLOWED_IMAGE_MIME_TYPES = [
    'image/gif',
    'image/jpeg',
    'image/png',
    'image/webp',
  ];

  /**
   * Logger channel for icon sync events.
   */
  private LoggerInterface $logger;

  /**
   * Constructs the download manager.
   */
  public function __construct(
    private ClientInterface $httpClient,
    private IconRegistryRepository $registryRepository,
    private IconActivityRepository $activityRepository,
    private IconPathResolver $pathResolver,
    LoggerChannelFactoryInterface $loggerFactory,
    private CacheTagsInvalidatorInterface $cacheTagsInvalidator,
    private ?ConfigFactoryInterface $configFactory = NULL,
  ) {
    $this->logger = $loggerFactory->get('orthodox_calendar');
  }

  /**
   * Processes one queued icon.
   *
   * @SuppressWarnings(PHPMD.CyclomaticComplexity)
   * @SuppressWarnings(PHPMD.NPathComplexity)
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
      if (!$this->remoteUrlIsAllowed($remoteUrl)) {
        throw new \RuntimeException('Icon URL is outside the configured calendar API.');
      }

      $response = $this->httpClient->request('GET', $remoteUrl, [
        'allow_redirects' => FALSE,
        'connect_timeout' => 5,
        'http_errors' => FALSE,
        'stream' => TRUE,
        'timeout' => 20,
      ]);
      $statusCode = $response->getStatusCode();
      if ($statusCode >= 400) {
        throw new \RuntimeException(sprintf('Icon download failed with HTTP %d.', $statusCode));
      }

      $contentLength = (int) $response->getHeaderLine('Content-Length');
      if ($contentLength > self::MAX_ICON_BYTES) {
        throw new \RuntimeException('Icon download exceeds the maximum size.');
      }

      $contentType = mb_strtolower(trim(explode(
        ';',
        $response->getHeaderLine('Content-Type'),
      )[0]));
      if (!in_array($contentType, self::ALLOWED_IMAGE_MIME_TYPES, TRUE)) {
        throw new \RuntimeException('Icon response has an unsupported content type.');
      }

      $contents = $this->readBoundedBody($response->getBody());
      if ($contents === '') {
        throw new \RuntimeException('Icon download returned an empty body.');
      }

      $imageInfo = getimagesizefromstring($contents);
      $detectedMime = is_array($imageInfo)
        ? mb_strtolower($imageInfo['mime'])
        : '';
      if (
        !in_array($detectedMime, self::ALLOWED_IMAGE_MIME_TYPES, TRUE)
        || $detectedMime !== $contentType
      ) {
        throw new \RuntimeException('Icon response is not a valid image.');
      }

      $this->pathResolver->saveFile($localUri, $contents);
      $this->registryRepository->markReady($sourceType, $sourceId, $iconDelta);
      $this->activityRepository->log('sync_ready', 'Icon downloaded successfully.', IconSyncStatus::READY, $sourceType, $sourceId, ['icon_delta' => $iconDelta]);
      $this->cacheTagsInvalidator->invalidateTags([IconRegistryRepository::ICON_CACHE_TAG]);
    }
    catch (\Throwable $throwable) {
      $message = $throwable->getMessage();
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

  /**
   * Returns TRUE for same-host calendar icon URLs only.
   *
   * @SuppressWarnings(PHPMD.CyclomaticComplexity)
   */
  private function remoteUrlIsAllowed(string $remoteUrl): bool {
    if (filter_var($remoteUrl, FILTER_VALIDATE_URL) === FALSE) {
      return FALSE;
    }

    $parts = parse_url($remoteUrl);
    if (!is_array($parts)) {
      return FALSE;
    }

    $configuredApiUrl = (string) ($this->configFactory
      ?->get('orthodox_calendar.settings')
        ->get('api_url') ?: 'https://api.ispovednik.org');
    $allowedParts = parse_url($configuredApiUrl);
    if (!is_array($allowedParts)) {
      return FALSE;
    }

    $allowedScheme = mb_strtolower((string) ($allowedParts['scheme'] ?? ''));
    $allowedHost = mb_strtolower((string) ($allowedParts['host'] ?? ''));
    $allowedPort = (int) ($allowedParts['port'] ?? 443);
    $allowedBasePath = rtrim((string) ($allowedParts['path'] ?? ''), '/');
    $allowedIconPath = $allowedBasePath . '/images/icons/';
    $remoteHost = mb_strtolower((string) ($parts['host'] ?? ''));
    $remotePort = (int) ($parts['port'] ?? 443);

    return $allowedScheme === 'https'
      && mb_strtolower((string) ($parts['scheme'] ?? '')) === $allowedScheme
      && $allowedHost !== ''
      && hash_equals($allowedHost, $remoteHost)
      && $allowedPort === $remotePort
      && $this->hostResolvesPublicly($remoteHost)
      && !isset($parts['user'], $parts['pass'])
      && str_starts_with((string) ($parts['path'] ?? ''), $allowedIconPath);
  }

  /**
   * Returns TRUE when every resolved destination is a public address.
   */
  private function hostResolvesPublicly(string $host): bool {
    if (filter_var($host, FILTER_VALIDATE_IP) !== FALSE) {
      return filter_var(
        $host,
        FILTER_VALIDATE_IP,
        FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
      ) !== FALSE;
    }

    $records = dns_get_record($host, DNS_A | DNS_AAAA);
    if ($records === FALSE || $records === []) {
      return FALSE;
    }

    foreach ($records as $record) {
      $address = (string) ($record['ip'] ?? $record['ipv6'] ?? '');
      if (
        $address === ''
        || filter_var(
          $address,
          FILTER_VALIDATE_IP,
          FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
        ) === FALSE
      ) {
        return FALSE;
      }
    }

    return TRUE;
  }

  /**
   * Reads a response body without allowing unbounded memory usage.
   */
  private function readBoundedBody(StreamInterface $body): string {
    $contents = '';

    while (!$body->eof()) {
      $remaining = self::MAX_ICON_BYTES - strlen($contents);
      if ($remaining <= 0) {
        throw new \RuntimeException('Icon download exceeds the maximum size.');
      }

      $chunk = $body->read(min(8192, $remaining + 1));
      $contents .= $chunk;
      if (strlen($contents) > self::MAX_ICON_BYTES) {
        throw new \RuntimeException('Icon download exceeds the maximum size.');
      }
    }

    return $contents;
  }

}
