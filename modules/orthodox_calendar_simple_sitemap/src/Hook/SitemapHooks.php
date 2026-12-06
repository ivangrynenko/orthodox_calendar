<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar_simple_sitemap\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\orthodox_calendar_simple_sitemap\Sitemap\OrthodoxCalendarDayLinkGenerator;
use Drupal\orthodox_calendar_simple_sitemap\Sitemap\OrthodoxCalendarSaintLinkGenerator;
use Drupal\simple_sitemap\Entity\SimpleSitemapInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Adds Orthodox Calendar links to Simple Sitemap.
 *
 * @internal
 */
final class SitemapHooks {

  /**
   * Constructs the hook implementation.
   */
  public function __construct(
    #[Autowire(service: 'orthodox_calendar_simple_sitemap.day_link_generator')]
    private readonly OrthodoxCalendarDayLinkGenerator $dayLinkGenerator,
    #[Autowire(service: 'orthodox_calendar_simple_sitemap.saint_link_generator')]
    private readonly OrthodoxCalendarSaintLinkGenerator $saintLinkGenerator,
  ) {}

  /**
   * Implements hook_simple_sitemap_arbitrary_links_alter().
   */
  #[Hook('simple_sitemap_arbitrary_links_alter')]
  public function alterArbitraryLinks(array &$arbitrary_links, SimpleSitemapInterface $sitemap): void {
    if ($sitemap->getType()->getSitemapGenerator()->getPluginId() !== 'default') {
      return;
    }

    $arbitrary_links = array_merge(
      $arbitrary_links,
      $this->dayLinkGenerator->buildLinks(),
      $this->saintLinkGenerator->buildLinks(),
    );
  }

}
