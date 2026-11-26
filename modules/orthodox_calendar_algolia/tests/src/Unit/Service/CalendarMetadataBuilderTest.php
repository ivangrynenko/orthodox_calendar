<?php

declare(strict_types=1);

namespace Drupal\Tests\orthodox_calendar_algolia\Unit\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Routing\UrlGeneratorInterface;
use Drupal\orthodox_calendar_algolia\Service\CalendarMetadataBuilder;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Tests the CalendarMetadataBuilder service.
 */
#[CoversClass(CalendarMetadataBuilder::class)]
#[Group('orthodox_calendar_algolia')]
final class CalendarMetadataBuilderTest extends UnitTestCase {

  /**
   * Verifies the calendar landing page has stable descriptive metadata.
   */
  public function testBuildLandingMetadata(): void {
    $class = 'Drupal\\orthodox_calendar_algolia\\Service\\CalendarMetadataBuilder';
    \Drupal::setContainer($this->createContainer());
    $builder = new $class($this->createConfigFactory(), $this->createUrlGenerator());

    $this->assertTrue(method_exists($builder, 'buildLandingMetadata'));
    $metadata = $builder->buildLandingMetadata();

    $this->assertSame('Православный календарь', $metadata['title']);
    $this->assertSame('/orthodox-calendar', $metadata['path']);
    $this->assertSame('https://example.test/orthodox-calendar', $metadata['canonical']);
    $this->assertSame('website', $metadata['og_type']);
    $this->assertStringContainsString('Православный календарь на каждый день', $metadata['description']);
  }

  /**
   * Verifies calendar metadata replaces standard Metatag attachments by key.
   */
  public function testHtmlHeadAttachmentsUseStandardMetatagKeys(): void {
    $class = 'Drupal\\orthodox_calendar_algolia\\Service\\CalendarMetadataBuilder';
    \Drupal::setContainer($this->createContainer());
    $builder = new $class($this->createConfigFactory(), $this->createUrlGenerator());
    $metadata = $builder->buildDayMetadata('2026', '03', '15', [
      'dayOfWeek' => 'Воскресенье',
    ]);

    $attachments = $builder->buildHtmlHeadAttachments($metadata);

    $this->assertSame('article', $attachments[2][0]['#attributes']['content']);
    $this->assertSame(
      [
        'canonical_url',
        'description',
        'og_type',
        'og_title',
        'og_description',
        'og_url',
        'twitter_cards_type',
        'twitter_cards_title',
        'twitter_cards_description',
      ],
      array_column($attachments, 1)
    );
  }

  /**
   * Verifies day metadata includes canonical, title and summary fields.
   */
  public function testBuildDayMetadata(): void {
    $class = 'Drupal\\orthodox_calendar_algolia\\Service\\CalendarMetadataBuilder';
    if (!class_exists($class)) {
      $this->fail('CalendarMetadataBuilder service has not been implemented yet.');
    }

    \Drupal::setContainer($this->createContainer());
    $builder = new $class($this->createConfigFactory(), $this->createUrlGenerator());

    $metadata = $builder->buildDayMetadata('2026', '03', '15', [
      'dayOfWeek' => 'Воскресенье',
      'fasting' => [
        'description' => 'Поста нет',
      ],
      'events' => [
        ['name' => 'Неделя 3-я Великого поста'],
        ['name' => 'Крестопоклонная неделя'],
      ],
      'saints' => [
        ['name' => 'Святитель Григорий Палама'],
        ['name' => 'Собор всех преподобных отцов'],
      ],
    ]);

    $this->assertSame('15 марта 2026', $metadata['title']);
    $this->assertSame('/orthodox-calendar/2026/03/15', $metadata['path']);
    $this->assertSame('https://example.test/orthodox-calendar/2026/03/15', $metadata['canonical']);
    $this->assertStringContainsString('Воскресенье', $metadata['description']);
    $this->assertStringContainsString('Святитель Григорий Палама', $metadata['description']);
    $this->assertSame($metadata['description'], $metadata['summary']);
    $this->assertSame($metadata['description'], $metadata['meta_description']);
    $this->assertSame($metadata['description'], $metadata['og_description']);
  }

  /**
   * Verifies saint metadata includes saint name and linked calendar date.
   */
  public function testBuildSaintMetadata(): void {
    $class = 'Drupal\\orthodox_calendar_algolia\\Service\\CalendarMetadataBuilder';
    if (!class_exists($class)) {
      $this->fail('CalendarMetadataBuilder service has not been implemented yet.');
    }

    \Drupal::setContainer($this->createContainer());
    $builder = new $class($this->createConfigFactory(), $this->createUrlGenerator());

    $metadata = $builder->buildSaintMetadata(
      '2026',
      '03',
      '15',
      [
        'id' => 'saint-123',
        'name' => 'Святитель Григорий Палама',
      ],
      [
        'troparia' => [
          ['text' => 'Свет православия, учитель Церкви'],
        ],
        'hagiography' => [
          'short' => [
            'texts' => [
              'Архиепископ Фессалоникийский и учитель умной молитвы.',
            ],
          ],
        ],
      ],
    );

    $this->assertSame('Святитель Григорий Палама', $metadata['title']);
    $this->assertSame('/orthodox-calendar/2026/03/15/saint/saint-123', $metadata['path']);
    $this->assertSame('https://example.test/orthodox-calendar/2026/03/15/saint/saint-123', $metadata['canonical']);
    $this->assertStringContainsString('15 марта 2026', $metadata['description']);
    $this->assertStringContainsString('Архиепископ Фессалоникийский', $metadata['description']);
  }

  /**
   * Verifies nested hagiography arrays are flattened into a safe summary.
   */
  public function testBuildSaintMetadataWithNestedHagiographyArrays(): void {
    $class = 'Drupal\\orthodox_calendar_algolia\\Service\\CalendarMetadataBuilder';
    if (!class_exists($class)) {
      $this->fail('CalendarMetadataBuilder service has not been implemented yet.');
    }

    \Drupal::setContainer($this->createContainer());
    $builder = new $class($this->createConfigFactory(), $this->createUrlGenerator());

    $metadata = $builder->buildSaintMetadata(
      '2026',
      '03',
      '15',
      [
        'id' => 'saint-123',
        'name' => 'Святитель Григорий Палама',
      ],
      [
        'hagiography' => [
          'short' => [
            'texts' => [
              [
                'text' => 'Архиепископ Фессалоникийский.',
                'source' => 'short',
              ],
            ],
          ],
        ],
      ],
    );

    $this->assertStringContainsString('Архиепископ Фессалоникийский.', $metadata['description']);
    $this->assertStringNotContainsString('Array', $metadata['description']);
  }

  /**
   * Verifies metadata descriptions are truncated to a search-safe size.
   */
  public function testBuildSaintMetadataTruncatesLongDescriptions(): void {
    $class = 'Drupal\\orthodox_calendar_algolia\\Service\\CalendarMetadataBuilder';
    if (!class_exists($class)) {
      $this->fail('CalendarMetadataBuilder service has not been implemented yet.');
    }

    \Drupal::setContainer($this->createContainer());
    $builder = new $class($this->createConfigFactory(), $this->createUrlGenerator());

    $metadata = $builder->buildSaintMetadata(
      '2026',
      '02',
      '28',
      [
        'id' => 'saint-456',
        'name' => 'Великомученик Феодор Тирон',
      ],
      [
        'hagiography' => [
          'short' => [
            'texts' => [
              str_repeat('Очень длинное житие святого. ', 30),
            ],
          ],
        ],
      ],
    );

    $this->assertLessThanOrEqual(300, mb_strlen($metadata['description']));
    $this->assertStringEndsWith('...', $metadata['description']);
  }

  /**
   * Verifies list-based hagiography variants still produce descriptions.
   */
  public function testBuildSaintMetadataWithVariantLists(): void {
    $class = 'Drupal\\orthodox_calendar_algolia\\Service\\CalendarMetadataBuilder';
    if (!class_exists($class)) {
      $this->fail('CalendarMetadataBuilder service has not been implemented yet.');
    }

    \Drupal::setContainer($this->createContainer());
    $builder = new $class($this->createConfigFactory(), $this->createUrlGenerator());

    $metadata = $builder->buildSaintMetadata(
      '2026',
      '04',
      '13',
      [
        'id' => '652',
        'name' => 'Свщмч. Авды, еп. Персидского (418) и мч. Вениамина диакн. (421)',
      ],
      [
        'hagiography' => [
          'full' => [
            [
              'texts' => [
                ['lang' => 'ru', 'value' => '<p>Первое полное житие.</p>'],
              ],
            ],
            [
              'texts' => [
                ['lang' => 'ru', 'value' => '<p>Второе полное житие.</p>'],
              ],
            ],
          ],
        ],
      ],
    );

    $this->assertStringContainsString('Первое полное житие.', $metadata['description']);
  }

  /**
   * Verifies akathist/canon metadata includes canonical and schema data.
   */
  public function testBuildLiturgicalTextMetadataAndJsonLd(): void {
    $class = 'Drupal\\orthodox_calendar_algolia\\Service\\CalendarMetadataBuilder';
    if (!class_exists($class)) {
      $this->fail('CalendarMetadataBuilder service has not been implemented yet.');
    }

    \Drupal::setContainer($this->createContainer());
    $builder = new $class($this->createConfigFactory(), $this->createUrlGenerator());

    $metadata = $builder->buildLiturgicalTextMetadata(
      '2026',
      '03',
      '02',
      [
        'id' => '401',
        'name' => 'Святитель Ермоген',
      ],
      [
        'number' => 1,
        'title' => 'Акафист святителю Ермогену',
        'label' => 'Акафист',
        'content_surface' => 'akathist',
      ],
      [
        'sections' => [
          ['html' => '<p>Радуйся, святителю Ермогене.</p>'],
        ],
      ],
    );
    $attachments = $builder->buildHtmlHeadAttachments($metadata, TRUE);
    $headMarkup = json_encode($attachments, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);

    $this->assertSame('/orthodox-calendar/2026/03/02/saint/401/akathist/1', $metadata['path']);
    $this->assertSame('https://example.test/orthodox-calendar/2026/03/02/saint/401/akathist/1', $metadata['canonical']);
    $this->assertSame('ru', $metadata['language']);
    $this->assertStringContainsString('Святитель Ермоген', $metadata['description']);
    $this->assertStringContainsString('og:type', $headMarkup);
    $this->assertStringContainsString('application/ld+json', $headMarkup);
    $this->assertStringContainsString('https://schema.org', $headMarkup);

    $cuMetadata = $builder->buildLiturgicalTextMetadata(
      '2026',
      '03',
      '02',
      [
        'id' => '401',
        'name' => 'Святитель Ермоген',
      ],
      [
        'number' => 1,
        'title' => 'Акафистъ святителю Ермогену',
        'label' => 'Акафист',
        'content_surface' => 'akathist',
      ],
      [
        'sections' => [
          ['html' => '<p>Радуйся, святителю Ермогене.</p>'],
        ],
      ],
      'cu',
    );
    $cuAttachments = $builder->buildHtmlHeadAttachments($cuMetadata, TRUE);
    $cuJsonLd = json_decode($cuAttachments[9][0]['#value'], TRUE, 512, \JSON_THROW_ON_ERROR);

    $this->assertSame('/orthodox-calendar/2026/03/02/saint/401/akathist/1?lang=cu', $cuMetadata['path']);
    $this->assertSame('https://example.test/orthodox-calendar/2026/03/02/saint/401/akathist/1?lang=cu', $cuMetadata['canonical']);
    $this->assertSame('cu', $cuMetadata['language']);
    $this->assertSame('cu', $cuJsonLd['inLanguage']);

    $enMetadata = $builder->buildLiturgicalTextMetadata(
      '2026',
      '03',
      '02',
      [
        'id' => '401',
        'name' => 'Saint Hermogenes',
      ],
      [
        'number' => 1,
        'title' => 'Akathist to Saint Hermogenes',
        'label' => 'Akathist',
        'content_surface' => 'akathist',
      ],
      [
        'sections' => [
          ['html' => '<p>Rejoice, holy hierarch Hermogenes.</p>'],
        ],
      ],
      'en',
    );

    $this->assertSame('Akathist to Saint Hermogenes', $enMetadata['title']);
    $this->assertSame('/orthodox-calendar/2026/03/02/saint/401/akathist/1?lang=en', $enMetadata['path']);
    $this->assertSame('en', $enMetadata['language']);
  }

  /**
   * Creates a Drupal container with config and routing services.
   */
  private function createContainer(): ContainerBuilder {
    $container = new ContainerBuilder();
    $container->set('config.factory', $this->createConfigFactory());
    $container->set('url_generator', $this->createUrlGenerator());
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
   * Creates a URL generator returning relative and absolute calendar routes.
   */
  private function createUrlGenerator(): UrlGeneratorInterface {
    $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
    $urlGenerator->method('generateFromRoute')
      ->willReturnCallback(static function (string $routeName, array $parameters = [], array $options = [], bool $collectBubbleableMetadata = FALSE): string {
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
          'orthodox_calendar.saint_liturgical_text' => sprintf(
            '/orthodox-calendar/%s/%s/%s/saint/%s/%s/%s',
            $parameters['year'],
            $parameters['month'],
            $parameters['day'],
            $parameters['saint_id'],
            $parameters['text_type'],
            $parameters['text_number'],
          ),
          default => '/generated-url',
        };

      if (!empty($options['query']) && is_array($options['query'])) {
        $path .= '?' . http_build_query($options['query'], '', '&', \PHP_QUERY_RFC3986);
      }

      if (!empty($options['absolute'])) {
        return 'https://example.test' . $path;
      }

      return $path;
      });

    return $urlGenerator;
  }

}
