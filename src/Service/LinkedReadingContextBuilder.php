<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Service;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Database\DatabaseExceptionWrapper;
use Drupal\Core\Entity\EntityStorageException;
use Psr\Log\LoggerInterface;

/**
 * Builds linked-reading data for calendar and saint pages.
 */
final class LinkedReadingContextBuilder {

  /**
   * Constructs a linked-reading context builder.
   */
  public function __construct(
    private readonly CalendarItemIdCollector $calendarItemIdCollector,
    private readonly LinkedReadingRepository $linkedReadingRepository,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * Builds render-ready, non-empty reading groups for a calendar day.
   *
   * @param array<string, mixed> $dayData
   *   Calendar API day data.
   *
   * @return array{groups: array<int, array<string, mixed>>, cacheability: \Drupal\Core\Cache\CacheableMetadata}
   *   Reading groups and their cacheability metadata.
   */
  public function buildDayGroups(array $dayData): array {
    try {
      $result = $this->linkedReadingRepository->findByCalendarIds(
        $this->calendarItemIdCollector->collect($dayData),
      );
    }
    catch (EntityStorageException | DatabaseExceptionWrapper $exception) {
      $this->logger->warning('Unable to load linked readings for a calendar day: @message', ['@message' => $exception->getMessage()]);
      return $this->emptyResult();
    }

    return [
      'groups' => $this->buildNonEmptyGroups($result['groups'], $dayData),
      'cacheability' => $result['cacheability'],
    ];
  }

  /**
   * Adds linked reading groups and cacheability to a saint-page context.
   *
   * @param array<string, mixed> $context
   *   Base saint-page context.
   *
   * @return array<string, mixed>
   *   Context enriched with linked readings when they can be loaded.
   */
  public function addToSaintPageContext(array $context): array {
    try {
      $linkedReadings = $this->linkedReadingRepository->findByCalendarIds(
        array_map('strval', array_keys($context['saint_items_by_id'])),
      );
    }
    catch (EntityStorageException | DatabaseExceptionWrapper $exception) {
      $this->logger->warning('Unable to load linked readings for a saint page: @message', ['@message' => $exception->getMessage()]);
      return $context;
    }

    $context['linked_reading_groups'] = $linkedReadings['groups'];
    $cacheability = CacheableMetadata::createFromRenderArray(['#cache' => $context['cache']])
      ->merge($linkedReadings['cacheability']);
    $context['cache']['tags'] = $cacheability->getCacheTags();
    $context['cache']['contexts'] = $cacheability->getCacheContexts();
    $context['cache']['max-age'] = $cacheability->getCacheMaxAge();

    return $context;
  }

  /**
   * Creates the empty linked-reading result shape.
   *
   * @return array{groups: array<int, array<string, mixed>>, cacheability: \Drupal\Core\Cache\CacheableMetadata}
   *   Empty groups and cacheability metadata.
   */
  private function emptyResult(): array {
    return [
      'groups' => [],
      'cacheability' => new CacheableMetadata(),
    ];
  }

  /**
   * Removes empty groups and repeated node items from day results.
   *
   * @param array<int, array<string, mixed>> $groups
   *   Groups returned by the linked-reading repository.
   * @param array<string, mixed> $dayData
   *   Calendar API day data.
   *
   * @return array<int, array<string, mixed>>
   *   Render-ready reading groups.
   */
  private function buildNonEmptyGroups(array $groups, array $dayData): array {
    $labels = $this->buildLabels($dayData);
    $renderGroups = [];
    $seenItems = [];
    foreach ($groups as $group) {
      $items = [];
      foreach ($group['items'] as $item) {
        $uuid = (string) ($item['id'] ?? '');
        if ($uuid === '' || isset($seenItems[$uuid])) {
          continue;
        }
        $seenItems[$uuid] = TRUE;
        $items[] = $item;
      }
      if ($items === []) {
        continue;
      }
      $group['items'] = $items;
      $group['label'] = $labels[$group['calendarId']] ?? $group['calendarId'];
      $renderGroups[] = $group;
    }

    return $renderGroups;
  }

  /**
   * Builds first-available display labels keyed by calendar item ID.
   *
   * @param array<string, mixed> $dayData
   *   Calendar API day data.
   *
   * @return array<string, string>
   *   Labels keyed by calendar item ID.
   */
  private function buildLabels(array $dayData): array {
    $labels = [];
    foreach (['saints', 'events'] as $collection) {
      foreach ($dayData[$collection] ?? [] as $item) {
        if (!is_array($item)) {
          continue;
        }
        $id = trim((string) ($item['id'] ?? ''));
        $label = trim((string) ($item['name'] ?? $item['title'] ?? $item['label'] ?? ''));
        if ($id !== '' && $label !== '' && !isset($labels[$id])) {
          $labels[$id] = $label;
        }
      }
    }

    return $labels;
  }

}
