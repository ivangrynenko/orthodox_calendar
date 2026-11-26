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
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;

/**
 * Tests the CalendarApiService service.
 */
#[CoversClass(CalendarApiService::class)]
#[Group('orthodox_calendar')]
final class CalendarApiServiceTest extends UnitTestCase {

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
    $map = $service->getHymnographyByIds(['478']);

    $this->assertArrayHasKey('478', $map);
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
