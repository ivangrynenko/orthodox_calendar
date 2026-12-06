<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar_linked_readings\Hook;

use Drupal\Core\Hook\Attribute\Hook;

/**
 * Registers calendar linked-reading templates.
 *
 * @internal
 */
final class ThemeHooks {

  /**
   * Implements hook_theme().
   *
   * @phpstan-return array<string, array<string, mixed>>
   */
  #[Hook('theme')]
  public function theme(array $existing, string $type, string $theme, string $path): array {
    return [
      'orthodox_calendar_linked_readings' => [
        'variables' => [
          'groups' => [],
          'title' => NULL,
        ],
        'template' => 'orthodox-calendar-linked-readings',
      ],
      'orthodox_calendar_saint_linked_readings' => [
        'variables' => [
          'items' => [],
          'label' => NULL,
          'heading_id' => NULL,
        ],
        'template' => 'orthodox-calendar-saint-linked-readings',
      ],
    ];
  }

}
