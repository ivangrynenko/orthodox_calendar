<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Service;

use Drupal\Core\Language\LanguageDefault;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\Core\StringTranslation\TranslationManager;

/**
 * Normalizes troparia, kontakia, prayers, and magnifications.
 */
final class SaintHymnographyNormalizer {

  use SaintTextNormalizerTrait;
  use StringTranslationTrait;

  /**
   * Constructs the hymnography normalizer.
   */
  public function __construct(?TranslationInterface $stringTranslation = NULL) {
    $this->setStringTranslation($stringTranslation ?? new TranslationManager(new LanguageDefault(['id' => 'en'])));
  }

  /**
   * Normalizes one hymnography section array.
   *
   * @return array<int, array<string, mixed>>
   *   Normalized entries.
   */
  public function normalizeEntries(mixed $entries): array {
    if (!is_array($entries)) {
      return [];
    }

    $normalized = [];
    foreach ($entries as $entry) {
      $item = is_array($entry) ? $this->normalizeEntry($entry) : NULL;
      if ($item !== NULL) {
        $normalized[] = $item;
      }
    }

    return $normalized;
  }

  /**
   * Adds ordinal prayer headings when a saint has multiple prayers.
   *
   * @return array<int, array<string, mixed>>
   *   Prayer entries with optional ordinal headings.
   */
  public function normalizePrayerEntries(array $entries): array {
    if (count($entries) < 2) {
      return $entries;
    }

    foreach ($entries as $index => $entry) {
      $ordinal = isset($entry['delta']) && is_int($entry['delta']) ? $entry['delta'] + 1 : $index + 1;
      $entries[$index]['heading'] = (string) $this->t('Молитва @number-я', [
        '@number' => (string) max(1, $ordinal),
      ]);
    }

    return $entries;
  }

  /**
   * Normalizes one hymnography entry.
   *
   * @return array<string, mixed>|null
   *   Normalized entry or NULL.
   */
  private function normalizeEntry(array $entry): ?array {
    $texts = $this->normalizeTextsMap($entry['texts'] ?? []);
    $base = $this->selectPreferredText($texts);
    if ($base === NULL) {
      return NULL;
    }

    $translations = $this->buildPlainTranslations($texts, $base['lang'], $base['text']);

    return [
      'delta' => isset($entry['delta']) && is_numeric($entry['delta']) ? (int) $entry['delta'] : 0,
      'tone' => isset($entry['tone']) && is_numeric($entry['tone']) ? (int) $entry['tone'] : NULL,
      'text' => $base['text'],
      'translation' => $translations[0]['text'] ?? '',
      'translations' => $translations,
      'has_translation' => $translations !== [],
    ];
  }

  /**
   * Builds optional plain translation entries.
   *
   * @param array<string, string> $texts
   *   Normalized text map.
   * @param string $baseLang
   *   Language code used for the visible base text.
   * @param string $baseText
   *   Visible base text used for duplicate comparisons.
   *
   * @return array<int, array<string, string>>
   *   Translation entries keyed for the saint-page template.
   */
  private function buildPlainTranslations(array $texts, string $baseLang, string $baseText): array {
    $translations = [];
    foreach ($texts as $lang => $text) {
      if ($lang === $baseLang || $text === '') {
        continue;
      }

      if ($this->normalizeComparableText($baseText) === $this->normalizeComparableText($text)) {
        continue;
      }

      $labels = $this->buildTranslationUiLabels($lang);
      $translations[] = [
        'lang' => $lang,
        'text' => $text,
        'show_label' => $labels['show'],
        'hide_label' => $labels['hide'],
        'label' => $labels['label'],
        'language' => $labels['language'],
      ];
    }

    return $this->sortTranslations($translations);
  }

  /**
   * Sorts translations so Russian remains first, followed by English.
   *
   * @param array<int, array<string, string>> $translations
   *   Translation entries.
   *
   * @return array<int, array<string, string>>
   *   Sorted translation entries.
   */
  private function sortTranslations(array $translations): array {
    $weights = [
      'ru' => 0,
      'en' => 1,
    ];

    usort($translations, static function (array $left, array $right) use ($weights): int {
      $leftLang = $left['lang'] ?? '';
      $rightLang = $right['lang'] ?? '';
      $leftWeight = $weights[$leftLang] ?? 50;
      $rightWeight = $weights[$rightLang] ?? 50;

      return $leftWeight === $rightWeight
        ? $leftLang <=> $rightLang
        : $leftWeight <=> $rightWeight;
    });

    return array_values($translations);
  }

}
