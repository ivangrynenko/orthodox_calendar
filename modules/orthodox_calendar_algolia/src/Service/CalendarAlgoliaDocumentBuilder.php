<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar_algolia\Service;

/**
 * Builds chunked Algolia records for calendar pages.
 */
final class CalendarAlgoliaDocumentBuilder {

  private const LEGACY_AUTHOR = 'Православный календарь';
  private const DAY_CONTENT_SURFACE = 'orthodox_calendar_day';
  private const SAINT_CONTENT_SURFACE = 'saint_life';
  private const AKATHIST_CONTENT_SURFACE = 'akathist';
  private const CANON_CONTENT_SURFACE = 'canon';

  /**
   * Creates a new document builder.
   */
  public function __construct(
    private readonly int $chunkCharLimit = 950,
  ) {}

  /**
   * Builds Algolia day records.
   *
   * @param array<string, string> $metadata
   *   Metadata fields.
   * @param string $fullText
   *   Plain-text day page body.
   * @param int $publishedTimestamp
   *   Day timestamp in site timezone.
   *
   * @return array<int, array<string, int|string>>
   *   Algolia records.
   */
  public function buildDayDocuments(array $metadata, string $fullText, int $publishedTimestamp): array {
    $pageKey = $this->deriveDayPageKey($metadata['path'] ?? '');

    return $this->buildDocuments(
      $pageKey,
      'orthodox_calendar_day',
      'Календарный день',
      self::DAY_CONTENT_SURFACE,
      $metadata,
      $fullText,
      $publishedTimestamp,
    );
  }

  /**
   * Builds Algolia saint records.
   *
   * @param array<string, string> $metadata
   *   Metadata fields.
   * @param string $fullText
   *   Plain-text saint page body.
   * @param int $publishedTimestamp
   *   Day timestamp in site timezone.
   * @param string $saintId
   *   Opaque saint identifier.
   *
   * @return array<int, array<string, int|string>>
   *   Algolia records.
   */
  public function buildSaintDocuments(array $metadata, string $fullText, int $publishedTimestamp, string $saintId): array {
    $pageKey = $this->deriveSaintPageKey($metadata['path'] ?? '', $saintId);

    return $this->buildDocuments(
      $pageKey,
      'orthodox_calendar_saint',
      'Страница святого',
      self::SAINT_CONTENT_SURFACE,
      $metadata,
      $fullText,
      $publishedTimestamp,
    );
  }

  /**
   * Builds Algolia akathist/canon records.
   *
   * @param array<string, string> $metadata
   *   Metadata fields.
   * @param string $fullText
   *   Plain-text akathist/canon page body.
   * @param int $publishedTimestamp
   *   Day timestamp in site timezone.
   * @param string $saintId
   *   Opaque saint identifier.
   * @param string $textType
   *   Text type, akathist or canon.
   * @param string $textNumber
   *   API text number.
   *
   * @return array<int, array<string, int|string>>
   *   Algolia records.
   */
  public function buildLiturgicalTextDocuments(
    array $metadata,
    string $fullText,
    int $publishedTimestamp,
    string $saintId,
    string $textType,
    string $textNumber,
  ): array {
    $textType = $textType === 'canon' ? 'canon' : 'akathist';
    $pageKey = $this->deriveLiturgicalTextPageKey($metadata['path'] ?? '', $saintId, $textType, $textNumber);
    $typeLabel = $textType === 'canon' ? 'Канон' : 'Акафист';
    $contentSurface = $textType === 'canon'
      ? self::CANON_CONTENT_SURFACE
      : self::AKATHIST_CONTENT_SURFACE;

    return $this->buildDocuments(
      $pageKey,
      'orthodox_calendar_' . $textType,
      $typeLabel,
      $contentSurface,
      $metadata,
      $fullText,
      $publishedTimestamp,
    );
  }

  /**
   * Builds chunked records with shared metadata.
   *
   * @param string $pageKey
   *   Stable page key used for distinct/grouping.
   * @param string $entityType
   *   Search entity type label.
   * @param string $typeLabel
   *   Human-readable record type.
   * @param string $contentSurface
   *   Normalized surface label used for shared faceting.
   * @param array<string, string> $metadata
   *   Metadata fields.
   * @param string $fullText
   *   Plain-text body.
   * @param int $publishedTimestamp
   *   Day timestamp in site timezone.
   *
   * @return array<int, array<string, int|string>>
   *   Algolia records.
   */
  private function buildDocuments(
    string $pageKey,
    string $entityType,
    string $typeLabel,
    string $contentSurface,
    array $metadata,
    string $fullText,
    int $publishedTimestamp,
  ): array {
    $chunks = $this->chunkText($fullText);
    $records = [];

    foreach ($chunks as $index => $chunk) {
      $records[] = [
        'objectID' => $pageKey . ':' . $index,
        'nid' => $pageKey,
        'title' => $metadata['title'],
        'path' => $metadata['path'],
        'summary' => $metadata['summary'],
        'meta_description' => $metadata['meta_description'],
        'og_description' => $metadata['og_description'],
        'body' => $chunk,
        'entity_type' => $entityType,
        'type' => $typeLabel,
        'content_surface' => $contentSurface,
        'published_date' => $publishedTimestamp,
        'legacy_author' => self::LEGACY_AUTHOR,
      ];
    }

    return $records;
  }

  /**
   * Derives a stable day page key from a canonical path.
   */
  private function deriveDayPageKey(string $path): string {
    if (preg_match('@/orthodox-calendar/(?<year>\d{4})/(?<month>\d{2})/(?<day>\d{2})$@', $path, $matches)) {
      return sprintf('oc:day:%s-%s-%s', $matches['year'], $matches['month'], $matches['day']);
    }

    return 'oc:day:unknown';
  }

  /**
   * Derives a stable saint page key from a canonical path.
   */
  private function deriveSaintPageKey(string $path, string $saintId): string {
    if (preg_match('@/orthodox-calendar/(?<year>\d{4})/(?<month>\d{2})/(?<day>\d{2})/saint/@', $path, $matches)) {
      return sprintf('oc:saint:%s-%s-%s:%s', $matches['year'], $matches['month'], $matches['day'], $saintId);
    }

    return 'oc:saint:unknown:' . $saintId;
  }

  /**
   * Derives a stable akathist/canon page key from a canonical path.
   */
  private function deriveLiturgicalTextPageKey(string $path, string $saintId, string $textType, string $textNumber): string {
    if (preg_match('@/orthodox-calendar/(?<year>\d{4})/(?<month>\d{2})/(?<day>\d{2})/saint/@', $path, $matches)) {
      return sprintf('oc:%s:%s-%s-%s:%s:%s', $textType, $matches['year'], $matches['month'], $matches['day'], $saintId, $textNumber);
    }

    return sprintf('oc:%s:unknown:%s:%s', $textType, $saintId, $textNumber);
  }

  /**
   * Splits search text into records constrained by the configured limit.
   *
   * @return array<int, string>
   *   Text chunks.
   */
  private function chunkText(string $fullText): array {
    $fullText = trim(preg_replace('/\s+/u', ' ', $fullText) ?? $fullText);
    if ($fullText === '') {
      return [''];
    }

    $sentences = preg_split('/(?<=[.!?])\s+/u', $fullText) ?: [$fullText];
    $chunks = [];
    $current = '';

    foreach ($sentences as $sentence) {
      $sentence = trim($sentence);
      if ($sentence === '') {
        continue;
      }

      $candidate = $current === '' ? $sentence : $current . ' ' . $sentence;
      if (mb_strlen($candidate) <= $this->chunkCharLimit) {
        $current = $candidate;
        continue;
      }

      $chunks = $this->appendCurrentChunk($chunks, $current);
      $sentenceChunks = $this->splitOversizedSentence($sentence);
      $chunks = [...$chunks, ...array_slice($sentenceChunks, 0, -1)];

      $current = end($sentenceChunks) ?: '';
    }

    $chunks = $this->appendCurrentChunk($chunks, $current);

    return $chunks !== [] ? $chunks : [''];
  }

  /**
   * Appends the current working chunk when present.
   *
   * @param array<int, string> $chunks
   *   Existing chunks.
   * @param string $current
   *   Current working chunk.
   *
   * @return array<int, string>
   *   Updated chunks.
   */
  private function appendCurrentChunk(array $chunks, string $current): array {
    if ($current !== '') {
      $chunks[] = $current;
    }

    return $chunks;
  }

  /**
   * Splits one sentence that exceeds the configured chunk limit.
   *
   * @return array<int, string>
   *   Sentence chunks.
   */
  private function splitOversizedSentence(string $sentence): array {
    $chunks = [];

    while (mb_strlen($sentence) > $this->chunkCharLimit) {
      $chunks[] = trim(mb_substr($sentence, 0, $this->chunkCharLimit));
      $sentence = trim(mb_substr($sentence, $this->chunkCharLimit));
    }

    $chunks[] = $sentence;

    return $chunks;
  }

}
