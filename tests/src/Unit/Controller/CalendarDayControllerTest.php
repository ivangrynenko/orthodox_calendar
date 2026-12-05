<?php

declare(strict_types=1);

namespace Drupal\Tests\orthodox_calendar\Unit\Controller;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Block\BlockManagerInterface;
use Drupal\Core\Block\BlockPluginInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Routing\UrlGeneratorInterface;
use Drupal\orthodox_calendar\Controller\CalendarDayController;
use Drupal\orthodox_calendar\Service\CalendarApiService;
use Drupal\orthodox_calendar\Service\IconRenderResolver;
use Drupal\orthodox_calendar\Service\IconSourceType;
use Drupal\orthodox_calendar\Service\SaintPagePublicationPolicy;
use Drupal\orthodox_calendar\Service\SaintPageUrlBuilder;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Tests CalendarDayController.
 */
#[CoversClass(CalendarDayController::class)]
#[Group('orthodox_calendar')]
final class CalendarDayControllerTest extends UnitTestCase {

  /**
   * Verifies the browser redirect uses the server's site-timezone date.
   */
  public function testTodayRedirectUsesServerGeneratedTarget(): void {
    $controller = $this->createController(
      $this->createMock(CalendarApiService::class),
      $this->createMock(SaintPagePublicationPolicy::class),
    );
    \Drupal::setContainer($this->createControllerContainer());

    $build = $controller->todayRedirectPage();
    $today = new \DateTimeImmutable('now', new \DateTimeZone('Australia/Melbourne'));
    $expected = sprintf(
      '/orthodox-calendar/%s/%s/%s',
      $today->format('Y'),
      $today->format('m'),
      $today->format('d'),
    );

    $this->assertSame(
      $expected,
      $build['#attached']['drupalSettings']['orthodoxCalendarToday']['targetUrl'],
    );
    $this->assertSame($expected, $build['#noscript_today_url']);
  }

  /**
   * Verifies day pages build from cached API-shaped data.
   */
  public function testViewBuildsDayPage(): void {
    $calendarApi = $this->createMock(CalendarApiService::class);
    $calendarApi->method('getDayData')
      ->with('2026', '03', '15')
      ->willReturn([
        'dayOfWeek' => 'Воскресенье',
        'fasting' => [
          'description' => 'Поста нет',
        ],
        'events' => [
          ['name' => 'Неделя 2-я Великого поста'],
        ],
        'saints' => [
          [
            'id' => 'saint-1',
            'name' => 'Святитель Григорий Палама',
            'typeId' => 18,
          ],
        ],
      ]);
    $calendarApi->method('cacheTag')
      ->willReturn('orthodox_calendar:data');
    $calendarApi->method('getDayCacheMaxAge')
      ->with(1000)
      ->willReturn(900);

    $publicationPolicy = $this->createMock(SaintPagePublicationPolicy::class);
    $publicationPolicy->method('isPublicIndexable')
      ->willReturn(FALSE);

    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(1000);
    $controller = new CalendarDayController(
      $calendarApi,
      $publicationPolicy,
      $this->createMock(SaintPageUrlBuilder::class),
      $this->createMock(IconRenderResolver::class),
      time: $time,
    );

    \Drupal::setContainer($this->createControllerContainer());
    $build = $controller->view('2026', '03', '15');

    $this->assertSame('orthodox_calendar_day', $build['#theme']);
    $this->assertSame('2026', $build['#year']);
    $this->assertSame('03', $build['#month']);
    $this->assertSame('15', $build['#day']);
    $this->assertSame('/orthodox-calendar/2026/03/14', $build['#yesterday']['url']);
    $this->assertSame('/orthodox-calendar/2026/03/16', $build['#tomorrow']['url']);
    $this->assertContains('orthodox_calendar:data', $build['#cache']['tags']);
    $this->assertSame(900, $build['#cache']['max-age']);
  }

  /**
   * Verifies day navigation does not link outside supported API years.
   */
  public function testViewBoundsDayNavigationToSupportedYears(): void {
    $calendarApi = $this->createMock(CalendarApiService::class);
    $calendarApi->method('getDayData')
      ->willReturn([
        'dayOfWeek' => 'Понедельник',
        'fasting' => [],
        'events' => [],
        'saints' => [],
      ]);
    $calendarApi->method('cacheTag')
      ->willReturn('orthodox_calendar:data');
    $calendarApi->method('getDayCacheMaxAge')
      ->willReturn(900);

    $publicationPolicy = $this->createMock(SaintPagePublicationPolicy::class);
    $publicationPolicy->method('isPublicIndexable')
      ->willReturn(FALSE);

    $controller = $this->createController($calendarApi, $publicationPolicy);
    \Drupal::setContainer($this->createControllerContainer());

    $minimumBuild = $controller->view('1900', '01', '01');
    $maximumBuild = $controller->view('2200', '12', '31');

    $this->assertNull($minimumBuild['#yesterday']);
    $this->assertSame('/orthodox-calendar/1900/01/02', $minimumBuild['#tomorrow']['url']);
    $this->assertSame('/orthodox-calendar/2200/12/30', $maximumBuild['#yesterday']['url']);
    $this->assertNull($maximumBuild['#tomorrow']);
  }

  /**
   * Verifies the landing page lets other modules alter its build.
   */
  public function testTodayRedirectInvokesPageBuildAlter(): void {
    $captured = [];
    $controller = new CalendarDayController(
      $this->createMock(CalendarApiService::class),
      $this->createMock(SaintPagePublicationPolicy::class),
      $this->createMock(SaintPageUrlBuilder::class),
      $this->createMock(IconRenderResolver::class),
      module_handler: $this->createAlterCapturingModuleHandler($captured),
    );
    \Drupal::setContainer($this->createControllerContainer());

    $controller->todayRedirectPage();

    $this->assertSame('orthodox_calendar_page_build', $captured['type']);
    $this->assertSame(['page' => 'landing'], $captured['context']);
  }

  /**
   * Verifies day pages pass the day payload to the page build alter hook.
   */
  public function testViewInvokesPageBuildAlterWithDayContext(): void {
    $dayData = [
      'dayOfWeek' => 'Воскресенье',
      'saints' => [],
    ];
    $calendarApi = $this->createMock(CalendarApiService::class);
    $calendarApi->method('getDayData')->willReturn($dayData);
    $calendarApi->method('cacheTag')->willReturn('orthodox_calendar:data');
    $calendarApi->method('getDayCacheMaxAge')->willReturn(900);
    $publicationPolicy = $this->createMock(SaintPagePublicationPolicy::class);
    $publicationPolicy->method('isPublicIndexable')->willReturn(FALSE);

    $captured = [];
    $controller = new CalendarDayController(
      $calendarApi,
      $publicationPolicy,
      $this->createMock(SaintPageUrlBuilder::class),
      $this->createMock(IconRenderResolver::class),
      module_handler: $this->createAlterCapturingModuleHandler($captured),
    );
    \Drupal::setContainer($this->createControllerContainer());

    $build = $controller->view('2026', '03', '15');

    $this->assertSame([], $build['#additional_sections']);
    $this->assertSame('orthodox_calendar_day', $captured['build']['#theme']);
    $this->assertSame('day', $captured['context']['page']);
    $this->assertSame(['2026', '03', '15'], [
      $captured['context']['year'],
      $captured['context']['month'],
      $captured['context']['day'],
    ]);
    $this->assertSame($dayData, $captured['context']['day_data']);
  }

  /**
   * Verifies the month block is embedded only when the setting is enabled.
   */
  public function testViewEmbedsMonthBlockOnlyWhenEnabled(): void {
    $calendarApi = $this->createMock(CalendarApiService::class);
    $calendarApi->method('getDayData')->willReturn(['saints' => []]);
    $calendarApi->method('cacheTag')->willReturn('orthodox_calendar:data');
    $calendarApi->method('getDayCacheMaxAge')->willReturn(900);
    $publicationPolicy = $this->createMock(SaintPagePublicationPolicy::class);
    $publicationPolicy->method('isPublicIndexable')->willReturn(FALSE);

    $blockPlugin = $this->createMock(BlockPluginInterface::class);
    $blockPlugin->method('build')->willReturn(['#markup' => 'month']);
    $blockManager = $this->createMock(BlockManagerInterface::class);
    $blockManager->method('createInstance')
      ->with('orthodox_calendar_block')
      ->willReturn($blockPlugin);

    foreach ([FALSE => [], TRUE => ['#markup' => 'month']] as $enabled => $expected) {
      // ControllerBase keeps the first config factory it sees, so use a fresh
      // controller per setting value.
      $controller = new CalendarDayController(
        $calendarApi,
        $publicationPolicy,
        $this->createMock(SaintPageUrlBuilder::class),
        $this->createMock(IconRenderResolver::class),
        blockManager: $blockManager,
      );
      $container = $this->createControllerContainer();
      $container->set('config.factory', $this->createConfigFactory((bool) $enabled));
      \Drupal::setContainer($container);

      $build = $controller->view('2026', '03', '15');

      $this->assertSame($expected, $build['#calendar_block']);
      $this->assertSame(
        (bool) $enabled,
        $build['#attached']['drupalSettings']['orthodoxCalendarDayPage']['embeddedMonthSidebar'],
      );
    }
  }

  /**
   * Verifies feast, Theotokos, and saint icons are split into gallery groups.
   */
  public function testBuildIconItemsReturnsSeparatedGalleryGroups(): void {
    $iconRenderResolver = $this->createMock(IconRenderResolver::class);
    $iconRenderResolver->method('resolveStyledImageUrls')
      ->willReturnCallback(static function (string $sourceType, string $sourceId): array {
        return match ($sourceType . ':' . $sourceId) {
          IconSourceType::CALENDAR_EVENT . ':easter' => [
            [
              'original_url' => '/icons/feasts/original/easter.jpg',
              'icon_url' => '/styles/orthodox_calendar_icon_card_2x/public/icons/feasts/easter.jpg',
              'viewer_url' => '/styles/orthodox_calendar_icon_viewer_3k/public/icons/feasts/easter.jpg',
            ],
          ],
          IconSourceType::THEOTOKOS_ICON . ':10' => [
            [
              'original_url' => '/icons/theotokos/original/vladimirskaya.jpg',
              'icon_url' => '/styles/orthodox_calendar_icon_card_2x/public/icons/theotokos/vladimirskaya.jpg',
              'viewer_url' => '/styles/orthodox_calendar_icon_viewer_3k/public/icons/theotokos/vladimirskaya.jpg',
            ],
          ],
          IconSourceType::SAINT . ':20' => [
            [
              'original_url' => '/icons/saints/original/nikolay.jpg',
              'icon_url' => '/styles/orthodox_calendar_icon_card_2x/public/icons/saints/nikolay.jpg',
              'viewer_url' => '/styles/orthodox_calendar_icon_viewer_3k/public/icons/saints/nikolay.jpg',
            ],
          ],
          IconSourceType::SAINT . ':30' => [
            [
              'original_url' => '/icons/theotokos/original/kozelshchanskaya.jpg',
              'icon_url' => '/styles/orthodox_calendar_icon_card_2x/public/icons/theotokos/kozelshchanskaya.jpg',
              'viewer_url' => '/styles/orthodox_calendar_icon_viewer_3k/public/icons/theotokos/kozelshchanskaya.jpg',
            ],
          ],
          IconSourceType::SAINT . ':40' => [
            [
              'original_url' => '/icons/feasts/original/nativity.jpg',
              'icon_url' => '/styles/orthodox_calendar_icon_card_2x/public/icons/feasts/nativity.jpg',
              'viewer_url' => '/styles/orthodox_calendar_icon_viewer_3k/public/icons/feasts/nativity.jpg',
            ],
          ],
          IconSourceType::SAINT . ':50' => [
            [
              'original_url' => '/icons/feasts/original/vladimirskaya.jpg',
              'icon_url' => '/styles/orthodox_calendar_icon_card_2x/public/icons/feasts/vladimirskaya.jpg',
              'viewer_url' => '/styles/orthodox_calendar_icon_viewer_3k/public/icons/feasts/vladimirskaya.jpg',
            ],
          ],
          default => [],
        };
      });

    $controller = new class(
      $this->createMock(CalendarApiService::class),
      $this->createMock(SaintPagePublicationPolicy::class),
      $this->createMock(SaintPageUrlBuilder::class),
      $iconRenderResolver,
    ) extends CalendarDayController {

      /**
       * Exposes icon grouping for unit testing.
       *
       * @param array<string, mixed> $dayData
       *   Raw day payload.
       *
       * @return array<string, array<int, array<string, mixed>>>
       *   Grouped icon items.
       */
      public function exposeBuildIconItems(array $dayData): array {
        return $this->buildIconItems($dayData);
      }

    };

    $items = $controller->exposeBuildIconItems([
      'events' => [
        [
          'id' => 'easter',
          'kind' => 'feast',
          'label' => 'Пасха',
          'icons' => [
            [
              'url' => 'https://cdn.example.test/icons/easter.jpg',
            ],
          ],
        ],
      ],
      'icons_of_theotokos' => [
        [
          'id' => 10,
          'name' => 'Владимирская икона Божией Матери',
          'icon_url' => 'https://cdn.example.test/icons/vladimirskaya.jpg',
        ],
        [
          'id' => 11,
          'name' => 'Unsafe icon',
          'icon_url' => 'http://cdn.example.test/icons/unsafe.jpg',
        ],
      ],
      'saints' => [
        [
          'id' => 20,
          'name' => 'Святитель Николай Чудотворец',
          'typeId' => 18,
          'icon_url' => '/icons/nikolay.jpg',
        ],
        [
          'id' => 21,
          'name' => 'Преподобный без изображения',
          'typeId' => 18,
          'icon_url' => '',
        ],
        [
          'id' => 30,
          'name' => 'Иконы Божией Матери, именуемой "Козельщанская"',
          'typeId' => 17,
          'icon_url' => '/icons/theotokos/kozelshchanskaya-remote.jpg',
        ],
        [
          'id' => 40,
          'name' => 'Рождество Христово',
          'typeId' => 1,
          'icon_url' => '/icons/nativity.jpg',
        ],
        [
          'id' => 50,
          'name' => 'Сретение икн. Б.М. Владимирской',
          'typeId' => 17,
          'displayTypeId' => 101,
          'icon_url' => '/icons/vladimirskaya.jpg',
        ],
      ],
    ]);

    $this->assertSame(
      ['Пасха', 'Рождество Христово', 'Сретение икн. Б.М. Владимирской'],
      array_column($items['feasts'], 'name')
    );
    $this->assertSame(
      [
        '/styles/orthodox_calendar_icon_card_2x/public/icons/feasts/easter.jpg',
        '/styles/orthodox_calendar_icon_card_2x/public/icons/feasts/nativity.jpg',
        '/styles/orthodox_calendar_icon_card_2x/public/icons/feasts/vladimirskaya.jpg',
      ],
      array_column($items['feasts'], 'icon_url')
    );
    $this->assertSame(
      ['Владимирская икона Божией Матери', 'Иконы Божией Матери, именуемой "Козельщанская"'],
      array_column($items['theotokos'], 'name')
    );
    $this->assertSame(
      [
        '/styles/orthodox_calendar_icon_card_2x/public/icons/theotokos/vladimirskaya.jpg',
        '/styles/orthodox_calendar_icon_card_2x/public/icons/theotokos/kozelshchanskaya.jpg',
      ],
      array_column($items['theotokos'], 'icon_url')
    );
    $this->assertSame(
      [
        '/styles/orthodox_calendar_icon_viewer_3k/public/icons/theotokos/vladimirskaya.jpg',
        '/styles/orthodox_calendar_icon_viewer_3k/public/icons/theotokos/kozelshchanskaya.jpg',
      ],
      array_column($items['theotokos'], 'viewer_url')
    );
    $this->assertSame(
      ['Владимирская икона Божией Матери', 'Икона Божией Матери, именуемая "Козельщанская"'],
      array_column($items['theotokos'], 'icon_caption')
    );
    $this->assertSame(
      ['Святитель Николай Чудотворец'],
      array_column($items['saints'], 'name')
    );
    $this->assertSame(
      ['/styles/orthodox_calendar_icon_card_2x/public/icons/saints/nikolay.jpg'],
      array_column($items['saints'], 'icon_url')
    );
    $this->assertSame(
      ['/styles/orthodox_calendar_icon_viewer_3k/public/icons/saints/nikolay.jpg'],
      array_column($items['saints'], 'viewer_url')
    );
  }

  /**
   * Verifies gallery cards prefer icon metadata for accessibility naming.
   */
  public function testBuildIconItemsPrefersIconMetadataForAccessibleNames(): void {
    $iconRenderResolver = $this->createMock(IconRenderResolver::class);
    $iconRenderResolver->method('resolveStyledImageUrls')
      ->willReturnCallback(static function (string $sourceType, string $sourceId): array {
        return match ($sourceType . ':' . $sourceId) {
          IconSourceType::CALENDAR_EVENT . ':easter' => [
            [
              'original_url' => '/icons/feasts/original/easter.jpg',
              'icon_url' => '/styles/orthodox_calendar_icon_card_2x/public/icons/feasts/easter.jpg',
              'viewer_url' => '/styles/orthodox_calendar_icon_viewer_3k/public/icons/feasts/easter.jpg',
            ],
          ],
          IconSourceType::THEOTOKOS_ICON . ':10' => [
            [
              'original_url' => '/icons/theotokos/original/vladimirskaya.jpg',
              'icon_url' => '/styles/orthodox_calendar_icon_card_2x/public/icons/theotokos/vladimirskaya.jpg',
              'viewer_url' => '/styles/orthodox_calendar_icon_viewer_3k/public/icons/theotokos/vladimirskaya.jpg',
            ],
          ],
          IconSourceType::SAINT . ':20' => [
            [
              'original_url' => '/icons/saints/original/nikolay.jpg',
              'icon_url' => '/styles/orthodox_calendar_icon_card_2x/public/icons/saints/nikolay.jpg',
              'viewer_url' => '/styles/orthodox_calendar_icon_viewer_3k/public/icons/saints/nikolay.jpg',
            ],
          ],
          default => [],
        };
      });

    $controller = new class(
      $this->createMock(CalendarApiService::class),
      $this->createMock(SaintPagePublicationPolicy::class),
      $this->createMock(SaintPageUrlBuilder::class),
      $iconRenderResolver,
    ) extends CalendarDayController {

      /**
       * Exposes icon grouping for unit testing.
       *
       * @param array<string, mixed> $dayData
       *   Raw day payload.
       *
       * @return array<string, array<int, array<string, mixed>>>
       *   Grouped icon items.
       */
      public function exposeBuildIconItems(array $dayData): array {
        return $this->buildIconItems($dayData);
      }

    };

    $items = $controller->exposeBuildIconItems([
      'events' => [
        [
          'id' => 'easter',
          'kind' => 'feast',
          'label' => 'Пасха',
          'icons' => [
            [
              'url' => 'https://cdn.example.test/icons/easter.jpg',
              'altText' => 'Икона праздника Пасхи',
            ],
          ],
        ],
      ],
      'icons_of_theotokos' => [
        [
          'id' => 10,
          'name' => 'Владимирская икона Божией Матери',
          'altText' => 'Чтимый образ Владимирской иконы Божией Матери',
          'icon_url' => 'https://cdn.example.test/icons/vladimirskaya.jpg',
        ],
      ],
      'saints' => [
        [
          'id' => 20,
          'name' => 'Святитель Николай Чудотворец',
          'typeId' => 18,
          'altText' => 'Икона святителя Николая Чудотворца',
          'icon_url' => '/icons/nikolay.jpg',
        ],
      ],
    ]);

    $this->assertSame(
      ['Икона праздника Пасхи'],
      array_column($items['feasts'], 'accessible_name')
    );
    $this->assertSame(
      ['Чтимый образ Владимирской иконы Божией Матери'],
      array_column($items['theotokos'], 'accessible_name')
    );
    $this->assertSame(
      ['Икона святителя Николая Чудотворца'],
      array_column($items['saints'], 'accessible_name')
    );
  }

  /**
   * Verifies day pages keep one icon per regular saint and all Theotokos icons.
   */
  public function testBuildIconItemsLimitsRegularSaintsToFirstIconOnly(): void {
    $iconRenderResolver = $this->createMock(IconRenderResolver::class);
    $iconRenderResolver->method('resolveStyledImageUrls')
      ->willReturnCallback(static function (string $sourceType, string $sourceId): array {
        return match ($sourceType . ':' . $sourceId) {
          IconSourceType::SAINT . ':10' => [
            [
              'original_url' => '/icons/feasts/original/nativity-1.jpg',
              'icon_url' => '/styles/orthodox_calendar_icon_card_2x/public/icons/feasts/nativity-1.jpg',
              'viewer_url' => '/styles/orthodox_calendar_icon_viewer_3k/public/icons/feasts/nativity-1.jpg',
            ],
            [
              'original_url' => '/icons/feasts/original/nativity-2.jpg',
              'icon_url' => '/styles/orthodox_calendar_icon_card_2x/public/icons/feasts/nativity-2.jpg',
              'viewer_url' => '/styles/orthodox_calendar_icon_viewer_3k/public/icons/feasts/nativity-2.jpg',
            ],
          ],
          IconSourceType::SAINT . ':20' => [
            [
              'original_url' => '/icons/saints/original/nikolay-1.jpg',
              'icon_url' => '/styles/orthodox_calendar_icon_card_2x/public/icons/saints/nikolay-1.jpg',
              'viewer_url' => '/styles/orthodox_calendar_icon_viewer_3k/public/icons/saints/nikolay-1.jpg',
            ],
            [
              'original_url' => '/icons/saints/original/nikolay-2.jpg',
              'icon_url' => '/styles/orthodox_calendar_icon_card_2x/public/icons/saints/nikolay-2.jpg',
              'viewer_url' => '/styles/orthodox_calendar_icon_viewer_3k/public/icons/saints/nikolay-2.jpg',
            ],
          ],
          IconSourceType::SAINT . ':30' => [
            [
              'original_url' => '/icons/theotokos/original/kozelshchanskaya-1.jpg',
              'icon_url' => '/styles/orthodox_calendar_icon_card_2x/public/icons/theotokos/kozelshchanskaya-1.jpg',
              'viewer_url' => '/styles/orthodox_calendar_icon_viewer_3k/public/icons/theotokos/kozelshchanskaya-1.jpg',
            ],
            [
              'original_url' => '/icons/theotokos/original/kozelshchanskaya-2.jpg',
              'icon_url' => '/styles/orthodox_calendar_icon_card_2x/public/icons/theotokos/kozelshchanskaya-2.jpg',
              'viewer_url' => '/styles/orthodox_calendar_icon_viewer_3k/public/icons/theotokos/kozelshchanskaya-2.jpg',
            ],
          ],
          default => [],
        };
      });

    $controller = new class(
      $this->createMock(CalendarApiService::class),
      $this->createMock(SaintPagePublicationPolicy::class),
      $this->createMock(SaintPageUrlBuilder::class),
      $iconRenderResolver,
    ) extends CalendarDayController {

      /**
       * Exposes icon grouping for unit testing.
       *
       * @param array<string, mixed> $dayData
       *   Raw day payload.
       *
       * @return array<string, array<int, array<string, mixed>>>
       *   Grouped icon items.
       */
      public function exposeBuildIconItems(array $dayData): array {
        return $this->buildIconItems($dayData);
      }

    };

    $items = $controller->exposeBuildIconItems([
      'saints' => [
        [
          'id' => 10,
          'name' => 'Рождество Христово',
          'typeId' => 1,
        ],
        [
          'id' => 20,
          'name' => 'Святитель Николай Чудотворец',
          'typeId' => 18,
        ],
        [
          'id' => 30,
          'name' => 'Иконы Божией Матери, именуемой "Козельщанская"',
          'typeId' => 17,
        ],
      ],
    ]);

    $this->assertSame(
      [
        '/styles/orthodox_calendar_icon_card_2x/public/icons/feasts/nativity-1.jpg',
        '/styles/orthodox_calendar_icon_card_2x/public/icons/feasts/nativity-2.jpg',
      ],
      array_column($items['feasts'], 'icon_url')
    );
    $this->assertSame(
      ['/styles/orthodox_calendar_icon_card_2x/public/icons/saints/nikolay-1.jpg'],
      array_column($items['saints'], 'icon_url')
    );
    $this->assertSame(
      [
        '/styles/orthodox_calendar_icon_card_2x/public/icons/theotokos/kozelshchanskaya-1.jpg',
        '/styles/orthodox_calendar_icon_card_2x/public/icons/theotokos/kozelshchanskaya-2.jpg',
      ],
      array_column($items['theotokos'], 'icon_url')
    );
  }

  /**
   * Verifies display type 101 items move into the banner and keep saint links.
   */
  public function testViewMovesHistoricalItemsIntoBanner(): void {
    $calendarApi = $this->createMock(CalendarApiService::class);
    $calendarApi->method('getDayData')
      ->with('2026', '04', '25')
      ->willReturn([
        'dayOfWeek' => 'Суббота',
        'fasting' => [
          'description' => 'Поста нет',
        ],
        'events' => [],
        'saints' => [
          [
            'id' => '735',
            'name' => 'Историческое событие',
            'typeId' => 16,
            'displayTypeId' => 101,
            'displayTypes' => [
              ['id' => 101, 'label' => 'Исторические события'],
            ],
          ],
          [
            'id' => 'saint-1',
            'name' => 'Прп. Аркадия Кипрского',
            'typeId' => 18,
          ],
        ],
      ]);
    $calendarApi->method('getHymnographyByIds')
      ->willReturnCallback(function (array $ids): array {
        sort($ids);
        $this->assertSame(['735', 'saint-1'], $ids);

        return [
          '735' => ['content' => 'Historical item content'],
          'saint-1' => ['content' => 'Saint item content'],
        ];
      });
    $calendarApi->method('cacheTag')
      ->willReturn('orthodox_calendar:data');

    $publicationPolicy = $this->createMock(SaintPagePublicationPolicy::class);
    $publicationPolicy->method('isPublicIndexable')
      ->willReturn(TRUE);
    $publicationPolicy->method('hasMeaningfulContent')
      ->willReturn(TRUE);

    $saintPageUrlBuilder = $this->createMock(SaintPageUrlBuilder::class);
    $saintPageUrlBuilder->method('buildUrl')
      ->willReturnCallback(static fn (string $year, string $month, string $day, string $saintId): string => sprintf(
        '/orthodox-calendar/%s/%s/%s/saint/%s',
        $year,
        $month,
        $day,
        $saintId,
      ));

    $controller = new CalendarDayController(
      $calendarApi,
      $publicationPolicy,
      $saintPageUrlBuilder,
      $this->createMock(IconRenderResolver::class),
    );

    \Drupal::setContainer($this->createControllerContainer());
    $build = $controller->view('2026', '04', '25');

    $this->assertSame(
      ['Историческое событие'],
      array_column($build['#banner_saint_items'], 'name')
    );
    $this->assertSame(
      ['/orthodox-calendar/2026/04/25/saint/735'],
      array_column($build['#banner_saint_items'], 'details_url')
    );
    $this->assertSame(16, $build['#banner_saint_items'][0]['typeId']);
    $this->assertSame(101, $build['#banner_saint_items'][0]['displayTypeId']);
    $this->assertSame('Исторические события', $build['#banner_saint_items'][0]['displayTypes'][0]['label']);
    $this->assertSame(
      ['Прп. Аркадия Кипрского'],
      array_column($build['#saint_groups'][0]['saints'], 'name')
    );
  }

  /**
   * Verifies fixed feast saints expose detail links for the gold panel.
   */
  public function testViewAddsDetailUrlsToFixedFeastSaints(): void {
    $calendarApi = $this->createMock(CalendarApiService::class);
    $calendarApi->method('getDayData')
      ->with('2026', '07', '07')
      ->willReturn([
        'dayOfWeek' => 'Вторник',
        'fasting' => [
          'description' => 'Петров пост',
        ],
        'events' => [],
        'saints' => [
          [
            'id' => '1202',
            'name' => 'Рождество честного славного Пророка, Предтечи и Крестителя Господня Иоанна',
            'typeId' => 1,
          ],
        ],
      ]);
    $calendarApi->method('getHymnographyByIds')
      ->willReturnCallback(function (array $ids): array {
        $this->assertSame(['1202'], $ids);

        return [
          '1202' => ['content' => 'Nativity of John hymnography'],
        ];
      });
    $calendarApi->method('cacheTag')
      ->willReturn('orthodox_calendar:data');

    $publicationPolicy = $this->createMock(SaintPagePublicationPolicy::class);
    $publicationPolicy->method('isPublicIndexable')
      ->willReturn(TRUE);
    $publicationPolicy->method('hasMeaningfulContent')
      ->willReturn(TRUE);

    $saintPageUrlBuilder = $this->createMock(SaintPageUrlBuilder::class);
    $saintPageUrlBuilder->method('buildUrl')
      ->with('2026', '07', '07', '1202')
      ->willReturn('/orthodox-calendar/2026/07/07/saint/1202');

    $controller = new CalendarDayController(
      $calendarApi,
      $publicationPolicy,
      $saintPageUrlBuilder,
      $this->createMock(IconRenderResolver::class),
    );

    \Drupal::setContainer($this->createControllerContainer());
    $build = $controller->view('2026', '07', '07');

    $this->assertSame(
      '/orthodox-calendar/2026/07/07/saint/1202',
      $build['#data']['saints'][0]['details_url']
    );
  }

  /**
   * Verifies weekday Pentecost-cycle titles are exposed to the day template.
   */
  public function testViewBuildsPentecostWeekBannerTitleForWeekday(): void {
    $calendarApi = $this->createMock(CalendarApiService::class);
    $calendarApi->method('getDayData')
      ->with('2026', '06', '01')
      ->willReturn([
        'dayOfWeek' => 'Понедельник',
        'weekAfterPentecost' => 1,
        'fasting' => [
          'description' => 'Поста нет',
        ],
        'events' => [],
        'saints' => [],
      ]);
    $calendarApi->method('cacheTag')
      ->willReturn('orthodox_calendar:data');

    $publicationPolicy = $this->createMock(SaintPagePublicationPolicy::class);
    $publicationPolicy->method('isPublicIndexable')
      ->willReturn(FALSE);

    $controller = $this->createController($calendarApi, $publicationPolicy);

    \Drupal::setContainer($this->createControllerContainer());
    $build = $controller->view('2026', '06', '01');

    $this->assertSame('Седмица 1-я по Пятидесятнице', $build['#pentecost_week_banner_title']);
  }

  /**
   * Verifies Sunday Pentecost-cycle titles use the Sunday label.
   */
  public function testViewBuildsPentecostWeekBannerTitleForSunday(): void {
    $calendarApi = $this->createMock(CalendarApiService::class);
    $calendarApi->method('getDayData')
      ->with('2026', '06', '14')
      ->willReturn([
        'dayOfWeek' => 'Воскресенье',
        'weekAfterPentecost' => 2,
        'fasting' => [
          'description' => 'Поста нет',
        ],
        'events' => [],
        'saints' => [],
      ]);
    $calendarApi->method('cacheTag')
      ->willReturn('orthodox_calendar:data');

    $publicationPolicy = $this->createMock(SaintPagePublicationPolicy::class);
    $publicationPolicy->method('isPublicIndexable')
      ->willReturn(FALSE);

    $controller = $this->createController($calendarApi, $publicationPolicy);

    \Drupal::setContainer($this->createControllerContainer());
    $build = $controller->view('2026', '06', '14');

    $this->assertSame('Неделя 2-я по Пятидесятнице', $build['#pentecost_week_banner_title']);
  }

  /**
   * Verifies mixed Theotokos pages hide only gallery-backed text duplicates.
   */
  public function testViewKeepsUnresolvedTheotokosTextWhenAnotherIconResolves(): void {
    $calendarApi = $this->createMock(CalendarApiService::class);
    $calendarApi->method('getDayData')
      ->with('2026', '04', '07')
      ->willReturn([
        'dayOfWeek' => 'Вторник',
        'fasting' => [
          'description' => 'Страстная седмица',
        ],
        'events' => [],
        'saints' => [
          [
            'id' => '9403',
            'name' => 'Иконы Благовещения Божией Матери',
            'typeId' => 17,
          ],
          [
            'id' => '9404',
            'name' => 'Иконы Божией Матери, именуемой "Касперовская"',
            'typeId' => 17,
          ],
          [
            'id' => '616',
            'name' => 'Свт. Тихона, патр. Московского, испов. (1925)',
            'typeId' => 7,
          ],
        ],
      ]);
    $calendarApi->method('cacheTag')
      ->willReturn('orthodox_calendar:data');

    $publicationPolicy = $this->createMock(SaintPagePublicationPolicy::class);
    $publicationPolicy->method('isPublicIndexable')
      ->willReturn(FALSE);

    $iconRenderResolver = $this->createMock(IconRenderResolver::class);
    $iconRenderResolver->method('resolveStyledImageUrls')
      ->willReturnCallback(static function (string $sourceType, string $sourceId): array {
        return match ($sourceType . ':' . $sourceId) {
          IconSourceType::SAINT . ':9403' => [
            [
              'icon_url' => '/styles/orthodox_calendar_icon_card_2x/public/icons/theotokos/blagoveshchenie.jpg',
              'viewer_url' => '/styles/orthodox_calendar_icon_viewer_3k/public/icons/theotokos/blagoveshchenie.jpg',
            ],
          ],
          default => [],
        };
      });

    $controller = new CalendarDayController(
      $calendarApi,
      $publicationPolicy,
      $this->createMock(SaintPageUrlBuilder::class),
      $iconRenderResolver,
    );

    \Drupal::setContainer($this->createControllerContainer());
    $build = $controller->view('2026', '04', '07');

    $theotokosGroup = $this->findSaintGroup($build['#saint_groups'], 10000);
    $regularGroup = $this->findSaintGroup($build['#saint_groups'], 7);

    $this->assertCount(1, $build['#theotokos_icon_items']);
    $this->assertTrue($theotokosGroup['render_saints']);
    $this->assertSame(
      [FALSE, TRUE],
      array_column($theotokosGroup['saints'], 'render_in_list')
    );
    $this->assertSame(
      [
        'Иконы Благовещения Божией Матери',
        'Иконы Божией Матери, именуемой "Касперовская"',
      ],
      array_column($theotokosGroup['saints'], 'name')
    );
    $this->assertTrue($regularGroup['render_saints']);
  }

  /**
   * Verifies the day theme hook exposes banner saint items to Twig.
   */
  public function testThemeHookDeclaresBannerSaintItemsVariable(): void {
    require_once dirname(__DIR__, 4) . '/orthodox_calendar.module';

    $definition = orthodox_calendar_theme([], 'module', 'theme', dirname(__DIR__, 4));

    $this->assertArrayHasKey('orthodox_calendar_day', $definition);
    $this->assertArrayHasKey('banner_saint_items', $definition['orthodox_calendar_day']['variables']);
    $this->assertSame([], $definition['orthodox_calendar_day']['variables']['banner_saint_items']);
    $this->assertArrayHasKey('pentecost_week_banner_title', $definition['orthodox_calendar_day']['variables']);
    $this->assertNull($definition['orthodox_calendar_day']['variables']['pentecost_week_banner_title']);
    $this->assertArrayHasKey('feast_icon_items', $definition['orthodox_calendar_day']['variables']);
    $this->assertSame([], $definition['orthodox_calendar_day']['variables']['feast_icon_items']);
    $this->assertArrayHasKey('calendar_block', $definition['orthodox_calendar_day']['variables']);
  }

  /**
   * Verifies a joint commemoration folds into its lead's section.
   */
  public function testBuildSaintGroupsFoldsJointCommemorationIntoLeadSection(): void {
    $group = static fn (int $position): array => [
      'id' => 'apostles-70-11-10',
      'position' => $position,
      'size' => 5,
      'leadId' => 2118,
      'displayTypeId' => 7,
    ];

    $saintGroups = $this->buildSaintGroups([
      ['id' => 2118, 'name' => 'Апп. от 70-и Ераста, еп. Панеадского (67)', 'typeId' => 7, 'group' => $group(0)],
      ['id' => 2119, 'name' => 'Олимпа (67)', 'typeId' => 18, 'group' => $group(1)],
      ['id' => 2120, 'name' => 'Родиона (Иродиона), еп. Патрасского (I)', 'typeId' => 18, 'group' => $group(2)],
      ['id' => 2121, 'name' => 'Кватра (Куарта), еп. Бейрутского (I)', 'typeId' => 18, 'group' => $group(3)],
      ['id' => 2122, 'name' => 'Сосипатра и Тертия, епп. Иконийских (I)', 'typeId' => 18, 'group' => $group(4)],
      ['id' => 2123, 'name' => 'Вмч. Мины (ок. 304)', 'typeId' => 18, 'group' => NULL],
    ]);

    $this->assertSame([7, 18], array_column($saintGroups, 'type_id'));

    $leadSection = $this->findSaintGroup($saintGroups, 7);
    $this->assertTrue($leadSection['render_saints']);
    $this->assertCount(1, $leadSection['saints']);
    $entry = $leadSection['saints'][0];
    $this->assertTrue($entry['is_group']);
    $this->assertSame('apostles-70-11-10', $entry['group_id']);
    $this->assertTrue($entry['render_in_list']);
    $this->assertSame(['2118', '2119', '2120', '2121', '2122'], array_column($entry['members'], 'id'));
    $this->assertSame(['', ', ', ', ', ', ', ', '], array_column($entry['members'], 'separator'));
    $this->assertSame([
      '/orthodox-calendar/2026/11/23/saint/2118',
      '/orthodox-calendar/2026/11/23/saint/2119',
      '/orthodox-calendar/2026/11/23/saint/2120',
      '/orthodox-calendar/2026/11/23/saint/2121',
      '/orthodox-calendar/2026/11/23/saint/2122',
    ], array_column($entry['members'], 'details_url'));

    $ownSection = $this->findSaintGroup($saintGroups, 18);
    $this->assertCount(1, $ownSection['saints']);
    $this->assertSame('2123', $ownSection['saints'][0]['id']);
    $this->assertArrayNotHasKey('is_group', $ownSection['saints'][0]);
  }

  /**
   * Verifies members starting with a conjunction are joined by a space.
   */
  public function testBuildSaintGroupsUsesSpaceBeforeConjunctionMember(): void {
    $group = static fn (int $position): array => [
      'id' => 'kiev-caves-recluses-10-24',
      'position' => $position,
      'size' => 3,
      'leadId' => 1999,
      'displayTypeId' => 13,
    ];

    $saintGroups = $this->buildSaintGroups([
      ['id' => 1999, 'name' => 'Прпп. Феофила, Иоанна, затворников Печерских', 'typeId' => 13, 'group' => $group(0)],
      ['id' => 2000, 'name' => 'Сисоя (ок. XIII)', 'typeId' => 13, 'group' => $group(1)],
      ['id' => 2001, 'name' => ' И Феофила, в Дальних пещерах (XII)', 'typeId' => 13, 'group' => $group(2)],
    ]);

    $members = $this->findSaintGroup($saintGroups, 13)['saints'][0]['members'];
    $this->assertSame(['', ', ', ' '], array_column($members, 'separator'));
  }

  /**
   * Verifies two joint commemorations on one day stay separate entries.
   */
  public function testBuildSaintGroupsKeepsSeparateGroupsApart(): void {
    $apostles = static fn (int $position): array => [
      'id' => 'apostles-70-10-30',
      'position' => $position,
      'size' => 3,
      'leadId' => 2042,
      'displayTypeId' => 7,
    ];
    $kings = static fn (int $position): array => [
      'id' => 'serbian-kings-10-30',
      'position' => $position,
      'size' => 2,
      'leadId' => 2050,
      'displayTypeId' => 7,
    ];

    $saintGroups = $this->buildSaintGroups([
      ['id' => 2042, 'name' => 'Апп. от 70-и Клеопы', 'typeId' => 7, 'group' => $apostles(0)],
      ['id' => 2043, 'name' => 'Тертия', 'typeId' => 7, 'group' => $apostles(1)],
      ['id' => 2044, 'name' => 'Марка', 'typeId' => 7, 'group' => $apostles(2)],
      ['id' => 2045, 'name' => 'Мч. Зиновия', 'typeId' => 7],
      ['id' => 2050, 'name' => 'Свв. Стефана Милутина, короля Сербского', 'typeId' => 7, 'group' => $kings(0)],
      ['id' => 2051, 'name' => 'Стефана Дечанского', 'typeId' => 7, 'group' => $kings(1)],
    ]);

    $entries = $this->findSaintGroup($saintGroups, 7)['saints'];
    $this->assertCount(3, $entries);
    $this->assertSame('apostles-70-10-30', $entries[0]['group_id']);
    $this->assertSame(['2042', '2043', '2044'], array_column($entries[0]['members'], 'id'));
    $this->assertSame('2045', $entries[1]['id']);
    $this->assertSame('serbian-kings-10-30', $entries[2]['group_id']);
    $this->assertSame(['2050', '2051'], array_column($entries[2]['members'], 'id'));
  }

  /**
   * Verifies members without a listed lead render as ordinary items.
   */
  public function testBuildSaintGroupsTreatsMembersWithoutLeadAsUngrouped(): void {
    $saintGroups = $this->buildSaintGroups([
      [
        'id' => 3000,
        'name' => 'Праздник',
        'typeId' => 1,
        'group' => ['id' => 'feast-group', 'position' => 0, 'size' => 2, 'leadId' => 3000, 'displayTypeId' => 1],
      ],
      [
        'id' => 3001,
        'name' => 'Мч. Иоанна',
        'typeId' => 18,
        'group' => ['id' => 'feast-group', 'position' => 1, 'size' => 2, 'leadId' => 3000, 'displayTypeId' => 1],
      ],
      [
        'id' => 3002,
        'name' => 'Прп. Петра',
        'typeId' => 13,
        'group' => ['id' => 'absent-lead', 'position' => 2, 'size' => 3, 'leadId' => 9999, 'displayTypeId' => 7],
      ],
    ]);

    $this->assertSame([13, 18], array_column($saintGroups, 'type_id'));
    $this->assertSame('3002', $this->findSaintGroup($saintGroups, 13)['saints'][0]['id']);
    $this->assertArrayNotHasKey('is_group', $this->findSaintGroup($saintGroups, 13)['saints'][0]);
    $this->assertSame('3001', $this->findSaintGroup($saintGroups, 18)['saints'][0]['id']);
    $this->assertArrayNotHasKey('is_group', $this->findSaintGroup($saintGroups, 18)['saints'][0]);
  }

  /**
   * Verifies a malformed position never promotes a member to lead.
   */
  public function testBuildSaintGroupsIgnoresMalformedLeadPosition(): void {
    $saintGroups = $this->buildSaintGroups([
      [
        'id' => 3100,
        'name' => 'Ап. Луки',
        'typeId' => 18,
        'group' => ['id' => 'malformed', 'position' => 0.5, 'size' => 2, 'leadId' => 9999, 'displayTypeId' => 7],
      ],
      [
        'id' => 3101,
        'name' => 'Ап. Клима',
        'typeId' => 18,
        'group' => ['id' => 'malformed', 'position' => '1', 'size' => 2, 'leadId' => 9999, 'displayTypeId' => 7],
      ],
    ]);

    $saints = $this->findSaintGroup($saintGroups, 18)['saints'];
    $this->assertCount(2, $saints);
    $this->assertArrayNotHasKey('is_group', $saints[0]);
    $this->assertArrayNotHasKey('is_group', $saints[1]);
  }

  /**
   * Verifies saints without a group key keep their previous shape.
   */
  public function testBuildSaintGroupsKeepsItemsWithoutGroupKeyUnchanged(): void {
    $saintGroups = $this->buildSaintGroups([
      ['id' => 2118, 'name' => 'Апп. от 70-и Ераста', 'typeId' => 7],
      ['id' => 2119, 'name' => 'Олимпа (67)', 'typeId' => 18],
    ]);

    $expectedSaint = static fn (string $id, string $name, int $typeId): array => [
      'id' => $id,
      'name' => $name,
      'typeId' => $typeId,
      'render_in_list' => TRUE,
      'has_hymnography_content' => TRUE,
      'has_saint_detail_content' => TRUE,
      'details_url' => '/orthodox-calendar/2026/11/23/saint/' . $id,
    ];

    $this->assertSame([
      [
        'type_id' => 7,
        'saints' => [$expectedSaint('2118', 'Апп. от 70-и Ераста', 7)],
        'render_saints' => TRUE,
      ],
      [
        'type_id' => 18,
        'saints' => [$expectedSaint('2119', 'Олимпа (67)', 18)],
        'render_saints' => TRUE,
      ],
    ], $saintGroups);
  }

  /**
   * Verifies members listed out of order are folded by group position.
   */
  public function testBuildSaintGroupsSortsMembersByPosition(): void {
    $group = static fn (int $position): array => [
      'id' => 'apostles-70-10-31',
      'position' => $position,
      'size' => 4,
      'leadId' => 2052,
      'displayTypeId' => 7,
    ];

    $saintGroups = $this->buildSaintGroups([
      ['id' => 2055, 'name' => 'Урвана', 'typeId' => 18, 'group' => $group(3)],
      ['id' => 2060, 'name' => 'Мч. Епимаха', 'typeId' => 7],
      ['id' => 2052, 'name' => 'Апп. от 70-и Стахия', 'typeId' => 7, 'group' => $group(0)],
      ['id' => 2054, 'name' => 'Амплия', 'typeId' => 18, 'group' => $group(2)],
      ['id' => 2053, 'name' => 'Наркисса', 'typeId' => 18, 'group' => $group(1)],
    ]);

    $this->assertSame([7], array_column($saintGroups, 'type_id'));
    $entries = $this->findSaintGroup($saintGroups, 7)['saints'];
    $this->assertSame('2060', $entries[0]['id']);
    $this->assertSame(['2052', '2053', '2054', '2055'], array_column($entries[1]['members'], 'id'));
    $this->assertSame(['', ', ', ', ', ', '], array_column($entries[1]['members'], 'separator'));
  }

  /**
   * Builds saint groups with public detail pages for every saint.
   *
   * @param array<int, array<string, mixed>> $saints
   *   Saint items from the API.
   *
   * @return array<int, array<string, mixed>>
   *   Prepared saint groups.
   */
  private function buildSaintGroups(array $saints): array {
    $publicationPolicy = $this->createMock(SaintPagePublicationPolicy::class);
    $publicationPolicy->method('hasMeaningfulContent')
      ->willReturnCallback(static fn (array $item): bool => $item !== []);

    $saintPageUrlBuilder = $this->createMock(SaintPageUrlBuilder::class);
    $saintPageUrlBuilder->method('buildUrl')
      ->willReturnCallback(static fn (string $year, string $month, string $day, string $saintId): string => sprintf(
        '/orthodox-calendar/%s/%s/%s/saint/%s',
        $year,
        $month,
        $day,
        $saintId,
      ));

    $controller = new class(
      $this->createMock(CalendarApiService::class),
      $publicationPolicy,
      $saintPageUrlBuilder,
      $this->createMock(IconRenderResolver::class),
    ) extends CalendarDayController {

      /**
       * Exposes saint grouping for unit testing.
       *
       * @param array<int, array<string, mixed>> $saints
       *   Saint items from the API.
       * @param array<string, array<string, mixed>> $hymnographyById
       *   Hymnography data keyed by saint ID.
       *
       * @return array<int, array<string, mixed>>
       *   Prepared saint groups.
       */
      public function exposeBuildSaintGroups(array $saints, array $hymnographyById): array {
        return $this->buildSaintGroups(
          $saints,
          $hymnographyById,
          [],
          [],
          ['year' => '2026', 'month' => '11', 'day' => '23'],
          TRUE,
        );
      }

    };

    $hymnographyById = [];
    foreach ($saints as $saint) {
      $hymnographyById[(string) $saint['id']] = ['content' => 'Hymnography'];
    }

    return $controller->exposeBuildSaintGroups($saints, $hymnographyById);
  }

  /**
   * Creates a calendar day controller with mocked icon dependencies.
   */
  private function createController(
    CalendarApiService $calendarApi,
    SaintPagePublicationPolicy $publicationPolicy,
  ): CalendarDayController {
    return new CalendarDayController(
      $calendarApi,
      $publicationPolicy,
      $this->createMock(SaintPageUrlBuilder::class),
      $this->createMock(IconRenderResolver::class),
    );
  }

  /**
   * Creates the minimum container needed for controller view rendering.
   */
  private function createControllerContainer(): ContainerBuilder {
    $container = new ContainerBuilder();
    $container->set('config.factory', $this->createConfigFactory());
    $container->set('url_generator', $this->createUrlGenerator());

    return $container;
  }

  /**
   * Creates a config factory for site timezone.
   */
  private function createConfigFactory(bool $embedMonthBlock = FALSE): ConfigFactoryInterface {
    $systemDateConfig = $this->createMock(ImmutableConfig::class);
    $systemDateConfig->method('get')
      ->with('timezone.default')
      ->willReturn('Australia/Melbourne');
    $settingsConfig = $this->createMock(ImmutableConfig::class);
    $settingsConfig->method('get')
      ->willReturnMap([['day_page_embed_month_block', $embedMonthBlock]]);

    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('get')
      ->willReturnMap([
        ['system.date', $systemDateConfig],
        ['orthodox_calendar.settings', $settingsConfig],
      ]);

    return $configFactory;
  }

  /**
   * Creates a module handler that records its single alter() call.
   *
   * @param array<string, mixed> $captured
   *   Receives the hook type, build and context.
   */
  private function createAlterCapturingModuleHandler(array &$captured): ModuleHandlerInterface {
    $moduleHandler = $this->createMock(ModuleHandlerInterface::class);
    $moduleHandler->expects($this->once())
      ->method('alter')
      ->willReturnCallback(static function (string $type, array $build, array $context) use (&$captured): void {
        $captured = ['type' => $type, 'build' => $build, 'context' => $context];
      });

    return $moduleHandler;
  }

  /**
   * Creates a URL generator for calendar routes.
   */
  private function createUrlGenerator(): UrlGeneratorInterface {
    $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
    $urlGenerator->method('generateFromRoute')
      ->willReturnCallback(static function (string $routeName, array $parameters = [], array $options = []): string {
        $path = match ($routeName) {
          'orthodox_calendar.day' => sprintf(
            '/orthodox-calendar/%s/%s/%s',
            $parameters['year'],
            $parameters['month'],
            $parameters['day'],
          ),
          'orthodox_calendar.saint' => sprintf(
            '/orthodox-calendar/%s/%s/%s/saint/%s',
            $parameters['year'],
            $parameters['month'],
            $parameters['day'],
            $parameters['saint_id'],
          ),
          default => '/generated-url',
        };

        return empty($options['absolute']) ? $path : 'https://example.test' . $path;
      });

    return $urlGenerator;
  }

  /**
   * Finds one saint group by its type id.
   *
   * @param array<int, array<string, mixed>> $saintGroups
   *   Prepared saint groups from the controller build.
   * @param int $typeId
   *   Group type id to find.
   *
   * @return array<string, mixed>
   *   The matched group.
   */
  private function findSaintGroup(array $saintGroups, int $typeId): array {
    foreach ($saintGroups as $group) {
      if (($group['type_id'] ?? NULL) === $typeId) {
        return $group;
      }
    }

    $this->fail(sprintf('Saint group %d was not found.', $typeId));
  }

}
