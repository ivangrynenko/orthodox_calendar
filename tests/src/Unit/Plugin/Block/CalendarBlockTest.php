<?php

declare(strict_types=1);

namespace Drupal\Tests\orthodox_calendar\Unit\Plugin\Block;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Routing\UrlGeneratorInterface;
use Drupal\orthodox_calendar\Plugin\Block\CalendarBlock;
use Drupal\orthodox_calendar\Service\CalendarApiService;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests CalendarBlock.
 */
#[CoversClass(CalendarBlock::class)]
#[Group('orthodox_calendar')]
final class CalendarBlockTest extends UnitTestCase {

  /**
   * Verifies browser-facing routes do not retain a configured host or port.
   */
  public function testBuildUsesRootRelativeSameOriginRoutes(): void {
    $calendarApi = $this->createMock(CalendarApiService::class);
    $calendarApi->method('getApiBaseUrl')
      ->willReturn('https://api.ispovednik.org');
    $calendarApi->method('normalizeRequestedLanguage')
      ->with('ru')
      ->willReturn('ru');
    $calendarApi->method('cacheTag')
      ->willReturn('orthodox_calendar:data');

    $config = $this->createMock(ImmutableConfig::class);
    $config->method('getCacheTags')->willReturn([]);
    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $dateConfig = $this->createMock(ImmutableConfig::class);
    $dateConfig->method('get')
      ->with('timezone.default')
      ->willReturn('Australia/Melbourne');
    $configFactory->method('get')
      ->willReturnMap([
        ['orthodox_calendar.settings', $config],
        ['system.date', $dateConfig],
      ]);

    $language = $this->createMock(LanguageInterface::class);
    $language->method('getId')->willReturn('ru');
    $languageManager = $this->createMock(LanguageManagerInterface::class);
    $languageManager->method('getCurrentLanguage')->willReturn($language);

    $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
    $urlGenerator->method('generate')
      ->willReturnCallback(static function (string $route, array $parameters = []): string {
        $origin = 'http://orthodox-iyerey.docker.amazee.io:8088';

        return match ($route) {
          'orthodox_calendar.proxy' => $origin . '/ru/api/orthodox-calendar/proxy/month/2000/1',
          'orthodox_calendar.day' => $origin . sprintf(
            '/ru/orthodox-calendar/%s/%s/%s',
            $parameters['year'],
            $parameters['month'],
            $parameters['day'],
          ),
          'orthodox_calendar.fasting_calendar' => $origin . '/ru/orthodox-calendar/calendar-postov',
          'orthodox_calendar.great_lent' => $origin . '/ru/orthodox-calendar/great-lent',
          'orthodox_calendar.types_of_lent' => $origin . '/ru/orthodox-calendar/fasting-types',
          default => '',
        };
      });
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')
      ->willReturn((new \DateTimeImmutable(
        '2026-07-27 10:00:00',
        new \DateTimeZone('Australia/Melbourne'),
      ))->getTimestamp());

    $block = new CalendarBlock(
      [],
      'orthodox_calendar_block',
      ['provider' => 'orthodox_calendar'],
      $calendarApi,
      $configFactory,
      $urlGenerator,
      $languageManager,
      $time,
    );
    $build = $block->build();
    $settings = $build['#attached']['drupalSettings']['orthodoxCalendar'];

    // The page carrying today's date must expire at the next site midnight,
    // 14 hours after 10:00 Melbourne time. The calendar data tag lets
    // CalendarExpiresHeaderSubscriber turn this into an Expires header.
    $this->assertSame(14 * 3600, $build['#cache']['max-age']);
    $this->assertContains('orthodox_calendar:data', $build['#cache']['tags']);

    $this->assertSame(
      '/ru/api/orthodox-calendar/proxy/month',
      $settings['proxy_url'],
    );
    $this->assertSame(
      '/ru/orthodox-calendar/__YEAR__/__MONTH__/__DAY__',
      $settings['day_url_template'],
    );
    $this->assertSame('2026-07-27', $settings['today_date']);
    $this->assertSame(
      '/ru/orthodox-calendar/2026/07/27',
      $settings['today_url'],
    );
    $this->assertSame([
      'fasting' => '/ru/orthodox-calendar/calendar-postov',
      'easter' => '/ru/orthodox-calendar/great-lent',
      'lent_types' => '/ru/orthodox-calendar/fasting-types',
    ], $settings['related_urls']);
  }

}
