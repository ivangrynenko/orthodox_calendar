<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar_simple_sitemap\Sitemap;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\simple_sitemap\Manager\Generator;
use Drupal\simple_sitemap\Queue\QueueWorker;
use Psr\Log\LoggerInterface;

/**
 * Schedules weekly quiet-hours sitemap regeneration for Orthodox Calendar URLs.
 */
final class OrthodoxCalendarWeeklyRegenerationManager {

  public const STATE_LAST_SUCCESSFUL_SLOT = 'orthodox_calendar_simple_sitemap.weekly_regeneration.last_successful_slot';
  public const STATE_ACTIVE_SLOT = 'orthodox_calendar_simple_sitemap.weekly_regeneration.active_slot';

  private const DEFAULT_SCHEDULE_DAY = 'saturday';
  private const DEFAULT_SCHEDULE_HOUR = 23;
  private const DEFAULT_WINDOW_HOURS = 8;
  private const VALID_SCHEDULE_DAYS = [
    'monday',
    'tuesday',
    'wednesday',
    'thursday',
    'friday',
    'saturday',
    'sunday',
  ];

  /**
   * Creates a new weekly regeneration manager.
   */
  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly StateInterface $state,
    private readonly TimeInterface $time,
    private readonly Generator $generator,
    private readonly QueueWorker $queueWorker,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * Runs scheduled sitemap regeneration during the configured quiet-hours slot.
   */
  public function runScheduledGeneration(): void {
    $now = $this->getCurrentSiteTime();

    if ($this->queueWorker->generationInProgress()) {
      $activeSlotKey = (string) $this->state->get(self::STATE_ACTIVE_SLOT, '');
      if ($activeSlotKey === '') {
        return;
      }
      $this->runGenerationForSlot($activeSlotKey);
      return;
    }

    if (!$this->isWeeklyRegenerationEnabled() || !$this->isWithinCurrentSlotWindow($now)) {
      return;
    }

    $slotKey = $this->getSlotKey($this->getMostRecentSlotStart($now));
    $lastSuccessfulSlot = (string) $this->state->get(self::STATE_LAST_SUCCESSFUL_SLOT, '');
    if ($lastSuccessfulSlot === $slotKey) {
      return;
    }

    $this->runGenerationForSlot($slotKey);
  }

  /**
   * Runs generation for a specific scheduled slot and updates state on success.
   *
   * @param string $slotKey
   *   The schedule slot identifier.
   */
  private function runGenerationForSlot(string $slotKey): void {
    $this->logger->info(
      'Orthodox Calendar sitemap regeneration running for slot {slot}.',
      ['slot' => $slotKey],
    );

    try {
      $this->generator->generate(QueueWorker::GENERATE_TYPE_CRON);
    }
    catch (\Throwable $throwable) {
      $this->logger->error(
        'Orthodox Calendar sitemap regeneration failed for slot {slot}: {message}',
        [
          'slot' => $slotKey,
          'message' => $throwable->getMessage(),
        ],
      );
      return;
    }

    if ($this->queueWorker->generationInProgress()) {
      $this->state->set(self::STATE_ACTIVE_SLOT, $slotKey);
      return;
    }

    $this->state->set(self::STATE_LAST_SUCCESSFUL_SLOT, $slotKey);
    $this->state->delete(self::STATE_ACTIVE_SLOT);
    $this->logger->info(
      'Orthodox Calendar sitemap regeneration completed for slot {slot}.',
      ['slot' => $slotKey],
    );
  }

  /**
   * Checks whether weekly regeneration is enabled.
   */
  private function isWeeklyRegenerationEnabled(): bool {
    return (bool) $this->configFactory
      ->get('orthodox_calendar_simple_sitemap.settings')
      ->get('weekly_regeneration_enabled');
  }

  /**
   * Checks whether the current time falls inside the active weekly slot window.
   *
   * @param \DateTimeImmutable $now
   *   The current site time.
   */
  private function isWithinCurrentSlotWindow(\DateTimeImmutable $now): bool {
    $slotStart = $this->getMostRecentSlotStart($now);
    $slotEnd = $slotStart->modify(sprintf('+%d hours', $this->getConfiguredWindowHours()));

    return $now >= $slotStart && $now < $slotEnd;
  }

  /**
   * Returns the most recent configured slot start at or before the given time.
   *
   * @param \DateTimeImmutable $now
   *   The current site time.
   */
  private function getMostRecentSlotStart(\DateTimeImmutable $now): \DateTimeImmutable {
    $slotStart = $now->modify('this ' . $this->getConfiguredScheduleDay())
      ->setTime($this->getConfiguredScheduleHour(), 0, 0);

    if ($slotStart > $now) {
      $slotStart = $slotStart->modify('-7 days');
    }

    return $slotStart;
  }

  /**
   * Returns the normalized slot identifier.
   *
   * @param \DateTimeImmutable $slotStart
   *   The slot start time.
   */
  private function getSlotKey(\DateTimeImmutable $slotStart): string {
    return $slotStart->format(\DATE_ATOM);
  }

  /**
   * Resolves the current site time in the configured timezone.
   */
  private function getCurrentSiteTime(): \DateTimeImmutable {
    return (new \DateTimeImmutable('@' . $this->time->getCurrentTime()))
      ->setTimezone($this->getSiteTimezone());
  }

  /**
   * Resolves the configured site timezone.
   */
  private function getSiteTimezone(): \DateTimeZone {
    $timezone = (string) ($this->configFactory->get('system.date')->get('timezone.default') ?: date_default_timezone_get());

    return new \DateTimeZone($timezone);
  }

  /**
   * Returns the configured weekly slot day.
   */
  private function getConfiguredScheduleDay(): string {
    $configuredDay = mb_strtolower((string) $this->configFactory
      ->get('orthodox_calendar_simple_sitemap.settings')
      ->get('weekly_regeneration_day'));

    if (!in_array($configuredDay, self::VALID_SCHEDULE_DAYS, TRUE)) {
      return self::DEFAULT_SCHEDULE_DAY;
    }

    return $configuredDay;
  }

  /**
   * Returns the configured weekly slot hour.
   */
  private function getConfiguredScheduleHour(): int {
    $hour = $this->configFactory
      ->get('orthodox_calendar_simple_sitemap.settings')
      ->get('weekly_regeneration_hour');

    if ($hour === NULL || $hour === '') {
      return self::DEFAULT_SCHEDULE_HOUR;
    }

    return max(0, min(23, (int) $hour));
  }

  /**
   * Returns the configured slot duration in hours.
   */
  private function getConfiguredWindowHours(): int {
    $hours = (int) $this->configFactory
      ->get('orthodox_calendar_simple_sitemap.settings')
      ->get('weekly_regeneration_window_hours');

    return max(1, min(168, $hours ?: self::DEFAULT_WINDOW_HOURS));
  }

}
