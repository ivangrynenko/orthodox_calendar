<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Controller;

use Drupal\Core\Cache\CacheableJsonResponse;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\PageCache\ResponsePolicy\KillSwitch;
use Drupal\Core\Render\RendererInterface;
use Drupal\orthodox_calendar\Service\SaintPagePayloadBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Returns preloaded saint-page payloads for the current day.
 */
final class CalendarSaintDataController extends ControllerBase {

  /**
   * Constructs a new CalendarSaintDataController object.
   *
   * @param \Drupal\orthodox_calendar\Service\SaintPagePayloadBuilder $saintPagePayloadBuilder
   *   Builds the shared saint payloads.
   * @param \Drupal\Core\Render\RendererInterface $renderer
   *   Renders saint fragments in isolation for JSON responses.
   * @param \Drupal\Core\PageCache\ResponsePolicy\KillSwitch $pageCacheKillSwitch
   *   Keeps the full saint payload out of Drupal's page-cache backends.
   */
  public function __construct(
    private readonly SaintPagePayloadBuilder $saintPagePayloadBuilder,
    private readonly RendererInterface $renderer,
    private readonly KillSwitch $pageCacheKillSwitch,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('orthodox_calendar.saint_page_payload_builder'),
      $container->get('renderer'),
      $container->get('page_cache_kill_switch'),
    );
  }

  /**
   * Returns all renderable saints for one calendar day.
   *
   * The optional ?fields=links query parameter returns a slim
   * projection — id/name/title/url per saint, without the rendered
   * 'html' fragment. The front-page day-card widget only needs the
   * linkable set, and the full payload (every saint's complete page
   * HTML) can be a large transfer on content-rich days. The default
   * response shape is unchanged for the day-page consumer
   * (js/day-page.js), which navigates saints from the 'html' key.
   */
  public function proxyDaySaints(Request $request, string $year, string $month, string $day): CacheableJsonResponse {
    $links_only = $request->query->get('fields') === 'links';
    $collection = $links_only
      ? $this->saintPagePayloadBuilder->buildSaintPageLinksCollection(
        $year,
        $month,
        $day,
        (string) $request->query->get('current', ''),
      )
      : $this->saintPagePayloadBuilder->buildSaintPageCollection(
        $year,
        $month,
        $day,
        (string) $request->query->get('current', ''),
      );
    if ($collection === NULL) {
      throw new NotFoundHttpException();
    }

    $saints = [];
    foreach ($collection['saints'] as $saint) {
      $item = [
        'id' => $saint['id'],
        'name' => $saint['name'],
        'title' => $saint['title'],
        'url' => $saint['url'],
      ];
      if (!$links_only) {
        $renderArray = $saint['render'];
        $item['html'] = (string) $this->renderer->renderInIsolation($renderArray);
      }
      $saints[] = $item;
    }

    $response = new CacheableJsonResponse([
      'data' => [
        'day' => $collection['day'],
        'currentSaintId' => $collection['currentSaintId'],
        'saints' => $saints,
      ],
    ]);

    $maxAge = (int) ($collection['cache']['max-age'] ?? 0);
    $cacheability = new CacheableMetadata();
    $cacheability->setCacheTags($collection['cache']['tags'] ?? []);
    $cacheability->setCacheMaxAge($maxAge);
    $cacheability->setCacheContexts([
      'url.path',
      'url.query_args:current',
      'url.query_args:fields',
    ]);
    $response->addCacheableDependency($cacheability);

    if (!$links_only) {
      // The full projection renders every saint's complete page HTML — over
      // half a megabyte on a busy date — and the page caches key it by the
      // ?current= query argument, so one date would otherwise persist one such
      // entry per saint. Keep it out of both page-cache backends; the kill
      // switch is tagged into the internal and dynamic page cache policies
      // alike.
      //
      // No downstream cache directives are set here on purpose. Once the page
      // cache policy denies a response, FinishResponseSubscriber replaces
      // Cache-Control with 'no-cache, must-revalidate' and strips ETag,
      // Last-Modified and Vary, so anything set here would be discarded.
      $this->pageCacheKillSwitch->trigger();

      return $response;
    }

    // The slim projection is a few kilobytes and is requested on every
    // anonymous front-page load, so it stays in Drupal's page caches and is
    // worth caching downstream too. Cache::PERMANENT is -1 for Drupal
    // cacheability but an invalid HTTP directive, so clamp it.
    $httpMaxAge = max(0, $maxAge);
    $response->setPublic();
    $response->setMaxAge($httpMaxAge);
    $response->setSharedMaxAge($httpMaxAge);

    return $response;
  }

}
