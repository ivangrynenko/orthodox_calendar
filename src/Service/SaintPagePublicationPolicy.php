<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Provides a single source of truth for saint page publication rules.
 */
class SaintPagePublicationPolicy {

  /**
   * Creates a new saint publication policy.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   */
  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Returns whether saint pages are public and indexable.
   */
  public function isPublicIndexable(): bool {
    return (bool) $this->configFactory
      ->get('orthodox_calendar.settings')
      ->get('saint_pages_public_indexable');
  }

  /**
   * Returns TRUE when a saint page may be viewed for the current request.
   */
  public function requestCanViewSaintPage(?Request $request = NULL): bool {
    unset($request);
    return $this->isPublicIndexable();
  }

  /**
   * Returns FALSE because saint pages no longer depend on preview mode.
   */
  public function isPreviewModeRequest(?Request $request = NULL): bool {
    unset($request);
    return FALSE;
  }

  /**
   * Returns TRUE when hymnography or hagiography has publishable content.
   */
  public function hasMeaningfulContent(array $item): bool {
    if ($item === [] || ($item['found'] ?? TRUE) === FALSE) {
      return FALSE;
    }

    foreach (['troparia', 'kontakia', 'prayers', 'magnifications'] as $key) {
      if (!empty($item[$key]) && is_array($item[$key])) {
        return TRUE;
      }
    }

    $hagiography = $item['hagiography'] ?? NULL;
    if (!is_array($hagiography)) {
      return FALSE;
    }

    return $this->hagiographyVariantHasContent($hagiography['short'] ?? NULL)
      || $this->hagiographyVariantHasContent($hagiography['full'] ?? NULL);
  }

  /**
   * Returns TRUE when one hagiography variant or variant list has content.
   */
  private function hagiographyVariantHasContent(mixed $variant): bool {
    if (!is_array($variant)) {
      return FALSE;
    }

    if (array_key_exists('texts', $variant)) {
      return !empty($variant['texts']);
    }

    foreach ($variant as $item) {
      if ($this->hagiographyVariantHasContent($item)) {
        return TRUE;
      }
    }

    return FALSE;
  }

}
