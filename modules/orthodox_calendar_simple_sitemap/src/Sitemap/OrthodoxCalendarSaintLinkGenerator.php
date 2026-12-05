<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar_simple_sitemap\Sitemap;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\orthodox_calendar\Service\CalendarApiService;
use Drupal\orthodox_calendar\Service\LiturgicalTextRowNormalizer;
use Drupal\orthodox_calendar\Service\SaintPagePublicationPolicy;
use Drupal\orthodox_calendar\Service\SaintPageUrlBuilder;

/**
 * Generates Orthodox Calendar saint links for sitemap rebuilds.
 *
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity)
 */
final class OrthodoxCalendarSaintLinkGenerator {

  /**
   * Maximum number of saint IDs per hymnography request.
   */
  private const HYMNOGRAPHY_BATCH_SIZE = 100;

  /**
   * Liturgical text API resources keyed by route text type.
   */
  private const LITURGICAL_TEXT_TYPES = [
    'akathist' => 'akathists',
    'canon' => 'canons',
  ];

  /**
   * Liturgical text languages to expose when the API has real variants.
   */
  private const LITURGICAL_TEXT_LANGUAGES = ['ru', 'cu', 'en'];

  /**
   * Creates a new saint link generator.
   *
   * @param \Drupal\orthodox_calendar\Service\CalendarApiService $calendarApi
   *   The calendar API service.
   * @param \Drupal\orthodox_calendar\Service\SaintPagePublicationPolicy $publicationPolicy
   *   The saint publication policy.
   * @param \Drupal\orthodox_calendar\Service\SaintPageUrlBuilder $urlBuilder
   *   The saint URL builder.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\orthodox_calendar\Service\LiturgicalTextRowNormalizer|null $liturgicalTextRowNormalizer
   *   Normalizes liturgical text rows.
   */
  public function __construct(
    private readonly CalendarApiService $calendarApi,
    private readonly SaintPagePublicationPolicy $publicationPolicy,
    private readonly SaintPageUrlBuilder $urlBuilder,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly ?LiturgicalTextRowNormalizer $liturgicalTextRowNormalizer = NULL,
  ) {}

  /**
   * Builds dynamic sitemap links for canonical saint routes.
   *
   * @param \DateTimeImmutable|null $asOf
   *   The effective rebuild date. Defaults to the site timezone "now".
   *
   * @return array<int, array<string, string>>
   *   Arbitrary link definitions for Simple Sitemap.
   */
  public function buildLinks(?\DateTimeImmutable $asOf = NULL): array {
    $asOf ??= new \DateTimeImmutable('now', $this->getSiteTimezone());
    $occurrences = $this->collectSaintOccurrences($asOf);
    if ($occurrences === []) {
      return [];
    }

    $hymnographyById = $this->loadHymnographyByOccurrenceBatches($occurrences);
    $saintIds = array_map(static fn (array $occurrence): string => $occurrence['saint_id'], $occurrences);
    $akathistsByLanguage = $this->loadLiturgicalTextsByLanguage($saintIds, 'akathist');
    $canonsByLanguage = $this->loadLiturgicalTextsByLanguage($saintIds, 'canon');
    $links = [];

    foreach ($occurrences as $occurrence) {
      $saintId = $occurrence['saint_id'];
      if (
        !$this->publicationPolicy->hasMeaningfulContent($hymnographyById[$saintId] ?? [])
        && !$this->hasLiturgicalTextRowsByLanguage($akathistsByLanguage, $saintId, 'akathists')
        && !$this->hasLiturgicalTextRowsByLanguage($canonsByLanguage, $saintId, 'canons')
      ) {
        continue;
      }

      $links[] = [
        'url' => $this->urlBuilder->buildCanonicalAbsoluteUrl(
          $occurrence['year'],
          $occurrence['month'],
          $occurrence['day'],
          $saintId,
        ),
        'priority' => '0.4',
        'changefreq' => 'weekly',
      ];
      $links = [
        ...$links,
        ...$this->buildLiturgicalTextLinksForOccurrence($occurrence, 'akathist', $akathistsByLanguage),
        ...$this->buildLiturgicalTextLinksForOccurrence($occurrence, 'canon', $canonsByLanguage),
      ];
    }

    return $links;
  }

  /**
   * Builds sitemap links for one saint's akathist or canon pages.
   *
   * @param array{saint_id: string, year: string, month: string, day: string} $occurrence
   *   Saint occurrence.
   * @param string $textType
   *   Route text type.
   * @param array<string, array<string, array<string, mixed>>> $textsByLanguage
   *   API text payloads keyed by language and saint ID.
   *
   * @return array<int, array<string, string>>
   *   Sitemap link rows.
   *
   * @SuppressWarnings(PHPMD.CyclomaticComplexity)
   */
  private function buildLiturgicalTextLinksForOccurrence(array $occurrence, string $textType, array $textsByLanguage): array {
    if (!isset(self::LITURGICAL_TEXT_TYPES[$textType])) {
      return [];
    }

    $resource = self::LITURGICAL_TEXT_TYPES[$textType];
    $textNumbersByLanguage = [];
    foreach (self::LITURGICAL_TEXT_LANGUAGES as $language) {
      $texts = $textsByLanguage[$language][$occurrence['saint_id']][$resource] ?? [];
      if (!is_array($texts)) {
        continue;
      }

      $isList = array_is_list($texts);
      foreach ($texts as $index => $text) {
        if (!is_array($text) || !$this->getLiturgicalTextRowNormalizer()->hasContent($text, $textType)) {
          continue;
        }

        $number = $this->normalizeTextNumber($text, $index, $isList);
        $textNumbersByLanguage[$number][$language] = TRUE;
      }
    }

    ksort($textNumbersByLanguage);
    $links = [];
    foreach ($textNumbersByLanguage as $textNumber => $languages) {
      $links[] = $this->buildLiturgicalTextLink($occurrence, $textType, (string) $textNumber);
      foreach (array_keys($languages) as $language) {
        if ($language === 'ru') {
          continue;
        }

        $links[] = $this->buildLiturgicalTextLink($occurrence, $textType, (string) $textNumber, $language);
      }
    }

    return $links;
  }

  /**
   * Builds one liturgical text sitemap link.
   *
   * @param array{saint_id: string, year: string, month: string, day: string} $occurrence
   *   Saint occurrence.
   * @param string $textType
   *   Route text type.
   * @param string $textNumber
   *   Text number.
   * @param string|null $language
   *   Optional non-default language code.
   *
   * @return array<string, string>
   *   Sitemap link row.
   */
  private function buildLiturgicalTextLink(array $occurrence, string $textType, string $textNumber, ?string $language = NULL): array {
    return [
      'url' => $this->urlBuilder->buildLiturgicalTextCanonicalAbsoluteUrl(
        $occurrence['year'],
        $occurrence['month'],
        $occurrence['day'],
        $occurrence['saint_id'],
        $textType,
        $textNumber,
        $language,
      ),
      'priority' => '0.4',
      'changefreq' => 'weekly',
    ];
  }

  /**
   * Loads akathist/canon payloads for every sitemap-supported text language.
   *
   * @return array<string, array<string, array<string, mixed>>>
   *   Payloads keyed by language and saint ID.
   */
  private function loadLiturgicalTextsByLanguage(array $saintIds, string $textType): array {
    $payloads = [];
    foreach (self::LITURGICAL_TEXT_LANGUAGES as $language) {
      $payloads[$language] = $textType === 'akathist'
        ? $this->calendarApi->getAkathistsByIds($saintIds, $language)
        : $this->calendarApi->getCanonsByIds($saintIds, $language);
    }

    return $payloads;
  }

  /**
   * Checks whether any language payload has at least one text row.
   *
   * @param array<string, array<string, array<string, mixed>>> $textsByLanguage
   *   API text payloads keyed by language and saint ID.
   * @param string $saintId
   *   Saint ID.
   * @param string $resource
   *   API resource name: "akathists" or "canons".
   */
  private function hasLiturgicalTextRowsByLanguage(array $textsByLanguage, string $saintId, string $resource): bool {
    $textType = $this->normalizeResourceTextType($resource);
    foreach (self::LITURGICAL_TEXT_LANGUAGES as $language) {
      if ($this->hasLiturgicalTextRows($textsByLanguage[$language][$saintId][$resource] ?? [], $textType)) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Checks whether an akathist/canon payload has at least one text row.
   */
  private function hasLiturgicalTextRows(mixed $texts, string $textType): bool {
    return $this->getLiturgicalTextRowNormalizer()->hasContentRows($texts, $textType);
  }

  /**
   * Normalizes an API text number, preserving keyed fallback maps.
   *
   * @param array<string, mixed> $text
   *   Text item.
   * @param int|string $index
   *   Text array index.
   * @param bool $isList
   *   TRUE when the original text collection is a PHP list.
   *
   * @return int
   *   One-based text number.
   */
  private function normalizeTextNumber(array $text, int|string $index, bool $isList): int {
    return $this->getLiturgicalTextRowNormalizer()->normalizeNumber($text, $index, $isList);
  }

  /**
   * Normalizes an API resource name to a route text type.
   */
  private function normalizeResourceTextType(string $resource): string {
    return $resource === 'canons' ? 'canon' : 'akathist';
  }

  /**
   * Returns the shared liturgical text row normalizer.
   */
  private function getLiturgicalTextRowNormalizer(): LiturgicalTextRowNormalizer {
    return $this->liturgicalTextRowNormalizer ?? new LiturgicalTextRowNormalizer();
  }

  /**
   * Collects the first chronological occurrence for each saint ID.
   *
   * @param \DateTimeImmutable $asOf
   *   The effective rebuild date.
   *
   * @return array<int, array{saint_id: string, year: string, month: string, day: string}>
   *   First occurrence list in chronological order.
   */
  private function collectSaintOccurrences(\DateTimeImmutable $asOf): array {
    $occurrences = [];
    $seenSaintIds = [];

    foreach ($this->getYearsToInclude($asOf) as $year) {
      for ($month = 1; $month <= 12; $month++) {
        $occurrences = [
          ...$occurrences,
          ...$this->collectMonthOccurrences($year, $month, $seenSaintIds),
        ];
      }
    }

    return $occurrences;
  }

  /**
   * Collects saint occurrences for one month.
   *
   * @param int $year
   *   Gregorian year.
   * @param int $month
   *   Gregorian month.
   * @param array<string, bool> $seenSaintIds
   *   Saint IDs that have already been emitted.
   *
   * @return array<int, array{saint_id: string, year: string, month: string, day: string}>
   *   First occurrence list in chronological order.
   */
  private function collectMonthOccurrences(int $year, int $month, array &$seenSaintIds): array {
    $monthData = $this->calendarApi->getMonthData($year, $month);
    if (!is_array($monthData) || $monthData === []) {
      return [];
    }

    ksort($monthData);
    $occurrences = [];
    foreach ($monthData as $dateKey => $dayData) {
      $occurrences = [
        ...$occurrences,
        ...$this->collectDayOccurrences((string) $dateKey, $dayData, $seenSaintIds),
      ];
    }

    return $occurrences;
  }

  /**
   * Collects saint occurrences for one day.
   *
   * @param string $dateKey
   *   API date key.
   * @param mixed $dayData
   *   Day payload.
   * @param array<string, bool> $seenSaintIds
   *   Saint IDs that have already been emitted.
   *
   * @return array<int, array{saint_id: string, year: string, month: string, day: string}>
   *   First occurrence list in chronological order.
   */
  private function collectDayOccurrences(string $dateKey, mixed $dayData, array &$seenSaintIds): array {
    if (!is_array($dayData)) {
      return [];
    }

    $dateParts = $this->parseDateKey($dateKey);
    if ($dateParts === NULL) {
      return [];
    }

    $occurrences = [];
    foreach ($dayData['saints'] ?? [] as $saint) {
      $occurrence = $this->buildSaintOccurrence($saint, $dateParts, $seenSaintIds);
      if ($occurrence !== NULL) {
        $occurrences[] = $occurrence;
      }
    }

    return $occurrences;
  }

  /**
   * Builds one saint occurrence.
   *
   * @param mixed $saint
   *   Saint payload.
   * @param array{year: string, month: string, day: string} $dateParts
   *   Parsed date parts.
   * @param array<string, bool> $seenSaintIds
   *   Saint IDs that have already been emitted.
   *
   * @return array{saint_id: string, year: string, month: string, day: string}|null
   *   First occurrence data, or NULL when unavailable.
   */
  private function buildSaintOccurrence(mixed $saint, array $dateParts, array &$seenSaintIds): ?array {
    if (!is_array($saint)) {
      return NULL;
    }

    $saintId = trim((string) ($saint['id'] ?? ''));
    if ($saintId === '' || isset($seenSaintIds[$saintId])) {
      return NULL;
    }

    $seenSaintIds[$saintId] = TRUE;

    return [
      'saint_id' => $saintId,
      'year' => $dateParts['year'],
      'month' => $dateParts['month'],
      'day' => $dateParts['day'],
    ];
  }

  /**
   * Loads hymnography in bounded batches to avoid oversized GET query strings.
   *
   * @param array<int, array{saint_id: string, year: string, month: string, day: string}> $occurrences
   *   First occurrence list in chronological order.
   *
   * @return array<string, array<string, mixed>>
   *   Hymnography payloads keyed by saint ID.
   */
  private function loadHymnographyByOccurrenceBatches(array $occurrences): array {
    $saintIds = array_map(static fn (array $occurrence): string => $occurrence['saint_id'], $occurrences);
    $hymnographyById = [];

    foreach (array_chunk($saintIds, self::HYMNOGRAPHY_BATCH_SIZE) as $saintIdBatch) {
      $hymnographyById += $this->calendarApi->getHymnographyByIds($saintIdBatch);
    }

    return $hymnographyById;
  }

  /**
   * Parses an API date key into route parameters.
   *
   * @return array{year: string, month: string, day: string}|null
   *   Parsed route parameters or NULL for invalid keys.
   */
  private function parseDateKey(string $dateKey): ?array {
    if (!preg_match('/^(?<year>\d{4})-(?<month>\d{2})-(?<day>\d{2})$/', $dateKey, $matches)) {
      return NULL;
    }

    return [
      'year' => $matches['year'],
      'month' => $matches['month'],
      'day' => $matches['day'],
    ];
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
