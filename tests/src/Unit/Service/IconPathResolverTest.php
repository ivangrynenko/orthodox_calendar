<?php

declare(strict_types=1);

namespace Drupal\Tests\orthodox_calendar\Unit\Service;

use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\orthodox_calendar\Service\IconPathResolver;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the icon path resolver.
 */
#[CoversClass(IconPathResolver::class)]
#[Group('orthodox_calendar')]
final class IconPathResolverTest extends UnitTestCase {

  /**
   * Verifies local icon URIs are built for allowed image extensions.
   *
   * @param string $remoteUrl
   *   Remote icon URL.
   * @param string $expectedBasename
   *   Expected normalized local basename.
   */
  #[DataProvider('allowedImageExtensionProvider')]
  public function testBuildLocalUriAllowsSafeImageExtensions(string $remoteUrl, string $expectedBasename): void {
    $resolver = $this->createResolver();

    $this->assertSame(
      'public://orthodox-calendar/icons/saint/782-1-'
        . substr(hash('sha256', '782'), 0, 12)
        . '/' . $expectedBasename,
      $resolver->buildLocalUri('saint', '782', 1, $remoteUrl),
    );
  }

  /**
   * Verifies opaque IDs that sanitize alike cannot share a local path.
   */
  public function testBuildLocalUriHashesOriginalOpaqueSourceId(): void {
    $resolver = $this->createResolver();

    $first = $resolver->buildLocalUri('saint', 'святой', 0, 'https://api.ispovednik.org/images/icons/a/icon.jpg');
    $second = $resolver->buildLocalUri('saint', 'мученик', 0, 'https://api.ispovednik.org/images/icons/b/icon.jpg');

    $this->assertNotSame($first, $second);
  }

  /**
   * Verifies unsafe remote icon filename extensions are rejected.
   *
   * @param string $remoteUrl
   *   Remote icon URL.
   */
  #[DataProvider('unsafeImageExtensionProvider')]
  public function testBuildLocalUriRejectsUnsafeImageExtensions(string $remoteUrl): void {
    $resolver = $this->createResolver();

    $this->assertNull($resolver->buildLocalUri('saint', '782', 1, $remoteUrl));
  }

  /**
   * Provides safe remote icon filename extensions.
   *
   * @return array<string, array{remoteUrl: string, expectedBasename: string}>
   *   Test cases keyed by extension.
   */
  public static function allowedImageExtensionProvider(): array {
    return [
      'jpg' => [
        'remoteUrl' => 'https://api.ispovednik.org/images/icons/782/icon.jpg',
        'expectedBasename' => 'icon.jpg',
      ],
      'jpeg' => [
        'remoteUrl' => 'https://api.ispovednik.org/images/icons/782/icon.jpeg',
        'expectedBasename' => 'icon.jpeg',
      ],
      'png uppercase' => [
        'remoteUrl' => 'https://api.ispovednik.org/images/icons/782/icon.PNG',
        'expectedBasename' => 'icon.png',
      ],
      'webp' => [
        'remoteUrl' => 'https://api.ispovednik.org/images/icons/782/icon.webp',
        'expectedBasename' => 'icon.webp',
      ],
      'gif' => [
        'remoteUrl' => 'https://api.ispovednik.org/images/icons/782/icon.gif',
        'expectedBasename' => 'icon.gif',
      ],
    ];
  }

  /**
   * Provides unsafe remote icon filename extensions.
   *
   * @return array<string, array{remoteUrl: string}>
   *   Test cases keyed by extension.
   */
  public static function unsafeImageExtensionProvider(): array {
    return [
      'php' => [
        'remoteUrl' => 'https://api.ispovednik.org/images/icons/782/icon.php',
      ],
      'phtml' => [
        'remoteUrl' => 'https://api.ispovednik.org/images/icons/782/icon.phtml',
      ],
      'double extension php' => [
        'remoteUrl' => 'https://api.ispovednik.org/images/icons/782/icon.jpg.php',
      ],
      'no extension' => [
        'remoteUrl' => 'https://api.ispovednik.org/images/icons/782/icon',
      ],
    ];
  }

  /**
   * Creates the resolver under test.
   */
  private function createResolver(): IconPathResolver {
    return new IconPathResolver(
      $this->createMock(FileSystemInterface::class),
      $this->createMock(FileUrlGeneratorInterface::class),
    );
  }

}
