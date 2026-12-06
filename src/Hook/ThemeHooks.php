<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Routing\RouteMatchInterface;

/**
 * Registers calendar templates and their HTML page classes.
 *
 * @internal
 */
final class ThemeHooks {

  /**
   * Constructs the hook implementation.
   */
  public function __construct(
    private readonly RouteMatchInterface $routeMatch,
  ) {}

  /**
   * Implements hook_theme().
   *
   * @phpstan-return array<string, array<string, mixed>>
   */
  #[Hook('theme')]
  public function theme(array $existing, string $type, string $theme, string $path): array {
    return [
      'orthodox_calendar_day' => [
        'variables' => [
          'date' => NULL,
          'year' => NULL,
          'month' => NULL,
          'day' => NULL,
          'data' => [],
          'yesterday' => NULL,
          'tomorrow' => NULL,
          'old_style' => NULL,
          'new_style' => NULL,
          'day_of_week' => NULL,
          'saint_groups' => [],
          'banner_saint_items' => [],
          'pentecost_week_banner_title' => NULL,
          'border_feast_titles' => [],
          'feast_icon_items' => [],
          'theotokos_icon_items' => [],
          'saint_icon_items' => [],
          'additional_sections' => [],
          'calendar_block' => [],
        ],
        'template' => 'orthodox-calendar-day',
      ],
      'orthodox_calendar_easter' => [
        'variables' => [
          'heading' => NULL,
          'year' => NULL,
          'lent_from' => NULL,
          'lent_to' => NULL,
          'preparatory_sundays' => [],
          'calendar_rows' => [],
          'bright_from' => NULL,
          'bright_to' => NULL,
        ],
        'template' => 'orthodox-calendar-easter',
      ],
      'orthodox_calendar_types_of_lent' => [
        'variables' => [
          'heading' => NULL,
        ],
        'template' => 'orthodox-calendar-types-of-lent',
      ],
      'orthodox_calendar_fasting_calendar' => [
        'variables' => [
          'heading' => NULL,
          'year' => NULL,
          'table_rows' => [],
          'great_lent_range' => NULL,
          'apostles_fast_range' => NULL,
          'apostles_fast_duration' => NULL,
          'apostles_fast_exists' => FALSE,
          'dormition_fast_range' => NULL,
          'nativity_fast_range' => NULL,
          'svyatki_range' => NULL,
          'publican_week_range' => NULL,
          'cheesefare_week_range' => NULL,
          'bright_week_range' => NULL,
          'trinity_week_range' => NULL,
          'theophany_eve' => NULL,
          'beheading' => NULL,
          'cross_exaltation' => NULL,
        ],
        'template' => 'orthodox-calendar-fasting-calendar',
      ],
      'orthodox_calendar_today_redirect' => [
        'variables' => [
          'noscript_today_url' => NULL,
        ],
        'template' => 'orthodox-calendar-today-redirect',
      ],
      'orthodox_calendar_homepage' => [
        'variables' => [
          'calendar_url' => NULL,
          'js_settings' => [],
        ],
        'template' => 'orthodox-calendar-homepage',
      ],
      'orthodox_calendar_saint' => [
        'variables' => [
          'saint' => [],
          'day' => [],
          'icon_gallery_items' => [],
          'troparia' => [],
          'kontakia' => [],
          'prayers' => [],
          'magnifications' => [],
          'hagiography_short' => NULL,
          'hagiography_full' => NULL,
          'hagiography_short_items' => [],
          'hagiography_full_items' => [],
          'hagiography_labels' => [],
          'has_translations' => FALSE,
          'liturgical_text_links' => [],
          'show_translation_label' => NULL,
          'hide_translation_label' => NULL,
          'attach_day_page_library' => TRUE,
          'render_icon_viewer' => TRUE,
          'render_icon_gallery_in_header' => TRUE,
          'additional_sections' => [],
        ],
        'template' => 'orthodox-calendar-saint',
      ],
      'orthodox_calendar_saint_icon_sidebar' => [
        'variables' => [
          'items' => [],
          'saint' => [],
          'gallery_id' => 'saint-sidebar',
          'label' => NULL,
        ],
        'template' => 'orthodox-calendar-saint-icon-sidebar',
      ],
      'orthodox_calendar_liturgical_text' => [
        'variables' => [
          'text' => [],
          'text_type' => NULL,
          'saint' => [],
          'day' => [],
          'back_url' => NULL,
          'icon_item' => NULL,
          'icon_items' => [],
          'sections' => [],
          'odes' => [],
          'prayers' => [],
          'repeat_ending' => NULL,
          'languages' => [],
          'language_variants' => [],
          'active_language' => 'ru',
          'active_font_size' => '1',
          'attach_day_page_library' => TRUE,
        ],
        'template' => 'orthodox-calendar-liturgical-text',
      ],
    ];
  }

  /**
   * Implements hook_preprocess_HOOK() for html.html.twig.
   */
  #[Hook('preprocess_html')]
  public function preprocessHtml(array &$variables): void {
    $routeName = $this->routeMatch->getRouteName();
    if ($routeName === 'orthodox_calendar.saint_liturgical_text') {
      $variables['attributes']['class'][] = 'orthodox-calendar-liturgical-text-page';
    }
    elseif ($routeName === 'orthodox_calendar.saint') {
      $variables['attributes']['class'][] = 'orthodox-calendar-saint-icon-sidebar-page';
    }
  }

}
