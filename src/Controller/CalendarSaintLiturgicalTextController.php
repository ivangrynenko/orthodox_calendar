<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\orthodox_calendar_algolia\Service\CalendarMetadataBuilder;
use Drupal\orthodox_calendar\Service\SaintLiturgicalTextPagePayloadBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Controller for saint akathist and canon pages.
 */
final class CalendarSaintLiturgicalTextController extends ControllerBase {

  /**
   * Constructs a new CalendarSaintLiturgicalTextController object.
   */
  public function __construct(
    private readonly SaintLiturgicalTextPagePayloadBuilder $payloadBuilder,
    private readonly ?CalendarMetadataBuilder $metadataBuilder = NULL,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('orthodox_calendar.saint_liturgical_text_page_payload_builder'),
      $container->has('orthodox_calendar_algolia.metadata_builder')
        ? $container->get('orthodox_calendar_algolia.metadata_builder')
        : NULL,
    );
  }

  /**
   * Displays one saint akathist or canon page.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  public function view(
    string $year,
    string $month,
    string $day,
    string $saint_id,
    string $text_type,
    string $text_number,
  ): array {
    $payload = $this->payloadBuilder->buildTextPage($year, $month, $day, $saint_id, $text_type, $text_number);
    if ($payload === NULL) {
      throw new NotFoundHttpException();
    }

    $build = $payload['render'];
    $build['#cache'] = $payload['cache'] + [
      'contexts' => [
        'url.path',
        'url.query_args:lang',
        'url.query_args:language',
        'url.query_args:font_size',
        'url.query_args:font-size',
        'url.query_args:font',
        'url.query_args:size',
      ],
    ];

    if ($this->metadataBuilder !== NULL) {
      $build['#attached']['html_head'] = $this->metadataBuilder->buildHtmlHeadAttachments(
        $this->metadataBuilder->buildLiturgicalTextMetadata(
          $year,
          $month,
          $day,
          $payload['saint'],
          $payload['metadata_title_text'] ?? $payload['text'],
          $payload['metadata_text'],
          $payload['active_language'],
        ),
        TRUE,
      );
    }

    return $build;
  }

  /**
   * Title callback for saint akathist/canon pages.
   */
  public function getTitle(
    string $year,
    string $month,
    string $day,
    string $saint_id,
    string $text_type,
    string $text_number,
  ): string {
    $title = $this->payloadBuilder->getTextTitle($year, $month, $day, $saint_id, $text_type, $text_number);
    if ($title === NULL) {
      throw new NotFoundHttpException();
    }

    return $title;
  }

}
