<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Service;

use Drupal\Component\Utility\Xss;

/**
 * Normalizes saint hagiography variants.
 */
final class SaintHagiographyNormalizer {

  use SaintTextNormalizerTrait;

  /**
   * Normalizes one or more hagiography blocks.
   *
   * @return array<int, array<string, mixed>>
   *   Normalized blocks.
   */
  public function normalizeVariants(mixed $variants): array {
    if (!is_array($variants)) {
      return [];
    }

    if ($this->isVariantShape($variants)) {
      $variants = [$variants];
    }

    $normalized = [];
    foreach ($variants as $variant) {
      foreach ($this->normalizeVariant($variant) as $item) {
        $normalized[] = $item;
      }
    }

    usort($normalized, [$this, 'sortVariants']);

    return array_values($normalized);
  }

  /**
   * Sorts hagiography variants by delta when present.
   */
  public function sortVariants(array $left, array $right): int {
    $leftDelta = $left['delta'] ?? NULL;
    $rightDelta = $right['delta'] ?? NULL;

    if (is_int($leftDelta) && is_int($rightDelta)) {
      $deltaSort = $leftDelta <=> $rightDelta;
      if ($deltaSort !== 0) {
        return $deltaSort;
      }

      $languageVariantSort = ($left['is_language_variant'] ?? FALSE) <=> ($right['is_language_variant'] ?? FALSE);
      if ($languageVariantSort !== 0) {
        return $languageVariantSort;
      }

      return (string) ($left['language'] ?? '') <=> (string) ($right['language'] ?? '');
    }

    if (is_int($leftDelta)) {
      return -1;
    }

    return is_int($rightDelta) ? 1 : 0;
  }

  /**
   * Normalizes one hagiography block.
   *
   * @return array<int, array<string, mixed>>
   *   Normalized blocks.
   */
  private function normalizeVariant(mixed $variant): array {
    if (!is_array($variant)) {
      return [];
    }

    $texts = $this->normalizeTextsMap($variant['texts'] ?? []);
    $base = $this->selectPreferredText($texts);
    if ($base === NULL) {
      return [];
    }

    $titleTexts = $this->normalizeTextsMap($variant['title']['texts'] ?? []);
    $authorTexts = $this->normalizeTextsMap($variant['author']['texts'] ?? []);
    $normalized = [
      $this->buildVariantItem(
        $variant,
        $base['lang'],
        $this->sanitizeHtml($base['text']),
        $titleTexts[$base['lang']] ?? ($titleTexts['ru'] ?? ($titleTexts['cu'] ?? '')),
        $authorTexts[$base['lang']] ?? ($authorTexts['ru'] ?? ($authorTexts['cu'] ?? '')),
        $this->buildInlineTranslations($texts, $base['lang'], $base['text']),
        FALSE,
      ),
    ];

    foreach ($this->buildLanguageVariantItems($variant, $texts, $titleTexts, $authorTexts, $base['lang']) as $item) {
      $normalized[] = $item;
    }

    return $normalized;
  }

  /**
   * Builds one normalized hagiography item.
   *
   * @param array<string, mixed> $variant
   *   Raw hagiography variant.
   * @param string $lang
   *   Language code for this item.
   * @param string $text
   *   Sanitized hagiography HTML.
   * @param string $title
   *   Hagiography title for this language.
   * @param string $author
   *   Hagiography author for this language.
   * @param array<int, array<string, string>> $translations
   *   Inline translation entries.
   * @param bool $isLanguageVariant
   *   TRUE when this item is an additional language accordion.
   *
   * @return array<string, mixed>
   *   Normalized hagiography item.
   */
  private function buildVariantItem(
    array $variant,
    string $lang,
    string $text,
    string $title,
    string $author,
    array $translations,
    bool $isLanguageVariant,
  ): array {
    return [
      'delta' => $this->normalizeDelta($variant),
      'type' => trim((string) ($variant['type'] ?? '')),
      'language' => $lang,
      'title' => trim($title),
      'text' => $text,
      'translation' => $translations[0]['text'] ?? '',
      'translations' => $translations,
      'author' => trim($author),
      'has_translation' => $translations !== [],
      'is_language_variant' => $isLanguageVariant,
    ];
  }

  /**
   * Builds additional hagiography accordion items for non-primary languages.
   *
   * @param array<string, mixed> $variant
   *   Raw hagiography variant.
   * @param array<string, string> $texts
   *   Normalized text map.
   * @param array<string, string> $titleTexts
   *   Normalized title map.
   * @param array<string, string> $authorTexts
   *   Normalized author map.
   * @param string $baseLang
   *   Language code used for the visible base item.
   *
   * @return array<int, array<string, mixed>>
   *   Language-specific hagiography items.
   */
  private function buildLanguageVariantItems(
    array $variant,
    array $texts,
    array $titleTexts,
    array $authorTexts,
    string $baseLang,
  ): array {
    $items = [];
    foreach ($texts as $lang => $text) {
      if ($this->shouldRenderAsInlineTranslation($lang, $baseLang) || $text === '') {
        continue;
      }

      $items[] = $this->buildVariantItem(
        $variant,
        $lang,
        $this->sanitizeHtml($text),
        $titleTexts[$lang] ?? '',
        $authorTexts[$lang] ?? '',
        [],
        TRUE,
      );
    }

    return $items;
  }

  /**
   * Builds inline translation entries used for the legacy Russian translation.
   *
   * @param array<string, string> $texts
   *   Normalized text map.
   * @param string $baseLang
   *   Language code used for the visible base item.
   * @param string $baseText
   *   Visible base text used for duplicate comparisons.
   *
   * @return array<int, array<string, string>>
   *   Inline translation entries.
   */
  private function buildInlineTranslations(array $texts, string $baseLang, string $baseText): array {
    if ($baseLang !== 'cu' || empty($texts['ru'])) {
      return [];
    }

    if ($this->normalizeComparableText($baseText) === $this->normalizeComparableText($texts['ru'])) {
      return [];
    }

    $labels = $this->buildTranslationUiLabels('ru');
    return [
      [
        'lang' => 'ru',
        'text' => $this->sanitizeHtml($texts['ru']),
        'show_label' => $labels['show'],
        'hide_label' => $labels['hide'],
        'label' => $labels['label'],
        'language' => $labels['language'],
      ],
    ];
  }

  /**
   * Determines whether a language should stay as an inline translation.
   */
  private function shouldRenderAsInlineTranslation(string $lang, string $baseLang): bool {
    return $lang === $baseLang || ($baseLang === 'cu' && $lang === 'ru');
  }

  /**
   * Normalizes hagiography delta from supported keys.
   */
  private function normalizeDelta(array $variant): ?int {
    if (isset($variant['delta']) && is_numeric($variant['delta'])) {
      return (int) $variant['delta'];
    }

    if (isset($variant['sortOrder']) && is_numeric($variant['sortOrder'])) {
      return max(0, (int) $variant['sortOrder'] - 1);
    }

    return NULL;
  }

  /**
   * Returns TRUE when an array looks like a single hagiography block.
   */
  private function isVariantShape(array $variant): bool {
    foreach (['texts', 'title', 'author', 'type', 'delta', 'sortOrder'] as $key) {
      if (array_key_exists($key, $variant)) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Sanitizes hagiography HTML to a strict allowlist.
   */
  private function sanitizeHtml(string $html): string {
    return trim((string) call_user_func(Xss::class . '::filter', $html, [
      'a',
      'p',
      'br',
      'h2',
      'h3',
      'ul',
      'ol',
      'li',
      'strong',
      'em',
    ]));
  }

}
