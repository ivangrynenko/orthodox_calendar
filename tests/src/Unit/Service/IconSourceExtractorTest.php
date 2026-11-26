<?php

declare(strict_types=1);

namespace Drupal\Tests\orthodox_calendar\Unit\Service;

use Drupal\orthodox_calendar\Service\IconSourceExtractor;
use Drupal\orthodox_calendar\Service\IconSourceType;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the IconSourceExtractor service.
 */
#[CoversClass(IconSourceExtractor::class)]
#[CoversMethod(IconSourceExtractor::class, 'extractSourceSnapshot')]
#[Group('orthodox_calendar')]
final class IconSourceExtractorTest extends UnitTestCase {

  /**
   * Keeps sources in the snapshot after their icons were removed.
   */
  public function testExtractSourceSnapshotIncludesSourcesWithRemovedIcons(): void {
    $extractor = new IconSourceExtractor();

    $this->assertSame([
      'theotokos_icon:theotokos-1' => [
        'source_type' => IconSourceType::THEOTOKOS_ICON,
        'source_id' => 'theotokos-1',
        'icons' => [
          0 => 'https://cdn.example/icons/theotokos.jpg',
        ],
      ],
      'saint:782' => [
        'source_type' => IconSourceType::SAINT,
        'source_id' => '782',
        'icons' => [
          0 => 'https://cdn.example/icons/saint-782-a.jpg',
          1 => 'https://cdn.example/icons/saint-782-b.jpg',
        ],
      ],
      'saint:783' => [
        'source_type' => IconSourceType::SAINT,
        'source_id' => '783',
        'icons' => [],
      ],
      'calendar_event:feast-1' => [
        'source_type' => IconSourceType::CALENDAR_EVENT,
        'source_id' => 'feast-1',
        'icons' => [
          0 => 'https://cdn.example/icons/feast-a.jpg',
          1 => 'https://cdn.example/icons/feast-b.jpg',
        ],
      ],
    ], $extractor->extractSourceSnapshot([
      'icons_of_theotokos' => [
        [
          'id' => 'theotokos-1',
          'icon_url' => 'https://cdn.example/icons/theotokos.jpg',
        ],
      ],
      'saints' => [
        [
          'id' => '782',
          'icon_url' => 'https://cdn.example/icons/saint-782-a.jpg',
          'icons' => [
            [
              'sortOrder' => 2,
              'url' => 'https://cdn.example/icons/saint-782-b.jpg',
            ],
          ],
        ],
        [
          'id' => '783',
          'name' => 'Saint with removed icons',
        ],
      ],
      'events' => [
        [
          'id' => 'feast-1',
          'kind' => 'feast',
          'icon_url' => 'https://cdn.example/icons/feast-a.jpg',
        ],
        [
          'id' => 'feast-1',
          'kind' => 'feast',
          'icons' => [
            [
              'sortOrder' => 2,
              'url' => 'https://cdn.example/icons/feast-b.jpg',
            ],
          ],
        ],
        [
          'id' => 'memorial-1',
          'kind' => 'memorial',
          'icon_url' => 'https://cdn.example/icons/memorial.jpg',
        ],
      ],
    ]));
  }

}
