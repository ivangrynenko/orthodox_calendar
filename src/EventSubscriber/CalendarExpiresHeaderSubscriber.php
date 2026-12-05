<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\EventSubscriber;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheableResponseInterface;
use Drupal\orthodox_calendar\Service\CalendarApiService;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Turns the bubbled max-age of calendar responses into HTTP expiry headers.
 *
 * Internal Page Cache and reverse proxies ignore render max-age. Responses
 * that render calendar data (the day page, or any page with the month block)
 * carry a finite max-age: the next day-cache refresh or the next site
 * midnight. This subscriber copies that lifetime into Expires and caps
 * Cache-Control max-age/s-maxage, so a cached page never shows the wrong
 * "today" or stale day data.
 */
final class CalendarExpiresHeaderSubscriber implements EventSubscriberInterface {

  /**
   * Constructs the subscriber.
   *
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   */
  public function __construct(
    private readonly TimeInterface $time,
  ) {}

  /**
   * Sets Expires and caps Cache-Control for calendar responses.
   */
  public function onResponse(ResponseEvent $event): void {
    if (!$event->isMainRequest()) {
      return;
    }

    $response = $event->getResponse();
    if (!$response instanceof CacheableResponseInterface) {
      return;
    }

    $metadata = $response->getCacheableMetadata();
    $maxAge = $metadata->getCacheMaxAge();
    if ($maxAge === Cache::PERMANENT || $maxAge <= 0) {
      return;
    }
    if (!in_array(CalendarApiService::CACHE_TAG, $metadata->getCacheTags(), TRUE)) {
      return;
    }

    // Expires is set even when Cache-Control says no-cache: with
    // cache.page.max_age = 0 core sends no-cache, yet Internal Page Cache
    // still stores the page and reads its lifetime from Expires alone.
    // HTTP/1.1 clients give Cache-Control precedence over Expires.
    $requestTime = $this->time->getRequestTime();
    $expires = $requestTime + $maxAge;
    $existing = $response->getExpires()?->getTimestamp();
    if ($existing !== NULL && $existing > $requestTime && $existing < $expires) {
      $expires = $existing;
    }

    $response->setExpires(new \DateTimeImmutable('@' . $expires));
    $this->capCacheControl($response, $expires - $requestTime);
  }

  /**
   * Lowers shared and private Cache-Control lifetimes to the given limit.
   */
  private function capCacheControl(Response $response, int $limit): void {
    $headers = $response->headers;
    if ($headers->hasCacheControlDirective('max-age')
      && (int) $headers->getCacheControlDirective('max-age') > $limit) {
      $response->setMaxAge($limit);
    }
    if ($headers->hasCacheControlDirective('s-maxage')
      && (int) $headers->getCacheControlDirective('s-maxage') > $limit) {
      $response->setSharedMaxAge($limit);
    }
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      // Run after FinishResponseSubscriber has set its default headers.
      KernelEvents::RESPONSE => ['onResponse', -10],
    ];
  }

}
