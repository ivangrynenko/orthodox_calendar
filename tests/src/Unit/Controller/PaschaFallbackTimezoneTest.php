<?php

declare(strict_types=1);

namespace Drupal\Tests\orthodox_calendar\Unit\Controller;

use Drupal\orthodox_calendar\Controller\EasterController;
use Drupal\orthodox_calendar\Controller\FastingCalendarController;
use Drupal\orthodox_calendar\Service\CalendarApiService;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Tests Pascha fallback date handling in controller helpers.
 */
#[CoversClass(EasterController::class)]
#[CoversClass(FastingCalendarController::class)]
#[Group('orthodox_calendar')]
final class PaschaFallbackTimezoneTest extends UnitTestCase {

  /**
   * Verifies fallback Pascha dates are constructed in the site timezone.
   */
  public function testPaschaFallbackPreservesCivilDateInWestOfUtcTimezone(): void {
    $calendarApi = $this->createMock(CalendarApiService::class);
    $controllers = [
      'great lent page' => new EasterController($calendarApi),
      'fasting calendar page' => new FastingCalendarController($calendarApi, new RequestStack()),
    ];

    foreach ($controllers as $label => $controller) {
      $method = new \ReflectionMethod($controller, 'calculateOrthodoxEasterGregorian');
      $timezone = new \DateTimeZone('America/New_York');

      $date = $method->invoke($controller, 2026, $timezone);

      $this->assertInstanceOf(\DateTimeImmutable::class, $date, $label);
      $this->assertSame('2026-04-12', $date->format('Y-m-d'), $label);
      $this->assertSame('00:00:00', $date->format('H:i:s'), $label);
      $this->assertSame('America/New_York', $date->getTimezone()->getName(), $label);
    }
  }

}
