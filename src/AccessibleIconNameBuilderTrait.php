<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar;

/**
 * Builds accessibility labels for icon cards from payload metadata.
 */
trait AccessibleIconNameBuilderTrait {

  /**
   * Builds an accessibility label from icon metadata with a safe fallback.
   *
   * @param array<string, mixed> $item
   *   Icon-bearing API payload item.
   * @param int|null $iconDelta
   *   Icon delta when one payload item advertises multiple icons.
   * @param string $fallback
   *   Fallback label derived from the rendered card data.
   */
  protected function buildAccessibleIconName(array $item, ?int $iconDelta, string $fallback): string {
    $metadataCandidates = [];

    if ($iconDelta !== NULL && isset($item['icons'][$iconDelta]) && is_array($item['icons'][$iconDelta])) {
      $metadataCandidates[] = $item['icons'][$iconDelta];
    }

    $metadataCandidates[] = $item;

    foreach ($metadataCandidates as $candidate) {
      foreach ([
        'alt',
        'alt_text',
        'altText',
        'icon_alt',
        'iconAlt',
        'title',
        'description',
      ] as $key) {
        $rawValue = $candidate[$key] ?? '';
        if (!is_scalar($rawValue)) {
          continue;
        }

        $value = trim((string) $rawValue);
        if ($value !== '') {
          return $value;
        }
      }
    }

    return trim($fallback);
  }

}
