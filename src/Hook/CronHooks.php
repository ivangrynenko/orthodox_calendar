<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\orthodox_calendar\Service\IconSyncManager;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Runs Orthodox Calendar icon synchronization on cron.
 *
 * @internal
 */
final class CronHooks {

  /**
   * Constructs the hook implementation.
   */
  public function __construct(
    #[Autowire(service: 'orthodox_calendar.icon_sync_manager')]
    private readonly IconSyncManager $iconSyncManager,
  ) {}

  /**
   * Implements hook_cron().
   */
  #[Hook('cron')]
  public function cron(): void {
    $this->iconSyncManager->runCron();
  }

}
