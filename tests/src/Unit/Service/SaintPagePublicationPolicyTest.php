<?php

declare(strict_types=1);

namespace Drupal\Tests\orthodox_calendar\Unit\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\orthodox_calendar\Service\SaintPagePublicationPolicy;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the SaintPagePublicationPolicy service.
 */
#[CoversClass(SaintPagePublicationPolicy::class)]
#[Group('orthodox_calendar')]
final class SaintPagePublicationPolicyTest extends UnitTestCase {

  /**
   * Verifies multiple hagiography variants count as meaningful content.
   */
  public function testHasMeaningfulContentSupportsHagiographyVariantLists(): void {
    $policy = new SaintPagePublicationPolicy($this->createMock(ConfigFactoryInterface::class));

    $this->assertTrue($policy->hasMeaningfulContent([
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
    ]));
  }

}
