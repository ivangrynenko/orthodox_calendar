<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar_linked_readings\Service;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;

/**
 * Finds public Drupal readings linked to Calendar API item IDs.
 */
class LinkedReadingRepository {

  /**
   * Supported editorial content bundles.
   */
  private const BUNDLES = ['book', 'govcms_news_and_media', 'govcms_standard_page'];

  /**
   * Constructs the linked reading repository.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Gets ordered reading groups and their cacheability metadata.
   *
   * @param array<int, string> $calendarIds
   *   Normalized calendar IDs.
   *
   * @return array{groups: array<int, array{calendarId: string, items: array<int, array{id: string, title: string, url: string}>}>, cacheability: \Drupal\Core\Cache\CacheableMetadata}
   *   Ordered groups and cacheability metadata.
   *
   * @SuppressWarnings(PHPMD.CyclomaticComplexity)
   * @SuppressWarnings(PHPMD.NPathComplexity)
   * @SuppressWarnings(PHPMD.StaticAccess)
   */
  public function findByCalendarIds(array $calendarIds): array {
    $groups = [];
    foreach ($calendarIds as $calendarId) {
      $groups[$calendarId] = [
        'calendarId' => $calendarId,
        'items' => [],
      ];
    }

    $cacheability = (new CacheableMetadata())
      ->setCacheTags(['node_list', 'config:user.role.anonymous'])
      ->setCacheMaxAge(3600);
    if ($calendarIds === []) {
      return ['groups' => [], 'cacheability' => $cacheability];
    }

    $storage = $this->entityTypeManager->getStorage('node');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('status', NodeInterface::PUBLISHED)
      ->condition('type', self::BUNDLES, 'IN')
      ->condition('field_orthodox_calendar_ids', $calendarIds, 'IN')
      ->sort('created', 'DESC')
      ->sort('title', 'ASC')
      ->sort('uuid', 'ASC')
      ->execute();
    if ($ids === []) {
      return ['groups' => array_values($groups), 'cacheability' => $cacheability];
    }

    /** @var \Drupal\node\NodeInterface[] $nodes */
    $nodes = $storage->loadMultiple($ids);
    foreach ($nodes as $node) {
      $cacheability->addCacheableDependency($node);
      $access = $node->access('view', new AnonymousUserSession(), TRUE);
      $accessCacheability = CacheableMetadata::createFromObject($access);
      $cacheability->setCacheTags(Cache::mergeTags(
        $cacheability->getCacheTags(),
        $accessCacheability->getCacheTags(),
      ));
      $cacheability->setCacheMaxAge(Cache::mergeMaxAges(
        $cacheability->getCacheMaxAge(),
        $accessCacheability->getCacheMaxAge(),
      ));
      if (!$access->isAllowed()) {
        continue;
      }
      if ($node->bundle() === 'govcms_news_and_media'
        && $node->hasField('field_skryt_iz_spiskov')
        && $node->get('field_skryt_iz_spiskov')->value === 'hide') {
        continue;
      }

      $item = [
        'id' => (string) $node->uuid(),
        'title' => (string) $node->label(),
        'url' => Url::fromRoute('entity.node.canonical', ['node' => $node->id()], ['absolute' => TRUE])->toString(),
      ];
      $matchedCalendarIds = [];
      foreach ($node->get('field_orthodox_calendar_ids')->getValue() as $value) {
        $calendarId = trim((string) ($value['value'] ?? ''));
        if (isset($groups[$calendarId]) && !isset($matchedCalendarIds[$calendarId])) {
          $matchedCalendarIds[$calendarId] = TRUE;
          $groups[$calendarId]['items'][] = $item;
        }
      }
    }

    return ['groups' => array_values($groups), 'cacheability' => $cacheability];
  }

}
