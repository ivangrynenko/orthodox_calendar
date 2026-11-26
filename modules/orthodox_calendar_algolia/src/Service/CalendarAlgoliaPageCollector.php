<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar_algolia\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\orthodox_calendar\Service\CalendarApiService;
use Drupal\orthodox_calendar\Service\LiturgicalTextRowNormalizer;
use Drupal\orthodox_calendar\Service\SaintPagePublicationPolicy;

/**
 * Collects calendar page descriptors for Algolia sync.
 */
final class CalendarAlgoliaPageCollector {

  /**
   * Creates a new page collector.
   */
  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly CalendarApiService $calendarApi,
    private readonly SaintPagePublicationPolicy $saintPagePublicationPolicy,
    private readonly CalendarMetadataBuilder $metadataBuilder,
    private readonly CalendarSearchTextBuilder $searchTextBuilder,
    private readonly ?LiturgicalTextRowNormalizer $liturgicalTextRowNormalizer = NULL,
  ) {}

  /**
   * Collects page payloads for the configured indexing window.
   *
   * @return array<int, array<string, mixed>>
   *   Collected page descriptors.
   */
  public function collectPages(\DateTimeImmutable $asOf): array {
    $pages = [];
    foreach ($this->getYearsToIndex($asOf) as $year) {
      $pages = [...$pages, ...$this->collectYearPages($year)];
    }

    return $pages;
  }

  /**
   * Collects page payloads for one year.
   *
   * @return array<int, array<string, mixed>>
   *   Collected page descriptors.
   */
  private function collectYearPages(int $year): array {
    $pages = [];
    for ($month = 1; $month <= 12; $month++) {
      $pages = [...$pages, ...$this->collectMonthPages($year, $month)];
    }

    return $pages;
  }

  /**
   * Collects page payloads for one month.
   *
   * @return array<int, array<string, mixed>>
   *   Collected page descriptors.
   */
  private function collectMonthPages(int $year, int $month): array {
    $monthData = $this->calendarApi->getCachedMonthData($year, $month);
    if (!is_array($monthData) || $monthData === []) {
      return [];
    }

    ksort($monthData);
    $pages = [];
    foreach ($monthData as $dateKey => $dayData) {
      $pages = [...$pages, ...$this->collectDayPages((string) $dateKey, $dayData)];
    }

    return $pages;
  }

  /**
   * Collects page payloads for one day.
   *
   * @return array<int, array<string, mixed>>
   *   Collected page descriptors.
   */
  private function collectDayPages(string $dateKey, mixed $dayData): array {
    if (!is_array($dayData) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateKey)) {
      return [];
    }

    [$year, $month, $day] = explode('-', $dateKey);
    $dayPage = $this->buildDayPage($year, $month, $day, $dayData, $dateKey);

    return [
      $dayPage,
      ...$this->collectSaintPages($year, $month, $day, $dayData, $dateKey, (int) $dayPage['published_timestamp']),
    ];
  }

  /**
   * Builds one day page descriptor.
   *
   * @return array<string, mixed>
   *   Page descriptor.
   */
  private function buildDayPage(string $year, string $month, string $day, array $dayData, string $dateKey): array {
    $metadata = $this->metadataBuilder->buildDayMetadata($year, $month, $day, $dayData);
    $text = $this->searchTextBuilder->buildDaySearchText($metadata['title'], $dayData);
    $timestamp = $this->buildPublishedTimestamp($year, $month, $day);
    $documents = $this->getConfiguredDocumentBuilder()->buildDayDocuments($metadata, $text, $timestamp);

    return [
      'page_key' => $documents[0]['nid'],
      'content_hash' => $this->buildContentHash($metadata, $text),
      'doc_type' => 'day',
      'route_path' => $metadata['path'],
      'source_date' => $dateKey,
      'saint_id' => NULL,
      'documents' => $documents,
      'published_timestamp' => $timestamp,
    ];
  }

  /**
   * Collects saint page descriptors for one day.
   *
   * @return array<int, array<string, mixed>>
   *   Saint page descriptors.
   */
  private function collectSaintPages(string $year, string $month, string $day, array $dayData, string $dateKey, int $timestamp): array {
    if (!$this->isSaintIndexingEnabled()) {
      return [];
    }

    $saintIds = $this->extractSaintIds($dayData);
    if ($saintIds === []) {
      return [];
    }

    $hymnographyById = $this->calendarApi->getCachedHymnographyByIds($saintIds);
    $akathistsById = $this->calendarApi->getAkathistsByIds($saintIds);
    $canonsById = $this->calendarApi->getCanonsByIds($saintIds);
    $pages = [];
    foreach (($dayData['saints'] ?? []) as $saint) {
      $page = $this->buildSaintPage($year, $month, $day, $saint, $hymnographyById, $dateKey, $timestamp);
      if ($page !== NULL) {
        $pages[] = $page;
      }
      $pages = [
        ...$pages,
        ...$this->buildLiturgicalTextPages($year, $month, $day, $saint, $akathistsById, $canonsById, $dateKey, $timestamp),
      ];
    }

    return $pages;
  }

  /**
   * Builds one saint page descriptor.
   *
   * @return array<string, mixed>|null
   *   Page descriptor, or NULL when unavailable.
   */
  private function buildSaintPage(string $year, string $month, string $day, mixed $saint, array $hymnographyById, string $dateKey, int $timestamp): ?array {
    if (!is_array($saint)) {
      return NULL;
    }

    $saintId = trim((string) ($saint['id'] ?? ''));
    $hymnography = is_array($hymnographyById[$saintId] ?? NULL) ? $hymnographyById[$saintId] : [];
    if ($saintId === '' || !$this->saintPagePublicationPolicy->hasMeaningfulContent($hymnography)) {
      return NULL;
    }

    $metadata = $this->metadataBuilder->buildSaintMetadata($year, $month, $day, $saint, $hymnography);
    $text = $this->searchTextBuilder->buildSaintSearchText($metadata['title'], $this->metadataBuilder->buildDayMetadata($year, $month, $day, [])['title'], $hymnography);
    $documents = $this->getConfiguredDocumentBuilder()->buildSaintDocuments($metadata, $text, $timestamp, $saintId);

    return [
      'page_key' => $documents[0]['nid'],
      'content_hash' => $this->buildContentHash($metadata, $text),
      'doc_type' => 'saint',
      'route_path' => $metadata['path'],
      'source_date' => $dateKey,
      'saint_id' => $saintId,
      'documents' => $documents,
    ];
  }

  /**
   * Builds akathist/canon page descriptors for one saint.
   *
   * @return array<int, array<string, mixed>>
   *   Page descriptors.
   */
  private function buildLiturgicalTextPages(
    string $year,
    string $month,
    string $day,
    mixed $saint,
    array $akathistsById,
    array $canonsById,
    string $dateKey,
    int $timestamp,
  ): array {
    if (!is_array($saint)) {
      return [];
    }

    $saintId = trim((string) ($saint['id'] ?? ''));
    if ($saintId === '') {
      return [];
    }

    $pages = [];
    $pages = [
      ...$pages,
      ...$this->buildLiturgicalTextPagesForType($year, $month, $day, $saint, 'akathist', $akathistsById[$saintId]['akathists'] ?? [], $dateKey, $timestamp),
      ...$this->buildLiturgicalTextPagesForType($year, $month, $day, $saint, 'canon', $canonsById[$saintId]['canons'] ?? [], $dateKey, $timestamp),
    ];

    return $pages;
  }

  /**
   * Builds page descriptors for one liturgical text type.
   *
   * @return array<int, array<string, mixed>>
   *   Page descriptors.
   */
  private function buildLiturgicalTextPagesForType(
    string $year,
    string $month,
    string $day,
    array $saint,
    string $textType,
    mixed $texts,
    string $dateKey,
    int $timestamp,
  ): array {
    if (!is_array($texts)) {
      return [];
    }

    $saintId = trim((string) ($saint['id'] ?? ''));
    $saintName = trim((string) ($saint['name'] ?? ''));
    $dayTitle = $this->metadataBuilder->buildDayMetadata($year, $month, $day, [])['title'];
    $pages = [];

    $isList = array_is_list($texts);
    foreach ($texts as $index => $text) {
      if (!is_array($text) || !$this->getLiturgicalTextRowNormalizer()->hasContent($text, $textType)) {
        continue;
      }

      $textNumber = (string) $this->getLiturgicalTextRowNormalizer()->normalizeNumber($text, $index, $isList);
      $normalizedText = [
        'id' => $saintId,
        'name' => $saintName,
        'number' => $textNumber,
        'title' => trim((string) ($text['title'] ?? '')),
        'label' => $textType === 'canon' ? 'Канон' : 'Акафист',
        'content_surface' => $textType,
      ];
      $metadata = $this->metadataBuilder->buildLiturgicalTextMetadata($year, $month, $day, [
        'id' => $saintId,
        'name' => $saintName,
      ], $normalizedText, $text);
      $body = $this->searchTextBuilder->buildLiturgicalTextSearchText($metadata['title'], $saintName, $dayTitle, $text);
      $documents = $this->getConfiguredDocumentBuilder()->buildLiturgicalTextDocuments($metadata, $body, $timestamp, $saintId, $textType, $textNumber);

      $pages[] = [
        'page_key' => $documents[0]['nid'],
        'content_hash' => $this->buildContentHash($metadata, $body),
        'doc_type' => $textType,
        'route_path' => $metadata['path'],
        'source_date' => $dateKey,
        'saint_id' => $saintId,
        'documents' => $documents,
      ];
    }

    return $pages;
  }

  /**
   * Extracts saint IDs from day data.
   *
   * @return array<int, string>
   *   Saint IDs.
   */
  private function extractSaintIds(array $dayData): array {
    return array_values(array_filter(array_map(
      static fn (mixed $saint): string => is_array($saint) ? trim((string) ($saint['id'] ?? '')) : '',
      $dayData['saints'] ?? []
    )));
  }

  /**
   * Returns the configured indexing years.
   *
   * @return array<int, int>
   *   Year list.
   */
  private function getYearsToIndex(\DateTimeImmutable $asOf): array {
    $year = (int) $asOf->format('Y');
    $years = [$year];

    if ((int) $asOf->format('n') >= 11) {
      $years[] = $year + 1;
    }

    return $years;
  }

  /**
   * Builds a stable content hash from metadata and text.
   *
   * @param array<string, string> $metadata
   *   Metadata array.
   * @param string $fullText
   *   Plain-text page body used for indexing.
   */
  private function buildContentHash(array $metadata, string $fullText): string {
    return hash('sha256', json_encode([
      'metadata' => $metadata,
      'body' => $fullText,
    ], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));
  }

  /**
   * Returns the shared liturgical text row normalizer.
   */
  private function getLiturgicalTextRowNormalizer(): LiturgicalTextRowNormalizer {
    return $this->liturgicalTextRowNormalizer ?? new LiturgicalTextRowNormalizer();
  }

  /**
   * Builds the published timestamp for a calendar date in site timezone.
   */
  private function buildPublishedTimestamp(string $year, string $month, string $day): int {
    return (new \DateTimeImmutable(sprintf('%s-%s-%s 00:00:00', $year, $month, $day), $this->getSiteTimezone()))
      ->getTimestamp();
  }

  /**
   * Resolves the site timezone.
   */
  private function getSiteTimezone(): \DateTimeZone {
    $timezone = (string) ($this->configFactory->get('system.date')->get('timezone.default') ?: date_default_timezone_get());

    return new \DateTimeZone($timezone);
  }

  /**
   * Returns whether saint indexing is enabled.
   */
  private function isSaintIndexingEnabled(): bool {
    return (bool) $this->configFactory->get('orthodox_calendar_algolia.settings')->get('saint_indexing_enabled');
  }

  /**
   * Returns a document builder using the configured chunk size.
   */
  private function getConfiguredDocumentBuilder(): CalendarAlgoliaDocumentBuilder {
    $chunkLimit = max(100, (int) ($this->configFactory->get('orthodox_calendar_algolia.settings')->get('chunk_char_limit') ?? 950));

    return new CalendarAlgoliaDocumentBuilder($chunkLimit);
  }

}
