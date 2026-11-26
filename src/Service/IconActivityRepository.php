<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Statement\FetchAs;

/**
 * Stores icon sync activity rows.
 */
class IconActivityRepository {

  /**
   * Constructs the activity repository.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly TimeInterface $time,
  ) {}

  /**
   * Adds one activity record.
   *
   * @param string $eventType
   *   The activity event type.
   * @param string $message
   *   Human-readable log message.
   * @param string|null $status
   *   Optional registry status associated with the event.
   * @param string|null $sourceType
   *   Optional icon source type.
   * @param string|null $sourceId
   *   Optional icon source ID.
   * @param array<string, mixed> $context
   *   Additional context payload.
   */
  public function log(
    string $eventType,
    string $message,
    ?string $status = NULL,
    ?string $sourceType = NULL,
    ?string $sourceId = NULL,
    array $context = [],
  ): void {
    $this->database->insert('orthodox_calendar_icon_activity')
      ->fields([
        'source_type' => $sourceType,
        'source_id' => $sourceId,
        'event_type' => $eventType,
        'status' => $status,
        'message' => $message,
        'context' => $context !== [] ? json_encode($context, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE) : NULL,
        'created_at' => $this->time->getRequestTime(),
      ])
      ->execute();
  }

  /**
   * Loads recent activity rows.
   *
   * @return array<int, array<string, mixed>>
   *   Activity rows.
   */
  public function getRecentActivity(array $filters = [], int $limit = 100): array {
    $query = $this->database->select('orthodox_calendar_icon_activity', 'a')
      ->fields('a')
      ->orderBy('id', 'DESC')
      ->range(0, $limit);

    if (!empty($filters['status'])) {
      $query->condition('status', (string) $filters['status']);
    }
    if (!empty($filters['event_type'])) {
      $query->condition('event_type', (string) $filters['event_type']);
    }

    return $query->execute()->fetchAll(FetchAs::Associative);
  }

  /**
   * Deletes activity older than the configured threshold.
   *
   * @return int
   *   Number of deleted rows.
   */
  public function pruneOlderThan(int $timestamp): int {
    return $this->database->delete('orthodox_calendar_icon_activity')
      ->condition('created_at', $timestamp, '<')
      ->execute();
  }

  /**
   * Truncates the activity log table.
   */
  public function truncateActivity(): void {
    $this->database->truncate('orthodox_calendar_icon_activity')->execute();
  }

}
