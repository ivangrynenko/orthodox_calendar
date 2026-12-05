<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Plugin\Block;

use Drupal\Core\Block\BlockBase;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\GeneratedUrl;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Routing\UrlGeneratorInterface;
use Drupal\orthodox_calendar\Service\CalendarApiService;
use Drupal\orthodox_calendar\Service\SaintPagePublicationPolicy;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides a client-rendered summary of today's Orthodox calendar data.
 *
 * The block markup is a permanently cacheable skeleton so the homepage stays
 * correct behind a CDN. All day data is fetched by the browser from the
 * calendar API, which serves its own short-lived cache headers.
 *
 * @Block(
 *   id = "orthodox_calendar_homepage_block",
 *   admin_label = @Translation("Orthodox Calendar: today"),
 *   category = @Translation("Custom")
 * )
 */
final class HomepageCalendarBlock extends BlockBase implements ContainerFactoryPluginInterface {

  /**
   * Constructs the homepage calendar block.
   *
   * @param array<string, mixed> $configuration
   *   Block configuration.
   * @param string $plugin_id
   *   Block plugin ID.
   * @param mixed $plugin_definition
   *   Block plugin definition.
   * @param \Drupal\orthodox_calendar\Service\CalendarApiService $calendarApi
   *   The calendar API client, used only for its URL and language rules.
   * @param \Drupal\Core\Language\LanguageManagerInterface $languageManager
   *   The language manager.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\Core\Routing\UrlGeneratorInterface $urlGenerator
   *   The route URL generator.
   * @param \Drupal\orthodox_calendar\Service\SaintPagePublicationPolicy $publicationPolicy
   *   The saint page publication policy.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    private readonly CalendarApiService $calendarApi,
    private readonly LanguageManagerInterface $languageManager,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly UrlGeneratorInterface $urlGenerator,
    private readonly SaintPagePublicationPolicy $publicationPolicy,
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
    // The class is final, so Rector's NewStaticToNewSelfRector (enforced in
    // CI) requires self here, matching CalendarBlock::create().
    return new self(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('orthodox_calendar.api'),
      $container->get('language_manager'),
      $container->get('config.factory'),
      $container->get('url_generator'),
      $container->get('orthodox_calendar.saint_page_publication_policy'),
    );
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   Block render array.
   */
  public function build(): array {
    $calendarUrl = $this->toRootRelativeUrl($this->urlGenerator->generateFromRoute(
      'orthodox_calendar.today',
    ));

    return [
      '#theme' => 'orthodox_calendar_homepage',
      '#calendar_url' => $calendarUrl,
      '#js_settings' => [
        'api_base' => $this->calendarApi->getApiBaseUrl(),
        'lang' => $this->calendarApi->normalizeRequestedLanguage(
          $this->languageManager->getCurrentLanguage()->getId(),
        ),
        'timezone' => $this->getSiteTimezone(),
        'saint_links' => $this->publicationPolicy->isPublicIndexable() ? '1' : '0',
        'day_url_base' => $calendarUrl,
        'icon_proxy_pattern' => $this->buildIconProxyPattern(),
      ],
      '#attached' => [
        'library' => ['orthodox_calendar/homepage_today'],
      ],
      '#cache' => [
        'contexts' => ['languages:language_interface'],
        'tags' => [
          'config:orthodox_calendar.settings',
          'config:system.date',
        ],
        'max-age' => Cache::PERMANENT,
      ],
    ];
  }

  /**
   * Returns the configured site timezone name.
   */
  private function getSiteTimezone(): string {
    $timezone = trim((string) $this->configFactory
      ->get('system.date')
      ->get('timezone.default'));

    return $timezone !== '' ? $timezone : 'UTC';
  }

  /**
   * Builds an icon proxy URL template with replaceable ID placeholders.
   *
   * The browser replaces "OCSID", "OCFID", and the trailing extension, so icon
   * requests stay on the site origin without exposing the API host.
   */
  private function buildIconProxyPattern(): string {
    return $this->toRootRelativeUrl($this->urlGenerator->generateFromRoute(
      'orthodox_calendar.icon_proxy',
      [
        'source_id' => 'OCSID',
        'file_id' => 'OCFID',
        'extension' => 'png',
      ],
    ));
  }

  /**
   * Removes a generated origin so browser requests always use page origin.
   *
   * @param \Drupal\Core\GeneratedUrl|string $url
   *   Generated route URL.
   */
  private function toRootRelativeUrl(GeneratedUrl|string $url): string {
    $value = $url instanceof GeneratedUrl ? $url->getGeneratedUrl() : $url;
    $parts = parse_url($value);
    if (!is_array($parts) || !isset($parts['path'])) {
      return $value;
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
