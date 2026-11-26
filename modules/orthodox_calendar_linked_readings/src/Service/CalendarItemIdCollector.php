<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar_linked_readings\Service;

/**
 * Collects opaque calendar item identifiers in API display order.
 */
final class CalendarItemIdCollector {

  /**
   * Returns distinct saint and event IDs in their first-seen order.
   *
   * @param array<string, mixed> $dayData
   *   A calendar API day payload.
   *
   * @return array<int, string>
   *   Opaque item IDs.
   */
  public function collect(array $dayData): array {
    $ids = [];
    foreach (['saints', 'events'] as $collection) {
      foreach ($dayData[$collection] ?? [] as $item) {
        if (!is_array($item)) {
          continue;
        }
        $id = trim((string) ($item['id'] ?? ''));
        if ($id !== '' && !isset($ids[$id])) {
          $ids[$id] = $id;
        }
      }
    }
    return array_values($ids);
  }

}
