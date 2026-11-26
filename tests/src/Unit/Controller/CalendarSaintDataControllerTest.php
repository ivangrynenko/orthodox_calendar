<?php

declare(strict_types=1);

namespace Drupal\Tests\orthodox_calendar\Unit\Controller;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\Cache;
use Drupal\Core\PageCache\ResponsePolicy\KillSwitch;
use Drupal\Core\PageCache\ResponsePolicyInterface;
use Drupal\Core\Render\RendererInterface;
use Drupal\orthodox_calendar\Controller\CalendarSaintDataController;
use Drupal\orthodox_calendar\Service\SaintPagePayloadBuilder;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Tests CalendarSaintDataController.
 */
#[CoversClass(CalendarSaintDataController::class)]
#[Group('orthodox_calendar')]
final class CalendarSaintDataControllerTest extends UnitTestCase {

  /**
   * Fixed request time used to assert the Expires header.
   */
  private const REQUEST_TIME = 1893456000;

  /**
   * Verifies the JSON endpoint renders saint fragments and cache metadata.
   */
  public function testProxyDaySaintsBuildsCacheableJsonResponse(): void {
    $builder = $this->createMock(SaintPagePayloadBuilder::class);
    $builder->expects($this->once())
      ->method('buildSaintPageCollection')
      ->with('2030', '01', '15', 'saint-2')
      ->willReturn([
        'day' => [
          'year' => '2030',
          'month' => '01',
          'day' => '15',
          'url' => '/orthodox-calendar/2030/01/15',
        ],
        'currentSaintId' => 'saint-2',
        'saints' => [
          [
            'id' => 'saint-1',
            'name' => 'Первый',
            'title' => 'Первый',
            'url' => '/orthodox-calendar/2030/01/15/saint/saint-1',
            'render' => ['#markup' => 'render-1'],
          ],
          [
            'id' => 'saint-2',
            'name' => 'Второй',
            'title' => 'Второй',
            'url' => '/orthodox-calendar/2030/01/15/saint/saint-2',
            'render' => ['#markup' => 'render-2'],
          ],
        ],
        'cache' => [
          'tags' => ['orthodox_calendar:data', 'orthodox_calendar:month:2030:01'],
          'max-age' => 86400,
        ],
      ]);

    $renderer = $this->createMock(RendererInterface::class);
    $renderer->expects($this->exactly(2))
      ->method('renderInIsolation')
      ->willReturnCallback(static function (array &$build): string {
        return $build['#markup'] === 'render-1'
          ? '<div class="orthodox-calendar-saint-page">Первый</div>'
          : '<div class="orthodox-calendar-saint-page">Второй</div>';
      });

    $killSwitch = new KillSwitch();
    $controller = new CalendarSaintDataController($builder, $renderer, $killSwitch, $this->createTime());
    $request = Request::create('/api/orthodox-calendar/day/2030/01/15/saints', 'GET', [
      'current' => 'saint-2',
    ]);

    $response = $controller->proxyDaySaints($request, '2030', '01', '15');
    $payload = json_decode((string) $response->getContent(), TRUE, 512, \JSON_THROW_ON_ERROR);

    $this->assertSame('saint-2', $payload['data']['currentSaintId']);
    $this->assertSame('Первый', $payload['data']['saints'][0]['name']);
    $this->assertStringContainsString('orthodox-calendar-saint-page', $payload['data']['saints'][1]['html']);
    $this->assertSame(86400, $response->getCacheableMetadata()->getCacheMaxAge());
    $this->assertSame(
      ['orthodox_calendar:data', 'orthodox_calendar:month:2030:01'],
      $response->getCacheableMetadata()->getCacheTags()
    );
    $this->assertContains('url.path', $response->getCacheableMetadata()->getCacheContexts());
    $this->assertContains('url.query_args:current', $response->getCacheableMetadata()->getCacheContexts());
    $this->assertContains('languages:language_interface', $response->getCacheableMetadata()->getCacheContexts());

    // The full projection is too large to persist per ?current= value, so the
    // page-cache backends must refuse it. No downstream directives are claimed:
    // FinishResponseSubscriber rewrites Cache-Control for denied responses.
    $this->assertSame(ResponsePolicyInterface::DENY, $killSwitch->check($response, $request));
    $this->assertFalse($response->headers->hasCacheControlDirective('public'));
    $this->assertFalse($response->headers->hasCacheControlDirective('s-maxage'));
    $this->assertContains('url.query_args:fields', $response->getCacheableMetadata()->getCacheContexts());
  }

  /**
   * The endpoint must 404 rather than cache a payload for an unknown saint.
   */
  public function testProxyDaySaintsRejectsUnknownCurrentSaint(): void {
    $builder = $this->createMock(SaintPagePayloadBuilder::class);
    $builder->expects($this->once())
      ->method('buildSaintPageCollection')
      ->with('2030', '01', '15', 'not-a-saint')
      ->willReturn(NULL);

    $controller = new CalendarSaintDataController(
      $builder,
      $this->createMock(RendererInterface::class),
      new KillSwitch(),
      $this->createTime()
    );
    $request = Request::create('/api/orthodox-calendar/day/2030/01/15/saints', 'GET', [
      'current' => 'not-a-saint',
    ]);

    $this->expectException(NotFoundHttpException::class);
    $controller->proxyDaySaints($request, '2030', '01', '15');
  }

  /**
   * Verifies a permanent collection max-age never emits max-age=-1.
   */
  public function testProxyDaySaintsClampsPermanentMaxAgeForHttpCaches(): void {
    $builder = $this->createMock(SaintPagePayloadBuilder::class);
    $builder->expects($this->once())
      ->method('buildSaintPageLinksCollection')
      ->willReturn([
        'day' => [
          'year' => '2030',
          'month' => '01',
          'day' => '15',
          'url' => '/orthodox-calendar/2030/01/15',
        ],
        'currentSaintId' => '',
        'saints' => [],
        'cache' => [
          'tags' => ['orthodox_calendar:data'],
          'max-age' => Cache::PERMANENT,
        ],
      ]);

    $controller = new CalendarSaintDataController(
      $builder,
      $this->createMock(RendererInterface::class),
      new KillSwitch(),
      $this->createTime()
    );
    $request = Request::create('/api/orthodox-calendar/day/2030/01/15/saints', 'GET', [
      'fields' => 'links',
    ]);

    $response = $controller->proxyDaySaints($request, '2030', '01', '15');

    $this->assertSame(Cache::PERMANENT, $response->getCacheableMetadata()->getCacheMaxAge());
    $this->assertSame(0, $response->getMaxAge());
    $this->assertSame('0', $response->headers->getCacheControlDirective('s-maxage'));
  }

  /**
   * Verifies ?fields=links omits the html fragments and skips rendering.
   */
  public function testProxyDaySaintsLinksProjectionOmitsHtml(): void {
    $builder = $this->createMock(SaintPagePayloadBuilder::class);
    $builder->expects($this->once())
      ->method('buildSaintPageLinksCollection')
      ->with('2030', '01', '15', '')
      ->willReturn([
        'day' => [
          'year' => '2030',
          'month' => '01',
          'day' => '15',
          'url' => '/orthodox-calendar/2030/01/15',
        ],
        'currentSaintId' => '',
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
      ]);

    $renderer = $this->createMock(RendererInterface::class);
    $renderer->expects($this->never())
      ->method('renderInIsolation');

    $killSwitch = new KillSwitch();
    $controller = new CalendarSaintDataController($builder, $renderer, $killSwitch, $this->createTime());
    $request = Request::create('/api/orthodox-calendar/day/2030/01/15/saints', 'GET', [
      'fields' => 'links',
    ]);

    $response = $controller->proxyDaySaints($request, '2030', '01', '15');
    $payload = json_decode((string) $response->getContent(), TRUE, 512, \JSON_THROW_ON_ERROR);

    $this->assertSame('saint-1', $payload['data']['saints'][0]['id']);
    $this->assertSame('/orthodox-calendar/2030/01/15/saint/saint-1', $payload['data']['saints'][0]['url']);
    $this->assertArrayNotHasKey('html', $payload['data']['saints'][0]);
    $this->assertContains('url.query_args:fields', $response->getCacheableMetadata()->getCacheContexts());

    // The slim projection is small and hot, so it keeps every caching layer.
    $this->assertNull($killSwitch->check($response, $request));
    $this->assertTrue($response->headers->hasCacheControlDirective('public'));
    $this->assertSame(86400, $response->getMaxAge());
    $this->assertSame('86400', $response->headers->getCacheControlDirective('s-maxage'));
    // Drupal's internal page cache reads the expiry from this header, not from
    // the cache metadata max-age.
    $this->assertSame(self::REQUEST_TIME + 86400, (int) $response->getExpires()->format('U'));
  }

  /**
   * Creates a time service pinned to a fixed request time.
   */
  private function createTime(): TimeInterface {
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(self::REQUEST_TIME);

    return $time;
  }

}
