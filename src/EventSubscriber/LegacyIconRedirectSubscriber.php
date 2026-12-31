<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\EventSubscriber;

use Drupal\Core\Routing\LocalRedirectResponse;
use Drupal\image\ImageStyleInterface;
use Drupal\orthodox_calendar\Service\IconPathResolver;
use Drupal\orthodox_calendar\Service\IconRegistryRepository;
use Drupal\orthodox_calendar\Service\IconRenderResolver;
use Drupal\orthodox_calendar\Service\IconSourceType;
use Drupal\orthodox_calendar\Service\IconSyncStatus;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Recovers signed image links in pages cached before icon relocation.
 */
final class LegacyIconRedirectSubscriber implements EventSubscriberInterface {

  /**
   * Constructs the subscriber.
   */
  public function __construct(
    private readonly IconRegistryRepository $registry,
    private readonly IconPathResolver $paths,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [KernelEvents::RESPONSE => ['onResponse', 10]];
  }

  /**
   * Redirects missing legacy derivatives to their current signed URLs.
   */
  public function onResponse(ResponseEvent $event): void {
    if (!$event->isMainRequest() || $event->getResponse()->getStatusCode() !== 404) {
      return;
    }

    $request = $event->getRequest();
    $style = $request->attributes->get('image_style');
    if ($request->attributes->get('_route') !== 'image.style_public'
      || $request->attributes->get('scheme') !== 'public'
      || !$style instanceof ImageStyleInterface
      || !in_array($style->id(), [IconRenderResolver::CARD_IMAGE_STYLE, IconRenderResolver::VIEWER_IMAGE_STYLE], TRUE)) {
      return;
    }

    $file = $request->query->get('file', '');
    $pattern = '@^orthodox-calendar/icons/([^/]+)/([A-Za-z0-9_.-]+)-([0-9]+)/([^/]+)$@D';
    if (!preg_match($pattern, $file, $parts)
      || !in_array($parts[1], IconSourceType::ALL, TRUE)
      || !hash_equals($style->getPathToken('public://' . $file), $request->query->get(ImageStyleInterface::TOKEN, ''))) {
      return;
    }

    [, $type, $id, $delta, $filename] = $parts;
    $row = $this->registry->find($type, $id, (int) $delta);
    if (($row['status'] ?? NULL) !== IconSyncStatus::READY) {
      return;
    }

    // Only follow a directory migration, never a replacement or a removed icon.
    $uri = $this->paths->buildLocalUri($type, $id, (int) $delta, $row['remote_url']);
    if ($uri === NULL || $uri !== $row['local_uri'] || basename($uri) !== $filename
      || $uri === 'public://' . $file || !$this->paths->fileExists($uri)) {
      return;
    }

    $url = parse_url($style->buildUrl($uri));
    if (!empty($url['path']) && !empty($url['query'])) {
      // The image route only varies by style and scheme. Drupal moves the
      // filename into the query, so caching by route would mix up icons.
      $redirect = new LocalRedirectResponse($url['path'] . '?' . $url['query']);
      $redirect->getCacheableMetadata()->setCacheMaxAge(0);
      $redirect->headers->set('Cache-Control', 'private, no-store');
      $event->setResponse($redirect);
    }
  }

}
