<?php

declare(strict_types=1);

namespace Drupal\Tests\orthodox_calendar\Unit\Controller;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\orthodox_calendar\Controller\CalendarProxyController;
use Drupal\orthodox_calendar\Service\CalendarApiService;
use Drupal\Tests\UnitTestCase;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\PumpStream;
use GuzzleHttp\Psr7\Response as PsrResponse;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the size limit of the icon proxy.
 */
#[CoversClass(CalendarProxyController::class)]
#[Group('orthodox_calendar')]
final class CalendarProxyControllerTest extends UnitTestCase {

  /**
   * The proxy's icon size limit.
   */
  private const LIMIT = 8 * 1024 * 1024;

  /**
   * Request options passed to the HTTP client.
   *
   * @var array<string, mixed>
   */
  private array $requestOptions = [];

  /**
   * The icon is requested as a stream so the limit applies during transfer.
   */
  public function testSmallIconIsStreamedAndReturned(): void {
    $response = $this->createController(new PsrResponse(200, ['Content-Type' => 'image/png'], Utils::streamFor('PNGDATA')))
      ->proxyIcon('782', 'icon', 'png');

    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame('PNGDATA', $response->getContent());
    $this->assertSame('image/png', $response->headers->get('Content-Type'));
    $this->assertTrue($this->requestOptions['stream'] ?? FALSE);
    $this->assertFalse($this->requestOptions['allow_redirects'] ?? TRUE);
  }

  /**
   * A declared Content-Length over the limit is rejected before any read.
   */
  public function testOversizedContentLengthIsRejectedWithoutReading(): void {
    $closed = FALSE;
    $body = FnStream::decorate(Utils::streamFor(''), [
      'read' => function (): string {
        $this->fail('The body must not be read when Content-Length is over the limit.');
      },
      'eof' => static fn (): bool => FALSE,
      'close' => static function () use (&$closed): void {
        $closed = TRUE;
      },
    ]);

    $response = $this->createController(new PsrResponse(200, [
      'Content-Type' => 'image/jpeg',
      'Content-Length' => (string) (self::LIMIT + 1),
    ], $body))->proxyIcon('782', 'icon', 'jpg');

    $this->assertSame(502, $response->getStatusCode());
    $this->assertTrue($closed);
  }

  /**
   * A body without Content-Length stops being read just past the limit.
   */
  public function testUnboundedBodyStopsAtTheLimit(): void {
    $produced = 0;
    $body = new PumpStream(static function (int $length) use (&$produced): string {
      $produced += $length;
      return str_repeat('x', $length);
    });

    $response = $this->createController(new PsrResponse(200, ['Content-Type' => 'image/webp'], $body))
      ->proxyIcon('782', 'icon', 'webp');

    $this->assertSame(502, $response->getStatusCode());
    $this->assertLessThanOrEqual(self::LIMIT + 8192, $produced);
  }

  /**
   * A body of exactly the limit is still accepted.
   */
  public function testBodyAtTheLimitIsAccepted(): void {
    $response = $this->createController(new PsrResponse(200, ['Content-Type' => 'image/gif'], Utils::streamFor(str_repeat('g', self::LIMIT))))
      ->proxyIcon('782', 'icon', 'gif');

    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame(self::LIMIT, strlen((string) $response->getContent()));
  }

  /**
   * Builds the controller with a client returning the given response.
   */
  private function createController(PsrResponse $apiResponse): CalendarProxyController {
    $client = $this->createMock(ClientInterface::class);
    $client->method('request')
      ->willReturnCallback(function (string $method, string $uri, array $options) use ($apiResponse): PsrResponse {
        $this->assertSame('GET', $method);
        $this->assertSame('https://api.example.org/images/icons/782/' . basename($uri), $uri);
        $this->requestOptions = $options;
        return $apiResponse;
      });

    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')->with('api_url')->willReturn('https://api.example.org');
    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('get')->with('orthodox_calendar.settings')->willReturn($config);

    return new CalendarProxyController(
      $this->createMock(CalendarApiService::class),
      $client,
      $configFactory,
    );
  }

}
