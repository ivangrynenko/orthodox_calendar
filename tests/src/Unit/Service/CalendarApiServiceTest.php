<?php

declare(strict_types=1);

namespace Drupal\Tests\orthodox_calendar\Unit\Service;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\State\StateInterface;
use Drupal\orthodox_calendar\Service\CalendarApiService;
use Drupal\Tests\UnitTestCase;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Http\Message\RequestInterface;
use Psr\Log\LoggerInterface;

/**
 * Tests CalendarApiService.
 */
#[CoversClass(CalendarApiService::class)]
#[Group('orthodox_calendar')]
final class CalendarApiServiceTest extends UnitTestCase {

  /**
   * Verifies day and render caches can share one refresh boundary.
   */
  public function testDayCacheExpirationUsesAlignedBoundaries(): void {
    $history = [];
    $service = $this->createServiceWithHistory($history);

    $this->assertSame(900, $service->getDayCacheExpiration(0));
    $this->assertSame(900, $service->getDayCacheExpiration(899));
    $this->assertSame(1800, $service->getDayCacheExpiration(900));
    $this->assertSame(900, $service->getDayCacheMaxAge(0));
    $this->assertSame(1, $service->getDayCacheMaxAge(899));
  }

  /**
   * Verifies civil calendar dates do not shift when applying a timezone.
   */
  public function testReinterpretCalendarDatePreservesCivilDate(): void {
    $history = [];
    $service = $this->createServiceWithHistory($history);
    $apiDate = new \DateTimeImmutable('2026-04-12 00:00:00 UTC');

    $localDate = $service->reinterpretCalendarDate(
      $apiDate,
      new \DateTimeZone('America/New_York'),
    );

    $this->assertSame('2026-04-12', $localDate->format('Y-m-d'));
    $this->assertSame('America/New_York', $localDate->getTimezone()->getName());
  }

  /**
   * Original bypass token env var value before each test.
   */
  private string|false|null $originalBypassToken;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->originalBypassToken = getenv('ORTHODOX_CALENDAR_API_BYPASS_TOKEN');
    unset($_ENV['ORTHODOX_CALENDAR_API_BYPASS_TOKEN'], $_SERVER['ORTHODOX_CALENDAR_API_BYPASS_TOKEN']);
    putenv('ORTHODOX_CALENDAR_API_BYPASS_TOKEN');
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    if ($this->originalBypassToken === FALSE || $this->originalBypassToken === NULL) {
      putenv('ORTHODOX_CALENDAR_API_BYPASS_TOKEN');
      unset($_ENV['ORTHODOX_CALENDAR_API_BYPASS_TOKEN'], $_SERVER['ORTHODOX_CALENDAR_API_BYPASS_TOKEN']);
    }
    else {
      putenv('ORTHODOX_CALENDAR_API_BYPASS_TOKEN=' . $this->originalBypassToken);
      $_ENV['ORTHODOX_CALENDAR_API_BYPASS_TOKEN'] = $this->originalBypassToken;
      $_SERVER['ORTHODOX_CALENDAR_API_BYPASS_TOKEN'] = $this->originalBypassToken;
    }

    parent::tearDown();
  }

  /**
   * Verifies month requests omit the bypass header when the env var is unset.
   */
  public function testGetMonthDataOmitsBypassHeaderWhenEnvVarIsUnset(): void {
    $history = [];
    $service = $this->createServiceWithHistory($history);

    $this->assertSame([], $service->getMonthData(2026, 4));
    $this->assertCount(1, $history);
    $this->assertFalse($history[0]['request']->hasHeader('X-Ispovednik-CI-Bypass'));
  }

  /**
   * Verifies day requests send the bypass header for the live API host.
   */
  public function testGetDayDataSendsBypassHeaderForLiveApiHost(): void {
    $this->setBypassToken('ci-test-token');

    $history = [];
    $service = $this->createServiceWithHistory($history, [
      new Response(200, [], json_encode([
        'data' => [
          '2026-04-12' => ['events' => []],
        ],
      ], \JSON_THROW_ON_ERROR)),
    ]);

    $this->assertSame(['events' => []], $service->getDayData('2026', '04', '12'));
    $this->assertCount(1, $history);
    $this->assertSame('ci-test-token', $history[0]['request']->getHeaderLine('X-Ispovednik-CI-Bypass'));
  }

  /**
   * Verifies day requests and cache IDs vary by requested language.
   */
  public function testGetDayDataUsesRequestedLanguage(): void {
    $history = [];
    $service = $this->createServiceWithHistory($history, [
      new Response(200, [], json_encode([
        'data' => [
          '2026-04-12' => ['dayOfWeek' => 'Sunday'],
        ],
      ], \JSON_THROW_ON_ERROR)),
    ]);

    $this->assertSame(
      ['dayOfWeek' => 'Sunday'],
      $service->getDayData('2026', '04', '12', 'en'),
    );
    $this->assertCount(1, $history);
    $this->assertStringContainsString(
      '/api/v1/calendar/day/2026-04-12?lang=en',
      (string) $history[0]['request']->getUri(),
    );
  }

  /**
   * Verifies mock-host hymnography requests omit the bypass header.
   */
  public function testGetHymnographyByIdsOmitsBypassHeaderForMockHosts(): void {
    $this->setBypassToken('ci-test-token');

    $history = [];
    $service = $this->createServiceWithHistory($history, [
      new Response(200, [], json_encode([
        'data' => [
          ['id' => 'saint-01', 'troparia' => [['text' => 'First']]],
        ],
      ], \JSON_THROW_ON_ERROR)),
    ], 'http://nginx:8080/sites/default/files/orthodox-calendar-behat-fixtures');

    $this->assertArrayHasKey('saint-01', $service->getHymnographyByIds(['saint-01']));
    $this->assertCount(1, $history);
    $this->assertFalse($history[0]['request']->hasHeader('X-Ispovednik-CI-Bypass'));
  }

  /**
   * Verifies hymnography requests are split into smaller API batches.
   */
  public function testGetHymnographyByIdsUsesChunkedRequests(): void {
    $cache = $this->createMock(CacheBackendInterface::class);
    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $state = $this->createMock(StateInterface::class);
    $cacheTagsInvalidator = $this->createMock(CacheTagsInvalidatorInterface::class);
    $logger = $this->createMock(LoggerInterface::class);

    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')
      ->with('api_url')
      ->willReturn('https://api.ispovednik.org');
    $configFactory->method('get')
      ->with('orthodox_calendar.settings')
      ->willReturn($config);
    $state->method('get')
      ->with(CalendarApiService::API_URL_OVERRIDE_STATE_KEY, '')
      ->willReturn('');
    $loggerFactory->method('get')
      ->with('orthodox_calendar')
      ->willReturn($logger);
    $cache->method('get')
      ->willReturn(FALSE);

    $requestUrls = [];
    $handler = new MockHandler([
      new Response(200, [], json_encode([
        'data' => [
          ['id' => 'saint-01', 'troparia' => [['text' => 'First']]],
          ['id' => 'saint-02', 'troparia' => [['text' => 'Second']]],
        ],
      ], \JSON_THROW_ON_ERROR)),
      new Response(200, [], json_encode([
        'data' => [
          ['id' => 'saint-03', 'troparia' => [['text' => 'Third']]],
        ],
      ], \JSON_THROW_ON_ERROR)),
    ]);
    $history = [];
    $stack = HandlerStack::create($handler);
    $stack->push(Middleware::history($history));
    $httpClient = new Client(['handler' => $stack]);

    $cache->expects($this->once())
      ->method('set')
      ->with(
        $this->stringStartsWith('orthodox_calendar:hymnography:ru:'),
        $this->callback(static function (array $map): bool {
          return isset($map['saint-01'], $map['saint-02'], $map['saint-03']);
        }),
        CacheBackendInterface::CACHE_PERMANENT,
        $this->isArray(),
      );

    $service = new class($httpClient, $cache, $configFactory, $loggerFactory, $state, $cacheTagsInvalidator, $this->createLock()) extends CalendarApiService {

      /**
       * Uses a tiny batch size to make request chunking observable in tests.
       */
      protected function getHymnographyBatchSize(): int {
        return 2;
      }

    };

    $map = $service->getHymnographyByIds(['saint-01', 'saint-02', 'saint-03']);
    foreach ($history as $transaction) {
      $requestUrls[] = (string) $transaction['request']->getUri();
    }

    $this->assertCount(3, $map);
    $this->assertSame(['saint-01', 'saint-02'], $this->extractRequestedIds($requestUrls[0] ?? ''));
    $this->assertSame(['saint-03'], $this->extractRequestedIds($requestUrls[1] ?? ''));
  }

  /**
   * Verifies cached hymnography lookups do not hit the remote API.
   */
  public function testGetCachedHymnographyByIdsSkipsHttpRequests(): void {
    $httpClient = $this->createMock(ClientInterface::class);
    $cache = $this->createMock(CacheBackendInterface::class);
    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $state = $this->createMock(StateInterface::class);
    $cacheTagsInvalidator = $this->createMock(CacheTagsInvalidatorInterface::class);
    $logger = $this->createMock(LoggerInterface::class);

    $loggerFactory->method('get')
      ->with('orthodox_calendar')
      ->willReturn($logger);
    $cache->method('get')
      ->willReturnCallback(static function (string $cid): object|bool {
        return match ($cid) {
          'orthodox_calendar:hymnography:ru:' . hash('sha256', 'saint-01,saint-02,saint-03') => (object) [
            'data' => [
              'saint-01' => ['id' => 'saint-01', 'troparia' => [['text' => 'First']]],
              'saint-03' => ['id' => 'saint-03', 'troparia' => [['text' => 'Third']]],
            ],
          ],
          default => FALSE,
        };
      });
    $httpClient->expects($this->never())
      ->method('request');

    $service = new CalendarApiService($httpClient, $cache, $configFactory, $loggerFactory, $state, $cacheTagsInvalidator, $this->createLock());

    $map = $service->getCachedHymnographyByIds(['saint-01', 'saint-02', 'saint-03']);

    $this->assertSame(['saint-01', 'saint-03'], array_keys($map));
  }

  /**
   * Verifies numeric saint IDs are cached under stable string cache keys.
   */
  public function testGetHymnographyByIdsCachesNumericSaintIds(): void {
    $cache = $this->createMock(CacheBackendInterface::class);
    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $state = $this->createMock(StateInterface::class);
    $cacheTagsInvalidator = $this->createMock(CacheTagsInvalidatorInterface::class);
    $logger = $this->createMock(LoggerInterface::class);

    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')
      ->with('api_url')
      ->willReturn('https://api.ispovednik.org');
    $configFactory->method('get')
      ->with('orthodox_calendar.settings')
      ->willReturn($config);
    $state->method('get')
      ->with(CalendarApiService::API_URL_OVERRIDE_STATE_KEY, '')
      ->willReturn('');
    $loggerFactory->method('get')
      ->with('orthodox_calendar')
      ->willReturn($logger);
    $cache->method('get')
      ->willReturn(FALSE);

    $handler = new MockHandler([
      new Response(200, [], json_encode([
        'data' => [
          ['id' => 478, 'troparia' => [['text' => 'Numeric']]],
        ],
      ], \JSON_THROW_ON_ERROR)),
    ]);
    $httpClient = new Client(['handler' => HandlerStack::create($handler)]);

    $cache->expects($this->once())
      ->method('set')
      ->with(
        'orthodox_calendar:hymnography:ru:' . hash('sha256', '478'),
        $this->callback(static function (array $map): bool {
          return isset($map['478']) && ($map['478']['id'] ?? NULL) === '478';
        }),
        CacheBackendInterface::CACHE_PERMANENT,
        $this->isArray(),
      );

    $service = new CalendarApiService($httpClient, $cache, $configFactory, $loggerFactory, $state, $cacheTagsInvalidator, $this->createLock());
    /** @var array<int|string, array<string, mixed>> $map */
    $map = $service->getHymnographyByIds([478]);

    $this->assertArrayHasKey(478, $map);
  }

  /**
   * Verifies partial batch failure prevents caching incomplete results.
   */
  public function testGetHymnographyByIdsDoesNotCachePartialBatchFailure(): void {
    $cache = $this->createMock(CacheBackendInterface::class);
    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $state = $this->createMock(StateInterface::class);
    $cacheTagsInvalidator = $this->createMock(CacheTagsInvalidatorInterface::class);
    $logger = $this->createMock(LoggerInterface::class);

    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')
      ->with('api_url')
      ->willReturn('https://api.ispovednik.org');
    $configFactory->method('get')
      ->with('orthodox_calendar.settings')
      ->willReturn($config);
    $state->method('get')
      ->with(CalendarApiService::API_URL_OVERRIDE_STATE_KEY, '')
      ->willReturn('');
    $loggerFactory->method('get')
      ->with('orthodox_calendar')
      ->willReturn($logger);
    $cache->method('get')
      ->willReturn(FALSE);

    // First batch succeeds, second batch fails with a request exception.
    $handler = new MockHandler([
      new Response(200, [], json_encode([
        'data' => [
          ['id' => 'saint-01', 'troparia' => [['text' => 'First']]],
          ['id' => 'saint-02', 'troparia' => [['text' => 'Second']]],
        ],
      ], \JSON_THROW_ON_ERROR)),
      new RequestException('Server error', new Request('GET', '/test')),
    ]);
    $httpClient = new Client(['handler' => HandlerStack::create($handler)]);

    // Cache must NOT be written when a batch fails.
    $cache->expects($this->never())
      ->method('set');

    $service = new class($httpClient, $cache, $configFactory, $loggerFactory, $state, $cacheTagsInvalidator, $this->createLock()) extends CalendarApiService {

      /**
       * Uses a tiny batch size to make request chunking observable in tests.
       */
      protected function getHymnographyBatchSize(): int {
        return 2;
      }

    };

    $map = $service->getHymnographyByIds(['saint-01', 'saint-02', 'saint-03']);

    // Partial results are still returned to the caller.
    $this->assertCount(2, $map);
    $this->assertArrayHasKey('saint-01', $map);
    $this->assertArrayHasKey('saint-02', $map);
  }

  /**
   * Verifies a healthy multi-ID batch still costs a single upstream call.
   */
  public function testGetHymnographyByIdsUsesOneRequestWhenBatchSucceeds(): void {
    $requestedIdSets = [];
    $cache = $this->createIsolationCache();
    $cache->expects($this->once())->method('set');

    $service = $this->createIsolationService($requestedIdSets, [], $cache);
    $map = $service->getHymnographyByIds(['175', '176', '177']);

    $this->assertCount(3, $map);
    $this->assertCount(1, $requestedIdSets);
    $this->assertSame(['175', '176', '177'], $requestedIdSets[0]);
  }

  /**
   * Verifies one failing upstream ID cannot suppress the healthy saints.
   *
   * Reproduces the production fixture where saint 177 returns HTTP 500 while
   * every other ID in the 27 January batch returns HTTP 200.
   */
  public function testGetHymnographyByIdsIsolatesSingleFailingId(): void {
    $requestedIdSets = [];
    $cache = $this->createIsolationCache();
    // Partial results must never land under the full-set aggregate cache ID.
    $cache->expects($this->never())->method('set');
    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects($this->once())
      ->method('warning')
      ->with(
        $this->stringContains('isolated'),
        $this->callback(static function (array $context): bool {
          return $context['@count'] === 1
            && str_contains((string) $context['@ids'], '177 (status: 500')
            && !str_contains((string) $context['@ids'], 'Bypass');
        }),
      );

    $service = $this->createIsolationService($requestedIdSets, ['177'], $cache, $logger);
    $map = $service->getHymnographyByIds(['175', '176', '177', '178', '179', '180', '181']);

    $this->assertSame(
      ['175', '176', '178', '179', '180', '181'],
      $this->stringKeys($map),
    );
    $this->assertArrayNotHasKey('177', $map);

    // Isolation must reduce the failing ID to an individual request and stop.
    $this->assertSame(1, $this->countRequestsFor($requestedIdSets, '177'));
    // Binary splitting needs at most 2n-1 upstream calls for n IDs.
    $this->assertLessThanOrEqual(13, count($requestedIdSets));
  }

  /**
   * Verifies an individually failing ID is not retried in a loop.
   */
  public function testGetHymnographyByIdsStopsRetryingIndividualFailingId(): void {
    $requestedIdSets = [];
    $cache = $this->createIsolationCache();
    $cache->expects($this->never())->method('set');

    $service = $this->createIsolationService($requestedIdSets, ['177'], $cache);
    $map = $service->getHymnographyByIds(['177']);

    $this->assertSame([], $map);
    $this->assertSame([['177']], $requestedIdSets);
  }

  /**
   * Verifies isolation also protects akathist and canon batches.
   */
  public function testGetAkathistsByIdsIsolatesFailingId(): void {
    $requestedIdSets = [];
    $cache = $this->createIsolationCache();
    $cache->expects($this->never())->method('set');

    $service = $this->createIsolationService($requestedIdSets, ['177'], $cache);
    $map = $service->getAkathistsByIds(['176', '177', '178']);

    $this->assertSame(['176', '178'], $this->stringKeys($map));
    $this->assertContains(['177'], $requestedIdSets);
  }

  /**
   * Verifies a fully recovered batch is still cached under the aggregate ID.
   */
  public function testGetHymnographyByIdsCachesWhenIsolationRecoversEveryId(): void {
    $requestedIdSets = [];
    $cache = $this->createIsolationCache();
    $cache->expects($this->once())
      ->method('set')
      ->with(
        $this->stringStartsWith('orthodox_calendar:hymnography:ru:'),
        $this->callback(static fn (array $map): bool => count($map) === 4),
        CacheBackendInterface::CACHE_PERMANENT,
        $this->isArray(),
      );

    // Only the initial four-ID request fails; every subset then succeeds.
    $service = $this->createIsolationService($requestedIdSets, [], $cache, NULL, 10, [
      ['301', '302', '303', '304'],
    ]);
    $map = $service->getHymnographyByIds(['301', '302', '303', '304']);

    $this->assertSame(['301', '302', '303', '304'], $this->stringKeys($map));
    $this->assertCount(3, $requestedIdSets);
  }

  /**
   * Verifies a gateway-level outage is not amplified into a retry tree.
   */
  public function testGetHymnographyByIdsDoesNotSplitOnEndpointWideFailure(): void {
    $requestedIdSets = [];
    $cache = $this->createIsolationCache();
    $cache->expects($this->never())->method('set');
    $logger = $this->createMock(LoggerInterface::class);
    // The outage is reported once, and never as an isolated saint ID.
    $logger->expects($this->once())->method('error');
    $logger->expects($this->never())->method('warning');

    $ids = ['175', '176', '177', '178', '179', '180', '181'];
    $service = $this->createIsolationService($requestedIdSets, $ids, $cache, $logger, 10, [], 503);
    $map = $service->getHymnographyByIds($ids);

    $this->assertSame([], $map);
    $this->assertCount(1, $requestedIdSets);
  }

  /**
   * Verifies a transport failure with no response stops after one request.
   *
   * A connect or read timeout costs the full request timeout, so splitting
   * would turn one timeout into a tree of them.
   */
  public function testGetHymnographyByIdsDoesNotSplitOnTransportFailure(): void {
    $requestedIdSets = [];
    $cache = $this->createIsolationCache();
    $cache->expects($this->never())->method('set');

    $ids = ['175', '176', '177', '178', '179', '180', '181'];
    $service = $this->createIsolationService($requestedIdSets, $ids, $cache, NULL, 10, [], 0);
    $map = $service->getHymnographyByIds($ids);

    $this->assertSame([], $map);
    $this->assertCount(1, $requestedIdSets);
  }

  /**
   * Verifies an endpoint-wide failure mid-isolation stops that subtree.
   */
  public function testGetHymnographyByIdsStopsIsolationWhenEndpointFails(): void {
    $requestedIdSets = [];
    $cache = $this->createIsolationCache();
    $cache->expects($this->never())->method('set');

    // Every request fails with a rate limit, which no subset can avoid.
    $ids = ['201', '202', '203', '204'];
    $service = $this->createIsolationService($requestedIdSets, $ids, $cache, NULL, 10, [], 429);
    $map = $service->getHymnographyByIds($ids);

    $this->assertSame([], $map);
    $this->assertCount(1, $requestedIdSets);
  }

  /**
   * Returns the map keys as strings.
   *
   * PHP casts numeric string array keys to integers, so saint IDs need
   * normalising before comparison.
   *
   * @param array<string|int, mixed> $map
   *   Payload map keyed by saint ID.
   *
   * @return array<int, string>
   *   Saint IDs as strings.
   */
  private function stringKeys(array $map): array {
    return array_map(static fn ($key): string => (string) $key, array_keys($map));
  }

  /**
   * Creates a cache mock that always misses.
   */
  private function createIsolationCache(): CacheBackendInterface&MockObject {
    $cache = $this->createMock(CacheBackendInterface::class);
    $cache->method('get')->willReturn(FALSE);

    return $cache;
  }

  /**
   * Counts upstream requests that asked for exactly one saint ID.
   *
   * @param array<int, array<int, string>> $requestedIdSets
   *   Captured ID sets requested upstream.
   * @param string $id
   *   Saint ID that must have been requested on its own.
   *
   * @return int
   *   Number of matching requests.
   */
  private function countRequestsFor(array $requestedIdSets, string $id): int {
    $matches = 0;
    foreach ($requestedIdSets as $requested) {
      if ($requested === [$id]) {
        $matches++;
      }
    }

    return $matches;
  }

  /**
   * Creates a service whose upstream fails for the supplied saint IDs.
   *
   * @param array<int, array<int, string>> $requestedIdSets
   *   Mutable capture of the ID sets requested upstream, in order.
   * @param array<int, string> $failingIds
   *   Saint IDs that make any containing request return HTTP 500.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache
   *   Cache backend mock.
   * @param \Psr\Log\LoggerInterface|null $logger
   *   Optional logger mock.
   * @param int $batchSize
   *   Batch size used for both hymnography and liturgical text requests.
   * @param array<int, array<int, string>> $failingIdSets
   *   Exact ID sets that must fail regardless of the failing IDs.
   * @param int $failureStatus
   *   HTTP status returned for a failing request, or 0 to simulate a transport
   *   failure that never receives a response, such as a connect timeout.
   */
  private function createIsolationService(
    array &$requestedIdSets,
    array $failingIds,
    CacheBackendInterface $cache,
    ?LoggerInterface $logger = NULL,
    int $batchSize = 10,
    array $failingIdSets = [],
    int $failureStatus = 500,
  ): CalendarApiService {
    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $state = $this->createMock(StateInterface::class);
    $cacheTagsInvalidator = $this->createMock(CacheTagsInvalidatorInterface::class);
    $config = $this->createMock(ImmutableConfig::class);

    $config->method('get')->with('api_url')->willReturn('https://api.ispovednik.org');
    $configFactory->method('get')
      ->with('orthodox_calendar.settings')
      ->willReturn($config);
    $state->method('get')
      ->with(CalendarApiService::API_URL_OVERRIDE_STATE_KEY, '')
      ->willReturn('');
    $loggerFactory->method('get')
      ->with('orthodox_calendar')
      ->willReturn($logger ?? $this->createMock(LoggerInterface::class));

    $handler = function (RequestInterface $request) use (&$requestedIdSets, $failingIds, $failingIdSets, $failureStatus): PromiseInterface {
      $ids = $this->extractRequestedIds((string) $request->getUri());
      $requestedIdSets[] = $ids;

      $failed = array_intersect($ids, $failingIds) !== []
        || in_array($ids, $failingIdSets, TRUE);
      if ($failed && $failureStatus === 0) {
        return Create::rejectionFor(new ConnectException('cURL error 28: Operation timed out', $request));
      }
      if ($failed) {
        return Create::promiseFor(new Response($failureStatus, [], json_encode([
          'error' => ['message' => 'Upstream failure'],
        ], \JSON_THROW_ON_ERROR)));
      }

      $data = array_map(
        static fn (string $id): array => ['id' => $id, 'troparia' => [['text' => 'T-' . $id]]],
        $ids,
      );

      return Create::promiseFor(new Response(200, [], json_encode(
        ['data' => $data],
        \JSON_THROW_ON_ERROR,
      )));
    };

    $httpClient = new Client(['handler' => HandlerStack::create($handler)]);

    $service = new class($httpClient, $cache, $configFactory, $loggerFactory, $state, $cacheTagsInvalidator, $this->createLock()) extends CalendarApiService {

      /**
       * Batch size applied to both hymnography and liturgical text requests.
       */
      public int $testBatchSize = 10;

      /**
       * {@inheritdoc}
       */
      protected function getHymnographyBatchSize(): int {
        return $this->testBatchSize;
      }

      /**
       * {@inheritdoc}
       */
      protected function getLiturgicalTextBatchSize(): int {
        return $this->testBatchSize;
      }

    };
    $service->testBatchSize = $batchSize;

    return $service;
  }

  /**
   * Extracts hymnography ids from a request URL.
   *
   * @return array<int, string>
   *   Parsed repeated id query params.
   */
  private function extractRequestedIds(string $url): array {
    $query = parse_url($url, \PHP_URL_QUERY);
    if (!is_string($query) || $query === '') {
      return [];
    }

    $ids = [];
    foreach (explode('&', $query) as $part) {
      if (!str_starts_with($part, 'id=')) {
        continue;
      }
      $ids[] = rawurldecode(substr($part, 3));
    }

    return $ids;
  }

  /**
   * Creates a service instance backed by a request history stack.
   *
   * @param array<int, array<string, mixed>> $history
   *   Mutable request history capture.
   * @param array<int, \Psr\Http\Message\ResponseInterface> $responses
   *   Mock responses to serve.
   * @param string $apiBaseUrl
   *   Configured API base URL.
   */
  private function createServiceWithHistory(array &$history, array $responses = [], string $apiBaseUrl = 'https://api.ispovednik.org'): CalendarApiService {
    $cache = $this->createMock(CacheBackendInterface::class);
    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $state = $this->createMock(StateInterface::class);
    $cacheTagsInvalidator = $this->createMock(CacheTagsInvalidatorInterface::class);
    $logger = $this->createMock(LoggerInterface::class);
    $config = $this->createMock(ImmutableConfig::class);

    $config->method('get')
      ->with('api_url')
      ->willReturn($apiBaseUrl);
    $configFactory->method('get')
      ->with('orthodox_calendar.settings')
      ->willReturn($config);
    $state->method('get')
      ->with(CalendarApiService::API_URL_OVERRIDE_STATE_KEY, '')
      ->willReturn('');
    $loggerFactory->method('get')
      ->with('orthodox_calendar')
      ->willReturn($logger);
    $cache->method('get')
      ->willReturn(FALSE);
    $cache->method('set');

    $handler = new MockHandler($responses === [] ? [
      new Response(200, [], json_encode(['data' => []], \JSON_THROW_ON_ERROR)),
    ] : $responses);
    $stack = HandlerStack::create($handler);
    $stack->push(Middleware::history($history));
    $httpClient = new Client(['handler' => $stack]);

    return new CalendarApiService($httpClient, $cache, $configFactory, $loggerFactory, $state, $cacheTagsInvalidator, $this->createLock());
  }

  /**
   * Sets the runtime bypass token env var for the current test.
   */
  private function setBypassToken(string $token): void {
    putenv('ORTHODOX_CALENDAR_API_BYPASS_TOKEN=' . $token);
    $_ENV['ORTHODOX_CALENDAR_API_BYPASS_TOKEN'] = $token;
    $_SERVER['ORTHODOX_CALENDAR_API_BYPASS_TOKEN'] = $token;
  }

  /**
   * Creates a lock backend that always grants the isolation lock.
   */
  private function createLock(): LockBackendInterface {
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(TRUE);

    return $lock;
  }

}
