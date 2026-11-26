<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar_algolia\Service;

/**
 * Provides the Algolia operations used by calendar sync.
 */
interface AlgoliaClientInterface {

  /**
   * Saves multiple objects to the configured Algolia index.
   *
   * @param array<int, array<string, mixed>> $objects
   *   Objects to save.
   */
  public function saveObjects(array $objects): void;

  /**
   * Deletes multiple objects from the configured Algolia index.
   *
   * @param array<int, string> $objectIds
   *   Object IDs to delete.
   */
  public function deleteObjects(array $objectIds): void;

}
