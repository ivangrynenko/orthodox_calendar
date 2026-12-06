<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Service;

use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslationInterface;

/**
 * Builds the saint icon gallery for a theme to place in a region.
 */
final class SaintIconSidebarBuilder {

  use StringTranslationTrait;

  /**
   * Constructs a saint icon sidebar builder.
   *
   * @param \Drupal\Core\Routing\RouteMatchInterface $routeMatch
   *   The current route.
   * @param \Closure(): \Drupal\orthodox_calendar\Service\SaintPagePayloadBuilder $saintPayloadBuilder
   *   Loads the saint payload builder only when needed.
   * @param \Closure(): \Drupal\orthodox_calendar\Service\SaintLiturgicalTextPagePayloadBuilder $textPayloadBuilder
   *   Loads the liturgical text payload builder only when needed.
   * @param \Drupal\Core\StringTranslation\TranslationInterface $stringTranslation
   *   The string translation service.
   */
  public function __construct(
    private readonly RouteMatchInterface $routeMatch,
    private readonly \Closure $saintPayloadBuilder,
    private readonly \Closure $textPayloadBuilder,
    TranslationInterface $stringTranslation,
  ) {
    $this->setStringTranslation($stringTranslation);
  }

  /**
   * Builds the icon gallery for the current saint or liturgical text page.
   *
   * The module does not place this anywhere. Each theme decides which region
   * receives it, typically from its own hook_preprocess_page().
   *
   * @return array<string, mixed>|null
   *   A render array, or NULL when the current route has no icon gallery.
   */
  public function build(): ?array {
    $routeMatch = $this->routeMatch;
    $routeName = $routeMatch->getRouteName();
    if (!in_array($routeName, ['orthodox_calendar.saint', 'orthodox_calendar.saint_liturgical_text'], TRUE)) {
      return NULL;
    }

    if ($routeName === 'orthodox_calendar.saint') {
      $payload = ($this->saintPayloadBuilder)()->buildSaintSidebarPayload(
        (string) $routeMatch->getParameter('year'),
        (string) $routeMatch->getParameter('month'),
        (string) $routeMatch->getParameter('day'),
        (string) $routeMatch->getParameter('saint_id'),
      );
      $iconGalleryItems = is_array($payload) ? ($payload['icon_gallery_items'] ?? []) : [];
      $galleryId = 'saint-sidebar';
    }
    else {
      $payload = ($this->textPayloadBuilder)()->buildTextPage(
        (string) $routeMatch->getParameter('year'),
        (string) $routeMatch->getParameter('month'),
        (string) $routeMatch->getParameter('day'),
        (string) $routeMatch->getParameter('saint_id'),
        (string) $routeMatch->getParameter('text_type'),
        (string) $routeMatch->getParameter('text_number'),
      );
      $iconGalleryItems = is_array($payload) ? ($payload['icon_items'] ?? []) : [];
      $galleryId = 'saint-liturgical-text-sidebar';
    }

    if (!is_array($iconGalleryItems) || $iconGalleryItems === []) {
      return NULL;
    }

    $galleryLabel = empty($payload['saint']['is_theotokos_icon'])
      ? $this->t('Saint’s icon gallery')
      : $this->t('Gallery of icons of the Mother of God');

    return [
      '#theme' => 'orthodox_calendar_saint_icon_sidebar',
      '#items' => $iconGalleryItems,
      '#saint' => $payload['saint'] ?? [],
      '#gallery_id' => $galleryId,
      '#label' => $galleryLabel,
      '#cache' => $payload['cache'] ?? [
        'tags' => ['orthodox_calendar:icons'],
        'max-age' => 86400,
      ],
    ];
  }

}
