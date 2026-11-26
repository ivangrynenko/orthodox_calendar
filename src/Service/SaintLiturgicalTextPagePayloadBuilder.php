<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Service;

use Symfony\Component\HttpFoundation\Request;
use Drupal\Component\Utility\Xss;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\GeneratedUrl;
use Drupal\Core\Routing\UrlGeneratorInterface;
use Drupal\orthodox_calendar\AccessibleIconNameBuilderTrait;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Builds akathist and canon page payloads for saint subpages.
 *
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity)
 * @SuppressWarnings(PHPMD.ExcessiveClassLength)
 * @SuppressWarnings(PHPMD.TooManyMethods)
 */
final readonly class SaintLiturgicalTextPagePayloadBuilder {

  use AccessibleIconNameBuilderTrait;

  /**
   * Supported text types keyed by route parameter.
   */
  private const TEXT_TYPES = [
    'akathist' => [
      'resource' => 'akathists',
      'label' => 'Акафист',
      'plural_label' => 'Акафисты',
      'content_surface' => 'akathist',
    ],
    'canon' => [
      'resource' => 'canons',
      'label' => 'Канон',
      'plural_label' => 'Каноны',
      'content_surface' => 'canon',
    ],
  ];

  /**
   * Liturgical text languages queried from the API, in display order.
   */
  private const TEXT_LANGUAGES = [
    'ru' => [
      'label' => 'Рус',
      'name' => 'Русский',
      'html_lang' => 'ru',
    ],
    'cu' => [
      'label' => 'ЦС',
      'name' => 'Церковнославянский',
      'html_lang' => 'cu',
    ],
    'en' => [
      'label' => 'En',
      'name' => 'English',
      'html_lang' => 'en',
    ],
  ];

  /**
   * HTML tags allowed in API-provided liturgical text bodies.
   */
  private const ALLOWED_HTML_TAGS = [
    'a',
    'br',
    'em',
    'i',
    'p',
    'small',
    'span',
    'strong',
    'sub',
    'sup',
  ];

  /**
   * Creates a new saint liturgical text payload builder.
   */
  public function __construct(
    private CalendarApiService $calendarApi,
    private IconRenderResolver $iconRenderResolver,
    private UrlGeneratorInterface $urlGenerator,
    private ConfigFactoryInterface $configFactory,
    private RequestStack $requestStack,
    private ?LiturgicalTextRowNormalizer $liturgicalTextRowNormalizer = NULL,
    private ?SaintPagePublicationPolicy $publicationPolicy = NULL,
  ) {}

  /**
   * Builds a page payload for one akathist or canon.
   *
   * @return array<string, mixed>|null
   *   Page payload, or NULL when unavailable.
   */
  public function buildTextPage(
    string $year,
    string $month,
    string $day,
    string $saintId,
    string $textType,
    string $textNumber,
  ): ?array {
    if (
      $this->publicationPolicy instanceof SaintPagePublicationPolicy
      && !$this->publicationPolicy->requestCanViewSaintPage()
    ) {
      return NULL;
    }

    $context = $this->buildPageContext($year, $month, $day, $saintId, $textType);
    if ($context === NULL) {
      return NULL;
    }

    $number = (int) $textNumber;
    $text = $this->findTextByNumber($context['texts'], $number);
    if ($text === NULL) {
      return NULL;
    }

    $variables = $this->buildVariables($context, $text);
    $activeLanguage = (string) ($variables['active_language'] ?? 'ru');
    $metadataLanguage = $this->selectMetadataTitleLanguage(
      is_array($variables['language_variants'] ?? NULL) ? $variables['language_variants'] : [],
      $activeLanguage,
    );
    $metadataText = $context['texts_by_language'][$metadataLanguage][$number]
      ?? $context['texts_by_language'][$activeLanguage][$number]
      ?? $text;
    $metadataTitleText = is_array($variables['language_variants'][$metadataLanguage]['text'] ?? NULL)
      ? $variables['language_variants'][$metadataLanguage]['text']
      : $variables['text'];

    return $variables + [
      'title' => $variables['text']['title'],
      'cache' => $context['cache'],
      'metadata_text' => $metadataText,
      'metadata_title_text' => $metadataTitleText,
      'render' => $this->buildRenderArray($variables),
    ];
  }

  /**
   * Builds text links for a saint page footer.
   *
   * @param string $year
   *   Gregorian year.
   * @param string $month
   *   Gregorian month.
   * @param string $day
   *   Gregorian day.
   * @param string $saintId
   *   Saint ID.
   * @param array<string, mixed> $akathistPayload
   *   Raw akathist API item.
   * @param array<string, mixed> $canonPayload
   *   Raw canon API item.
   *
   * @return array<int, array<string, string>>
   *   Link rows.
   */
  public function buildTextLinks(
    string $year,
    string $month,
    string $day,
    string $saintId,
    array $akathistPayload,
    array $canonPayload,
  ): array {
    return [
      ...$this->buildTextLinksForType($year, $month, $day, $saintId, 'akathist', $akathistPayload['akathists'] ?? []),
      ...$this->buildTextLinksForType($year, $month, $day, $saintId, 'canon', $canonPayload['canons'] ?? []),
    ];
  }

  /**
   * Returns the title for route title callbacks.
   */
  public function getTextTitle(
    string $year,
    string $month,
    string $day,
    string $saintId,
    string $textType,
    string $textNumber,
  ): ?string {
    $context = $this->buildPageContext($year, $month, $day, $saintId, $textType);
    if ($context === NULL) {
      return NULL;
    }

    $text = $this->findTextByNumber($context['texts'], (int) $textNumber);
    if ($text === NULL) {
      return NULL;
    }

    $variables = $this->buildVariables($context, $text);
    $metadataLanguage = $this->selectMetadataTitleLanguage(
      is_array($variables['language_variants'] ?? NULL) ? $variables['language_variants'] : [],
      (string) ($variables['active_language'] ?? 'ru'),
    );
    $metadataTitleText = is_array($variables['language_variants'][$metadataLanguage]['text'] ?? NULL)
      ? $variables['language_variants'][$metadataLanguage]['text']
      : $variables['text'];

    return (string) ($metadataTitleText['title'] ?? $variables['text']['title'] ?? ($this->extractTitle($text) ?: $context['type']['label']));
  }

  /**
   * Builds one render array from prepared variables.
   *
   * @param array<string, mixed> $variables
   *   Prepared text variables.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  public function buildRenderArray(array $variables): array {
    return [
      '#theme' => 'orthodox_calendar_liturgical_text',
      '#text' => $variables['text'],
      '#text_type' => $variables['text_type'],
      '#saint' => $variables['saint'],
      '#day' => $variables['day'],
      '#back_url' => $variables['back_url'],
      '#icon_item' => $variables['icon_item'],
      '#icon_items' => $variables['icon_items'],
      '#sections' => $variables['sections'],
      '#odes' => $variables['odes'],
      '#prayers' => $variables['prayers'],
      '#repeat_ending' => $variables['repeat_ending'],
      '#languages' => $variables['languages'],
      '#language_variants' => $variables['language_variants'],
      '#active_language' => $variables['active_language'],
      '#active_font_size' => $variables['active_font_size'],
      '#attach_day_page_library' => TRUE,
    ];
  }

  /**
   * Builds shared context for one saint text page.
   *
   * @return array<string, mixed>|null
   *   Context, or NULL when unavailable.
   */
  private function buildPageContext(string $year, string $month, string $day, string $saintId, string $textType): ?array {
    if (!isset(self::TEXT_TYPES[$textType]) || !checkdate((int) $month, (int) $day, (int) $year)) {
      return NULL;
    }

    $saintId = trim($saintId);
    if ($saintId === '') {
      return NULL;
    }

    $dayData = $this->calendarApi->getDayData($year, $month, $day);
    if (!is_array($dayData)) {
      return NULL;
    }

    $saint = $this->findSaint($dayData, $saintId);
    if ($saint === NULL) {
      return NULL;
    }

    $textsByLanguage = $this->buildTextsByLanguage($textType, $saintId);
    $texts = $textsByLanguage['ru'] ?? reset($textsByLanguage);
    if (!is_array($texts) || $texts === []) {
      return NULL;
    }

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
      'saint' => $saint,
      'saint_id' => $saintId,
      'text_type' => $textType,
      'type' => self::TEXT_TYPES[$textType],
      'texts' => $texts,
      'texts_by_language' => $textsByLanguage,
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
   * Returns the shared day-cache lifetime with a mock-safe fallback.
   */
  private function getDayCacheMaxAge(): int {
    $maxAge = $this->calendarApi->getDayCacheMaxAge(time());

    return $maxAge > 0 ? $maxAge : CalendarApiService::DAY_CACHE_TTL;
  }

  /**
   * Builds Twig variables for one text page.
   *
   * @param array<string, mixed> $context
   *   Shared page context.
   * @param array<string, mixed> $text
   *   Raw API text item.
   *
   * @return array<string, mixed>
   *   Twig variables.
   */
  private function buildVariables(array $context, array $text): array {
    $saintName = trim((string) ($context['saint']['name'] ?? $context['saint_id']));
    $saintTypeIdRaw = $context['saint']['typeId'] ?? NULL;
    $saintTypeId = is_numeric($saintTypeIdRaw) ? (int) $saintTypeIdRaw : 9999;
    $isTheotokosIconSaint = $this->isTheotokosIconSaint($saintTypeId, $saintName);
    $iconItems = $this->buildIconItems($context['saint'], $context['saint_id'], $saintName);
    $title = $this->extractTitle($text) ?: (string) $context['type']['label'];
    $textNumber = (int) ($text['number'] ?? 1);
    $languageVariants = $this->buildLanguageVariants($context, $textNumber, $text);
    $requestedLanguage = $this->getRequestedLanguage();
    $activeLanguage = $requestedLanguage !== NULL && isset($languageVariants[$requestedLanguage])
      ? $requestedLanguage
      : (array_key_first($languageVariants) ?: 'ru');
    $activeFontSize = $this->getRequestedFontSize();
    $languages = $this->buildLanguageSwitcherItems($languageVariants, $activeLanguage);
    $activeText = $languageVariants[$activeLanguage]['text'] ?? [];

    return [
      'text' => [
        'number' => $textNumber,
        'title' => $activeText['title'] ?? $title,
        'tone' => $activeText['tone'] ?? trim((string) ($text['tone'] ?? '')),
        'label' => $activeText['label'] ?? $context['type']['label'],
        'plural_label' => $activeText['plural_label'] ?? $context['type']['plural_label'],
        'content_surface' => $context['type']['content_surface'],
      ],
      'text_type' => $context['text_type'],
      'saint' => [
        'id' => $context['saint_id'],
        'name' => $saintName,
        'is_theotokos_icon' => $isTheotokosIconSaint,
        'url' => $this->buildSaintUrl($context),
      ],
      'day' => $this->buildDayArray($context),
      'back_url' => $this->buildSaintUrl($context),
      'icon_item' => $iconItems[0] ?? NULL,
      'icon_items' => $iconItems,
      'sections' => $languageVariants[$activeLanguage]['sections'] ?? [],
      'odes' => $languageVariants[$activeLanguage]['odes'] ?? [],
      'prayers' => $languageVariants[$activeLanguage]['prayers'] ?? [],
      'repeat_ending' => $languageVariants[$activeLanguage]['repeat_ending'] ?? [],
      'languages' => $languages,
      'language_variants' => $languageVariants,
      'active_language' => $activeLanguage,
      'active_font_size' => $activeFontSize,
    ];
  }

  /**
   * Fetches liturgical texts in every language currently supported by the UI.
   *
   * @return array<string, array<int, array<string, mixed>>>
   *   Text rows by language and text number.
   */
  private function buildTextsByLanguage(string $textType, string $saintId): array {
    $resource = self::TEXT_TYPES[$textType]['resource'];
    $textsByLanguage = [];

    foreach (array_keys(self::TEXT_LANGUAGES) as $language) {
      $payload = $textType === 'akathist'
        ? $this->calendarApi->getAkathistsByIds([$saintId], $language)[$saintId] ?? []
        : $this->calendarApi->getCanonsByIds([$saintId], $language)[$saintId] ?? [];
      $texts = is_array($payload[$resource] ?? NULL) ? $payload[$resource] : [];
      if ($texts === []) {
        continue;
      }

      $isList = array_is_list($texts);
      foreach ($texts as $index => $text) {
        if (!is_array($text) || !$this->textHasContent($text, $textType)) {
          continue;
        }

        $number = $this->normalizeTextNumber($text, $index, $isList);
        $text['number'] = $number;

        $textsByLanguage[$language][$number] = $text;
      }
    }

    return $textsByLanguage;
  }

  /**
   * Builds normalized variants for all available languages.
   *
   * @return array<string, array<string, mixed>>
   *   Normalized variants keyed by language code.
   *
   * @SuppressWarnings(PHPMD.CyclomaticComplexity)
   */
  private function buildLanguageVariants(array $context, int $number, array $defaultText): array {
    $variants = [];
    $seenHashes = [];

    foreach (self::TEXT_LANGUAGES as $language => $languageInfo) {
      $candidateText = $context['texts_by_language'][$language][$number] ?? NULL;
      if (!is_array($candidateText)) {
        continue;
      }

      $variant = $this->normalizeLanguageVariant($context, $candidateText, $language, $languageInfo);
      if ($variant === NULL) {
        continue;
      }

      $hash = $this->hashLanguageVariant($variant);
      if (isset($seenHashes[$hash])) {
        continue;
      }

      $seenHashes[$hash] = TRUE;
      $variants[$language] = $variant;
    }

    foreach ($defaultText['languageVariants'] ?? [] as $language => $candidateText) {
      if (isset($variants[$language]) || !isset(self::TEXT_LANGUAGES[$language]) || !is_array($candidateText)) {
        continue;
      }

      $candidateText += ['number' => $number];
      $variant = $this->normalizeLanguageVariant($context, $candidateText, (string) $language, self::TEXT_LANGUAGES[$language]);
      if ($variant !== NULL) {
        $variants[(string) $language] = $variant;
      }
    }

    return $variants;
  }

  /**
   * Normalizes a single language variant.
   *
   * @param array<string, mixed> $context
   *   Shared page context.
   * @param array<string, mixed> $text
   *   Text row.
   * @param string $language
   *   Liturgical text language code.
   * @param array<string, string> $languageInfo
   *   Language metadata.
   *
   * @return array<string, mixed>|null
   *   Normalized variant, or NULL when empty.
   */
  private function normalizeLanguageVariant(array $context, array $text, string $language, array $languageInfo): ?array {
    if (!$this->textHasContent($text, $context['text_type'])) {
      return NULL;
    }

    $title = $this->extractTitle($text) ?: (string) $context['type']['label'];
    $typeLabels = $this->buildTextTypeLabels($context['text_type'], $language);

    $sections = $this->normalizeAkathistSections($text['sections'] ?? [], $language);
    $odes = $this->normalizeCanonOdes($text['odes'] ?? [], $language);
    $repeatEnding = $context['text_type'] === 'akathist'
      ? $this->buildAkathistRepeatEnding($sections, $language)
      : [];
    $prayers = $this->normalizeHtmlList($text['prayers'] ?? [], TRUE, TRUE);
    $prayersSection = $prayers !== []
      ? [
        'id' => $this->buildSectionAnchorId($language, $context['text_type'], 'prayers', 0, 0),
        'label' => $this->buildPrayersLabel($language),
      ]
      : [];

    return [
      'code' => $language,
      'label' => $languageInfo['label'],
      'name' => $languageInfo['name'],
      'html_lang' => $languageInfo['html_lang'],
      'text' => [
        'number' => (int) ($text['number'] ?? 1),
        'title' => $title,
        'tone' => trim((string) ($text['tone'] ?? '')),
        'label' => $typeLabels['label'],
        'plural_label' => $typeLabels['plural_label'],
        'content_surface' => $context['type']['content_surface'],
      ],
      'toc' => $this->buildTableOfContents($context['text_type'], $sections, $odes, $repeatEnding, $prayersSection, $language),
      'sections' => $sections,
      'odes' => $odes,
      'prayers' => $prayers,
      'prayers_section' => $prayersSection,
      'repeat_ending' => $repeatEnding,
    ];
  }

  /**
   * Builds language switcher rows.
   *
   * @return array<int, array<string, mixed>>
   *   Switcher items.
   */
  private function buildLanguageSwitcherItems(array $languageVariants, string $activeLanguage): array {
    $languages = [];
    foreach ($languageVariants as $language => $variant) {
      $languages[] = [
        'code' => $language,
        'label' => $variant['label'],
        'name' => $variant['name'],
        'active' => $language === $activeLanguage,
      ];
    }

    return $languages;
  }

  /**
   * Selects a readable title language for document metadata.
   *
   * Church Slavonic remains available for the page body and visible title, but
   * browser title bars and social metadata render more reliably with Russian
   * when both languages are available.
   *
   * @param array<string, array<string, mixed>> $languageVariants
   *   Normalized text variants keyed by language.
   * @param string $activeLanguage
   *   Active language requested by the page URL.
   */
  private function selectMetadataTitleLanguage(array $languageVariants, string $activeLanguage): string {
    if ($activeLanguage === 'cu' && isset($languageVariants['ru'])) {
      return 'ru';
    }

    if (isset($languageVariants[$activeLanguage])) {
      return $activeLanguage;
    }

    if (isset($languageVariants['ru'])) {
      return 'ru';
    }

    return (string) (array_key_first($languageVariants) ?: 'ru');
  }

  /**
   * Returns the requested liturgical text language from query string.
   */
  private function getRequestedLanguage(): ?string {
    $request = $this->requestStack->getCurrentRequest();
    if (!$request instanceof Request) {
      return NULL;
    }

    $query = $request->query->all();
    foreach (['lang', 'language'] as $queryKey) {
      if (!array_key_exists($queryKey, $query)) {
        continue;
      }

      $value = $query[$queryKey];
      if (!is_scalar($value) && !$value instanceof \Stringable) {
        return NULL;
      }

      return $this->normalizeLiturgicalLanguage((string) $value);
    }

    return NULL;
  }

  /**
   * Normalizes URL language codes, including common Church Slavonic aliases.
   *
   * @SuppressWarnings(PHPMD.StaticAccess)
   */
  private function normalizeLiturgicalLanguage(string $language): string {
    $normalized = mb_strtolower(trim($language));
    $normalized = str_replace(['-', ' '], '_', $normalized);
    if (in_array($normalized, ['cs', 'chu', 'church_slavonic', 'цс'], TRUE)) {
      return 'cu';
    }

    return CalendarApiService::normalizeLanguage($normalized);
  }

  /**
   * Returns the requested reader font size from query string.
   */
  private function getRequestedFontSize(): string {
    $request = $this->requestStack->getCurrentRequest();
    if (!$request instanceof Request) {
      return '1';
    }

    $query = $request->query->all();
    foreach (['font_size', 'font-size', 'font', 'size'] as $queryKey) {
      if (!array_key_exists($queryKey, $query)) {
        continue;
      }

      $value = $query[$queryKey];
      if (!is_scalar($value) && !$value instanceof \Stringable) {
        continue;
      }

      $normalized = trim((string) $value);
      if (in_array($normalized, ['1', '2', '3'], TRUE)) {
        return $normalized;
      }
    }

    return '1';
  }

  /**
   * Checks whether one text row has displayable body content.
   */
  private function textHasContent(array $text, string $textType): bool {
    return $this->getLiturgicalTextRowNormalizer()->hasContent($text, $textType);
  }

  /**
   * Hashes a normalized variant to avoid duplicate fallback languages.
   */
  private function hashLanguageVariant(array $variant): string {
    $sections = [];
    foreach ($variant['sections'] ?? [] as $section) {
      if (!is_array($section)) {
        continue;
      }
      $sections[] = [
        $section['type'] ?? '',
        $section['number'] ?? '',
        $section['html'] ?? '',
      ];
    }

    $odes = [];
    foreach ($variant['odes'] ?? [] as $ode) {
      if (!is_array($ode)) {
        continue;
      }
      $items = [];
      foreach ($ode['items'] ?? [] as $item) {
        if (!is_array($item)) {
          continue;
        }
        $items[] = [
          $item['role'] ?? '',
          $item['html'] ?? '',
        ];
      }
      $odes[] = [
        $ode['number'] ?? '',
        $items,
      ];
    }

    $encoded = json_encode([
      $variant['text']['title'] ?? '',
      $sections,
      $odes,
      $variant['prayers'] ?? [],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    return hash('sha256', is_string($encoded) ? $encoded : '');
  }

  /**
   * Builds links for one text type.
   *
   * @return array<int, array<string, string>>
   *   Link rows.
   */
  private function buildTextLinksForType(string $year, string $month, string $day, string $saintId, string $textType, mixed $texts): array {
    if (!is_array($texts) || !isset(self::TEXT_TYPES[$textType])) {
      return [];
    }

    $links = [];
    $isList = array_is_list($texts);
    foreach ($texts as $index => $text) {
      if (!is_array($text) || !$this->textHasContent($text, $textType)) {
        continue;
      }

      $number = $this->normalizeTextNumber($text, $index, $isList);

      $links[] = [
        'type' => $textType,
        'label' => self::TEXT_TYPES[$textType]['label'],
        'title' => $this->extractTitle($text) ?: self::TEXT_TYPES[$textType]['label'],
        'url' => $this->buildTextUrl($year, $month, $day, $saintId, $textType, (string) $number),
      ];
    }

    return $links;
  }

  /**
   * Finds a saint in a day payload.
   *
   * @return array<string, mixed>|null
   *   Saint item, or NULL.
   */
  private function findSaint(array $dayData, string $saintId): ?array {
    foreach ($dayData['saints'] ?? [] as $saint) {
      if (!is_array($saint)) {
        continue;
      }
      if (trim((string) ($saint['id'] ?? '')) === $saintId) {
        return $saint;
      }
    }

    return NULL;
  }

  /**
   * Finds a text item by API number.
   *
   * @param array<int, mixed> $texts
   *   Text items.
   * @param int $number
   *   Requested text number.
   *
   * @return array<string, mixed>|null
   *   Text item, or NULL.
   */
  private function findTextByNumber(array $texts, int $number): ?array {
    $isList = array_is_list($texts);
    foreach ($texts as $index => $text) {
      if (!is_array($text)) {
        continue;
      }
      $candidateNumber = $this->normalizeTextNumber($text, $index, $isList);
      if ($candidateNumber === $number) {
        return $text;
      }
    }

    return NULL;
  }

  /**
   * Normalizes an API text number, preserving keyed fallback maps.
   *
   * @param array<string, mixed> $text
   *   Text item.
   * @param int|string $index
   *   Text array index.
   * @param bool $isList
   *   TRUE when the original text collection is a PHP list.
   *
   * @return int
   *   One-based text number.
   */
  private function normalizeTextNumber(array $text, int|string $index, bool $isList): int {
    return $this->getLiturgicalTextRowNormalizer()->normalizeNumber($text, $index, $isList);
  }

  /**
   * Returns the shared liturgical text row normalizer.
   */
  private function getLiturgicalTextRowNormalizer(): LiturgicalTextRowNormalizer {
    return $this->liturgicalTextRowNormalizer ?? new LiturgicalTextRowNormalizer();
  }

  /**
   * Extracts a display title from one text item.
   */
  private function extractTitle(array $text): string {
    return trim((string) ($text['title'] ?? ''));
  }

  /**
   * Builds available icon items.
   *
   * @return array<int, array<string, string>>
   *   Icon items.
   */
  private function buildIconItems(array $saint, string $saintId, string $saintName): array {
    $items = [];
    foreach ($this->iconRenderResolver->resolveStyledImageUrls(IconSourceType::SAINT, $saintId) as $delta => $variant) {
      $accessibleName = $this->buildAccessibleIconName($saint, (int) $delta, $saintName);
      $items[] = [
        'name' => $saintName,
        'icon_caption' => $saintName,
        'accessible_name' => $accessibleName,
        'icon_url' => $variant['icon_url'],
        'viewer_url' => $variant['viewer_url'],
      ];
    }

    if ($items === []) {
      $items = $this->buildRemoteIconItems($saint, $saintId, $saintName);
    }

    return $items;
  }

  /**
   * Builds fallback icon items from the API payload.
   *
   * @return array<int, array<string, string>>
   *   Icon items.
   */
  private function buildRemoteIconItems(array $saint, string $saintId, string $saintName): array {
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
        ?: $saintName;

      $items[] = [
        'name' => $saintName,
        'icon_caption' => $saintName,
        'accessible_name' => $accessibleName,
        'icon_url' => $proxyUrl,
        'viewer_url' => $proxyUrl,
      ];
    }

    return $items;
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
   * Normalizes akathist sections.
   *
   * @return array<int, array<string, int|string>>
   *   Normalized sections.
   */
  private function normalizeAkathistSections(mixed $sections, string $language = 'ru'): array {
    if (!is_array($sections)) {
      return [];
    }

    $normalized = [];
    foreach ($sections as $index => $section) {
      if (!is_array($section)) {
        continue;
      }

      $type = trim((string) ($section['type'] ?? ''));
      $html = $this->sanitizeHtml(
        (string) ($section['html'] ?? ''),
        $this->akathistSectionNeedsDropCap($type)
      );
      if ($html === '') {
        continue;
      }

      $number = (int) ($section['number'] ?? 0);
      $normalized[] = [
        'id' => $this->buildSectionAnchorId($language, 'akathist', $type ?: 'section', $number, (int) $index),
        'label' => $this->buildAkathistSectionLabel($type, $number, $language),
        'type' => $type,
        'number' => $number,
        'html' => $html,
      ];
    }

    return $normalized;
  }

  /**
   * Normalizes canon odes.
   *
   * @return array<int, array<string, mixed>>
   *   Normalized odes.
   */
  private function normalizeCanonOdes(mixed $odes, string $language = 'ru'): array {
    if (!is_array($odes)) {
      return [];
    }

    $normalized = [];
    foreach ($odes as $index => $ode) {
      if (!is_array($ode)) {
        continue;
      }

      $items = $this->normalizeCanonOdeItems($ode['items'] ?? [], $language);
      if ($items === []) {
        continue;
      }

      $number = (int) ($ode['number'] ?? 0);
      $normalized[] = [
        'id' => $this->buildSectionAnchorId($language, 'canon', 'ode', $number, (int) $index),
        'number' => $number,
        'label' => $this->buildCanonOdeLabel($number, $language),
        'items' => $items,
      ];
    }

    return $normalized;
  }

  /**
   * Builds table of contents links for one language variant.
   *
   * @return array{label: string, items: array<int, array{id: string, label: string}>}
   *   Table of contents data.
   *
   * @SuppressWarnings(PHPMD.CyclomaticComplexity)
   */
  private function buildTableOfContents(string $textType, array $sections, array $odes, array $repeatEnding, array $prayersSection, string $language): array {
    $items = [];
    $sourceItems = $textType === 'canon' ? $odes : $sections;

    foreach ($sourceItems as $item) {
      if (!is_array($item) || empty($item['id']) || empty($item['label'])) {
        continue;
      }

      $items[] = [
        'id' => (string) $item['id'],
        'label' => (string) $item['label'],
      ];
    }

    if ($textType === 'akathist' && !empty($repeatEnding['id']) && !empty($repeatEnding['label'])) {
      $items[] = [
        'id' => (string) $repeatEnding['id'],
        'label' => (string) $repeatEnding['label'],
      ];
    }

    if (!empty($prayersSection['id']) && !empty($prayersSection['label'])) {
      $items[] = [
        'id' => (string) $prayersSection['id'],
        'label' => (string) $prayersSection['label'],
      ];
    }

    return [
      'label' => $this->buildTableOfContentsLabel($language),
      'items' => $items,
    ];
  }

  /**
   * Builds the generated akathist ending after Kondak 13.
   *
   * @return array<string, mixed>
   *   Repeat ending data, or an empty array when required sections are missing.
   */
  private function buildAkathistRepeatEnding(array $sections, string $language): array {
    $kondak13 = $this->findAkathistSection($sections, ['kondak', 'kontakion'], 13);
    $ikos1 = $this->findAkathistSection($sections, ['ikos'], 1);
    $kondak1 = $this->findAkathistSection($sections, ['kondak', 'kontakion'], 1);
    if ($kondak13 === NULL || $ikos1 === NULL || $kondak1 === NULL) {
      return [];
    }

    return [
      'id' => $this->buildSectionAnchorId($language, 'akathist', 'repeat', 0, 0),
      'label' => $this->buildRepeatLabel($language),
      'instruction' => $this->buildAkathistRepeatInstruction($language),
      'sections' => [
        $ikos1,
        $kondak1,
      ],
    ];
  }

  /**
   * Finds a normalized akathist section by type and number.
   *
   * @param array<int, mixed> $sections
   *   Normalized sections.
   * @param array<int, string> $types
   *   Accepted section types.
   * @param int $number
   *   Section number.
   *
   * @return array<string, mixed>|null
   *   Matching normalized section, or NULL.
   */
  private function findAkathistSection(array $sections, array $types, int $number): ?array {
    foreach ($sections as $section) {
      if (!is_array($section)) {
        continue;
      }

      $type = trim((string) ($section['type'] ?? ''));
      if ((int) ($section['number'] ?? 0) === $number && in_array($type, $types, TRUE)) {
        return $section;
      }
    }

    return NULL;
  }

  /**
   * Builds a stable anchor ID for a liturgical text section.
   */
  private function buildSectionAnchorId(string $language, string $textType, string $sectionType, int $number, int $index): string {
    $suffix = $number > 0 ? (string) $number : (string) ($index + 1);
    $id = sprintf(
      'orthodox-calendar-liturgical-%s-%s-%s-%s',
      $language,
      $textType,
      $sectionType,
      $suffix
    );

    return trim((string) preg_replace('/[^a-z0-9_-]+/i', '-', $id), '-');
  }

  /**
   * Normalizes canon ode rows.
   *
   * @return array<int, array<string, string>>
   *   Normalized rows.
   */
  private function normalizeCanonOdeItems(mixed $items, string $language = 'ru'): array {
    if (!is_array($items)) {
      return [];
    }

    $normalized = [];
    foreach ($items as $item) {
      if (!is_array($item)) {
        continue;
      }

      $role = trim((string) ($item['role'] ?? ''));
      $html = $this->sanitizeHtml(
        (string) ($item['html'] ?? ''),
        $this->canonRoleNeedsDropCap($role)
      );
      if ($html === '') {
        continue;
      }

      $normalized[] = [
        'role' => $role,
        'label' => $this->buildCanonRoleLabel($role, $language),
        'html' => $html,
      ];
    }

    return $normalized;
  }

  /**
   * Normalizes a list of HTML strings or API rows.
   *
   * @return array<int, string>
   *   Sanitized HTML fragments.
   *
   * @SuppressWarnings(PHPMD.BooleanArgumentFlag)
   */
  private function normalizeHtmlList(mixed $items, bool $markOpeningParagraph = FALSE, bool $markAmenInitial = FALSE): array {
    if (!is_array($items)) {
      return [];
    }

    $normalized = [];
    foreach ($items as $item) {
      $html = is_array($item) ? (string) ($item['html'] ?? '') : (string) $item;
      $html = $this->sanitizeHtml($html, $markOpeningParagraph, $markAmenInitial);
      if ($html !== '') {
        $normalized[] = $html;
      }
    }

    return $normalized;
  }

  /**
   * Builds a Russian akathist section label.
   */
  private function buildAkathistSectionLabel(string $type, int $number, string $language = 'ru'): string {
    $labels = [
      'ru' => [
        'ikos' => 'Икос',
        'kondak' => 'Кондак',
        'default' => 'Раздел',
      ],
      'cu' => [
        'ikos' => 'І҆́косъ',
        'kondak' => 'Конда́къ',
        'default' => 'Раздѣ́лъ',
      ],
      'en' => [
        'ikos' => 'Ikos',
        'kondak' => 'Kontakion',
        'default' => 'Section',
      ],
    ];
    $languageLabels = $labels[$language] ?? $labels['ru'];
    $label = match ($type) {
      'ikos' => $languageLabels['ikos'],
      'kondak', 'kontakion' => $languageLabels['kondak'],
      default => '',
    };

    if ($label === '') {
      return $number > 0 ? $languageLabels['default'] . ' ' . $this->formatLiturgicalSectionNumber($number, $language) : $languageLabels['default'];
    }

    return $number > 0 ? $label . ' ' . $this->formatLiturgicalSectionNumber($number, $language) : $label;
  }

  /**
   * Builds a canon ode label.
   */
  private function buildCanonOdeLabel(int $number, string $language = 'ru'): string {
    $label = match ($language) {
      'cu' => 'Пѣ́снь',
      'en' => 'Ode',
      default => 'Песнь',
    };

    return $number > 0 ? $label . ' ' . $this->formatLiturgicalSectionNumber($number, $language) : $label;
  }

  /**
   * Builds a canon row label.
   */
  private function buildCanonRoleLabel(string $role, string $language = 'ru'): string {
    $labels = [
      'ru' => [
        'irmos' => 'Ирмос',
        'troparion' => 'Тропарь',
        'theotokion' => 'Богородичен',
        'sedalen' => 'Седален',
        'kontakion' => 'Кондак',
        'ikos' => 'Икос',
        'exapostilarion' => 'Светилен',
      ],
      'cu' => [
        'irmos' => 'І҆рмо́съ',
        'troparion' => 'Тропа́рь',
        'theotokion' => 'Богороди́ченъ',
        'sedalen' => 'Сѣда́ленъ',
        'kontakion' => 'Конда́къ',
        'ikos' => 'І҆́косъ',
        'exapostilarion' => 'Свѣти́ленъ',
      ],
      'en' => [
        'irmos' => 'Irmos',
        'troparion' => 'Troparion',
        'theotokion' => 'Theotokion',
        'sedalen' => 'Sedalen',
        'kontakion' => 'Kontakion',
        'ikos' => 'Ikos',
        'exapostilarion' => 'Exapostilarion',
      ],
    ];

    return match ($role) {
      'irmos' => $labels[$language]['irmos'] ?? $labels['ru']['irmos'],
      'troparion' => $labels[$language]['troparion'] ?? $labels['ru']['troparion'],
      'theotokion' => $labels[$language]['theotokion'] ?? $labels['ru']['theotokion'],
      'sedalen' => $labels[$language]['sedalen'] ?? $labels['ru']['sedalen'],
      'kontakion' => $labels[$language]['kontakion'] ?? $labels['ru']['kontakion'],
      'ikos' => $labels[$language]['ikos'] ?? $labels['ru']['ikos'],
      'exapostilarion' => $labels[$language]['exapostilarion'] ?? $labels['ru']['exapostilarion'],
      default => '',
    };
  }

  /**
   * Checks whether an akathist section uses a decorated opening letter.
   */
  private function akathistSectionNeedsDropCap(string $type): bool {
    return in_array($type, ['ikos', 'kondak', 'kontakion', 'troparion'], TRUE);
  }

  /**
   * Checks whether a canon item uses a decorated opening letter.
   */
  private function canonRoleNeedsDropCap(string $role): bool {
    return in_array($role, ['irmos', 'troparion', 'theotokion', 'kontakion', 'ikos'], TRUE);
  }

  /**
   * Formats section numbers for the visible liturgical language.
   */
  private function formatLiturgicalSectionNumber(int $number, string $language): string {
    if ($number <= 0) {
      return '';
    }

    if ($language !== 'cu') {
      return (string) $number;
    }

    $churchSlavonicNumbers = [
      1 => 'а҃',
      2 => 'в҃',
      3 => 'г҃',
      4 => 'д҃',
      5 => 'є҃',
      6 => 'ѕ҃',
      7 => 'з҃',
      8 => 'и҃',
      9 => 'ѳ҃',
      10 => 'і҃',
      11 => 'а҃і',
      12 => 'в҃і',
      13 => 'г҃і',
      14 => 'д҃і',
      15 => 'є҃і',
      16 => 'ѕ҃і',
      17 => 'з҃і',
      18 => 'и҃і',
      19 => 'ѳ҃і',
      20 => 'к҃',
    ];

    return $churchSlavonicNumbers[$number] ?? (string) $number;
  }

  /**
   * Builds a language-specific table of contents label.
   */
  private function buildTableOfContentsLabel(string $language): string {
    return match ($language) {
      'en' => 'Contents',
      default => 'Содержание',
    };
  }

  /**
   * Builds a language-specific repeat block label.
   */
  private function buildRepeatLabel(string $language): string {
    return match ($language) {
      'cu' => 'Повто́ръ',
      'en' => 'Repeat',
      default => 'Повтор',
    };
  }

  /**
   * Builds a language-specific prayers section label.
   */
  private function buildPrayersLabel(string $language): string {
    return match ($language) {
      'cu' => 'Моли́твы',
      'en' => 'Prayers',
      default => 'Молитвы',
    };
  }

  /**
   * Builds the akathist repeat instruction after Kondak 13.
   */
  private function buildAkathistRepeatInstruction(string $language): string {
    return match ($language) {
      'cu' => 'Сей конда́къ глаго́лется три́жды, та́же і҆́косъ а҃-й и҆ конда́къ а҃-й.',
      'en' => 'This kontakion is read three times, then Ikos 1 and Kontakion 1.',
      default => 'Этот кондак читается трижды, затем икос 1-й и кондак 1-й.',
    };
  }

  /**
   * Builds language-specific text type labels.
   *
   * @return array{label: string, plural_label: string}
   *   Labels for the text type.
   */
  private function buildTextTypeLabels(string $textType, string $language): array {
    $labels = [
      'akathist' => [
        'ru' => ['label' => 'Акафист', 'plural_label' => 'Акафисты'],
        'cu' => ['label' => 'Ака́ѳістъ', 'plural_label' => 'Ака́ѳісты'],
        'en' => ['label' => 'Akathist', 'plural_label' => 'Akathists'],
      ],
      'canon' => [
        'ru' => ['label' => 'Канон', 'plural_label' => 'Каноны'],
        'cu' => ['label' => 'Канѡ́нъ', 'plural_label' => 'Канѡ́ны'],
        'en' => ['label' => 'Canon', 'plural_label' => 'Canons'],
      ],
    ];

    return $labels[$textType][$language]
      ?? $labels[$textType]['ru']
      ?? [
        'label' => self::TEXT_TYPES[$textType]['label'],
        'plural_label' => self::TEXT_TYPES[$textType]['plural_label'],
      ];
  }

  /**
   * Sanitizes API-provided HTML.
   *
   * @SuppressWarnings(PHPMD.BooleanArgumentFlag)
   * @SuppressWarnings(PHPMD.StaticAccess)
   */
  private function sanitizeHtml(string $html, bool $markOpeningParagraph = FALSE, bool $markAmenInitial = FALSE): string {
    $html = trim(Xss::filter($html, self::ALLOWED_HTML_TAGS));
    $html = $this->markRedInitialParagraphs($html, $markOpeningParagraph);

    return $markAmenInitial ? $this->markAmenInitial($html) : $html;
  }

  /**
   * Marks paragraphs that require red initial styling.
   *
   * @SuppressWarnings(PHPMD.BooleanArgumentFlag)
   */
  private function markRedInitialParagraphs(string $html, bool $markOpeningParagraph = FALSE): string {
    if ($html === '') {
      return '';
    }

    if ($markOpeningParagraph) {
      $html = preg_replace_callback(
        '/<p(?P<attributes>[^>]*)>(?P<prefix>\s*)(?P<opening>[^<]*)/u',
        function (array $matches): string {
          $opening = $matches['opening'];
          $class = $this->startsWithRejoice($opening)
            ? 'orthodox-calendar-liturgical-text__red-initial'
            : 'orthodox-calendar-liturgical-text__red-dropcap';
          $attributes = $this->appendHtmlClass($matches['attributes'], $class);

          return '<p' . $attributes . '>' . $matches['prefix'] . $opening;
        },
        $html,
        1
      ) ?? $html;
    }

    return preg_replace_callback(
      '/<p(?P<attributes>[^>]*)>(?P<prefix>\s*)(?P<opening>Р\p{M}*а\p{M}*д\p{M}*[уꙋ]\p{M}*й\p{M}*с\p{M}*[яѧ]\p{M}*)/u',
      function (array $matches): string {
        $attributes = $this->appendHtmlClass(
          $matches['attributes'],
          'orthodox-calendar-liturgical-text__red-initial'
        );

        return '<p' . $attributes . '>' . $matches['prefix'] . $matches['opening'];
      },
      $html
    ) ?? $html;
  }

  /**
   * Checks whether text begins with a Russian or Church Slavonic "Rejoice".
   */
  private function startsWithRejoice(string $text): bool {
    return preg_match(
      '/^\s*Р\p{M}*а\p{M}*д\p{M}*[уꙋ]\p{M}*й\p{M}*с\p{M}*[яѧ]\p{M}*/u',
      $text
    ) === 1;
  }

  /**
   * Marks a trailing Amen initial letter for prayer endings.
   */
  private function markAmenInitial(string $html): string {
    if ($html === '') {
      return '';
    }

    return preg_replace_callback(
      '/(?P<first>[АA]\p{M}*)(?P<rest>(?:м\p{M}*[иії]\p{M}*н\p{M}*ь\p{M}*|m\p{M}*e\p{M}*n\p{M}*))(?P<punct>[.!?…]*)\s*(?=<\/p>\s*$)/iu',
      static function (array $matches): string {
        return '<span class="orthodox-calendar-liturgical-text__red-letter">'
          . $matches['first']
          . '</span>'
          . $matches['rest']
          . $matches['punct'];
      },
      $html,
      1
    ) ?? $html;
  }

  /**
   * Appends one class to an HTML attribute string.
   */
  private function appendHtmlClass(string $attributes, string $class): string {
    if (preg_match('/\sclass=(["\'])(?P<classes>.*?)\1/i', $attributes, $matches) !== 1) {
      return rtrim($attributes) . ' class="' . $class . '"';
    }

    $classes = preg_split('/\s+/', trim($matches['classes'])) ?: [];
    if (in_array($class, $classes, TRUE)) {
      return $attributes;
    }

    $updatedClasses = trim($matches['classes'] . ' ' . $class);

    // Build the replacement via a callback so "$" or "\" sequences in the
    // class value are never interpreted as backreferences.
    return preg_replace_callback(
      '/\sclass=(["\'])(.*?)\1/i',
      static function (array $match) use ($updatedClasses): string {
        return ' class=' . $match[1] . $updatedClasses . $match[1];
      },
      $attributes,
      1
    ) ?? $attributes;
  }

  /**
   * Builds a day variable array.
   *
   * @return array<string, string>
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
    return $this->buildRouteUrl('orthodox_calendar.day', [
      'year' => $year,
      'month' => $month,
      'day' => $day,
    ]);
  }

  /**
   * Builds a saint page URL.
   */
  private function buildSaintUrl(array $context): string {
    return $this->buildRouteUrl('orthodox_calendar.saint', [
      'year' => $context['year'],
      'month' => $context['month'],
      'day' => $context['day'],
      'saint_id' => $context['saint_id'],
    ]);
  }

  /**
   * Builds an akathist/canon page URL.
   */
  private function buildTextUrl(string $year, string $month, string $day, string $saintId, string $textType, string $textNumber): string {
    return $this->buildRouteUrl('orthodox_calendar.saint_liturgical_text', [
      'year' => $year,
      'month' => $month,
      'day' => $day,
      'saint_id' => $saintId,
      'text_type' => $textType,
      'text_number' => $textNumber,
    ]);
  }

  /**
   * Builds a route URL.
   *
   * @param string $routeName
   *   Route name.
   * @param array<string, mixed> $parameters
   *   Route parameters.
   */
  private function buildRouteUrl(string $routeName, array $parameters): string {
    $generated = $this->urlGenerator->generateFromRoute($routeName, $parameters);

    return $generated instanceof GeneratedUrl
      ? $generated->getGeneratedUrl()
      : $generated;
  }

}
