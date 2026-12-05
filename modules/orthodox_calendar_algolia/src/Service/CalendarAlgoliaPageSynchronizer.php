<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar_algolia\Service;

/**
 * Synchronizes collected page descriptors with Algolia and manifest state.
 */
final class CalendarAlgoliaPageSynchronizer {

  /**
   * Creates a new page synchronizer.
   */
  public function __construct(
    private readonly CalendarAlgoliaStateRepositoryInterface $repository,
    private readonly AlgoliaClientInterface $algoliaClient,
  ) {}

  /**
   * Synchronizes pages and removes stale manifest rows.
   *
   * @param array<int, array<string, mixed>> $pages
   *   Collected page manifests with documents.
   * @param int $timestamp
   *   Seen-at timestamp.
   */
  public function syncPages(array $pages, int $timestamp): void {
    $existing = $this->repository->loadAllByPageKey();
    $seenPageKeys = $this->savePages($pages, $timestamp, $existing);
    $this->deleteMissingPages($existing, $seenPageKeys);
  }

  /**
   * Synchronizes pages without deleting stale manifest rows.
   *
   * @param array<int, array<string, mixed>> $pages
   *   Collected page manifests with documents.
   * @param int $timestamp
   *   Seen-at timestamp.
   */
  public function syncPagesWithoutDeleting(array $pages, int $timestamp): void {
    $this->savePages($pages, $timestamp, $this->repository->loadAllByPageKey());
  }

  /**
   * Synchronizes pages and removes stale rows inside the provided scope.
   *
   * @param array<int, array<string, mixed>> $pages
   *   Collected page manifests with documents.
   * @param int $timestamp
   *   Seen-at timestamp.
   * @param array<int, string> $scopePageKeys
   *   Full page-key scope for stale detection.
   */
  public function syncScopedPages(array $pages, int $timestamp, array $scopePageKeys): void {
    $existing = $this->repository->loadAllByPageKey();
    $this->savePages($pages, $timestamp, $existing);
    $this->deleteMissingPages($existing, array_fill_keys($scopePageKeys, TRUE));
  }

  /**
   * Saves changed pages and updates manifest rows.
   *
   * @param array<int, array<string, mixed>> $pages
   *   Collected page manifests with documents.
   * @param int $timestamp
   *   Seen-at timestamp.
   * @param array<string, array<string, mixed>> $existing
   *   Existing manifest rows keyed by page key.
   *
   * @return array<string, bool>
   *   Seen page keys.
   */
  private function savePages(array $pages, int $timestamp, array $existing): array {
    $seenPageKeys = [];
    foreach ($pages as $page) {
      $pageKey = (string) $page['page_key'];
      $seenPageKeys[$pageKey] = TRUE;
      $this->savePage($page, $pageKey, $timestamp, $existing[$pageKey] ?? NULL);
    }

    return $seenPageKeys;
  }

  /**
   * Saves one changed page and manifest row.
   */
  private function savePage(array $page, string $pageKey, int $timestamp, ?array $stored): void {
    $objectIds = array_values(array_map(
      static fn (array $document): string => (string) $document['objectID'],
      $page['documents'] ?? []
    ));

    if ($stored === NULL || $stored['content_hash'] !== $page['content_hash']) {
      $this->replaceObjects($page['documents'] ?? [], $stored['object_ids'] ?? []);
    }

    $this->repository->save([
      'page_key' => $pageKey,
      'content_hash' => (string) $page['content_hash'],
      'object_ids' => $objectIds,
      'doc_type' => (string) $page['doc_type'],
      'route_path' => (string) $page['route_path'],
      'source_date' => (string) $page['source_date'],
      'saint_id' => $page['saint_id'] !== NULL ? (string) $page['saint_id'] : NULL,
      'last_seen_at' => $timestamp,
    ]);
  }

  /**
   * Replaces stale Algolia objects with new ones.
   *
   * @param array<int, array<string, mixed>> $documents
   *   New Algolia documents.
   * @param array<int, string> $objectIds
   *   Existing object IDs.
   */
  private function replaceObjects(array $documents, array $objectIds): void {
    if ($objectIds !== []) {
      $this->algoliaClient->deleteObjects($objectIds);
    }
    if ($documents !== []) {
      $this->algoliaClient->saveObjects($documents);
    }
  }

  /**
   * Deletes manifest rows and objects missing from the valid scope.
   *
   * @param array<string, array<string, mixed>> $existing
   *   Existing manifest rows keyed by page key.
   * @param array<string, bool> $validPageKeys
   *   Valid page key map.
   */
  private function deleteMissingPages(array $existing, array $validPageKeys): void {
    foreach ($existing as $pageKey => $stored) {
      if (isset($validPageKeys[$pageKey])) {
        continue;
      }
      $this->deleteStoredPage($pageKey, $stored);
    }
  }

  /**
   * Deletes one stored page.
   */
  private function deleteStoredPage(string $pageKey, array $stored): void {
    if (!empty($stored['object_ids'])) {
      $this->algoliaClient->deleteObjects($stored['object_ids']);
    }
    $this->repository->delete($pageKey);
  }

}
