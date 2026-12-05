<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar_algolia\Service;

use Algolia\AlgoliaSearch\Api\SearchClient;
use Drupal\Core\Config\ConfigFactoryInterface;

/**
 * Thin Algolia client wrapper around the configured Search API index.
 */
final class SearchApiAlgoliaClient implements AlgoliaClientInterface {

  /**
   * Configured Algolia client.
   */
  private ?SearchClient $client = NULL;

  /**
   * Configured Algolia index name.
   */
  private string $indexName = '';

  /**
   * Creates a new Algolia client wrapper.
   */
  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly AlgoliaIndexFactoryInterface $indexFactory,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function saveObjects(array $objects): void {
    if ($objects === []) {
      return;
    }

    $client = $this->getClient();
    $client->saveObjects($this->indexName, $objects);
  }

  /**
   * {@inheritdoc}
   */
  public function deleteObjects(array $objectIds): void {
    if ($objectIds === []) {
      return;
    }

    $client = $this->getClient();
    $client->deleteObjects($this->indexName, $objectIds);
  }

  /**
   * Returns the configured Algolia client.
   */
  private function getClient(): SearchClient {
    if ($this->client === NULL) {
      $serverConfig = $this->configFactory->get('search_api.server.algolia');
      $indexConfig = $this->configFactory->get('search_api.index.algolia_search_index');
      $this->indexName = (string) $indexConfig->get('options.algolia_index_name');
      $this->client = $this->indexFactory->createClient(
        (string) $serverConfig->get('backend_config.application_id'),
        (string) $serverConfig->get('backend_config.api_key'),
      );
    }

    return $this->client;
  }

}
