<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\orthodox_calendar\Service\CalendarApiService;
use GuzzleHttp\ClientInterface;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Proxies requests to the Orthodox Calendar API to avoid CORS issues.
 */
final class CalendarProxyController extends ControllerBase {

  /**
   * Minimum Gregorian year accepted by proxy requests.
   */
  private const MIN_YEAR = 1900;

  /**
   * Maximum Gregorian year accepted by proxy requests.
   */
  private const MAX_YEAR = 2200;

  /**
   * Allowed API languages for proxy requests.
   */
  private const ALLOWED_LANGUAGES = ['ru', 'cu', 'en'];

  /**
   * Maximum proxied icon response size.
   */
  private const MAX_ICON_BYTES = 8 * 1024 * 1024;

  /**
   * Constructs a new CalendarProxyController object.
   *
   * @param \Drupal\orthodox_calendar\Service\CalendarApiService $calendarApi
   *   The calendar API service.
   * @param \GuzzleHttp\ClientInterface $httpClient
   *   The HTTP client.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $calendarConfigFactory
   *   The config factory.
   */
  public function __construct(
    protected CalendarApiService $calendarApi,
    private readonly ClientInterface $httpClient,
    private readonly ConfigFactoryInterface $calendarConfigFactory,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new self(
      $container->get('orthodox_calendar.api'),
      $container->get('http_client'),
      $container->get('config.factory'),
    );
  }

  /**
   * Proxies the month calendar request.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The current request.
   * @param string $year
   *   The year.
   * @param string $month
   *   The month.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The JSON response.
   */
  public function proxyMonth(Request $request, string $year, string $month): JsonResponse {
    $yearInt = (int) $year;
    $monthInt = (int) $month;
    if (!$this->isValidYearMonth($yearInt, $monthInt)) {
      return new JsonResponse(['error' => 'Invalid year or month.'], 400);
    }

    $lang = $this->normalizeRequestedLanguage((string) $request->query->get('lang', 'ru'));

    $data = $this->calendarApi->getMonthData($yearInt, $monthInt, $lang);

    if ($data === NULL) {
      return new JsonResponse(['error' => 'Failed to fetch calendar data.'], 500);
    }

    $response = new JsonResponse(['data' => $data]);
    // Allow browser caching too.
    $response->setMaxAge(3600);
    $response->setPublic();
    return $response;
  }

  /**
   * Proxies one API icon image through the site origin.
   *
   * @param string $source_id
   *   The icon source ID.
   * @param string $file_id
   *   The API icon file name without extension.
   * @param string $extension
   *   The API icon file extension.
   *
   * @return \Symfony\Component\HttpFoundation\Response
   *   The image response.
   */
  public function proxyIcon(string $source_id, string $file_id, string $extension): Response {
    $sourceId = trim($source_id);
    $fileId = trim($file_id);
    $extension = mb_strtolower(trim($extension));
    if (!preg_match('/^[A-Za-z0-9_-]+$/', $sourceId) || !preg_match('/^[A-Za-z0-9_.-]+$/', $fileId) || !preg_match('/^(?:jpe?g|png|webp|gif)$/', $extension)) {
      return new Response('Invalid icon request.', 400);
    }

    $filename = $fileId . '.' . $extension;
    $apiBase = rtrim((string) ($this->calendarConfigFactory->get('orthodox_calendar.settings')->get('api_url') ?: 'https://api.ispovednik.org'), '/');
    $remoteUrl = sprintf('%s/images/icons/%s/%s', $apiBase, rawurlencode($sourceId), rawurlencode($filename));

    try {
      $apiResponse = $this->httpClient->request('GET', $remoteUrl, [
        'timeout' => 20,
        // Pin the request to the configured API host: do not follow redirects
        // that could be used to reach internal addresses.
        'allow_redirects' => FALSE,
        // Stream the body so the size limit applies during the transfer
        // instead of after Guzzle has buffered the whole response.
        'stream' => TRUE,
      ]);
    }
    catch (\Throwable) {
      return new Response('Icon not available.', 404);
    }

    $statusCode = $apiResponse->getStatusCode();
    if ($statusCode >= 400) {
      $apiResponse->getBody()->close();
      return new Response('Icon not available.', 404);
    }

    $contentType = strtolower(trim(explode(';', $apiResponse->getHeaderLine('Content-Type'))[0] ?? ''));
    if (!in_array($contentType, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], TRUE)) {
      $apiResponse->getBody()->close();
      return new Response('Invalid icon response.', 502);
    }

    $contents = $this->readBoundedIconBody($apiResponse);
    if ($contents === NULL) {
      return new Response('Icon response too large.', 502);
    }

    $response = new Response($contents, 200, [
      'Content-Type' => $contentType,
      'X-Content-Type-Options' => 'nosniff',
    ]);
    $response->setPublic();
    $response->setMaxAge(86400);

    return $response;
  }

  /**
   * Reads a streamed icon response, stopping once it exceeds the size limit.
   *
   * @return string|null
   *   The body, or NULL when the declared or actual size is over the limit.
   */
  private function readBoundedIconBody(ResponseInterface $apiResponse): ?string {
    $body = $apiResponse->getBody();
    if ((int) $apiResponse->getHeaderLine('Content-Length') > self::MAX_ICON_BYTES) {
      $body->close();
      return NULL;
    }

    $contents = '';
    while (!$body->eof()) {
      $remaining = self::MAX_ICON_BYTES - strlen($contents);
      $chunk = $body->read(min(8192, $remaining + 1));
      if ($chunk === '') {
        break;
      }
      $contents .= $chunk;
      if (strlen($contents) > self::MAX_ICON_BYTES) {
        $body->close();
        return NULL;
      }
    }
    $body->close();

    return $contents;
  }

  /**
   * Normalizes proxy language input to an allowed API language.
   *
   * @param string $lang
   *   Raw request language value.
   *
   * @return string
   *   Supported language code.
   */
  private function normalizeRequestedLanguage(string $lang): string {
    $normalized = mb_strtolower(trim($lang));
    return in_array($normalized, self::ALLOWED_LANGUAGES, TRUE) ? $normalized : 'ru';
  }

  /**
   * Validates supported calendar year/month bounds for proxy input.
   *
   * @param int $year
   *   Gregorian year.
   * @param int $month
   *   Month number.
   *
   * @return bool
   *   TRUE when the request is in supported bounds.
   */
  private function isValidYearMonth(int $year, int $month): bool {
    return $year >= self::MIN_YEAR
      && $year <= self::MAX_YEAR
      && $month >= 1
      && $month <= 12;
  }

}
