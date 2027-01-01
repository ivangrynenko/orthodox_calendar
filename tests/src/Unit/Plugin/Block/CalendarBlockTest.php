<?php

declare(strict_types=1);

namespace Drupal\Tests\orthodox_calendar\Unit\Plugin\Block;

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
    $configFactory->method('get')
      ->with('orthodox_calendar.settings')
      ->willReturn($config);

    $language = $this->createMock(LanguageInterface::class);
    $language->method('getId')->willReturn('ru');
    $languageManager = $this->createMock(LanguageManagerInterface::class);
    $languageManager->method('getCurrentLanguage')->willReturn($language);

    $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
    $urlGenerator->method('generate')
      ->willReturnCallback(static function (string $route, array $parameters = []): string {
        $origin = 'http://example.test:8088';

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

    $block = new CalendarBlock(
      [],
      'orthodox_calendar_block',
      ['provider' => 'orthodox_calendar'],
      $calendarApi,
      $configFactory,
      $urlGenerator,
      $languageManager,
    );
    $build = $block->build();
    $settings = $build['#attached']['drupalSettings']['orthodoxCalendar'];

    $this->assertArrayNotHasKey('max-age', $build['#cache']);
    $this->assertNotContains('config:system.date', $build['#cache']['tags']);
    $this->assertContains('orthodox_calendar:data', $build['#cache']['tags']);

    $this->assertSame(
      '/ru/api/orthodox-calendar/proxy/month',
      $settings['proxy_url'],
    );
    $this->assertSame(
      '/ru/orthodox-calendar/__YEAR__/__MONTH__/__DAY__',
      $settings['day_url_template'],
    );
    $this->assertArrayNotHasKey('today_date', $settings);
    $this->assertArrayNotHasKey('today_url', $settings);
    $this->assertSame([
      'fasting' => '/ru/orthodox-calendar/calendar-postov',
      'easter' => '/ru/orthodox-calendar/great-lent',
      'lent_types' => '/ru/orthodox-calendar/fasting-types',
    ], $settings['related_urls']);
  }

}
