<?php

declare(strict_types=1);

namespace Drupal\Tests\orthodox_calendar\Unit\Service;

use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\orthodox_calendar\Service\IconPathResolver;
use Drupal\orthodox_calendar\Service\IconRegistryRepository;
use Drupal\orthodox_calendar\Service\IconRelocator;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * Tests relocation of stored icons to the current path layout.
 */
#[CoversClass(IconRelocator::class)]
#[Group('orthodox_calendar')]
final class IconRelocatorTest extends UnitTestCase {

  /**
   * Old-layout URI of the first test icon.
   */
  private const OLD_URI = 'public://orthodox-calendar/icons/saint/782-0/icon.jpg';

  /**
   * New-layout URI of the first test icon.
   */
  private const NEW_URI = 'public://orthodox-calendar/icons/saint/782-0-abc/icon.jpg';

  /**
   * The registry repository mock.
   */
  private IconRegistryRepository&MockObject $registry;

  /**
   * The path resolver mock.
   */
  private IconPathResolver&MockObject $pathResolver;

  /**
   * The cache tags invalidator mock.
   */
  private CacheTagsInvalidatorInterface&MockObject $invalidator;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->registry = $this->createMock(IconRegistryRepository::class);
    $this->registry->method('loadAllLocations')->willReturn([
      $this->row(1, '782', self::OLD_URI, 'https://api.example/782.jpg'),
      $this->row(2, '900', 'public://orthodox-calendar/icons/saint/900-0-def/icon.jpg', 'https://api.example/900.jpg'),
      $this->row(3, '901', 'public://orthodox-calendar/icons/saint/901-0/icon.jpg', 'https://api.example/901.jpg'),
      $this->row(4, '902', 'public://orthodox-calendar/icons/saint/902-0/icon.exe', 'https://api.example/902.exe'),
    ]);

    $this->pathResolver = $this->createMock(IconPathResolver::class);
    $this->pathResolver->method('buildLocalUri')
      ->willReturnMap([
        ['saint', '782', 0, 'https://api.example/782.jpg', self::NEW_URI],
        ['saint', '900', 0, 'https://api.example/900.jpg', 'public://orthodox-calendar/icons/saint/900-0-def/icon.jpg'],
        ['saint', '901', 0, 'https://api.example/901.jpg', 'public://orthodox-calendar/icons/saint/901-0-ghi/icon.jpg'],
        ['saint', '902', 0, 'https://api.example/902.exe', NULL],
      ]);
    $this->pathResolver->method('fileExists')
      ->willReturnCallback(static fn (?string $uri): bool => $uri === self::OLD_URI);
    $this->pathResolver->method('buildRelativeUrl')
      ->willReturnCallback(static fn (string $uri): string => '/files/' . substr($uri, strlen('public://')));

    $this->invalidator = $this->createMock(CacheTagsInvalidatorInterface::class);
  }

  /**
   * A dry run reports changes without touching files or the registry.
   */
  public function testDryRunChangesNothing(): void {
    $this->pathResolver->expects($this->never())->method('moveFile');
    $this->registry->expects($this->never())->method('updateLocation');
    $this->registry->expects($this->never())->method('markMissingLocal');
    $this->invalidator->expects($this->never())->method('invalidateTags');

    $this->assertSame([
      'checked' => 4,
      'unchanged' => 1,
      'relocated' => 1,
      'missing' => 1,
      'failed' => 0,
      'skipped' => 1,
    ], $this->createRelocator()->relocate());
  }

  /**
   * Applying moves present files and repoints every outdated row.
   */
  public function testApplyMovesFilesAndUpdatesRegistry(): void {
    $this->pathResolver->expects($this->once())
      ->method('moveFile')
      ->with(self::OLD_URI, self::NEW_URI)
      ->willReturn(TRUE);
    $updates = [];
    $this->registry->expects($this->exactly(2))
      ->method('updateLocation')
      ->willReturnCallback(static function (int $id, string $uri, string $url) use (&$updates): void {
        $updates[$id] = [$uri, $url];
      });
    $this->registry->expects($this->once())
      ->method('markMissingLocal')
      ->with('saint', '901', 0, $this->anything());
    $this->invalidator->expects($this->once())
      ->method('invalidateTags')
      ->with([IconRegistryRepository::ICON_CACHE_TAG]);

    $counts = $this->createRelocator()->relocate(TRUE);

    $this->assertSame(1, $counts['relocated']);
    $this->assertSame(1, $counts['missing']);
    $this->assertSame([
      1 => [self::NEW_URI, '/files/orthodox-calendar/icons/saint/782-0-abc/icon.jpg'],
      3 => [
        'public://orthodox-calendar/icons/saint/901-0-ghi/icon.jpg',
        '/files/orthodox-calendar/icons/saint/901-0-ghi/icon.jpg',
      ],
    ], $updates);
  }

  /**
   * A failed move keeps the row pointing at the file that still exists.
   */
  public function testFailedMoveKeepsRegistryRow(): void {
    $this->pathResolver->method('moveFile')->willReturn(FALSE);
    $this->registry->expects($this->once())
      ->method('updateLocation')
      ->with(3, $this->anything(), $this->anything());

    $counts = $this->createRelocator()->relocate(TRUE);

    $this->assertSame(1, $counts['failed']);
    $this->assertSame(0, $counts['relocated']);
  }

  /**
   * Builds the relocator under test.
   */
  private function createRelocator(): IconRelocator {
    return new IconRelocator($this->registry, $this->pathResolver, $this->invalidator);
  }

  /**
   * Builds a registry location row.
   *
   * @return array<string, mixed>
   *   The row.
   */
  private function row(int $id, string $sourceId, string $localUri, string $remoteUrl): array {
    return [
      'id' => $id,
      'source_type' => 'saint',
      'source_id' => $sourceId,
      'icon_delta' => 0,
      'remote_url' => $remoteUrl,
      'local_uri' => $localUri,
      'status' => 'ready',
    ];
  }

}
