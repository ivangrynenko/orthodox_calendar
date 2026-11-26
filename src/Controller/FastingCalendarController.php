<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Controller;

use Symfony\Component\HttpFoundation\Request;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\orthodox_calendar\Service\CalendarApiService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Controller for /orthodox-calendar/calendar-postov page.
 */
final class FastingCalendarController extends ControllerBase {

  /**
   * Constructs a FastingCalendarController object.
   *
   * @param \Drupal\orthodox_calendar\Service\CalendarApiService $calendarApi
   *   The calendar API service.
   * @param \Symfony\Component\HttpFoundation\RequestStack $requestStack
   *   The request stack.
   */
  public function __construct(
    private readonly CalendarApiService $calendarApi,
    private readonly RequestStack $requestStack,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new self(
      $container->get('orthodox_calendar.api'),
      $container->get('request_stack'),
    );
  }

  /**
   * Returns page title.
   */
  public function getTitle(): string {
    $context = $this->buildContext($this->resolveCalendarYearFromQuery());
    return $context['heading'];
  }

  /**
   * Renders /orthodox-calendar/calendar-postov page.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  public function view(): array {
    $context = $this->buildContext($this->resolveCalendarYearFromQuery());

    return [
      '#theme' => 'orthodox_calendar_fasting_calendar',
      '#heading' => $context['heading'],
      '#year' => $context['year'],
      '#table_rows' => $context['table_rows'],
      '#great_lent_range' => $context['great_lent_range'],
      '#apostles_fast_range' => $context['apostles_fast_range'],
      '#apostles_fast_duration' => $context['apostles_fast_duration'],
      '#apostles_fast_exists' => $context['apostles_fast_exists'],
      '#dormition_fast_range' => $context['dormition_fast_range'],
      '#nativity_fast_range' => $context['nativity_fast_range'],
      '#svyatki_range' => $context['svyatki_range'],
      '#publican_week_range' => $context['publican_week_range'],
      '#cheesefare_week_range' => $context['cheesefare_week_range'],
      '#bright_week_range' => $context['bright_week_range'],
      '#trinity_week_range' => $context['trinity_week_range'],
      '#theophany_eve' => $context['theophany_eve'],
      '#beheading' => $context['beheading'],
      '#cross_exaltation' => $context['cross_exaltation'],
      '#attached' => $this->buildHeadAttachments($context['heading']),
      '#cache' => [
        'tags' => [
          $this->calendarApi->cacheTag(),
        ],
        'contexts' => [
          'url.path',
          'url.query_args:year',
          'languages:language_interface',
        ],
        'max-age' => 3600,
      ],
    ];
  }

  /**
   * Redirects legacy /kalendar-postov-i-trapez to the canonical route.
   */
  public function redirectFromLegacyPath(): RedirectResponse {
    $response = $this->redirect('orthodox_calendar.fasting_calendar');
    $response->setStatusCode(301);
    return $response;
  }

  /**
   * Builds dynamic context for rendering and title.
   *
   * @param int|null $displayYear
   *   Optional year override from query argument.
   *
   * @return array<string, mixed>
   *   Context array for Twig.
   *
   * @SuppressWarnings(PHPMD.ExcessiveMethodLength)
   */
  private function buildContext(?int $displayYear = NULL): array {
    $timezone = $this->getSiteTimezone();
    $today = new \DateTimeImmutable('now', $timezone);
    $year = $displayYear ?? (int) $today->format('Y');
    $nextYear = $year + 1;

    $easter = $this->getEasterDate($year, $timezone);

    $lentFrom = $easter->modify('-48 days');
    $lentTo = $easter->modify('-1 day');

    $apostlesFrom = $easter->modify('+57 days');
    $apostlesTo = new \DateTimeImmutable(sprintf('%04d-07-11', $year), $timezone);
    $apostlesFastExists = $apostlesFrom <= $apostlesTo;
    $apostlesFastDuration = $apostlesFastExists
      ? ((int) $apostlesFrom->diff($apostlesTo)->format('%a') + 1)
      : 0;

    $springMeatFrom = $easter;
    $springMeatTo = $apostlesFastExists
      ? $apostlesFrom->modify('-1 day')
      : new \DateTimeImmutable(sprintf('%04d-07-11', $year), $timezone);

    $summerMeatFrom = new \DateTimeImmutable(sprintf('%04d-07-12', $year), $timezone);
    $summerMeatTo = new \DateTimeImmutable(sprintf('%04d-08-13', $year), $timezone);
    $dormitionFrom = new \DateTimeImmutable(sprintf('%04d-08-14', $year), $timezone);
    $dormitionTo = new \DateTimeImmutable(sprintf('%04d-08-27', $year), $timezone);
    $autumnMeatFrom = new \DateTimeImmutable(sprintf('%04d-08-28', $year), $timezone);
    $autumnMeatTo = new \DateTimeImmutable(sprintf('%04d-11-27', $year), $timezone);

    $nativityFrom = new \DateTimeImmutable(sprintf('%04d-11-28', $year), $timezone);
    $nativityTo = new \DateTimeImmutable(sprintf('%04d-01-06', $nextYear), $timezone);
    $nativityPhaseOneTo = new \DateTimeImmutable(sprintf('%04d-12-19', $year), $timezone);
    $nativityPhaseTwoFrom = new \DateTimeImmutable(sprintf('%04d-12-20', $year), $timezone);
    $nativityPhaseTwoTo = new \DateTimeImmutable(sprintf('%04d-01-01', $nextYear), $timezone);
    $nativityPhaseThreeFrom = new \DateTimeImmutable(sprintf('%04d-01-02', $nextYear), $timezone);
    $nativityPhaseThreeTo = new \DateTimeImmutable(sprintf('%04d-01-06', $nextYear), $timezone);

    $winterMeatFrom = new \DateTimeImmutable(sprintf('%04d-01-07', $year), $timezone);
    $winterMeatTo = $lentFrom->modify('-1 day');

    // Sedmitsa ranges are rendered as Monday-Sunday.
    $publicanWeekFrom = $easter->modify('-69 days');
    $publicanWeekTo = $easter->modify('-63 days');
    $cheesefareWeekFrom = $easter->modify('-55 days');
    $cheesefareWeekTo = $easter->modify('-49 days');
    $brightWeekFrom = $easter;
    $brightWeekTo = $easter->modify('+6 days');
    $trinityWeekFrom = $easter->modify('+50 days');
    $trinityWeekTo = $easter->modify('+56 days');

    $heading = sprintf('Календарь постов и трапезы в %d году', $year);

    $tableRows = [
      [
        'period' => 'Великий пост',
        'dates' => $this->formatRangeWithYear($lentFrom, $lentTo),
        'days' => ['без масла*', 'без масла*', 'сухоядение', 'без масла', 'сухоядение', 'с маслом', 'с маслом'],
      ],
      [
        'period' => 'Весенний мясоед',
        'dates' => $this->formatRangeWithYear($springMeatFrom, $springMeatTo),
        'days' => ['', '', 'пост', '', 'пост', '', ''],
      ],
      [
        'period' => 'Апостольский пост',
        'dates' => $apostlesFastExists
          ? $this->formatRangeWithYear($apostlesFrom, $apostlesTo)
          : 'В этом году отсутствует (поздняя Пасха)',
        'days' => $apostlesFastExists
          ? ['рыба', 'рыба', 'с маслом', 'рыба', 'с маслом', 'рыба', 'рыба']
          : ['-', '-', '-', '-', '-', '-', '-'],
      ],
      [
        'period' => 'Летний мясоед',
        'dates' => $this->formatRangeWithYear($summerMeatFrom, $summerMeatTo),
        'days' => ['', '', 'пост', '', 'пост', '', ''],
      ],
      [
        'period' => 'Успенский пост',
        'dates' => $this->formatRangeWithYear($dormitionFrom, $dormitionTo),
        'days' => ['без масла*', 'без масла*', 'сухоядение', 'без масла', 'сухоядение', 'с маслом', 'с маслом'],
      ],
      [
        'period' => 'Осенний мясоед',
        'dates' => $this->formatRangeWithYear($autumnMeatFrom, $autumnMeatTo),
        'days' => ['', '', 'пост', '', 'пост', '', ''],
      ],
      [
        'period' => 'Рождественский пост',
        'dates' => $this->formatRangeWithYear($nativityFrom, $nativityTo),
        'days' => [],
        'summary' => TRUE,
      ],
      [
        'period' => 'Этап 1',
        'dates' => $this->formatRangeWithYear($nativityFrom, $nativityPhaseOneTo),
        'days' => ['рыба', 'рыба', 'с маслом', 'рыба', 'с маслом', 'рыба', 'рыба'],
      ],
      [
        'period' => 'Этап 2',
        'dates' => $this->formatRangeWithYear($nativityPhaseTwoFrom, $nativityPhaseTwoTo),
        'days' => ['с маслом', 'с маслом', 'без масла*', 'с маслом', 'без масла*', 'рыба', 'рыба'],
      ],
      [
        'period' => 'Этап 3',
        'dates' => $this->formatRangeWithYear($nativityPhaseThreeFrom, $nativityPhaseThreeTo),
        'days' => ['без масла*', 'без масла*', 'сухоядение', 'без масла', 'сухоядение', 'с маслом', 'с маслом'],
      ],
      [
        'period' => 'Зимний мясоед',
        'dates' => $this->formatRangeWithYear($winterMeatFrom, $winterMeatTo),
        'days' => ['', '', 'пост', '', 'пост', '', ''],
      ],
    ];

    return [
      'heading' => $heading,
      'year' => $year,
      'table_rows' => $tableRows,
      'great_lent_range' => $this->formatRangeWithYear($lentFrom, $lentTo),
      'apostles_fast_range' => $apostlesFastExists
        ? $this->formatRangeWithYear($apostlesFrom, $apostlesTo)
        : 'в этом году отсутствует',
      'apostles_fast_duration' => $apostlesFastDuration,
      'apostles_fast_exists' => $apostlesFastExists,
      'dormition_fast_range' => $this->formatRangeWithYear($dormitionFrom, $dormitionTo),
      'nativity_fast_range' => $this->formatRangeWithYear($nativityFrom, $nativityTo),
      'svyatki_range' => $this->formatRangeWithYear(
        new \DateTimeImmutable(sprintf('%04d-01-07', $year), $timezone),
        new \DateTimeImmutable(sprintf('%04d-01-18', $year), $timezone),
      ),
      'publican_week_range' => $this->formatRangeWithYear($publicanWeekFrom, $publicanWeekTo),
      'cheesefare_week_range' => $this->formatRangeWithYear($cheesefareWeekFrom, $cheesefareWeekTo),
      'bright_week_range' => $this->formatRangeWithYear($brightWeekFrom, $brightWeekTo),
      'trinity_week_range' => $this->formatRangeWithYear($trinityWeekFrom, $trinityWeekTo),
      'theophany_eve' => $this->formatRussianDate(new \DateTimeImmutable(sprintf('%04d-01-18', $year), $timezone)),
      'beheading' => $this->formatRussianDate(new \DateTimeImmutable(sprintf('%04d-09-11', $year), $timezone)),
      'cross_exaltation' => $this->formatRussianDate(new \DateTimeImmutable(sprintf('%04d-09-27', $year), $timezone)),
    ];
  }

  /**
   * Resolves Pascha in the site timezone without shifting the API date.
   */
  private function getEasterDate(int $year, \DateTimeZone $timezone): \DateTimeImmutable {
    $apiDate = $this->calendarApi->getEasterDate($year);

    return $apiDate instanceof \DateTimeImmutable
      ? $this->calendarApi->reinterpretCalendarDate($apiDate, $timezone)
      : $this->calculateOrthodoxEasterGregorian($year, $timezone);
  }

  /**
   * Builds metadata and JSON-LD attachments.
   *
   * @param string $title
   *   Page title.
   *
   * @return array<string, mixed>
   *   Attachments array for render API.
   *
   * @SuppressWarnings(PHPMD.ExcessiveMethodLength)
   */
  private function buildHeadAttachments(string $title): array {
    $description = 'Календарь постов и трапезы на текущий год: многодневные посты, сплошные седмицы, однодневные посты и правила питания по дням недели.';
    $canonicalUrl = Url::fromRoute('orthodox_calendar.fasting_calendar', [], ['absolute' => TRUE])->toString();

    $schema = [
      '@context' => 'https://schema.org',
      '@type' => 'Article',
      'inLanguage' => 'ru',
      'headline' => $title,
      'name' => $title,
      'description' => $description,
      'url' => $canonicalUrl,
      'mainEntityOfPage' => $canonicalUrl,
    ];

    return [
      'html_head_link' => [
        [
          [
            'rel' => 'canonical',
            'href' => $canonicalUrl,
          ],
          TRUE,
        ],
      ],
      'html_head' => [
        [
          [
            '#tag' => 'meta',
            '#attributes' => [
              'name' => 'description',
              'content' => $description,
            ],
          ],
          'orthodox_calendar_fasting_calendar_meta_description',
        ],
        [
          [
            '#tag' => 'meta',
            '#attributes' => [
              'property' => 'og:type',
              'content' => 'article',
            ],
          ],
          'orthodox_calendar_fasting_calendar_meta_og_type',
        ],
        [
          [
            '#tag' => 'meta',
            '#attributes' => [
              'property' => 'og:title',
              'content' => $title,
            ],
          ],
          'orthodox_calendar_fasting_calendar_meta_og_title',
        ],
        [
          [
            '#tag' => 'meta',
            '#attributes' => [
              'property' => 'og:description',
              'content' => $description,
            ],
          ],
          'orthodox_calendar_fasting_calendar_meta_og_description',
        ],
        [
          [
            '#tag' => 'meta',
            '#attributes' => [
              'property' => 'og:url',
              'content' => $canonicalUrl,
            ],
          ],
          'orthodox_calendar_fasting_calendar_meta_og_url',
        ],
        [
          [
            '#tag' => 'meta',
            '#attributes' => [
              'name' => 'twitter:card',
              'content' => 'summary',
            ],
          ],
          'orthodox_calendar_fasting_calendar_meta_twitter_card',
        ],
        [
          [
            '#tag' => 'meta',
            '#attributes' => [
              'name' => 'twitter:title',
              'content' => $title,
            ],
          ],
          'orthodox_calendar_fasting_calendar_meta_twitter_title',
        ],
        [
          [
            '#tag' => 'meta',
            '#attributes' => [
              'name' => 'twitter:description',
              'content' => $description,
            ],
          ],
          'orthodox_calendar_fasting_calendar_meta_twitter_description',
        ],
        [
          [
            '#tag' => 'script',
            '#attributes' => [
              'type' => 'application/ld+json',
              'id' => 'orthodox-calendar-fasting-calendar-jsonld',
            ],
            '#value' => $this->encodeJsonLd($schema),
          ],
          'orthodox_calendar_fasting_calendar_jsonld',
        ],
      ],
    ];
  }

  /**
   * Encodes schema metadata as JSON-LD.
   */
  private function encodeJsonLd(array $schema): string {
    return json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
  }

  /**
   * Returns the site timezone.
   */
  private function getSiteTimezone(): \DateTimeZone {
    $timezone = (string) ($this->config('system.date')->get('timezone.default') ?? '');
    if ($timezone === '') {
      $timezone = date_default_timezone_get();
    }

    try {
      return new \DateTimeZone($timezone);
    }
    catch (\Exception) {
      return new \DateTimeZone('UTC');
    }
  }

  /**
   * Formats a date in Russian with year.
   */
  private function formatRussianDate(\DateTimeInterface $date): string {
    return $this->formatRussianDayMonth($date) . ' ' . $date->format('Y') . ' г.';
  }

  /**
   * Formats a date range in Russian with years.
   */
  private function formatRangeWithYear(\DateTimeInterface $from, \DateTimeInterface $to): string {
    if ($from->format('Y') === $to->format('Y')) {
      return $this->formatRussianDayMonth($from) . ' - ' . $this->formatRussianDayMonth($to) . ' ' . $to->format('Y') . ' г.';
    }

    return $this->formatRussianDate($from) . ' - ' . $this->formatRussianDate($to);
  }

  /**
   * Formats a date in Russian without year.
   */
  private function formatRussianDayMonth(\DateTimeInterface $date): string {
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

    return $date->format('j') . ' ' . $months[$date->format('m')];
  }

  /**
   * Calculates Orthodox Easter date in Gregorian calendar (fallback).
   */
  private function calculateOrthodoxEasterGregorian(int $year, \DateTimeZone $timezone): \DateTimeImmutable {
    $g = $year % 19;
    $i = (19 * $g + 15) % 30;
    $j = ($year + intdiv($year, 4) + $i) % 7;
    $l = $i - $j;

    $month = 3 + intdiv($l + 40, 44);
    $day = $l + 28 - (31 * intdiv($month, 4));

    $julianLike = new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, $day), $timezone);
    $deltaDays = intdiv($year, 100) - intdiv($year, 400) - 2;

    return $julianLike->modify('+' . $deltaDays . ' days');
  }

  /**
   * Resolves calendar year from query string.
   */
  private function resolveCalendarYearFromQuery(): ?int {
    $request = $this->requestStack->getCurrentRequest();
    if (!$request instanceof Request) {
      return NULL;
    }

    $year = $request->query->get('year');

    if (!is_scalar($year)) {
      return NULL;
    }

    $year = trim((string) $year);
    if ($year === '' || !preg_match('/^\d{4}$/', $year)) {
      return NULL;
    }

    $yearInt = (int) $year;
    if ($yearInt < 1900 || $yearInt > 2200) {
      return NULL;
    }

    return $yearInt;
  }

}
