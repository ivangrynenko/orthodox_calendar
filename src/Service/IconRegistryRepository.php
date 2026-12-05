<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Statement\FetchAs;

/**
 * Persists icon registry state in the database.
 *
 * @SuppressWarnings(PHPMD.TooManyPublicMethods)
 */
class IconRegistryRepository {

  public const ICON_CACHE_TAG = 'orthodox_calendar:icons';

  /**
   * Constructs a repository instance.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly TimeInterface $time,
  ) {}

  /**
   * Loads one registry row by source key.
   *
   * @return array<string, mixed>|null
   *   The row or NULL when absent.
   */
  public function find(string $sourceType, string $sourceId, int $iconDelta = 0): ?array {
    $record = $this->database->select('orthodox_calendar_icon_registry', 'r')
      ->fields('r')
      ->condition('source_type', $sourceType)
      ->condition('source_id', $sourceId)
      ->condition('icon_delta', $iconDelta)
      ->execute()
      ->fetchAssoc();

    return is_array($record) ? $record : NULL;
  }

  /**
   * Loads all registry rows for one source, ordered by icon delta.
   *
   * @return array<int, array<string, mixed>>
   *   Registry rows.
   */
  public function findBySource(string $sourceType, string $sourceId): array {
    return $this->database->select('orthodox_calendar_icon_registry', 'r')
      ->fields('r')
      ->condition('source_type', $sourceType)
      ->condition('source_id', $sourceId)
      ->orderBy('icon_delta', 'ASC')
      ->execute()
      ->fetchAll(FetchAs::Associative);
  }

  /**
   * Upserts discovered icon metadata.
   *
   * @return array{row: array<string, mixed>, created: bool, remote_changed: bool}
   *   Upsert result details.
   */
  public function upsertDiscovered(
    string $sourceType,
    string $sourceId,
    int $iconDelta,
    ?string $label,
    string $remoteUrl,
    string $localUri,
    string $relativeLocalUrl,
  ): array {
    $existing = $this->find($sourceType, $sourceId, $iconDelta);
    $now = $this->time->getRequestTime();

    if ($existing === NULL) {
      $id = $this->database->insert('orthodox_calendar_icon_registry')
        ->fields([
          'source_type' => $sourceType,
          'source_id' => $sourceId,
          'icon_delta' => $iconDelta,
          'label' => $label,
          'remote_url' => $remoteUrl,
          'relative_local_url' => $relativeLocalUrl,
          'local_uri' => $localUri,
          'status' => IconSyncStatus::DISCOVERED,
          'attempt_count' => 0,
          'last_error' => NULL,
          'last_seen_at' => $now,
          'last_attempted_at' => NULL,
          'last_success_at' => NULL,
          'created_at' => $now,
          'updated_at' => $now,
        ])
        ->execute();

      return [
        'row' => $this->find($sourceType, $sourceId, $iconDelta) ?? ['id' => $id],
        'created' => TRUE,
        'remote_changed' => FALSE,
      ];
    }

    $remoteChanged = (string) ($existing['remote_url'] ?? '') !== $remoteUrl
      || (string) ($existing['local_uri'] ?? '') !== $localUri
      || (string) ($existing['relative_local_url'] ?? '') !== $relativeLocalUrl;

    $fields = [
      'label' => $label,
      'remote_url' => $remoteUrl,
      'relative_local_url' => $relativeLocalUrl,
      'local_uri' => $localUri,
      'last_seen_at' => $now,
      'updated_at' => $now,
    ];

    if ($remoteChanged) {
      $fields['status'] = IconSyncStatus::DISCOVERED;
      $fields['last_error'] = NULL;
    }

    $this->database->update('orthodox_calendar_icon_registry')
      ->fields($fields)
      ->condition('id', (int) $existing['id'])
      ->execute();

    return [
      'row' => $this->find($sourceType, $sourceId, $iconDelta) ?? $existing,
      'created' => FALSE,
      'remote_changed' => $remoteChanged,
    ];
  }

  /**
   * Marks a registry row as queued.
   */
  public function markQueued(string $sourceType, string $sourceId, ?int $iconDelta = NULL): void {
    $this->updateStatus($sourceType, $sourceId, IconSyncStatus::QUEUED, ['last_error' => NULL], $iconDelta);
  }

  /**
   * Marks a registry row as processing.
   */
  public function markProcessing(string $sourceType, string $sourceId, int $iconDelta): void {
    $attemptCount = (int) $this->database->select('orthodox_calendar_icon_registry', 'r')
      ->fields('r', ['attempt_count'])
      ->condition('source_type', $sourceType)
      ->condition('source_id', $sourceId)
      ->condition('icon_delta', $iconDelta)
      ->execute()
      ->fetchField();

    $this->updateStatus($sourceType, $sourceId, IconSyncStatus::PROCESSING, [
      'last_attempted_at' => $this->time->getRequestTime(),
      'attempt_count' => $attemptCount + 1,
      'last_error' => NULL,
    ], $iconDelta);
  }

  /**
   * Marks a registry row as ready.
   */
  public function markReady(string $sourceType, string $sourceId, int $iconDelta): void {
    $now = $this->time->getRequestTime();
    $this->updateStatus($sourceType, $sourceId, IconSyncStatus::READY, [
      'last_error' => NULL,
      'last_success_at' => $now,
      'updated_at' => $now,
    ], $iconDelta);
  }

  /**
   * Marks a registry row as failed.
   */
  public function markFailed(string $sourceType, string $sourceId, int $iconDelta, string $message): void {
    $this->updateStatus($sourceType, $sourceId, IconSyncStatus::FAILED, [
      'last_error' => mb_substr($message, 0, 65535),
    ], $iconDelta);
  }

  /**
   * Marks a registry row as missing its local file.
   */
  public function markMissingLocal(string $sourceType, string $sourceId, int $iconDelta, string $message = 'Local file is missing.'): void {
    $this->updateStatus($sourceType, $sourceId, IconSyncStatus::MISSING_LOCAL, [
      'last_error' => $message,
    ], $iconDelta);
  }

  /**
   * Returns summary counts grouped by status.
   *
   * @return array<string, int>
   *   Counts keyed by status.
   */
  public function getSummaryCounts(): array {
    $counts = array_fill_keys(IconSyncStatus::ALL, 0);
    $query = $this->database->select('orthodox_calendar_icon_registry', 'r');
    $query->addField('r', 'status');
    $query->addExpression('COUNT(*)', 'count');
    $query->groupBy('status');

    foreach ($query->execute()->fetchAllAssoc('status') as $status => $row) {
      $counts[$status] = (int) $row->count;
    }

    return $counts;
  }

  /**
   * Loads all registered icons for requeue-all operations.
   *
   * @return array<int, array{source_type: string, source_id: string}>
   *   Registry keys.
   */
  public function loadAllRegistryKeys(): array {
    return $this->database->select('orthodox_calendar_icon_registry', 'r')
      ->fields('r', ['source_type', 'source_id'])
      ->distinct()
      ->orderBy('source_type', 'ASC')
      ->orderBy('source_id', 'ASC')
      ->execute()
      ->fetchAll(FetchAs::Associative);
  }

  /**
   * Loads the location fields of every registry row.
   *
   * @return array<int, array<string, mixed>>
   *   Rows with id, source key, remote URL, local URI and status.
   */
  public function loadAllLocations(): array {
    return $this->database->select('orthodox_calendar_icon_registry', 'r')
      ->fields('r', [
        'id',
        'source_type',
        'source_id',
        'icon_delta',
        'remote_url',
        'local_uri',
        'status',
      ])
      ->orderBy('id', 'ASC')
      ->execute()
      ->fetchAll(FetchAs::Associative);
  }

  /**
   * Updates the stored local location of one registry row.
   */
  public function updateLocation(int $id, string $localUri, string $relativeLocalUrl): void {
    $this->database->update('orthodox_calendar_icon_registry')
      ->fields([
        'local_uri' => $localUri,
        'relative_local_url' => $relativeLocalUrl,
        'updated_at' => $this->time->getRequestTime(),
      ])
      ->condition('id', $id)
      ->execute();
  }

  /**
   * Deletes one registry row by source key.
   */
  public function delete(string $sourceType, string $sourceId, int $iconDelta): bool {
    return (bool) $this->database->delete('orthodox_calendar_icon_registry')
      ->condition('source_type', $sourceType)
      ->condition('source_id', $sourceId)
      ->condition('icon_delta', $iconDelta)
      ->execute();
  }

  /**
   * Updates one registry row status.
   */
  private function updateStatus(string $sourceType, string $sourceId, string $status, array $fields = [], ?int $iconDelta = NULL): void {
    $fields += [
      'status' => $status,
      'updated_at' => $this->time->getRequestTime(),
    ];

    $query = $this->database->update('orthodox_calendar_icon_registry')
      ->fields($fields)
      ->condition('source_type', $sourceType)
      ->condition('source_id', $sourceId);

    if ($iconDelta !== NULL) {
      $query->condition('icon_delta', $iconDelta);
    }

    $query->execute();
  }

}
