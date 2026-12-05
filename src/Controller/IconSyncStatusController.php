<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\orthodox_calendar\Service\IconSyncManager;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Displays icon sync control-panel status.
 */
final class IconSyncStatusController extends ControllerBase {

  /**
   * Constructs the controller.
   */
  public function __construct(
    private readonly IconSyncManager $syncManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new self($container->get('orthodox_calendar.icon_sync_manager'));
  }

  /**
   * Renders the status page.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  public function view(): array {
    $summary = $this->syncManager->getStatusSummary();
    $rows = [];
    foreach ($summary['counts'] as $status => $count) {
      $rows[] = [
        'status' => $status,
        'count' => $count,
      ];
    }

    return [
      'help' => [
        '#markup' => '<p>' . $this->t('Use Recheck day or Recheck month to discover icons, Requeue actions to add known icons back to the queue, and Process queued icons now to run downloads immediately without waiting for cron.') . '</p>',
      ],
      'summary' => [
        '#type' => 'table',
        '#header' => [
          $this->t('Status'),
          $this->t('Count'),
        ],
        '#rows' => array_map(static fn(array $row): array => [$row['status'], (string) $row['count']], $rows),
        '#empty' => $this->t('No icon registry rows yet.'),
      ],
      'meta' => [
        '#theme' => 'item_list',
        '#title' => $this->t('Operational settings'),
        '#items' => [
          $this->t('Queue backlog: @count', ['@count' => (string) $summary['queue_backlog']]),
          $this->t('Cron processing limit: @count', ['@count' => (string) $summary['cron_limit']]),
          $this->t('Next cron discovery date: @date', ['@date' => (string) $summary['next_cron_date']]),
          $this->t('Activity retention: @days days', ['@days' => (string) $summary['retention_days']]),
        ],
      ],
      '#cache' => [
        'max-age' => 0,
      ],
    ];
  }

}
