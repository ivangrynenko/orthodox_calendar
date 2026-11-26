<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar_algolia\Service;

use Drupal\Core\Database\Connection;

/**
 * Database-backed manifest storage for calendar Algolia sync.
 */
final class DatabaseCalendarAlgoliaStateRepository implements CalendarAlgoliaStateRepositoryInterface {

  private const TABLE = 'orthodox_calendar_algolia_manifest';

  /**
   * Creates a new database repository.
   */
  public function __construct(
    private readonly Connection $database,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function loadAllByPageKey(): array {
    $records = [];
    $result = $this->database->select(self::TABLE, 'm')
      ->fields('m')
      ->execute();

    foreach ($result as $row) {
      $records[$row->page_key] = [
        'page_key' => $row->page_key,
        'content_hash' => $row->content_hash,
        'object_ids' => json_decode($row->object_ids_json, TRUE, 512, \JSON_THROW_ON_ERROR),
        'doc_type' => $row->doc_type,
        'route_path' => $row->route_path,
        'source_date' => $row->source_date,
        'saint_id' => $row->saint_id ?: NULL,
        'last_seen_at' => (int) $row->last_seen_at,
      ];
    }

    return $records;
  }

  /**
   * {@inheritdoc}
   */
  public function save(array $manifest): void {
    $this->database->merge(self::TABLE)
      ->key('page_key', (string) $manifest['page_key'])
      ->fields([
        'content_hash' => $manifest['content_hash'],
        'object_ids_json' => json_encode($manifest['object_ids'], \JSON_THROW_ON_ERROR),
        'doc_type' => $manifest['doc_type'],
        'route_path' => $manifest['route_path'],
        'source_date' => $manifest['source_date'],
        'saint_id' => $manifest['saint_id'],
        'last_seen_at' => $manifest['last_seen_at'],
      ])
      ->execute();
  }

  /**
   * {@inheritdoc}
   */
  public function delete(string $pageKey): void {
    $this->database->delete(self::TABLE)
      ->condition('page_key', $pageKey)
      ->execute();
  }

}
