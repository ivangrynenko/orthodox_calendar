<?php

declare(strict_types=1);

namespace Drupal\Tests\orthodox_calendar_linked_readings\Unit\Service;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\GeneratedUrl;
use Drupal\Core\Routing\UrlGeneratorInterface;
use Drupal\node\NodeInterface;
use Drupal\orthodox_calendar_linked_readings\Service\LinkedReadingRepository;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests linked-reading repository cache metadata.
 */
#[CoversClass(LinkedReadingRepository::class)]
#[Group('orthodox_calendar_linked_readings')]
final class LinkedReadingRepositoryTest extends UnitTestCase {

  /**
   * Invalidates empty results when anonymous role access policy changes.
   */
  public function testEmptyResultDependsOnAnonymousRoleConfiguration(): void {
    $repository = new LinkedReadingRepository(
      $this->createMock(EntityTypeManagerInterface::class),
    );

    $result = $repository->findByCalendarIds([]);

    $this->assertContains(
      'config:user.role.anonymous',
      $result['cacheability']->getCacheTags(),
    );
  }

  /**
   * Ensures repeated field rows do not repeat one node within a group.
   */
  public function testRepeatedCalendarIdFieldRowsAppendNodeOnlyOncePerGroup(): void {
    $node = $this->createMock(NodeInterface::class);
    $node->method('getCacheContexts')->willReturn([]);
    $node->method('getCacheTags')->willReturn(['node:1']);
    $node->method('getCacheMaxAge')->willReturn(-1);
    $node->method('access')->willReturn(AccessResult::allowed());
    $node->method('bundle')->willReturn('book');
    $node->method('uuid')->willReturn('node-uuid');
    $node->method('label')->willReturn('Reading title');
    $node->method('id')->willReturn(1);

    $fieldItems = $this->createMock(FieldItemListInterface::class);
    $fieldItems->method('getValue')->willReturn([
      ['value' => '1512'],
      ['value' => '1512'],
      ['value' => 'easter'],
    ]);
    $node->method('get')->with('field_orthodox_calendar_ids')->willReturn($fieldItems);

    $query = $this->createMock(QueryInterface::class);
    $query->method('accessCheck')->willReturnSelf();
    $query->method('condition')->willReturnSelf();
    $query->method('sort')->willReturnSelf();
    $query->method('execute')->willReturn([1 => 1]);

    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('getQuery')->willReturn($query);
    $storage->method('loadMultiple')->with([1 => 1])->willReturn([1 => $node]);

    $entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $entityTypeManager->method('getStorage')->with('node')->willReturn($storage);

    $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
    $urlGenerator->method('generateFromRoute')->willReturn(
      (new GeneratedUrl())->setGeneratedUrl('https://example.com/node/1'),
    );
    $container = new ContainerBuilder();
    $container->set('url_generator', $urlGenerator);
    \Drupal::setContainer($container);

    $repository = new LinkedReadingRepository($entityTypeManager);

    $result = $repository->findByCalendarIds(['1512', 'easter']);

    $this->assertSame(['node-uuid'], array_column($result['groups'][0]['items'], 'id'));
    $this->assertSame(['node-uuid'], array_column($result['groups'][1]['items'], 'id'));
  }

}
