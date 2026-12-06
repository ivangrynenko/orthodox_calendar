<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar_algolia\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\orthodox_calendar_algolia\Service\CalendarMetadataBuilder;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Attaches Algolia metadata to calendar pages.
 *
 * @internal
 */
final class CalendarPageHooks {

  /**
   * Constructs the hook implementation.
   */
  public function __construct(
    #[Autowire(service: 'orthodox_calendar_algolia.metadata_builder')]
    private readonly CalendarMetadataBuilder $metadataBuilder,
  ) {}

  /**
   * Implements hook_orthodox_calendar_page_build_alter().
   *
   * Adds the canonical link, description and Open Graph metadata that the
   * Algolia records are built from, so search results and page heads agree.
   */
  #[Hook('orthodox_calendar_page_build_alter')]
  public function alterPageBuild(array &$build, array $context): void {
    $year = (string) ($context['year'] ?? '');
    $month = (string) ($context['month'] ?? '');
    $day = (string) ($context['day'] ?? '');
    $payload = is_array($context['payload'] ?? NULL) ? $context['payload'] : [];

    $metadata = match ($context['page'] ?? NULL) {
      'landing' => $this->metadataBuilder->buildLandingMetadata(),
      'day' => $this->metadataBuilder->buildDayMetadata($year, $month, $day, $context['day_data'] ?? []),
      'saint' => $this->metadataBuilder->buildSaintMetadata(
        $year,
        $month,
        $day,
        $payload['metadata_saint'] ?? [],
        $payload['metadata_hymnography'] ?? [],
      ),
      'liturgical_text' => $this->metadataBuilder->buildLiturgicalTextMetadata(
        $year,
        $month,
        $day,
        $payload['saint'] ?? [],
        $payload['metadata_title_text'] ?? $payload['text'] ?? [],
        $payload['metadata_text'] ?? [],
        (string) ($payload['active_language'] ?? 'ru'),
      ),
      default => NULL,
    };
    if ($metadata === NULL) {
      return;
    }

    $build['#attached']['html_head'] = array_merge(
      $build['#attached']['html_head'] ?? [],
      $this->metadataBuilder->buildHtmlHeadAttachments($metadata, ($context['page'] ?? NULL) === 'liturgical_text'),
    );
  }

}
