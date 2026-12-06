<?php

declare(strict_types=1);

namespace Drupal\Tests\orthodox_calendar\Kernel;

use Drupal\Core\Block\BlockPluginInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Routing\RouteObjectInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\orthodox_calendar\Service\CalendarApiService;
use Drupal\orthodox_calendar\Service\IconRenderResolver;
use Drupal\orthodox_calendar\Service\IconSyncManager;
use Drupal\orthodox_calendar\Service\SaintIconSidebarBuilder;
use Drupal\orthodox_calendar\Service\SaintPagePayloadBuilder;
use Drupal\orthodox_calendar_linked_readings\Service\LinkedReadingRepository;
use Drupal\simple_sitemap\Entity\SimpleSitemapInterface;
use Drupal\simple_sitemap\Entity\SimpleSitemapTypeInterface;
use Drupal\simple_sitemap\Plugin\simple_sitemap\SitemapGenerator\SitemapGeneratorInterface;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Route;

/**
 * Exercises calendar hook implementations through Drupal's dispatch APIs.
 */
#[CoversNothing]
#[Group('orthodox_calendar')]
#[RunTestsInSeparateProcesses]
final class CalendarHookDispatchTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   *
   * @var string[]
   */
  protected static $modules = [
    'system',
    'user',
    'block',
    'image',
    'file',
    'field',
    'node',
    'search_api',
    'search_api_algolia',
    'simple_sitemap',
    'orthodox_calendar',
    'orthodox_calendar_algolia',
    'orthodox_calendar_linked_readings',
    'orthodox_calendar_simple_sitemap',
    'orthodox_calendar_test_oop',
    'orthodox_calendar_test_procedural',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installConfig(['system', 'user', 'orthodox_calendar']);
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * Checks template discovery and a render using the active theme registry.
   */
  public function testThemeRegistry(): void {
    $this->container->get('theme_installer')->install(['stark']);
    $this->config('system.theme')->set('default', 'stark')->save();
    $registry = $this->container->get('theme.registry')->get();

    $mainHooks = [
      'day',
      'easter',
      'types_of_lent',
      'fasting_calendar',
      'today_redirect',
      'homepage',
      'saint',
      'saint_icon_sidebar',
      'liturgical_text',
    ];
    foreach ($mainHooks as $hook) {
      $definition = $registry['orthodox_calendar_' . $hook];
      $this->assertSame('orthodox-calendar-' . str_replace('_', '-', $hook), $definition['template']);
      $this->assertStringEndsWith('/orthodox_calendar/templates', $definition['path']);
    }
    foreach (['linked_readings', 'saint_linked_readings'] as $hook) {
      $definition = $registry['orthodox_calendar_' . $hook];
      $this->assertSame('orthodox-calendar-' . str_replace('_', '-', $hook), $definition['template']);
      $this->assertStringEndsWith('/orthodox_calendar_linked_readings/templates', $definition['path']);
    }
    $dayVariables = $registry['orthodox_calendar_day']['variables'];
    $this->assertSame([], $dayVariables['banner_saint_items']);
    $this->assertArrayHasKey('pentecost_week_banner_title', $dayVariables);
    $this->assertNull($dayVariables['pentecost_week_banner_title']);
    $this->assertSame([], $dayVariables['feast_icon_items']);
    $this->assertSame([], $dayVariables['calendar_block']);

    $build = [
      '#theme' => 'orthodox_calendar_saint_icon_sidebar',
      '#items' => [['icon_url' => '/icon.jpg']],
    ];
    $html = (string) $this->container->get('renderer')->renderInIsolation($build);
    $this->assertStringContainsString('data-gallery="saint-sidebar"', $html);
    $this->assertStringContainsString('src="/icon.jpg"', $html);
  }

  /**
   * Checks route-dependent block visibility and HTML classes.
   */
  public function testDisplayHooks(): void {
    $month = $this->createStub(BlockPluginInterface::class);
    $month->method('getPluginId')->willReturn('orthodox_calendar_block');
    $title = $this->createStub(BlockPluginInterface::class);
    $title->method('getPluginId')->willReturn('page_title_block');
    $handler = $this->container->get('module_handler');

    $this->config('orthodox_calendar.settings')->set('day_page_embed_month_block', TRUE)->save();
    $routes = [
      'orthodox_calendar.day' => [],
      'orthodox_calendar.saint' => ['orthodox-calendar-saint-icon-sidebar-page'],
      'orthodox_calendar.saint_liturgical_text' => ['orthodox-calendar-liturgical-text-page'],
      'system.404' => [],
    ];
    foreach ($routes as $route => $classes) {
      $this->setRoute($route);
      $build = [];
      $handler->alter('block_view', $build, $month);
      $this->assertSame(['block-orthodox-calendar-block'], $build['#attributes']['class']);
      $this->assertSame(['config:orthodox_calendar.settings'], $build['#cache']['tags']);
      $this->assertSame($route !== 'orthodox_calendar.day', $build['#access'] ?? TRUE);

      $build = [];
      $handler->alter('block_view', $build, $title);
      $this->assertSame($route === 'system.404', $build['#access'] ?? TRUE);

      $variables = ['attributes' => ['class' => []]];
      $handler->invokeAllWith('preprocess_html', static function (callable $implementation, string $module) use (&$variables): void {
        if ($module === 'orthodox_calendar') {
          $implementation($variables);
        }
      });
      $this->assertSame($classes, $variables['attributes']['class']);
    }

    $this->setRoute('orthodox_calendar.day');
    $this->config('orthodox_calendar.settings')->set('day_page_embed_month_block', FALSE)->save();
    $build = [];
    $handler->alter('block_view', $build, $month);
    $this->assertArrayNotHasKey('#access', $build);
  }

  /**
   * Checks locale's translation project alter with locale enabled on demand.
   */
  public function testTranslationProjectAlter(): void {
    $this->assertFalse($this->container->get('module_handler')->moduleExists('locale'));
    $this->enableModules(['language', 'locale']);
    $handler = $this->container->get('module_handler');
    $projects = [];
    $handler->alter('locale_translation_projects', $projects);
    $this->assertSame([], $projects);

    $projects = ['orthodox_calendar' => ['info' => []]];
    $handler->alter('locale_translation_projects', $projects);
    $pattern = $projects['orthodox_calendar']['info']['interface translation server pattern'];
    $this->assertSame(
      $this->container->get('extension.list.module')->getPath('orthodox_calendar') . '/translations/%project.%language.po',
      $pattern,
    );
    $this->assertFileExists(strtr($pattern, ['%project' => 'orthodox_calendar', '%language' => 'ru']));
  }

  /**
   * Checks the main cron callback and discovery of the submodule callbacks.
   */
  public function testCronDispatch(): void {
    $this->installSchema('orthodox_calendar', ['orthodox_calendar_icon_activity']);
    $api = $this->createMock(CalendarApiService::class);
    $api->expects($this->once())->method('getFreshDayData')->willReturn(NULL);
    $this->container->set('orthodox_calendar.api', $api);
    $state = $this->container->get('state');
    $state->set(IconSyncManager::STATE_NEXT_CRON_DATE, '9999-12-31');

    $called = [];
    $this->container->get('module_handler')->invokeAllWith('cron', static function (callable $implementation, string $module) use (&$called): void {
      if (str_starts_with($module, 'orthodox_calendar')) {
        $called[] = $module;
        $implementation();
      }
    });
    $this->assertSame([
      'orthodox_calendar',
      'orthodox_calendar_algolia',
      'orthodox_calendar_simple_sitemap',
    ], $called);
    $this->assertSame(1, $state->get(IconSyncManager::STATE_CRON_FAILURE_COUNT));
  }

  /**
   * Checks built-in and third-party alters, including the recorded order.
   */
  public function testCalendarAlters(): void {
    $repository = $this->createMock(LinkedReadingRepository::class);
    $repository->expects($this->exactly(2))->method('findByCalendarIds')->with(['1512'])
      ->willReturn([
        'groups' => [['calendarId' => '1512', 'items' => [['id' => 'reading-1']]]],
        'cacheability' => (new CacheableMetadata())->setCacheTags(['node:1'])->setCacheMaxAge(600),
      ]);
    $this->container->set('orthodox_calendar_linked_readings.repository', $repository);
    $handler = $this->container->get('module_handler');

    $order = [];
    $handler->invokeAllWith('orthodox_calendar_page_build_alter', static function (callable $implementation, string $module) use (&$order): void {
      $order[] = $module;
    });
    $this->assertSame([
      'orthodox_calendar_algolia',
      'orthodox_calendar_linked_readings',
      'orthodox_calendar_test_oop',
      'orthodox_calendar_test_procedural',
    ], $order);

    $build = ['#cache' => ['tags' => ['orthodox_calendar:data']]];
    $page = [
      'page' => 'day',
      'year' => '2030',
      'month' => '01',
      'day' => '15',
      'day_data' => ['saints' => [['id' => '1512']]],
    ];
    $handler->alter('orthodox_calendar_page_build', $build, $page);
    $this->assertSame([['oop', 'day'], ['procedural', 'day']], $build['#hook_test_calls']);
    $this->assertSame('reading-1', $build['#additional_sections']['linked_readings']['#groups'][0]['items'][0]['id']);
    $this->assertSame(['orthodox_calendar:data', 'node:1'], $build['#cache']['tags']);
    $this->assertSame(600, $build['#cache']['max-age']);
    $this->assertSame(1, count(array_keys(array_column($build['#attached']['html_head'], 1), 'canonical_url', TRUE)));

    $context = ['saint_items_by_id' => ['1512' => []], 'cache' => ['tags' => ['orthodox_calendar:data']]];
    $handler->alter('orthodox_calendar_saint_page_context', $context);
    $this->assertSame('reading-1', $context['saint_sections']['1512']['linked_readings']['#items'][0]['id']);
    $this->assertSame(['orthodox_calendar:data', 'node:1', 'hook_test:oop', 'hook_test:procedural'], $context['cache']['tags']);
    $this->assertSame(600, $context['cache']['max-age']);
  }

  /**
   * Checks which saint projections invoke the context alter.
   */
  public function testSaintProjectionAlters(): void {
    $api = $this->createStub(CalendarApiService::class);
    $api->method('getDayData')->willReturn([
      'saints' => [['id' => '1512', 'name' => 'Example saint', 'typeId' => 19]],
    ]);
    $api->method('getHymnographyByIds')->willReturn([
      '1512' => ['hagiography' => ['short' => ['texts' => ['Example life']]]],
    ]);
    $api->method('cacheTag')->willReturn('orthodox_calendar:data');
    $this->container->set('orthodox_calendar.api', $api);
    $this->container->set('orthodox_calendar.icon_render_resolver', $this->createStub(IconRenderResolver::class));

    $repository = $this->createMock(LinkedReadingRepository::class);
    $repository->expects($this->exactly(2))->method('findByCalendarIds')->with(['1512'])
      ->willReturn([
        'groups' => [['calendarId' => '1512', 'items' => [['id' => 'reading-1']]]],
        'cacheability' => (new CacheableMetadata())->setCacheTags(['node:1']),
      ]);
    $this->container->set('orthodox_calendar_linked_readings.repository', $repository);

    $builder = $this->container->get('orthodox_calendar.saint_page_payload_builder');
    $page = $builder->buildSaintPage('2030', '01', '15', '1512');
    $this->assertArrayHasKey('linked_readings', $page['additional_sections']);
    $collection = $builder->buildSaintPageCollection('2030', '01', '15', '1512');
    $this->assertContains('node:1', $collection['cache']['tags']);

    $sidebar = $builder->buildSaintSidebarPayload('2030', '01', '15', '1512');
    $this->assertSame([], $sidebar['additional_sections']);
    $links = $builder->buildSaintPageLinksCollection('2030', '01', '15', '1512');
    $this->assertNotContains('node:1', $links['cache']['tags']);
  }

  /**
   * Checks that only the default Simple Sitemap generator receives links.
   */
  public function testSitemapAlter(): void {
    $api = $this->createStub(CalendarApiService::class);
    $api->method('getMonthData')->willReturn(NULL);
    $this->container->set('orthodox_calendar.api', $api);
    $handler = $this->container->get('module_handler');
    $original = [['url' => 'https://example.test/']];
    foreach (['index', 'default'] as $pluginId) {
      $generator = $this->createStub(SitemapGeneratorInterface::class);
      $generator->method('getPluginId')->willReturn($pluginId);
      $type = $this->createStub(SimpleSitemapTypeInterface::class);
      $type->method('getSitemapGenerator')->willReturn($generator);
      $sitemap = $this->createStub(SimpleSitemapInterface::class);
      $sitemap->method('getType')->willReturn($type);

      $links = $original;
      $handler->alter('simple_sitemap_arbitrary_links', $links, $sitemap);
      if ($pluginId === 'default') {
        $this->assertSame($original[0], $links[0]);
        $this->assertGreaterThan(1, count($links));
        $urls = array_column($links, 'url');
        $this->assertSame($urls, array_values(array_unique($urls)));
        $this->assertStringContainsString('/orthodox-calendar/', $urls[1]);
      }
      else {
        $this->assertSame($original, $links);
      }
    }
  }

  /**
   * Checks the sidebar service and its deprecated public function agree.
   */
  public function testSidebar(): void {
    $this->container->get('module_handler')->load('orthodox_calendar');
    $service = $this->container->get(SaintIconSidebarBuilder::class);
    $this->setRoute('orthodox_calendar.day');
    $this->assertNull($service->build());
    $this->setRoute('orthodox_calendar.saint', [
      'year' => '2030',
      'month' => '01',
      'day' => '15',
      'saint_id' => '1512',
    ]);
    $items = [['icon_url' => '/icon.jpg']];
    $saint = ['name' => 'Example saint'];
    $builder = $this->createMock(SaintPagePayloadBuilder::class);
    $builder->expects($this->exactly(2))->method('buildSaintSidebarPayload')
      ->with('2030', '01', '15', '1512')
      ->willReturn(['icon_gallery_items' => $items, 'saint' => $saint]);
    $this->container->set('orthodox_calendar.saint_page_payload_builder', $builder);

    $this->expectUserDeprecationMessageMatches('/^orthodox_calendar_build_saint_icon_sidebar\(\) is deprecated in orthodox_calendar:1\.1\.0/');
    $build = orthodox_calendar_build_saint_icon_sidebar();
    $build['#label'] = (string) $build['#label'];
    $serviceBuild = $service->build();
    $serviceBuild['#label'] = (string) $serviceBuild['#label'];
    $this->assertSame($build, $serviceBuild);
    $this->assertSame([
      '#theme' => 'orthodox_calendar_saint_icon_sidebar',
      '#items' => $items,
      '#saint' => $saint,
      '#gallery_id' => 'saint-sidebar',
      '#label' => 'Saint’s icon gallery',
      '#cache' => ['tags' => ['orthodox_calendar:icons'], 'max-age' => 86400],
    ], $build);
  }

  /**
   * Checks that liturgical-text galleries retain their payload cacheability.
   */
  public function testLiturgicalSidebar(): void {
    $this->setRoute('orthodox_calendar.saint_liturgical_text', [
      'year' => '2030',
      'month' => '01',
      'day' => '15',
      'saint_id' => '1512',
      'text_type' => 'akathist',
      'text_number' => '1',
    ]);
    $api = $this->createStub(CalendarApiService::class);
    $api->method('getDayData')->willReturn([
      'saints' => [['id' => '1512', 'name' => 'Example saint']],
    ]);
    $api->method('getAkathistsByIds')->willReturn([
      '1512' => [
        'akathists' => [
          [
            'number' => 1,
            'title' => 'Example text',
            'sections' => [['html' => '<p>Example prayer</p>']],
          ],
        ],
      ],
    ]);
    $api->method('cacheTag')->willReturn('orthodox_calendar:data');
    $api->method('getDayCacheMaxAge')->willReturn(123);
    $this->container->set('orthodox_calendar.api', $api);
    $iconResolver = $this->createStub(IconRenderResolver::class);
    $iconResolver->method('resolveStyledImageUrls')->willReturn([
      ['icon_url' => '/icon.jpg', 'viewer_url' => '/large.jpg'],
    ]);
    $this->container->set('orthodox_calendar.icon_render_resolver', $iconResolver);

    $build = $this->container->get(SaintIconSidebarBuilder::class)->build();
    $this->assertNotNull($build);
    $this->assertSame('saint-liturgical-text-sidebar', $build['#gallery_id']);
    $this->assertSame('/icon.jpg', $build['#items'][0]['icon_url']);
    $this->assertSame(123, $build['#cache']['max-age']);
    $this->assertContains('orthodox_calendar:data', $build['#cache']['tags']);
  }

  /**
   * Sets the routed request used by Drupal's current-route service.
   *
   * @param string $routeName
   *   The current route name.
   * @param array<string, string> $parameters
   *   Route parameters for the request.
   */
  private function setRoute(string $routeName, array $parameters = []): void {
    $request = Request::create('/');
    $request->attributes->add($parameters + [
      RouteObjectInterface::ROUTE_NAME => $routeName,
      RouteObjectInterface::ROUTE_OBJECT => new Route('/' . implode('/', array_map(
        static fn (string $key): string => '{' . $key . '}',
        array_keys($parameters),
      ))),
    ]);
    $stack = $this->container->get('request_stack');
    $request->setSession($stack->pop()->getSession());
    $stack->push($request);
  }

}
