<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Forces cache max-age header for the today redirect route.
 */
class TodayCacheHeaderSubscriber implements EventSubscriberInterface {

  /**
   * Ensures today route sends an explicit non-cacheable max-age header.
   */
  public function onResponse(ResponseEvent $event): void {
    if (!$event->isMainRequest()) {
      return;
    }

    $request = $event->getRequest();
    if ($request->attributes->get('_route') !== 'orthodox_calendar.today') {
      return;
    }

    $event->getResponse()->headers->set('X-Drupal-Cache-Max-Age', '0');
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      // Run late so route-specific value wins if other subscribers set it.
      KernelEvents::RESPONSE => ['onResponse', -100],
    ];
  }

}
