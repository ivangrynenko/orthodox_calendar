<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Hook;

use Drupal\Core\Block\BlockPluginInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Routing\RouteMatchInterface;

/**
 * Alters placed blocks on calendar routes.
 *
 * @internal
 */
final class BlockHooks {

  /**
   * Constructs the hook implementation.
   */
  public function __construct(
    private readonly RouteMatchInterface $routeMatch,
    private readonly ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Implements hook_block_view_alter().
   */
  #[Hook('block_view_alter')]
  public function alterBlockView(array &$build, BlockPluginInterface $block): void {
    $routeName = $this->routeMatch->getRouteName();
    if ($block->getPluginId() === 'orthodox_calendar_block') {
      // Themes can replace Drupal's default block classes. Supply a stable
      // selector for the calendar's day-page sidebar behavior.
      $build['#attributes']['class'][] = 'block-orthodox-calendar-block';

      // The day page renders its own copy of the month block when configured
      // to, so a separately placed copy would duplicate it.
      $build['#cache']['tags'][] = 'config:orthodox_calendar.settings';
      if (
        $routeName === 'orthodox_calendar.day'
        && $this->configFactory->get('orthodox_calendar.settings')->get('day_page_embed_month_block')
      ) {
        $build['#access'] = FALSE;
        return;
      }
    }

    if (!in_array($routeName, [
      'orthodox_calendar.day',
      'orthodox_calendar.saint',
      'orthodox_calendar.saint_liturgical_text',
    ], TRUE)) {
      return;
    }

    // Calendar pages render their own H1.
    if ($block->getPluginId() === 'page_title_block') {
      $build['#access'] = FALSE;
    }
  }

}
