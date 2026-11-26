<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Service;

use Drupal\Core\GeneratedUrl;
use Drupal\Core\Routing\UrlGeneratorInterface;

/**
 * Builds canonical and preview saint page URLs in one place.
 */
class SaintPageUrlBuilder {

  /**
   * Creates a new saint page URL builder.
   *
   * @param \Drupal\Core\Routing\UrlGeneratorInterface $urlGenerator
   *   The route URL generator.
   */
  public function __construct(
    private readonly UrlGeneratorInterface $urlGenerator,
  ) {}

  /**
   * Builds the canonical absolute saint URL.
   */
  public function buildCanonicalAbsoluteUrl(string $year, string $month, string $day, string $saintId): string {
    return $this->buildRouteUrl($year, $month, $day, $saintId, ['absolute' => TRUE]);
  }

  /**
   * Builds the canonical absolute saint liturgical text URL.
   *
   * @SuppressWarnings(PHPMD.StaticAccess)
   */
  public function buildLiturgicalTextCanonicalAbsoluteUrl(
    string $year,
    string $month,
    string $day,
    string $saintId,
    string $textType,
    string $textNumber,
    ?string $language = NULL,
  ): string {
    $options = ['absolute' => TRUE];
    if ($language !== NULL && $language !== '') {
      $options['query'] = ['lang' => CalendarApiService::normalizeLanguage($language)];
    }

    $generatedUrl = $this->urlGenerator->generateFromRoute(
      'orthodox_calendar.saint_liturgical_text',
      [
        'year' => $year,
        'month' => $month,
        'day' => $day,
        'saint_id' => $saintId,
        'text_type' => $textType,
        'text_number' => $textNumber,
      ],
      $options,
      FALSE,
    );

    if ($generatedUrl instanceof GeneratedUrl) {
      $generatedUrl = $generatedUrl->getGeneratedUrl();
    }

    return $generatedUrl;
  }

  /**
   * Builds a saint URL.
   */
  public function buildUrl(
    string $year,
    string $month,
    string $day,
    string $saintId,
  ): string {
    return $this->buildRouteUrl($year, $month, $day, $saintId);
  }

  /**
   * Builds a saint URL with route options.
   *
   * @param string $year
   *   Gregorian year.
   * @param string $month
   *   Gregorian month.
   * @param string $day
   *   Gregorian day.
   * @param string $saintId
   *   Saint identifier.
   * @param array<string, mixed> $options
   *   Route generation options.
   */
  private function buildRouteUrl(
    string $year,
    string $month,
    string $day,
    string $saintId,
    array $options = [],
  ): string {
    $generatedUrl = $this->urlGenerator->generateFromRoute(
      'orthodox_calendar.saint',
      [
        'year' => $year,
        'month' => $month,
        'day' => $day,
        'saint_id' => $saintId,
      ],
      $options,
      FALSE,
    );

    if ($generatedUrl instanceof GeneratedUrl) {
      $generatedUrl = $generatedUrl->getGeneratedUrl();
    }

    return $generatedUrl;
  }

}
