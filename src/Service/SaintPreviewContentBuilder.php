<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Service;

use Drupal\Core\Language\LanguageDefault;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\Core\StringTranslation\TranslationManager;

/**
 * Normalizes hymnography payloads into saint-page preview content.
 */
final class SaintPreviewContentBuilder {

  use StringTranslationTrait;

  /**
   * Constructs the preview content builder.
   */
  public function __construct(
    private readonly SaintHagiographyLabelResolver $saintHagiographyLabelResolver,
    private readonly SaintHymnographyNormalizer $hymnographyNormalizer,
    private readonly SaintHagiographyNormalizer $hagiographyNormalizer,
    ?TranslationInterface $stringTranslation = NULL,
  ) {
    $this->setStringTranslation($stringTranslation ?? new TranslationManager(new LanguageDefault(['id' => 'en'])));
  }

  /**
   * Normalizes saint payload into Twig-ready section model.
   *
   * @param array<string, mixed> $item
   *   Raw hymnography payload for one saint.
   *
   * @return array<string, mixed>
   *   Prepared section data.
   */
  public function prepareSaintContent(array $item): array {
    return $this->preparePreviewContent($item, 'saint');
  }

  /**
   * Normalizes narrative content for a resolved page label context.
   *
   * @return array<string, mixed>
   *   Prepared section data.
   */
  public function prepareContent(array $item, string $labelContext): array {
    return $this->preparePreviewContent($item, $labelContext);
  }

  /**
   * Normalizes Theotokos icon saint payload into Twig-ready section model.
   *
   * @return array<string, mixed>
   *   Prepared section data.
   */
  public function prepareTheotokosSaintContent(array $item): array {
    return $this->preparePreviewContent($item, 'theotokos_icon');
  }

  /**
   * Normalizes payload into Twig-ready section model.
   *
   * @return array<string, mixed>
   *   Prepared section data.
   */
  private function preparePreviewContent(array $item, string $labelContext): array {
    $troparia = $this->hymnographyNormalizer->normalizeEntries($item['troparia'] ?? []);
    $kontakia = $this->hymnographyNormalizer->normalizeEntries($item['kontakia'] ?? []);
    $prayers = $this->hymnographyNormalizer->normalizePrayerEntries(
      $this->hymnographyNormalizer->normalizeEntries($item['prayers'] ?? [])
    );
    $magnifications = $this->hymnographyNormalizer->normalizeEntries($item['magnifications'] ?? []);

    $hagiography = is_array($item['hagiography'] ?? NULL) ? $item['hagiography'] : [];
    $shortItems = $this->hagiographyNormalizer->normalizeVariants($hagiography['short'] ?? []);
    $fullItems = $this->hagiographyNormalizer->normalizeVariants($hagiography['full'] ?? []);
    $hagiographyType = $this->resolveHagiographyType($shortItems, $fullItems);
    $labels = $this->saintHagiographyLabelResolver->resolve($labelContext, $hagiographyType);
    $usesHistoryLabels = $hagiographyType === 'history';
    $shortItems = $this->applyHagiographySummaryLabels($shortItems, 'short', $labels['short'], $usesHistoryLabels);
    $fullItems = $this->applyHagiographySummaryLabels($fullItems, 'full', $labels['full'], $usesHistoryLabels);

    return [
      'troparia' => $troparia,
      'kontakia' => $kontakia,
      'prayers' => $prayers,
      'magnifications' => $magnifications,
      'hagiography_short' => $shortItems[0] ?? NULL,
      'hagiography_full' => $fullItems[0] ?? NULL,
      'hagiography_short_items' => $shortItems,
      'hagiography_full_items' => $fullItems,
      'hagiography_labels' => $labels,
      'has_translations' => $this->hasAnyVisibleTranslations([
        $troparia,
        $kontakia,
        $prayers,
        $magnifications,
        $shortItems,
        $fullItems,
      ]),
    ];
  }

  /**
   * Resolves the narrative type from normalized hagiography variants.
   */
  private function resolveHagiographyType(array $shortItems, array $fullItems): string {
    return (string) (($fullItems[0]['type'] ?? NULL) ?: ($shortItems[0]['type'] ?? ''));
  }

  /**
   * Applies summary labels to one or more hagiography blocks.
   *
   * @return array<int, array<string, mixed>>
   *   Hagiography blocks with summary labels.
   */
  private function applyHagiographySummaryLabels(array $variants, string $fallbackKey, string $fallbackLabel, bool $usesHistoryLabels): array {
    $countsByLanguage = [];
    foreach ($variants as $variant) {
      $language = (string) ($variant['language'] ?? 'base');
      $countsByLanguage[$language] = ($countsByLanguage[$language] ?? 0) + 1;
    }

    $seenByLanguage = [];
    $labeledVariants = [];

    foreach ($variants as $variant) {
      $language = (string) ($variant['language'] ?? 'base');
      $seenByLanguage[$language] = ($seenByLanguage[$language] ?? 0) + 1;
      $summaryLabel = trim((string) ($variant['title'] ?? ''));
      if ($summaryLabel === '') {
        $localizedFallbackLabel = $this->localizeHagiographyFallbackLabel(
          $fallbackKey,
          $fallbackLabel,
          $language,
          $usesHistoryLabels,
        );
        $ordinal = isset($variant['delta']) && is_int($variant['delta'])
          ? $variant['delta'] + 1
          : $seenByLanguage[$language];
        $summaryLabel = $countsByLanguage[$language] > 1
          ? (string) $this->t('@label @number', [
            '@label' => $localizedFallbackLabel,
            '@number' => (string) max(1, $ordinal),
          ])
          : $localizedFallbackLabel;
      }

      $variant['summary_label'] = $summaryLabel;
      $labeledVariants[] = $variant;
    }

    return $labeledVariants;
  }

  /**
   * Localizes hagiography fallback labels for language-specific accordions.
   */
  private function localizeHagiographyFallbackLabel(string $fallbackKey, string $fallbackLabel, string $language, bool $usesHistoryLabels): string {
    if ($language !== 'en') {
      return $fallbackLabel;
    }

    return match ($fallbackKey) {
      'short' => $usesHistoryLabels
        ? (string) $this->t('Brief History', [], ['langcode' => 'en'])
        : (string) $this->t('Short Life', [], ['langcode' => 'en']),
      'full' => $usesHistoryLabels
        ? (string) $this->t('Detailed History', [], ['langcode' => 'en'])
        : (string) $this->t('Full Life', [], ['langcode' => 'en']),
      default => $fallbackLabel,
    };
  }

  /**
   * Returns TRUE when any prepared section has visible translations.
   *
   * @param array<int, array<int, array<string, mixed>>> $sections
   *   Prepared saint-page content sections.
   */
  private function hasAnyVisibleTranslations(array $sections): bool {
    foreach ($sections as $section) {
      foreach ($section as $entry) {
        if (($entry['has_translation'] ?? FALSE) === TRUE || ($entry['is_language_variant'] ?? FALSE) === TRUE) {
          return TRUE;
        }
      }
    }

    return FALSE;
  }

}
