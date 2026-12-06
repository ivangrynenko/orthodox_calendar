<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar_simple_sitemap\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\orthodox_calendar_simple_sitemap\Sitemap\OrthodoxCalendarWeeklyRegenerationManager;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Runs scheduled Orthodox Calendar sitemap regeneration.
 *
 * @internal
 */
final class CronHooks {

  /**
   * Constructs the hook implementation.
   */
  public function __construct(
    #[Autowire(service: 'orthodox_calendar_simple_sitemap.weekly_regeneration_manager')]
    private readonly OrthodoxCalendarWeeklyRegenerationManager $regenerationManager,
  ) {}

  /**
   * Implements hook_cron().
   */
  #[Hook('cron')]
  public function cron(): void {
    $this->regenerationManager->runScheduledGeneration();
  }

}
