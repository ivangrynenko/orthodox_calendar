<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar_simple_sitemap\Sitemap;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\GeneratedUrl;
use Drupal\Core\Routing\UrlGeneratorInterface;

/**
 * Generates Orthodox Calendar day links for sitemap rebuilds.
 */
final class OrthodoxCalendarDayLinkGenerator {

  /**
   * Creates a new day link generator.
   *
   * @param \Drupal\Core\Routing\UrlGeneratorInterface $urlGenerator
   *   The route URL generator.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   */
  public function __construct(
    private readonly UrlGeneratorInterface $urlGenerator,
    private readonly ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Builds dynamic sitemap links for canonical calendar day routes.
   *
   * @param \DateTimeImmutable|null $asOf
   *   The effective rebuild date. Defaults to the site timezone "now".
   *
   * @return array<int, array<string, string>>
   *   Arbitrary link definitions for Simple Sitemap.
   */
  public function buildLinks(?\DateTimeImmutable $asOf = NULL): array {
    $asOf ??= new \DateTimeImmutable('now', $this->getSiteTimezone());

    $links = [];
    foreach ($this->getYearsToInclude($asOf) as $year) {
      foreach ($this->buildDatesForYear($year, $asOf->getTimezone()) as $date) {
        $generatedUrl = $this->urlGenerator->generateFromRoute(
          'orthodox_calendar.day',
          [
            'year' => $date->format('Y'),
            'month' => $date->format('m'),
            'day' => $date->format('d'),
          ],
          ['absolute' => TRUE],
          FALSE,
        );

        if ($generatedUrl instanceof GeneratedUrl) {
          $generatedUrl = $generatedUrl->getGeneratedUrl();
        }

        $links[] = [
          'url' => $generatedUrl,
          'priority' => '0.5',
          'changefreq' => 'monthly',
        ];
      }
    }

    return $links;
  }

  /**
   * Returns the calendar years eligible for sitemap generation.
   *
   * @param \DateTimeImmutable $asOf
   *   The effective rebuild date.
   *
   * @return list<int>
   *   The included calendar years.
   */
  private function getYearsToInclude(\DateTimeImmutable $asOf): array {
    $year = (int) $asOf->format('Y');
    $years = [$year];

    if ((int) $asOf->format('n') >= 11) {
      $years[] = $year + 1;
    }

    return $years;
  }

  /**
   * Builds all dates within a calendar year.
   *
   * @param int $year
   *   The calendar year.
   * @param \DateTimeZone $timezone
   *   The site timezone.
   *
   * @return \DateTimeImmutable[]
   *   The day dates for the year.
   */
  private function buildDatesForYear(int $year, \DateTimeZone $timezone): array {
    $dates = [];
    $date = new \DateTimeImmutable(sprintf('%d-01-01 00:00:00', $year), $timezone);
    $end = $date->modify('first day of january next year');

    while ($date < $end) {
      $dates[] = $date;
      $date = $date->modify('+1 day');
    }

    return $dates;
  }

  /**
   * Resolves the site timezone used for dynamic date windows.
   *
   * @return \DateTimeZone
   *   The site timezone.
   */
  private function getSiteTimezone(): \DateTimeZone {
    $timezone = (string) ($this->configFactory->get('system.date')->get('timezone.default') ?: date_default_timezone_get());

    return new \DateTimeZone($timezone);
  }

}
