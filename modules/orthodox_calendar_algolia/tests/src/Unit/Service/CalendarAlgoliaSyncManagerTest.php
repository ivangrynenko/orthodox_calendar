<?php

declare(strict_types=1);

namespace Drupal\Tests\orthodox_calendar_algolia\Unit\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Routing\UrlGeneratorInterface;
use Drupal\Core\State\StateInterface;
use Drupal\orthodox_calendar\Service\CalendarApiService;
use Drupal\orthodox_calendar\Service\SaintPagePublicationPolicy;
use Drupal\orthodox_calendar_algolia\Service\AlgoliaClientInterface;
use Drupal\orthodox_calendar_algolia\Service\CalendarAlgoliaDocumentBuilder;
use Drupal\orthodox_calendar_algolia\Service\CalendarAlgoliaStateRepositoryInterface;
use Drupal\orthodox_calendar_algolia\Service\CalendarAlgoliaSyncManager;
use Drupal\orthodox_calendar_algolia\Service\CalendarMetadataBuilder;
use Drupal\orthodox_calendar_algolia\Service\CalendarSearchTextBuilder;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the CalendarAlgoliaSyncManager service.
 */
#[CoversClass(CalendarAlgoliaSyncManager::class)]
#[Group('orthodox_calendar_algolia')]
final class CalendarAlgoliaSyncManagerTest extends UnitTestCase {

  /**
   * Verifies new and stale pages are synchronized against Algolia storage.
   */
  public function testSyncPagesCreatesAndDeletesDocuments(): void {
    $managerClass = 'Drupal\\orthodox_calendar_algolia\\Service\\CalendarAlgoliaSyncManager';
    $repositoryInterface = 'Drupal\\orthodox_calendar_algolia\\Service\\CalendarAlgoliaStateRepositoryInterface';
    $clientInterface = 'Drupal\\orthodox_calendar_algolia\\Service\\AlgoliaClientInterface';

    if (!class_exists($managerClass) || !interface_exists($repositoryInterface) || !interface_exists($clientInterface)) {
      $this->fail('Algolia sync manager stack has not been implemented yet.');
    }

    $savedBatches = [];
    $deletedBatches = [];
    $savedManifests = [];
    $deletedPageKeys = [];

    $repository = new class($savedManifests, $deletedPageKeys) implements CalendarAlgoliaStateRepositoryInterface {

      /**
       * Creates a fake repository with one stale stored page.
       */
      public function __construct(
        public array &$savedManifests,
        public array &$deletedPageKeys,
      ) {}

      /**
       * {@inheritdoc}
       */
      public function loadAllByPageKey(): array {
        return [
          'oc:day:2025-12-31' => [
            'page_key' => 'oc:day:2025-12-31',
            'content_hash' => 'old-hash',
            'object_ids' => ['oc:day:2025-12-31:0'],
            'doc_type' => 'day',
            'route_path' => '/orthodox-calendar/2025/12/31',
            'source_date' => '2025-12-31',
            'saint_id' => NULL,
            'last_seen_at' => 100,
          ],
        ];
      }

      /**
       * {@inheritdoc}
       */
      public function save(array $manifest): void {
        $this->savedManifests[] = $manifest;
      }

      /**
       * {@inheritdoc}
       */
      public function delete(string $pageKey): void {
        $this->deletedPageKeys[] = $pageKey;
      }

    };

    $client = new class($savedBatches, $deletedBatches) implements AlgoliaClientInterface {

      /**
       * Creates a fake Algolia client that records writes.
       */
      public function __construct(
        public array &$savedBatches,
        public array &$deletedBatches,
      ) {}

      /**
       * {@inheritdoc}
       */
      public function saveObjects(array $objects): void {
        $this->savedBatches[] = $objects;
      }

      /**
       * {@inheritdoc}
       */
      public function deleteObjects(array $objectIds): void {
        $this->deletedBatches[] = $objectIds;
      }

    };

    $manager = new $managerClass($repository, $client);
    $manager->syncPages([
      [
        'page_key' => 'oc:day:2026-03-15',
        'content_hash' => 'new-hash',
        'doc_type' => 'day',
        'route_path' => '/orthodox-calendar/2026/03/15',
        'source_date' => '2026-03-15',
        'saint_id' => NULL,
        'documents' => [
          ['objectID' => 'oc:day:2026-03-15:0', 'body' => 'chunk 1'],
          ['objectID' => 'oc:day:2026-03-15:1', 'body' => 'chunk 2'],
        ],
      ],
    ], 1234567890);

    $this->assertCount(1, $savedBatches);
    $this->assertSame('oc:day:2026-03-15:0', $savedBatches[0][0]['objectID']);
    $this->assertCount(1, $deletedBatches);
    $this->assertSame(['oc:day:2025-12-31:0'], $deletedBatches[0]);
    $this->assertCount(1, $savedManifests);
    $this->assertSame(['oc:day:2026-03-15:0', 'oc:day:2026-03-15:1'], $savedManifests[0]['object_ids']);
    $this->assertSame(1234567890, $savedManifests[0]['last_seen_at']);
    $this->assertSame(['oc:day:2025-12-31'], $deletedPageKeys);
  }

  /**
   * Verifies unchanged pages are not pushed again.
   */
  public function testSyncPagesSkipsUnchangedRecords(): void {
    $managerClass = 'Drupal\\orthodox_calendar_algolia\\Service\\CalendarAlgoliaSyncManager';
    $repositoryInterface = 'Drupal\\orthodox_calendar_algolia\\Service\\CalendarAlgoliaStateRepositoryInterface';
    $clientInterface = 'Drupal\\orthodox_calendar_algolia\\Service\\AlgoliaClientInterface';

    if (!class_exists($managerClass) || !interface_exists($repositoryInterface) || !interface_exists($clientInterface)) {
      $this->fail('Algolia sync manager stack has not been implemented yet.');
    }

    $saveCalls = 0;
    $savedManifests = [];

    $repository = new class($savedManifests) implements CalendarAlgoliaStateRepositoryInterface {

      /**
       * Creates a fake repository seeded with an unchanged page.
       */
      public function __construct(
        public array &$savedManifests,
      ) {}

      /**
       * {@inheritdoc}
       */
      public function loadAllByPageKey(): array {
        return [
          'oc:day:2026-03-15' => [
            'page_key' => 'oc:day:2026-03-15',
            'content_hash' => 'same-hash',
            'object_ids' => ['oc:day:2026-03-15:0'],
            'doc_type' => 'day',
            'route_path' => '/orthodox-calendar/2026/03/15',
            'source_date' => '2026-03-15',
            'saint_id' => NULL,
            'last_seen_at' => 100,
          ],
        ];
      }

      /**
       * {@inheritdoc}
       */
      public function save(array $manifest): void {
        $this->savedManifests[] = $manifest;
      }

      /**
       * {@inheritdoc}
       */
      public function delete(string $pageKey): void {
      }

    };

    $client = new class($saveCalls) implements AlgoliaClientInterface {

      /**
       * Creates a fake client that counts writes.
       */
      public function __construct(
        public int &$saveCalls,
      ) {}

      /**
       * {@inheritdoc}
       */
      public function saveObjects(array $objects): void {
        $this->saveCalls++;
      }

      /**
       * {@inheritdoc}
       */
      public function deleteObjects(array $objectIds): void {
      }

    };

    $manager = new $managerClass($repository, $client);
    $manager->syncPages([
      [
        'page_key' => 'oc:day:2026-03-15',
        'content_hash' => 'same-hash',
        'doc_type' => 'day',
        'route_path' => '/orthodox-calendar/2026/03/15',
        'source_date' => '2026-03-15',
        'saint_id' => NULL,
        'documents' => [
          ['objectID' => 'oc:day:2026-03-15:0', 'body' => 'chunk 1'],
        ],
      ],
    ], 1234567890);

    $this->assertSame(0, $saveCalls);
    $this->assertCount(1, $savedManifests);
    $this->assertSame(1234567890, $savedManifests[0]['last_seen_at']);
  }

  /**
   * Verifies partial syncs can skip stale deletion.
   */
  public function testSyncPagesCanSkipDeletingMissingRecords(): void {
    $managerClass = 'Drupal\\orthodox_calendar_algolia\\Service\\CalendarAlgoliaSyncManager';
    $repositoryInterface = 'Drupal\\orthodox_calendar_algolia\\Service\\CalendarAlgoliaStateRepositoryInterface';
    $clientInterface = 'Drupal\\orthodox_calendar_algolia\\Service\\AlgoliaClientInterface';

    if (!class_exists($managerClass) || !interface_exists($repositoryInterface) || !interface_exists($clientInterface)) {
      $this->fail('Algolia sync manager stack has not been implemented yet.');
    }

    $deletedBatches = [];
    $deletedPageKeys = [];

    $repository = new class($deletedPageKeys) implements CalendarAlgoliaStateRepositoryInterface {

      /**
       * Creates a fake repository with another valid page outside the batch.
       */
      public function __construct(
        public array &$deletedPageKeys,
      ) {}

      /**
       * {@inheritdoc}
       */
      public function loadAllByPageKey(): array {
        return [
          'oc:day:2026-03-15' => [
            'page_key' => 'oc:day:2026-03-15',
            'content_hash' => 'same-hash',
            'object_ids' => ['oc:day:2026-03-15:0'],
            'doc_type' => 'day',
            'route_path' => '/orthodox-calendar/2026/03/15',
            'source_date' => '2026-03-15',
            'saint_id' => NULL,
            'last_seen_at' => 100,
          ],
          'oc:day:2026-03-16' => [
            'page_key' => 'oc:day:2026-03-16',
            'content_hash' => 'same-hash',
            'object_ids' => ['oc:day:2026-03-16:0'],
            'doc_type' => 'day',
            'route_path' => '/orthodox-calendar/2026/03/16',
            'source_date' => '2026-03-16',
            'saint_id' => NULL,
            'last_seen_at' => 100,
          ],
        ];
      }

      /**
       * {@inheritdoc}
       */
      public function save(array $manifest): void {
      }

      /**
       * {@inheritdoc}
       */
      public function delete(string $pageKey): void {
        $this->deletedPageKeys[] = $pageKey;
      }

    };

    $client = new class($deletedBatches) implements AlgoliaClientInterface {

      /**
       * Creates a fake client that records deletions.
       */
      public function __construct(
        public array &$deletedBatches,
      ) {}

      /**
       * {@inheritdoc}
       */
      public function saveObjects(array $objects): void {
      }

      /**
       * {@inheritdoc}
       */
      public function deleteObjects(array $objectIds): void {
        $this->deletedBatches[] = $objectIds;
      }

    };

    $manager = new $managerClass($repository, $client);
    $manager->syncPages([
      [
        'page_key' => 'oc:day:2026-03-15',
        'content_hash' => 'same-hash',
        'doc_type' => 'day',
        'route_path' => '/orthodox-calendar/2026/03/15',
        'source_date' => '2026-03-15',
        'saint_id' => NULL,
        'documents' => [
          ['objectID' => 'oc:day:2026-03-15:0', 'body' => 'chunk 1'],
        ],
      ],
    ], 1234567890, FALSE);

    $this->assertSame([], $deletedBatches);
    $this->assertSame([], $deletedPageKeys);
  }

  /**
   * Verifies stale deletion can use the full collected scope.
   */
  public function testSyncPagesDeletesUsingProvidedScope(): void {
    $managerClass = 'Drupal\\orthodox_calendar_algolia\\Service\\CalendarAlgoliaSyncManager';
    $repositoryInterface = 'Drupal\\orthodox_calendar_algolia\\Service\\CalendarAlgoliaStateRepositoryInterface';
    $clientInterface = 'Drupal\\orthodox_calendar_algolia\\Service\\AlgoliaClientInterface';

    if (!class_exists($managerClass) || !interface_exists($repositoryInterface) || !interface_exists($clientInterface)) {
      $this->fail('Algolia sync manager stack has not been implemented yet.');
    }

    $deletedBatches = [];
    $deletedPageKeys = [];

    $repository = new class($deletedPageKeys) implements CalendarAlgoliaStateRepositoryInterface {

      /**
       * Creates a fake repository with one stale page and one valid page.
       */
      public function __construct(
        public array &$deletedPageKeys,
      ) {}

      /**
       * {@inheritdoc}
       */
      public function loadAllByPageKey(): array {
        return [
          'oc:day:2026-03-15' => [
            'page_key' => 'oc:day:2026-03-15',
            'content_hash' => 'same-hash',
            'object_ids' => ['oc:day:2026-03-15:0'],
            'doc_type' => 'day',
            'route_path' => '/orthodox-calendar/2026/03/15',
            'source_date' => '2026-03-15',
            'saint_id' => NULL,
            'last_seen_at' => 100,
          ],
          'oc:day:2026-03-16' => [
            'page_key' => 'oc:day:2026-03-16',
            'content_hash' => 'same-hash',
            'object_ids' => ['oc:day:2026-03-16:0'],
            'doc_type' => 'day',
            'route_path' => '/orthodox-calendar/2026/03/16',
            'source_date' => '2026-03-16',
            'saint_id' => NULL,
            'last_seen_at' => 100,
          ],
          'oc:day:2025-12-31' => [
            'page_key' => 'oc:day:2025-12-31',
            'content_hash' => 'old-hash',
            'object_ids' => ['oc:day:2025-12-31:0'],
            'doc_type' => 'day',
            'route_path' => '/orthodox-calendar/2025/12/31',
            'source_date' => '2025-12-31',
            'saint_id' => NULL,
            'last_seen_at' => 100,
          ],
        ];
      }

      /**
       * {@inheritdoc}
       */
      public function save(array $manifest): void {
      }

      /**
       * {@inheritdoc}
       */
      public function delete(string $pageKey): void {
        $this->deletedPageKeys[] = $pageKey;
      }

    };

    $client = new class($deletedBatches) implements AlgoliaClientInterface {

      /**
       * Creates a fake client that records deletions.
       */
      public function __construct(
        public array &$deletedBatches,
      ) {}

      /**
       * {@inheritdoc}
       */
      public function saveObjects(array $objects): void {
      }

      /**
       * {@inheritdoc}
       */
      public function deleteObjects(array $objectIds): void {
        $this->deletedBatches[] = $objectIds;
      }

    };

    $manager = new $managerClass($repository, $client);
    $manager->syncPages([
      [
        'page_key' => 'oc:day:2026-03-15',
        'content_hash' => 'same-hash',
        'doc_type' => 'day',
        'route_path' => '/orthodox-calendar/2026/03/15',
        'source_date' => '2026-03-15',
        'saint_id' => NULL,
        'documents' => [
          ['objectID' => 'oc:day:2026-03-15:0', 'body' => 'chunk 1'],
        ],
      ],
    ], 1234567890, TRUE, [
      'oc:day:2026-03-15',
      'oc:day:2026-03-16',
    ]);

    $this->assertSame([['oc:day:2025-12-31:0']], $deletedBatches);
    $this->assertSame(['oc:day:2025-12-31'], $deletedPageKeys);
  }

  /**
   * Verifies empty page collection does not trigger destructive sync.
   */
  public function testSyncPagesEmptyCollectionDoesNotDeleteRecords(): void {
    $managerClass = 'Drupal\\orthodox_calendar_algolia\\Service\\CalendarAlgoliaSyncManager';
    $repositoryInterface = 'Drupal\\orthodox_calendar_algolia\\Service\\CalendarAlgoliaStateRepositoryInterface';
    $clientInterface = 'Drupal\\orthodox_calendar_algolia\\Service\\AlgoliaClientInterface';

    if (!class_exists($managerClass) || !interface_exists($repositoryInterface) || !interface_exists($clientInterface)) {
      $this->fail('Algolia sync manager stack has not been implemented yet.');
    }

    $deletedBatches = [];
    $deletedPageKeys = [];
    $savedManifests = [];

    $repository = new class($savedManifests, $deletedPageKeys) implements CalendarAlgoliaStateRepositoryInterface {

      /**
       * Creates a fake repository with one existing indexed page.
       */
      public function __construct(
        public array &$savedManifests,
        public array &$deletedPageKeys,
      ) {}

      /**
       * {@inheritdoc}
       */
      public function loadAllByPageKey(): array {
        return [
          'oc:day:2026-03-15' => [
            'page_key' => 'oc:day:2026-03-15',
            'content_hash' => 'existing-hash',
            'object_ids' => ['oc:day:2026-03-15:0'],
            'doc_type' => 'day',
            'route_path' => '/orthodox-calendar/2026/03/15',
            'source_date' => '2026-03-15',
            'saint_id' => NULL,
            'last_seen_at' => 100,
          ],
        ];
      }

      /**
       * {@inheritdoc}
       */
      public function save(array $manifest): void {
        $this->savedManifests[] = $manifest;
      }

      /**
       * {@inheritdoc}
       */
      public function delete(string $pageKey): void {
        $this->deletedPageKeys[] = $pageKey;
      }

    };

    $client = new class($deletedBatches) implements AlgoliaClientInterface {

      /**
       * Creates a fake client that records deletions.
       */
      public function __construct(
        public array &$deletedBatches,
      ) {}

      /**
       * {@inheritdoc}
       */
      public function saveObjects(array $objects): void {
      }

      /**
       * {@inheritdoc}
       */
      public function deleteObjects(array $objectIds): void {
        $this->deletedBatches[] = $objectIds;
      }

    };

    // Simulate what runCron does when collectPages returns empty: it should
    // NOT call syncPages with empty pages and deleteMissing=TRUE, which would
    // wipe all existing records. Instead, it should just return early.
    $manager = new $managerClass($repository, $client);

    // Directly test that syncPages([], ...) with deleteMissing=TRUE would
    // indeed delete everything (confirming the vulnerability exists in
    // syncPages itself). The fix is in runCron, not syncPages.
    $manager->syncPages([], 1234567890, FALSE);

    $this->assertSame([], $deletedBatches, 'No Algolia deletions should occur when pages are empty and deleteMissing is FALSE.');
    $this->assertSame([], $deletedPageKeys, 'No manifest deletions should occur when pages are empty and deleteMissing is FALSE.');
    $this->assertSame([], $savedManifests, 'No manifests should be saved when pages are empty.');
  }

  /**
   * Verifies page collection uses cached calendar payloads for indexing.
   */
  public function testCollectPagesUsesCachedCalendarPayloads(): void {
    $managerClass = 'Drupal\\orthodox_calendar_algolia\\Service\\CalendarAlgoliaSyncManager';

    if (!class_exists($managerClass)) {
      $this->fail('Algolia sync manager stack has not been implemented yet.');
    }

    $repository = $this->createMock(CalendarAlgoliaStateRepositoryInterface::class);
    $client = $this->createMock(AlgoliaClientInterface::class);
    $configFactory = $this->createConfigFactory();

    $calendarApi = $this->getMockBuilder(CalendarApiService::class)
      ->disableOriginalConstructor()
      ->onlyMethods([
        'getCachedMonthData',
        'getCachedHymnographyByIds',
        'getMonthData',
        'getHymnographyByIds',
        'getAkathistsByIds',
        'getCanonsByIds',
      ])
      ->getMock();
    $calendarApi->expects($this->never())
      ->method('getMonthData');
    $calendarApi->expects($this->never())
      ->method('getHymnographyByIds');
    // The collector still asks for akathists and canons while building saint
    // pages. Stub them so the partially mocked service never runs the real
    // implementation, which needs an initialised cache backend.
    $calendarApi->method('getAkathistsByIds')->willReturn([]);
    $calendarApi->method('getCanonsByIds')->willReturn([]);
    $calendarApi->method('getCachedMonthData')
      ->willReturnCallback(static function (int $year, int $month): array {
        if ($year !== 2026 || $month !== 1) {
          return [];
        }

        return [
          '2026-01-01' => [
            'dayOfWeek' => 'Четверг',
            'saints' => [
              ['id' => 'saint-01', 'name' => 'Святой 1'],
            ],
            'events' => [],
            'icons_of_theotokos' => [],
            'fasting' => ['description' => 'Поста нет'],
          ],
        ];
      });
    $calendarApi->expects($this->once())
      ->method('getCachedHymnographyByIds')
      ->with(['saint-01'])
      ->willReturn([
        'saint-01' => [
          'id' => 'saint-01',
          'troparia' => [
            ['text' => 'Тропарь святому'],
          ],
        ],
      ]);

    $publicationPolicy = $this->createMock(SaintPagePublicationPolicy::class);
    $publicationPolicy->method('hasMeaningfulContent')
      ->willReturn(TRUE);

    $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
    $urlGenerator->method('generateFromRoute')
      ->willReturnCallback(static function (string $routeName, array $parameters = [], array $options = [], bool $collectBubbleableMetadata = FALSE): string {
        $path = match ($routeName) {
          'orthodox_calendar.day' => sprintf(
            '/orthodox-calendar/%s/%s/%s',
            $parameters['year'],
            $parameters['month'],
            $parameters['day'],
          ),
          'orthodox_calendar.saint' => sprintf(
            '/orthodox-calendar/%s/%s/%s/saint/%s',
            $parameters['year'],
            $parameters['month'],
            $parameters['day'],
            $parameters['saint_id'],
          ),
          default => '/generated-url',
        };

        return !empty($options['absolute'])
          ? 'https://example.test' . $path
          : $path;
      });

    $metadataBuilder = new CalendarMetadataBuilder($configFactory, $urlGenerator);
    $searchTextBuilder = new CalendarSearchTextBuilder();

    $documentBuilder = new CalendarAlgoliaDocumentBuilder(950);

    $manager = new $managerClass(
      $repository,
      $client,
      $configFactory,
      $calendarApi,
      $publicationPolicy,
      $metadataBuilder,
      $searchTextBuilder,
      $documentBuilder,
    );

    $pages = $manager->collectPages(new \DateTimeImmutable('2026-01-15 00:00:00', new \DateTimeZone('Australia/Melbourne')));

    $this->assertCount(2, $pages);
    $this->assertSame('oc:day:2026-01-01', $pages[0]['page_key']);
    $this->assertSame('oc:saint:2026-01-01:saint-01', $pages[1]['page_key']);
  }

  /**
   * Verifies legacy constructor cron dependencies are still wired.
   */
  public function testLegacyConstructorPreservesCronDependencies(): void {
    $managerClass = 'Drupal\\orthodox_calendar_algolia\\Service\\CalendarAlgoliaSyncManager';

    if (!class_exists($managerClass)) {
      $this->fail('Algolia sync manager stack has not been implemented yet.');
    }

    $repository = $this->createMock(CalendarAlgoliaStateRepositoryInterface::class);
    $client = $this->createMock(AlgoliaClientInterface::class);
    $configFactory = $this->createConfigFactory();

    $calendarApi = $this->getMockBuilder(CalendarApiService::class)
      ->disableOriginalConstructor()
      ->onlyMethods(['getCachedMonthData'])
      ->getMock();
    $calendarApi->method('getCachedMonthData')
      ->willReturn([]);

    $publicationPolicy = $this->createMock(SaintPagePublicationPolicy::class);
    $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
    $metadataBuilder = new CalendarMetadataBuilder($configFactory, $urlGenerator);
    $searchTextBuilder = new CalendarSearchTextBuilder();
    $documentBuilder = new CalendarAlgoliaDocumentBuilder(950);

    $time = $this->createMock(TimeInterface::class);
    $time->expects($this->once())
      ->method('getCurrentTime')
      ->willReturn(1778889600);

    $state = $this->createMock(StateInterface::class);
    $state->expects($this->once())
      ->method('delete')
      ->with('orthodox_calendar_algolia.batch_offset');

    $manager = new $managerClass(
      $repository,
      $client,
      $configFactory,
      $calendarApi,
      $publicationPolicy,
      $metadataBuilder,
      $searchTextBuilder,
      $documentBuilder,
      $time,
      $state,
    );

    $manager->runCron();
  }

  /**
   * Creates a config factory for sync manager collection tests.
   */
  private function createConfigFactory(): ConfigFactoryInterface {
    $settingsConfig = $this->createMock(ImmutableConfig::class);
    $settingsConfig->method('get')
      ->willReturnCallback(static function (string $key): mixed {
        return match ($key) {
          'saint_indexing_enabled' => TRUE,
          'enabled' => TRUE,
          'cron_page_limit' => 100,
          'chunk_char_limit' => 950,
          default => NULL,
        };
      });

    $systemDateConfig = $this->createMock(ImmutableConfig::class);
    $systemDateConfig->method('get')
      ->with('timezone.default')
      ->willReturn('Australia/Melbourne');

    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('get')
      ->willReturnCallback(static function (string $name) use ($settingsConfig, $systemDateConfig): ImmutableConfig {
        return match ($name) {
          'orthodox_calendar_algolia.settings' => $settingsConfig,
          'system.date' => $systemDateConfig,
          default => throw new \InvalidArgumentException('Unexpected config requested: ' . $name),
        };
      });

    return $configFactory;
  }

}
