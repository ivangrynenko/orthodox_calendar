<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar_algolia\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\State\StateInterface;
use Drupal\orthodox_calendar\Service\CalendarApiService;
use Drupal\orthodox_calendar\Service\SaintPagePublicationPolicy;

/**
 * Applies incremental Algolia updates for calendar pages.
 */
final class CalendarAlgoliaSyncManager {

  private const CRON_OFFSET_STATE_KEY = 'orthodox_calendar_algolia.batch_offset';

  /**
   * Creates a new sync manager.
   *
   * @SuppressWarnings(PHPMD.CyclomaticComplexity)
   * @SuppressWarnings(PHPMD.NPathComplexity)
   */
  public function __construct(
    CalendarAlgoliaPageSynchronizer|CalendarAlgoliaStateRepositoryInterface $pageSynchronizer,
    CalendarAlgoliaPageCollector|AlgoliaClientInterface $pageCollector,
    ?ConfigFactoryInterface $configFactory = NULL,
    mixed $time = NULL,
    mixed $state = NULL,
    mixed ...$legacyDependencies,
  ) {
    $collector = $pageCollector instanceof CalendarAlgoliaPageCollector ? $pageCollector : NULL;
    $this->pageSynchronizer = $this->resolvePageSynchronizer($pageSynchronizer, $pageCollector);

    if (
      $collector === NULL
      && $configFactory !== NULL
      && $time instanceof CalendarApiService
      && $state instanceof SaintPagePublicationPolicy
      && ($legacyDependencies[0] ?? NULL) instanceof CalendarMetadataBuilder
      && ($legacyDependencies[1] ?? NULL) instanceof CalendarSearchTextBuilder
    ) {
      $collector = new CalendarAlgoliaPageCollector(
        $configFactory,
        $time,
        $state,
        $legacyDependencies[0],
        $legacyDependencies[1],
      );
    }
    $this->pageCollector = $collector;
    $this->configFactory = $configFactory;
    $this->time = $time instanceof TimeInterface
      ? $time
      : (($legacyDependencies[3] ?? NULL) instanceof TimeInterface ? $legacyDependencies[3] : NULL);
    $this->state = $state instanceof StateInterface
      ? $state
      : (($legacyDependencies[4] ?? NULL) instanceof StateInterface ? $legacyDependencies[4] : NULL);
  }

  /**
   * Resolves the synchronizer from current or legacy constructor arguments.
   */
  private function resolvePageSynchronizer(
    CalendarAlgoliaPageSynchronizer|CalendarAlgoliaStateRepositoryInterface $pageSynchronizer,
    CalendarAlgoliaPageCollector|AlgoliaClientInterface $pageCollector,
  ): CalendarAlgoliaPageSynchronizer {
    if ($pageSynchronizer instanceof CalendarAlgoliaPageSynchronizer) {
      return $pageSynchronizer;
    }

    if ($pageCollector instanceof AlgoliaClientInterface) {
      return new CalendarAlgoliaPageSynchronizer($pageSynchronizer, $pageCollector);
    }

    throw new \InvalidArgumentException('An Algolia client is required when constructing the legacy sync manager.');
  }

  /**
   * Synchronizes Algolia page state.
   */
  private readonly CalendarAlgoliaPageSynchronizer $pageSynchronizer;

  /**
   * Collects Algolia page descriptors.
   */
  private readonly ?CalendarAlgoliaPageCollector $pageCollector;

  /**
   * Configuration factory.
   */
  private readonly ?ConfigFactoryInterface $configFactory;

  /**
   * Request time service.
   */
  private readonly ?TimeInterface $time;

  /**
   * Drupal state service.
   */
  private readonly ?StateInterface $state;

  /**
   * Cron entry point for the sync manager.
   */
  public function runCron(): void {
    if (
      !$this->isEnabled()
    ) {
      return;
    }

    if ($this->time === NULL || $this->state === NULL || $this->configFactory === NULL) {
      return;
    }

    $now = (new \DateTimeImmutable('@' . $this->time->getCurrentTime()))
      ->setTimezone($this->getSiteTimezone());
    $pages = $this->collectPages($now);
    $limit = $this->getCronPageLimit();
    if ($pages === []) {
      // Skip destructive sync when no pages are collected — this may indicate
      // a transient cache miss rather than genuine removal of all content.
      $this->state->delete(self::CRON_OFFSET_STATE_KEY);
      return;
    }

    if ($limit === 0 || $limit >= count($pages)) {
      $this->state->delete(self::CRON_OFFSET_STATE_KEY);
      $this->syncPages($pages, $this->time->getCurrentTime());
      return;
    }

    $offset = max(0, min(
      (int) $this->state->get(self::CRON_OFFSET_STATE_KEY, 0),
      max(0, count($pages) - 1),
    ));
    $batch = array_slice($pages, $offset, $limit);
    $isFinalBatch = $offset + count($batch) >= count($pages);

    $this->syncScopedPages(
      $batch,
      $this->time->getCurrentTime(),
      array_map(
        static fn (array $page): string => (string) $page['page_key'],
        $pages,
      ),
    );

    if ($isFinalBatch) {
      $this->state->delete(self::CRON_OFFSET_STATE_KEY);
      return;
    }

    $this->state->set(self::CRON_OFFSET_STATE_KEY, $offset + count($batch));
  }

  /**
   * Collects page payloads for the configured indexing window.
   *
   * @return array<int, array<string, mixed>>
   *   Collected page descriptors.
   */
  public function collectPages(?\DateTimeImmutable $asOf = NULL): array {
    $asOf ??= new \DateTimeImmutable('now', $this->getSiteTimezone());
    return $this->pageCollector?->collectPages($asOf) ?? [];
  }

  /**
   * Synchronizes collected pages against stored manifest state.
   *
   * @param array<int, array<string, mixed>> $pages
   *   Collected page manifests with documents.
   * @param int|null $timestamp
   *   Optional "seen at" timestamp.
   * @param mixed $mode
   *   Legacy delete mode flag.
   * @param array<int, string>|null $scopePageKeys
   *   Optional stale-detection page key scope.
   */
  public function syncPages(array $pages, ?int $timestamp = NULL, mixed $mode = NULL, ?array $scopePageKeys = NULL): void {
    if ($mode === FALSE) {
      $this->syncPagesWithoutDeleting($pages, $timestamp);
      return;
    }

    if ($scopePageKeys !== NULL) {
      $this->syncScopedPages($pages, $timestamp, $scopePageKeys);
      return;
    }

    $this->pageSynchronizer->syncPages($pages, $timestamp ?? time());
  }

  /**
   * Synchronizes collected pages without deleting stale rows.
   *
   * @param array<int, array<string, mixed>> $pages
   *   Collected page manifests with documents.
   * @param int|null $timestamp
   *   Optional "seen at" timestamp.
   */
  public function syncPagesWithoutDeleting(array $pages, ?int $timestamp = NULL): void {
    $this->pageSynchronizer->syncPagesWithoutDeleting($pages, $timestamp ?? time());
  }

  /**
   * Synchronizes collected pages within an explicit stale-detection scope.
   *
   * @param array<int, array<string, mixed>> $pages
   *   Collected page manifests with documents.
   * @param int|null $timestamp
   *   Optional "seen at" timestamp.
   * @param array<int, string> $scopePageKeys
   *   Full page-key scope for stale detection.
   */
  public function syncScopedPages(array $pages, ?int $timestamp, array $scopePageKeys): void {
    $this->pageSynchronizer->syncScopedPages($pages, $timestamp ?? time(), $scopePageKeys);
  }

  /**
   * Resolves the site timezone.
   */
  private function getSiteTimezone(): \DateTimeZone {
    $timezone = (string) ($this->configFactory?->get('system.date')->get('timezone.default') ?: date_default_timezone_get());

    return new \DateTimeZone($timezone);
  }

  /**
   * Returns whether cron-driven sync is enabled.
   */
  private function isEnabled(): bool {
    return (bool) $this->configFactory?->get('orthodox_calendar_algolia.settings')->get('enabled');
  }

  /**
   * Returns the cron page limit.
   */
  private function getCronPageLimit(): int {
    return max(0, (int) ($this->configFactory?->get('orthodox_calendar_algolia.settings')->get('cron_page_limit') ?? 100));
  }

}
