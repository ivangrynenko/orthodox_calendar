<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar_linked_readings\Controller;

use Drupal\Core\Cache\CacheableJsonResponse;
use Drupal\Core\Controller\ControllerBase;
use Drupal\orthodox_calendar_linked_readings\Service\LinkedReadingRepository;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Provides the compact public linked-readings API.
 */
final class LinkedReadingController extends ControllerBase {

  /**
   * Constructs the controller.
   */
  public function __construct(private readonly LinkedReadingRepository $repository) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('orthodox_calendar_linked_readings.repository'));
  }

  /**
   * Returns public readings grouped by calendar ID.
   */
  public function lookup(Request $request): CacheableJsonResponse {
    try {
      $calendarIds = $this->normalizeIds($request->query->get('ids'));
    }
    catch (\InvalidArgumentException) {
      return new CacheableJsonResponse(['error' => 'Invalid ids query parameter.'], 400);
    }

    $result = $this->repository->findByCalendarIds($calendarIds);
    $matchedItems = array_sum(array_map(
      static fn (array $group): int => count($group['items']),
      $result['groups'],
    ));
    $response = new CacheableJsonResponse([
      'data' => $result['groups'],
      'meta' => [
        'requested' => count($calendarIds),
        'matchedItems' => $matchedItems,
      ],
    ]);
    $cacheability = $result['cacheability'];
    $cacheability->addCacheContexts(['url.query_args:ids']);
    $response->addCacheableDependency($cacheability);
    $response->setPublic();
    $response->setMaxAge(3600);
    $response->setSharedMaxAge(86400);
    return $response;
  }

  /**
   * Validates and normalizes an ids query parameter.
   *
   * @return array<int, string>
   *   Unique IDs in first-seen order.
   */
  private function normalizeIds(mixed $rawIds): array {
    if (!is_string($rawIds) || $rawIds === '') {
      throw new \InvalidArgumentException();
    }
    $ids = [];
    foreach (explode(',', $rawIds) as $rawId) {
      $id = trim($rawId);
      if ($id === '' || strlen($id) > 128 || !preg_match('/^[A-Za-z0-9_.:-]+$/', $id)) {
        throw new \InvalidArgumentException();
      }
      $ids[$id] = $id;
    }
    if (count($ids) > 50) {
      throw new \InvalidArgumentException();
    }
    return array_values($ids);
  }

}
