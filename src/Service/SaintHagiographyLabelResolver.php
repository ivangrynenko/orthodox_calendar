<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Service;

/**
 * Resolves saint-page history/hagiography labels.
 */
final class SaintHagiographyLabelResolver {

  /**
   * Builds the saint-page narrative labels for the current item.
   *
   * @return array{section: string, short: string, full: string}
   *   Section title and summary labels.
   */
  public function resolve(string $labelContext, string $fullType): array {
    if ($labelContext === 'theotokos_icon' && $fullType === 'history') {
      return [
        'section' => 'История иконы',
        'short' => 'Краткая история',
        'full' => 'Подробная история',
      ];
    }

    if ($labelContext === 'feast' && $fullType === 'history') {
      return [
        'section' => 'История праздника',
        'short' => 'Краткая история',
        'full' => 'Подробная история',
      ];
    }

    if ($fullType === 'history') {
      return [
        'section' => 'История',
        'short' => 'Краткая история',
        'full' => 'Подробная история',
      ];
    }

    return [
      'section' => 'Житие',
      'short' => 'Краткое житие',
      'full' => 'Полное житие',
    ];
  }

}
