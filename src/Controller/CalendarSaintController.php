<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Routing\UrlGeneratorInterface;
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
   * @param \Drupal\Core\Routing\UrlGeneratorInterface $urlGenerator
   *   Generates language-aware URLs for carousel requests.
   * @param \Drupal\Core\Language\LanguageManagerInterface $interfaceLanguageManager
   *   Resolves the current interface language for generated URLs.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface|null $module_handler
   *   Invokes hook_orthodox_calendar_page_build_alter().
   */
  public function __construct(
    private readonly SaintPagePayloadBuilder $saintPagePayloadBuilder,
    private readonly UrlGeneratorInterface $urlGenerator,
    private readonly LanguageManagerInterface $interfaceLanguageManager,
    ?ModuleHandlerInterface $module_handler = NULL,
  ) {
    $this->moduleHandler = $module_handler;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new self(
      $container->get('orthodox_calendar.saint_page_payload_builder'),
      $container->get('url_generator'),
      $container->get('language_manager'),
      $container->get('module_handler'),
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

    // Saints inside the shared day collection all receive the same preload
    // payload, so they share one cacheable URL. Only saints excluded from
    // day navigation need the "current" argument, which asks the endpoint for
    // a single-saint collection and forks the cache for that rare case.
    $options = ['language' => $this->interfaceLanguageManager->getCurrentLanguage()];
    if (empty($payload['in_day_collection'])) {
      $options['query'] = ['current' => (string) $payload['saint']['id']];
    }

    $build = $payload['render'];
    $build['#attached']['drupalSettings']['orthodoxCalendarSaintCarousel'] = [
      'mobileQuery' => '(max-width: 48rem)',
      'dataUrl' => $this->urlGenerator->generateFromRoute('orthodox_calendar.day_saints', [
        'year' => $year,
        'month' => $month,
        'day' => $day,
      ], $options),
      'currentSaintId' => $payload['saint']['id'],
    ];
    $build['#cache'] = $payload['cache'];
    $build['#cache']['contexts'] = array_values(array_unique([
      ...($payload['cache']['contexts'] ?? []),
      'url.path',
      'languages:language_interface',
    ]));

    $context = [
      'page' => 'saint',
      'year' => $year,
      'month' => $month,
      'day' => $day,
      'payload' => $payload,
    ];
    $this->moduleHandler?->alter('orthodox_calendar_page_build', $build, $context);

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
