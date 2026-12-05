<?php

declare(strict_types=1);

/**
 * @file
 * Extracts normalized icon source rows from calendar API payloads.
 */

namespace Drupal\orthodox_calendar\Service;

/**
 * Extracts normalized icon source rows from day payloads.
 *
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity)
 */
final class IconSourceExtractor {

  /**
   * Extracts normalized icon sources from one day payload.
   *
   * @param array<string, mixed> $dayData
   *   Day payload.
   *
   * @return array<int, array<string, mixed>>
   *   Discovery items.
   */
  public function extract(array $dayData): array {
    return [
      ...$this->extractTheotokosIcons($dayData['icons_of_theotokos'] ?? []),
      ...$this->extractSaintIcons($dayData['saints'] ?? []),
      ...$this->extractEventIcons($dayData['events'] ?? []),
    ];
  }

  /**
   * Extracts current icon state keyed by source type and ID.
   *
   * Sources without current icon URLs are included with an empty icons list so
   * downstream purge logic can remove previously cached variants.
   *
   * @param array<string, mixed> $dayData
   *   Day payload.
   *
   * @return array<string, array{source_type: string, source_id: string, icons: array<int, string>}>
   *   Current source snapshots keyed by "source_type:source_id".
   */
  public function extractSourceSnapshot(array $dayData): array {
    return [
      ...$this->extractTheotokosIconSnapshots($dayData['icons_of_theotokos'] ?? []),
      ...$this->extractSaintIconSnapshots($dayData['saints'] ?? []),
      ...$this->extractEventIconSnapshots($dayData['events'] ?? []),
    ];
  }

  /**
   * Extracts icon-of-Theotokos source rows.
   *
   * @return array<int, array<string, mixed>>
   *   Discovery items.
   */
  private function extractTheotokosIcons(mixed $icons): array {
    return $this->extractSourceRows($icons, IconSourceType::THEOTOKOS_ICON, 'name');
  }

  /**
   * Extracts saint icon source rows.
   *
   * @return array<int, array<string, mixed>>
   *   Discovery items.
   */
  private function extractSaintIcons(mixed $saints): array {
    return $this->extractSourceRows($saints, IconSourceType::SAINT, 'name');
  }

  /**
   * Extracts supported event icon source rows.
   *
   * @return array<int, array<string, mixed>>
   *   Discovery items.
   */
  private function extractEventIcons(mixed $events): array {
    if (!is_array($events)) {
      return [];
    }

    $items = [];
    foreach ($events as $event) {
      if (!is_array($event) || !$this->eventSupportsFeastCarouselIcons($event)) {
        continue;
      }
      $items = [...$items, ...$this->extractSourceRows([$event], IconSourceType::CALENDAR_EVENT, 'label')];
    }

    return $items;
  }

  /**
   * Extracts icon-of-Theotokos source snapshots.
   *
   * @return array<string, array{source_type: string, source_id: string, icons: array<int, string>}>
   *   Current source snapshots.
   */
  private function extractTheotokosIconSnapshots(mixed $icons): array {
    return $this->extractSourceSnapshots($icons, IconSourceType::THEOTOKOS_ICON);
  }

  /**
   * Extracts saint icon source snapshots.
   *
   * @return array<string, array{source_type: string, source_id: string, icons: array<int, string>}>
   *   Current source snapshots.
   */
  private function extractSaintIconSnapshots(mixed $saints): array {
    return $this->extractSourceSnapshots($saints, IconSourceType::SAINT);
  }

  /**
   * Extracts supported event icon source snapshots.
   *
   * @return array<string, array{source_type: string, source_id: string, icons: array<int, string>}>
   *   Current source snapshots.
   */
  private function extractEventIconSnapshots(mixed $events): array {
    if (!is_array($events)) {
      return [];
    }

    $supported = [];
    foreach ($events as $event) {
      if (!is_array($event) || !$this->eventSupportsFeastCarouselIcons($event)) {
        continue;
      }
      $supported[] = $event;
    }

    return $this->extractSourceSnapshots($supported, IconSourceType::CALENDAR_EVENT);
  }

  /**
   * Extracts current icon snapshots for one payload collection.
   *
   * @return array<string, array{source_type: string, source_id: string, icons: array<int, string>}>
   *   Current source snapshots.
   */
  private function extractSourceSnapshots(mixed $sources, string $sourceType): array {
    if (!is_array($sources)) {
      return [];
    }

    $snapshots = [];
    foreach ($sources as $source) {
      if (!is_array($source)) {
        continue;
      }

      $snapshot = $this->buildSourceSnapshot($source, $sourceType);
      if ($snapshot === NULL) {
        continue;
      }

      $key = $this->buildSourceSnapshotKey($sourceType, $snapshot['source_id']);
      if (!isset($snapshots[$key])) {
        $snapshots[$key] = $snapshot;
        continue;
      }

      $snapshots[$key]['icons'] = $snapshot['icons'] + $snapshots[$key]['icons'];
      ksort($snapshots[$key]['icons']);
    }

    return $snapshots;
  }

  /**
   * Builds current icon state for one API source item.
   *
   * @return array{source_type: string, source_id: string, icons: array<int, string>}|null
   *   Current source snapshot, or NULL when no stable source ID is present.
   */
  private function buildSourceSnapshot(array $source, string $sourceType): ?array {
    $id = trim((string) ($source['id'] ?? ''));
    if ($id === '') {
      return NULL;
    }

    $icons = [];
    foreach ($this->extractRemoteIconVariants($source) as $variant) {
      $icons[(int) $variant['icon_delta']] = (string) $variant['remote_url'];
    }
    ksort($icons);

    return [
      'source_type' => $sourceType,
      'source_id' => $id,
      'icons' => $icons,
    ];
  }

  /**
   * Builds a stable snapshot key.
   */
  private function buildSourceSnapshotKey(string $sourceType, string $sourceId): string {
    return $sourceType . ':' . $sourceId;
  }

  /**
   * Extracts source rows for one payload collection.
   *
   * @return array<int, array<string, mixed>>
   *   Discovery items.
   */
  private function extractSourceRows(mixed $sources, string $sourceType, string $labelKey): array {
    if (!is_array($sources)) {
      return [];
    }

    $items = [];
    foreach ($sources as $source) {
      if (!is_array($source)) {
        continue;
      }
      $items = [...$items, ...$this->buildSourceRows($source, $sourceType, $labelKey)];
    }

    return $items;
  }

  /**
   * Builds source rows for one API source item.
   *
   * @return array<int, array<string, mixed>>
   *   Discovery items.
   */
  private function buildSourceRows(array $source, string $sourceType, string $labelKey): array {
    $id = trim((string) ($source['id'] ?? ''));
    if ($id === '') {
      return [[
        'missing_id' => TRUE,
        'source_type' => $sourceType,
        'payload' => $source,
      ],
      ];
    }

    $label = trim((string) (($source[$labelKey] ?? $source['name'] ?? '') ?: $id));
    $items = [];
    foreach ($this->extractRemoteIconVariants($source) as $variant) {
      $items[] = [
        'source_type' => $sourceType,
        'source_id' => $id,
        'icon_delta' => $variant['icon_delta'],
        'label' => $label,
        'remote_url' => $variant['remote_url'],
      ];
    }

    return $items;
  }

  /**
   * Returns TRUE when an event should feed the day-page feast carousel.
   *
   * @param array<string, mixed> $event
   *   Event payload from the API.
   */
  private function eventSupportsFeastCarouselIcons(array $event): bool {
    return in_array((string) ($event['kind'] ?? ''), ['feast', 'event'], TRUE);
  }

  /**
   * Extracts all remote icon variants from an API item in display order.
   *
   * @param array<string, mixed> $item
   *   Source item payload.
   *
   * @return array<int, array{icon_delta: int, remote_url: string}>
   *   Normalized icon variants.
   */
  private function extractRemoteIconVariants(array $item): array {
    $variants = $this->extractLegacyVariant($item);
    $seen = array_fill_keys(array_map([$this, 'buildVariantKey'], $variants), TRUE);

    foreach ($this->normalizeIconList($item['icons'] ?? []) as $variant) {
      $dedupeKey = $this->buildVariantKey($variant);
      if (isset($seen[$dedupeKey])) {
        continue;
      }
      $variants[] = [
        'icon_delta' => $variant['icon_delta'],
        'remote_url' => $variant['remote_url'],
      ];
      $seen[$dedupeKey] = TRUE;
    }

    return $variants;
  }

  /**
   * Extracts the legacy icon_url variant.
   *
   * @return array<int, array{icon_delta: int, remote_url: string}>
   *   Normalized icon variants.
   */
  private function extractLegacyVariant(array $item): array {
    $legacyRemoteUrl = trim((string) ($item['icon_url'] ?? ''));
    if ($legacyRemoteUrl === '') {
      return [];
    }

    return [[
      'icon_delta' => 0,
      'remote_url' => $legacyRemoteUrl,
    ],
    ];
  }

  /**
   * Normalizes the modern icons list.
   *
   * @return array<int, array{icon_delta: int, remote_url: string, index: int}>
   *   Normalized icon variants.
   */
  private function normalizeIconList(mixed $icons): array {
    if (!is_array($icons)) {
      return [];
    }

    $normalized = [];
    foreach ($icons as $index => $icon) {
      if (!is_array($icon)) {
        continue;
      }
      $variant = $this->normalizeIconVariant($icon, (int) $index);
      if ($variant !== NULL) {
        $normalized[] = $variant;
      }
    }

    usort($normalized, static function (array $left, array $right): int {
      if ($left['icon_delta'] === $right['icon_delta']) {
        return $left['index'] <=> $right['index'];
      }

      return $left['icon_delta'] <=> $right['icon_delta'];
    });

    return $normalized;
  }

  /**
   * Normalizes one icon item.
   *
   * @return array{icon_delta: int, remote_url: string, index: int}|null
   *   Normalized icon variant.
   */
  private function normalizeIconVariant(array $icon, int $index): ?array {
    $remoteUrl = trim((string) ($icon['url'] ?? $icon['icon_url'] ?? ''));
    if ($remoteUrl === '') {
      return NULL;
    }

    $sortOrder = $icon['sortOrder'] ?? $icon['delta'] ?? $icon['sort_order'] ?? NULL;

    return [
      'icon_delta' => is_numeric($sortOrder) ? max(0, (int) $sortOrder - 1) : $index,
      'remote_url' => $remoteUrl,
      'index' => $index,
    ];
  }

  /**
   * Builds a variant de-duplication key.
   */
  private function buildVariantKey(array $variant): string {
    return $variant['icon_delta'] . ':' . $variant['remote_url'];
  }

}
