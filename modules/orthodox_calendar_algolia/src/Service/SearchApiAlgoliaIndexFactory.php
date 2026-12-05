<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar_algolia\Service;

use Algolia\AlgoliaSearch\Api\SearchClient;

/**
 * Builds Algolia clients for the configured search index.
 */
final class SearchApiAlgoliaIndexFactory implements AlgoliaIndexFactoryInterface {

  /**
   * {@inheritdoc}
   */
  public function createClient(string $applicationId, string $apiKey): SearchClient {
    return SearchClient::create($applicationId, $apiKey);
  }

}
