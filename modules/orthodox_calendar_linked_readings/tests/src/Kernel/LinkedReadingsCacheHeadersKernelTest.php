<?php

declare(strict_types=1);

namespace Drupal\Tests\orthodox_calendar_linked_readings\Kernel;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\PageCache\RequestPolicyInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\orthodox_calendar_linked_readings\Controller\LinkedReadingController;
use Drupal\orthodox_calendar_linked_readings\Service\LinkedReadingRepository;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Tests the cache headers the linked readings endpoint produces on the wire.
 */
#[RunTestsInSeparateProcesses]
#[CoversClass(LinkedReadingController::class)]
#[Group('orthodox_calendar_linked_readings')]
final class LinkedReadingsCacheHeadersKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   *
   * @var string[]
   */
  protected static $modules = [
    'system',
    'user',
    'block',
    'image',
    'file',
    'field',
    'text',
    'filter',
    'node',
    'page_cache',
    'dynamic_page_cache',
    'orthodox_calendar',
    'orthodox_calendar_linked_readings',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installConfig(['system', 'user']);
    $this->config('system.performance')
      ->set('cache.page.max_age', 86400)
      ->save();

    $anonymous = Role::load(RoleInterface::ANONYMOUS_ID);
    $anonymous->grantPermission('access content');
    $anonymous->save();

    // Core's CommandLineOrUnsafeMethod request policy denies every CLI
    // request, so stand in a policy that allows, as for a web request.
    $this->container->set('page_cache_request_policy', new class implements RequestPolicyInterface {

      /**
       * {@inheritdoc}
       */
      public function check(Request $request) {
        return self::ALLOW;
      }

    });

    $repository = $this->createMock(LinkedReadingRepository::class);
    $repository->method('findByCalendarIds')->willReturn([
      'groups' => [
        ['calendarId' => '1512', 'items' => []],
        ['calendarId' => 'easter', 'items' => []],
      ],
      'cacheability' => (new CacheableMetadata())->setCacheTags(['config:user.role.anonymous']),
    ]);
    $this->container->set('orthodox_calendar_linked_readings.repository', $repository);
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * Linked readings retain their controller cache directives on the wire.
   */
  public function testLinkedReadingsEmitPublicBrowserAndSharedCacheHeaders(): void {
    $request = Request::create('/api/orthodox-calendar/readings', 'GET', ['ids' => '1512,easter']);
    $this->container->get('request_stack')->push($request);
    $response = $this->container->get('http_kernel')
      ->handle($request, HttpKernelInterface::MAIN_REQUEST, FALSE);

    $this->assertSame(200, $response->getStatusCode());
    $this->assertTrue($response->headers->hasCacheControlDirective('public'));
    $this->assertSame('3600', $response->headers->getCacheControlDirective('max-age'));
    $this->assertSame('86400', $response->headers->getCacheControlDirective('s-maxage'));
    $this->assertFalse($response->headers->hasCacheControlDirective('no-cache'));
  }

}
