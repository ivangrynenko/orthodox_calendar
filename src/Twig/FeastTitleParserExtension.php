<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Provides Twig helpers for Orthodox calendar feast title rendering.
 */
final class FeastTitleParserExtension extends AbstractExtension {

  /**
   * {@inheritdoc}
   *
   * @return array<int, \Twig\TwigFunction>
   *   Available Twig functions.
   */
  public function getFunctions(): array {
    return [
      new TwigFunction('orthodox_calendar_parse_feast_title', [$this, 'parseFeastTitle']),
    ];
  }

  /**
   * Splits a title into the main part and explanatory context.
   *
   * The parser intentionally keeps short alias endings such as "(Масленица)"
   * inside the main title and only extracts explanatory endings like
   * "(переходящее празднование в ...)".
   *
   * @param mixed $label
   *   Raw feast label.
   *
   * @return array{main: string, note: string, url?: string}
   *   Parsed display parts.
   */
  public function parseFeastTitle(mixed $label): array {
    if (!is_scalar($label)) {
      return [
        'main' => '',
        'note' => '',
      ];
    }

    $label = trim((string) $label);
    if ($label === '') {
      return [
        'main' => '',
        'note' => '',
      ];
    }

    $linkedTitle = $this->parseLinkedTitle($label);
    if ($linkedTitle !== NULL) {
      return $linkedTitle;
    }

    if (!preg_match('/^(?<main>.+?)\s*\((?<note>[^()]+)\)\s*$/u', $label, $matches)) {
      return [
        'main' => $label,
        'note' => '',
      ];
    }

    $main = trim((string) $matches['main']);
    $note = trim((string) $matches['note']);
    if ($main === '' || $note === '' || !$this->isExplanatoryNote($note)) {
      return [
        'main' => $label,
        'note' => '',
      ];
    }

    return [
      'main' => $main,
      'note' => $note,
    ];
  }

  /**
   * Parses labels that append a markdown-linked feast after context text.
   *
   * @return array{main: string, note: string, url: string}|null
   *   Parsed linked title, or NULL when the label is not a linked title.
   */
  private function parseLinkedTitle(string $label): ?array {
    $linkedTitlePattern = '/^(?:(?<note>.+?)\s+)?'
      . '\[(?<main>[^\]]+)\]\((?<url>[^)]+)\)\s*$/u';

    if (!preg_match($linkedTitlePattern, $label, $matches)) {
      return NULL;
    }

    $main = trim((string) $matches['main']);
    $url = trim((string) $matches['url']);
    if ($main === '' || $url === '') {
      return NULL;
    }

    return [
      'main' => $main,
      'note' => trim((string) $matches['note']),
      'url' => $url,
    ];
  }

  /**
   * Determines if parenthetical note is explanatory and should be split out.
   */
  private function isExplanatoryNote(string $note): bool {
    // Keep short aliases in the main title: "(Масленица)", "(двунадесятый)".
    if (!preg_match('/\s/u', $note)) {
      return FALSE;
    }

    if (!preg_match('/[\p{L}\p{N}]/u', $note, $match)) {
      return FALSE;
    }

    $firstAlphaNumeric = (string) $match[0];

    // Explanatory notes typically start with lowercase words or a number.
    return (bool) preg_match('/^\p{Ll}$/u', $firstAlphaNumeric) || is_numeric($firstAlphaNumeric);
  }

}
