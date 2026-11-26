<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar_algolia\Service;

use Algolia\AlgoliaSearch\Api\SearchClient;

/**
 * Creates Algolia clients for the configured search index.
 */
interface AlgoliaIndexFactoryInterface {

  /**
   * Creates an Algolia client for the provided credentials.
   */
  public function createClient(string $applicationId, string $apiKey): SearchClient;

}
