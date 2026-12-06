<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar_linked_readings\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\orthodox_calendar_linked_readings\Service\LinkedReadingContextBuilder;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Adds linked readings to day and saint pages.
 *
 * @internal
 */
final class CalendarPageHooks {

  /**
   * Constructs the hook implementation.
   */
  public function __construct(
    #[Autowire(service: 'orthodox_calendar_linked_readings.context_builder')]
    private readonly LinkedReadingContextBuilder $contextBuilder,
  ) {}

  /**
   * Implements hook_orthodox_calendar_page_build_alter().
   */
  #[Hook('orthodox_calendar_page_build_alter')]
  public function alterPageBuild(array &$build, array $context): void {
    if (($context['page'] ?? NULL) !== 'day' || !is_array($context['day_data'] ?? NULL)) {
      return;
    }

    $this->contextBuilder->addToDayBuild($build, $context['day_data']);
  }

  /**
   * Implements hook_orthodox_calendar_saint_page_context_alter().
   */
  #[Hook('orthodox_calendar_saint_page_context_alter')]
  public function alterSaintPageContext(array &$context): void {
    $context = $this->contextBuilder->addToSaintPageContext($context);
  }

}
