<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Breadcrumb;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Breadcrumb\Breadcrumb;
use Drupal\Core\Breadcrumb\BreadcrumbBuilderInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Link;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Url;
use Drupal\orthodox_calendar\Service\CalendarApiService;

/**
 * Provides breadcrumbs for Orthodox Calendar informational pages.
 */
final readonly class OrthodoxCalendarBreadcrumbBuilder implements BreadcrumbBuilderInterface {

  /**
   * Constructs a breadcrumb builder.
   */
  public function __construct(
    private LanguageManagerInterface $languageManager,
    private CalendarApiService $calendarApi,
    private TimeInterface $time,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function applies(RouteMatchInterface $route_match, ?CacheableMetadata $cacheable_metadata = NULL): bool {
    $route_name = $route_match->getRouteName();
    return in_array($route_name, [
      'orthodox_calendar.day',
      'orthodox_calendar.great_lent',
      'orthodox_calendar.types_of_lent',
      'orthodox_calendar.fasting_calendar',
      'orthodox_calendar.saint',
      'orthodox_calendar.saint_liturgical_text',
    ], TRUE);
  }

  /**
   * {@inheritdoc}
   *
   * @SuppressWarnings(PHPMD.NPathComplexity)
   * @SuppressWarnings(PHPMD.StaticAccess)
   */
  public function build(RouteMatchInterface $route_match): Breadcrumb {
    $langcode = $this->languageManager->getCurrentLanguage()->getId();
    $is_russian = $langcode === 'ru';
    return match ($route_match->getRouteName()) {
      'orthodox_calendar.day' => $this->buildDayBreadcrumb($route_match, $is_russian),
      'orthodox_calendar.saint' => $this->buildSaintBreadcrumb(
        $route_match,
        $is_russian,
      ),
      'orthodox_calendar.saint_liturgical_text' => $this->buildSaintLiturgicalTextBreadcrumb(
        $route_match,
        $is_russian,
      ),
      default => $this->buildInformationalBreadcrumb(
        $route_match->getRouteName(),
        $is_russian,
      ),
    };
  }

  /**
   * Builds breadcrumb links for calendar informational pages.
   *
   * @SuppressWarnings(PHPMD.StaticAccess)
   */
  private function buildInformationalBreadcrumb(string $routeName, bool $isRussian): Breadcrumb {
    $title = match ($routeName) {
      'orthodox_calendar.great_lent' => $isRussian ? 'Великий пост' : 'Great Lent',
      'orthodox_calendar.types_of_lent' => $isRussian ? 'Виды постов' : 'Fasting types',
      'orthodox_calendar.fasting_calendar' => $isRussian ? 'Календарь постов' : 'Fasting calendar',
      default => '',
    };

    $breadcrumb = new Breadcrumb();
    $breadcrumb->addCacheContexts([
      'route',
      'languages:language_interface',
    ]);
    $breadcrumb->setLinks([
      Link::fromTextAndUrl($isRussian ? 'Главная' : 'Home', Url::fromRoute('<front>')),
      Link::fromTextAndUrl($isRussian ? 'Православный календарь' : 'Orthodox calendar', Url::fromRoute('orthodox_calendar.today')),
      Link::fromTextAndUrl($title, Url::fromRoute('<none>')),
    ]);

    return $breadcrumb;
  }

  /**
   * Builds breadcrumb links for a calendar day page.
   *
   * @SuppressWarnings(PHPMD.StaticAccess)
   */
  private function buildDayBreadcrumb(RouteMatchInterface $route_match, bool $isRussian): Breadcrumb {
    $year = (string) ($route_match->getParameter('year') ?? '');
    $month = (string) ($route_match->getParameter('month') ?? '');
    $day = (string) ($route_match->getParameter('day') ?? '');

    $breadcrumb = new Breadcrumb();
    $breadcrumb->addCacheContexts([
      'route',
      'languages:language_interface',
    ]);
    $breadcrumb->setLinks([
      Link::fromTextAndUrl($isRussian ? 'Главная' : 'Home', Url::fromRoute('<front>')),
      Link::fromTextAndUrl($isRussian ? 'Православный календарь' : 'Orthodox calendar', Url::fromRoute('orthodox_calendar.today')),
      Link::fromTextAndUrl($this->formatBreadcrumbDayTitle($year, $month, $day, $isRussian), Url::fromRoute('<none>')),
    ]);

    return $breadcrumb;
  }

  /**
   * Builds breadcrumb links for saint preview subpages.
   *
   * @SuppressWarnings(PHPMD.StaticAccess)
   */
  private function buildSaintBreadcrumb(RouteMatchInterface $route_match, bool $isRussian): Breadcrumb {
    $year = (string) ($route_match->getParameter('year') ?? '');
    $month = (string) ($route_match->getParameter('month') ?? '');
    $day = (string) ($route_match->getParameter('day') ?? '');
    $saintId = trim((string) ($route_match->getParameter('saint_id') ?? ''));

    $dayData = $this->calendarApi->getDayData($year, $month, $day) ?? [];
    $saintName = $saintId !== '' ? $saintId : ($isRussian ? 'Святой' : 'Saint');
    foreach ($dayData['saints'] ?? [] as $saint) {
      if (!is_array($saint)) {
        continue;
      }
      if (trim((string) ($saint['id'] ?? '')) !== $saintId) {
        continue;
      }
      $candidateName = trim((string) ($saint['name'] ?? ''));
      if ($candidateName !== '') {
        $saintName = $candidateName;
      }
      break;
    }

    $dayTitle = $this->formatBreadcrumbDayTitle($year, $month, $day, $isRussian);
    $dayUrl = Url::fromRoute('orthodox_calendar.day', [
      'year' => $year,
      'month' => $month,
      'day' => $day,
    ]);

    $breadcrumb = new Breadcrumb();
    $breadcrumb->addCacheContexts([
      'route',
      'languages:language_interface',
    ]);
    $breadcrumb->addCacheTags([
      $this->calendarApi->cacheTag(),
      sprintf('orthodox_calendar:month:%s:%s', $year, $month),
    ]);
    $breadcrumb->addCacheableDependency(
      (new CacheableMetadata())->setCacheMaxAge(
        $this->calendarApi->getDayCacheMaxAge($this->time->getRequestTime()),
      ),
    );

    $breadcrumb->setLinks([
      Link::fromTextAndUrl($isRussian ? 'Главная' : 'Home', Url::fromRoute('<front>')),
      Link::fromTextAndUrl($isRussian ? 'Православный календарь' : 'Orthodox calendar', Url::fromRoute('orthodox_calendar.today')),
      Link::fromTextAndUrl($dayTitle, $dayUrl),
      Link::fromTextAndUrl($saintName, Url::fromRoute('<none>')),
    ]);

    return $breadcrumb;
  }

  /**
   * Builds breadcrumb links for saint akathist/canon pages.
   *
   * @SuppressWarnings(PHPMD.StaticAccess)
   */
  private function buildSaintLiturgicalTextBreadcrumb(RouteMatchInterface $route_match, bool $isRussian): Breadcrumb {
    $year = (string) ($route_match->getParameter('year') ?? '');
    $month = (string) ($route_match->getParameter('month') ?? '');
    $day = (string) ($route_match->getParameter('day') ?? '');
    $saintId = trim((string) ($route_match->getParameter('saint_id') ?? ''));
    $textType = trim((string) ($route_match->getParameter('text_type') ?? ''));

    $dayData = $this->calendarApi->getDayData($year, $month, $day) ?? [];
    $saintName = $this->resolveSaintName($dayData, $saintId, $isRussian);
    $textLabel = match ($textType) {
      'canon' => $isRussian ? 'Канон' : 'Canon',
      default => $isRussian ? 'Акафист' : 'Akathist',
    };

    $breadcrumb = new Breadcrumb();
    $breadcrumb->addCacheContexts([
      'route',
      'languages:language_interface',
    ]);
    $breadcrumb->addCacheTags([
      $this->calendarApi->cacheTag(),
      sprintf('orthodox_calendar:month:%s:%s', $year, $month),
    ]);
    $breadcrumb->addCacheableDependency(
      (new CacheableMetadata())->setCacheMaxAge(
        $this->calendarApi->getDayCacheMaxAge($this->time->getRequestTime()),
      ),
    );

    $breadcrumb->setLinks([
      Link::fromTextAndUrl($isRussian ? 'Главная' : 'Home', Url::fromRoute('<front>')),
      Link::fromTextAndUrl($this->formatBreadcrumbDayTitle($year, $month, $day, $isRussian), Url::fromRoute('orthodox_calendar.day', [
        'year' => $year,
        'month' => $month,
        'day' => $day,
      ])),
      Link::fromTextAndUrl($saintName, Url::fromRoute('orthodox_calendar.saint', [
        'year' => $year,
        'month' => $month,
        'day' => $day,
        'saint_id' => $saintId,
      ])),
      Link::fromTextAndUrl($textLabel, Url::fromRoute('<none>')),
    ]);

    return $breadcrumb;
  }

  /**
   * Resolves saint name from day data.
   *
   * @param array<string, mixed> $dayData
   *   API day data.
   * @param string $saintId
   *   Saint ID from the route.
   * @param bool $isRussian
   *   Whether the current interface language is Russian.
   */
  private function resolveSaintName(array $dayData, string $saintId, bool $isRussian): string {
    $saintName = $saintId !== '' ? $saintId : ($isRussian ? 'Святой' : 'Saint');
    foreach ($dayData['saints'] ?? [] as $saint) {
      if (!is_array($saint) || trim((string) ($saint['id'] ?? '')) !== $saintId) {
        continue;
      }

      $candidateName = trim((string) ($saint['name'] ?? ''));
      if ($candidateName !== '') {
        $saintName = $candidateName;
      }
      break;
    }

    return $saintName;
  }

  /**
   * Builds a localized breadcrumb label for calendar day.
   */
  private function formatBreadcrumbDayTitle(string $year, string $month, string $day, bool $isRussian): string {
    if (!checkdate((int) $month, (int) $day, (int) $year)) {
      return $isRussian ? 'День' : 'Day';
    }

    $date = new \DateTimeImmutable(sprintf('%s-%s-%s', $year, $month, $day));
    if (!$isRussian) {
      return $date->format('F j, Y');
    }

    $months = [
      '01' => 'января',
      '02' => 'февраля',
      '03' => 'марта',
      '04' => 'апреля',
      '05' => 'мая',
      '06' => 'июня',
      '07' => 'июля',
      '08' => 'августа',
      '09' => 'сентября',
      '10' => 'октября',
      '11' => 'ноября',
      '12' => 'декабря',
    ];

    $monthName = $months[$date->format('m')];
    return $date->format('j') . ' ' . $monthName . ' ' . $date->format('Y');
  }

}
