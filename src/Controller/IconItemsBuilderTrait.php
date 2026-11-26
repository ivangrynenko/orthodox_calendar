<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Controller;

use Drupal\orthodox_calendar\Service\IconSourceType;

/**
 * Builds day-page icon gallery items from local icon registry entries.
 */
trait IconItemsBuilderTrait {

  /**
   * Appends feast icon items from calendar events.
   *
   * @param array<int, array<string, mixed>> $items
   *   Feast icon items.
   * @param array<string, bool> $seenItems
   *   Cross-gallery seen lookup.
   * @param array<int, mixed> $events
   *   Event data from the API.
   */
  protected function appendEventIconItems(array &$items, array &$seenItems, array $events): void {
    foreach ($events as $event) {
      if (!is_array($event) || !$this->eventSupportsFeastCarouselIcons($event)) {
        continue;
      }

      $eventId = trim((string) ($event['id'] ?? ''));
      if ($eventId === '') {
        continue;
      }

      $styledUrls = $this->iconRenderResolver->resolveStyledImageUrls(IconSourceType::CALENDAR_EVENT, $eventId);
      foreach ($styledUrls as $delta => $styledUrl) {
        $eventVariant = $event;
        $eventVariant['name'] = trim((string) (($eventVariant['label'] ?? $eventVariant['name'] ?? '') ?: $eventId));
        $eventVariant['icon_url'] = (string) ($styledUrl['icon_url'] ?? '');
        $eventVariant['viewer_url'] = (string) ($styledUrl['viewer_url'] ?? '');
        $eventVariant['icon_caption'] = (string) $eventVariant['name'];
        $eventVariant['accessible_name'] = $this->buildAccessibleIconName($eventVariant, (int) $delta, (string) $eventVariant['icon_caption']);
        $this->appendIconItem($items, $seenItems, IconSourceType::CALENDAR_EVENT, $eventId, (int) $delta, $eventVariant);
      }
    }
  }

  /**
   * Appends icon items from Theotokos icon entries.
   *
   * @param array<int, array<string, mixed>> $items
   *   Theotokos icon items.
   * @param array<string, bool> $seenItems
   *   Cross-gallery seen lookup.
   * @param array<int, mixed> $icons
   *   Theotokos icon data from the API.
   */
  protected function appendTheotokosIconItems(array &$items, array &$seenItems, array $icons): void {
    foreach ($icons as $icon) {
      if (!is_array($icon)) {
        continue;
      }
      $iconId = trim((string) ($icon['id'] ?? ''));
      if ($iconId === '') {
        continue;
      }
      $styledUrls = $this->iconRenderResolver->resolveStyledImageUrls(IconSourceType::THEOTOKOS_ICON, $iconId);
      foreach ($styledUrls as $delta => $styledUrl) {
        $iconVariant = $icon;
        $iconVariant['icon_url'] = (string) ($styledUrl['icon_url'] ?? '');
        $iconVariant['viewer_url'] = (string) ($styledUrl['viewer_url'] ?? '');
        $iconVariant['icon_caption'] = $this->buildIconCaption((string) ($iconVariant['name'] ?? ''));
        $iconVariant['accessible_name'] = $this->buildAccessibleIconName($iconVariant, (int) $delta, (string) $iconVariant['icon_caption']);
        $this->appendIconItem($items, $seenItems, IconSourceType::THEOTOKOS_ICON, $iconId, (int) $delta, $iconVariant);
      }
    }
  }

  /**
   * Appends icon items from saint entries.
   *
   * @param array{feasts: array<int, array<string, mixed>>, theotokos: array<int, array<string, mixed>>, saints: array<int, array<string, mixed>>} $iconItems
   *   Icon items grouped by gallery.
   * @param array<string, bool> $seenItems
   *   Cross-gallery seen lookup.
   * @param array<int, mixed> $saints
   *   Saint data from the API.
   */
  protected function appendSaintIconItems(array &$iconItems, array &$seenItems, array $saints): void {
    foreach ($saints as $saint) {
      if (!is_array($saint)) {
        continue;
      }

      $this->appendSaintIconItemVariants($iconItems, $seenItems, $saint);
    }
  }

  /**
   * Appends local icon variants for one saint entry.
   *
   * @param array{feasts: array<int, array<string, mixed>>, theotokos: array<int, array<string, mixed>>, saints: array<int, array<string, mixed>>} $iconItems
   *   Icon items grouped by gallery.
   * @param array<string, bool> $seenItems
   *   Cross-gallery seen lookup.
   * @param array<string, mixed> $saint
   *   Saint data from the API.
   */
  protected function appendSaintIconItemVariants(array &$iconItems, array &$seenItems, array $saint): void {
    $saintId = trim((string) ($saint['id'] ?? ''));
    if ($saintId === '') {
      return;
    }

    $styledUrls = $this->iconRenderResolver->resolveStyledImageUrls(IconSourceType::SAINT, $saintId);
    if ($styledUrls === []) {
      return;
    }

    $typeId = is_numeric($saint['typeId'] ?? NULL) ? (int) $saint['typeId'] : 9999;
    $saintName = trim((string) ($saint['name'] ?? ''));
    if ($this->saintSupportsFeastCarouselIcons($saint, $typeId)) {
      $this->appendSaintIconVariants($iconItems['feasts'], $seenItems, $saint, $saintId, $saintName, $styledUrls);
      return;
    }

    $isTheotokosIconSaint = $this->isTheotokosIconSaint($typeId, $saintName);
    $targetGroup = $isTheotokosIconSaint ? 'theotokos' : 'saints';
    $caption = $isTheotokosIconSaint ? $this->buildIconCaption($saintName) : $saintName;
    $styledUrls = $isTheotokosIconSaint ? $styledUrls : array_slice($styledUrls, 0, 1);
    $this->appendSaintIconVariants($iconItems[$targetGroup], $seenItems, $saint, $saintId, $caption, $styledUrls);
  }

  /**
   * Appends prepared saint icon variants to one gallery bucket.
   *
   * @param array<int, array<string, mixed>> $items
   *   Target gallery bucket.
   * @param array<string, bool> $seenItems
   *   Cross-gallery seen lookup.
   * @param array<string, mixed> $saint
   *   Saint data from the API.
   * @param string $saintId
   *   Saint identifier.
   * @param string $caption
   *   Icon caption.
   * @param array<int|string, array<string, mixed>> $styledUrls
   *   Local styled image URLs.
   */
  protected function appendSaintIconVariants(array &$items, array &$seenItems, array $saint, string $saintId, string $caption, array $styledUrls): void {
    foreach ($styledUrls as $delta => $styledUrl) {
      $saintVariant = $saint;
      $saintVariant['icon_url'] = (string) ($styledUrl['icon_url'] ?? '');
      $saintVariant['viewer_url'] = (string) ($styledUrl['viewer_url'] ?? '');
      $saintVariant['icon_caption'] = $caption;
      $saintVariant['accessible_name'] = $this->buildAccessibleIconName($saintVariant, (int) $delta, $caption);
      $this->appendIconItem($items, $seenItems, IconSourceType::SAINT, $saintId, (int) $delta, $saintVariant);
    }
  }

}
