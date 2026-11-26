<?php

declare(strict_types=1);

namespace Drupal\Tests\orthodox_calendar\Unit\Plugin\Block;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\GeneratedUrl;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Routing\UrlGeneratorInterface;
use Drupal\orthodox_calendar\Plugin\Block\HomepageCalendarBlock;
use Drupal\orthodox_calendar\Service\CalendarApiService;
use Drupal\orthodox_calendar\Service\SaintPagePublicationPolicy;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests HomepageCalendarBlock.
 */
#[CoversClass(HomepageCalendarBlock::class)]
#[Group('orthodox_calendar')]
final class HomepageCalendarBlockTest extends UnitTestCase {

  /**
   * Verifies the skeleton exposes the settings the browser needs.
   */
  public function testBuildExposesClientSettingsAndPermanentCaching(): void {
    $build = $this->buildBlock('en', TRUE)->build();

    $this->assertSame('orthodox_calendar_homepage', $build['#theme']);
    $this->assertSame('/en/orthodox-calendar', $build['#calendar_url']);
    $this->assertSame(
      [
        'api_base' => 'https://api.example.test',
        'lang' => 'en',
        'timezone' => 'Australia/Melbourne',
        'saint_links' => '1',
        'day_url_base' => '/en/orthodox-calendar',
        'icon_proxy_pattern' => '/api/orthodox-calendar/proxy/icon/OCSID/OCFID/png',
      ],
      $build['#js_settings'],
    );
    $this->assertSame(
      ['orthodox_calendar/homepage_today'],
      $build['#attached']['library'],
    );
    $this->assertSame(
      ['languages:language_interface'],
      $build['#cache']['contexts'],
    );
    $this->assertSame(
      [
        'config:orthodox_calendar.settings',
        'config:system.date',
      ],
      $build['#cache']['tags'],
    );
    $this->assertSame(Cache::PERMANENT, $build['#cache']['max-age']);
  }

  /**
   * Verifies saint links stay disabled when saint pages are not public.
   */
  public function testBuildDisablesSaintLinksWhenPagesAreNotPublic(): void {
    $build = $this->buildBlock('ru', FALSE)->build();

    $this->assertSame('0', $build['#js_settings']['saint_links']);
    $this->assertSame('ru', $build['#js_settings']['lang']);
  }

  /**
   * Verifies interface languages are normalized to API language codes.
   */
  public function testBuildNormalizesInterfaceLanguage(): void {
    $this->assertSame(
      'en',
      $this->buildBlock('EN ', TRUE)->build()['#js_settings']['lang'],
    );
    $this->assertSame(
      'cu',
      $this->buildBlock('cu', TRUE)->build()['#js_settings']['lang'],
    );
    $this->assertSame(
      'ru',
      $this->buildBlock('zz-bogus', TRUE)->build()['#js_settings']['lang'],
    );
  }

  /**
   * Verifies configuration fallbacks for the API URL and site timezone.
   */
  public function testBuildFallsBackToDefaultApiUrlAndTimezone(): void {
    $build = $this->buildBlock('ru', TRUE, '', '')->build();

    $this->assertSame(
      'https://api.ispovednik.org',
      $build['#js_settings']['api_base'],
    );
    $this->assertSame('UTC', $build['#js_settings']['timezone']);
  }

  /**
   * Verifies the block reuses the API service base URL, overrides included.
   */
  public function testBuildUsesApiServiceBaseUrl(): void {
    $build = $this->buildBlock('ru', TRUE, 'http://api.local.test:8080/')->build();

    $this->assertSame(
      'http://api.local.test:8080',
      $build['#js_settings']['api_base'],
    );
  }

  /**
   * Builds a block instance with stubbed dependencies.
   *
   * @param string $langcode
   *   Interface language ID.
   * @param bool $saintPagesPublic
   *   Whether saint pages are public and indexable.
   * @param string $apiUrl
   *   Calendar API URL resolved by the API service.
   * @param string $timezone
   *   Configured default site timezone.
   */
  private function buildBlock(
    string $langcode,
    bool $saintPagesPublic,
    string $apiUrl = 'https://api.example.test/',
    string $timezone = 'Australia/Melbourne',
  ): HomepageCalendarBlock {
    $language = $this->createMock(LanguageInterface::class);
    $language->method('getId')->willReturn($langcode);
    $languageManager = $this->createMock(LanguageManagerInterface::class);
    $languageManager->method('getCurrentLanguage')->willReturn($language);

    // The API service owns the base URL and language rules, including the
    // Behat state override, so the block only reuses its public methods.
    $calendarApi = $this->createMock(CalendarApiService::class);
    $calendarApi->method('getApiBaseUrl')
      ->willReturnCallback(static function () use ($apiUrl): string {
        $normalized = rtrim(trim($apiUrl), '/');

        return $normalized !== '' ? $normalized : 'https://api.ispovednik.org';
      });
    $calendarApi->method('normalizeRequestedLanguage')
      ->willReturnCallback(
        static fn (?string $lang): string => CalendarApiService::normalizeLanguage($lang),
      );

    $dateConfig = $this->createMock(ImmutableConfig::class);
    $dateConfig->method('get')
      ->with('timezone.default')
      ->willReturn($timezone);
    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('get')
      ->with('system.date')
      ->willReturn($dateConfig);

    $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
    $urlGenerator->method('generateFromRoute')
      ->willReturnCallback(
        static function (string $route, array $parameters = []): GeneratedUrl|string {
          if ($route === 'orthodox_calendar.icon_proxy') {
            $generated = new GeneratedUrl();
            return $generated->setGeneratedUrl(sprintf(
              'http://example.test:8088/api/orthodox-calendar/proxy/icon/%s/%s/%s',
              $parameters['source_id'],
              $parameters['file_id'],
              $parameters['extension'],
            ));
          }

          return 'http://example.test:8088/en/orthodox-calendar';
        },
      );

    $publicationPolicy = $this->createMock(SaintPagePublicationPolicy::class);
    $publicationPolicy->method('isPublicIndexable')
      ->willReturn($saintPagesPublic);

    return new HomepageCalendarBlock(
      [],
      'orthodox_calendar_homepage_block',
      ['provider' => 'orthodox_calendar'],
      $calendarApi,
      $languageManager,
      $configFactory,
      $urlGenerator,
      $publicationPolicy,
    );
  }

}
