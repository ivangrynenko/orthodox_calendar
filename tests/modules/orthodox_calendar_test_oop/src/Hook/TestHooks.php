<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar_test_oop\Hook;

use Drupal\Core\Hook\Attribute\Hook;

/**
 * Records calls to the calendar extension hooks.
 *
 * @internal
 */
final class TestHooks {

  /**
   * Implements hook_orthodox_calendar_page_build_alter().
   */
  #[Hook('orthodox_calendar_page_build_alter')]
  public function alterPageBuild(array &$build, array $context): void {
    $build['#hook_test_calls'][] = ['oop', $context['page']];
  }

  /**
   * Implements hook_orthodox_calendar_saint_page_context_alter().
   */
  #[Hook('orthodox_calendar_saint_page_context_alter')]
  public function alterSaintPageContext(array &$context): void {
    $context['cache']['tags'][] = 'hook_test:oop';
  }

}
