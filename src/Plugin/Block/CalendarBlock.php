<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Plugin\Block;

use Drupal\Core\Block\Attribute\Block;
use Drupal\Core\Block\BlockBase;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Routing\UrlGeneratorInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\orthodox_calendar\Service\CalendarApiService;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides an 'Orthodox Calendar' Block.
 */
#[Block(
  id: "orthodox_calendar_block",
  admin_label: new TranslatableMarkup("Orthodox Calendar"),
  category: new TranslatableMarkup("Custom"),
)]
final class CalendarBlock extends BlockBase implements ContainerFactoryPluginInterface {

  /**
   * Constructs an Orthodox calendar block instance.
   *
   * @param array $configuration
   *   A configuration array containing information about the plugin instance.
   * @param string $plugin_id
   *   The plugin ID for the plugin instance.
   * @param mixed $plugin_definition
   *   The plugin implementation definition.
   * @param \Drupal\orthodox_calendar\Service\CalendarApiService $calendarApi
   *   The calendar API service.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\Core\Routing\UrlGeneratorInterface $urlGenerator
   *   URL generator service.
   * @param \Drupal\Core\Language\LanguageManagerInterface $languageManager
   *   The interface language manager.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected CalendarApiService $calendarApi,
    protected ConfigFactoryInterface $configFactory,
    protected UrlGeneratorInterface $urlGenerator,
    protected LanguageManagerInterface $languageManager,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(
    ContainerInterface $container,
    array $configuration,
    $plugin_id,
    $plugin_definition,
  ): static {
    return new self(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('orthodox_calendar.api'),
      $container->get('config.factory'),
      $container->get('url_generator'),
      $container->get('language_manager'),
    );
  }

  /**
   * Builds proxy base URL from route definition with a safe fallback.
   */
  protected function getProxyBaseUrl(): string {
    $templateUrl = $this->urlGenerator->generate('orthodox_calendar.proxy', [
      'year' => 2000,
      'month' => 1,
    ]);

    $proxyUrl = preg_replace('@/2000/1$@', '', $templateUrl);
    if (!is_string($proxyUrl) || $proxyUrl === $templateUrl) {
      return '/api/orthodox-calendar/proxy/month';
    }

    return $this->toRootRelativeUrl($proxyUrl);
  }

  /**
   * Builds API home URL from configuration with a safe fallback.
   */
  protected function getApiHomeUrl(): string {
    return $this->calendarApi->getApiBaseUrl();
  }

  /**
   * Builds a language-aware day route template for the JavaScript calendar.
   */
  protected function getDayUrlTemplate(): string {
    $generated = $this->urlGenerator->generate('orthodox_calendar.day', [
      'year' => '2000',
      'month' => '01',
      'day' => '01',
    ]);

    return $this->toRootRelativeUrl(str_replace(
      '/2000/01/01',
      '/__YEAR__/__MONTH__/__DAY__',
      $generated,
    ));
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   Block render array.
   */
  public function build(): array {
    $settingsConfig = $this->configFactory->get('orthodox_calendar.settings');

    return [
      'wrapper' => [
        '#type' => 'container',
        '#attributes' => [
          'class' => ['orthodox-calendar-wrapper', 'js-orthodox-calendar-block'],
        ],
      ],
      '#attached' => [
        'library' => [
          'orthodox_calendar/block',
        ],
        'drupalSettings' => [
          'orthodoxCalendar' => [
            'proxy_url' => $this->getProxyBaseUrl(),
            'api_home_url' => $this->getApiHomeUrl(),
            'language' => $this->calendarApi->normalizeRequestedLanguage(
              $this->languageManager->getCurrentLanguage()->getId(),
            ),
            'day_url_template' => $this->getDayUrlTemplate(),
            'related_urls' => [
              'fasting' => $this->toRootRelativeUrl($this->urlGenerator->generate(
                'orthodox_calendar.fasting_calendar',
              )),
              'easter' => $this->toRootRelativeUrl($this->urlGenerator->generate(
                'orthodox_calendar.great_lent',
              )),
              'lent_types' => $this->toRootRelativeUrl($this->urlGenerator->generate(
                'orthodox_calendar.types_of_lent',
              )),
            ],
          ],
        ],
      ],
      '#cache' => [
        'contexts' => [
          'url.path',
          'languages:language_interface',
        ],
        'tags' => $this->mergeCacheValues([
          $this->calendarApi->cacheTag(),
        ], $settingsConfig->getCacheTags()),
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheContexts(): array {
    return $this->mergeCacheValues(parent::getCacheContexts(), [
      'url.path',
      'languages:language_interface',
    ]);
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheTags(): array {
    return $this->mergeCacheValues(parent::getCacheTags(), [$this->calendarApi->cacheTag()]);
  }

  /**
   * Merges cache contexts or tags without relying on static helpers.
   *
   * @param array<int, string> $base
   *   Existing cache metadata.
   * @param array<int, string> $extra
   *   Additional cache metadata.
   *
   * @return array<int, string>
   *   De-duplicated cache metadata.
   */
  private function mergeCacheValues(array $base, array $extra): array {
    return array_values(array_unique(array_merge($base, $extra)));
  }

  /**
   * Removes a generated origin so browser requests always use page origin.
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

    return $path;
  }

}
