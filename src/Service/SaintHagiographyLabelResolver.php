<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Service;

use Drupal\Core\Language\LanguageDefault;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\Core\StringTranslation\TranslationManager;

/**
 * Resolves saint-page history/hagiography labels.
 */
final class SaintHagiographyLabelResolver {

  use StringTranslationTrait;

  /**
   * Constructs the label resolver.
   *
   * @param \Drupal\Core\StringTranslation\TranslationInterface|null $stringTranslation
   *   Translates the English source labels into the interface language.
   */
  public function __construct(?TranslationInterface $stringTranslation = NULL) {
    $this->setStringTranslation($stringTranslation ?? new TranslationManager(new LanguageDefault(['id' => 'en'])));
  }

  /**
   * Builds the saint-page narrative labels for the current item.
   *
   * @return array{section: string, short: string, full: string}
   *   Section title and summary labels.
   */
  public function resolve(string $labelContext, string $fullType): array {
    if ($fullType !== 'history') {
      return [
        'section' => (string) $this->t('Life'),
        'short' => (string) $this->t('Short Life'),
        'full' => (string) $this->t('Full Life'),
      ];
    }

    $section = match ($labelContext) {
      'theotokos_icon' => $this->t('History of the icon'),
      'feast' => $this->t('History of the feast'),
      default => $this->t('History'),
    };

    return [
      'section' => (string) $section,
      'short' => (string) $this->t('Brief History'),
      'full' => (string) $this->t('Detailed History'),
    ];
  }

}
