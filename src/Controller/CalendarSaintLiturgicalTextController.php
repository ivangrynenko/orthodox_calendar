<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\orthodox_calendar\Service\SaintLiturgicalTextPagePayloadBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Controller for saint akathist and canon pages.
 */
final class CalendarSaintLiturgicalTextController extends ControllerBase {

  /**
   * Constructs a new CalendarSaintLiturgicalTextController object.
   *
   * @param \Drupal\orthodox_calendar\Service\SaintLiturgicalTextPagePayloadBuilder $payloadBuilder
   *   Builds the liturgical text page payload.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface|null $module_handler
   *   Invokes hook_orthodox_calendar_page_build_alter().
   */
  public function __construct(
    private readonly SaintLiturgicalTextPagePayloadBuilder $payloadBuilder,
    ?ModuleHandlerInterface $module_handler = NULL,
  ) {
    $this->moduleHandler = $module_handler;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new self(
      $container->get('orthodox_calendar.saint_liturgical_text_page_payload_builder'),
      $container->get('module_handler'),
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
        'languages:language_interface',
        'url.path',
        'url.query_args:lang',
        'url.query_args:language',
        'url.query_args:font_size',
        'url.query_args:font-size',
        'url.query_args:font',
        'url.query_args:size',
      ],
    ];

    $context = [
      'page' => 'liturgical_text',
      'year' => $year,
      'month' => $month,
      'day' => $day,
      'payload' => $payload,
    ];
    $this->moduleHandler?->alter('orthodox_calendar_page_build', $build, $context);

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
