<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Service;

/**
 * Defines supported icon source types.
 */
final class IconSourceType {

  public const SAINT = 'saint';

  public const THEOTOKOS_ICON = 'theotokos_icon';

  public const CALENDAR_EVENT = 'calendar_event';

  /**
   * Supported source type values.
   *
   * @var array<int, string>
   */
  public const ALL = [
    self::SAINT,
    self::THEOTOKOS_ICON,
    self::CALENDAR_EVENT,
  ];

  /**
   * Returns the supported source type values.
   *
   * @return array<int, string>
   *   Allowed source types.
   */
  public static function all(): array {
    return self::ALL;
  }

}
