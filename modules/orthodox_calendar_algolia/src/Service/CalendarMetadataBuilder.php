<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar_algolia\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\GeneratedUrl;
use Drupal\Core\Routing\UrlGeneratorInterface;

/**
 * Builds metadata used by calendar pages and Algolia records.
 *
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity)
 */
final class CalendarMetadataBuilder {

  private const DESCRIPTION_CHAR_LIMIT = 300;

  /**
   * Creates a new metadata builder.
   */
  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly UrlGeneratorInterface $urlGenerator,
  ) {}

  /**
   * Builds metadata for the calendar landing page.
   *
   * @return array<string, string>
   *   Normalized metadata array.
   */
  public function buildLandingMetadata(): array {
    $title = 'Православный календарь';
    $description = 'Православный календарь на каждый день: праздники, посты, чтения и память святых.';
    $path = $this->generateUrl('orthodox_calendar.today', []);
    $canonical = $this->generateAbsoluteUrl('orthodox_calendar.today', []);

    return $this->buildMetadataArray(
      $title,
      $description,
      $path,
      $canonical,
      ogType: 'website',
    );
  }

  /**
   * Builds metadata for a calendar day page.
   *
   * @param string $year
   *   Gregorian year.
   * @param string $month
   *   Gregorian month.
   * @param string $day
   *   Gregorian day.
   * @param array<string, mixed> $dayData
   *   Day payload from the API.
   *
   * @return array<string, string>
   *   Normalized metadata array.
   */
  public function buildDayMetadata(string $year, string $month, string $day, array $dayData): array {
    $title = $this->formatRussianDate($year, $month, $day);
    $path = $this->generateUrl('orthodox_calendar.day', [
      'year' => $year,
      'month' => $month,
      'day' => $day,
    ]);
    $canonical = $this->generateAbsoluteUrl('orthodox_calendar.day', [
      'year' => $year,
      'month' => $month,
      'day' => $day,
    ]);

    $parts = array_filter([
      trim((string) ($dayData['dayOfWeek'] ?? '')),
      trim((string) ($dayData['fasting']['description'] ?? '')),
      $this->implodeNames($dayData['events'] ?? [], 2),
      $this->implodeNames($dayData['saints'] ?? [], 2),
    ]);

    $description = trim($title . '. ' . implode('. ', $parts));

    return $this->buildMetadataArray($title, $description, $path, $canonical);
  }

  /**
   * Builds metadata for a saint page.
   *
   * @param string $year
   *   Gregorian year.
   * @param string $month
   *   Gregorian month.
   * @param string $day
   *   Gregorian day.
   * @param array<string, mixed> $saint
   *   Saint payload.
   * @param array<string, mixed> $hymnography
   *   Hymnography payload for the saint.
   *
   * @return array<string, string>
   *   Normalized metadata array.
   */
  public function buildSaintMetadata(string $year, string $month, string $day, array $saint, array $hymnography): array {
    $saintId = trim((string) ($saint['id'] ?? ''));
    $title = trim((string) ($saint['name'] ?? '')) ?: 'Святой';
    $displayDate = $this->formatRussianDate($year, $month, $day);

    $path = $this->generateUrl('orthodox_calendar.saint', [
      'year' => $year,
      'month' => $month,
      'day' => $day,
      'saint_id' => $saintId,
    ]);
    $canonical = $this->generateAbsoluteUrl('orthodox_calendar.saint', [
      'year' => $year,
      'month' => $month,
      'day' => $day,
      'saint_id' => $saintId,
    ]);

    $description = trim(implode('. ', array_filter([
      sprintf('%s, %s', $title, $displayDate),
      $this->extractFirstHymnographySummary($hymnography),
    ])));

    return $this->buildMetadataArray($title, $description, $path, $canonical);
  }

  /**
   * Builds metadata for a saint akathist or canon page.
   *
   * @param string $year
   *   Gregorian year.
   * @param string $month
   *   Gregorian month.
   * @param string $day
   *   Gregorian day.
   * @param array<string, mixed> $saint
   *   Normalized saint payload.
   * @param array<string, mixed> $text
   *   Normalized text page metadata.
   * @param array<string, mixed> $rawText
   *   Raw API text item.
   * @param string $language
   *   Active text language.
   *
   * @return array<string, string>
   *   Normalized metadata array.
   */
  public function buildLiturgicalTextMetadata(string $year, string $month, string $day, array $saint, array $text, array $rawText, string $language = 'ru'): array {
    $saintId = trim((string) ($saint['id'] ?? ''));
    $textType = trim((string) ($text['content_surface'] ?? ''));
    $routeTextType = $textType === 'canon' ? 'canon' : 'akathist';
    $textNumber = (string) max(1, (int) ($text['number'] ?? $rawText['number'] ?? 1));
    $title = trim((string) ($text['title'] ?? $rawText['title'] ?? '')) ?: (string) ($text['label'] ?? 'Акафист');
    $saintName = trim((string) ($saint['name'] ?? ''));
    $displayDate = $this->formatRussianDate($year, $month, $day);

    $routeParameters = [
      'year' => $year,
      'month' => $month,
      'day' => $day,
      'saint_id' => $saintId,
      'text_type' => $routeTextType,
      'text_number' => $textNumber,
    ];
    $language = $this->normalizeMetadataLanguage($language);
    $routeOptions = $language === 'ru' ? [] : ['query' => ['lang' => $language]];
    $path = $this->generateUrl('orthodox_calendar.saint_liturgical_text', $routeParameters, $routeOptions);
    $canonical = $this->generateAbsoluteUrl('orthodox_calendar.saint_liturgical_text', $routeParameters, $routeOptions);

    $description = trim(implode('. ', array_filter([
      $title,
      $saintName !== '' ? sprintf('%s, %s', $saintName, $displayDate) : $displayDate,
      $this->extractFirstLiturgicalTextSummary($rawText),
    ])));

    return $this->buildMetadataArray($title, $description, $path, $canonical, $routeTextType, $language);
  }

  /**
   * Builds html_head metadata attachments.
   *
   * @param array<string, string> $metadata
   *   Metadata array.
   * @param bool $includeJsonLd
   *   Whether to attach schema.org Article JSON-LD.
   *
   * @return array<int, array<int|string, mixed>>
   *   html_head attachment definitions.
   *
   * @SuppressWarnings(PHPMD.BooleanArgumentFlag)
   * @SuppressWarnings(PHPMD.ExcessiveMethodLength)
   */
  public function buildHtmlHeadAttachments(array $metadata, bool $includeJsonLd = FALSE): array {
    $attachments = [
      [
        [
          '#tag' => 'link',
          '#attributes' => [
            'rel' => 'canonical',
            'href' => $metadata['canonical'],
          ],
        ],
        'canonical_url',
      ],
      [
        [
          '#tag' => 'meta',
          '#attributes' => [
            'name' => 'description',
            'content' => $metadata['description'],
          ],
        ],
        'description',
      ],
      [
        [
          '#tag' => 'meta',
          '#attributes' => [
            'property' => 'og:type',
            'content' => $metadata['og_type'] ?? 'article',
          ],
        ],
        'og_type',
      ],
      [
        [
          '#tag' => 'meta',
          '#attributes' => [
            'property' => 'og:title',
            'content' => $metadata['title'],
          ],
        ],
        'og_title',
      ],
      [
        [
          '#tag' => 'meta',
          '#attributes' => [
            'property' => 'og:description',
            'content' => $metadata['og_description'],
          ],
        ],
        'og_description',
      ],
      [
        [
          '#tag' => 'meta',
          '#attributes' => [
            'property' => 'og:url',
            'content' => $metadata['canonical'],
          ],
        ],
        'og_url',
      ],
      [
        [
          '#tag' => 'meta',
          '#attributes' => [
            'name' => 'twitter:card',
            'content' => 'summary',
          ],
        ],
        'twitter_cards_type',
      ],
      [
        [
          '#tag' => 'meta',
          '#attributes' => [
            'name' => 'twitter:title',
            'content' => $metadata['title'],
          ],
        ],
        'twitter_cards_title',
      ],
      [
        [
          '#tag' => 'meta',
          '#attributes' => [
            'name' => 'twitter:description',
            'content' => $metadata['description'],
          ],
        ],
        'twitter_cards_description',
      ],
    ];

    if ($includeJsonLd) {
      $attachments[] = [
        [
          '#tag' => 'script',
          '#attributes' => [
            'type' => 'application/ld+json',
          ],
          '#value' => $this->encodeInlineJsonLd($this->buildArticleJsonLd($metadata)),
        ],
        'orthodox_calendar_algolia_json_ld_article',
      ];
    }

    return $attachments;
  }

  /**
   * Formats a display date in Russian.
   */
  private function formatRussianDate(string $year, string $month, string $day): string {
    $date = new \DateTimeImmutable(sprintf('%s-%s-%s', $year, $month, $day), $this->getSiteTimezone());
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

    return $date->format('j') . ' ' . ($months[$date->format('m')] ?? '') . ' ' . $date->format('Y');
  }

  /**
   * Returns the site timezone.
   */
  private function getSiteTimezone(): \DateTimeZone {
    $timezone = (string) ($this->configFactory->get('system.date')->get('timezone.default') ?: date_default_timezone_get());

    return new \DateTimeZone($timezone);
  }

  /**
   * Generates a calendar route url.
   */
  private function generateUrl(string $routeName, array $parameters, array $options = []): string {
    return $this->generateRouteUrl($routeName, $parameters, $options);
  }

  /**
   * Generates an absolute calendar route url.
   *
   * @param string $routeName
   *   Route name.
   * @param array<string, mixed> $parameters
   *   Route parameters.
   * @param array<string, mixed> $options
   *   Route options.
   */
  private function generateAbsoluteUrl(string $routeName, array $parameters, array $options = []): string {
    return $this->generateRouteUrl($routeName, $parameters, ['absolute' => TRUE] + $options);
  }

  /**
   * Generates a calendar route url with route options.
   *
   * @param string $routeName
   *   Route name.
   * @param array<string, mixed> $parameters
   *   Route parameters.
   * @param array<string, mixed> $options
   *   Route generation options.
   */
  private function generateRouteUrl(string $routeName, array $parameters, array $options = []): string {
    $generated = $this->urlGenerator->generateFromRoute(
      $routeName,
      $parameters,
      $options,
      FALSE,
    );

    if ($generated instanceof GeneratedUrl) {
      return $generated->getGeneratedUrl();
    }

    return $generated;
  }

  /**
   * Builds the normalized metadata field set.
   *
   * @return array<string, string>
   *   Metadata array.
   */
  private function buildMetadataArray(string $title, string $description, string $path, string $canonical, string $contentSurface = '', string $language = 'ru', string $ogType = 'article'): array {
    $description = $this->truncateText($this->normalizeSummaryText($description), self::DESCRIPTION_CHAR_LIMIT);

    return [
      'title' => $title,
      'description' => $description,
      'summary' => $description,
      'meta_description' => $description,
      'og_description' => $description,
      'og_type' => $ogType,
      'path' => $path,
      'canonical' => $canonical,
      'content_surface' => $contentSurface,
      'language' => $this->normalizeMetadataLanguage($language),
    ];
  }

  /**
   * Builds schema.org Article JSON-LD.
   *
   * @param array<string, string> $metadata
   *   Metadata array.
   *
   * @return array<string, mixed>
   *   JSON-LD data.
   */
  private function buildArticleJsonLd(array $metadata): array {
    return [
      '@context' => 'https://schema.org',
      '@type' => 'Article',
      'headline' => $metadata['title'],
      'description' => $metadata['description'],
      'url' => $metadata['canonical'],
      'mainEntityOfPage' => [
        '@type' => 'WebPage',
        '@id' => $metadata['canonical'],
      ],
      'inLanguage' => $metadata['language'] ?? 'ru',
      'isPartOf' => [
        '@type' => 'WebSite',
        'name' => 'Исповедник',
      ],
    ];
  }

  /**
   * Encodes JSON-LD for safe embedding inside an inline script element.
   *
   * Slashes stay unescaped so URLs remain readable, but "<", ">" and "&" are
   * emitted as unicode escapes so a "</script>" sequence in any value cannot
   * break out of the inline application/ld+json element.
   *
   * @param array<string, mixed> $data
   *   JSON-LD data.
   *
   * @return string
   *   The encoded JSON-LD string.
   */
  private function encodeInlineJsonLd(array $data): string {
    $json = json_encode($data, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);

    $escaped = [
      sprintf('\u%04X', 0x3C),
      sprintf('\u%04X', 0x3E),
      sprintf('\u%04X', 0x26),
    ];

    return str_replace(['<', '>', '&'], $escaped, $json);
  }

  /**
   * Normalizes metadata language values to supported page language codes.
   */
  private function normalizeMetadataLanguage(string $language): string {
    $normalized = mb_strtolower(trim($language));
    return in_array($normalized, ['ru', 'cu', 'en'], TRUE) ? $normalized : 'ru';
  }

  /**
   * Extracts up to the requested number of names from payload items.
   *
   * @param array<int, mixed> $items
   *   Payload items.
   * @param int $limit
   *   Maximum number of names to include.
   */
  private function implodeNames(array $items, int $limit): string {
    $names = [];
    foreach ($items as $item) {
      if (!is_array($item)) {
        continue;
      }
      $name = trim((string) ($item['name'] ?? $item['label'] ?? ''));
      if ($name === '') {
        continue;
      }
      $names[] = $name;
      if (count($names) >= $limit) {
        break;
      }
    }

    return implode(', ', $names);
  }

  /**
   * Extracts a short textual summary from hymnography.
   *
   * @param array<string, mixed> $hymnography
   *   Hymnography payload.
   */
  private function extractFirstHymnographySummary(array $hymnography): string {
    foreach (['short', 'full'] as $variant) {
      foreach ($this->extractHagiographyTexts($hymnography['hagiography'][$variant] ?? NULL) as $text) {
        $text = $this->normalizeSummaryText($text);
        if ($text !== '') {
          return $text;
        }
      }
    }

    foreach (['troparia', 'kontakia', 'prayers', 'magnifications'] as $section) {
      foreach (($hymnography[$section] ?? []) as $item) {
        if (!is_array($item)) {
          continue;
        }
        $text = trim((string) ($item['text'] ?? ''));
        if ($text !== '') {
          return $text;
        }
      }
    }

    return '';
  }

  /**
   * Extracts a short summary from one akathist/canon payload.
   *
   * @param array<string, mixed> $text
   *   Raw text item.
   *
   * @SuppressWarnings(PHPMD.CyclomaticComplexity)
   */
  private function extractFirstLiturgicalTextSummary(array $text): string {
    foreach (['sections', 'prayers'] as $section) {
      foreach (($text[$section] ?? []) as $item) {
        $candidate = is_array($item) ? ($item['html'] ?? '') : $item;
        $summary = $this->normalizeSummaryText($candidate);
        if ($summary !== '') {
          return $summary;
        }
      }
    }

    foreach (($text['odes'] ?? []) as $ode) {
      if (!is_array($ode)) {
        continue;
      }
      foreach (($ode['items'] ?? []) as $item) {
        $summary = $this->normalizeSummaryText(is_array($item) ? ($item['html'] ?? '') : '');
        if ($summary !== '') {
          return $summary;
        }
      }
    }

    return '';
  }

  /**
   * Extracts raw text candidates from one hagiography variant or list.
   *
   * @return array<int, mixed>
   *   Raw text candidates.
   */
  private function extractHagiographyTexts(mixed $variant): array {
    if (!is_array($variant)) {
      return [];
    }

    if (array_key_exists('texts', $variant)) {
      return is_array($variant['texts']) ? $variant['texts'] : [];
    }

    $texts = [];
    foreach ($variant as $item) {
      $texts = [...$texts, ...$this->extractHagiographyTexts($item)];
    }

    return $texts;
  }

  /**
   * Normalizes mixed hymnography values into a summary-friendly string.
   */
  private function normalizeSummaryText(mixed $value): string {
    if (is_array($value)) {
      $value = implode(' ', array_map([$this, 'normalizeSummaryText'], $value));
    }

    $text = trim(strip_tags((string) $value));
    $text = preg_replace('/\s+/u', ' ', $text) ?? $text;

    return trim($text);
  }

  /**
   * Truncates metadata text without cutting words mid-stream when possible.
   */
  private function truncateText(string $text, int $limit): string {
    if (mb_strlen($text) <= $limit) {
      return $text;
    }

    $truncated = trim(mb_substr($text, 0, max(1, $limit - 3)));
    $lastSpace = mb_strrpos($truncated, ' ');
    if ($lastSpace !== FALSE && $lastSpace > (int) floor($limit * 0.6)) {
      $truncated = trim(mb_substr($truncated, 0, $lastSpace));
    }

    return $truncated . '...';
  }

}
