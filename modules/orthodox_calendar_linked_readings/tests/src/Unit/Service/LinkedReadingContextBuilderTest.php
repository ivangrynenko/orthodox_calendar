<?php

declare(strict_types=1);

namespace Drupal\Tests\orthodox_calendar_linked_readings\Unit\Service;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Cache\Context\CacheContextsManager;
use Drupal\orthodox_calendar_linked_readings\Service\CalendarItemIdCollector;
use Drupal\orthodox_calendar_linked_readings\Service\LinkedReadingContextBuilder;
use Drupal\orthodox_calendar_linked_readings\Service\LinkedReadingRepository;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Tests linked-reading data prepared for calendar pages.
 */
#[CoversClass(LinkedReadingContextBuilder::class)]
#[Group('orthodox_calendar_linked_readings')]
final class LinkedReadingContextBuilderTest extends UnitTestCase {

  /**
   * Verifies day groups retain order and remove repeated Drupal nodes.
   */
  public function testBuildDayGroupsLabelsAndDeduplicatesItems(): void {
    $repository = $this->createMock(LinkedReadingRepository::class);
    $repository->expects($this->once())
      ->method('findByCalendarIds')
      ->with(['1512', 'easter'])
      ->willReturn([
        'groups' => [
          [
            'calendarId' => '1512',
            'items' => [
              ['id' => 'node-a', 'title' => 'Первое чтение', 'url' => '/node/a'],
            ],
          ],
          [
            'calendarId' => 'easter',
            'items' => [
              ['id' => 'node-a', 'title' => 'Первое чтение', 'url' => '/node/a'],
              ['id' => 'node-b', 'title' => 'Второе чтение', 'url' => '/node/b'],
            ],
          ],
        ],
        'cacheability' => (new CacheableMetadata())->setCacheTags(['node_list']),
      ]);
    $builder = new LinkedReadingContextBuilder(
      new CalendarItemIdCollector(),
      $repository,
      $this->createMock(LoggerInterface::class),
    );

    $result = $builder->buildDayGroups([
      'saints' => [
        ['id' => '1512', 'name' => 'Успение Богородицы'],
      ],
      'events' => [
        ['id' => 'easter', 'title' => 'Пасха'],
      ],
    ]);

    $this->assertSame(['Успение Богородицы', 'Пасха'], array_column($result['groups'], 'label'));
    $this->assertSame(['node-a'], array_column($result['groups'][0]['items'], 'id'));
    $this->assertSame(['node-b'], array_column($result['groups'][1]['items'], 'id'));
    $this->assertSame(['node_list'], $result['cacheability']->getCacheTags());
  }

  /**
   * Ensures changing linked readings can expire the rendered day page.
   */
  public function testAddToDayBuildMergesSectionAndCacheability(): void {
    $container = new ContainerBuilder();
    $cacheContextsManager = $this->createMock(CacheContextsManager::class);
    $cacheContextsManager->method('assertValidTokens')->willReturn(TRUE);
    $container->set('cache_contexts_manager', $cacheContextsManager);
    \Drupal::setContainer($container);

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
    $builder = new LinkedReadingContextBuilder(
      new CalendarItemIdCollector(),
      $repository,
      $this->createMock(LoggerInterface::class),
    );
    $build = [
      '#theme' => 'orthodox_calendar_day',
      '#additional_sections' => [],
      '#cache' => [
        'tags' => ['orthodox_calendar:data'],
        'contexts' => ['url.path'],
        'max-age' => 900,
      ],
    ];

    $builder->addToDayBuild($build, [
      'saints' => [['id' => '1512', 'name' => 'Успение Богородицы']],
    ]);

    $section = $build['#additional_sections']['linked_readings'];
    $this->assertSame('orthodox_calendar_linked_readings', $section['#theme']);
    $this->assertSame(['reading-1'], array_column($section['#groups'][0]['items'], 'id'));
    $this->assertSame('Reading for this day', $section['#title']->getUntranslatedString());
    $this->assertContains('node_list', $build['#cache']['tags']);
    $this->assertContains('orthodox_calendar:data', $build['#cache']['tags']);
    $this->assertContains('url.path', $build['#cache']['contexts']);
    $this->assertContains('user.permissions', $build['#cache']['contexts']);
    $this->assertSame(900, $build['#cache']['max-age']);
  }

  /**
   * Ensures saint-page cache metadata includes the linked-reading lifetime.
   */
  public function testAddToSaintPageContextMergesReadingCacheability(): void {
    $container = new ContainerBuilder();
    $cacheContextsManager = $this->createMock(CacheContextsManager::class);
    $cacheContextsManager->method('assertValidTokens')->willReturn(TRUE);
    $container->set('cache_contexts_manager', $cacheContextsManager);
    \Drupal::setContainer($container);

    $repository = $this->createMock(LinkedReadingRepository::class);
    $repository->expects($this->once())
      ->method('findByCalendarIds')
      ->with(['1512'])
      ->willReturn([
        'groups' => [['calendarId' => '1512', 'items' => [['id' => 'reading-1']]]],
        'cacheability' => (new CacheableMetadata())
          ->setCacheTags(['node_list'])
          ->setCacheContexts(['user.permissions'])
          ->setCacheMaxAge(3600),
      ]);
    $builder = new LinkedReadingContextBuilder(
      new CalendarItemIdCollector(),
      $repository,
      $this->createMock(LoggerInterface::class),
    );

    $context = $builder->addToSaintPageContext([
      'saint_items_by_id' => ['1512' => ['name' => 'Успение Богородицы']],
      'label_context_by_id' => ['1512' => 'feast'],
      'saint_sections' => [],
      'cache' => [
        'tags' => ['orthodox_calendar:data'],
        'max-age' => 86400,
      ],
    ]);

    $this->assertSame('reading-1', $context['linked_reading_groups'][0]['items'][0]['id']);
    $section = $context['saint_sections']['1512']['linked_readings'];
    $this->assertSame('orthodox_calendar_saint_linked_readings', $section['#theme']);
    $this->assertSame('reading-1', $section['#items'][0]['id']);
    $this->assertSame('Reading about the feast', $section['#label']->getUntranslatedString());
    $this->assertSame('orthodox-calendar-saint-readings-title-' . hash('sha256', '1512'), $section['#heading_id']);
    $this->assertContains('orthodox_calendar:data', $context['cache']['tags']);
    $this->assertContains('node_list', $context['cache']['tags']);
    $this->assertContains('user.permissions', $context['cache']['contexts']);
    $this->assertSame(3600, $context['cache']['max-age']);
  }

}
