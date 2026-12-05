<?php

/**
 * @file
 * Hooks provided by the Orthodox Calendar module.
 */

declare(strict_types=1);

/**
 * @addtogroup hooks
 * @{
 */

/**
 * Alters the render array of an Orthodox Calendar page.
 *
 * Invoked by the controllers after the page render array is complete, so
 * implementations can add head metadata, extra sections or cacheability.
 * Day and saint templates render $build['#additional_sections'], which is
 * the intended place for extra content on the day page.
 *
 * Keep the cacheability of anything you add on $build['#cache'].
 *
 * @param array $build
 *   The page render array.
 * @param array $context
 *   Information about the page, with these keys:
 *   - page: One of "landing" (/orthodox-calendar), "day", "saint" or
 *     "liturgical_text".
 *   - year, month, day: Route date parts (absent for "landing").
 *   - day_data: The calendar API day payload ("day" only).
 *   - payload: The page payload from SaintPagePayloadBuilder::buildSaintPage()
 *     or SaintLiturgicalTextPagePayloadBuilder::buildTextPage() ("saint" and
 *     "liturgical_text" only).
 *
 * @see \Drupal\orthodox_calendar\Controller\CalendarDayController
 * @see \Drupal\orthodox_calendar\Controller\CalendarSaintController
 * @see \Drupal\orthodox_calendar\Controller\CalendarSaintLiturgicalTextController
 */
function hook_orthodox_calendar_page_build_alter(array &$build, array $context): void {
  if ($context['page'] === 'day') {
    $build['#additional_sections']['example'] = [
      '#markup' => t('Extra content for @date', [
        '@date' => $context['year'] . '-' . $context['month'] . '-' . $context['day'],
      ]),
    ];
    $build['#cache']['tags'][] = 'node_list';
  }
}

/**
 * Alters the shared context used to build full saint pages.
 *
 * Invoked for the full saint page and the full same-day saint collection
 * (/api/orthodox-calendar/day/{date}/saints). It is not invoked for the
 * icon sidebar or the ?fields=links projection, so expensive lookups here do
 * not slow those down.
 *
 * To add content to one saint's page, put a render array under
 * $context['saint_sections'][$saint_id][$key]. To vary the result, merge
 * cacheability into $context['cache'] (keys: tags, contexts, max-age).
 *
 * @param array $context
 *   The page context, including:
 *   - year, month, day: Date parts.
 *   - day_data: The calendar API day payload.
 *   - saint_items_by_id: Day saint items keyed by saint ID.
 *   - label_context_by_id: "feast" or "saint" (or "theotokos_icon") per
 *     saint ID, matching the hagiography heading used on the page.
 *   - saint_sections: Extra render arrays keyed by saint ID.
 *   - cache: Cacheability for the whole page context.
 *
 * @see \Drupal\orthodox_calendar\Service\SaintPagePayloadBuilder
 */
function hook_orthodox_calendar_saint_page_context_alter(array &$context): void {
  foreach (array_keys($context['saint_items_by_id']) as $saint_id) {
    $context['saint_sections'][$saint_id]['example'] = [
      '#markup' => t('Extra content for this saint.'),
    ];
  }
}

/**
 * @} End of "addtogroup hooks".
 */
