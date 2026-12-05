<?php

declare(strict_types=1);

namespace Drupal\Tests\orthodox_calendar\Kernel;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\EventSubscriber\FinishResponseSubscriber;
use Drupal\Core\PageCache\RequestPolicyInterface;
use Drupal\Core\Render\HtmlResponse;
use Drupal\KernelTests\KernelTestBase;
use Drupal\orthodox_calendar\EventSubscriber\CalendarExpiresHeaderSubscriber;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Verifies calendar pages get an Expires header from their bubbled max-age.
 *
 * Internal Page Cache ignores render max-age and only reads Expires, so
 * without this a cached day page or month block would keep yesterday's
 * "today" after midnight.
 *
 * @see \Drupal\page_cache\StackMiddleware\PageCache::storeResponse()
 */
#[RunTestsInSeparateProcesses]
#[CoversClass(CalendarExpiresHeaderSubscriber::class)]
#[Group('orthodox_calendar')]
final class CalendarExpiresHeaderTest extends KernelTestBase {

  /**
   * Remaining lifetime of the day cache used by the tests.
   */
  private const DAY_MAX_AGE = 900;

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
    'orthodox_calendar',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system']);
  }

  /**
   * The subscriber runs after core sets its default Expires header.
   */
  public function testSubscriberRunsAfterFinishResponseSubscriber(): void {
    $dispatcher = $this->container->get('event_dispatcher');
    $priority = NULL;
    $corePriority = NULL;
    foreach ($dispatcher->getListeners(KernelEvents::RESPONSE) as $listener) {
      if (!is_array($listener)) {
        continue;
      }
      if ($listener[0] instanceof CalendarExpiresHeaderSubscriber) {
        $priority = $dispatcher->getListenerPriority(KernelEvents::RESPONSE, $listener);
      }
      if ($listener[0] instanceof FinishResponseSubscriber && $listener[1] === 'onRespond') {
        $corePriority = $dispatcher->getListenerPriority(KernelEvents::RESPONSE, $listener);
      }
    }

    $this->assertNotNull($priority, 'The Expires subscriber is registered.');
    $this->assertNotNull($corePriority);
    $this->assertLessThan($corePriority, $priority);
  }

  /**
   * Calendar responses expire with their bubbled max-age.
   */
  #[DataProvider('providerPageMaxAge')]
  public function testCalendarResponseExpiresWithItsMaxAge(int $pageMaxAge): void {
    $this->config('system.performance')
      ->set('cache.page.max_age', $pageMaxAge)
      ->save();
    $response = $this->createResponse(['orthodox_calendar:data'], self::DAY_MAX_AGE);

    $this->dispatchResponse($response);

    $requestTime = $this->container->get('datetime.time')->getRequestTime();
    $this->assertSame($requestTime + self::DAY_MAX_AGE, $response->getExpires()?->getTimestamp());
    if ($pageMaxAge > 0) {
      $this->assertSame((string) self::DAY_MAX_AGE, $response->headers->getCacheControlDirective('max-age'));
    }
  }

  /**
   * Data provider for testCalendarResponseExpiresWithItsMaxAge().
   *
   * @return array<string, array{0: int}>
   *   Site page cache max-age values.
   */
  public static function providerPageMaxAge(): array {
    return [
      'browser and proxy caching enabled' => [86400],
      'browser and proxy caching disabled' => [0],
    ];
  }

  /**
   * Responses without calendar data keep core's headers.
   */
  public function testOtherResponsesAreUntouched(): void {
    $this->config('system.performance')
      ->set('cache.page.max_age', 86400)
      ->save();
    $response = $this->createResponse(['node_list'], self::DAY_MAX_AGE);

    $this->dispatchResponse($response);

    $this->assertLessThan($this->container->get('datetime.time')->getRequestTime(), $response->getExpires()?->getTimestamp());
    $this->assertSame('86400', $response->headers->getCacheControlDirective('max-age'));
  }

  /**
   * Permanent calendar responses keep core's headers.
   */
  public function testPermanentCalendarResponseIsUntouched(): void {
    $response = $this->createResponse(['orthodox_calendar:data'], -1);

    $this->dispatchResponse($response);

    $this->assertLessThan($this->container->get('datetime.time')->getRequestTime(), $response->getExpires()?->getTimestamp());
  }

  /**
   * Builds an HTML response with the given cacheability.
   *
   * @param list<string> $tags
   *   Cache tags.
   * @param int $maxAge
   *   Bubbled max-age.
   */
  private function createResponse(array $tags, int $maxAge): HtmlResponse {
    $response = new HtmlResponse('<html></html>');
    $response->addCacheableDependency(
      (new CacheableMetadata())->setCacheTags($tags)->setCacheMaxAge($maxAge),
    );

    return $response;
  }

  /**
   * Runs core's response headers and then the calendar subscriber.
   */
  private function dispatchResponse(HtmlResponse $response): void {
    $request = Request::create('/orthodox-calendar/2030/01/15');
    // KernelTestBase::tearDown() reads the session off the top of the stack.
    $request->setSession(new Session(new MockArraySessionStorage()));
    $this->container->get('request_stack')->push($request);
    $event = new ResponseEvent(
      $this->container->get('http_kernel'),
      $request,
      HttpKernelInterface::MAIN_REQUEST,
      $response,
    );

    // CommandLineOrUnsafeMethod denies every CLI request, so use a policy
    // that allows caching to exercise the cacheable branch of core.
    (new FinishResponseSubscriber(
      $this->container->get('language_manager'),
      $this->container->get('config.factory'),
      $this->createAllowAllRequestPolicy(),
      $this->container->get('page_cache_response_policy'),
      $this->container->get('cache_contexts_manager'),
      $this->container->get('datetime.time'),
    ))->onRespond($event);

    $this->container->get('orthodox_calendar.expires_header_subscriber')->onResponse($event);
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
