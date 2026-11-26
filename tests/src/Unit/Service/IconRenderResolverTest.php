<?php

declare(strict_types=1);

namespace Drupal\Tests\orthodox_calendar\Unit\Service;

use PHPUnit\Framework\MockObject\MockObject;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\image\ImageStyleInterface;
use Drupal\orthodox_calendar\Service\IconPathResolver;
use Drupal\orthodox_calendar\Service\IconRegistryRepository;
use Drupal\orthodox_calendar\Service\IconRenderResolver;
use Drupal\orthodox_calendar\Service\IconSyncStatus;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the IconRenderResolver service.
 */
#[CoversClass(IconRenderResolver::class)]
#[CoversMethod(IconRenderResolver::class, 'resolveStyledImageUrls')]
#[Group('orthodox_calendar')]
final class IconRenderResolverTest extends UnitTestCase {

  /**
   * Builds both the thumbnail and the viewer derivative for a local icon.
   */
  public function testResolveStyledImageUrlsBuildsThumbnailAndViewerDerivatives(): void {
    $registryRepository = $this->createMock(IconRegistryRepository::class);
    $registryRepository->method('findBySource')
      ->with('saint', '782')
      ->willReturn([
        [
          'status' => IconSyncStatus::READY,
          'local_uri' => 'public://orthodox-calendar/icons/saint/782-0/icon.jpg',
          'relative_local_url' => '/sites/default/files/orthodox-calendar/icons/saint/782-0/icon.jpg',
        ],
      ]);

    $pathResolver = $this->createMock(IconPathResolver::class);
    $pathResolver->method('fileExists')
      ->with('public://orthodox-calendar/icons/saint/782-0/icon.jpg')
      ->willReturn(TRUE);

    $cardStyle = $this->createMock(ImageStyleInterface::class);
    $cardStyle->expects($this->once())
      ->method('buildUrl')
      ->with('public://orthodox-calendar/icons/saint/782-0/icon.jpg')
      ->willReturn('http://orthodox-iyerey.docker.amazee.io:8088/styles/orthodox_calendar_icon_card_2x/public/orthodox-calendar/icons/saint/782-0/icon.jpg?itok=card');

    $viewerStyle = $this->createMock(ImageStyleInterface::class);
    $viewerStyle->expects($this->once())
      ->method('buildUrl')
      ->with('public://orthodox-calendar/icons/saint/782-0/icon.jpg')
      ->willReturn('http://orthodox-iyerey.docker.amazee.io:8088/styles/orthodox_calendar_icon_viewer_3k/public/orthodox-calendar/icons/saint/782-0/icon.jpg?itok=viewer');

    $styleStorage = $this->createMock(EntityStorageInterface::class);
    $styleStorage->method('load')
      ->willReturnCallback(static function (string $styleId) use ($cardStyle, $viewerStyle): ?MockObject {
        return match ($styleId) {
          'orthodox_calendar_icon_card_2x' => $cardStyle,
          'orthodox_calendar_icon_viewer_3k' => $viewerStyle,
          default => NULL,
        };
      });

    $entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $entityTypeManager->expects($this->once())
      ->method('getStorage')
      ->with('image_style')
      ->willReturn($styleStorage);

    $resolver = new IconRenderResolver($registryRepository, $pathResolver, $entityTypeManager);

    $this->assertSame([
      [
        'original_url' => '/sites/default/files/orthodox-calendar/icons/saint/782-0/icon.jpg',
        'icon_url' => '/styles/orthodox_calendar_icon_card_2x/public/orthodox-calendar/icons/saint/782-0/icon.jpg?itok=card',
        'viewer_url' => '/styles/orthodox_calendar_icon_viewer_3k/public/orthodox-calendar/icons/saint/782-0/icon.jpg?itok=viewer',
      ],
    ], $resolver->resolveStyledImageUrls('saint', '782'));
  }

  /**
   * Keeps registry icon_delta values as keys of ready variant results.
   */
  public function testReadyVariantResultsPreserveIconDeltaKeys(): void {
    $registryRows = [
      [
        'status' => IconSyncStatus::READY,
        'icon_delta' => 2,
        'local_uri' => 'public://orthodox-calendar/icons/saint/782-2/icon.jpg',
        'relative_local_url' => '/files/saint/782-2/icon.jpg',
      ],
      [
        'status' => IconSyncStatus::READY,
        'icon_delta' => 4,
        'local_uri' => 'public://orthodox-calendar/icons/saint/782-4/icon.jpg',
        'relative_local_url' => '/files/saint/782-4/icon.jpg',
      ],
    ];
    $registryRepository = $this->createMock(IconRegistryRepository::class);
    $registryRepository->method('findBySource')
      ->with('saint', '782')
      ->willReturn($registryRows);

    $pathResolver = $this->createMock(IconPathResolver::class);
    $pathResolver->method('fileExists')
      ->willReturn(TRUE);

    $styleStorage = $this->createMock(EntityStorageInterface::class);
    $styleStorage->method('load')->willReturn(NULL);

    $entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $entityTypeManager->method('getStorage')
      ->with('image_style')
      ->willReturn($styleStorage);

    $resolver = new IconRenderResolver($registryRepository, $pathResolver, $entityTypeManager);

    $this->assertSame([
      2 => '/files/saint/782-2/icon.jpg',
      4 => '/files/saint/782-4/icon.jpg',
    ], $resolver->resolveRelativeUrls('saint', '782'));
    $this->assertSame(
      '/files/saint/782-2/icon.jpg',
      $resolver->resolveRelativeUrl('saint', '782'),
    );
    $this->assertSame(
      [2, 4],
      array_keys($resolver->resolveStyledImageUrls('saint', '782')),
    );
  }

  /**
   * Skips icons whose local file no longer exists.
   */
  public function testResolveStyledImageUrlsSkipsMissingLocalFiles(): void {
    $registryRepository = $this->createMock(IconRegistryRepository::class);
    $registryRepository->method('findBySource')
      ->with('saint', '782')
      ->willReturn([
        [
          'status' => IconSyncStatus::READY,
          'local_uri' => 'public://orthodox-calendar/icons/saint/782-0/icon.jpg',
          'relative_local_url' => '/sites/default/files/orthodox-calendar/icons/saint/782-0/icon.jpg',
        ],
      ]);

    $pathResolver = $this->createMock(IconPathResolver::class);
    $pathResolver->method('fileExists')
      ->with('public://orthodox-calendar/icons/saint/782-0/icon.jpg')
      ->willReturn(FALSE);

    $entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $entityTypeManager->expects($this->never())
      ->method('getStorage');

    $resolver = new IconRenderResolver($registryRepository, $pathResolver, $entityTypeManager);

    $this->assertSame([], $resolver->resolveStyledImageUrls('saint', '782'));
  }

  /**
   * Falls back to the original URL when image storage is unavailable.
   */
  public function testResolveStyledImageUrlsFallsBackWhenImageStorageUnavailable(): void {
    $registryRepository = $this->createMock(IconRegistryRepository::class);
    $registryRepository->method('findBySource')
      ->with('saint', '782')
      ->willReturn([
        [
          'status' => IconSyncStatus::READY,
          'local_uri' => 'public://orthodox-calendar/icons/saint/782-0/icon.jpg',
          'relative_local_url' => '/sites/default/files/orthodox-calendar/icons/saint/782-0/icon.jpg',
        ],
      ]);

    $pathResolver = $this->createMock(IconPathResolver::class);
    $pathResolver->method('fileExists')
      ->with('public://orthodox-calendar/icons/saint/782-0/icon.jpg')
      ->willReturn(TRUE);

    $entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $entityTypeManager->expects($this->once())
      ->method('getStorage')
      ->with('image_style')
      ->willThrowException(new \InvalidArgumentException('Missing image_style storage.'));

    $resolver = new IconRenderResolver($registryRepository, $pathResolver, $entityTypeManager);

    $this->assertSame([
      [
        'original_url' => '/sites/default/files/orthodox-calendar/icons/saint/782-0/icon.jpg',
        'icon_url' => '/sites/default/files/orthodox-calendar/icons/saint/782-0/icon.jpg',
        'viewer_url' => '/sites/default/files/orthodox-calendar/icons/saint/782-0/icon.jpg',
      ],
    ], $resolver->resolveStyledImageUrls('saint', '782'));
  }

  /**
   * Serves the original file for SVG icons instead of a derivative.
   */
  public function testResolveStyledImageUrlsUsesOriginalForSvgIcons(): void {
    $registryRepository = $this->createMock(IconRegistryRepository::class);
    $registryRepository->method('findBySource')
      ->with('calendar_event', 'first_sunday_lent')
      ->willReturn([
        [
          'status' => IconSyncStatus::READY,
          'local_uri' => 'public://orthodox-calendar/icons/calendar_event/first_sunday_lent-0/first_sunday_lent.svg',
          'relative_local_url' => '/sites/default/files/orthodox-calendar/icons/calendar_event/first_sunday_lent-0/first_sunday_lent.svg',
        ],
      ]);

    $pathResolver = $this->createMock(IconPathResolver::class);
    $pathResolver->method('fileExists')
      ->with('public://orthodox-calendar/icons/calendar_event/first_sunday_lent-0/first_sunday_lent.svg')
      ->willReturn(TRUE);

    $entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $entityTypeManager->expects($this->never())
      ->method('getStorage');

    $resolver = new IconRenderResolver($registryRepository, $pathResolver, $entityTypeManager);

    $this->assertSame([
      [
        'original_url' => '/sites/default/files/orthodox-calendar/icons/calendar_event/first_sunday_lent-0/first_sunday_lent.svg',
        'icon_url' => '/sites/default/files/orthodox-calendar/icons/calendar_event/first_sunday_lent-0/first_sunday_lent.svg',
        'viewer_url' => '/sites/default/files/orthodox-calendar/icons/calendar_event/first_sunday_lent-0/first_sunday_lent.svg',
      ],
    ], $resolver->resolveStyledImageUrls('calendar_event', 'first_sunday_lent'));
  }

}
