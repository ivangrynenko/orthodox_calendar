<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\image\ImageStyleInterface;

/**
 * Resolves locally available icon URLs for page rendering.
 */
class IconRenderResolver {

  public const CARD_IMAGE_STYLE = 'orthodox_calendar_icon_card_2x';
  public const VIEWER_IMAGE_STYLE = 'orthodox_calendar_icon_viewer_3k';

  /**
   * Loaded card image style.
   */
  private ?ImageStyleInterface $cardImageStyle = NULL;

  /**
   * Loaded viewer image style.
   */
  private ?ImageStyleInterface $viewerImageStyle = NULL;

  /**
   * Whether the card image style lookup has run.
   */
  private bool $cardImageStyleLoaded = FALSE;

  /**
   * Whether the viewer image style lookup has run.
   */
  private bool $viewerImageStyleLoaded = FALSE;

  /**
   * Image style entity storage.
   */
  private ?EntityStorageInterface $imageStyleStorage = NULL;

  /**
   * Whether image style storage lookup failed.
   */
  private bool $imageStyleStorageUnavailable = FALSE;

  /**
   * Constructs the resolver.
   */
  public function __construct(
    private readonly IconRegistryRepository $registryRepository,
    private readonly IconPathResolver $pathResolver,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Returns the local relative URL for a ready icon, or NULL when unavailable.
   */
  public function resolveRelativeUrl(string $sourceType, string $sourceId): ?string {
    $relativeUrls = $this->resolveRelativeUrls($sourceType, $sourceId);
    $relativeUrl = reset($relativeUrls);

    return is_string($relativeUrl) ? $relativeUrl : NULL;
  }

  /**
   * Returns all ready local relative URLs for a source, ordered by icon delta.
   *
   * @return array<int, string>
   *   Local relative URLs.
   */
  public function resolveRelativeUrls(string $sourceType, string $sourceId): array {
    $relativeUrls = [];

    foreach ($this->registryRepository->findBySource($sourceType, $sourceId) as $row) {
      if (($row['status'] ?? NULL) !== IconSyncStatus::READY) {
        continue;
      }
      if (!$this->pathResolver->fileExists((string) ($row['local_uri'] ?? ''))) {
        continue;
      }

      $relativeUrl = trim((string) ($row['relative_local_url'] ?? ''));
      if ($relativeUrl !== '') {
        $iconDelta = (int) ($row['icon_delta'] ?? count($relativeUrls));
        $relativeUrls[$iconDelta] = $relativeUrl;
      }
    }

    return $relativeUrls;
  }

  /**
   * Returns styled icon URLs for rendering cards and the fullscreen viewer.
   *
   * @return array<int, array{original_url: string, icon_url: string, viewer_url: string}>
   *   Styled icon URLs keyed per ready icon.
   */
  public function resolveStyledImageUrls(string $sourceType, string $sourceId): array {
    $styledUrls = [];

    foreach ($this->registryRepository->findBySource($sourceType, $sourceId) as $row) {
      if (($row['status'] ?? NULL) !== IconSyncStatus::READY) {
        continue;
      }

      $localUri = trim((string) ($row['local_uri'] ?? ''));
      if ($localUri === '' || !$this->pathResolver->fileExists($localUri)) {
        continue;
      }

      $originalUrl = trim((string) ($row['relative_local_url'] ?? ''));
      if ($originalUrl === '') {
        $originalUrl = $this->pathResolver->buildRelativeUrl($localUri);
      }
      $originalUrl = $this->toRootRelativeUrl($originalUrl);

      $iconDelta = (int) ($row['icon_delta'] ?? count($styledUrls));
      $styledUrls[$iconDelta] = [
        'original_url' => $originalUrl,
        'icon_url' => $this->buildStyledUrl($localUri, $originalUrl, self::CARD_IMAGE_STYLE),
        'viewer_url' => $this->buildStyledUrl($localUri, $originalUrl, self::VIEWER_IMAGE_STYLE),
      ];
    }

    return $styledUrls;
  }

  /**
   * Builds one image-style derivative URL with original URL fallback.
   */
  private function buildStyledUrl(string $localUri, string $fallbackUrl, string $styleName): string {
    if (!$this->supportsImageStyle($localUri)) {
      return $fallbackUrl;
    }

    $style = $this->loadImageStyle($styleName);

    return $style instanceof ImageStyleInterface
      ? $this->toRootRelativeUrl($style->buildUrl($localUri))
      : $fallbackUrl;
  }

  /**
   * Removes a generated origin while preserving path, query, and fragment.
   */
  private function toRootRelativeUrl(string $url): string {
    $parts = parse_url($url);
    if (!is_array($parts) || !isset($parts['path'])) {
      return $url;
    }

    $path = str_starts_with($parts['path'], '/')
      ? $parts['path']
      : '/' . $parts['path'];
    if (isset($parts['query'])) {
      $path .= '?' . $parts['query'];
    }
    if (isset($parts['fragment'])) {
      $path .= '#' . $parts['fragment'];
    }

    return $path;
  }

  /**
   * Returns TRUE when Drupal image styles can safely render the icon file.
   */
  private function supportsImageStyle(string $localUri): bool {
    $extension = strtolower(pathinfo($localUri, PATHINFO_EXTENSION));

    return $extension !== 'svg';
  }

  /**
   * Loads and caches one image style entity.
   */
  private function loadImageStyle(string $styleName): ?ImageStyleInterface {
    if ($styleName === self::CARD_IMAGE_STYLE) {
      if (!$this->cardImageStyleLoaded) {
        $this->cardImageStyleLoaded = TRUE;
        $this->cardImageStyle = $this->loadImageStyleEntity($styleName);
      }

      return $this->cardImageStyle;
    }

    if ($styleName === self::VIEWER_IMAGE_STYLE) {
      if (!$this->viewerImageStyleLoaded) {
        $this->viewerImageStyleLoaded = TRUE;
        $this->viewerImageStyle = $this->loadImageStyleEntity($styleName);
      }

      return $this->viewerImageStyle;
    }

    return $this->loadImageStyleEntity($styleName);
  }

  /**
   * Loads one image style entity from storage.
   */
  private function loadImageStyleEntity(string $styleName): ?ImageStyleInterface {
    if ($this->imageStyleStorageUnavailable) {
      return NULL;
    }

    if (!$this->imageStyleStorage instanceof EntityStorageInterface) {
      try {
        $this->imageStyleStorage = $this->entityTypeManager->getStorage('image_style');
      }
      catch (\Throwable) {
        $this->imageStyleStorageUnavailable = TRUE;
        return NULL;
      }
    }

    try {
      $style = $this->imageStyleStorage->load($styleName);
    }
    catch (\Throwable) {
      return NULL;
    }

    return $style instanceof ImageStyleInterface ? $style : NULL;
  }

}
