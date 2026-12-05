<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Service;

/**
 * Normalizes akathist and canon API text rows.
 */
final class LiturgicalTextRowNormalizer {

  /**
   * Normalizes an API text number.
   *
   * API responses may be either zero-based lists or maps keyed by canonical
   * text number. When a row has no explicit number, list positions become
   * one-based route numbers, while keyed maps preserve their positive key.
   *
   * @param array<string, mixed> $text
   *   Text row.
   * @param int|string $index
   *   Text array index.
   * @param bool $isList
   *   TRUE when the original text collection is a PHP list.
   *
   * @return int
   *   One-based route number.
   */
  public function normalizeNumber(array $text, int|string $index, bool $isList): int {
    $number = (int) ($text['number'] ?? 0);
    if ($number > 0) {
      return $number;
    }

    if ($isList && is_int($index)) {
      return $index + 1;
    }

    if (is_int($index) && $index > 0) {
      return $index;
    }

    if (is_string($index) && ctype_digit($index) && (int) $index > 0) {
      return (int) $index;
    }

    return max(1, (int) $index + 1);
  }

  /**
   * Checks whether one text row has displayable body content.
   *
   * @param array<string, mixed> $text
   *   Text row.
   * @param string $textType
   *   Route text type: "akathist" or "canon".
   */
  public function hasContent(array $text, string $textType): bool {
    if ($textType === 'akathist') {
      return $this->hasHtmlRows($text['sections'] ?? [])
        || $this->hasHtmlRows($text['prayers'] ?? [])
        || trim(strip_tags((string) ($text['repeatEnding'] ?? ''))) !== '';
    }

    if ($textType === 'canon') {
      foreach ($text['odes'] ?? [] as $ode) {
        if (is_array($ode) && $this->hasHtmlRows($ode['items'] ?? [])) {
          return TRUE;
        }
      }

      return $this->hasHtmlRows($text['prayers'] ?? []);
    }

    return FALSE;
  }

  /**
   * Checks whether a text collection has at least one displayable row.
   */
  public function hasContentRows(mixed $texts, string $textType): bool {
    if (!is_array($texts)) {
      return FALSE;
    }

    foreach ($texts as $text) {
      if (is_array($text) && $this->hasContent($text, $textType)) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Checks whether a list contains at least one HTML row.
   */
  private function hasHtmlRows(mixed $items): bool {
    if (!is_array($items)) {
      return FALSE;
    }

    foreach ($items as $item) {
      $html = is_array($item) ? (string) ($item['html'] ?? '') : (string) $item;
      if (trim(strip_tags($html)) !== '') {
        return TRUE;
      }
    }

    return FALSE;
  }

}
