<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Hook;

use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Hook\Attribute\Hook;

/**
 * Discovers the bundled calendar translations.
 *
 * @internal
 */
final class LocaleHooks {

  /**
   * Constructs the hook implementation.
   */
  public function __construct(
    private readonly ModuleExtensionList $moduleList,
  ) {}

  /**
   * Implements hook_locale_translation_projects_alter().
   *
   * Points the bundled .po file at wherever Composer installed the module,
   * for example modules/custom/orthodox_calendar or
   * modules/contrib/orthodox_calendar.
   */
  #[Hook('locale_translation_projects_alter')]
  public function alterTranslationProjects(array &$projects): void {
    if (!isset($projects['orthodox_calendar'])) {
      return;
    }

    $path = $this->moduleList->getPath('orthodox_calendar');
    $projects['orthodox_calendar']['info']['interface translation server pattern'] = $path . '/translations/%project.%language.po';
  }

}
