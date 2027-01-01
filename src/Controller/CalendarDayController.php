<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Controller;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Block\BlockManagerInterface;
use Drupal\Core\Block\BlockPluginInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Url;
use Drupal\orthodox_calendar\AccessibleIconNameBuilderTrait;
use Drupal\orthodox_calendar\Service\CalendarApiService;
use Drupal\orthodox_calendar\Service\IconRenderResolver;
use Drupal\orthodox_calendar\Service\IconRegistryRepository;
use Drupal\orthodox_calendar\Service\LiturgicalTextRowNormalizer;
use Drupal\orthodox_calendar\Service\SaintPagePublicationPolicy;
use Drupal\orthodox_calendar\Service\SaintPageUrlBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Controller for displaying individual calendar day pages.
 *
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity)
 * @SuppressWarnings(PHPMD.ExcessiveClassLength)
 * @SuppressWarnings(PHPMD.TooManyMethods)
 * @phpstan-consistent-constructor
 */
class CalendarDayController extends ControllerBase {

  use AccessibleIconNameBuilderTrait;
  use IconItemsBuilderTrait;

  /**
   * Presentation type rendered inside the day-page gold panel.
   */
  private const HISTORICAL_EVENT_DISPLAY_TYPE_ID = 101;

  /**
   * Constructs a new CalendarDayController object.
   *
   * @param \Drupal\orthodox_calendar\Service\CalendarApiService $calendarApi
   *   The calendar API service.
   * @param \Drupal\orthodox_calendar\Service\SaintPagePublicationPolicy $saintPagePublicationPolicy
   *   The saint page publication policy.
   * @param \Drupal\orthodox_calendar\Service\SaintPageUrlBuilder $saintPageUrlBuilder
   *   The saint page URL builder.
   * @param \Drupal\orthodox_calendar\Service\IconRenderResolver $iconRenderResolver
   *   Resolves local icon URLs for page rendering.
   * @param \Drupal\orthodox_calendar\Service\LiturgicalTextRowNormalizer|null $liturgicalTextRowNormalizer
   *   Normalizes liturgical text rows.
   * @param \Drupal\Core\Language\LanguageManagerInterface|null $interfaceLanguageManager
   *   Resolves the current interface language.
   * @param \Drupal\Core\Block\BlockManagerInterface|null $blockManager
   *   Creates the embedded month calendar block.
   * @param \Drupal\Component\Datetime\TimeInterface|null $time
   *   Provides the current request timestamp.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface|null $module_handler
   *   Invokes hook_orthodox_calendar_page_build_alter().
   */
  public function __construct(
    protected CalendarApiService $calendarApi,
    protected SaintPagePublicationPolicy $saintPagePublicationPolicy,
    protected SaintPageUrlBuilder $saintPageUrlBuilder,
    protected IconRenderResolver $iconRenderResolver,
    protected ?LiturgicalTextRowNormalizer $liturgicalTextRowNormalizer = NULL,
    protected ?LanguageManagerInterface $interfaceLanguageManager = NULL,
    protected ?BlockManagerInterface $blockManager = NULL,
    protected ?TimeInterface $time = NULL,
    ?ModuleHandlerInterface $module_handler = NULL,
  ) {
    $this->moduleHandler = $module_handler;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('orthodox_calendar.api'),
      $container->get('orthodox_calendar.saint_page_publication_policy'),
      $container->get('orthodox_calendar.saint_page_url_builder'),
      $container->get('orthodox_calendar.icon_render_resolver'),
      $container->get('orthodox_calendar.liturgical_text_row_normalizer'),
      $container->get('language_manager'),
      $container->get('plugin.manager.block'),
      $container->get('datetime.time'),
      $container->get('module_handler'),
    );
  }

  /**
   * Renders the frontend redirect page for today's calendar date.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function todayRedirectPage(): array {
    $today = new \DateTimeImmutable('now', $this->getSiteTimezone());
    $todayUrl = Url::fromRoute('orthodox_calendar.day', [
      'year' => $today->format('Y'),
      'month' => $today->format('m'),
      'day' => $today->format('d'),
    ])->toString();

    // Skip aliases for the sample day so its date can always be replaced.
    $sampleUrl = Url::fromRoute('orthodox_calendar.day', [
      'year' => '2000',
      'month' => '01',
      'day' => '01',
    ], ['alias' => TRUE])->toString();

    $build = [
      '#theme' => 'orthodox_calendar_today_redirect',
      '#noscript_today_url' => $todayUrl,
      '#attached' => [
        'library' => [
          'orthodox_calendar/today_redirect',
        ],
        'drupalSettings' => [
          'orthodoxCalendarToday' => [
            'day_url_template' => str_replace('/2000/01/01', '/__YEAR__/__MONTH__/__DAY__', $sampleUrl),
          ],
        ],
        'http_header' => [
          ['X-Drupal-Cache-Max-Age', '0'],
        ],
      ],
      '#cache' => [
        'max-age' => 0,
      ],
    ];

    $this->alterPageBuild($build, ['page' => 'landing']);

    return $build;
  }

  /**
   * Lets other modules add to a calendar page render array.
   *
   * @param array<string, mixed> $build
   *   The render array.
   * @param array<string, mixed> $context
   *   Context passed to hook_orthodox_calendar_page_build_alter().
   */
  protected function alterPageBuild(array &$build, array $context): void {
    $this->moduleHandler?->alter('orthodox_calendar_page_build', $build, $context);
  }

  /**
   * Builds the month calendar block when the day page should embed it.
   *
   * @return array<string, mixed>
   *   The block render array, or an empty array.
   */
  private function buildEmbeddedCalendarBlock(): array {
    if (
      !$this->blockManager instanceof BlockManagerInterface
      || !$this->config('orthodox_calendar.settings')->get('day_page_embed_month_block')
    ) {
      return [];
    }

    $calendarBlockPlugin = $this->blockManager->createInstance('orthodox_calendar_block');

    return $calendarBlockPlugin instanceof BlockPluginInterface
      ? $calendarBlockPlugin->build()
      : [];
  }

  /**
   * Displays the calendar day page.
   *
   * @param string $year
   *   The year (YYYY).
   * @param string $month
   *   The month (MM).
   * @param string $day
   *   The day (DD).
   *
   * @return array<string, mixed>
   *   A render array.
   *
   * @SuppressWarnings(PHPMD.ExcessiveMethodLength)
   */
  public function view(string $year, string $month, string $day): array {
    // Validate date format.
    if (!$this->isValidDate($year, $month, $day)) {
      throw new NotFoundHttpException();
    }

    // Fetch data from API (cached via CalendarApiService).
    $dayData = $this->calendarApi->getDayData($year, $month, $day);

    if (!$dayData) {
      throw new NotFoundHttpException();
    }

    // Current date.
    $currentDate = new \DateTimeImmutable(sprintf('%s-%s-%s', $year, $month, $day), $this->getSiteTimezone());
    $saintPagesPublic = $this->saintPagePublicationPolicy->isPublicIndexable();

    // Yesterday.
    $yesterday = $this->buildAdjacentDayNavigation($currentDate, '-1 day');

    // Tomorrow.
    $tomorrow = $this->buildAdjacentDayNavigation($currentDate, '+1 day');

    // New style date (formatted).
    $newStyle = $this->formatLocalizedDate($currentDate);

    // Old style date (formatted).
    $oldStyle = '';
    if (!empty($dayData['julianDate'])) {
      $julianDate = new \DateTimeImmutable((string) $dayData['julianDate'], $this->getSiteTimezone());
      $oldStyle = $this->formatLocalizedDate($julianDate);
    }

    $borderFeastExtraction = $this->extractBorderFeastTitlesFromSaints($dayData['saints'] ?? []);
    $bannerSaintExtraction = $this->extractBannerSaintItems($borderFeastExtraction['saints']);
    $iconItems = $this->buildIconItems($dayData);
    $apiLanguage = $this->calendarApi->normalizeRequestedLanguage(
      $this->interfaceLanguageManager?->getCurrentLanguage()->getId() ?? 'ru',
    );
    $hymnographyById = [];
    $akathistsById = [];
    $canonsById = [];
    if ($saintPagesPublic) {
      $saintIds = $this->collectSaintIds(array_merge(
        $bannerSaintExtraction['saints'],
        $bannerSaintExtraction['banner_saints']
      ));
      $hymnographyById = $this->calendarApi->getHymnographyByIds($saintIds, $apiLanguage);
      $akathistsById = $this->calendarApi->getAkathistsByIds($saintIds, $apiLanguage);
      $canonsById = $this->calendarApi->getCanonsByIds($saintIds, $apiLanguage);
    }
    $dayRouteParams = [
      'year' => $year,
      'month' => $month,
      'day' => $day,
    ];
    $dayData['saints'] = $this->addSaintDetailUrls(
      is_array($dayData['saints'] ?? NULL) ? $dayData['saints'] : [],
      $hymnographyById,
      $akathistsById,
      $canonsById,
      $dayRouteParams,
      $saintPagesPublic,
    );
    $saintGroups = $this->buildSaintGroups(
      $bannerSaintExtraction['saints'],
      $hymnographyById,
      $akathistsById,
      $canonsById,
      $dayRouteParams,
      $saintPagesPublic,
      $this->buildRenderedTheotokosSaintMap($iconItems['theotokos']),
    );
    $bannerSaintItems = $this->buildBannerSaintItems(
      $bannerSaintExtraction['banner_saints'],
      $hymnographyById,
      $akathistsById,
      $canonsById,
      $dayRouteParams,
      $saintPagesPublic,
    );
    $calendarBlock = $this->buildEmbeddedCalendarBlock();

    $build = [
      '#theme' => 'orthodox_calendar_day',
      '#date' => $this->getTitle($year, $month, $day),
      '#year' => $year,
      '#month' => $month,
      '#day' => $day,
      '#data' => $dayData,
      '#saint_groups' => $saintGroups,
      '#banner_saint_items' => $bannerSaintItems,
      '#pentecost_week_banner_title' => $this->buildPentecostWeekBannerTitle($dayData, $currentDate),
      '#border_feast_titles' => $borderFeastExtraction['titles'],
      '#feast_icon_items' => $iconItems['feasts'],
      '#theotokos_icon_items' => $iconItems['theotokos'],
      '#saint_icon_items' => $iconItems['saints'],
      '#additional_sections' => [],
      '#calendar_block' => $calendarBlock,
      '#yesterday' => $yesterday,
      '#tomorrow' => $tomorrow,
      '#new_style' => $newStyle,
      '#old_style' => $oldStyle,
      '#day_of_week' => mb_strtoupper($dayData['dayOfWeek'] ?? ''),
      '#attached' => [
        'library' => [
          'orthodox_calendar/day_page',
        ],
        'drupalSettings' => [
          'orthodoxCalendarDayPage' => [
            'embeddedMonthSidebar' => $calendarBlock !== [],
          ],
        ],
      ],
      '#cache' => [
        'tags' => [
          $this->calendarApi->cacheTag(),
          sprintf('orthodox_calendar:month:%s:%s', $year, $month),
          IconRegistryRepository::ICON_CACHE_TAG,
          'config:orthodox_calendar.settings',
        ],
        'contexts' => ['url.path', 'languages:language_interface'],
        'max-age' => $this->getDayCacheMaxAge(),
      ],
    ];

    $this->alterPageBuild($build, [
      'page' => 'day',
      'year' => $year,
      'month' => $month,
      'day' => $day,
      'day_data' => $dayData,
    ]);

    return $build;
  }

  /**
   * Returns the remaining lifetime of the shared day-data cache boundary.
   */
  private function getDayCacheMaxAge(): int {
    $timestamp = $this->time?->getRequestTime() ?? time();

    return $this->calendarApi->getDayCacheMaxAge($timestamp);
  }

  /**
   * Formats a date for the current interface language.
   *
   * @param \DateTimeInterface $date
   *   The date object.
   *
   * @return string
   *   The formatted date.
   */
  protected function formatLocalizedDate(\DateTimeInterface $date): string {
    if ($this->interfaceLanguageManager?->getCurrentLanguage()->getId() !== 'ru') {
      return $date->format('j F');
    }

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
   * Builds the Pentecost-cycle week title for the day-page gold panel.
   *
   * @param array<string, mixed> $dayData
   *   Day data payload from API.
   * @param \DateTimeImmutable $date
   *   Current calendar page date.
   */
  private function buildPentecostWeekBannerTitle(array $dayData, \DateTimeImmutable $date): ?string {
    $week = $dayData['weekAfterPentecost'] ?? NULL;
    if (!is_int($week) || $week < 1) {
      return NULL;
    }

    $prefix = $date->format('w') === '0' ? 'Неделя' : 'Седмица';
    return sprintf('%s %d-я по Пятидесятнице', $prefix, $week);
  }

  /**
   * Generates the page title for the calendar day.
   *
   * @param string $year
   *   The year (YYYY).
   * @param string $month
   *   The month (MM).
   * @param string $day
   *   The day (DD).
   *
   * @return string
   *   The page title.
   */
  public function getTitle(string $year, string $month, string $day): string {
    if (!$this->isValidDate($year, $month, $day)) {
      throw new NotFoundHttpException();
    }

    $date = new \DateTimeImmutable(sprintf('%s-%s-%s', $year, $month, $day), $this->getSiteTimezone());
    return $this->formatLocalizedDate($date) . ' ' . $date->format('Y');
  }

  /**
   * Validates if the given year, month, and day form a valid date.
   *
   * @param string $year
   *   The year (YYYY).
   * @param string $month
   *   The month (MM).
   * @param string $day
   *   The day (DD).
   *
   * @return bool
   *   TRUE if valid, FALSE otherwise.
   */
  protected function isValidDate(string $year, string $month, string $day): bool {
    $yearInt = (int) $year;
    return $yearInt >= CalendarApiService::MIN_YEAR
      && $yearInt <= CalendarApiService::MAX_YEAR
      && checkdate((int) $month, (int) $day, $yearInt);
  }

  /**
   * Builds icon items from the local icon registry.
   *
   * @param array $dayData
   *   Day data payload from API.
   *
   * @return array{feasts: array<int, array<string, mixed>>, theotokos: array<int, array<string, mixed>>, saints: array<int, array<string, mixed>>}
   *   Icon items prepared for Twig rendering.
   */
  protected function buildIconItems(array $dayData): array {
    $iconItems = [
      'feasts' => [],
      'theotokos' => [],
      'saints' => [],
    ];
    $seenItems = [];

    $events = is_array($dayData['events'] ?? NULL) ? $dayData['events'] : [];
    $theotokosIcons = is_array($dayData['icons_of_theotokos'] ?? NULL) ? $dayData['icons_of_theotokos'] : [];
    $saints = is_array($dayData['saints'] ?? NULL) ? $dayData['saints'] : [];

    $this->appendEventIconItems($iconItems['feasts'], $seenItems, $events);
    $this->appendTheotokosIconItems($iconItems['theotokos'], $seenItems, $theotokosIcons);
    $this->appendSaintIconItems($iconItems, $seenItems, $saints);

    return $iconItems;
  }

  /**
   * Adds saint-page links to day data when public detail content exists.
   *
   * @param array<int, mixed> $saints
   *   Saint data from the API.
   * @param array<string, array<string, mixed>> $hymnographyById
   *   Hymnography data keyed by saint ID.
   * @param array<string, array<string, mixed>> $akathistsById
   *   Akathist data keyed by saint ID.
   * @param array<string, array<string, mixed>> $canonsById
   *   Canon data keyed by saint ID.
   * @param array<string, string> $dayRouteParams
   *   Route parameters for saint detail links.
   * @param bool $saintPagesPublic
   *   Whether saint pages are public and indexable.
   *
   * @return array<int, mixed>
   *   Saint data with details_url where available.
   *
   * @SuppressWarnings(PHPMD.BooleanArgumentFlag)
   */
  protected function addSaintDetailUrls(
    array $saints,
    array $hymnographyById,
    array $akathistsById,
    array $canonsById,
    array $dayRouteParams,
    bool $saintPagesPublic,
  ): array {
    if (!$saintPagesPublic) {
      return $saints;
    }

    foreach ($saints as &$saint) {
      if (!is_array($saint)) {
        continue;
      }

      $saintId = trim((string) ($saint['id'] ?? ''));
      if ($saintId === '' || !$this->hasSaintDetailContent($saintId, $hymnographyById, $akathistsById, $canonsById)) {
        continue;
      }

      $saint['details_url'] = $this->saintPageUrlBuilder->buildUrl(
        (string) $dayRouteParams['year'],
        (string) $dayRouteParams['month'],
        (string) $dayRouteParams['day'],
        $saintId,
      );
    }
    unset($saint);

    return $saints;
  }

  /**
   * Returns TRUE when the API item advertises one or more icons.
   *
   * @param array<string, mixed> $item
   *   Icon-capable API payload item.
   */
  protected function itemHasIconSource(array $item): bool {
    return $this->countAdvertisedIcons($item) > 0;
  }

  /**
   * Counts icon entries advertised by the API payload item.
   *
   * @param array<string, mixed> $item
   *   Icon-capable API payload item.
   */
  protected function countAdvertisedIcons(array $item): int {
    $advertised = [];

    $legacyIconUrl = trim((string) ($item['icon_url'] ?? ''));
    if ($legacyIconUrl !== '') {
      $advertised[$legacyIconUrl] = TRUE;
    }

    if (!empty($item['icons']) && is_array($item['icons'])) {
      foreach ($item['icons'] as $icon) {
        if (!is_array($icon)) {
          continue;
        }
        $iconUrl = trim((string) ($icon['url'] ?? $icon['icon_url'] ?? ''));
        if ($iconUrl !== '') {
          $advertised[$iconUrl] = TRUE;
        }
      }
    }

    return count($advertised);
  }

  /**
   * Builds a singular caption for one rendered icon card.
   *
   * Image captions should describe one icon, even when the upstream saint
   * title is phrased as a feast of multiple icons.
   */
  protected function buildIconCaption(string $name): string {
    $caption = trim($name);

    if ($caption === '' || !preg_match('/^Иконы\b/u', $caption)) {
      return $caption;
    }

    $caption = preg_replace('/^Иконы\b/u', 'Икона', $caption, 1) ?? $caption;

    return preg_replace('/,\s*именуемой\b/u', ', именуемая', $caption, 1) ?? $caption;
  }

  /**
   * Adds one icon item only once across all day-page galleries.
   *
   * @param array<int, array<string, mixed>> $items
   *   Target gallery bucket.
   * @param array<string, bool> $seenItems
   *   Cross-gallery seen lookup.
   * @param string $sourceType
   *   Icon source type.
   * @param string $sourceId
   *   Icon source identifier.
   * @param int $iconDelta
   *   Icon variant delta.
   * @param array<string, mixed> $item
   *   Item payload to append.
   */
  protected function appendIconItem(array &$items, array &$seenItems, string $sourceType, string $sourceId, int $iconDelta, array $item): void {
    $dedupeKey = sprintf('%s|%s|%d', $sourceType, $sourceId, $iconDelta);
    if (isset($seenItems[$dedupeKey])) {
      return;
    }

    $seenItems[$dedupeKey] = TRUE;
    $items[] = $item;
  }

  /**
   * Returns TRUE when the saint is a fixed feast entry.
   */
  protected function isFixedFeastSaint(int $typeId): bool {
    return in_array($typeId, [1, 2], TRUE);
  }

  /**
   * Returns TRUE when a saint should render in the feast icon carousel.
   *
   * @param array<string, mixed> $saint
   *   Saint payload from the API.
   * @param int $typeId
   *   Canonical saint type ID.
   */
  protected function saintSupportsFeastCarouselIcons(array $saint, int $typeId): bool {
    return $this->isFixedFeastSaint($typeId) || $this->isGoldenBannerItem($saint);
  }

  /**
   * Returns TRUE when an event should render in the feast icon carousel.
   *
   * @param array<string, mixed> $event
   *   Event payload from the API.
   */
  protected function eventSupportsFeastCarouselIcons(array $event): bool {
    return in_array((string) ($event['kind'] ?? ''), ['feast', 'event'], TRUE);
  }

  /**
   * Returns the configured site timezone with UTC fallback.
   */
  protected function getSiteTimezone(): \DateTimeZone {
    $timezoneName = (string) ($this->config('system.date')->get('timezone.default') ?: date_default_timezone_get());
    try {
      return new \DateTimeZone($timezoneName);
    }
    catch (\Exception) {
      return new \DateTimeZone('UTC');
    }
  }

  /**
   * Builds navigation for an adjacent supported calendar day.
   *
   * @return array{date: string, url: string}|null
   *   Navigation data, or NULL when the adjacent day is outside API years.
   */
  protected function buildAdjacentDayNavigation(
    \DateTimeImmutable $currentDate,
    string $modifier,
  ): ?array {
    $adjacentDate = $currentDate->modify($modifier);
    $year = (int) $adjacentDate->format('Y');
    if ($year < CalendarApiService::MIN_YEAR || $year > CalendarApiService::MAX_YEAR) {
      return NULL;
    }

    return [
      'date' => $adjacentDate->format('d.m'),
      'url' => $this->buildDayUrl(
        $adjacentDate->format('Y'),
        $adjacentDate->format('m'),
        $adjacentDate->format('d'),
      ),
    ];
  }

  /**
   * Builds saint groups ordered by type ID.
   *
   * @param array $saints
   *   Saint data from the API.
   * @param array<string, array<string, mixed>> $hymnographyById
   *   Hymnography data keyed by saint ID.
   * @param array<string, array<string, mixed>> $akathistsById
   *   Akathist data keyed by saint ID.
   * @param array<string, array<string, mixed>> $canonsById
   *   Canon data keyed by saint ID.
   * @param array<string, string>|null $dayRouteParams
   *   Optional route parameters for saint detail links.
   * @param bool $saintPagesPublic
   *   Whether saint pages are public and indexable.
   * @param array<string, bool> $renderedTheotokosSaintMap
   *   Theotokos saint IDs with resolved local gallery output.
   *
   * @return array<int, array{type_id: int, saints: array<int, array<string, mixed>>, render_saints: bool}>
   *   Groups in display order. Each saints entry is either a prepared saint
   *   item or, for a joint commemoration whose lead is present, a folded entry
   *   shaped as {is_group: true, group_id: string, members: array<int,
   *   array<string, mixed>>, render_in_list: bool} placed in the lead's
   *   section at the lead's position. Members carry a precomputed separator.
   *
   * @SuppressWarnings(PHPMD.CyclomaticComplexity)
   * @SuppressWarnings(PHPMD.NPathComplexity)
   * @SuppressWarnings(PHPMD.BooleanArgumentFlag)
   */
  protected function buildSaintGroups(
    array $saints,
    array $hymnographyById = [],
    array $akathistsById = [],
    array $canonsById = [],
    ?array $dayRouteParams = NULL,
    bool $saintPagesPublic = FALSE,
    array $renderedTheotokosSaintMap = [],
  ): array {
    $prepared = [];
    $seen = [];

    foreach ($saints as $saint) {
      if (!is_array($saint)) {
        continue;
      }

      $typeIdRaw = $saint['typeId'] ?? NULL;
      if ($typeIdRaw === 1 || $typeIdRaw === '1' || $typeIdRaw === 2 || $typeIdRaw === '2') {
        continue;
      }

      $typeId = is_numeric($typeIdRaw) ? (int) $typeIdRaw : 9999;
      $name = $this->trackUniqueSaintNameByType($seen, $saint['name'] ?? NULL, $typeId);
      if ($name === NULL) {
        continue;
      }

      $sortTypeId = $this->isTheotokosIconSaint($typeId, $name) ? 10000 : $typeId;

      if (is_numeric($typeIdRaw)) {
        $saint['typeId'] = $typeId;
      }

      $saintId = trim((string) ($saint['id'] ?? ''));
      $saint['id'] = $saintId;
      $saint['render_in_list'] = !(
        $sortTypeId === 10000
        && $saintId !== ''
        && isset($renderedTheotokosSaintMap[$saintId])
      );
      $hasHymnographyContent = $saintId !== ''
        && $this->hasHymnographyContent($hymnographyById[$saintId] ?? []);
      $hasSaintDetailContent = $saintId !== ''
        && $this->hasSaintDetailContent($saintId, $hymnographyById, $akathistsById, $canonsById);
      $saint['has_hymnography_content'] = $hasHymnographyContent;
      $saint['has_saint_detail_content'] = $hasSaintDetailContent;

      if (
        $saintPagesPublic
        && $hasSaintDetailContent
        && is_array($dayRouteParams)
        && isset($dayRouteParams['year'], $dayRouteParams['month'], $dayRouteParams['day'])
      ) {
        $saint['details_url'] = $this->saintPageUrlBuilder->buildUrl(
          $dayRouteParams['year'],
          $dayRouteParams['month'],
          $dayRouteParams['day'],
          $saintId,
        );
      }

      $prepared[] = ['saint' => $saint, 'section' => $sortTypeId];
    }

    if ($prepared === []) {
      return [];
    }

    $groups = $this->placePreparedSaintsInSections($prepared);
    ksort($groups, SORT_NUMERIC);
    $ordered = [];
    foreach ($groups as $typeId => $group) {
      $ordered[] = [
        'type_id' => $typeId,
        'saints' => $group,
        'render_saints' => in_array(TRUE, array_column($group, 'render_in_list'), TRUE),
      ];
    }

    return $ordered;
  }

  /**
   * Places prepared saints into sections, folding joint commemorations.
   *
   * Members of a joint commemoration follow their lead's section and are
   * folded into one entry at the lead's position. Members whose lead is not
   * among the prepared saints stay ungrouped in their own section.
   *
   * @param array<int, array{saint: array<string, mixed>, section: int}> $prepared
   *   Prepared saints with their own section keys, in API order.
   *
   * @return array<int, array<int, array<string, mixed>>>
   *   Section entries keyed by section key.
   */
  protected function placePreparedSaintsInSections(array $prepared): array {
    $leadIndexes = $this->getCommemorationGroupLeadIndexes($prepared);
    $sections = [];
    $slots = [];
    $members = [];
    foreach ($prepared as $index => $entry) {
      $groupId = $this->getCommemorationGroupId($entry['saint']);
      if ($groupId === NULL || !isset($leadIndexes[$groupId])) {
        $sections[$entry['section']][] = $entry['saint'];
        continue;
      }

      $members[$groupId][] = $entry['saint'];
      if ($leadIndexes[$groupId] === $index) {
        $sections[$entry['section']][] = [];
        $slots[$groupId] = [$entry['section'], array_key_last($sections[$entry['section']])];
      }
    }

    foreach ($slots as $groupId => [$section, $position]) {
      $sections[$section][$position] = $this->buildCommemorationGroupEntry((string) $groupId, $members[$groupId]);
    }

    return $sections;
  }

  /**
   * Returns the prepared-saint index of each joint commemoration lead.
   *
   * @param array<int, array{saint: array<string, mixed>, section: int}> $prepared
   *   Prepared saints with their own section keys, in API order.
   *
   * @return array<string, int>
   *   Lead indexes keyed by group ID; the first lead found wins.
   */
  protected function getCommemorationGroupLeadIndexes(array $prepared): array {
    $leadIndexes = [];
    foreach ($prepared as $index => $entry) {
      $groupId = $this->getCommemorationGroupId($entry['saint']);
      if ($groupId !== NULL && !isset($leadIndexes[$groupId]) && $this->isCommemorationGroupLead($entry['saint'])) {
        $leadIndexes[$groupId] = $index;
      }
    }

    return $leadIndexes;
  }

  /**
   * Builds a folded joint commemoration entry for the saints list.
   *
   * @param string $groupId
   *   Commemoration group ID.
   * @param array<int, array<string, mixed>> $members
   *   Prepared member saint items.
   *
   * @return array{is_group: true, group_id: string, members: array<int, array<string, mixed>>, render_in_list: bool}
   *   Folded entry with members ordered by group position.
   */
  protected function buildCommemorationGroupEntry(string $groupId, array $members): array {
    usort($members, fn (array $left, array $right): int => $this->getCommemorationGroupPosition($left) <=> $this->getCommemorationGroupPosition($right));

    $renderInList = FALSE;
    foreach ($members as $delta => $member) {
      $members[$delta]['separator'] = $delta === 0 ? '' : $this->getCommemorationMemberSeparator((string) ($member['name'] ?? ''));
      $renderInList = $renderInList || !empty($member['render_in_list']);
    }

    return [
      'is_group' => TRUE,
      'group_id' => $groupId,
      'members' => $members,
      'render_in_list' => $renderInList,
    ];
  }

  /**
   * Returns the joint commemoration group ID of a saint item, if any.
   *
   * @param array<string, mixed> $saint
   *   Saint item payload.
   */
  protected function getCommemorationGroupId(array $saint): ?string {
    $group = $saint['group'] ?? NULL;
    if (!is_array($group) || !is_scalar($group['id'] ?? NULL)) {
      return NULL;
    }

    $groupId = trim((string) $group['id']);
    return $groupId === '' ? NULL : $groupId;
  }

  /**
   * Checks whether a saint item is the lead of its joint commemoration.
   *
   * @param array<string, mixed> $saint
   *   Saint item payload with a group.
   */
  protected function isCommemorationGroupLead(array $saint): bool {
    $group = is_array($saint['group'] ?? NULL) ? $saint['group'] : [];
    if ($this->parseCommemorationGroupPosition($group['position'] ?? NULL) === 0) {
      return TRUE;
    }

    $saintId = trim((string) ($saint['id'] ?? ''));
    $leadId = $group['leadId'] ?? NULL;

    return $saintId !== '' && is_scalar($leadId) && trim((string) $leadId) === $saintId;
  }

  /**
   * Returns the member position within its joint commemoration.
   *
   * @param array<string, mixed> $saint
   *   Saint item payload with a group.
   */
  protected function getCommemorationGroupPosition(array $saint): int {
    $position = is_array($saint['group'] ?? NULL) ? ($saint['group']['position'] ?? NULL) : NULL;
    $parsed = $this->parseCommemorationGroupPosition($position);
    if ($parsed !== NULL) {
      return $parsed;
    }

    return $this->isCommemorationGroupLead($saint) ? 0 : PHP_INT_MAX;
  }

  /**
   * Parses a group position, accepting only non-negative integers.
   *
   * @param mixed $position
   *   Raw position value from the API payload.
   *
   * @return int|null
   *   The position, or NULL when it is missing or malformed.
   */
  protected function parseCommemorationGroupPosition(mixed $position): ?int {
    if (is_int($position)) {
      return $position >= 0 ? $position : NULL;
    }

    if (is_string($position) && ctype_digit($position)) {
      return (int) $position;
    }

    return NULL;
  }

  /**
   * Returns the text printed before a non-first joint commemoration member.
   *
   * Members joined by a leading conjunction ("и ...") take a plain space.
   *
   * @param string $name
   *   Member saint name.
   */
  protected function getCommemorationMemberSeparator(string $name): string {
    return mb_strtolower(mb_substr(trim($name), 0, 2)) === 'и ' ? ' ' : ', ';
  }

  /**
   * Builds flat banner saint items while preserving saint detail links.
   *
   * @param array $saints
   *   Saint data from the API.
   * @param array<string, array<string, mixed>> $hymnographyById
   *   Hymnography data keyed by saint ID.
   * @param array<string, array<string, mixed>> $akathistsById
   *   Akathist data keyed by saint ID.
   * @param array<string, array<string, mixed>> $canonsById
   *   Canon data keyed by saint ID.
   * @param array<string, string>|null $dayRouteParams
   *   Optional route parameters for saint detail links.
   * @param bool $saintPagesPublic
   *   Whether saint pages are public and indexable.
   *
   * @return array<int, array<string, mixed>>
   *   Prepared banner saint items.
   *
   * @SuppressWarnings(PHPMD.BooleanArgumentFlag)
   * @SuppressWarnings(PHPMD.CyclomaticComplexity)
   * @SuppressWarnings(PHPMD.NPathComplexity)
   */
  protected function buildBannerSaintItems(
    array $saints,
    array $hymnographyById = [],
    array $akathistsById = [],
    array $canonsById = [],
    ?array $dayRouteParams = NULL,
    bool $saintPagesPublic = FALSE,
  ): array {
    $items = [];
    $seen = [];

    foreach ($saints as $saint) {
      if (!is_array($saint)) {
        continue;
      }

      if (!$this->isGoldenBannerItem($saint)) {
        continue;
      }

      $typeIdRaw = $saint['typeId'] ?? NULL;
      $typeId = is_numeric($typeIdRaw) ? (int) $typeIdRaw : 9999;
      $name = $this->trackUniqueSaintNameByType(
        $seen,
        $saint['name'] ?? NULL,
        self::HISTORICAL_EVENT_DISPLAY_TYPE_ID,
      );
      if ($name === NULL) {
        continue;
      }

      if (is_numeric($typeIdRaw)) {
        $saint['typeId'] = $typeId;
      }
      $saintId = trim((string) ($saint['id'] ?? ''));
      $saint['id'] = $saintId;
      $hasHymnographyContent = $saintId !== ''
        && $this->hasHymnographyContent($hymnographyById[$saintId] ?? []);
      $hasSaintDetailContent = $saintId !== ''
        && $this->hasSaintDetailContent($saintId, $hymnographyById, $akathistsById, $canonsById);
      $saint['has_hymnography_content'] = $hasHymnographyContent;
      $saint['has_saint_detail_content'] = $hasSaintDetailContent;

      if (
        $saintPagesPublic
        && $hasSaintDetailContent
        && is_array($dayRouteParams)
        && isset($dayRouteParams['year'], $dayRouteParams['month'], $dayRouteParams['day'])
      ) {
        $saint['details_url'] = $this->saintPageUrlBuilder->buildUrl(
          $dayRouteParams['year'],
          $dayRouteParams['month'],
          $dayRouteParams['day'],
          $saintId,
        );
      }

      $items[] = $saint;
    }

    return $items;
  }

  /**
   * Extracts border-feast labels from saints and returns cleaned saint items.
   *
   * Border-feast labels are entries like "Предпразднство ...",
   * "Попразднство ...", or "Отдание ...". They should be rendered in the
   * top titles block (blue highlight), not in the saints list.
   *
   * @param array $saints
   *   Saint data from the API.
   *
   * @return array{saints: array<int, array<string, mixed>>, titles: array<int, string>}
   *   Cleaned saints and extracted border-feast titles.
   */
  protected function extractBorderFeastTitlesFromSaints(array $saints): array {
    $titles = [];
    $filteredSaints = [];
    $seenTitles = [];

    foreach ($saints as $saint) {
      if (!is_array($saint)) {
        continue;
      }

      $name = trim((string) ($saint['name'] ?? ''));
      if ($name === '') {
        $filteredSaints[] = $saint;
        continue;
      }

      $parsed = $this->parseBorderFeastSaintName($name);
      if ($parsed === NULL) {
        $filteredSaints[] = $saint;
        continue;
      }

      $titleKey = mb_strtolower($parsed['title']);
      if (!isset($seenTitles[$titleKey])) {
        $seenTitles[$titleKey] = TRUE;
        $titles[] = $parsed['title'];
      }

      if ($parsed['remainder'] !== '') {
        $saint['name'] = $parsed['remainder'];
        $filteredSaints[] = $saint;
      }
    }

    return [
      'saints' => $filteredSaints,
      'titles' => $titles,
    ];
  }

  /**
   * Extracts banner saint items that should render inside the gold panel.
   *
   * @param array $saints
   *   Saint data from the API.
   *
   * @return array{saints: array<int, array<string, mixed>>, banner_saints: array<int, array<string, mixed>>}
   *   Saints for the lower list and saints for the banner.
   */
  protected function extractBannerSaintItems(array $saints): array {
    $filteredSaints = [];
    $bannerSaints = [];

    foreach ($saints as $saint) {
      if (!is_array($saint)) {
        continue;
      }

      if ($this->isGoldenBannerItem($saint)) {
        $bannerSaints[] = $saint;
        continue;
      }

      $filteredSaints[] = $saint;
    }

    return [
      'saints' => $filteredSaints,
      'banner_saints' => $bannerSaints,
    ];
  }

  /**
   * Returns TRUE when a saint item belongs in the day-page gold panel.
   *
   * The API's canonical taxonomy remains in typeId. displayTypeId is an
   * optional presentation override and is used only for placement decisions.
   *
   * @param array<string, mixed> $item
   *   Saint item payload from the API.
   */
  protected function isGoldenBannerItem(array $item): bool {
    return $this->getEffectiveDisplayTypeId($item) === self::HISTORICAL_EVENT_DISPLAY_TYPE_ID;
  }

  /**
   * Returns the presentation type without changing canonical type.
   *
   * @param array<string, mixed> $item
   *   Saint item payload from the API.
   */
  protected function getEffectiveDisplayTypeId(array $item): ?int {
    $displayTypeId = $item['displayTypeId'] ?? NULL;
    if (is_numeric($displayTypeId)) {
      return (int) $displayTypeId;
    }

    $typeId = $item['typeId'] ?? NULL;
    return is_numeric($typeId) ? (int) $typeId : NULL;
  }

  /**
   * Returns a normalized saint name only when it is unique for the type.
   *
   * @param array<string, bool> $seen
   *   Previously encountered saint name and type combinations.
   * @param mixed $name
   *   Raw saint name from the API.
   * @param int $typeId
   *   Saint type used for deduplication.
   *
   * @return string|null
   *   Normalized saint name, or NULL when empty or already encountered.
   */
  protected function trackUniqueSaintNameByType(array &$seen, mixed $name, int $typeId): ?string {
    $name = trim((string) ($name ?? ''));
    if ($name === '') {
      return NULL;
    }

    $dedupeKey = mb_strtolower($name) . '|' . $typeId;
    if (isset($seen[$dedupeKey])) {
      return NULL;
    }

    $seen[$dedupeKey] = TRUE;
    return $name;
  }

  /**
   * Parses a saint name and extracts border-feast title from its prefix.
   *
   * Some source entries may include an additional saint after a period
   * (e.g. "Предпразднство ... . Мч. ..."). In that case, the prefix is
   * extracted as a border-feast title and the suffix is returned as remainder.
   *
   * @param string $name
   *   Raw saint name.
   *
   * @return array{title: string, remainder: string}|null
   *   Parsed title and remainder, or NULL if name is not a border-feast label.
   */
  protected function parseBorderFeastSaintName(string $name): ?array {
    $normalized = trim($name);
    if ($normalized === '' || !$this->isBorderFeastTitle($normalized)) {
      return NULL;
    }

    $parts = preg_split('/\.\s+/u', $normalized, 2);
    $title = trim($parts[0] ?? '');
    if ($title === '') {
      return NULL;
    }

    $remainder = trim($parts[1] ?? '');

    return [
      'title' => $title,
      'remainder' => $remainder,
    ];
  }

  /**
   * Checks whether a label is a border-feast title.
   */
  protected function isBorderFeastTitle(string $label): bool {
    $normalized = mb_strtolower(trim($label));
    if ($normalized === '') {
      return FALSE;
    }

    return (bool) preg_match('/^(предпраздн|попраздн|отдание|forefeast|afterfeast|leave[- ]taking)/u', $normalized);
  }

  /**
   * Checks if a saint item represents an icon of Theotokos.
   *
   * @param int $typeId
   *   Normalized type ID.
   * @param string $name
   *   Normalized saint name.
   *
   * @return bool
   *   TRUE when item is a Theotokos icon entry.
   */
  protected function isTheotokosIconSaint(int $typeId, string $name): bool {
    if ($typeId === 17) {
      return TRUE;
    }

    $lowerName = mb_strtolower($name);
    $isIcon = mb_stripos($lowerName, 'икон') !== FALSE;
    $isTheotokos = mb_stripos($lowerName, 'богородиц') !== FALSE || mb_stripos($lowerName, 'божией матери') !== FALSE;

    return $isIcon && $isTheotokos;
  }

  /**
   * Builds a day page URL.
   */
  protected function buildDayUrl(string $year, string $month, string $day): string {
    return Url::fromRoute('orthodox_calendar.day', [
      'year' => $year,
      'month' => $month,
      'day' => $day,
    ])->toString();
  }

  /**
   * Collects unique saint IDs from day payload.
   *
   * @param array $saints
   *   Saint list.
   *
   * @return array<int, string>
   *   Unique saint IDs.
   */
  protected function collectSaintIds(array $saints): array {
    $ids = [];
    foreach ($saints as $saint) {
      if (!is_array($saint)) {
        continue;
      }
      $id = trim((string) ($saint['id'] ?? ''));
      if ($id === '') {
        continue;
      }
      $ids[$id] = $id;
    }
    return array_values($ids);
  }

  /**
   * Builds a lookup of Theotokos saint IDs already backed by a local gallery.
   *
   * @param array<int, array<string, mixed>> $theotokosIconItems
   *   Renderable Theotokos icon items.
   *
   * @return array<string, bool>
   *   Saint IDs keyed for fast lookup.
   */
  protected function buildRenderedTheotokosSaintMap(array $theotokosIconItems): array {
    $renderedSaintIds = [];

    foreach ($theotokosIconItems as $item) {
      if (!is_array($item)) {
        continue;
      }

      $saintId = trim((string) ($item['id'] ?? ''));
      if ($saintId === '') {
        continue;
      }

      $renderedSaintIds[$saintId] = TRUE;
    }

    return $renderedSaintIds;
  }

  /**
   * Checks whether hymnography payload includes renderable content.
   */
  protected function hasHymnographyContent(array $item): bool {
    return $this->saintPagePublicationPolicy->hasMeaningfulContent($item);
  }

  /**
   * Checks whether a saint has a renderable detail page.
   *
   * @param string $saintId
   *   Saint ID.
   * @param array<string, array<string, mixed>> $hymnographyById
   *   Hymnography data keyed by saint ID.
   * @param array<string, array<string, mixed>> $akathistsById
   *   Akathist data keyed by saint ID.
   * @param array<string, array<string, mixed>> $canonsById
   *   Canon data keyed by saint ID.
   */
  protected function hasSaintDetailContent(string $saintId, array $hymnographyById, array $akathistsById, array $canonsById): bool {
    return $this->hasHymnographyContent($hymnographyById[$saintId] ?? [])
      || $this->hasLiturgicalTextRows($akathistsById[$saintId]['akathists'] ?? [], 'akathist')
      || $this->hasLiturgicalTextRows($canonsById[$saintId]['canons'] ?? [], 'canon');
  }

  /**
   * Checks whether an akathist/canon payload has at least one text row.
   */
  protected function hasLiturgicalTextRows(mixed $texts, string $textType): bool {
    return $this->getLiturgicalTextRowNormalizer()->hasContentRows($texts, $textType);
  }

  /**
   * Returns the shared liturgical text row normalizer.
   */
  protected function getLiturgicalTextRowNormalizer(): LiturgicalTextRowNormalizer {
    return $this->liturgicalTextRowNormalizer ?? new LiturgicalTextRowNormalizer();
  }

}
