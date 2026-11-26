<?php

declare(strict_types=1);

namespace Drupal\Tests\orthodox_calendar_linked_readings\Unit\Service;

use Drupal\orthodox_calendar_linked_readings\Service\CalendarItemIdCollector;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the calendar item ID collector.
 */
#[CoversClass(CalendarItemIdCollector::class)]
#[Group('orthodox_calendar_linked_readings')]
final class CalendarItemIdCollectorTest extends UnitTestCase {

  /**
   * Keeps API order while de-duplicating saint and event identifiers.
   */
  public function testCollectsSaintAndEventIdsInFirstSeenOrder(): void {
    $collector = new CalendarItemIdCollector();

    $this->assertSame(['1512', 'easter', 'palm_sunday'], $collector->collect([
      'saints' => [
        ['id' => '1512'],
        ['id' => ' easter '],
        ['id' => '1512'],
        ['name' => 'No ID'],
      ],
      'events' => [
        ['id' => 'palm_sunday'],
        ['id' => 'easter'],
        'invalid',
      ],
    ]));
  }

  /**
   * Keeps opaque identifiers case-sensitive.
   */
  public function testDoesNotCollapseDifferentlyCasedIds(): void {
    $collector = new CalendarItemIdCollector();

    $this->assertSame(['easter', 'EASTER'], $collector->collect([
      'events' => [
        ['id' => 'easter'],
        ['id' => 'EASTER'],
      ],
    ]));
  }

}
