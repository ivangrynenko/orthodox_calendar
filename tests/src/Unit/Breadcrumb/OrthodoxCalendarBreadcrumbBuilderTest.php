<?php

declare(strict_types=1);

namespace Drupal\Tests\orthodox_calendar\Unit\Breadcrumb;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Render\MarkupInterface;
use Drupal\Core\Cache\Context\CacheContextsManager;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\orthodox_calendar\Breadcrumb\OrthodoxCalendarBreadcrumbBuilder;
use Drupal\orthodox_calendar\Service\CalendarApiService;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests OrthodoxCalendarBreadcrumbBuilder.
 */
#[CoversClass(OrthodoxCalendarBreadcrumbBuilder::class)]
#[Group('orthodox_calendar')]
final class OrthodoxCalendarBreadcrumbBuilderTest extends UnitTestCase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // Breadcrumb::addCacheContexts() routes through Cache::mergeContexts(),
    // which validates the tokens against the cache_contexts_manager service.
    $cacheContextsManager = $this->createMock(CacheContextsManager::class);
    $cacheContextsManager->method('assertValidTokens')->willReturn(TRUE);

    $container = new ContainerBuilder();
    $container->set('cache_contexts_manager', $cacheContextsManager);
    \Drupal::setContainer($container);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    \Drupal::unsetContainer();

    parent::tearDown();
  }

  /**
   * Verifies the custom builder handles calendar day routes.
   */
  public function testAppliesToDayRoute(): void {
    $builder = $this->createBuilder();
    $routeMatch = $this->createMock(RouteMatchInterface::class);
    $routeMatch->method('getRouteName')->willReturn('orthodox_calendar.day');

    $this->assertTrue($builder->applies($routeMatch));
  }

  /**
   * Verifies Russian day pages expose the complete calendar trail.
   */
  public function testBuildsRussianDayBreadcrumb(): void {
    $builder = $this->createBuilder('ru');
    $routeMatch = $this->createMock(RouteMatchInterface::class);
    $routeMatch->method('getRouteName')->willReturn('orthodox_calendar.day');
    $routeMatch->method('getParameter')->willReturnMap([
      ['year', '2026'],
      ['month', '07'],
      ['day', '27'],
    ]);

    $links = $builder->build($routeMatch)->getLinks();

    $this->assertSame([
      'Главная',
      'Православный календарь',
      '27 июля 2026',
    ], array_map(
      static fn ($link): string => self::getRenderedLinkText($link->getText()),
      $links,
    ));
    $this->assertSame('<front>', $links[0]->getUrl()->getRouteName());
    $this->assertSame('orthodox_calendar.today', $links[1]->getUrl()->getRouteName());
    $this->assertSame('<none>', $links[2]->getUrl()->getRouteName());
  }

  /**
   * Creates the breadcrumb builder under test.
   */
  private function createBuilder(string $langcode = 'ru'): OrthodoxCalendarBreadcrumbBuilder {
    $language = $this->createMock(LanguageInterface::class);
    $language->method('getId')->willReturn($langcode);

    $languageManager = $this->createMock(LanguageManagerInterface::class);
    $languageManager->method('getCurrentLanguage')->willReturn($language);

    return new OrthodoxCalendarBreadcrumbBuilder(
      $languageManager,
      $this->createMock(CalendarApiService::class),
      $this->createMock(TimeInterface::class),
    );
  }

  /**
   * Normalizes link text for assertions.
   *
   * @param array|\Drupal\Component\Render\MarkupInterface|string $text
   *   Link text.
   */
  private static function getRenderedLinkText(array|MarkupInterface|string $text): string {
    if ($text instanceof MarkupInterface) {
      return (string) $text;
    }

    return is_string($text) ? $text : '';
  }

}
