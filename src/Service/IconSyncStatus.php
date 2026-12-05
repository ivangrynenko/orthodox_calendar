<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Service;

/**
 * Defines icon sync registry statuses.
 */
final class IconSyncStatus {

  public const DISCOVERED = 'discovered';

  public const QUEUED = 'queued';

  public const PROCESSING = 'processing';

  public const READY = 'ready';

  public const FAILED = 'failed';

  public const MISSING_LOCAL = 'missing_local';

  /**
   * Supported status values.
   *
   * @var array<int, string>
   */
  public const ALL = [
    self::DISCOVERED,
    self::QUEUED,
    self::PROCESSING,
    self::READY,
    self::FAILED,
    self::MISSING_LOCAL,
  ];

  /**
   * Returns all supported statuses.
   *
   * @return array<int, string>
   *   Allowed status values.
   */
  public static function all(): array {
    return self::ALL;
  }

}
