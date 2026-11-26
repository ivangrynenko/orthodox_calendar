<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\GeneratedUrl;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Routing\UrlGeneratorInterface;
use Drupal\orthodox_calendar\AccessibleIconNameBuilderTrait;

/**
 * Builds saint-page payloads shared by HTML and JSON responses.
 *
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity)
 * @SuppressWarnings(PHPMD.ExcessiveParameterList)
 */
class SaintPagePayloadBuilder {

  use AccessibleIconNameBuilderTrait;

  /**
   * Canonical API type IDs that represent fixed feasts.
   */
  private const FEAST_TYPE_IDS = [1, 2, 3, 7, 16];

  /**
   * Constructs a new SaintPagePayloadBuilder object.
   *
   * @param \Drupal\orthodox_calendar\Service\CalendarApiService $calendarApi
   *   The calendar API service.
   * @param \Drupal\orthodox_calendar\Service\SaintPagePublicationPolicy $saintPagePublicationPolicy
   *   The saint page publication policy.
   * @param \Drupal\orthodox_calendar\Service\SaintPreviewContentBuilder $saintPreviewContentBuilder
   *   Builds normalized saint preview content.
   * @param \Drupal\orthodox_calendar\Service\IconRenderResolver $iconRenderResolver
   *   Resolves local saint icon URLs.
   * @param \Drupal\orthodox_calendar\Service\SaintPageUrlBuilder $saintPageUrlBuilder
   *   Builds saint-page URLs.
   * @param \Drupal\Core\Routing\UrlGeneratorInterface $urlGenerator
   *   Generates day-page URLs.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   Provides site timezone configuration.
   * @param \Drupal\orthodox_calendar\Service\SaintLiturgicalTextPagePayloadBuilder|null $liturgicalTextPagePayloadBuilder
   *   Builds saint akathist/canon links when available.
   * @param \Drupal\orthodox_calendar\Service\LiturgicalTextRowNormalizer|null $liturgicalTextRowNormalizer
   *   Normalizes liturgical text rows.
   * @param \Drupal\Core\Language\LanguageManagerInterface|null $languageManager
   *   Resolves the current interface language.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface|null $moduleHandler
   *   Invokes hook_orthodox_calendar_saint_page_context_alter().
   *
   * @SuppressWarnings(PHPMD.ExcessiveParameterList)
   */
  public function __construct(
    private readonly CalendarApiService $calendarApi,
    private readonly SaintPagePublicationPolicy $saintPagePublicationPolicy,
    SaintPreviewContentBuilder|SaintHagiographyLabelResolver $saintPreviewContentBuilder,
    private readonly IconRenderResolver $iconRenderResolver,
    private readonly SaintPageUrlBuilder $saintPageUrlBuilder,
    private readonly UrlGeneratorInterface $urlGenerator,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly ?SaintLiturgicalTextPagePayloadBuilder $liturgicalTextPagePayloadBuilder = NULL,
    private readonly ?LiturgicalTextRowNormalizer $liturgicalTextRowNormalizer = NULL,
    private readonly ?LanguageManagerInterface $languageManager = NULL,
    private readonly ?ModuleHandlerInterface $moduleHandler = NULL,
  ) {
    $this->saintPreviewContentBuilder = $saintPreviewContentBuilder instanceof SaintPreviewContentBuilder
      ? $saintPreviewContentBuilder
      : new SaintPreviewContentBuilder($saintPreviewContentBuilder, new SaintHymnographyNormalizer(), new SaintHagiographyNormalizer());
  }

  /**
   * Builds normalized saint preview content.
   */
  private readonly SaintPreviewContentBuilder $saintPreviewContentBuilder;

  /**
   * Builds the full saint-page payload for one saint.
   *
   * @return array<string, mixed>|null
   *   Structured payload or NULL when the page is unavailable.
   */
  public function buildSaintPage(
    string $year,
    string $month,
    string $day,
    string $saintId,
  ): ?array {
    $context = $this->buildFullPageContext($year, $month, $day);
    if ($context === NULL) {
      return NULL;
    }

    $variables = $this->buildSaintVariablesFromContext($context, trim($saintId));
    if ($variables === NULL) {
      return NULL;
    }

    return $variables + [
      'title' => $variables['saint']['name'],
      'cache' => $context['cache'],
      'metadata_saint' => $context['saint_items_by_id'][$saintId] ?? $variables['saint'],
      'metadata_hymnography' => $context['hymnography_by_id'][$saintId] ?? [],
      'in_day_collection' => in_array(trim($saintId), $context['ordered_saint_ids'], TRUE),
      'render' => $this->buildRenderArray($variables, TRUE, TRUE),
    ];
  }

  /**
   * Builds the payload required for the saint page icon sidebar.
   *
   * This deliberately excludes linked Drupal readings because sidebar
   * preprocessing runs alongside the controller that builds the full page.
   *
   * @return array<string, mixed>|null
   *   Sidebar payload or NULL when the saint page is unavailable.
   */
  public function buildSaintSidebarPayload(
    string $year,
    string $month,
    string $day,
    string $saintId,
  ): ?array {
    $context = $this->buildBasePageContext($year, $month, $day);
    if ($context === NULL) {
      return NULL;
    }

    return $this->buildSaintVariablesFromContext($context, trim($saintId));
  }

  /**
   * Builds the full same-day saint collection for mobile preloading.
   *
   * @return array<string, mixed>|null
   *   Structured payload or NULL when saint pages are unavailable.
   */
  public function buildSaintPageCollection(
    string $year,
    string $month,
    string $day,
    ?string $currentSaintId = NULL,
  ): ?array {
    $context = $this->buildFullPageContext($year, $month, $day);

    return $this->buildSaintPageCollectionFromContext(
      $context,
      $year,
      $month,
      $day,
      $currentSaintId,
    );
  }

  /**
   * Builds the slim same-day saint collection without linked readings.
   *
   * This is intentionally separate from buildSaintPageCollection(): the
   * front-page links projection does not need linked reading groups and must
   * not initiate their node query.
   *
   * @return array<string, mixed>|null
   *   Structured payload or NULL when saint pages are unavailable.
   */
  public function buildSaintPageLinksCollection(
    string $year,
    string $month,
    string $day,
    ?string $currentSaintId = NULL,
  ): ?array {
    return $this->buildSaintPageCollectionFromContext(
      $this->buildBasePageContext($year, $month, $day),
      $year,
      $month,
      $day,
      $currentSaintId,
    );
  }

  /**
   * Creates a response-ready saint collection from a page context.
   *
   * @param array<string, mixed>|null $context
   *   Shared page context.
   * @param string $year
   *   The year (YYYY).
   * @param string $month
   *   The month (MM).
   * @param string $day
   *   The day (DD).
   * @param string|null $currentSaintId
   *   Current saint ID.
   *
   * @return array<string, mixed>|null
   *   Structured payload or NULL when saint pages are unavailable.
   */
  private function buildSaintPageCollectionFromContext(
    ?array $context,
    string $year,
    string $month,
    string $day,
    ?string $currentSaintId,
  ): ?array {
    if ($context === NULL) {
      return NULL;
    }

    // Only saint IDs belonging to this day may vary the response. Unknown
    // values would otherwise each return the full collection under their own
    // URL, letting arbitrary input fill the page cache with copies of a
    // multi-megabyte payload.
    $requestedCurrentId = trim((string) $currentSaintId);
    if ($requestedCurrentId !== '' && !isset($context['saint_items_by_id'][$requestedCurrentId])) {
      return NULL;
    }

    $collectionSaintIds = $this->resolveCollectionSaintIds($context, trim((string) $currentSaintId));

    if ($collectionSaintIds === []) {
      return NULL;
    }

    $resolvedCurrentId = trim((string) $currentSaintId);
    if ($resolvedCurrentId === '' || !in_array($resolvedCurrentId, $collectionSaintIds, TRUE)) {
      $resolvedCurrentId = $collectionSaintIds[0];
    }

    $saints = $this->buildCollectionSaints($context, $collectionSaintIds);
    if ($saints === []) {
      return NULL;
    }

    return [
      'day' => [
        'year' => $year,
        'month' => $month,
        'day' => $day,
        'url' => $this->buildDayUrl($year, $month, $day),
      ],
      'currentSaintId' => $resolvedCurrentId,
      'saints' => $saints,
      'cache' => $context['cache'],
    ];
  }

  /**
   * Resolves saint IDs for the preload collection.
   *
   * @param array<string, mixed> $context
   *   Shared page context.
   * @param string $currentSaintId
   *   Current saint ID.
   *
   * @return array<int, string>
   *   Saint IDs.
   */
  private function resolveCollectionSaintIds(array $context, string $currentSaintId): array {
    $collectionSaintIds = $context['ordered_saint_ids'];
    if ($currentSaintId === '' || in_array($currentSaintId, $collectionSaintIds, TRUE)) {
      return $collectionSaintIds;
    }

    if (
      isset($context['saint_items_by_id'][$currentSaintId])
      && $this->hasMeaningfulPageContent($context, $currentSaintId)
    ) {
      return [$currentSaintId];
    }

    return $collectionSaintIds;
  }

  /**
   * Builds collection saint payloads.
   *
   * @param array<string, mixed> $context
   *   Shared page context.
   * @param array<int, string> $collectionSaintIds
   *   Saint IDs.
   *
   * @return array<int, array<string, mixed>>
   *   Collection saint payloads.
   */
  private function buildCollectionSaints(array $context, array $collectionSaintIds): array {
    $saints = [];
    foreach ($collectionSaintIds as $saintId) {
      $variables = $this->buildSaintVariablesFromContext($context, $saintId);
      if ($variables === NULL) {
        continue;
      }

      $saints[] = [
        'id' => $variables['saint']['id'],
        'name' => $variables['saint']['name'],
        'title' => $variables['saint']['name'],
        'url' => $variables['saint']['current_url'],
        'render' => $this->buildRenderArray($variables, FALSE, TRUE),
      ];
    }

    return $saints;
  }

  /**
   * Returns the saint title for route title callbacks.
   */
  public function getSaintTitle(
    string $year,
    string $month,
    string $day,
    string $saintId,
  ): ?string {
    if ($saintId === '' || !$this->isValidDate($year, $month, $day)) {
      return NULL;
    }

    $apiLanguage = $this->getApiLanguage();
    $dayData = $apiLanguage === NULL
      ? $this->calendarApi->getDayData($year, $month, $day)
      : $this->calendarApi->getDayData($year, $month, $day, $apiLanguage);
    if (!$dayData) {
      return NULL;
    }

    foreach ($dayData['saints'] ?? [] as $saint) {
      if (!is_array($saint) || trim((string) ($saint['id'] ?? '')) !== $saintId) {
        continue;
      }

      return trim((string) ($saint['name'] ?? '')) ?: NULL;
    }

    return NULL;
  }

  /**
   * Builds one saint render array from prepared variables.
   *
   * @param array<string, mixed> $variables
   *   Prepared saint variables.
   * @param bool $attachLibrary
   *   Whether to attach the day-page library in the Twig template.
   * @param bool $renderIconViewer
   *   Whether to render the icon viewer markup for this instance.
   * @param bool $renderIconGalleryInHeader
   *   Whether to render the icon gallery in the saint-page header.
   *
   * @return array<string, mixed>
   *   Render array for the saint theme hook.
   *
   * @SuppressWarnings(PHPMD.BooleanArgumentFlag)
   */
  public function buildRenderArray(
    array $variables,
    bool $attachLibrary,
    bool $renderIconViewer,
    bool $renderIconGalleryInHeader = TRUE,
  ): array {
    return [
      '#theme' => 'orthodox_calendar_saint',
      '#saint' => $variables['saint'],
      '#day' => $variables['day'],
      '#icon_gallery_items' => $variables['icon_gallery_items'],
      '#troparia' => $variables['troparia'],
      '#kontakia' => $variables['kontakia'],
      '#prayers' => $variables['prayers'],
      '#magnifications' => $variables['magnifications'],
      '#hagiography_short' => $variables['hagiography_short'],
      '#hagiography_full' => $variables['hagiography_full'],
      '#hagiography_short_items' => $variables['hagiography_short_items'],
      '#hagiography_full_items' => $variables['hagiography_full_items'],
      '#hagiography_labels' => $variables['hagiography_labels'],
      '#has_translations' => $variables['has_translations'],
      '#liturgical_text_links' => $variables['liturgical_text_links'],
      '#additional_sections' => $variables['additional_sections'],
      '#attach_day_page_library' => $attachLibrary,
      '#render_icon_viewer' => $renderIconViewer,
      '#render_icon_gallery_in_header' => $renderIconGalleryInHeader,
    ];
  }

  /**
   * Builds the page context and lets other modules extend it.
   *
   * Only the full saint page and the full same-day collection use this. The
   * sidebar and links-only projections use buildBasePageContext() so that
   * extensions, such as linked readings, never run for them.
   *
   * @return array<string, mixed>|null
   *   Shared context or NULL when unavailable.
   */
  private function buildFullPageContext(string $year, string $month, string $day): ?array {
    $context = $this->buildBasePageContext($year, $month, $day);
    if ($context !== NULL) {
      $this->moduleHandler?->alter('orthodox_calendar_saint_page_context', $context);
    }

    return $context;
  }

  /**
   * Builds the shared page context without any module extensions.
   *
   * @return array<string, mixed>|null
   *   Shared context or NULL when unavailable.
   */
  private function buildBasePageContext(string $year, string $month, string $day): ?array {
    if (
      !$this->isValidDate($year, $month, $day)
      || !$this->saintPagePublicationPolicy->requestCanViewSaintPage()
    ) {
      return NULL;
    }

    $apiLanguage = $this->getApiLanguage();
    $dayData = $apiLanguage === NULL
      ? $this->calendarApi->getDayData($year, $month, $day)
      : $this->calendarApi->getDayData($year, $month, $day, $apiLanguage);
    if (!$dayData) {
      return NULL;
    }

    $saintItemsById = array_reduce(
      $dayData['saints'] ?? [],
      static function (array $items, mixed $saint): array {
        if (!is_array($saint)) {
          return $items;
        }

        $saintId = trim((string) ($saint['id'] ?? ''));
        if ($saintId !== '') {
          $items[$saintId] = $saint;
        }

        return $items;
      },
      [],
    );

    $allSaintIds = array_keys($saintItemsById);
    $hymnographyById = $apiLanguage === NULL
      ? $this->calendarApi->getHymnographyByIds($allSaintIds)
      : $this->calendarApi->getHymnographyByIds($allSaintIds, $apiLanguage);
    $akathistsById = $this->liturgicalTextPagePayloadBuilder instanceof SaintLiturgicalTextPagePayloadBuilder
      ? $this->calendarApi->getAkathistsByIds($allSaintIds, $apiLanguage ?? 'ru')
      : [];
    $canonsById = $this->liturgicalTextPagePayloadBuilder instanceof SaintLiturgicalTextPagePayloadBuilder
      ? $this->calendarApi->getCanonsByIds($allSaintIds, $apiLanguage ?? 'ru')
      : [];
    $orderedSaintIds = $this->buildOrderedSaintIds($dayData, $hymnographyById, $akathistsById, $canonsById);
    $currentDate = new \DateTimeImmutable(sprintf('%s-%s-%s', $year, $month, $day), $this->getSiteTimezone());
    $oldStyle = '';

    if (!empty($dayData['julianDate'])) {
      $julianDate = new \DateTimeImmutable((string) $dayData['julianDate'], $this->getSiteTimezone());
      $oldStyle = $this->formatRussianDate($julianDate);
    }

    return [
      'year' => $year,
      'month' => $month,
      'day' => $day,
      'day_data' => $dayData,
      'current_date' => $currentDate,
      'old_style' => $oldStyle,
      'hymnography_by_id' => $hymnographyById,
      'akathists_by_id' => $akathistsById,
      'canons_by_id' => $canonsById,
      'saint_items_by_id' => $saintItemsById,
      'ordered_saint_ids' => $orderedSaintIds,
      'label_context_by_id' => $this->buildLabelContexts($saintItemsById),
      'saint_sections' => [],
      'cache' => [
        'tags' => [
          $this->calendarApi->cacheTag(),
          'config:orthodox_calendar.settings',
          sprintf('orthodox_calendar:month:%s:%s', $year, $month),
          IconRegistryRepository::ICON_CACHE_TAG,
        ],
        'max-age' => $this->getDayCacheMaxAge(),
      ],
    ];
  }

  /**
   * Resolves the hagiography label context ("feast" or "saint") per saint.
   *
   * @param array<string, array<string, mixed>> $saintItemsById
   *   Day saint items keyed by saint ID.
   *
   * @return array<string, string>
   *   Label contexts keyed by saint ID.
   */
  private function buildLabelContexts(array $saintItemsById): array {
    $contexts = [];
    foreach ($saintItemsById as $saintId => $saint) {
      $contexts[(string) $saintId] = $this->resolveHagiographyLabelContext(
        is_numeric($saint['typeId'] ?? NULL) ? (int) $saint['typeId'] : 9999,
        trim((string) ($saint['name'] ?? '')),
      );
    }

    return $contexts;
  }

  /**
   * Returns the normalized interface language when the manager is available.
   */
  private function getApiLanguage(): ?string {
    if (!$this->languageManager instanceof LanguageManagerInterface) {
      return NULL;
    }

    return $this->calendarApi->normalizeRequestedLanguage(
      $this->languageManager->getCurrentLanguage()->getId(),
    );
  }

  /**
   * Returns the shared day-cache lifetime with a mock-safe fallback.
   */
  private function getDayCacheMaxAge(): int {
    $maxAge = $this->calendarApi->getDayCacheMaxAge(time());

    return $maxAge > 0 ? $maxAge : CalendarApiService::DAY_CACHE_TTL;
  }

  /**
   * Builds twig variables for one saint from the shared context.
   *
   * @param array<string, mixed> $context
   *   Shared context.
   * @param string $saintId
   *   Opaque saint ID.
   *
   * @return array<string, mixed>|null
   *   Twig variables or NULL when unavailable.
   */
  private function buildSaintVariablesFromContext(array $context, string $saintId): ?array {
    $saintData = $this->getSaintPageData($context, $saintId);
    if ($saintData === NULL) {
      return NULL;
    }

    $orderedSaintIds = $context['ordered_saint_ids'];
    $currentIndex = array_search($saintId, $orderedSaintIds, TRUE);
    $currentIndex = is_int($currentIndex) ? $currentIndex : NULL;
    $saintName = $saintData['name'];
    $saintTypeId = $saintData['type_id'];
    $labelContext = $this->resolveHagiographyLabelContext($saintTypeId, $saintName);
    $isTheotokosIconSaint = $this->isTheotokosIconSaint($saintTypeId, $saintName);
    $iconCaption = $isTheotokosIconSaint
      ? $this->buildIconCaption($saintName)
      : $saintName;
    $iconGalleryItems = $this->buildIconGalleryItems($saintData['item'], $saintId, $saintName, $iconCaption);
    $prepared = $this->saintPreviewContentBuilder->prepareContent($saintData['hymnography'], $labelContext);
    $prevSaint = $this->buildSiblingSaintLink($context, $orderedSaintIds, $currentIndex, -1);
    $nextSaint = $this->buildSiblingSaintLink($context, $orderedSaintIds, $currentIndex, 1);

    return [
      'saint' => $this->buildSaintArray($context, $saintId, $saintName, $iconGalleryItems, $prevSaint, $nextSaint, $isTheotokosIconSaint),
      'day' => $this->buildDayArray($context),
      'icon_gallery_items' => $iconGalleryItems,
      'troparia' => $prepared['troparia'],
      'kontakia' => $prepared['kontakia'],
      'prayers' => $prepared['prayers'],
      'magnifications' => $prepared['magnifications'],
      'hagiography_short' => $prepared['hagiography_short'],
      'hagiography_full' => $prepared['hagiography_full'],
      'hagiography_short_items' => $prepared['hagiography_short_items'],
      'hagiography_full_items' => $prepared['hagiography_full_items'],
      'hagiography_labels' => $prepared['hagiography_labels'],
      'has_translations' => $prepared['has_translations'],
      'liturgical_text_links' => $saintData['liturgical_text_links'],
      'additional_sections' => $context['saint_sections'][$saintId] ?? [],
    ];
  }

  /**
   * Gets the data required to render one saint page.
   *
   * @param array<string, mixed> $context
   *   Shared page context.
   * @param string $saintId
   *   Opaque saint ID.
   *
   * @return array{item: array<string, mixed>, hymnography: array<string, mixed>, liturgical_text_links: array<int, array<string, string>>, name: string, type_id: int}|null
   *   Render input, or NULL when the saint has no public page content.
   */
  private function getSaintPageData(array $context, string $saintId): ?array {
    $saint = $context['saint_items_by_id'][$saintId] ?? NULL;
    if ($saintId === '' || !is_array($saint)) {
      return NULL;
    }

    $hymnographyItem = $context['hymnography_by_id'][$saintId] ?? [];
    $liturgicalTextLinks = $this->buildLiturgicalTextLinks($context, $saintId);
    if (!$this->saintPagePublicationPolicy->hasMeaningfulContent($hymnographyItem) && $liturgicalTextLinks === []) {
      return NULL;
    }

    return [
      'item' => $saint,
      'hymnography' => $hymnographyItem,
      'liturgical_text_links' => $liturgicalTextLinks,
      'name' => trim((string) ($saint['name'] ?? $saintId)),
      'type_id' => is_numeric($saint['typeId'] ?? NULL) ? (int) $saint['typeId'] : 9999,
    ];
  }

  /**
   * Builds footer links to saint akathist/canon pages.
   *
   * @param array<string, mixed> $context
   *   Shared page context.
   * @param string $saintId
   *   Current saint ID.
   *
   * @return array<int, array<string, string>>
   *   Link rows.
   */
  private function buildLiturgicalTextLinks(array $context, string $saintId): array {
    if (!$this->liturgicalTextPagePayloadBuilder instanceof SaintLiturgicalTextPagePayloadBuilder) {
      return [];
    }

    return $this->liturgicalTextPagePayloadBuilder->buildTextLinks(
      $context['year'],
      $context['month'],
      $context['day'],
      $saintId,
      $context['akathists_by_id'][$saintId] ?? [],
      $context['canons_by_id'][$saintId] ?? [],
    );
  }

  /**
   * Builds one sibling saint link.
   *
   * @param array<string, mixed> $context
   *   Shared page context.
   * @param array<int, string> $orderedSaintIds
   *   Ordered saint IDs.
   * @param int|null $currentIndex
   *   Current saint index.
   * @param int $direction
   *   Sibling offset direction.
   *
   * @return array<string, string>|null
   *   Sibling link payload, or NULL.
   */
  private function buildSiblingSaintLink(array $context, array $orderedSaintIds, ?int $currentIndex, int $direction): ?array {
    $siblingIndex = $currentIndex !== NULL ? $currentIndex + $direction : NULL;
    if ($siblingIndex === NULL || !isset($orderedSaintIds[$siblingIndex])) {
      return NULL;
    }

    $siblingId = $orderedSaintIds[$siblingIndex];
    $siblingData = $context['saint_items_by_id'][$siblingId] ?? [];

    return [
      'name' => trim((string) ($siblingData['name'] ?? $siblingId)),
      'url' => $this->saintPageUrlBuilder->buildUrl($context['year'], $context['month'], $context['day'], $siblingId),
    ];
  }

  /**
   * Builds icon gallery items.
   *
   * @return array<int, array<string, string>>
   *   Gallery items.
   */
  private function buildIconGalleryItems(array $saint, string $saintId, string $saintName, string $iconCaption): array {
    $items = [];
    foreach ($this->iconRenderResolver->resolveStyledImageUrls(IconSourceType::SAINT, $saintId) as $delta => $variant) {
      $items[] = [
        'name' => $saintName,
        'icon_caption' => $iconCaption,
        'accessible_name' => $this->buildAccessibleIconName($saint, (int) $delta, $iconCaption),
        'icon_url' => $variant['icon_url'],
        'viewer_url' => $variant['viewer_url'],
      ];
    }

    if ($items === []) {
      $items = $this->buildRemoteIconGalleryItems($saint, $saintId, $saintName, $iconCaption);
    }

    return $items;
  }

  /**
   * Builds fallback icon gallery items from API icon metadata.
   *
   * @return array<int, array<string, string>>
   *   Gallery items.
   */
  private function buildRemoteIconGalleryItems(array $saint, string $saintId, string $saintName, string $iconCaption): array {
    $iconRows = is_array($saint['icons'] ?? NULL) ? $saint['icons'] : [];
    $icons = array_values(array_filter(
      $iconRows,
      static fn (mixed $icon): bool => is_array($icon)
    ));
    usort($icons, static function (array $left, array $right): int {
      return (int) ($left['sortOrder'] ?? 0) <=> (int) ($right['sortOrder'] ?? 0);
    });

    $items = [];
    foreach ($icons as $icon) {
      $proxyUrl = $this->buildIconProxyUrl($icon, $saintId);
      if ($proxyUrl === '') {
        continue;
      }

      $accessibleName = $this->extractIconText($icon['title'] ?? NULL)
        ?: $this->extractIconText($icon['description'] ?? NULL)
        ?: $iconCaption;

      $items[] = [
        'name' => $saintName,
        'icon_caption' => $iconCaption,
        'accessible_name' => $accessibleName,
        'icon_url' => $proxyUrl,
        'viewer_url' => $proxyUrl,
      ];
    }

    return $items;
  }

  /**
   * Builds a same-origin proxy URL for one API icon.
   */
  private function buildIconProxyUrl(array $icon, string $saintId): string {
    if (!preg_match('/^[A-Za-z0-9_-]+$/', $saintId)) {
      return '';
    }

    $path = trim((string) ($icon['path'] ?? ''));
    if ($path === '') {
      $urlPath = parse_url(trim((string) ($icon['url'] ?? '')), \PHP_URL_PATH);
      $path = is_string($urlPath) ? $urlPath : '';
    }

    $filename = basename($path);
    if (!preg_match('/^[A-Za-z0-9_.-]+\.(?:jpe?g|png|webp|gif)$/i', $filename)) {
      return '';
    }

    $extension = mb_strtolower(pathinfo($filename, \PATHINFO_EXTENSION));
    $fileId = substr($filename, 0, -1 * (strlen($extension) + 1));
    if ($fileId === '') {
      return '';
    }

    $generated = $this->urlGenerator->generateFromRoute('orthodox_calendar.icon_proxy', [
      'source_id' => $saintId,
      'file_id' => $fileId,
      'extension' => $extension,
    ]);

    return $generated instanceof GeneratedUrl
      ? $generated->getGeneratedUrl()
      : $generated;
  }

  /**
   * Extracts readable text from API icon metadata.
   *
   * @SuppressWarnings(PHPMD.CyclomaticComplexity)
   * @SuppressWarnings(PHPMD.NPathComplexity)
   */
  private function extractIconText(mixed $value): string {
    if (is_scalar($value) || $value instanceof \Stringable) {
      return trim((string) $value);
    }

    if (!is_array($value)) {
      return '';
    }

    $fallback = '';
    foreach ($value['texts'] ?? [] as $text) {
      if (!is_array($text)) {
        continue;
      }

      $candidate = $text['value'] ?? '';
      if (!is_scalar($candidate) && !$candidate instanceof \Stringable) {
        continue;
      }

      $textValue = trim((string) $candidate);
      if ($textValue === '') {
        continue;
      }

      if (($text['lang'] ?? '') === 'ru') {
        return $textValue;
      }

      $fallback = $fallback ?: $textValue;
    }

    foreach (['value', 'ru', 'title', 'description'] as $key) {
      $candidate = $value[$key] ?? '';
      if (!is_scalar($candidate) && !$candidate instanceof \Stringable) {
        continue;
      }

      $textValue = trim((string) $candidate);
      if ($textValue !== '') {
        return $textValue;
      }
    }

    return $fallback;
  }

  /**
   * Builds the saint variable array.
   *
   * @return array<string, mixed>
   *   Saint variable array.
   */
  private function buildSaintArray(array $context, string $saintId, string $saintName, array $iconGalleryItems, ?array $prevSaint, ?array $nextSaint, bool $isTheotokosIconSaint): array {
    return [
      'id' => $saintId,
      'name' => $saintName,
      'is_theotokos_icon' => $isTheotokosIconSaint,
      'icon_url' => $iconGalleryItems[0]['icon_url'] ?? NULL,
      'icon_urls' => array_column($iconGalleryItems, 'icon_url'),
      'prev' => $prevSaint,
      'next' => $nextSaint,
      'current_url' => $this->saintPageUrlBuilder->buildUrl($context['year'], $context['month'], $context['day'], $saintId),
    ];
  }

  /**
   * Builds the day variable array.
   *
   * @return array<string, mixed>
   *   Day variable array.
   */
  private function buildDayArray(array $context): array {
    return [
      'year' => $context['year'],
      'month' => $context['month'],
      'day' => $context['day'],
      'title' => $this->formatRussianDate($context['current_date']) . ' ' . $context['current_date']->format('Y'),
      'new_style' => $this->formatRussianDate($context['current_date']),
      'old_style' => $context['old_style'],
      'weekday' => (string) ($context['day_data']['dayOfWeek'] ?? ''),
      'url' => $this->buildDayUrl($context['year'], $context['month'], $context['day']),
    ];
  }

  /**
   * Builds the ordered saint ID list used by navigation and preload payloads.
   *
   * @param array<string, mixed> $dayData
   *   Raw day payload.
   * @param array<string, array<string, mixed>> $hymnographyById
   *   Hymnography payloads keyed by saint ID.
   * @param array<string, array<string, mixed>> $akathistsById
   *   Akathist payloads keyed by saint ID.
   * @param array<string, array<string, mixed>> $canonsById
   *   Canon payloads keyed by saint ID.
   *
   * @return array<int, string>
   *   Ordered saint IDs.
   */
  private function buildOrderedSaintIds(array $dayData, array $hymnographyById, array $akathistsById, array $canonsById): array {
    $contentGroupsByTypeId = [];

    foreach ($dayData['saints'] ?? [] as $saint) {
      if (!is_array($saint)) {
        continue;
      }

      if (!$this->shouldIncludeOrderedSaint($saint, $hymnographyById, $akathistsById, $canonsById)) {
        continue;
      }

      $name = trim((string) ($saint['name'] ?? ''));
      $saintId = trim((string) ($saint['id'] ?? ''));
      $typeIdRaw = $saint['typeId'] ?? NULL;
      $typeId = is_numeric($typeIdRaw) ? (int) $typeIdRaw : 9999;
      $sortTypeId = $this->isTheotokosIconSaint($typeId, $name) ? 10000 : $typeId;
      $contentGroupsByTypeId[$sortTypeId][] = $saintId;
    }

    if ($contentGroupsByTypeId === []) {
      return [];
    }

    ksort($contentGroupsByTypeId, SORT_NUMERIC);

    return array_merge(...array_values($contentGroupsByTypeId));
  }

  /**
   * Returns TRUE when a saint should be included in ordered navigation.
   */
  private function shouldIncludeOrderedSaint(mixed $saint, array $hymnographyById, array $akathistsById, array $canonsById): bool {
    if (!is_array($saint)) {
      return FALSE;
    }

    $typeIdRaw = $saint['typeId'] ?? NULL;
    if (in_array($typeIdRaw, [1, '1', 2, '2'], TRUE)) {
      return FALSE;
    }

    $saintId = trim((string) ($saint['id'] ?? ''));
    $name = trim((string) ($saint['name'] ?? ''));

    return $name !== ''
      && $saintId !== ''
      && (
        $this->saintPagePublicationPolicy->hasMeaningfulContent($hymnographyById[$saintId] ?? [])
        || $this->hasLiturgicalTextRows($akathistsById[$saintId]['akathists'] ?? [], 'akathist')
        || $this->hasLiturgicalTextRows($canonsById[$saintId]['canons'] ?? [], 'canon')
      );
  }

  /**
   * Checks whether one saint has content for a rendered saint page.
   *
   * @param array<string, mixed> $context
   *   Shared page context.
   * @param string $saintId
   *   Saint ID.
   */
  private function hasMeaningfulPageContent(array $context, string $saintId): bool {
    return $this->saintPagePublicationPolicy->hasMeaningfulContent($context['hymnography_by_id'][$saintId] ?? [])
      || $this->hasLiturgicalTextRows($context['akathists_by_id'][$saintId]['akathists'] ?? [], 'akathist')
      || $this->hasLiturgicalTextRows($context['canons_by_id'][$saintId]['canons'] ?? [], 'canon');
  }

  /**
   * Checks whether an akathist/canon payload has at least one text row.
   */
  private function hasLiturgicalTextRows(mixed $texts, string $textType): bool {
    return $this->getLiturgicalTextRowNormalizer()->hasContentRows($texts, $textType);
  }

  /**
   * Returns the shared liturgical text row normalizer.
   */
  private function getLiturgicalTextRowNormalizer(): LiturgicalTextRowNormalizer {
    return $this->liturgicalTextRowNormalizer ?? new LiturgicalTextRowNormalizer();
  }

  /**
   * Formats a date in Russian style.
   */
  private function formatRussianDate(\DateTimeInterface $date): string {
    $months = [
      '01' => 'января',
      '02' => 'февраля',
      '03' => 'марта',
      '04' => 'апреля',
      '05' => 'мая',
      '06' => 'июня',
      '07' => 'июля',
      '08' => 'августа',
      '09' => 'сентября',
      '10' => 'октября',
      '11' => 'ноября',
      '12' => 'декабря',
    ];

    return $date->format('j') . ' ' . $months[$date->format('m')];
  }

  /**
   * Validates if date params are valid.
   */
  private function isValidDate(string $year, string $month, string $day): bool {
    return checkdate((int) $month, (int) $day, (int) $year);
  }

  /**
   * Returns current site timezone with UTC fallback.
   */
  private function getSiteTimezone(): \DateTimeZone {
    $timezoneName = (string) ($this->configFactory->get('system.date')->get('timezone.default') ?: date_default_timezone_get());
    try {
      return new \DateTimeZone($timezoneName);
    }
    catch (\Exception) {
      return new \DateTimeZone('UTC');
    }
  }

  /**
   * Builds a day page URL.
   */
  private function buildDayUrl(string $year, string $month, string $day): string {
    $generated = $this->urlGenerator->generateFromRoute('orthodox_calendar.day', [
      'year' => $year,
      'month' => $month,
      'day' => $day,
    ]);

    return $generated instanceof GeneratedUrl
      ? $generated->getGeneratedUrl()
      : $generated;
  }

  /**
   * Checks if a saint item represents an icon of Theotokos.
   */
  private function isTheotokosIconSaint(int $typeId, string $name): bool {
    if ($typeId === 17) {
      return TRUE;
    }

    $lowerName = mb_strtolower($name);
    $isIcon = mb_stripos($lowerName, 'икон') !== FALSE;
    $isTheotokos = mb_stripos($lowerName, 'богородиц') !== FALSE
      || mb_stripos($lowerName, 'божией матери') !== FALSE;

    return $isIcon && $isTheotokos;
  }

  /**
   * Resolves narrative labels from the canonical API type and name.
   */
  private function resolveHagiographyLabelContext(int $typeId, string $name): string {
    // Expand API abbreviations for narrative labels only, preserving galleries
    // and navigation classification across day, saint, and liturgical pages.
    $labelName = mb_strtolower($name);
    $labelName = preg_replace('/(?<!\p{L})икн\./u', 'икона', $labelName) ?? $labelName;
    $labelName = preg_replace('/(?<!\p{L})б\.\s*м\./u', 'божией матери', $labelName) ?? $labelName;
    if ($this->isTheotokosIconSaint($typeId, $labelName)) {
      return 'theotokos_icon';
    }

    if (in_array($typeId, self::FEAST_TYPE_IDS, TRUE)) {
      return 'feast';
    }

    return 'saint';
  }

  /**
   * Builds a singular caption for one rendered icon card.
   */
  private function buildIconCaption(string $name): string {
    $caption = trim($name);

    if ($caption === '' || !preg_match('/^Иконы\b/u', $caption)) {
      return $caption;
    }

    $caption = preg_replace('/^Иконы\b/u', 'Икона', $caption, 1) ?? $caption;

    return preg_replace('/,\s*именуемой\b/u', ', именуемая', $caption, 1) ?? $caption;
  }

}
