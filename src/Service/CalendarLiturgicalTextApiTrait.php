<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Service;

use Drupal\Core\Cache\CacheBackendInterface;
use GuzzleHttp\Exception\RequestException;

/**
 * Adds cached akathist and canon endpoint access to the calendar API service.
 */
trait CalendarLiturgicalTextApiTrait {

  /**
   * Fetches akathist payloads keyed by saint ID.
   *
   * @param array<int|string, mixed> $ids
   *   Saint IDs from day payload.
   * @param string $lang
   *   Language code supported by the API (default: ru).
   *
   * @return array<string, array<string, mixed>>
   *   Akathist payloads keyed by normalized string ID.
   */
  public function getAkathistsByIds(array $ids, string $lang = 'ru'): array {
    return $this->getLiturgicalTextsByIds('akathists', $ids, $lang);
  }

  /**
   * Returns cached akathist payloads without fetching from the remote API.
   *
   * @param array<int|string, mixed> $ids
   *   Saint IDs from day payload.
   * @param string $lang
   *   Language code supported by the API (default: ru).
   *
   * @return array<string, array<string, mixed>>
   *   Cached akathist payloads keyed by normalized saint ID.
   */
  public function getCachedAkathistsByIds(array $ids, string $lang = 'ru'): array {
    return $this->getCachedLiturgicalTextsByIds('akathists', $ids, $lang);
  }

  /**
   * Fetches canon payloads keyed by saint ID.
   *
   * @param array<int|string, mixed> $ids
   *   Saint IDs from day payload.
   * @param string $lang
   *   Language code supported by the API (default: ru).
   *
   * @return array<string, array<string, mixed>>
   *   Canon payloads keyed by normalized string ID.
   */
  public function getCanonsByIds(array $ids, string $lang = 'ru'): array {
    return $this->getLiturgicalTextsByIds('canons', $ids, $lang);
  }

  /**
   * Returns cached canon payloads without fetching from the remote API.
   *
   * @param array<int|string, mixed> $ids
   *   Saint IDs from day payload.
   * @param string $lang
   *   Language code supported by the API (default: ru).
   *
   * @return array<string, array<string, mixed>>
   *   Cached canon payloads keyed by normalized saint ID.
   */
  public function getCachedCanonsByIds(array $ids, string $lang = 'ru'): array {
    return $this->getCachedLiturgicalTextsByIds('canons', $ids, $lang);
  }

  /**
   * Builds a repeated-id API query string.
   *
   * @param array<int|string, string> $ids
   *   Unique saint IDs keyed by value.
   * @param string $lang
   *   Request language.
   *
   * @return string
   *   RFC3986-compliant query string.
   */
  protected function buildRepeatedIdQuery(array $ids, string $lang): string {
    return $this->buildHymnographyQuery($ids, $lang);
  }

  /**
   * Builds cache ID for liturgical text responses.
   *
   * @param string $resource
   *   API resource name.
   * @param array<string, string> $normalizedIds
   *   Normalized saint IDs.
   * @param string $lang
   *   Normalized language code.
   */
  private function buildLiturgicalTextCacheId(string $resource, array $normalizedIds, string $lang): string {
    return sprintf('orthodox_calendar:%s:%s:%s', $resource, $lang, hash('sha256', implode(',', $normalizedIds)));
  }

  /**
   * Fetches liturgical text payloads keyed by saint ID.
   *
   * @param string $resource
   *   API resource name.
   * @param array<int|string, mixed> $ids
   *   Saint IDs from day payload.
   * @param string $lang
   *   Language code supported by the API.
   *
   * @return array<string, array<string, mixed>>
   *   Payloads keyed by normalized saint ID.
   */
  private function getLiturgicalTextsByIds(string $resource, array $ids, string $lang): array {
    $normalizedIds = $this->normalizeHymnographyIds($ids);
    if ($normalizedIds === [] || !in_array($resource, ['akathists', 'canons'], TRUE)) {
      return [];
    }

    $normalizedLang = self::normalizeLanguage($lang);
    $cid = $this->buildLiturgicalTextCacheId($resource, $normalizedIds, $normalizedLang);
    $cachedMap = $this->getCachedLiturgicalTextsByIds($resource, $normalizedIds, $normalizedLang);
    if ($cachedMap !== []) {
      return $cachedMap;
    }

    $fetchedMap = [];
    $allBatchesSucceeded = TRUE;

    $batchSize = max(1, $this->getLiturgicalTextBatchSize());
    foreach (array_chunk(array_values($normalizedIds), $batchSize) as $idBatch) {
      $batchResult = $this->fetchLiturgicalTextMap($resource, $idBatch, $normalizedLang);
      if ($batchResult === NULL) {
        $allBatchesSucceeded = FALSE;
        continue;
      }
      $fetchedMap += $batchResult;
    }

    if ($fetchedMap !== [] && $allBatchesSucceeded) {
      $this->cache->set(
        $cid,
        $fetchedMap,
        CacheBackendInterface::CACHE_PERMANENT,
        [self::CACHE_TAG, $cid]
      );
    }

    return $fetchedMap;
  }

  /**
   * Returns cached liturgical text payloads without fetching from the API.
   *
   * @param string $resource
   *   API resource name.
   * @param array<int|string, mixed> $ids
   *   Saint IDs from day payload, or pre-normalized IDs.
   * @param string $lang
   *   Language code supported by the API.
   *
   * @return array<string, array<string, mixed>>
   *   Payloads keyed by normalized saint ID.
   */
  private function getCachedLiturgicalTextsByIds(string $resource, array $ids, string $lang): array {
    if (!in_array($resource, ['akathists', 'canons'], TRUE)) {
      return [];
    }

    $normalizedIds = $this->normalizeHymnographyIds($ids);
    if ($normalizedIds === []) {
      return [];
    }

    $normalizedLang = self::normalizeLanguage($lang);
    return $this->getCachedArray($this->buildLiturgicalTextCacheId($resource, $normalizedIds, $normalizedLang)) ?? [];
  }

  /**
   * Returns the configured liturgical text batch size.
   */
  protected function getLiturgicalTextBatchSize(): int {
    return self::LITURGICAL_TEXT_BATCH_SIZE;
  }

  /**
   * Fetches akathist/canon data from the API.
   *
   * @param string $resource
   *   API resource name.
   * @param array<int, string> $normalizedIds
   *   Normalized saint IDs.
   * @param string $lang
   *   Normalized language code.
   *
   * @return array<string, array<string, mixed>>|null
   *   Payloads keyed by saint ID, or NULL on failure.
   */
  private function fetchLiturgicalTextMap(string $resource, array $normalizedIds, string $lang): ?array {
    $url = $this->buildLiturgicalTextUrl($resource, $normalizedIds, $lang);

    try {
      $response = $this->httpClient->request('GET', $url, [
        'verify' => TRUE,
        'timeout' => 10,
        'headers' => $this->buildApiRequestHeaders($this->getApiBaseUrl()),
      ]);

      $payload = json_decode($response->getBody()->getContents(), TRUE);
      $items = is_array($payload) && is_array($payload['data'] ?? NULL) ? $payload['data'] : [];
      return $this->mapHymnographyItems($items);
    }
    catch (RequestException $e) {
      $this->logApiRequestException('Orthodox Calendar ' . $resource . ' API', $url, $e);
      return NULL;
    }
    catch (\Exception $e) {
      $this->logApiGeneralException('Orthodox Calendar ' . $resource . ' API', $url, $e);
      return NULL;
    }
  }

  /**
   * Builds a liturgical text API URL.
   *
   * @param string $resource
   *   API resource name.
   * @param array<int, string> $normalizedIds
   *   Normalized saint IDs.
   * @param string $lang
   *   Normalized language code.
   */
  private function buildLiturgicalTextUrl(string $resource, array $normalizedIds, string $lang): string {
    $query = $this->buildRepeatedIdQuery($normalizedIds, $lang);
    return sprintf('%s/api/v1/%s?%s', $this->getApiBaseUrl(), $resource, $query);
  }

}
