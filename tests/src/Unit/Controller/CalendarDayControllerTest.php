<?php

declare(strict_types=1);

namespace Drupal\Tests\orthodox_calendar\Unit\Controller;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Cache\Context\CacheContextsManager;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Routing\UrlGeneratorInterface;
use Drupal\orthodox_calendar\Controller\CalendarDayController;
use Drupal\orthodox_calendar\Service\CalendarApiService;
use Drupal\orthodox_calendar\Service\CalendarItemIdCollector;
use Drupal\orthodox_calendar\Service\IconRenderResolver;
use Drupal\orthodox_calendar\Service\IconSourceType;
use Drupal\orthodox_calendar\Service\LinkedReadingContextBuilder;
use Drupal\orthodox_calendar\Service\LinkedReadingRepository;
use Drupal\orthodox_calendar\Service\SaintPagePublicationPolicy;
use Drupal\orthodox_calendar\Service\SaintPageUrlBuilder;
use Drupal\orthodox_calendar_algolia\Service\CalendarMetadataBuilder;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Tests the CalendarDayController controller.
 */
#[CoversClass(CalendarDayController::class)]
#[CoversMethod(CalendarDayController::class, 'buildIconItems')]
#[Group('orthodox_calendar')]
final class CalendarDayControllerTest extends UnitTestCase {

  /**
   * Verifies the calendar redirect landing page has complete metadata.
   */
  public function testTodayRedirectPageAttachesSeoMetadata(): void {
    $controller = $this->createController(
      $this->createMock(CalendarApiService::class),
      $this->createMock(SaintPagePublicationPolicy::class),
      new CalendarMetadataBuilder($this->createConfigFactory(), $this->createUrlGenerator()),
    );

    \Drupal::setContainer($this->createControllerContainer());
    $build = $controller->todayRedirectPage();

    $this->assertArrayHasKey('html_head', $build['#attached']);

    $headMarkup = json_encode($build['#attached'], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
    $this->assertStringContainsString('Православный календарь', $headMarkup);
    $this->assertStringContainsString('Православный календарь на каждый день', $headMarkup);
    $this->assertStringContainsString('https:\\/\\/example.test\\/orthodox-calendar', $headMarkup);
    $this->assertStringContainsString('"content":"website"', $headMarkup);
    $this->assertStringContainsString('twitter:card', $headMarkup);
  }

  /**
   * Verifies day pages attach SEO metadata head elements.
   */
  public function testViewAttachesHtmlHeadMetadata(): void {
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

    $publicationPolicy = $this->createMock(SaintPagePublicationPolicy::class);
    $publicationPolicy->method('isPublicIndexable')
      ->willReturn(FALSE);

    $controller = new CalendarDayController(
      $calendarApi,
      $publicationPolicy,
      $this->createMock(SaintPageUrlBuilder::class),
      $this->createMock(IconRenderResolver::class),
      new CalendarMetadataBuilder($this->createConfigFactory(), $this->createUrlGenerator()),
    );

    \Drupal::setContainer($this->createControllerContainer());
    $build = $controller->view('2026', '03', '15');

    $this->assertArrayHasKey('html_head', $build['#attached']);
    $headMarkup = json_encode($build['#attached']['html_head'], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
    $this->assertStringContainsString('canonical', $headMarkup);
    $this->assertStringContainsString('orthodox-calendar\\/2026\\/03\\/15', $headMarkup);
    $this->assertStringContainsString('Святитель Григорий Палама', $headMarkup);
  }

  /**
   * Ensures changing linked readings can expire the rendered day page.
   */
  public function testViewUsesLinkedReadingCacheability(): void {
    $calendarApi = $this->createMock(CalendarApiService::class);
    $calendarApi->method('getDayData')->willReturn([
      'dayOfWeek' => 'Воскресенье',
      'events' => [],
      'saints' => [['id' => '1512', 'name' => 'Успение Богородицы']],
    ]);
    $calendarApi->method('cacheTag')->willReturn('orthodox_calendar:data');

    $repository = $this->createMock(LinkedReadingRepository::class);
    $repository->expects($this->once())
      ->method('findByCalendarIds')
      ->with(['1512'])
      ->willReturn([
        'groups' => [
          [
            'calendarId' => '1512',
            'items' => [['id' => 'reading-1', 'title' => 'Чтение', 'url' => '/node/1']],
          ],
        ],
        'cacheability' => (new CacheableMetadata())
          ->setCacheTags(['node_list'])
          ->setCacheContexts(['user.permissions'])
          ->setCacheMaxAge(3600),
      ]);
    $linkedReadings = new LinkedReadingContextBuilder(
      new CalendarItemIdCollector(),
      $repository,
      $this->createMock(LoggerInterface::class),
    );

    $controller = new CalendarDayController(
      $calendarApi,
      $this->createMock(SaintPagePublicationPolicy::class),
      $this->createMock(SaintPageUrlBuilder::class),
      $this->createMock(IconRenderResolver::class),
      linkedReadingContextBuilder: $linkedReadings,
    );

    \Drupal::setContainer($this->createControllerContainer());
    $build = $controller->view('2026', '03', '15');

    $this->assertSame(['reading-1'], array_column($build['#linked_readings']['#groups'][0]['items'], 'id'));
    $this->assertContains('node_list', $build['#cache']['tags']);
    $this->assertContains('orthodox_calendar:data', $build['#cache']['tags']);
    $this->assertContains('url.path', $build['#cache']['contexts']);
    $this->assertContains('user.permissions', $build['#cache']['contexts']);
    $this->assertSame(3600, $build['#cache']['max-age']);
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
  }

  /**
   * Creates a calendar day controller with mocked icon dependencies.
   */
  private function createController(
    CalendarApiService $calendarApi,
    SaintPagePublicationPolicy $publicationPolicy,
    ?CalendarMetadataBuilder $metadataBuilder = NULL,
  ): CalendarDayController {
    return new CalendarDayController(
      $calendarApi,
      $publicationPolicy,
      $this->createMock(SaintPageUrlBuilder::class),
      $this->createMock(IconRenderResolver::class),
      $metadataBuilder,
    );
  }

  /**
   * Creates the minimum container needed for controller view rendering.
   */
  private function createControllerContainer(): ContainerBuilder {
    $container = new ContainerBuilder();
    $container->set('config.factory', $this->createConfigFactory());
    $container->set('url_generator', $this->createUrlGenerator());
    $cacheContextsManager = $this->createMock(CacheContextsManager::class);
    $cacheContextsManager->method('assertValidTokens')->willReturn(TRUE);
    $container->set('cache_contexts_manager', $cacheContextsManager);

    return $container;
  }

  /**
   * Creates a config factory for site timezone.
   */
  private function createConfigFactory(): ConfigFactoryInterface {
    $systemDateConfig = $this->createMock(ImmutableConfig::class);
    $systemDateConfig->method('get')
      ->with('timezone.default')
      ->willReturn('Australia/Melbourne');

    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('get')
      ->with('system.date')
      ->willReturn($systemDateConfig);

    return $configFactory;
  }

  /**
   * Creates a URL generator for calendar routes.
   */
  private function createUrlGenerator(): UrlGeneratorInterface {
    $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
    $urlGenerator->method('generateFromRoute')
      ->willReturnCallback(static function (string $routeName, array $parameters = [], array $options = []): string {
        $path = match ($routeName) {
          'orthodox_calendar.today' => '/orthodox-calendar',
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

        return !empty($options['absolute']) ? 'https://example.test' . $path : $path;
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
