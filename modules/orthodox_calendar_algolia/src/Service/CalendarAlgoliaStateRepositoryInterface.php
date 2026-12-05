<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar_algolia\Service;

/**
 * Stores incremental Algolia manifests for calendar pages.
 */
interface CalendarAlgoliaStateRepositoryInterface {

  /**
   * Loads all manifests keyed by page key.
   *
   * @return array<string, array<string, mixed>>
   *   Stored manifests.
   */
  public function loadAllByPageKey(): array;

  /**
   * Saves a page manifest.
   *
   * @param array<string, mixed> $manifest
   *   Manifest payload.
   */
  public function save(array $manifest): void;

  /**
   * Deletes a stored manifest by page key.
   */
  public function delete(string $pageKey): void;

}
