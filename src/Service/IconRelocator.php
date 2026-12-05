<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Service;

use Drupal\Core\Cache\CacheTagsInvalidatorInterface;

/**
 * Moves stored icons to the paths the current path resolver builds.
 *
 * Older module versions stored icons under "{sourceId}-{delta}" directories.
 * The path resolver now appends a sha256 prefix of the source ID. The
 * downloader writes to the stored local_uri, so existing rows keep their old
 * paths until they are relocated here.
 */
class IconRelocator {

  /**
   * Constructs the relocator.
   */
  public function __construct(
    private readonly IconRegistryRepository $registryRepository,
    private readonly IconPathResolver $pathResolver,
    private readonly CacheTagsInvalidatorInterface $cacheTagsInvalidator,
  ) {}

  /**
   * Relocates registry rows whose stored path differs from the expected one.
   *
   * @param bool $apply
   *   FALSE to only report what would change.
   *
   * @return array{checked: int, unchanged: int, relocated: int, missing: int, failed: int, skipped: int}
   *   Row counts. "relocated" rows had their file moved (or would have);
   *   "missing" rows had no file at the old path and are marked
   *   missing_local so the next sync downloads them again; "skipped" rows
   *   have no valid local path for their remote URL.
   */
  public function relocate(bool $apply = FALSE): array {
    $counts = [
      'checked' => 0,
      'unchanged' => 0,
      'relocated' => 0,
      'missing' => 0,
      'failed' => 0,
      'skipped' => 0,
    ];

    foreach ($this->registryRepository->loadAllLocations() as $row) {
      $counts['checked']++;
      $result = $this->relocateRow($row, $apply);
      $counts[$result]++;
    }

    if ($apply && ($counts['relocated'] + $counts['missing']) > 0) {
      $this->cacheTagsInvalidator->invalidateTags([IconRegistryRepository::ICON_CACHE_TAG]);
    }

    return $counts;
  }

  /**
   * Relocates one registry row.
   *
   * @param array<string, mixed> $row
   *   Registry row location fields.
   * @param bool $apply
   *   FALSE to only report what would change.
   *
   * @return 'unchanged'|'relocated'|'missing'|'failed'|'skipped'
   *   The outcome key.
   */
  private function relocateRow(array $row, bool $apply): string {
    $sourceType = (string) $row['source_type'];
    $sourceId = (string) $row['source_id'];
    $iconDelta = (int) $row['icon_delta'];
    $currentUri = (string) ($row['local_uri'] ?? '');
    $expectedUri = $this->pathResolver->buildLocalUri($sourceType, $sourceId, $iconDelta, (string) ($row['remote_url'] ?? ''));

    if ($expectedUri === NULL) {
      return 'skipped';
    }
    if ($expectedUri === $currentUri) {
      return 'unchanged';
    }

    $hasFile = $this->pathResolver->fileExists($currentUri);
    if (!$apply) {
      return $hasFile ? 'relocated' : 'missing';
    }

    if ($hasFile && !$this->pathResolver->moveFile($currentUri, $expectedUri)) {
      return 'failed';
    }

    $this->registryRepository->updateLocation((int) $row['id'], $expectedUri, $this->pathResolver->buildRelativeUrl($expectedUri));
    if ($hasFile) {
      return 'relocated';
    }

    $this->registryRepository->markMissingLocal($sourceType, $sourceId, $iconDelta, 'Local file was missing during relocation.');
    return 'missing';
  }

}
