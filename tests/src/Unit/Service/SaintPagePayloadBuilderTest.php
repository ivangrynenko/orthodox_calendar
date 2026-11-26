<?php

declare(strict_types=1);

namespace Drupal\Tests\orthodox_calendar\Unit\Service;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Routing\UrlGeneratorInterface;
use Drupal\orthodox_calendar\Service\CalendarApiService;
use Drupal\orthodox_calendar\Service\CalendarItemIdCollector;
use Drupal\orthodox_calendar\Service\IconRenderResolver;
use Drupal\orthodox_calendar\Service\LinkedReadingContextBuilder;
use Drupal\orthodox_calendar\Service\LinkedReadingRepository;
use Drupal\orthodox_calendar\Service\SaintHagiographyLabelResolver;
use Drupal\orthodox_calendar\Service\SaintPagePayloadBuilder;
use Drupal\orthodox_calendar\Service\SaintPagePublicationPolicy;
use Drupal\orthodox_calendar\Service\SaintPageUrlBuilder;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;

/**
 * Tests the SaintPagePayloadBuilder service.
 */
#[CoversClass(SaintPagePayloadBuilder::class)]
#[Group('orthodox_calendar')]
final class SaintPagePayloadBuilderTest extends UnitTestCase {

  /**
   * Verifies collection ordering matches saint-page navigation rules.
   */
  public function testBuildSaintPageCollectionOrdersOnlyMeaningfulSaints(): void {
    $calendarApi = $this->createMock(CalendarApiService::class);
    $calendarApi->method('getDayData')
      ->with('2030', '01', '15')
      ->willReturn([
        'dayOfWeek' => 'Вторник',
        'julianDate' => '2030-01-02',
        'saints' => [
          [
            'id' => 'feast-1',
            'name' => 'Праздник для заголовка',
            'typeId' => 1,
          ],
          [
            'id' => 'saint-20',
            'name' => 'Новомученик тестовый',
            'typeId' => 20,
          ],
          [
            'id' => 'empty-19',
            'name' => 'Пустой святой',
            'typeId' => 19,
          ],
          [
            'id' => 'saint-18',
            'name' => 'Святитель ранний',
            'typeId' => 18,
          ],
          [
            'id' => 'icon-17',
            'name' => 'Иконы Божией Матери, именуемой "Тестовая"',
            'typeId' => 17,
          ],
        ],
      ]);
    $calendarApi->method('getHymnographyByIds')
      ->with(['feast-1', 'saint-20', 'empty-19', 'saint-18', 'icon-17'])
      ->willReturn([
        'feast-1' => ['content' => 'ignored'],
        'saint-20' => ['troparia' => [['texts' => ['cu' => 'Поздний святой']]]],
        'empty-19' => [],
        'saint-18' => ['troparia' => [['texts' => ['cu' => 'Ранний святой']]]],
        'icon-17' => ['hagiography' => ['short' => ['texts' => ['cu' => 'Иконное описание']]]],
      ]);
    $calendarApi->method('cacheTag')
      ->willReturn('orthodox_calendar:data');

    $publicationPolicy = $this->createMock(SaintPagePublicationPolicy::class);
    $publicationPolicy->method('requestCanViewSaintPage')
      ->willReturn(TRUE);
    $publicationPolicy->method('hasMeaningfulContent')
      ->willReturnCallback(static fn (array $item): bool => $item !== []);

    $iconRenderResolver = $this->createMock(IconRenderResolver::class);
    $iconRenderResolver->method('resolveRelativeUrls')
      ->willReturn([]);

    $builder = $this->createBuilder(
      $calendarApi,
      $publicationPolicy,
      $iconRenderResolver,
    );

    $collection = $builder->buildSaintPageCollection('2030', '01', '15', 'saint-20');

    $this->assertNotNull($collection);
    $this->assertSame('saint-20', $collection['currentSaintId']);
    $this->assertSame(
      ['saint-18', 'saint-20', 'icon-17'],
      array_column($collection['saints'], 'id')
    );
    $readingHeadingIds = array_column(
      array_column($collection['saints'], 'render'),
      '#linked_reading_heading_id',
    );
    $this->assertCount(3, array_unique($readingHeadingIds));
    foreach ($collection['saints'] as $index => $saint) {
      $this->assertMatchesRegularExpression(
        '/^orthodox-calendar-saint-readings-title-[a-f0-9]{64}$/',
        $readingHeadingIds[$index],
      );
      $this->assertStringNotContainsString($saint['id'], $readingHeadingIds[$index]);
    }
    $this->assertSame(
      'orthodox-calendar-saint-readings-title-' . hash('sha256', 'saint-18'),
      $readingHeadingIds[0],
    );
    $this->assertSame(
      '/orthodox-calendar/2030/01/15/saint/saint-18',
      $collection['saints'][0]['url']
    );
    $this->assertSame(
      ['orthodox_calendar:data', 'orthodox_calendar:month:2030:01', 'orthodox_calendar:icons'],
      $collection['cache']['tags']
    );
    $this->assertSame(86400, $collection['cache']['max-age']);
  }

  /**
   * Verifies collection falls back to the first saint when current is unknown.
   */
  public function testBuildSaintPageCollectionFallsBackToFirstSaint(): void {
    $calendarApi = $this->createMock(CalendarApiService::class);
    $calendarApi->method('getDayData')
      ->with('2030', '01', '15')
      ->willReturn([
        'dayOfWeek' => 'Вторник',
        'saints' => [
          [
            'id' => 'saint-1',
            'name' => 'Святой первый',
            'typeId' => 18,
          ],
          [
            'id' => 'saint-2',
            'name' => 'Святой второй',
            'typeId' => 19,
          ],
        ],
      ]);
    $calendarApi->method('getHymnographyByIds')
      ->with(['saint-1', 'saint-2'])
      ->willReturn([
        'saint-1' => ['troparia' => [['texts' => ['cu' => 'Первый']]]],
        'saint-2' => ['troparia' => [['texts' => ['cu' => 'Второй']]]],
      ]);
    $calendarApi->method('cacheTag')
      ->willReturn('orthodox_calendar:data');

    $publicationPolicy = $this->createMock(SaintPagePublicationPolicy::class);
    $publicationPolicy->method('requestCanViewSaintPage')
      ->willReturn(TRUE);
    $publicationPolicy->method('hasMeaningfulContent')
      ->willReturn(TRUE);

    $builder = $this->createBuilder(
      $calendarApi,
      $publicationPolicy,
      $this->createMock(IconRenderResolver::class),
    );

    $collection = $builder->buildSaintPageCollection('2030', '01', '15', 'missing');

    $this->assertNotNull($collection);
    $this->assertSame('saint-1', $collection['currentSaintId']);
  }

  /**
   * Verifies the links-only collection does not query linked readings.
   */
  public function testBuildSaintPageLinksCollectionSkipsLinkedReadings(): void {
    $calendarApi = $this->createMock(CalendarApiService::class);
    $calendarApi->method('getDayData')
      ->with('2030', '01', '15')
      ->willReturn([
        'dayOfWeek' => 'Вторник',
        'saints' => [
          [
            'id' => 'saint-1',
            'name' => 'Святой первый',
            'typeId' => 18,
          ],
        ],
      ]);
    $calendarApi->method('getHymnographyByIds')
      ->with(['saint-1'])
      ->willReturn([
        'saint-1' => ['troparia' => [['texts' => ['cu' => 'Первый']]]],
      ]);
    $calendarApi->method('cacheTag')->willReturn('orthodox_calendar:data');

    $publicationPolicy = $this->createMock(SaintPagePublicationPolicy::class);
    $publicationPolicy->method('requestCanViewSaintPage')->willReturn(TRUE);
    $publicationPolicy->method('hasMeaningfulContent')->willReturn(TRUE);

    $repository = $this->createMock(LinkedReadingRepository::class);
    $repository->expects($this->never())->method('findByCalendarIds');
    $linkedReadingContextBuilder = new LinkedReadingContextBuilder(
      new CalendarItemIdCollector(),
      $repository,
      $this->createMock(LoggerInterface::class),
    );
    $builder = $this->createBuilder(
      $calendarApi,
      $publicationPolicy,
      $this->createMock(IconRenderResolver::class),
      $linkedReadingContextBuilder,
    );

    $collection = $builder->buildSaintPageLinksCollection('2030', '01', '15');

    $this->assertNotNull($collection);
    $this->assertSame(['saint-1'], array_column($collection['saints'], 'id'));
  }

  /**
   * Verifies sidebar payloads do not query linked readings.
   */
  public function testBuildSaintSidebarPayloadSkipsLinkedReadings(): void {
    $calendarApi = $this->createMock(CalendarApiService::class);
    $calendarApi->method('getDayData')
      ->with('2030', '01', '15')
      ->willReturn([
        'dayOfWeek' => 'Вторник',
        'saints' => [
          [
            'id' => 'saint-1',
            'name' => 'Святой первый',
            'typeId' => 18,
          ],
        ],
      ]);
    $calendarApi->method('getHymnographyByIds')
      ->with(['saint-1'])
      ->willReturn([
        'saint-1' => ['troparia' => [['texts' => ['cu' => 'Первый']]]],
      ]);
    $calendarApi->method('cacheTag')->willReturn('orthodox_calendar:data');

    $publicationPolicy = $this->createMock(SaintPagePublicationPolicy::class);
    $publicationPolicy->method('requestCanViewSaintPage')->willReturn(TRUE);
    $publicationPolicy->method('hasMeaningfulContent')->willReturn(TRUE);

    $repository = $this->createMock(LinkedReadingRepository::class);
    $repository->expects($this->once())
      ->method('findByCalendarIds')
      ->with(['saint-1'])
      ->willReturn([
        'groups' => [
          [
            'calendarId' => 'saint-1',
            'items' => [
              ['id' => 'node-1', 'title' => 'Чтение', 'url' => '/node/1'],
            ],
          ],
        ],
        'cacheability' => (new CacheableMetadata())->setCacheTags(['node:1']),
      ]);
    $linkedReadingContextBuilder = new LinkedReadingContextBuilder(
      new CalendarItemIdCollector(),
      $repository,
      $this->createMock(LoggerInterface::class),
    );
    $builder = $this->createBuilder(
      $calendarApi,
      $publicationPolicy,
      $this->createMock(IconRenderResolver::class),
      $linkedReadingContextBuilder,
    );

    $sidebarPayload = $builder->buildSaintSidebarPayload('2030', '01', '15', 'saint-1');
    $fullPayload = $builder->buildSaintPage('2030', '01', '15', 'saint-1');

    $this->assertNotNull($sidebarPayload);
    $this->assertSame([], $sidebarPayload['linked_reading_groups']);
    $this->assertNotNull($fullPayload);
    $this->assertSame(['node-1'], array_column($fullPayload['linked_reading_groups'][0]['items'], 'id'));
  }

  /**
   * Verifies direct saint pages still render outside the prev/next chain.
   */
  public function testBuildSaintPageAllowsMeaningfulSaintOutsideNavigationOrder(): void {
    $calendarApi = $this->createMock(CalendarApiService::class);
    $calendarApi->method('getDayData')
      ->with('2030', '01', '15')
      ->willReturn([
        'dayOfWeek' => 'Вторник',
        'saints' => [
          [
            'id' => 'feast-1',
            'name' => 'Праздничный заголовок',
            'typeId' => 1,
          ],
          [
            'id' => 'saint-2',
            'name' => 'Навигационный святой',
            'typeId' => 18,
          ],
        ],
      ]);
    $calendarApi->method('getHymnographyByIds')
      ->with(['feast-1', 'saint-2'])
      ->willReturn([
        'feast-1' => ['troparia' => [['texts' => ['cu' => 'Заголовочный тропарь']]]],
        'saint-2' => ['troparia' => [['texts' => ['cu' => 'Навигационный тропарь']]]],
      ]);
    $calendarApi->method('cacheTag')
      ->willReturn('orthodox_calendar:data');

    $publicationPolicy = $this->createMock(SaintPagePublicationPolicy::class);
    $publicationPolicy->method('requestCanViewSaintPage')
      ->willReturn(TRUE);
    $publicationPolicy->method('hasMeaningfulContent')
      ->willReturn(TRUE);

    $builder = $this->createBuilder(
      $calendarApi,
      $publicationPolicy,
      $this->createMock(IconRenderResolver::class),
    );

    $payload = $builder->buildSaintPage('2030', '01', '15', 'feast-1');
    $collection = $builder->buildSaintPageCollection('2030', '01', '15', 'feast-1');

    $this->assertNotNull($payload);
    $this->assertSame('feast-1', $payload['saint']['id']);
    $this->assertNull($payload['saint']['prev']);
    $this->assertNull($payload['saint']['next']);
    $this->assertSame('feast-1', $payload['metadata_saint']['id']);
    $this->assertSame('Заголовочный тропарь', $payload['metadata_hymnography']['troparia'][0]['texts']['cu']);

    $this->assertNotNull($collection);
    $this->assertSame('feast-1', $collection['currentSaintId']);
    $this->assertSame(['feast-1'], array_column($collection['saints'], 'id'));
  }

  /**
   * Verifies saint title lookup avoids building the full payload.
   */
  public function testGetSaintTitleUsesDayDataOnly(): void {
    $calendarApi = $this->createMock(CalendarApiService::class);
    $calendarApi->expects($this->once())
      ->method('getDayData')
      ->with('2030', '01', '15')
      ->willReturn([
        'saints' => [
          [
            'id' => 'saint-2',
            'name' => 'Тестовый святой',
            'typeId' => 18,
          ],
        ],
      ]);
    $calendarApi->expects($this->never())
      ->method('getHymnographyByIds');

    $builder = $this->createBuilder(
      $calendarApi,
      $this->createMock(SaintPagePublicationPolicy::class),
      $this->createMock(IconRenderResolver::class),
    );

    $this->assertSame('Тестовый святой', $builder->getSaintTitle('2030', '01', '15', 'saint-2'));
  }

  /**
   * Verifies untitled hagiography variants fall back to distinct index labels.
   */
  public function testBuildSaintPageUsesDistinctFallbackLabelsWithoutVariantDelta(): void {
    $calendarApi = $this->createMock(CalendarApiService::class);
    $calendarApi->method('getDayData')
      ->with('2030', '02', '15')
      ->willReturn([
        'dayOfWeek' => 'Суббота',
        'saints' => [
          [
            'id' => 'saint-10',
            'name' => 'Святой без дельты',
            'typeId' => 18,
          ],
        ],
      ]);
    $calendarApi->method('getHymnographyByIds')
      ->with(['saint-10'])
      ->willReturn([
        'saint-10' => [
          'hagiography' => [
            'full' => [
              [
                'texts' => [
                  ['lang' => 'ru', 'value' => '<p>Первое житие</p>'],
                ],
              ],
              [
                'texts' => [
                  ['lang' => 'ru', 'value' => '<p>Второе житие</p>'],
                ],
              ],
            ],
          ],
        ],
      ]);
    $calendarApi->method('cacheTag')
      ->willReturn('orthodox_calendar:data');

    $publicationPolicy = $this->createMock(SaintPagePublicationPolicy::class);
    $publicationPolicy->method('requestCanViewSaintPage')
      ->willReturn(TRUE);
    $publicationPolicy->method('hasMeaningfulContent')
      ->willReturn(TRUE);

    $builder = $this->createBuilder(
      $calendarApi,
      $publicationPolicy,
      $this->createMock(IconRenderResolver::class),
    );

    $payload = $builder->buildSaintPage('2030', '02', '15', 'saint-10');

    $this->assertNotNull($payload);
    $this->assertSame('Полное житие 1', $payload['hagiography_full_items'][0]['summary_label']);
    $this->assertSame('Полное житие 2', $payload['hagiography_full_items'][1]['summary_label']);
  }

  /**
   * Creates the payload builder under test.
   */
  private function createBuilder(
    CalendarApiService $calendarApi,
    SaintPagePublicationPolicy $publicationPolicy,
    IconRenderResolver $iconRenderResolver,
    ?LinkedReadingContextBuilder $linkedReadingContextBuilder = NULL,
  ): SaintPagePayloadBuilder {
    return new SaintPagePayloadBuilder(
      $calendarApi,
      $publicationPolicy,
      new SaintHagiographyLabelResolver(),
      $iconRenderResolver,
      new SaintPageUrlBuilder($this->createUrlGenerator()),
      $this->createUrlGenerator(),
      $this->createConfigFactory(),
      NULL,
      NULL,
      $linkedReadingContextBuilder,
    );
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

}
