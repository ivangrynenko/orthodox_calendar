<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar_algolia\Service;

/**
 * Builds plain-text search bodies for calendar pages.
 */
final class CalendarSearchTextBuilder {

  /**
   * Builds full-text content for a day page.
   *
   * @param string $displayDate
   *   Human-readable day title.
   * @param array<string, mixed> $dayData
   *   Day payload.
   */
  public function buildDaySearchText(string $displayDate, array $dayData): string {
    $parts = [$displayDate];

    foreach ([
      $dayData['dayOfWeek'] ?? NULL,
      $dayData['fasting']['description'] ?? NULL,
      $dayData['fasting']['allowedFood'] ?? NULL,
    ] as $value) {
      $text = $this->normalizeText($value);
      if ($text !== '') {
        $parts[] = $text;
      }
    }

    foreach (['events', 'saints', 'icons_of_theotokos'] as $section) {
      foreach (($dayData[$section] ?? []) as $item) {
        if (!is_array($item)) {
          continue;
        }
        foreach (['name', 'label', 'description', 'allowedFood'] as $key) {
          $text = $this->normalizeText($item[$key] ?? NULL);
          if ($text !== '') {
            $parts[] = $text;
          }
        }
      }
    }

    return implode("\n\n", array_values(array_unique($parts)));
  }

  /**
   * Builds full-text content for a saint page.
   *
   * @param string $saintName
   *   Saint page title.
   * @param string $displayDate
   *   Human-readable linked calendar date.
   * @param array<string, mixed> $hymnography
   *   Hymnography payload.
   */
  public function buildSaintSearchText(string $saintName, string $displayDate, array $hymnography): string {
    $parts = [$this->normalizeText($saintName), $displayDate];

    foreach (['troparia', 'kontakia', 'prayers', 'magnifications'] as $section) {
      foreach (($hymnography[$section] ?? []) as $item) {
        if (!is_array($item)) {
          continue;
        }
        $text = $this->normalizeText($item['text'] ?? NULL);
        if ($text !== '') {
          $parts[] = $text;
        }
      }
    }

    foreach (['short', 'full'] as $variant) {
      foreach ($this->extractHagiographyTexts($hymnography['hagiography'][$variant] ?? NULL) as $text) {
        $text = $this->normalizeText($text);
        if ($text !== '') {
          $parts[] = $text;
        }
      }
    }

    return implode("\n\n", array_values(array_unique(array_filter($parts))));
  }

  /**
   * Builds full-text content for an akathist or canon page.
   *
   * @param string $title
   *   Text page title.
   * @param string $saintName
   *   Saint page title.
   * @param string $displayDate
   *   Human-readable linked calendar date.
   * @param array<string, mixed> $text
   *   Raw akathist/canon payload.
   *
   * @SuppressWarnings(PHPMD.CyclomaticComplexity)
   */
  public function buildLiturgicalTextSearchText(string $title, string $saintName, string $displayDate, array $text): string {
    $parts = [
      $this->normalizeText($title),
      $this->normalizeText($saintName),
      $displayDate,
    ];

    foreach (['sections', 'prayers'] as $section) {
      foreach (($text[$section] ?? []) as $item) {
        $candidate = is_array($item) ? ($item['html'] ?? '') : $item;
        $candidate = $this->normalizeText($candidate);
        if ($candidate !== '') {
          $parts[] = $candidate;
        }
      }
    }

    foreach (($text['odes'] ?? []) as $ode) {
      if (!is_array($ode)) {
        continue;
      }
      foreach (($ode['items'] ?? []) as $item) {
        $candidate = $this->normalizeText(is_array($item) ? ($item['html'] ?? '') : '');
        if ($candidate !== '') {
          $parts[] = $candidate;
        }
      }
    }

    return implode("\n\n", array_values(array_unique(array_filter($parts))));
  }

  /**
   * Normalizes mixed content into searchable plain text.
   */
  private function normalizeText(mixed $value): string {
    if (is_array($value)) {
      $value = implode(' ', array_map([$this, 'normalizeText'], $value));
    }

    $text = trim(strip_tags((string) $value));
    $text = preg_replace('/\s+/u', ' ', $text) ?? $text;

    return trim($text);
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

}
