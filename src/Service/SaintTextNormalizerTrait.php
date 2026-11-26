<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Service;

/**
 * Shared text normalization helpers for saint preview builders.
 */
trait SaintTextNormalizerTrait {

  /**
   * Converts text containers into an associative language => value map.
   *
   * @return array<string, string>
   *   Normalized map by lang code.
   */
  private function normalizeTextsMap(mixed $texts): array {
    if (!is_array($texts)) {
      return [];
    }

    return array_is_list($texts)
      ? $this->normalizeTextList($texts)
      : $this->normalizeTextMap($texts);
  }

  /**
   * Normalizes a list of text values.
   *
   * @return array<string, string>
   *   Normalized map by lang code.
   */
  private function normalizeTextList(array $texts): array {
    $normalized = [];
    foreach ($texts as $item) {
      if (is_array($item)) {
        $this->addNormalizedText($normalized, (string) ($item['lang'] ?? ''), (string) ($item['value'] ?? ''));
      }
    }

    return $normalized;
  }

  /**
   * Normalizes a keyed text map.
   *
   * @return array<string, string>
   *   Normalized map by lang code.
   */
  private function normalizeTextMap(array $texts): array {
    $normalized = [];
    foreach ($texts as $lang => $value) {
      $this->addNormalizedText($normalized, (string) $lang, (string) $value);
    }

    return $normalized;
  }

  /**
   * Adds one normalized text value.
   *
   * @param array<string, string> $normalized
   *   Normalized text map.
   * @param string $lang
   *   Language code.
   * @param string $value
   *   Text value.
   */
  private function addNormalizedText(array &$normalized, string $lang, string $value): void {
    $langKey = mb_strtolower(trim($lang));
    $langValue = trim($value);
    if ($langKey !== '' && $langValue !== '') {
      $normalized[$langKey] = $langValue;
    }
  }

  /**
   * Selects the preferred display text from a normalized language map.
   *
   * @param array<string, string> $texts
   *   Normalized text map.
   *
   * @return array{lang: string, text: string}|null
   *   Preferred language/text pair, or NULL when no text exists.
   */
  private function selectPreferredText(array $texts): ?array {
    foreach (['cu', 'ru'] as $lang) {
      if (!empty($texts[$lang])) {
        return [
          'lang' => $lang,
          'text' => $texts[$lang],
        ];
      }
    }

    foreach ($texts as $lang => $text) {
      if ($text !== '') {
        return [
          'lang' => $lang,
          'text' => $text,
        ];
      }
    }

    return NULL;
  }

  /**
   * Builds UI labels for a translation language.
   *
   * @return array{show: string, hide: string, label: string, language: string}
   *   Toggle and content labels.
   */
  private function buildTranslationUiLabels(string $lang): array {
    return match ($lang) {
      'ru' => [
        'show' => 'Показать перевод',
        'hide' => 'Спрятать перевод',
        'label' => 'Перевод',
        'language' => 'Русский',
      ],
      'en' => [
        'show' => 'Show translation',
        'hide' => 'Hide translation',
        'label' => 'Translation',
        'language' => 'English',
      ],
      default => [
        'show' => 'Show translation (@lang)',
        'hide' => 'Hide translation (@lang)',
        'label' => 'Translation (@lang)',
        'language' => strtoupper($lang),
      ],
    };
  }

  /**
   * Normalizes text for comparison.
   */
  private function normalizeComparableText(string $text): string {
    return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
  }

}
