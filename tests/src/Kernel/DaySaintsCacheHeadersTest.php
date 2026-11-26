<?php

declare(strict_types=1);

namespace Drupal\Tests\orthodox_calendar\Kernel;

use Drupal\Core\Cache\CacheableJsonResponse;
use Drupal\Core\EventSubscriber\FinishResponseSubscriber;
use Drupal\Core\PageCache\RequestPolicyInterface;
use Drupal\Core\PageCache\ResponsePolicyInterface;
use Drupal\Core\Routing\RouteObjectInterface;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Drupal\orthodox_calendar\Controller\CalendarSaintDataController;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Verifies the day-saints endpoint keeps its public cache headers.
 *
 * The controller sets "public", "max-age" and "s-maxage" on the response, but
 * those headers only survive if the route stays cacheable as far as
 * page_cache_response_policy is concerned. A route option such as
 * "no_cache: TRUE" makes FinishResponseSubscriber replace the whole
 * Cache-Control header with "no-cache, must-revalidate" and strip Vary, ETag
 * and Last-Modified, so this contract cannot be verified from a unit test on
 * the controller alone.
 *
 * @see \Drupal\Core\PageCache\ResponsePolicy\DenyNoCacheRoutes
 * @see \Drupal\Core\EventSubscriber\FinishResponseSubscriber::onRespond()
 */
#[RunTestsInSeparateProcesses]
#[CoversClass(CalendarSaintDataController::class)]
#[Group('orthodox_calendar')]
final class DaySaintsCacheHeadersTest extends KernelTestBase {

  /**
   * The page max-age used by the deployed site configuration.
   */
  private const PAGE_MAX_AGE = 86400;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'file',
    'image',
    'block',
    // Provides dynamic_page_cache_response_policy.
    'dynamic_page_cache',
    'orthodox_calendar',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installConfig(['system']);
    // The core default of 0 disables outbound cache headers for every
    // response; the deployed site sets 86400.
    $this->config('system.performance')
      ->set('cache.page.max_age', self::PAGE_MAX_AGE)
      ->save();
  }

  /**
   * The route must stay storable and header-cacheable for shared caches.
   */
  #[DataProvider('providerCachePolicies')]
  public function testRouteIsNotExcludedFromCachePolicy(string $policyService): void {
    [$request, $response] = $this->buildRequestAndResponse();

    $this->assertNotSame(
      ResponsePolicyInterface::DENY,
      $this->container->get($policyService)->check($response, $request),
      sprintf(
        '%s excludes the day-saints route. Excluding it keeps the payload out of that cache bin, but it also costs the public Cache-Control headers; see the class docblock.',
        $policyService
      )
    );
  }

  /**
   * Data provider for testRouteIsNotExcludedFromCachePolicy().
   *
   * @return array<string, array{0: string}>
   *   Cache policy service names.
   */
  public static function providerCachePolicies(): array {
    return [
      'page cache' => ['page_cache_response_policy'],
      'dynamic page cache' => ['dynamic_page_cache_response_policy'],
    ];
  }

  /**
   * The public cache headers must survive the response pipeline.
   */
  public function testPublicCacheHeadersSurviveTheResponsePipeline(): void {
    [$request, $response] = $this->buildRequestAndResponse();

    // FinishResponseSubscriber also consults page_cache_request_policy, and
    // CommandLineOrUnsafeMethod unconditionally denies under PHP_SAPI "cli".
    // Stub that out so the assertion covers the route-controlled half of the
    // decision -- the response policy -- rather than the test environment.
    $subscriber = new FinishResponseSubscriber(
      $this->container->get('language_manager'),
      $this->container->get('config.factory'),
      $this->createAllowAllRequestPolicy(),
      $this->container->get('page_cache_response_policy'),
      $this->container->get('cache_contexts_manager'),
      $this->container->get('datetime.time'),
    );

    $subscriber->onRespond(new ResponseEvent(
      $this->container->get('http_kernel'),
      $request,
      HttpKernelInterface::MAIN_REQUEST,
      $response
    ));

    $cacheControl = (string) $response->headers->get('Cache-Control');
    $this->assertStringContainsString('public', $cacheControl);
    $this->assertStringContainsString('max-age=' . self::PAGE_MAX_AGE, $cacheControl);
    $this->assertStringContainsString('s-maxage=' . self::PAGE_MAX_AGE, $cacheControl);
    $this->assertStringNotContainsString('no-cache', $cacheControl);
  }

  /**
   * Builds a request bound to the day-saints route and a matching response.
   *
   * @return array{0: \Symfony\Component\HttpFoundation\Request, 1: \Drupal\Core\Cache\CacheableJsonResponse}
   *   The request and the response the controller would return.
   */
  private function buildRequestAndResponse(): array {
    $route = $this->container->get('router.route_provider')
      ->getRouteByName('orthodox_calendar.day_saints');

    $request = Request::create('/api/orthodox-calendar/day/2030/01/15/saints', 'GET', ['fields' => 'links']);
    $request->attributes->set(RouteObjectInterface::ROUTE_NAME, 'orthodox_calendar.day_saints');
    $request->attributes->set(RouteObjectInterface::ROUTE_OBJECT, $route);
    // KernelTestBase::tearDown() reads the session off the top of the stack.
    $request->setSession(new Session(new MockArraySessionStorage()));
    $this->container->get('request_stack')->push($request);

    $response = new CacheableJsonResponse(['data' => []]);
    $response->setPublic();
    $response->setMaxAge(self::PAGE_MAX_AGE);
    $response->setSharedMaxAge(self::PAGE_MAX_AGE);

    return [$request, $response];
  }

  /**
   * Returns a request policy that always allows page caching.
   */
  private function createAllowAllRequestPolicy(): RequestPolicyInterface {
    return new class implements RequestPolicyInterface {

      /**
       * {@inheritdoc}
       */
      public function check(Request $request): string {
        return self::ALLOW;
      }

    };
  }

}
