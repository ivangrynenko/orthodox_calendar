<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\orthodox_calendar\Service\CalendarApiService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;

/**
 * Controller for the /orthodox-calendar/great-lent page.
 */
final class EasterController extends ControllerBase {

  /**
   * Constructs an EasterController object.
   *
   * @param \Drupal\orthodox_calendar\Service\CalendarApiService $calendarApi
   *   The calendar API service.
   */
  public function __construct(
    private readonly CalendarApiService $calendarApi,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new self(
      $container->get('orthodox_calendar.api'),
    );
  }

  /**
   * Redirects legacy /pasha to canonical Great Lent path.
   */
  public function redirectFromPasha(): RedirectResponse {
    $response = $this->redirect('orthodox_calendar.great_lent');
    $response->setStatusCode(301);
    return $response;
  }

  /**
   * Redirects legacy /great-lent to canonical Great Lent path.
   */
  public function redirectFromLegacyPath(): RedirectResponse {
    $response = $this->redirect('orthodox_calendar.great_lent');
    $response->setStatusCode(301);
    return $response;
  }

  /**
   * Title callback for /orthodox-calendar/great-lent.
   */
  public function getTitle(): string {
    $context = $this->buildContext();
    return $context['heading'];
  }

  /**
   * Page callback for /orthodox-calendar/great-lent.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  public function view(): array {
    $context = $this->buildContext();

    return [
      '#theme' => 'orthodox_calendar_easter',
      '#heading' => $context['heading'],
      '#year' => $context['year'],
      '#lent_from' => $context['lent_from'],
      '#lent_to' => $context['lent_to'],
      '#preparatory_sundays' => $context['preparatory_sundays'],
      '#calendar_rows' => $context['calendar_rows'],
      '#bright_from' => $context['bright_from'],
      '#bright_to' => $context['bright_to'],
      '#attached' => $this->buildHeadAttachments($context['heading']),
      '#cache' => [
        'tags' => [
          $this->calendarApi->cacheTag(),
        ],
        'contexts' => [
          'url.path',
          'languages:language_interface',
        ],
        // Switches year after Bright Saturday; keep the cache reasonably fresh.
        'max-age' => 3600,
      ],
    ];
  }

  /**
   * Builds dynamic context for rendering and title.
   *
   * @return array<string, mixed>
   *   Context array for Twig.
   */
  private function buildContext(): array {
    $timezone = $this->getSiteTimezone();

    $today = new \DateTimeImmutable('now', $timezone);
    $currentYear = (int) $today->format('Y');

    $easterThisYear = $this->getEasterDate($currentYear, $timezone);
    $brightToThisYear = $easterThisYear->modify('+6 days');

    $displayYear = $currentYear;
    if ($today->format('Y-m-d') > $brightToThisYear->format('Y-m-d')) {
      $displayYear = $currentYear + 1;
    }

    $easter = $displayYear === $currentYear
      ? $easterThisYear
      : $this->getEasterDate($displayYear, $timezone);

    $lentFrom = $easter->modify('-48 days');
    $lentTo = $easter->modify('-1 day');
    $brightFrom = $easter;
    $brightTo = $easter->modify('+6 days');

    $heading = sprintf(
      'Великий пост в %d году %s – %s',
      $displayYear,
      $this->formatRussianDate($lentFrom),
      $this->formatRussianDate($lentTo),
    );

    $preparatorySundays = [
      [
        'label' => 'Неделя о мытаре и фарисее',
        'date' => $this->formatRussianDate($easter->modify('-70 days')),
      ],
      [
        'label' => 'Неделя о блудном сыне',
        'date' => $this->formatRussianDate($easter->modify('-63 days')),
      ],
      [
        'label' => 'Неделя о Страшном суде (мясопустная)',
        'date' => $this->formatRussianDate($easter->modify('-56 days')),
      ],
      [
        'label' => 'Прощеное воскресенье (сыропустная)',
        'date' => $this->formatRussianDate($easter->modify('-49 days')),
      ],
    ];

    $calendarRows = $this->buildCalendarRows($easter);

    return [
      'heading' => $heading,
      'year' => $displayYear,
      'lent_from' => $this->formatRussianDate($lentFrom),
      'lent_to' => $this->formatRussianDate($lentTo),
      'preparatory_sundays' => $preparatorySundays,
      'calendar_rows' => $calendarRows,
      'bright_from' => $this->formatRussianDate($brightFrom),
      'bright_to' => $this->formatRussianDate($brightTo),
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
    $description = 'Великий пост: даты, подготовительные недели, ключевые дни и Светлая седмица в православной традиции.';
    $canonicalUrl = Url::fromRoute('orthodox_calendar.great_lent', [], ['absolute' => TRUE])->toString();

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
          'orthodox_calendar_great_lent_meta_description',
        ],
        [
          [
            '#tag' => 'meta',
            '#attributes' => [
              'property' => 'og:type',
              'content' => 'article',
            ],
          ],
          'orthodox_calendar_great_lent_meta_og_type',
        ],
        [
          [
            '#tag' => 'meta',
            '#attributes' => [
              'property' => 'og:title',
              'content' => $title,
            ],
          ],
          'orthodox_calendar_great_lent_meta_og_title',
        ],
        [
          [
            '#tag' => 'meta',
            '#attributes' => [
              'property' => 'og:description',
              'content' => $description,
            ],
          ],
          'orthodox_calendar_great_lent_meta_og_description',
        ],
        [
          [
            '#tag' => 'meta',
            '#attributes' => [
              'property' => 'og:url',
              'content' => $canonicalUrl,
            ],
          ],
          'orthodox_calendar_great_lent_meta_og_url',
        ],
        [
          [
            '#tag' => 'meta',
            '#attributes' => [
              'name' => 'twitter:card',
              'content' => 'summary',
            ],
          ],
          'orthodox_calendar_great_lent_meta_twitter_card',
        ],
        [
          [
            '#tag' => 'meta',
            '#attributes' => [
              'name' => 'twitter:title',
              'content' => $title,
            ],
          ],
          'orthodox_calendar_great_lent_meta_twitter_title',
        ],
        [
          [
            '#tag' => 'meta',
            '#attributes' => [
              'name' => 'twitter:description',
              'content' => $description,
            ],
          ],
          'orthodox_calendar_great_lent_meta_twitter_description',
        ],
        [
          [
            '#tag' => 'script',
            '#attributes' => [
              'type' => 'application/ld+json',
              'id' => 'orthodox-calendar-great-lent-jsonld',
            ],
            '#value' => $this->encodeJsonLd($schema),
          ],
          'orthodox_calendar_great_lent_jsonld',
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
   * Builds the "Календарь Великого Поста" table rows for a given Pascha date.
   *
   * @param \DateTimeImmutable $easter
   *   Pascha date (Gregorian).
   *
   * @return array<int, array<string, mixed>>
   *   Array of table rows for Twig.
   */
  private function buildCalendarRows(\DateTimeImmutable $easter): array {
    $lentFrom = $easter->modify('-48 days');

    $rows = [];

    $rows[] = [
      'period' => 'Чистый понедельник — начало Великого поста',
      'dates' => $this->formatRussianDate($lentFrom),
      'highlights' => [],
    ];

    $weeks = $this->getGreatLentWeeks();

    for ($i = 1; $i <= 6; $i++) {
      $weekStart = $lentFrom->modify('+' . (7 * ($i - 1)) . ' days');
      $weekEnd = $weekStart->modify('+6 days');
      $rows[] = [
        'period' => $weeks[$i]['label'],
        'dates' => $this->formatRange($weekStart, $weekEnd),
        'highlights' => $weeks[$i]['highlights']($weekStart),
      ];
    }

    $holyWeekFrom = $easter->modify('-6 days');
    $holyWeekTo = $easter->modify('-1 day');
    $rows[] = [
      'period' => 'Страстная седмица',
      'dates' => $this->formatRange($holyWeekFrom, $holyWeekTo),
      'highlights' => [
        'Великий четверг — ' . $this->formatRussianDate($easter->modify('-3 days')),
        'Великая пятница — ' . $this->formatRussianDate($easter->modify('-2 days')),
        'Великая суббота — ' . $this->formatRussianDate($easter->modify('-1 day')),
      ],
    ];

    // Благовещение (7 апреля) может выпадать на Великий пост.
    $annunciation = new \DateTimeImmutable(sprintf('%04d-04-07', (int) $easter->format('Y')), $easter->getTimezone());
    if ($annunciation >= $lentFrom && $annunciation <= $easter->modify('-1 day')) {
      $rows[] = [
        'period' => 'Благовещение Пресвятой Богородицы',
        'dates' => $this->formatRussianDate($annunciation),
        'highlights' => [],
      ];
    }

    return $rows;
  }

  /**
   * Returns Great Lent week definitions (labels + key days builder).
   *
   * @return array<int, array{label: string, highlights: \Closure}>
   *   Week definitions.
   */
  private function getGreatLentWeeks(): array {
    return [
      1 => [
        'label' => '1-я седмица Великого поста',
        'highlights' => function (\DateTimeImmutable $weekStart): array {
          return [
            'Суббота: Феодорова — ' . $this->formatRussianDate($weekStart->modify('+5 days')),
            'Воскресенье: Торжество Православия — ' . $this->formatRussianDate($weekStart->modify('+6 days')),
          ];
        },
      ],
      2 => [
        'label' => '2-я седмица Великого поста',
        'highlights' => function (\DateTimeImmutable $weekStart): array {
          return [
            'Суббота: поминовение усопших — ' . $this->formatRussianDate($weekStart->modify('+5 days')),
            'Воскресенье: святителя Григория Паламы — ' . $this->formatRussianDate($weekStart->modify('+6 days')),
          ];
        },
      ],
      3 => [
        'label' => '3-я седмица Великого поста',
        'highlights' => function (\DateTimeImmutable $weekStart): array {
          return [
            'Суббота: поминовение усопших — ' . $this->formatRussianDate($weekStart->modify('+5 days')),
            'Воскресенье: Крестопоклонная — ' . $this->formatRussianDate($weekStart->modify('+6 days')),
          ];
        },
      ],
      4 => [
        'label' => '4-я седмица Великого поста',
        'highlights' => function (\DateTimeImmutable $weekStart): array {
          return [
            'Суббота: поминовение усопших — ' . $this->formatRussianDate($weekStart->modify('+5 days')),
            'Воскресенье: преподобного Иоанна Лествичника — ' . $this->formatRussianDate($weekStart->modify('+6 days')),
          ];
        },
      ],
      5 => [
        'label' => '5-я седмица Великого поста',
        'highlights' => function (\DateTimeImmutable $weekStart): array {
          return [
            'Четверг: Мариино стояние — ' . $this->formatRussianDate($weekStart->modify('+3 days')),
            'Суббота: Акафиста — ' . $this->formatRussianDate($weekStart->modify('+5 days')),
            'Воскресенье: преподобной Марии Египетской — ' . $this->formatRussianDate($weekStart->modify('+6 days')),
          ];
        },
      ],
      6 => [
        'label' => '6-я седмица Великого поста',
        'highlights' => function (\DateTimeImmutable $weekStart): array {
          return [
            'Суббота: Лазарева — ' . $this->formatRussianDate($weekStart->modify('+5 days')),
            'Воскресенье: Вход Господень в Иерусалим — ' . $this->formatRussianDate($weekStart->modify('+6 days')),
          ];
        },
      ],
    ];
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
   * Formats a date in Russian (e.g., "23 февраля").
   */
  private function formatRussianDate(\DateTimeInterface $date): string {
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
   * Formats a date range in Russian (e.g., "23 февраля – 11 апреля").
   */
  private function formatRange(\DateTimeInterface $from, \DateTimeInterface $to): string {
    return $this->formatRussianDate($from) . ' – ' . $this->formatRussianDate($to);
  }

  /**
   * Calculates Orthodox Easter date in Gregorian calendar (fallback).
   *
   * Uses the Julian Paschalion (Oudin/Meeus) algorithm and converts it to
   * Gregorian.
   */
  private function calculateOrthodoxEasterGregorian(int $year, \DateTimeZone $timezone): \DateTimeImmutable {
    $g = $year % 19;
    $i = (19 * $g + 15) % 30;
    $j = ($year + intdiv($year, 4) + $i) % 7;
    $l = $i - $j;

    $month = 3 + intdiv($l + 40, 44);
    $day = $l + 28 - (31 * intdiv($month, 4));

    // Julian date represented as a Gregorian date with the same Y-m-d,
    // then shifted.
    $julianLike = new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, $day), $timezone);
    $deltaDays = intdiv($year, 100) - intdiv($year, 400) - 2;

    return $julianLike->modify('+' . $deltaDays . ' days');
  }

}
