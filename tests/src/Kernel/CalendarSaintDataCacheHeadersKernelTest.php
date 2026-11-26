<?php

declare(strict_types=1);

namespace Drupal\Tests\orthodox_calendar\Kernel;

use Drupal\Core\PageCache\RequestPolicyInterface;
use Drupal\Core\PageCache\ResponsePolicyInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\KernelTests\KernelTestBase;
use Drupal\orthodox_calendar\Service\SaintPagePayloadBuilder;
use Drupal\orthodox_calendar\Service\LinkedReadingRepository;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Tests the cache policy and headers the saints endpoint actually produces.
 *
 * What a controller sets on its response is not the last word. Once the page
 * cache policy denies a response, FinishResponseSubscriber replaces
 * Cache-Control with 'no-cache, must-revalidate' and strips ETag, Last-Modified
 * and Vary. Asserting on the response object a controller returns therefore
 * proves nothing about what a client receives, so these tests drive real
 * requests through the HTTP kernel instead.
 */
#[Group('orthodox_calendar')]
final class CalendarSaintDataCacheHeadersKernelTest extends KernelTestBase {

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
    'page_cache',
    'dynamic_page_cache',
    'orthodox_calendar',
  ];

  /**
   * The request most recently pushed through the HTTP kernel.
   */
  private ?Request $request = NULL;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installConfig(['system', 'user']);

    // Mirror production: the anonymous page cache lifetime is 24h. Core only
    // preserves a controller's own Cache-Control while this is above zero.
    // @see web/sites/default/production.settings.php
    $this->config('system.performance')
      ->set('cache.page.max_age', 86400)
      ->save();

    // The route requires 'access content' and the endpoint is public.
    $anonymous = Role::load(RoleInterface::ANONYMOUS_ID);
    $anonymous->grantPermission('access content');
    $anonymous->save();

    // Core's CommandLineOrUnsafeMethod request policy denies unconditionally
    // when PHP_SAPI is 'cli', which would make every response here look
    // uncacheable no matter what this module does. Stand in a policy that
    // allows, so the assertions below reflect a web request. This replaces an
    // environment check only — the response policies, which are what this
    // module actually influences, are left untouched.
    $this->container->set('page_cache_request_policy', new class implements RequestPolicyInterface {

      /**
       * {@inheritdoc}
       */
      public function check(Request $request) {
        return self::ALLOW;
      }

    });

    $this->container->set(
      'orthodox_calendar.saint_page_payload_builder',
      $this->mockPayloadBuilder()
    );
    $this->container->set(
      'orthodox_calendar.linked_reading_repository',
      $this->mockLinkedReadingRepository()
    );
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * The full projection is refused by both page cache backends.
   */
  public function testFullProjectionIsDeniedByBothPageCaches(): void {
    $response = $this->request('/api/orthodox-calendar/day/2030/01/15/saints');

    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame(
      ResponsePolicyInterface::DENY,
      $this->container->get('page_cache_response_policy')->check($response, $this->request)
    );
    $this->assertSame(
      ResponsePolicyInterface::DENY,
      $this->container->get('dynamic_page_cache_response_policy')->check($response, $this->request)
    );
  }

  /**
   * Excluding the full projection also makes it uncacheable downstream.
   *
   * This is the cost of the exclusion rather than a goal of it. The assertion
   * exists so the trade-off cannot be reintroduced as a surprise: any future
   * attempt to advertise public/s-maxage on this variant will fail here rather
   * than pass in a unit test and disappear on the wire.
   */
  public function testFullProjectionEmitsUncacheableHeaders(): void {
    $response = $this->request('/api/orthodox-calendar/day/2030/01/15/saints');

    $this->assertTrue($response->headers->hasCacheControlDirective('no-cache'));
    $this->assertTrue($response->headers->hasCacheControlDirective('must-revalidate'));
    $this->assertFalse($response->headers->hasCacheControlDirective('public'));
    $this->assertFalse($response->headers->hasCacheControlDirective('s-maxage'));
  }

  /**
   * The slim projection keeps Drupal, browser and shared caching.
   */
  public function testLinksProjectionRemainsCacheable(): void {
    $response = $this->request(
      '/api/orthodox-calendar/day/2030/01/15/saints',
      ['fields' => 'links']
    );

    $this->assertSame(200, $response->getStatusCode());
    $this->assertNotSame(
      ResponsePolicyInterface::DENY,
      $this->container->get('page_cache_response_policy')->check($response, $this->request)
    );
    $this->assertTrue($response->headers->hasCacheControlDirective('public'));
    $this->assertSame('86400', $response->headers->getCacheControlDirective('max-age'));
    $this->assertSame('86400', $response->headers->getCacheControlDirective('s-maxage'));
    $this->assertFalse($response->headers->hasCacheControlDirective('no-cache'));
  }

  /**
   * Linked readings retain their controller cache directives on the wire.
   */
  public function testLinkedReadingsEmitPublicBrowserAndSharedCacheHeaders(): void {
    $response = $this->request('/api/orthodox-calendar/readings', ['ids' => '1512,easter']);

    $this->assertSame(200, $response->getStatusCode());
    $this->assertTrue($response->headers->hasCacheControlDirective('public'));
    $this->assertSame('3600', $response->headers->getCacheControlDirective('max-age'));
    $this->assertSame('86400', $response->headers->getCacheControlDirective('s-maxage'));
    $this->assertFalse($response->headers->hasCacheControlDirective('no-cache'));
  }

  /**
   * Sends one request through the HTTP kernel and returns the response.
   *
   * @param string $path
   *   The request path.
   * @param array<string, string> $query
   *   Query arguments.
   *
   * @return \Symfony\Component\HttpFoundation\Response
   *   The response as it would leave Drupal.
   */
  private function request(string $path, array $query = []) {
    $this->request = Request::create($path, 'GET', $query);
    $this->container->get('request_stack')->push($this->request);

    return $this->container->get('http_kernel')
      ->handle($this->request, HttpKernelInterface::MAIN_REQUEST, FALSE);
  }

  /**
   * Builds a payload builder that answers without touching the calendar API.
   *
   * @return \Drupal\orthodox_calendar\Service\SaintPagePayloadBuilder
   *   A stubbed payload builder.
   */
  private function mockPayloadBuilder(): SaintPagePayloadBuilder {
    $builder = $this->createMock(SaintPagePayloadBuilder::class);
    $collection = [
      'day' => [
        'year' => '2030',
        'month' => '01',
        'day' => '15',
        'url' => '/orthodox-calendar/2030/01/15',
      ],
      'currentSaintId' => 'saint-1',
      'saints' => [
        [
          'id' => 'saint-1',
          'name' => 'Первый',
          'title' => 'Первый',
          'url' => '/orthodox-calendar/2030/01/15/saint/saint-1',
          'render' => ['#markup' => 'render-1'],
        ],
      ],
      'cache' => [
        'tags' => ['orthodox_calendar:data'],
        'max-age' => 86400,
      ],
    ];
    $builder->method('buildSaintPageCollection')->willReturn($collection);
    $builder->method('buildSaintPageLinksCollection')->willReturn($collection);

    return $builder;
  }

  /**
   * Builds a repository stub without a database-backed content query.
   */
  private function mockLinkedReadingRepository(): LinkedReadingRepository {
    $repository = $this->createMock(LinkedReadingRepository::class);
    $repository->method('findByCalendarIds')->willReturn([
      'groups' => [
        ['calendarId' => '1512', 'items' => []],
        ['calendarId' => 'easter', 'items' => []],
      ],
      'cacheability' => (new CacheableMetadata())->setCacheTags(['config:user.role.anonymous']),
    ]);
    return $repository;
  }

}
