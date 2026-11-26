<?php

declare(strict_types=1);

namespace Drupal\Tests\orthodox_calendar_algolia\Unit\Service;

use Drupal\orthodox_calendar_algolia\Service\CalendarSearchTextBuilder;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the CalendarSearchTextBuilder service.
 */
#[CoversClass(CalendarSearchTextBuilder::class)]
#[Group('orthodox_calendar_algolia')]
final class CalendarSearchTextBuilderTest extends UnitTestCase {

  /**
   * Verifies day payloads become plain text search content.
   */
  public function testBuildDaySearchText(): void {
    $class = 'Drupal\\orthodox_calendar_algolia\\Service\\CalendarSearchTextBuilder';
    if (!class_exists($class)) {
      $this->fail('CalendarSearchTextBuilder service has not been implemented yet.');
    }

    $builder = new $class();
    $text = $builder->buildDaySearchText('15 марта 2026', [
      'dayOfWeek' => 'Воскресенье',
      'fasting' => [
        'description' => 'Поста нет',
        'allowedFood' => 'Разрешается вся пища',
      ],
      'events' => [
        ['name' => 'Неделя 2-я Великого поста'],
      ],
      'saints' => [
        ['name' => 'Святитель Григорий Палама'],
        ['name' => 'Преподобный Иоанн'],
      ],
      'icons_of_theotokos' => [
        ['name' => 'Икона Божией Матери'],
      ],
    ]);

    $this->assertStringContainsString('15 марта 2026', $text);
    $this->assertStringContainsString('Воскресенье', $text);
    $this->assertStringContainsString('Поста нет', $text);
    $this->assertStringContainsString('Разрешается вся пища', $text);
    $this->assertStringContainsString('Святитель Григорий Палама', $text);
    $this->assertStringContainsString('Икона Божией Матери', $text);
    $this->assertStringNotContainsString('<', $text);
  }

  /**
   * Verifies saint hymnography becomes searchable plain text.
   */
  public function testBuildSaintSearchText(): void {
    $class = 'Drupal\\orthodox_calendar_algolia\\Service\\CalendarSearchTextBuilder';
    if (!class_exists($class)) {
      $this->fail('CalendarSearchTextBuilder service has not been implemented yet.');
    }

    $builder = new $class();
    $text = $builder->buildSaintSearchText(
      'Святитель Григорий Палама',
      '15 марта 2026',
      [
        'troparia' => [
          ['text' => 'Свет православия, учитель Церкви'],
        ],
        'kontakia' => [
          ['text' => 'Священный орган богословия'],
        ],
        'prayers' => [
          ['text' => 'Моли Бога о нас'],
        ],
        'magnifications' => [
          ['text' => 'Величаем тя'],
        ],
        'hagiography' => [
          'short' => [
            'texts' => ['Архиепископ и защитник исихазма.'],
          ],
          'full' => [
            'texts' => ['Подробное житие святителя Григория Паламы.'],
          ],
        ],
      ]
    );

    $this->assertStringContainsString('Святитель Григорий Палама', $text);
    $this->assertStringContainsString('15 марта 2026', $text);
    $this->assertStringContainsString('Свет православия', $text);
    $this->assertStringContainsString('Величаем тя', $text);
    $this->assertStringContainsString('Подробное житие', $text);
  }

  /**
   * Verifies saint search text includes every list-based hagiography variant.
   */
  public function testBuildSaintSearchTextSupportsHagiographyVariantLists(): void {
    $class = 'Drupal\\orthodox_calendar_algolia\\Service\\CalendarSearchTextBuilder';
    if (!class_exists($class)) {
      $this->fail('CalendarSearchTextBuilder service has not been implemented yet.');
    }

    $builder = new $class();
    $text = $builder->buildSaintSearchText(
      'Свщмч. Авды, еп. Персидского (418) и мч. Вениамина диакн. (421)',
      '13 апреля 2026',
      [
        'hagiography' => [
          'short' => [
            [
              'texts' => [
                ['lang' => 'ru', 'value' => '<p>Краткое житие пары святых.</p>'],
              ],
            ],
          ],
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
      ]
    );

    $this->assertStringContainsString('Краткое житие пары святых.', $text);
    $this->assertStringContainsString('Первое полное житие.', $text);
    $this->assertStringContainsString('Второе полное житие.', $text);
  }

  /**
   * Verifies akathist/canon payloads become plain-text search content.
   */
  public function testBuildLiturgicalTextSearchText(): void {
    $class = 'Drupal\\orthodox_calendar_algolia\\Service\\CalendarSearchTextBuilder';
    if (!class_exists($class)) {
      $this->fail('CalendarSearchTextBuilder service has not been implemented yet.');
    }

    $builder = new $class();
    $text = $builder->buildLiturgicalTextSearchText(
      'Канон святому священномученику',
      'Священномученик Памфил',
      '16 февраля 2026',
      [
        'odes' => [
          [
            'items' => [
              ['html' => '<p>Тестовый ирмос канона.</p>'],
              ['html' => '<p>Тестовый тропарь канона.</p>'],
            ],
          ],
        ],
      ]
    );

    $this->assertStringContainsString('Канон святому священномученику', $text);
    $this->assertStringContainsString('Священномученик Памфил', $text);
    $this->assertStringContainsString('Тестовый ирмос канона.', $text);
    $this->assertStringNotContainsString('<p>', $text);
  }

}
