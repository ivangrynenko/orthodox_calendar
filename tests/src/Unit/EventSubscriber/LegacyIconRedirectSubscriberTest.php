<?php

declare(strict_types=1);

namespace Drupal\Tests\orthodox_calendar\Unit\EventSubscriber;

use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\image\ImageStyleInterface;
use Drupal\orthodox_calendar\EventSubscriber\LegacyIconRedirectSubscriber;
use Drupal\orthodox_calendar\Service\IconPathResolver;
use Drupal\orthodox_calendar\Service\IconRegistryRepository;
use Drupal\orthodox_calendar\Service\IconRenderResolver;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Tests recovery of image styles referenced by cached day pages.
 */
#[CoversClass(LegacyIconRedirectSubscriber::class)]
#[Group('orthodox_calendar')]
final class LegacyIconRedirectSubscriberTest extends UnitTestCase {

  /**
   * Checks redirects and cases that must preserve the original response.
   */
  #[DataProvider('cases')]
  public function testRedirect(bool $redirect, string $styleId, string $token = 'valid', string $status = 'ready', string $filename = 'icon.jpg', bool $exists = TRUE, int $code = 404): void {
    $file = 'orthodox-calendar/icons/saint/2348-0/icon.jpg';
    $uri = 'public://orthodox-calendar/icons/saint/2348-0-f6e5ff547d5a/' . $filename;
    $style = $this->createMock(ImageStyleInterface::class);
    $style->method('id')->willReturn($styleId);
    $style->method('getPathToken')->with('public://' . $file)->willReturn('valid');
    $style->expects($redirect ? $this->once() : $this->never())
      ->method('buildUrl')->with($uri)->willReturn('https://example.org/current.jpg?itok=new');

    $request = new Request(['file' => $file, 'itok' => $token], [], [
      '_route' => 'image.style_public',
      'scheme' => 'public',
      'image_style' => $style,
    ]);
    $original = new Response('', $code);
    $event = new ResponseEvent($this->createMock(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $original);
    $registry = $this->createMock(IconRegistryRepository::class);
    $registry->expects($token === 'valid' && $code === 404 && $styleId !== 'other' ? $this->once() : $this->never())
      ->method('find')->with('saint', '2348', 0)
      ->willReturn($status === 'removed' ? NULL : [
        'status' => $status,
        'remote_url' => 'https://example.org/images/icons/' . $filename,
        'local_uri' => $uri,
      ]);
    $files = $this->createMock(FileSystemInterface::class);
    $files->method('realpath')->with($uri)->willReturn($exists ? __FILE__ : FALSE);
    $paths = new IconPathResolver($files, $this->createMock(FileUrlGeneratorInterface::class));
    (new LegacyIconRedirectSubscriber($registry, $paths))->onResponse($event);

    if ($redirect) {
      $response = $event->getResponse();
      $this->assertTrue($response->isRedirect('/current.jpg?itok=new'));
      $this->assertSame(0, $response->getCacheableMetadata()->getCacheMaxAge());
      $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }
    else {
      $this->assertSame($original, $event->getResponse());
    }
  }

  /**
   * Provides legacy request and registry combinations.
   */
  public static function cases(): iterable {
    $viewer = IconRenderResolver::VIEWER_IMAGE_STYLE;
    yield 'viewer' => [TRUE, $viewer];
    yield 'card' => [TRUE, IconRenderResolver::CARD_IMAGE_STYLE];
    yield 'unrelated style' => [FALSE, 'other'];
    yield 'invalid token' => [FALSE, $viewer, 'wrong'];
    yield 'removed' => [FALSE, $viewer, 'valid', 'removed'];
    yield 'pending' => [FALSE, $viewer, 'valid', 'queued'];
    yield 'replaced' => [FALSE, $viewer, 'valid', 'ready', 'different.jpg'];
    yield 'missing' => [FALSE, $viewer, 'valid', 'ready', 'icon.jpg', FALSE];
    yield 'successful' => [FALSE, $viewer, 'valid', 'ready', 'icon.jpg', TRUE, 200];
  }

}
