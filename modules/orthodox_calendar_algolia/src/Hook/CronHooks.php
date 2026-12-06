<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar_algolia\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\orthodox_calendar_algolia\Service\CalendarAlgoliaSyncManager;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Runs Orthodox Calendar Algolia synchronization on cron.
 *
 * @internal
 */
final class CronHooks {

  /**
   * Constructs the hook implementation.
   */
  public function __construct(
    #[Autowire(service: 'orthodox_calendar_algolia.sync_manager')]
    private readonly CalendarAlgoliaSyncManager $syncManager,
  ) {}

  /**
   * Implements hook_cron().
   */
  #[Hook('cron')]
  public function cron(): void {
    $this->syncManager->runCron();
  }

}
