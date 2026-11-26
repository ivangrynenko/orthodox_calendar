<?php

declare(strict_types=1);

namespace Drupal\Tests\orthodox_calendar_algolia\Unit\Service;

use Drupal\orthodox_calendar_algolia\Service\CalendarAlgoliaDocumentBuilder;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the CalendarAlgoliaDocumentBuilder service.
 */
#[CoversClass(CalendarAlgoliaDocumentBuilder::class)]
#[Group('orthodox_calendar_algolia')]
final class CalendarAlgoliaDocumentBuilderTest extends UnitTestCase {

  /**
   * Verifies day documents are chunked with stable page keys.
   */
  public function testBuildDayDocuments(): void {
    $class = 'Drupal\\orthodox_calendar_algolia\\Service\\CalendarAlgoliaDocumentBuilder';
    if (!class_exists($class)) {
      $this->fail('CalendarAlgoliaDocumentBuilder service has not been implemented yet.');
    }

    $builder = new $class(80);
    $documents = $builder->buildDayDocuments(
      [
        'title' => '15 марта 2026',
        'description' => 'Святитель Григорий Палама и воскресное богослужение.',
        'summary' => 'Святитель Григорий Палама и воскресное богослужение.',
        'meta_description' => 'Святитель Григорий Палама и воскресное богослужение.',
        'og_description' => 'Святитель Григорий Палама и воскресное богослужение.',
        'path' => '/orthodox-calendar/2026/03/15',
      ],
      str_repeat('Первый абзац. ', 10) . "\n\n" . str_repeat('Второй абзац. ', 10),
      1773532800,
    );

    $this->assertGreaterThan(1, count($documents));
    $this->assertSame('oc:day:2026-03-15', $documents[0]['nid']);
    $this->assertSame('orthodox_calendar_day', $documents[0]['entity_type']);
    $this->assertSame('orthodox_calendar_day', $documents[0]['content_surface']);
    $this->assertSame('/orthodox-calendar/2026/03/15', $documents[0]['path']);
    $this->assertSame('Православный календарь', $documents[0]['legacy_author']);
    $this->assertSame(1773532800, $documents[0]['published_date']);
    $this->assertSame('oc:day:2026-03-15:0', $documents[0]['objectID']);
    $this->assertStringStartsWith('oc:day:2026-03-15:', (string) $documents[1]['objectID']);
  }

  /**
   * Verifies saint documents use saint-scoped page keys and chunk body text.
   */
  public function testBuildSaintDocuments(): void {
    $class = 'Drupal\\orthodox_calendar_algolia\\Service\\CalendarAlgoliaDocumentBuilder';
    if (!class_exists($class)) {
      $this->fail('CalendarAlgoliaDocumentBuilder service has not been implemented yet.');
    }

    $builder = new $class(60);
    $documents = $builder->buildSaintDocuments(
      [
        'title' => 'Святитель Григорий Палама',
        'description' => 'Житие и молитвы святителя Григория Паламы.',
        'summary' => 'Житие и молитвы святителя Григория Паламы.',
        'meta_description' => 'Житие и молитвы святителя Григория Паламы.',
        'og_description' => 'Житие и молитвы святителя Григория Паламы.',
        'path' => '/orthodox-calendar/2026/03/15/saint/gregory-palama',
      ],
      str_repeat('Житие святителя. ', 12),
      1773532800,
      'gregory-palama',
    );

    $this->assertGreaterThan(1, count($documents));
    $this->assertSame('oc:saint:2026-03-15:gregory-palama', $documents[0]['nid']);
    $this->assertSame('orthodox_calendar_saint', $documents[0]['entity_type']);
    $this->assertSame('saint_life', $documents[0]['content_surface']);
    $this->assertSame('Страница святого', $documents[0]['type']);
    $this->assertSame('oc:saint:2026-03-15:gregory-palama:0', $documents[0]['objectID']);
  }

  /**
   * Verifies akathist documents expose Russian facet labels through surfaces.
   */
  public function testBuildLiturgicalTextDocuments(): void {
    $class = 'Drupal\\orthodox_calendar_algolia\\Service\\CalendarAlgoliaDocumentBuilder';
    if (!class_exists($class)) {
      $this->fail('CalendarAlgoliaDocumentBuilder service has not been implemented yet.');
    }

    $builder = new $class(80);
    $documents = $builder->buildLiturgicalTextDocuments(
      [
        'title' => 'Акафист святителю Ермогену',
        'description' => 'Акафист святителю Ермогену.',
        'summary' => 'Акафист святителю Ермогену.',
        'meta_description' => 'Акафист святителю Ермогену.',
        'og_description' => 'Акафист святителю Ермогену.',
        'path' => '/orthodox-calendar/2026/03/02/saint/401/akathist/1',
      ],
      str_repeat('Радуйся, святителю. ', 12),
      1772409600,
      '401',
      'akathist',
      '1',
    );

    $this->assertSame('oc:akathist:2026-03-02:401:1', $documents[0]['nid']);
    $this->assertSame('orthodox_calendar_akathist', $documents[0]['entity_type']);
    $this->assertSame('akathist', $documents[0]['content_surface']);
    $this->assertSame('Акафист', $documents[0]['type']);
    $this->assertSame('oc:akathist:2026-03-02:401:1:0', $documents[0]['objectID']);
  }

}
