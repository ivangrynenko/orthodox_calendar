<?php

declare(strict_types=1);

namespace Drupal\Tests\orthodox_calendar_algolia\Unit\Service;

use Algolia\AlgoliaSearch\Api\SearchClient;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\orthodox_calendar_algolia\Service\AlgoliaIndexFactoryInterface;
use Drupal\orthodox_calendar_algolia\Service\SearchApiAlgoliaClient;
use Drupal\orthodox_calendar_algolia\Service\SearchApiAlgoliaIndexFactory;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the SearchApiAlgoliaClient service.
 */
#[CoversClass(SearchApiAlgoliaClient::class)]
#[CoversClass(SearchApiAlgoliaIndexFactory::class)]
#[Group('orthodox_calendar_algolia')]
final class SearchApiAlgoliaClientTest extends UnitTestCase {

  /**
   * Verifies the wrapper delegates writes to the configured Algolia index.
   */
  public function testDelegatesWritesToConfiguredIndex(): void {
    $savedBatches = [];
    $deletedBatches = [];
    $factoryCalls = [];

    $sdkClient = $this->getMockBuilder(SearchClient::class)
      ->disableOriginalConstructor()
      ->onlyMethods(['saveObjects', 'deleteObjects'])
      ->getMock();
    $sdkClient->method('saveObjects')
      ->willReturnCallback(static function (string $indexName, array $objects) use (&$savedBatches): void {
        $savedBatches[] = [$indexName, $objects];
      });
    $sdkClient->method('deleteObjects')
      ->willReturnCallback(static function (string $indexName, array $objectIds) use (&$deletedBatches): void {
        $deletedBatches[] = [$indexName, $objectIds];
      });

    $factory = new class($factoryCalls, $sdkClient) implements AlgoliaIndexFactoryInterface {

      /**
       * Creates a fake factory that returns the shared test client.
       */
      public function __construct(
        public array &$factoryCalls,
        private SearchClient $sdkClient,
      ) {}

      /**
       * {@inheritdoc}
       */
      public function createClient(string $applicationId, string $apiKey): SearchClient {
        $this->factoryCalls[] = [
          'application_id' => $applicationId,
          'api_key' => $apiKey,
        ];

        return $this->sdkClient;
      }

    };

    $client = new SearchApiAlgoliaClient($this->createConfigFactory(), $factory);
    $client->saveObjects([
      ['objectID' => 'day-1', 'title' => 'Day 1'],
    ]);
    $client->deleteObjects(['day-1']);

    $this->assertSame([
      [
        'application_id' => 'app-id',
        'api_key' => 'api-key',
      ],
    ], $factoryCalls);
    $this->assertSame([
      [
        'algolia_search_index',
        [['objectID' => 'day-1', 'title' => 'Day 1']],
      ],
    ], $savedBatches);
    $this->assertSame([
      ['algolia_search_index', ['day-1']],
    ], $deletedBatches);
  }

  /**
   * Verifies empty batches short-circuit before touching the factory.
   */
  public function testEmptyBatchesDoNotCreateClient(): void {
    $factoryCalls = 0;
    $factory = new class($factoryCalls) implements AlgoliaIndexFactoryInterface {

      /**
       * Creates a fake factory that counts client creation attempts.
       */
      public function __construct(
        public int &$factoryCalls,
      ) {}

      /**
       * {@inheritdoc}
       */
      public function createClient(string $applicationId, string $apiKey): SearchClient {
        $this->factoryCalls++;

        throw new \LogicException('The factory should not be called for empty batches.');
      }

    };

    $client = new SearchApiAlgoliaClient($this->createConfigFactory(), $factory);
    $client->saveObjects([]);
    $client->deleteObjects([]);

    $this->assertSame(0, $factoryCalls);
  }

  /**
   * Verifies the production factory constructs the installed SDK client.
   */
  public function testFactoryCreatesSdkClient(): void {
    $factory = new SearchApiAlgoliaIndexFactory();
    $this->assertInstanceOf(SearchClient::class, $factory->createClient('app-id', 'api-key'));
  }

  /**
   * Verifies a delete initializes the index and propagates SDK failures.
   */
  public function testDeleteFailureIsNotSwallowed(): void {
    $sdkClient = $this->createMock(SearchClient::class);
    $sdkClient->expects($this->once())
      ->method('deleteObjects')
      ->with('algolia_search_index', ['day-1'])
      ->willThrowException(new \RuntimeException('Index write failed.'));
    $factory = $this->createMock(AlgoliaIndexFactoryInterface::class);
    $factory->expects($this->once())
      ->method('createClient')
      ->with('app-id', 'api-key')
      ->willReturn($sdkClient);

    $client = new SearchApiAlgoliaClient($this->createConfigFactory(), $factory);
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Index write failed.');
    $client->deleteObjects(['day-1']);
  }

  /**
   * Creates a config factory for the Algolia backend and index config.
   */
  private function createConfigFactory(): ConfigFactoryInterface {
    $serverConfig = $this->createMock(ImmutableConfig::class);
    $serverConfig->method('get')
      ->willReturnMap([
        ['backend_config.application_id', 'app-id'],
        ['backend_config.api_key', 'api-key'],
      ]);

    $indexConfig = $this->createMock(ImmutableConfig::class);
    $indexConfig->method('get')
      ->with('options.algolia_index_name')
      ->willReturn('algolia_search_index');

    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('get')
      ->willReturnMap([
        ['search_api.server.algolia', $serverConfig],
        ['search_api.index.algolia_search_index', $indexConfig],
      ]);

    return $configFactory;
  }

}
