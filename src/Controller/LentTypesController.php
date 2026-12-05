<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Symfony\Component\HttpFoundation\RedirectResponse;

/**
 * Controller for /orthodox-calendar/fasting-types page.
 */
final class LentTypesController extends ControllerBase {

  /**
   * Returns page title.
   */
  public function getTitle(): string {
    return 'Посты Православной Церкви';
  }

  /**
   * Renders /orthodox-calendar/fasting-types page.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  public function view(): array {
    $title = $this->getTitle();

    return [
      '#theme' => 'orthodox_calendar_types_of_lent',
      '#heading' => $title,
      '#attached' => $this->buildHeadAttachments($title),
      '#cache' => [
        'contexts' => [
          'url.path',
          'languages:language_interface',
        ],
        'max-age' => 86400,
      ],
    ];
  }

  /**
   * Redirects legacy paths to canonical fasting types path.
   */
  public function redirectFromLegacyPath(): RedirectResponse {
    $response = $this->redirect('orthodox_calendar.types_of_lent');
    $response->setStatusCode(301);
    return $response;
  }

  /**
   * Redirects transliterated URI to canonical fasting types path.
   */
  public function redirectFromTransliteration(): RedirectResponse {
    $response = $this->redirect('orthodox_calendar.types_of_lent');
    $response->setStatusCode(301);
    return $response;
  }

  /**
   * Builds metadata and JSON-LD attachments.
   *
   * @param string $title
   *   Page title.
   *
   * @return array<string, mixed>
   *   Attachments array for render API.
   *
   * @SuppressWarnings(PHPMD.ExcessiveMethodLength)
   */
  private function buildHeadAttachments(string $title): array {
    $description = 'Посты Православной Церкви: цели, плоды, виды поста и духовный смысл постного делания.';
    $canonicalUrl = Url::fromRoute('orthodox_calendar.types_of_lent', [], ['absolute' => TRUE])->toString();

    $schema = [
      '@context' => 'https://schema.org',
      '@type' => 'Article',
      'inLanguage' => 'ru',
      'headline' => $title,
      'name' => $title,
      'description' => $description,
      'url' => $canonicalUrl,
      'mainEntityOfPage' => $canonicalUrl,
    ];

    return [
      'html_head_link' => [
        [
          [
            'rel' => 'canonical',
            'href' => $canonicalUrl,
          ],
          TRUE,
        ],
      ],
      'html_head' => [
        [
          [
            '#tag' => 'meta',
            '#attributes' => [
              'name' => 'description',
              'content' => $description,
            ],
          ],
          'orthodox_calendar_types_of_lent_meta_description',
        ],
        [
          [
            '#tag' => 'meta',
            '#attributes' => [
              'property' => 'og:type',
              'content' => 'article',
            ],
          ],
          'orthodox_calendar_types_of_lent_meta_og_type',
        ],
        [
          [
            '#tag' => 'meta',
            '#attributes' => [
              'property' => 'og:title',
              'content' => $title,
            ],
          ],
          'orthodox_calendar_types_of_lent_meta_og_title',
        ],
        [
          [
            '#tag' => 'meta',
            '#attributes' => [
              'property' => 'og:description',
              'content' => $description,
            ],
          ],
          'orthodox_calendar_types_of_lent_meta_og_description',
        ],
        [
          [
            '#tag' => 'meta',
            '#attributes' => [
              'property' => 'og:url',
              'content' => $canonicalUrl,
            ],
          ],
          'orthodox_calendar_types_of_lent_meta_og_url',
        ],
        [
          [
            '#tag' => 'meta',
            '#attributes' => [
              'name' => 'twitter:card',
              'content' => 'summary',
            ],
          ],
          'orthodox_calendar_types_of_lent_meta_twitter_card',
        ],
        [
          [
            '#tag' => 'meta',
            '#attributes' => [
              'name' => 'twitter:title',
              'content' => $title,
            ],
          ],
          'orthodox_calendar_types_of_lent_meta_twitter_title',
        ],
        [
          [
            '#tag' => 'meta',
            '#attributes' => [
              'name' => 'twitter:description',
              'content' => $description,
            ],
          ],
          'orthodox_calendar_types_of_lent_meta_twitter_description',
        ],
        [
          [
            '#tag' => 'script',
            '#attributes' => [
              'type' => 'application/ld+json',
              'id' => 'orthodox-calendar-fasting-types-jsonld',
            ],
            '#value' => $this->encodeJsonLd($schema),
          ],
          'orthodox_calendar_types_of_lent_jsonld',
        ],
      ],
    ];
  }

  /**
   * Encodes schema metadata as JSON-LD.
   */
  private function encodeJsonLd(array $schema): string {
    return json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
  }

}
