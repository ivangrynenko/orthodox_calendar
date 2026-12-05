<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\orthodox_calendar\Service\IconActivityRepository;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Displays recent icon sync activity.
 */
final class IconSyncActivityController extends ControllerBase {

  /**
   * Constructs the controller.
   */
  public function __construct(
    private readonly IconActivityRepository $activityRepository,
    private readonly DateFormatterInterface $dateFormatter,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new self(
      $container->get('orthodox_calendar.icon_activity_repository'),
      $container->get('date.formatter'),
    );
  }

  /**
   * Renders the activity page.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  public function view(Request $request): array {
    $filters = [
      'status' => trim((string) $request->query->get('status', '')),
      'event_type' => trim((string) $request->query->get('event_type', '')),
    ];
    $rows = [];
    foreach ($this->activityRepository->getRecentActivity($filters) as $row) {
      $rows[] = [
        $this->dateFormatter->format((int) $row['created_at'], 'custom', 'Y-m-d H:i:s'),
        (string) ($row['event_type'] ?? ''),
        (string) ($row['status'] ?? ''),
        trim(sprintf('%s:%s', (string) ($row['source_type'] ?? '-'), (string) ($row['source_id'] ?? '-')), ':'),
        (string) ($row['message'] ?? ''),
      ];
    }

    return [
      'help' => [
        '#markup' => '<p>' . $this->t('Optional query filters: <code>?status=ready</code> and <code>?event_type=sync_failed</code>.') . '</p><p>' . $this->t('If nothing is listed yet, run Recheck day or Recheck month to discover icons, then Process queued icons now or wait for cron.') . '</p>',
      ],
      'table' => [
        '#type' => 'table',
        '#header' => [
          $this->t('Time'),
          $this->t('Event'),
          $this->t('Status'),
          $this->t('Source'),
          $this->t('Message'),
        ],
        '#rows' => $rows,
        '#empty' => $this->t('No icon sync activity recorded yet. Recheck a day or month first, then process the queue.'),
      ],
      '#cache' => [
        'max-age' => 0,
      ],
    ];
  }

}
