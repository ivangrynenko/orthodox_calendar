<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Service;

use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Psr\Log\LoggerInterface;

/**
 * Registers discovered icon source rows and queues work when needed.
 *
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity)
 */
final readonly class IconDiscoveryRegistrar {

  private const REGISTRY_LABEL_MAX_LENGTH = 1024;

  /**
   * Logger channel for icon sync operations.
   */
  private LoggerInterface $logger;

  /**
   * Constructs the discovery registrar.
   */
  public function __construct(
    private IconRegistryRepository $registryRepository,
    private IconActivityRepository $activityRepository,
    private IconPathResolver $pathResolver,
    private IconQueueProcessor $queueProcessor,
    private CacheTagsInvalidatorInterface $cacheTagsInvalidator,
    private ?Connection $database,
    LoggerChannelFactoryInterface $loggerFactory,
    private ?ConfigFactoryInterface $configFactory = NULL,
  ) {
    $this->logger = $loggerFactory->get('orthodox_calendar');
  }

  /**
   * Registers one discovered source and queues it if needed.
   *
   * @param array<string, mixed> $item
   *   Normalized discovery item.
   */
  public function register(array $item): bool {
    if (!empty($item['missing_id'])) {
      $this->recordMissingIdAnomaly((string) $item['source_type'], (array) $item['payload']);
      return FALSE;
    }

    $sourceType = (string) $item['source_type'];
    $sourceId = (string) $item['source_id'];
    $iconDelta = (int) ($item['icon_delta'] ?? 0);
    $remoteUrl = (string) $item['remote_url'];

    if (!$this->remoteUrlIsValid($remoteUrl)) {
      $this->recordInvalidRemoteUrl($sourceType, $sourceId, $iconDelta, $remoteUrl);
      return FALSE;
    }

    return $this->registerValidItem($item, $sourceType, $sourceId, $iconDelta, $remoteUrl);
  }

  /**
   * Deletes all local icon files.
   */
  public function deleteAllFiles(): void {
    $this->pathResolver->deleteAllFiles();
  }

  /**
   * Truncates icon registry state.
   */
  public function truncateRegistry(): void {
    $this->database?->truncate('orthodox_calendar_icon_registry')->execute();
  }

  /**
   * Invalidates rendered icon cache entries.
   */
  public function invalidateIconCache(): void {
    $this->cacheTagsInvalidator->invalidateTags([IconRegistryRepository::ICON_CACHE_TAG]);
  }

  /**
   * Returns summary counts grouped by status.
   *
   * @return array<string, int>
   *   Counts keyed by status.
   */
  public function getSummaryCounts(): array {
    return $this->registryRepository->getSummaryCounts();
  }

  /**
   * Loads all registered icon source keys.
   *
   * @return array<int, array{source_type: string, source_id: string}>
   *   Registry keys.
   */
  public function loadAllRegistryKeys(): array {
    return $this->registryRepository->loadAllRegistryKeys();
  }

  /**
   * Requeues one icon from the registry.
   */
  public function requeueIcon(string $sourceType, string $sourceId): bool {
    $rows = $this->registryRepository->findBySource($sourceType, $sourceId);
    if ($rows === []) {
      $this->activityRepository->log('requeue_missing', 'Registry row not found for manual requeue.', NULL, $sourceType, $sourceId);
      return FALSE;
    }

    foreach ($rows as $row) {
      $iconDelta = (int) ($row['icon_delta'] ?? 0);
      $this->registryRepository->markQueued($sourceType, $sourceId, $iconDelta);
      $this->queueProcessor->enqueue($sourceType, $sourceId, $iconDelta);
    }

    $this->activityRepository->log('requeue_icon', 'Registry row requeued manually.', IconSyncStatus::QUEUED, $sourceType, $sourceId);

    return TRUE;
  }

  /**
   * Deletes registered variants that are absent from a fresh source snapshot.
   *
   * @param array<string, array{source_type: string, source_id: string, icons: array<int, string>}> $snapshot
   *   Current source snapshots keyed by source type and ID.
   * @param array<int, string> $previousSourceKeys
   *   Source keys previously recorded for the selected discovery scope.
   *
   * @return int
   *   Number of registry rows removed.
   */
  public function purgeRemovedFromSnapshot(array $snapshot, array $previousSourceKeys = []): int {
    $deleted = 0;

    foreach ($this->buildPurgeSources($snapshot, $previousSourceKeys) as $source) {
      $deleted += $this->purgeRemovedSourceVariants($source);
    }

    if ($deleted > 0) {
      $this->cacheTagsInvalidator->invalidateTags([IconRegistryRepository::ICON_CACHE_TAG]);
    }

    return $deleted;
  }

  /**
   * Builds current sources plus sources removed entirely from the scope.
   *
   * @param array<string, array{source_type: string, source_id: string, icons: array<int, string>}> $snapshot
   *   Current source snapshots.
   * @param array<int, string> $previousSourceKeys
   *   Previously discovered source keys.
   *
   * @return array<string, array{source_type: string, source_id: string, icons: array<int, string>}>
   *   Sources that need registry comparison.
   */
  private function buildPurgeSources(array $snapshot, array $previousSourceKeys): array {
    $sources = [];
    foreach ($snapshot as $source) {
      $sourceType = trim($source['source_type']);
      $sourceId = trim($source['source_id']);
      if ($sourceType !== '' && $sourceId !== '') {
        $sources[$sourceType . ':' . $sourceId] = [
          'source_type' => $sourceType,
          'source_id' => $sourceId,
          'icons' => $source['icons'],
        ];
      }
    }

    foreach (array_unique($previousSourceKeys) as $sourceKey) {
      $removedSource = $this->buildRemovedSource($sourceKey, $sources);
      if ($removedSource !== NULL) {
        $sources[$sourceKey] = $removedSource;
      }
    }

    return $sources;
  }

  /**
   * Builds an empty snapshot for one fully removed source.
   *
   * @param mixed $sourceKey
   *   Previously stored source key.
   * @param array<string, array{source_type: string, source_id: string, icons: array<int, string>}> $currentSources
   *   Current normalized sources.
   *
   * @return array{source_type: string, source_id: string, icons: array<int, string>}|null
   *   Empty removed-source snapshot, or NULL for current or malformed keys.
   */
  private function buildRemovedSource(mixed $sourceKey, array $currentSources): ?array {
    if (!is_string($sourceKey) || isset($currentSources[$sourceKey])) {
      return NULL;
    }

    $parts = explode(':', $sourceKey, 2);
    if (count($parts) !== 2 || trim($parts[0]) === '' || trim($parts[1]) === '') {
      return NULL;
    }

    return [
      'source_type' => trim($parts[0]),
      'source_id' => trim($parts[1]),
      'icons' => [],
    ];
  }

  /**
   * Deletes registry variants absent from one normalized source snapshot.
   *
   * @param array{source_type: string, source_id: string, icons: array<int, string>} $source
   *   Current or fully removed source snapshot.
   *
   * @return int
   *   Number of registry rows removed.
   */
  private function purgeRemovedSourceVariants(array $source): int {
    $sourceType = $source['source_type'];
    $sourceId = $source['source_id'];
    $currentDeltas = array_fill_keys(
      array_map('intval', array_keys($source['icons'])),
      TRUE,
    );
    $deleted = 0;

    foreach ($this->registryRepository->findBySource($sourceType, $sourceId) as $row) {
      $iconDelta = (int) ($row['icon_delta'] ?? 0);
      if (isset($currentDeltas[$iconDelta])) {
        continue;
      }

      $localUri = (string) $row['local_uri'];
      if (!$this->registryRepository->delete($sourceType, $sourceId, $iconDelta)) {
        continue;
      }

      $this->pathResolver->deleteFile($localUri);
      $deleted++;
      $this->activityRepository->log('purged_removed', 'Deleted icon no longer present in fresh API data.', NULL, $sourceType, $sourceId, [
        'icon_delta' => $iconDelta,
      ]);
    }

    return $deleted;
  }

  /**
   * Registers a validated item.
   */
  private function registerValidItem(array $item, string $sourceType, string $sourceId, int $iconDelta, string $remoteUrl): bool {
    $localUri = $this->pathResolver->buildLocalUri($sourceType, $sourceId, $iconDelta, $remoteUrl);
    if ($localUri === NULL) {
      $this->recordInvalidLocalUri($sourceType, $sourceId, $iconDelta, $remoteUrl);
      return FALSE;
    }

    $existing = $this->registryRepository->find($sourceType, $sourceId, $iconDelta);
    $result = $this->registryRepository->upsertDiscovered(
      $sourceType,
      $sourceId,
      $iconDelta,
      $this->normalizeRegistryLabel((string) ($item['label'] ?? '')),
      $remoteUrl,
      $localUri,
      $this->pathResolver->buildRelativeUrl($localUri),
    );

    $this->deleteSupersededLocalFile($existing, $localUri);

    return $this->queueWhenNeeded($sourceType, $sourceId, $iconDelta, $result['row'], $result['created'] || $result['remote_changed']);
  }

  /**
   * Queues a row when its status requires synchronization.
   */
  private function queueWhenNeeded(string $sourceType, string $sourceId, int $iconDelta, array $row, bool $shouldQueue): bool {
    if (($row['status'] ?? NULL) === IconSyncStatus::READY && !$this->pathResolver->fileExists((string) ($row['local_uri'] ?? ''))) {
      $this->registryRepository->markMissingLocal($sourceType, $sourceId, $iconDelta);
      $this->activityRepository->log('missing_local', 'Detected missing local file during discovery.', IconSyncStatus::MISSING_LOCAL, $sourceType, $sourceId, ['icon_delta' => $iconDelta]);
      $shouldQueue = TRUE;
    }

    if (in_array((string) ($row['status'] ?? ''), [
      IconSyncStatus::FAILED,
      IconSyncStatus::DISCOVERED,
      IconSyncStatus::MISSING_LOCAL,
    ], TRUE)) {
      $shouldQueue = TRUE;
    }

    if (!$shouldQueue) {
      $this->activityRepository->log('seen', 'Confirmed already-synced icon during discovery.', (string) ($row['status'] ?? NULL), $sourceType, $sourceId, ['icon_delta' => $iconDelta]);
      return FALSE;
    }

    $this->registryRepository->markQueued($sourceType, $sourceId, $iconDelta);
    $this->queueProcessor->enqueue($sourceType, $sourceId, $iconDelta);
    $this->activityRepository->log('queued', 'Queued icon for background synchronization.', IconSyncStatus::QUEUED, $sourceType, $sourceId, ['icon_delta' => $iconDelta]);
    $this->cacheTagsInvalidator->invalidateTags([IconRegistryRepository::ICON_CACHE_TAG]);

    return TRUE;
  }

  /**
   * Returns TRUE when a discovered remote URL is valid and HTTPS.
   *
   * @SuppressWarnings(PHPMD.CyclomaticComplexity)
   */
  private function remoteUrlIsValid(string $remoteUrl): bool {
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
    $remotePath = (string) ($parts['path'] ?? '');

    return $allowedScheme === 'https'
      && mb_strtolower((string) ($parts['scheme'] ?? '')) === $allowedScheme
      && $allowedHost !== ''
      && hash_equals($allowedHost, $remoteHost)
      && $allowedPort === $remotePort
      && $this->hostResolvesPublicly($remoteHost)
      && !isset($parts['user'], $parts['pass'])
      && str_starts_with($remotePath, $allowedIconPath);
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
   * Deletes the old local file after a remote target changes.
   */
  private function deleteSupersededLocalFile(?array $existing, string $localUri): void {
    if ($existing === NULL || empty($existing['local_uri']) || (string) $existing['local_uri'] === $localUri) {
      return;
    }

    $this->pathResolver->deleteFile((string) $existing['local_uri']);
  }

  /**
   * Normalizes labels for the current icon registry schema.
   */
  private function normalizeRegistryLabel(?string $label): ?string {
    $label = trim((string) $label);
    if ($label === '') {
      return NULL;
    }

    return mb_strlen($label) > self::REGISTRY_LABEL_MAX_LENGTH
      ? mb_substr($label, 0, self::REGISTRY_LABEL_MAX_LENGTH)
      : $label;
  }

  /**
   * Logs an invalid remote URL.
   */
  private function recordInvalidRemoteUrl(string $sourceType, string $sourceId, int $iconDelta, string $remoteUrl): void {
    $message = 'Skipped icon with invalid remote URL.';
    $this->activityRepository->log('invalid_remote_url', $message, IconSyncStatus::FAILED, $sourceType, $sourceId, [
      'remote_url' => $remoteUrl,
      'icon_delta' => $iconDelta,
    ]);
    $this->logger->warning($message . ' Source: {source_type}:{source_id}:{icon_delta}', [
      'source_type' => $sourceType,
      'source_id' => $sourceId,
      'icon_delta' => $iconDelta,
    ]);
  }

  /**
   * Logs an invalid local URI.
   */
  private function recordInvalidLocalUri(string $sourceType, string $sourceId, int $iconDelta, string $remoteUrl): void {
    $this->activityRepository->log('invalid_local_uri', 'Could not build a local destination for the discovered icon.', IconSyncStatus::FAILED, $sourceType, $sourceId, [
      'remote_url' => $remoteUrl,
      'icon_delta' => $iconDelta,
    ]);
  }

  /**
   * Logs an anomaly when the API omits a stable icon ID.
   *
   * @param string $sourceType
   *   The normalized icon source type.
   * @param array<string, mixed> $payload
   *   Raw item payload.
   */
  private function recordMissingIdAnomaly(string $sourceType, array $payload): void {
    $message = sprintf('API returned %s icon data without a stable ID.', $sourceType);
    $this->activityRepository->log('missing_id', $message, IconSyncStatus::FAILED, $sourceType, NULL, ['payload' => $payload]);
    $this->logger->warning($message);
  }

}
