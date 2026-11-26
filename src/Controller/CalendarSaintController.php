<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\orthodox_calendar_algolia\Service\CalendarMetadataBuilder;
use Drupal\orthodox_calendar\Service\SaintPagePayloadBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Controller for saint hymnography/hagiography subpages.
 */
final class CalendarSaintController extends ControllerBase {

  /**
   * Constructs a new CalendarSaintController object.
   *
   * @param \Drupal\orthodox_calendar\Service\SaintPagePayloadBuilder $saintPagePayloadBuilder
   *   Builds the shared saint page payload.
   * @param \Drupal\orthodox_calendar_algolia\Service\CalendarMetadataBuilder|null $metadataBuilder
   *   Builds page metadata when the Algolia submodule is enabled.
   */
  public function __construct(
    private readonly SaintPagePayloadBuilder $saintPagePayloadBuilder,
    private readonly ?CalendarMetadataBuilder $metadataBuilder = NULL,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('orthodox_calendar.saint_page_payload_builder'),
      $container->has('orthodox_calendar_algolia.metadata_builder')
        ? $container->get('orthodox_calendar_algolia.metadata_builder')
        : NULL,
    );
  }

  /**
   * Displays saint hymnography/hagiography page.
   *
   * @param string $year
   *   Year (YYYY).
   * @param string $month
   *   Month (MM).
   * @param string $day
   *   Day (DD).
   * @param string $saint_id
   *   Opaque saint ID.
   *
   * @return array<string, mixed>
   *   Render array for saint page.
   */
  public function view(string $year, string $month, string $day, string $saint_id): array {
    $payload = $this->saintPagePayloadBuilder->buildSaintPage($year, $month, $day, $saint_id);
    if ($payload === NULL) {
      throw new NotFoundHttpException();
    }

    $build = $payload['render'];
    $build['#attached']['drupalSettings']['orthodoxCalendarSaintCarousel'] = [
      'mobileQuery' => '(max-width: 48rem)',
      'dataUrl' => sprintf(
        '/api/orthodox-calendar/day/%s/%s/%s/saints?current=%s',
        $year,
        $month,
        $day,
        rawurlencode((string) $payload['saint']['id']),
      ),
      'currentSaintId' => $payload['saint']['id'],
    ];
    $build['#cache'] = $payload['cache'];
    $build['#cache']['contexts'] = array_values(array_unique([
      ...($payload['cache']['contexts'] ?? []),
      'url.path',
    ]));

    if ($this->metadataBuilder !== NULL) {
      $build['#attached']['html_head'] = $this->metadataBuilder->buildHtmlHeadAttachments(
        $this->metadataBuilder->buildSaintMetadata(
          $year,
          $month,
          $day,
          $payload['metadata_saint'],
          $payload['metadata_hymnography'],
        )
      );
    }

    return $build;
  }

  /**
   * Title callback for saint subpage.
   */
  public function getTitle(string $year, string $month, string $day, string $saint_id): string {
    $title = $this->saintPagePayloadBuilder->getSaintTitle($year, $month, $day, $saint_id);
    if ($title === NULL) {
      throw new NotFoundHttpException();
    }

    return $title;
  }

}
