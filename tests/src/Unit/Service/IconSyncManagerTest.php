<?php

declare(strict_types=1);

namespace Drupal\Tests\orthodox_calendar\Unit\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\State\StateInterface;
use Drupal\orthodox_calendar\Service\CalendarApiService;
use Drupal\orthodox_calendar\Service\IconActivityRepository;
use Drupal\orthodox_calendar\Service\IconDiscoveryRegistrar;
use Drupal\orthodox_calendar\Service\IconPathResolver;
use Drupal\orthodox_calendar\Service\IconQueueProcessor;
use Drupal\orthodox_calendar\Service\IconRegistryRepository;
use Drupal\orthodox_calendar\Service\IconSourceExtractor;
use Drupal\orthodox_calendar\Service\IconStagingRepository;
use Drupal\orthodox_calendar\Service\IconSyncManager;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;

/**
 * Tests IconSyncManager.
 */
#[CoversClass(IconSyncManager::class)]
#[Group('orthodox_calendar')]
final class IconSyncManagerTest extends UnitTestCase {

  /**
   * Verifies repeated cron runs do not advance beyond the current date.
   */
  public function testCronFutureCursorDoesNotDiscoverFutureDate(): void {
    $stateValues = [
      IconSyncManager::STATE_NEXT_CRON_DATE => '2026-07-28',
    ];
    $calendarApi = $this->createMock(CalendarApiService::class);
    $calendarApi->expects($this->once())
      ->method('getFreshDayData')
      ->with('2026', '07', '27')
      ->willReturn(['saints' => []]);
    $calendarApi->expects($this->never())->method('getDayData');

    $activityRepository = $this->createMock(IconActivityRepository::class);
    $activityRepository->expects($this->once())
      ->method('pruneOlderThan')
      ->willReturn(0);
    $queueProcessor = $this->createMock(IconQueueProcessor::class);
    $queueProcessor->expects($this->once())
      ->method('process')
      ->with(10)
      ->willReturn(0);
    $loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $loggerFactory->method('get')
      ->willReturn($this->createMock(LoggerInterface::class));
    $registrar = new IconDiscoveryRegistrar(
      $this->createMock(IconRegistryRepository::class),
      $activityRepository,
      $this->createMock(IconPathResolver::class),
      $queueProcessor,
      $this->createMock(CacheTagsInvalidatorInterface::class),
      NULL,
      $loggerFactory,
    );

    $state = $this->createMock(StateInterface::class);
    $state->method('get')
      ->willReturnCallback(
        static fn (string $key, mixed $default = NULL): mixed => $stateValues[$key] ?? $default,
      );
    $state->method('set')
      ->willReturnCallback(
        static function (string $key, mixed $value) use (&$stateValues): void {
          $stateValues[$key] = $value;
        },
      );

    $calendarConfig = $this->createMock(ImmutableConfig::class);
    $calendarConfig->method('get')
      ->willReturnCallback(
        static fn (string $key): int => match ($key) {
          'icon_sync_cron_limit' => 10,
          'icon_sync_log_retention_days' => 30,
          default => 0,
        },
      );
    $dateConfig = $this->createMock(ImmutableConfig::class);
    $dateConfig->method('get')
      ->with('timezone.default')
      ->willReturn('Australia/Melbourne');
    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('get')
      ->willReturnCallback(
        static fn (string $name): ImmutableConfig => match ($name) {
          'orthodox_calendar.settings' => $calendarConfig,
          'system.date' => $dateConfig,
          default => throw new \InvalidArgumentException($name),
        },
      );
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')
      ->willReturn((new \DateTimeImmutable(
        '2026-07-27 12:00:00',
        new \DateTimeZone('Australia/Melbourne'),
      ))->getTimestamp());

    $manager = new IconSyncManager(
      $calendarApi,
      $activityRepository,
      $this->createMock(IconStagingRepository::class),
      $queueProcessor,
      $registrar,
      new IconSourceExtractor(),
      $state,
      $configFactory,
      $time,
      $loggerFactory,
    );

    $manager->runCron();

    $this->assertSame(
      '2026-07-28',
      $stateValues[IconSyncManager::STATE_NEXT_CRON_DATE],
    );
    $this->assertArrayNotHasKey(
      IconSyncManager::STATE_SOURCE_SNAPSHOT_PREFIX . '2026-07-28',
      $stateValues,
    );
  }

  /**
   * Verifies purge compares a fresh day with its previous source snapshot.
   */
  public function testPurgeRemovedDayUsesAndReplacesStoredSnapshot(): void {
    $date = '2026-07-12';
    $dayData = [
      'saints' => [
        [
          'id' => '782',
          'name' => 'Test saint',
          'icons' => [],
        ],
      ],
    ];
    $stateValues = [
      IconSyncManager::STATE_SOURCE_SNAPSHOT_PREFIX . $date => [
        'saint:782' => [
          'source_type' => 'saint',
          'source_id' => '782',
          'icons' => [],
        ],
        'saint:784' => [
          'source_type' => 'saint',
          'source_id' => '784',
          'icons' => [
            0 => 'https://example.test/removed.jpg',
          ],
        ],
      ],
      IconSyncManager::STATE_SOURCE_SNAPSHOT_DATES => [
        $date => TRUE,
      ],
    ];

    $calendarApi = $this->createMock(CalendarApiService::class);
    $calendarApi->expects($this->once())
      ->method('getFreshDayData')
      ->with('2026', '07', '12')
      ->willReturn($dayData);

    $sourceExtractor = new IconSourceExtractor();

    $registryRepository = $this->createMock(IconRegistryRepository::class);
    $registryRepository->method('findBySource')
      ->willReturnCallback(
        static fn (string $sourceType, string $sourceId): array => match ($sourceType . ':' . $sourceId) {
          'saint:784' => [
            [
              'icon_delta' => 0,
              'local_uri' => 'public://orthodox-calendar/icons/saint/784-0/removed.jpg',
            ],
          ],
          default => [],
        },
      );
    $registryRepository->expects($this->once())
      ->method('delete')
      ->with('saint', '784', 0)
      ->willReturn(TRUE);

    $pathResolver = $this->createMock(IconPathResolver::class);
    $pathResolver->expects($this->once())
      ->method('deleteFile')
      ->with('public://orthodox-calendar/icons/saint/784-0/removed.jpg');

    $activityRepository = $this->createMock(IconActivityRepository::class);
    $queueProcessor = $this->createMock(IconQueueProcessor::class);
    $cacheTagsInvalidator = $this->createMock(CacheTagsInvalidatorInterface::class);
    $loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $loggerFactory->method('get')
      ->with('orthodox_calendar')
      ->willReturn($this->createMock(LoggerInterface::class));

    $registrar = new IconDiscoveryRegistrar(
      $registryRepository,
      $activityRepository,
      $pathResolver,
      $queueProcessor,
      $cacheTagsInvalidator,
      NULL,
      $loggerFactory,
    );

    $state = $this->createMock(StateInterface::class);
    $state->method('get')
      ->willReturnCallback(
        static fn (string $key, mixed $default = NULL): mixed => $stateValues[$key] ?? $default,
      );
    $state->method('set')
      ->willReturnCallback(
        static function (string $key, mixed $value) use (&$stateValues): void {
          $stateValues[$key] = $value;
        },
      );

    $manager = new IconSyncManager(
      $calendarApi,
      $activityRepository,
      $this->createMock(IconStagingRepository::class),
      $queueProcessor,
      $registrar,
      $sourceExtractor,
      $state,
      $this->createMock(ConfigFactoryInterface::class),
      $this->createMock(TimeInterface::class),
      $loggerFactory,
    );

    $this->assertSame(1, $manager->purgeRemovedDay($date));
    $this->assertSame(
      [
        'saint:782' => [
          'source_type' => 'saint',
          'source_id' => '782',
          'icons' => [],
        ],
      ],
      $stateValues[IconSyncManager::STATE_SOURCE_SNAPSHOT_PREFIX . $date],
    );
  }

  /**
   * Verifies purge retains icon variants referenced by another date.
   */
  public function testPurgeRemovedDayRetainsSourcesReferencedByAnotherDate(): void {
    $date = '2026-07-12';
    $otherDate = '2026-07-13';
    $sharedSnapshot = [
      'saint:784' => [
        'source_type' => 'saint',
        'source_id' => '784',
        'icons' => [
          0 => 'https://example.test/shared.jpg',
        ],
      ],
    ];
    $stateValues = [
      IconSyncManager::STATE_SOURCE_SNAPSHOT_PREFIX . $date => $sharedSnapshot,
      IconSyncManager::STATE_SOURCE_SNAPSHOT_PREFIX . $otherDate => $sharedSnapshot,
      IconSyncManager::STATE_SOURCE_SNAPSHOT_DATES => [
        $date => TRUE,
        $otherDate => TRUE,
      ],
    ];

    $calendarApi = $this->createMock(CalendarApiService::class);
    $calendarApi->method('getFreshDayData')
      ->willReturn(['saints' => []]);

    $registryRepository = $this->createMock(IconRegistryRepository::class);
    $registryRepository->method('findBySource')
      ->with('saint', '784')
      ->willReturn([
        [
          'icon_delta' => 0,
          'local_uri' => 'public://orthodox-calendar/icons/saint/784-0/shared.jpg',
        ],
      ]);
    $registryRepository->expects($this->never())->method('delete');

    $pathResolver = $this->createMock(IconPathResolver::class);
    $pathResolver->expects($this->never())->method('deleteFile');
    $activityRepository = $this->createMock(IconActivityRepository::class);
    $queueProcessor = $this->createMock(IconQueueProcessor::class);
    $loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $loggerFactory->method('get')
      ->willReturn($this->createMock(LoggerInterface::class));
    $registrar = new IconDiscoveryRegistrar(
      $registryRepository,
      $activityRepository,
      $pathResolver,
      $queueProcessor,
      $this->createMock(CacheTagsInvalidatorInterface::class),
      NULL,
      $loggerFactory,
    );

    $state = $this->createMock(StateInterface::class);
    $state->method('get')
      ->willReturnCallback(
        static fn (string $key, mixed $default = NULL): mixed => $stateValues[$key] ?? $default,
      );
    $state->method('set')
      ->willReturnCallback(
        static function (string $key, mixed $value) use (&$stateValues): void {
          $stateValues[$key] = $value;
        },
      );

    $manager = new IconSyncManager(
      $calendarApi,
      $activityRepository,
      $this->createMock(IconStagingRepository::class),
      $queueProcessor,
      $registrar,
      new IconSourceExtractor(),
      $state,
      $this->createMock(ConfigFactoryInterface::class),
      $this->createMock(TimeInterface::class),
      $loggerFactory,
    );

    $this->assertSame(0, $manager->purgeRemovedDay($date));
    $this->assertSame(
      [],
      $stateValues[IconSyncManager::STATE_SOURCE_SNAPSHOT_PREFIX . $date],
    );
    $this->assertSame(
      $sharedSnapshot,
      $stateValues[IconSyncManager::STATE_SOURCE_SNAPSHOT_PREFIX . $otherDate],
    );
  }

}
