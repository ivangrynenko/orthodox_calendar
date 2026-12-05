<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Statement\FetchAs;

/**
 * Persists staged UI batch items.
 */
class IconStagingRepository {

  /**
   * Constructs the staging repository.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly TimeInterface $time,
  ) {}

  /**
   * Inserts staged rows for one batch.
   *
   * @param string $batchId
   *   The generated batch identifier.
   * @param array<int, array{operation: string, payload: array<string, mixed>}> $items
   *   Staged operations.
   */
  public function stage(string $batchId, array $items): void {
    if ($items === []) {
      return;
    }

    $insert = $this->database->insert('orthodox_calendar_icon_staging')
      ->fields(['batch_id', 'operation', 'payload', 'processed', 'created_at']);

    $now = $this->time->getRequestTime();
    foreach ($items as $item) {
      $insert->values([
        $batchId,
        $item['operation'],
        json_encode($item['payload'], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE),
        0,
        $now,
      ]);
    }
    $insert->execute();
  }

  /**
   * Loads pending items for a batch.
   *
   * @return array<int, array<string, mixed>>
   *   Pending stage rows.
   */
  public function loadPending(string $batchId, int $limit): array {
    return $this->database->select('orthodox_calendar_icon_staging', 's')
      ->fields('s')
      ->condition('batch_id', $batchId)
      ->condition('processed', 0)
      ->orderBy('id', 'ASC')
      ->range(0, $limit)
      ->execute()
      ->fetchAll(FetchAs::Associative);
  }

  /**
   * Counts all staged rows for a batch.
   */
  public function countAll(string $batchId): int {
    return (int) $this->database->select('orthodox_calendar_icon_staging', 's')
      ->condition('batch_id', $batchId)
      ->countQuery()
      ->execute()
      ->fetchField();
  }

  /**
   * Counts processed staged rows for a batch.
   */
  public function countProcessed(string $batchId): int {
    return (int) $this->database->select('orthodox_calendar_icon_staging', 's')
      ->condition('batch_id', $batchId)
      ->condition('processed', 1)
      ->countQuery()
      ->execute()
      ->fetchField();
  }

  /**
   * Marks staged rows as processed.
   *
   * @param array<int, int> $ids
   *   Staging row IDs.
   */
  public function markProcessed(array $ids): void {
    if ($ids === []) {
      return;
    }

    $this->database->update('orthodox_calendar_icon_staging')
      ->fields(['processed' => 1])
      ->condition('id', $ids, 'IN')
      ->execute();
  }

  /**
   * Removes rows for one completed batch.
   */
  public function deleteBatch(string $batchId): void {
    $this->database->delete('orthodox_calendar_icon_staging')
      ->condition('batch_id', $batchId)
      ->execute();
  }

  /**
   * Truncates the staging table.
   */
  public function truncateStaging(): void {
    $this->database->truncate('orthodox_calendar_icon_staging')->execute();
  }

}
