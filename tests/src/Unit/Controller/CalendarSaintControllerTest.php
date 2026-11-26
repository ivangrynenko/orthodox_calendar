<?php

declare(strict_types=1);

namespace Drupal\Tests\orthodox_calendar\Unit\Controller;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Routing\UrlGeneratorInterface;
use Drupal\orthodox_calendar\Controller\CalendarSaintController;
use Drupal\orthodox_calendar\Service\CalendarApiService;
use Drupal\orthodox_calendar\Service\IconRenderResolver;
use Drupal\orthodox_calendar\Service\SaintHagiographyLabelResolver;
use Drupal\orthodox_calendar\Service\SaintHagiographyNormalizer;
use Drupal\orthodox_calendar\Service\SaintPagePayloadBuilder;
use Drupal\orthodox_calendar\Service\SaintPagePublicationPolicy;
use Drupal\orthodox_calendar\Service\SaintPageUrlBuilder;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests CalendarSaintController.
 */
#[CoversClass(CalendarSaintController::class)]
#[Group('orthodox_calendar')]
final class CalendarSaintControllerTest extends UnitTestCase {

  /**
   * Verifies saint pages expose carousel state.
   */
  public function testViewExposesCarouselState(): void {
    $calendarApi = $this->createMock(CalendarApiService::class);
    $calendarApi->method('getDayData')
      ->with('2026', '03', '18')
      ->willReturn([
        'dayOfWeek' => 'Среда',
        'saints' => [
          [
            'id' => '782',
            'name' => 'Святитель Григорий Палама',
            'typeId' => 18,
          ],
        ],
      ]);
    $calendarApi->method('getHymnographyByIds')
      ->with(['782'])
      ->willReturn([
        '782' => [
          'hagiography' => [
            'short' => [
              'texts' => ['Архиепископ и учитель Церкви.'],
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

    $controller = new CalendarSaintController(
      $this->createPayloadBuilder(
        $calendarApi,
        $publicationPolicy,
        $this->createMock(IconRenderResolver::class),
      ),
      $this->createUrlGenerator(),
      $this->createLanguageManager(),
    );

    $build = $controller->view('2026', '03', '18', '782');

    $this->assertSame('782', $build['#attached']['drupalSettings']['orthodoxCalendarSaintCarousel']['currentSaintId']);
    // Saints inside the day collection share one preload URL so the endpoint
    // stores a single cache entry per day and language.
    $this->assertSame(
      '/api/orthodox-calendar/day/2026/03/18/saints',
      $build['#attached']['drupalSettings']['orthodoxCalendarSaintCarousel']['dataUrl'],
    );
    $this->assertContains('languages:language_interface', $build['#cache']['contexts']);
  }

  /**
   * Verifies saints outside day navigation still request their own collection.
   */
  public function testViewRequestsSingleSaintCollectionOutsideDayNavigation(): void {
    $calendarApi = $this->createMock(CalendarApiService::class);
    $calendarApi->method('getDayData')
      ->with('2026', '03', '18')
      ->willReturn([
        'dayOfWeek' => 'Среда',
        'saints' => [
          [
            'id' => '782',
            'name' => 'Святитель Григорий Палама',
            // Type 1 saints are excluded from ordered day navigation.
            'typeId' => 1,
          ],
        ],
      ]);
    $calendarApi->method('getHymnographyByIds')
      ->with(['782'])
      ->willReturn([
        '782' => [
          'hagiography' => [
            'short' => [
              'texts' => ['Архиепископ и учитель Церкви.'],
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

    $controller = new CalendarSaintController(
      $this->createPayloadBuilder(
        $calendarApi,
        $publicationPolicy,
        $this->createMock(IconRenderResolver::class),
      ),
      $this->createUrlGenerator(),
      $this->createLanguageManager(),
    );

    $build = $controller->view('2026', '03', '18', '782');

    $this->assertSame(
      '/api/orthodox-calendar/day/2026/03/18/saints?current=782',
      $build['#attached']['drupalSettings']['orthodoxCalendarSaintCarousel']['dataUrl'],
    );
  }

  /**
   * Verifies saint pages omit the gallery when no local icon files are ready.
   */
  public function testViewOmitsIconGalleryWithoutLocalIcons(): void {
    $calendarApi = $this->createMock(CalendarApiService::class);
    $calendarApi->method('getDayData')
      ->with('2026', '03', '18')
      ->willReturn([
        'dayOfWeek' => 'Среда',
        'saints' => [
          [
            'id' => '782',
            'name' => 'Иконы Божией Матери, именуемой "Воспитание"',
            'typeId' => 17,
            'icon_url' => 'https://api.ispovednik.org/images/icons/782/782-001-ikona-bogoroditsy-vospitanie.jpg',
          ],
        ],
      ]);
    $calendarApi->method('getHymnographyByIds')
      ->with(['782'])
      ->willReturn([
        '782' => [
          'troparia' => [
            ['texts' => ['cu' => 'Тропарь']],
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

    $iconRenderResolver = $this->createMock(IconRenderResolver::class);
    $iconRenderResolver->expects($this->once())
      ->method('resolveStyledImageUrls')
      ->with('saint', '782')
      ->willReturn([]);

    $controller = new CalendarSaintController(
      $this->createPayloadBuilder(
        $calendarApi,
        $publicationPolicy,
        $iconRenderResolver,
      ),
      $this->createUrlGenerator(),
      $this->createLanguageManager(),
    );

    $build = $controller->view('2026', '03', '18', '782');

    $this->assertSame([], $build['#icon_gallery_items']);
    $this->assertNull($build['#saint']['icon_url']);
    $this->assertSame([], $build['#saint']['icon_urls']);
  }

  /**
   * Verifies saint pages use API icon metadata when local files are not ready.
   */
  public function testViewBuildsIconGalleryFromRemoteIconsWhenLocalIconsMissing(): void {
    $calendarApi = $this->createMock(CalendarApiService::class);
    $calendarApi->method('getDayData')
      ->with('2026', '03', '18')
      ->willReturn([
        'dayOfWeek' => 'Среда',
        'saints' => [
          [
            'id' => '782',
            'name' => 'Святитель Григорий Палама',
            'typeId' => 18,
            'icons' => [
              [
                'sortOrder' => 2,
                'path' => '/images/icons/782/782-002-palamas.jpg',
                'title' => [
                  'texts' => [
                    ['lang' => 'ru', 'value' => 'Икона святителя Григория'],
                  ],
                ],
              ],
              [
                'sortOrder' => 1,
                'url' => 'https://api.ispovednik.org/images/icons/782/782-001-palamas.jpg',
                'description' => 'Святитель Григорий Палама',
              ],
            ],
          ],
        ],
      ]);
    $calendarApi->method('getHymnographyByIds')
      ->with(['782'])
      ->willReturn([
        '782' => [
          'troparia' => [
            ['texts' => ['cu' => 'Тропарь']],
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

    $iconRenderResolver = $this->createMock(IconRenderResolver::class);
    $iconRenderResolver->expects($this->once())
      ->method('resolveStyledImageUrls')
      ->with('saint', '782')
      ->willReturn([]);

    $controller = new CalendarSaintController(
      $this->createPayloadBuilder(
        $calendarApi,
        $publicationPolicy,
        $iconRenderResolver,
      ),
      $this->createUrlGenerator(),
      $this->createLanguageManager(),
    );

    $build = $controller->view('2026', '03', '18', '782');

    $this->assertCount(2, $build['#icon_gallery_items']);
    $this->assertSame('/api/orthodox-calendar/proxy/icon/782/782-001-palamas/jpg', $build['#icon_gallery_items'][0]['icon_url']);
    $this->assertSame('Святитель Григорий Палама', $build['#icon_gallery_items'][0]['accessible_name']);
    $this->assertSame('/api/orthodox-calendar/proxy/icon/782/782-002-palamas/jpg', $build['#icon_gallery_items'][1]['viewer_url']);
    $this->assertSame('Икона святителя Григория', $build['#icon_gallery_items'][1]['accessible_name']);
    $this->assertSame($build['#icon_gallery_items'][0]['icon_url'], $build['#saint']['icon_url']);
  }

  /**
   * Verifies saint icon gallery captions use singular wording for one icon.
   */
  public function testViewBuildsSingularIconCaptionForTheotokosIconSaint(): void {
    $calendarApi = $this->createMock(CalendarApiService::class);
    $calendarApi->method('getDayData')
      ->with('2026', '03', '18')
      ->willReturn([
        'dayOfWeek' => 'Среда',
        'saints' => [
          [
            'id' => '782',
            'name' => 'Иконы Божией Матери, именуемой "Воспитание"',
            'typeId' => 17,
          ],
        ],
      ]);
    $calendarApi->method('getHymnographyByIds')
      ->with(['782'])
      ->willReturn([
        '782' => [
          'troparia' => [
            ['texts' => ['cu' => 'Тропарь']],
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

    $iconRenderResolver = $this->createMock(IconRenderResolver::class);
    $iconRenderResolver->expects($this->once())
      ->method('resolveStyledImageUrls')
      ->with('saint', '782')
      ->willReturn([
        [
          'original_url' => '/sites/default/files/orthodox-calendar/icons/saint/782-0/782-001-ikona-bogoroditsy-vospitanie.jpg',
          'icon_url' => '/styles/orthodox_calendar_icon_card_2x/public/orthodox-calendar/icons/saint/782-0/782-001-ikona-bogoroditsy-vospitanie.jpg',
          'viewer_url' => '/styles/orthodox_calendar_icon_viewer_3k/public/orthodox-calendar/icons/saint/782-0/782-001-ikona-bogoroditsy-vospitanie.jpg',
        ],
      ]);

    $controller = new CalendarSaintController(
      $this->createPayloadBuilder(
        $calendarApi,
        $publicationPolicy,
        $iconRenderResolver,
      ),
      $this->createUrlGenerator(),
      $this->createLanguageManager(),
    );

    $build = $controller->view('2026', '03', '18', '782');

    $this->assertSame('Икона Божией Матери, именуемая "Воспитание"', $build['#icon_gallery_items'][0]['icon_caption']);
    $this->assertSame('Икона Божией Матери, именуемая "Воспитание"', $build['#icon_gallery_items'][0]['accessible_name']);
    $this->assertSame(
      '/styles/orthodox_calendar_icon_card_2x/public/orthodox-calendar/icons/saint/782-0/782-001-ikona-bogoroditsy-vospitanie.jpg',
      $build['#icon_gallery_items'][0]['icon_url']
    );
    $this->assertSame(
      '/styles/orthodox_calendar_icon_viewer_3k/public/orthodox-calendar/icons/saint/782-0/782-001-ikona-bogoroditsy-vospitanie.jpg',
      $build['#icon_gallery_items'][0]['viewer_url']
    );
  }

  /**
   * Verifies prayer entries expose ordinal headings derived from delta values.
   */
  public function testViewBuildsOrdinalPrayerHeadingsFromPrayerDelta(): void {
    $calendarApi = $this->createMock(CalendarApiService::class);
    $calendarApi->method('getDayData')
      ->with('2026', '03', '20')
      ->willReturn([
        'dayOfWeek' => 'Пятница',
        'saints' => [
          [
            'id' => '784',
            'name' => 'Преподобный отче',
            'typeId' => 3,
          ],
        ],
      ]);
    $calendarApi->method('getHymnographyByIds')
      ->with(['784'])
      ->willReturn([
        '784' => [
          'prayers' => [
            [
              'delta' => 0,
              'texts' => [
                'cu' => 'Первая молитва',
              ],
            ],
            [
              'delta' => 1,
              'texts' => [
                'cu' => 'Вторая молитва',
              ],
            ],
            [
              'delta' => 2,
              'texts' => [
                'cu' => 'Третья молитва',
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

    $controller = new CalendarSaintController(
      $this->createPayloadBuilder(
        $calendarApi,
        $publicationPolicy,
        $this->createMock(IconRenderResolver::class),
      ),
      $this->createUrlGenerator(),
      $this->createLanguageManager(),
    );

    $build = $controller->view('2026', '03', '20', '784');

    $this->assertCount(3, $build['#prayers']);
    $this->assertSame('Prayer 1', $build['#prayers'][0]['heading'] ?? NULL);
    $this->assertSame('Prayer 2', $build['#prayers'][1]['heading'] ?? NULL);
    $this->assertSame('Prayer 3', $build['#prayers'][2]['heading'] ?? NULL);
  }

  /**
   * Verifies hymnography entries expose one translation toggle per language.
   */
  public function testViewBuildsLanguageSpecificHymnographyTranslations(): void {
    $calendarApi = $this->createMock(CalendarApiService::class);
    $calendarApi->method('getDayData')
      ->with('2026', '03', '21')
      ->willReturn([
        'dayOfWeek' => 'Суббота',
        'saints' => [
          [
            'id' => '785',
            'name' => 'Преподобный переводимый',
            'typeId' => 3,
          ],
        ],
      ]);
    $calendarApi->method('getHymnographyByIds')
      ->with(['785'])
      ->willReturn([
        '785' => [
          'troparia' => [
            [
              'texts' => [
                'cu' => 'Церковнославянский тропарь',
                'ru' => 'Русский перевод тропаря',
                'en' => 'English troparion translation',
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

    $controller = new CalendarSaintController(
      $this->createPayloadBuilder(
        $calendarApi,
        $publicationPolicy,
        $this->createMock(IconRenderResolver::class),
      ),
      $this->createUrlGenerator(),
      $this->createLanguageManager(),
    );

    $build = $controller->view('2026', '03', '21', '785');

    $this->assertSame('Церковнославянский тропарь', $build['#troparia'][0]['text']);
    $this->assertSame(['ru', 'en'], array_column($build['#troparia'][0]['translations'], 'lang'));
    $this->assertSame('Показать перевод', $build['#troparia'][0]['translations'][0]['show_label']);
    $this->assertSame('Show translation', $build['#troparia'][0]['translations'][1]['show_label']);
    $this->assertSame('English', $build['#troparia'][0]['translations'][1]['language']);
    $this->assertSame('English troparion translation', $build['#troparia'][0]['translations'][1]['text']);
  }

  /**
   * Verifies non-Russian hagiography text becomes its own accordion item.
   */
  public function testViewBuildsLanguageSpecificHagiographyAccordionItems(): void {
    $calendarApi = $this->createMock(CalendarApiService::class);
    $calendarApi->method('getDayData')
      ->with('2026', '03', '22')
      ->willReturn([
        'dayOfWeek' => 'Воскресенье',
        'saints' => [
          [
            'id' => '786',
            'name' => 'Святой с английским житием',
            'typeId' => 3,
          ],
        ],
      ]);
    $calendarApi->method('getHymnographyByIds')
      ->with(['786'])
      ->willReturn([
        '786' => [
          'hagiography' => [
            'full' => [
              'texts' => [
                'ru' => '<p>Русское житие</p>',
                'en' => '<p>English life</p>',
              ],
              'author' => [
                'texts' => [
                  'ru' => 'Русский автор',
                  'en' => 'English author',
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

    $controller = new CalendarSaintController(
      $this->createPayloadBuilder(
        $calendarApi,
        $publicationPolicy,
        $this->createMock(IconRenderResolver::class),
      ),
      $this->createUrlGenerator(),
      $this->createLanguageManager(),
    );

    $build = $controller->view('2026', '03', '22', '786');

    $this->assertCount(2, $build['#hagiography_full_items']);
    $this->assertSame('Full Life', $build['#hagiography_full_items'][0]['summary_label']);
    $this->assertSame('<p>Русское житие</p>', $build['#hagiography_full_items'][0]['text']);
    $this->assertSame('Русский автор', $build['#hagiography_full_items'][0]['author']);
    $this->assertSame('Full Life', $build['#hagiography_full_items'][1]['summary_label']);
    $this->assertSame('<p>English life</p>', $build['#hagiography_full_items'][1]['text']);
    $this->assertSame('English author', $build['#hagiography_full_items'][1]['author']);
    $this->assertTrue($build['#hagiography_full_items'][1]['is_language_variant']);
  }

  /**
   * Verifies English-only hagiography keeps English fallback labels.
   */
  public function testViewBuildsEnglishOnlyHagiographyFallbackLabel(): void {
    $calendarApi = $this->createMock(CalendarApiService::class);
    $calendarApi->method('getDayData')
      ->with('2026', '03', '23')
      ->willReturn([
        'dayOfWeek' => 'Понедельник',
        'saints' => [
          [
            'id' => '787',
            'name' => 'Saint with English-only Life',
            'typeId' => 3,
          ],
        ],
      ]);
    $calendarApi->method('getHymnographyByIds')
      ->with(['787'])
      ->willReturn([
        '787' => [
          'hagiography' => [
            'full' => [
              'texts' => [
                'en' => '<p>English-only life</p>',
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

    $controller = new CalendarSaintController(
      $this->createPayloadBuilder(
        $calendarApi,
        $publicationPolicy,
        $this->createMock(IconRenderResolver::class),
      ),
      $this->createUrlGenerator(),
      $this->createLanguageManager(),
    );

    $build = $controller->view('2026', '03', '23', '787');

    $this->assertCount(1, $build['#hagiography_full_items']);
    $this->assertSame('en', $build['#hagiography_full_items'][0]['language']);
    $this->assertSame('Full Life', $build['#hagiography_full_items'][0]['summary_label']);
    $this->assertSame('<p>English-only life</p>', $build['#hagiography_full_items'][0]['text']);
    $this->assertFalse($build['#hagiography_full_items'][0]['is_language_variant']);
  }

  /**
   * Verifies saint pages expose one accordion item per hagiography variant.
   */
  public function testViewBuildsMultipleHagiographyAccordionItems(): void {
    $calendarApi = $this->createMock(CalendarApiService::class);
    $calendarApi->method('getDayData')
      ->with('2026', '04', '13')
      ->willReturn([
        'dayOfWeek' => 'Понедельник',
        'saints' => [
          [
            'id' => '652',
            'name' => 'Свщмч. Авды, еп. Персидского (418) и мч. Вениамина диакн. (421)',
            'typeId' => 18,
          ],
        ],
      ]);
    $calendarApi->method('getHymnographyByIds')
      ->with(['652'])
      ->willReturn([
        '652' => [
          'hagiography' => [
            'short' => [
              [
                'delta' => 0,
                'title' => [
                  'texts' => [
                    ['lang' => 'ru', 'value' => 'Краткое житие Авды и Вениамина'],
                  ],
                ],
                'texts' => [
                  ['lang' => 'ru', 'value' => '<p>Краткий текст 1</p>'],
                ],
              ],
              [
                'delta' => 1,
                'texts' => [
                  ['lang' => 'ru', 'value' => '<p>Краткий текст 2</p>'],
                ],
              ],
            ],
            'full' => [
              [
                'delta' => 0,
                'title' => [
                  'texts' => [
                    ['lang' => 'ru', 'value' => 'Память святых мучеников Авды и Вениамина'],
                  ],
                ],
                'author' => [
                  'texts' => [
                    ['lang' => 'ru', 'value' => 'свт. Димитрий Ростовский'],
                  ],
                ],
                'texts' => [
                  ['lang' => 'ru', 'value' => '<p>Полный текст 1</p>'],
                ],
              ],
              [
                'delta' => 1,
                'author' => [
                  'texts' => [
                    ['lang' => 'ru', 'value' => 'свт. Филарет Черниговский'],
                  ],
                ],
                'texts' => [
                  ['lang' => 'ru', 'value' => '<p>Полный текст 2</p>'],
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

    $controller = new CalendarSaintController(
      $this->createPayloadBuilder(
        $calendarApi,
        $publicationPolicy,
        $this->createMock(IconRenderResolver::class),
      ),
      $this->createUrlGenerator(),
      $this->createLanguageManager(),
    );

    $build = $controller->view('2026', '04', '13', '652');

    $this->assertCount(2, $build['#hagiography_short_items']);
    $this->assertSame('Краткое житие Авды и Вениамина', $build['#hagiography_short_items'][0]['summary_label']);
    $this->assertSame('Short Life 2', $build['#hagiography_short_items'][1]['summary_label']);

    $this->assertCount(2, $build['#hagiography_full_items']);
    $this->assertSame('Память святых мучеников Авды и Вениамина', $build['#hagiography_full_items'][0]['summary_label']);
    $this->assertSame('свт. Димитрий Ростовский', $build['#hagiography_full_items'][0]['author']);
    $this->assertSame('Full Life 2', $build['#hagiography_full_items'][1]['summary_label']);
    $this->assertSame('свт. Филарет Черниговский', $build['#hagiography_full_items'][1]['author']);
  }

  /**
   * Verifies API-provided safe links survive hagiography sanitization.
   */
  #[CoversNothing]
  public function testSanitizeHagiographyHtmlKeepsSafeLinks(): void {
    $html = '<p>Верхний колонтитул <a href="https://azbyka.ru/days/sv-tarasij-konstantinopolskij">Азбука</a></p>';
    $sanitizedHtml = $this->normalizeHagiographyHtml($html);

    $this->assertStringContainsString('<a href="https://azbyka.ru/days/sv-tarasij-konstantinopolskij">Азбука</a>', $sanitizedHtml);
  }

  /**
   * Verifies dangerous link protocols are still stripped.
   */
  #[CoversNothing]
  public function testSanitizeHagiographyHtmlStripsUnsafeLinkProtocols(): void {
    $html = '<p><a href="javascript:alert(1)">Опасная ссылка</a></p>';
    $sanitizedHtml = $this->normalizeHagiographyHtml($html);

    $this->assertStringNotContainsString('javascript:alert(1)', $sanitizedHtml);
    $this->assertStringContainsString('<a href="alert(1)">Опасная ссылка</a>', $sanitizedHtml);
    $this->assertStringContainsString('Опасная ссылка', $sanitizedHtml);
  }

  /**
   * Keeps the route context when linked readings add cache contexts.
   */
  public function testViewKeepsPathCacheContext(): void {
    $payloadBuilder = $this->createMock(SaintPagePayloadBuilder::class);
    $payloadBuilder->method('buildSaintPage')->willReturn([
      'render' => ['#theme' => 'orthodox_calendar_saint'],
      'saint' => ['id' => '1512'],
      'cache' => [
        'tags' => ['node_list'],
        'contexts' => ['user.permissions'],
        'max-age' => 3600,
      ],
    ]);
    $controller = new CalendarSaintController(
      $payloadBuilder,
      $this->createUrlGenerator(),
      $this->createLanguageManager(),
    );

    $build = $controller->view('2026', '09', '08', '1512');

    $this->assertContains('url.path', $build['#cache']['contexts']);
    $this->assertContains('user.permissions', $build['#cache']['contexts']);
    $this->assertContains('node_list', $build['#cache']['tags']);
    $this->assertSame(3600, $build['#cache']['max-age']);
  }

  /**
   * Covers narrative headings through the full page payload path.
   */
  #[DataProvider('narrativeHeadingCases')]
  public function testNarrativeHeadings(int $typeId, string $name, string $type, string $section, string $shortLabel, string $fullLabel): void {
    $calendarApi = $this->createMock(CalendarApiService::class);
    $calendarApi->method('getDayData')->willReturn([
      'saints' => [
        ['id' => '1583', 'name' => $name, 'typeId' => $typeId, 'displayTypeId' => 101],
        ['id' => '1582', 'name' => 'Память блаженной Марии Дивеевской', 'typeId' => 19],
      ],
    ]);
    $calendarApi->method('getHymnographyByIds')->willReturn([
      '1583' => [
        'hagiography' => [
          'short' => ['type' => $type, 'texts' => ['ru' => 'Краткий текст']],
          'full' => ['type' => $type, 'texts' => ['ru' => 'Подробный текст', 'en' => 'History or life']],
        ],
      ],
    ]);
    $calendarApi->method('cacheTag')->willReturn('orthodox_calendar:data');
    $policy = $this->createMock(SaintPagePublicationPolicy::class);
    $policy->method('requestCanViewSaintPage')->willReturn(TRUE);
    $policy->method('hasMeaningfulContent')->willReturn(TRUE);
    $controller = new CalendarSaintController(
      $this->createPayloadBuilder($calendarApi, $policy, $this->createMock(IconRenderResolver::class)),
      $this->createUrlGenerator(),
      $this->createLanguageManager(),
    );

    $build = $controller->view('2026', '09', '08', '1583');
    $this->assertSame($section, $build['#hagiography_labels']['section']);
    if (str_contains($name, 'икн.') || str_contains($name, 'Б.М.')) {
      $this->assertFalse($build['#saint']['is_theotokos_icon']);
      $this->assertSame('Память блаженной Марии Дивеевской', $build['#saint']['next']['name']);
    }
    $this->assertSame($shortLabel, $build['#hagiography_short_items'][0]['summary_label']);
    $this->assertSame($fullLabel, $build['#hagiography_full_items'][0]['summary_label']);
    $this->assertSame($type === 'history' ? 'Detailed History' : 'Full Life', $build['#hagiography_full_items'][1]['summary_label']);
  }

  /**
   * Provides icon, feast, event, and life cases, including API abbreviations.
   *
   * @return array<string, array{int, string, string, string, string, string}>
   *   Narrative heading cases keyed by description.
   */
  public static function narrativeHeadingCases(): array {
    $history = ['Brief History', 'Detailed History'];
    return [
      'Vladimir icon abbreviation' => [
        4,
        'Сретение икн. Б.М. Владимирской в память чудесного спасения Москвы от нашествия Тамерлана (1395)',
        'history',
        'History of the icon',
        ...$history,
      ],
      'spaced abbreviation' => [4, 'Сретение икн. Б. М. Владимирской', 'history', 'History of the icon', ...$history],
      'abbreviated icon only' => [
        4,
        'Сретение икн. Божией Матери Владимирской',
        'history',
        'History of the icon',
        ...$history,
      ],
      'abbreviated Theotokos only' => [
        4,
        'Сретение иконы Б.М. Владимирской',
        'history',
        'History of the icon',
        ...$history,
      ],
      'canonical icon category' => [17, 'Псково-Печерская Умиление', 'history', 'History of the icon', ...$history],
      'full icon name' => [
        4,
        'Празднование Владимирской иконы Божией Матери',
        'history',
        'History of the icon',
        ...$history,
      ],
      'feast' => [3, 'Рождество Пресвятой Богородицы', 'history', 'History of the feast', ...$history],
      'historical event category' => [101, 'Основание обители', 'history', 'History', ...$history],
      'legacy historical event' => [4, 'Память избавления города', 'history', 'History', ...$history],
      'icon word alone' => [4, 'История иконописца', 'history', 'History', ...$history],
      'Theotokos word alone' => [4, 'Богородицы ради', 'history', 'History', ...$history],
      'life' => [19, 'Память блаженной Марии Дивеевской', 'hagiography', 'Life', 'Short Life', 'Full Life'],
      'untyped life' => [4, 'Святитель', '', 'Life', 'Short Life', 'Full Life'],
    ];
  }

  /**
   * Verifies saint pages let other modules alter the build with page context.
   */
  public function testViewInvokesPageBuildAlter(): void {
    $calendarApi = $this->createMock(CalendarApiService::class);
    $calendarApi->method('getDayData')->willReturn([
      'saints' => [
        ['id' => '782', 'name' => 'Святитель Григорий Палама', 'typeId' => 18],
      ],
    ]);
    $calendarApi->method('getHymnographyByIds')->willReturn([
      '782' => ['hagiography' => ['short' => ['texts' => ['Архиепископ.']]]],
    ]);
    $calendarApi->method('cacheTag')->willReturn('orthodox_calendar:data');
    $policy = $this->createMock(SaintPagePublicationPolicy::class);
    $policy->method('requestCanViewSaintPage')->willReturn(TRUE);
    $policy->method('hasMeaningfulContent')->willReturn(TRUE);

    $captured = [];
    $moduleHandler = $this->createMock(ModuleHandlerInterface::class);
    $moduleHandler->expects($this->once())
      ->method('alter')
      ->willReturnCallback(static function (string $type, array $build, array $context) use (&$captured): void {
        $captured = ['type' => $type, 'build' => $build, 'context' => $context];
      });

    $controller = new CalendarSaintController(
      $this->createPayloadBuilder($calendarApi, $policy, $this->createMock(IconRenderResolver::class)),
      $this->createUrlGenerator(),
      $this->createLanguageManager(),
      $moduleHandler,
    );
    $controller->view('2026', '03', '18', '782');

    $this->assertSame('orthodox_calendar_page_build', $captured['type']);
    $this->assertSame('orthodox_calendar_saint', $captured['build']['#theme']);
    $this->assertSame('saint', $captured['context']['page']);
    $this->assertSame(['2026', '03', '18'], [
      $captured['context']['year'],
      $captured['context']['month'],
      $captured['context']['day'],
    ]);
    $this->assertSame('Святитель Григорий Палама', $captured['context']['payload']['metadata_saint']['name']);
  }

  /**
   * Normalizes one hagiography HTML value through the current normalizer.
   */
  private function normalizeHagiographyHtml(string $html): string {
    $normalizer = new SaintHagiographyNormalizer();
    $items = $normalizer->normalizeVariants([
      'texts' => [
        'ru' => $html,
      ],
    ]);

    return $items[0]['text'] ?? '';
  }

  /**
   * Creates the shared saint payload builder.
   */
  private function createPayloadBuilder(
    CalendarApiService $calendarApi,
    SaintPagePublicationPolicy $publicationPolicy,
    IconRenderResolver $iconRenderResolver,
  ): SaintPagePayloadBuilder {
    return new SaintPagePayloadBuilder(
      $calendarApi,
      $publicationPolicy,
      new SaintHagiographyLabelResolver(),
      $iconRenderResolver,
      new SaintPageUrlBuilder($this->createUrlGenerator()),
      $this->createUrlGenerator(),
      $this->createConfigFactory(),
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
        $query = $options['query'] ?? [];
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
          'orthodox_calendar.day_saints' => sprintf(
            '/api/orthodox-calendar/day/%s/%s/%s/saints%s',
            $parameters['year'],
            $parameters['month'],
            $parameters['day'],
            $query === [] ? '' : '?' . http_build_query($query),
          ),
          'orthodox_calendar.icon_proxy' => sprintf(
            '/api/orthodox-calendar/proxy/icon/%s/%s/%s',
            $parameters['source_id'],
            $parameters['file_id'],
            $parameters['extension'],
          ),
          default => '/generated-url',
        };

        return empty($options['absolute']) ? $path : 'https://example.test' . $path;
      });

    return $urlGenerator;
  }

  /**
   * Creates a language manager for language-aware route generation.
   */
  private function createLanguageManager(): LanguageManagerInterface {
    $language = $this->createMock(LanguageInterface::class);
    $language->method('getId')->willReturn('ru');

    $languageManager = $this->createMock(LanguageManagerInterface::class);
    $languageManager->method('getCurrentLanguage')->willReturn($language);

    return $languageManager;
  }

}
