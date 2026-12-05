<?php

declare(strict_types=1);

namespace Drupal\Tests\orthodox_calendar\Unit\Service;

use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\orthodox_calendar\Service\IconActivityRepository;
use Drupal\orthodox_calendar\Service\IconDiscoveryRegistrar;
use Drupal\orthodox_calendar\Service\IconPathResolver;
use Drupal\orthodox_calendar\Service\IconQueueProcessor;
use Drupal\orthodox_calendar\Service\IconRegistryRepository;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;

/**
 * Tests the IconDiscoveryRegistrar service.
 */
#[CoversClass(IconDiscoveryRegistrar::class)]
#[CoversMethod(IconDiscoveryRegistrar::class, 'purgeRemovedFromSnapshot')]
#[Group('orthodox_calendar')]
final class IconDiscoveryRegistrarTest extends UnitTestCase {

  /**
   * Deletes only the icon variants that are absent from the snapshot.
   */
  public function testPurgeRemovedFromSnapshotDeletesOnlyAbsentIconVariants(): void {
    $registryRepository = $this->createMock(IconRegistryRepository::class);
    $registryRepository->method('findBySource')
      ->willReturnMap([
        [
          'saint',
          '782',
          [
            [
              'icon_delta' => 0,
              'local_uri' => 'public://orthodox-calendar/icons/saint/782-0/kept.jpg',
            ],
            [
              'icon_delta' => 1,
              'local_uri' => 'public://orthodox-calendar/icons/saint/782-1/removed.jpg',
            ],
          ],
        ],
        [
          'saint',
          '783',
          [
            [
              'icon_delta' => 0,
              'local_uri' => 'public://orthodox-calendar/icons/saint/783-0/removed.jpg',
            ],
            [
              'icon_delta' => 1,
              'local_uri' => 'public://orthodox-calendar/icons/saint/783-1/removed-too.jpg',
            ],
          ],
        ],
        [
          'saint',
          '784',
          [
            [
              'icon_delta' => 0,
              'local_uri' => 'public://orthodox-calendar/icons/saint/784-0/removed-source.jpg',
            ],
          ],
        ],
      ]);

    $deletedRows = [];
    $registryRepository->method('delete')
      ->willReturnCallback(static function (string $sourceType, string $sourceId, int $iconDelta) use (&$deletedRows): bool {
        $deletedRows[] = [$sourceType, $sourceId, $iconDelta];
        return TRUE;
      });

    $deletedFiles = [];
    $pathResolver = $this->createMock(IconPathResolver::class);
    $pathResolver->method('deleteFile')
      ->willReturnCallback(static function (string $localUri) use (&$deletedFiles): void {
        $deletedFiles[] = $localUri;
      });

    $activityRepository = $this->createMock(IconActivityRepository::class);
    $activityRepository->expects($this->exactly(4))
      ->method('log')
      ->with(
        'purged_removed',
        'Deleted icon no longer present in fresh API data.',
        NULL,
        'saint',
        $this->isString(),
        $this->isArray(),
      );

    $cacheTagsInvalidator = $this->createMock(CacheTagsInvalidatorInterface::class);
    $cacheTagsInvalidator->expects($this->once())
      ->method('invalidateTags')
      ->with([IconRegistryRepository::ICON_CACHE_TAG]);

    $registrar = new IconDiscoveryRegistrar(
      $registryRepository,
      $activityRepository,
      $pathResolver,
      $this->createMock(IconQueueProcessor::class),
      $cacheTagsInvalidator,
      NULL,
      $this->createLoggerFactory(),
    );

    $this->assertSame(4, $registrar->purgeRemovedFromSnapshot([
      'saint:782' => [
        'source_type' => 'saint',
        'source_id' => '782',
        'icons' => [
          0 => 'https://cdn.example/icons/kept.jpg',
        ],
      ],
      'saint:783' => [
        'source_type' => 'saint',
        'source_id' => '783',
        'icons' => [],
      ],
    ], [
      'saint:782',
      'saint:783',
      'saint:784',
    ]));

    $this->assertSame([
      'public://orthodox-calendar/icons/saint/782-1/removed.jpg',
      'public://orthodox-calendar/icons/saint/783-0/removed.jpg',
      'public://orthodox-calendar/icons/saint/783-1/removed-too.jpg',
      'public://orthodox-calendar/icons/saint/784-0/removed-source.jpg',
    ], $deletedFiles);
    $this->assertSame([
      ['saint', '782', 1],
      ['saint', '783', 0],
      ['saint', '783', 1],
      ['saint', '784', 0],
    ], $deletedRows);
  }

  /**
   * Creates a logger factory stub.
   */
  private function createLoggerFactory(): LoggerChannelFactoryInterface {
    $loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $loggerFactory->method('get')
      ->with('orthodox_calendar')
      ->willReturn($this->createMock(LoggerInterface::class));

    return $loggerFactory;
  }

}
