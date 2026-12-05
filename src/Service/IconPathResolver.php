<?php

declare(strict_types=1);

namespace Drupal\orthodox_calendar\Service;

use Drupal\Core\File\Exception\FileException;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileUrlGeneratorInterface;

/**
 * Builds and manages local icon file paths.
 */
class IconPathResolver {

  private const BASE_DIRECTORY = 'public://orthodox-calendar/icons';

  /**
   * Image filename extensions accepted for locally stored remote icons.
   */
  private const ALLOWED_IMAGE_EXTENSIONS = [
    'gif',
    'jpeg',
    'jpg',
    'png',
    'webp',
  ];

  /**
   * Constructs the resolver.
   */
  public function __construct(
    private readonly FileSystemInterface $fileSystem,
    private readonly FileUrlGeneratorInterface $fileUrlGenerator,
  ) {}

  /**
   * Builds the expected local URI for one icon source.
   */
  public function buildLocalUri(string $sourceType, string $sourceId, int $iconDelta, string $remoteUrl): ?string {
    $path = (string) (parse_url($remoteUrl, PHP_URL_PATH) ?? '');
    $basename = basename(rawurldecode($path));
    $basename = $this->normalizeSafeIconBasename($basename);
    if ($basename === NULL) {
      return NULL;
    }

    $sourceDirectory = sprintf(
      '%s-%s',
      $this->sanitizeDirectoryName($sourceId . '-' . $iconDelta),
      substr(hash('sha256', $sourceId), 0, 12),
    );

    return sprintf(
      '%s/%s/%s/%s',
      self::BASE_DIRECTORY,
      $this->sanitizeDirectoryName($sourceType),
      $sourceDirectory,
      $basename,
    );
  }

  /**
   * Builds the public relative URL for a local URI.
   */
  public function buildRelativeUrl(string $localUri): string {
    return $this->fileUrlGenerator->generateString($localUri);
  }

  /**
   * Returns TRUE when the local file exists.
   */
  public function fileExists(?string $localUri): bool {
    if ($localUri === NULL || $localUri === '') {
      return FALSE;
    }

    return file_exists($this->fileSystem->realpath($localUri) ?: '');
  }

  /**
   * Stores one icon file locally.
   */
  public function saveFile(string $localUri, string $contents): void {
    $directory = dirname($localUri);
    $this->fileSystem->prepareDirectory(
      $directory,
      FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS,
    );
    $this->fileSystem->saveData($contents, $localUri, FileExists::Replace);
  }

  /**
   * Moves one icon file and removes its old directory when left empty.
   *
   * @return bool
   *   TRUE when the file now exists at the destination.
   */
  public function moveFile(string $sourceUri, string $destinationUri): bool {
    $directory = dirname($destinationUri);
    $this->fileSystem->prepareDirectory(
      $directory,
      FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS,
    );
    try {
      $this->fileSystem->move($sourceUri, $destinationUri, FileExists::Replace);
    }
    catch (FileException) {
      return FALSE;
    }

    $sourceDirectory = $this->fileSystem->realpath(dirname($sourceUri));
    if ($sourceDirectory !== FALSE && is_dir($sourceDirectory) && count(scandir($sourceDirectory) ?: []) === 2) {
      $this->fileSystem->rmdir(dirname($sourceUri));
    }

    return TRUE;
  }

  /**
   * Deletes one local file when present.
   */
  public function deleteFile(?string $localUri): void {
    if (!$this->fileExists($localUri)) {
      return;
    }
    $this->fileSystem->delete($localUri);
  }

  /**
   * Deletes the icon sync directory tree.
   */
  public function deleteAllFiles(): void {
    $realpath = $this->fileSystem->realpath(self::BASE_DIRECTORY);
    if ($realpath === FALSE || !is_dir($realpath)) {
      return;
    }
    $this->fileSystem->deleteRecursive(self::BASE_DIRECTORY);
  }

  /**
   * Sanitizes a path segment used for local directories.
   */
  private function sanitizeDirectoryName(string $value): string {
    $sanitized = preg_replace('/[^A-Za-z0-9_.-]+/', '-', $value) ?? '';
    return trim($sanitized, '-.') ?: 'item';
  }

  /**
   * Returns a normalized image basename, or NULL for unsafe extensions.
   */
  private function normalizeSafeIconBasename(string $basename): ?string {
    if ($basename === '' || $basename === '.' || $basename === '..') {
      return NULL;
    }

    $extension = mb_strtolower(pathinfo($basename, PATHINFO_EXTENSION));
    if (!in_array($extension, self::ALLOWED_IMAGE_EXTENSIONS, TRUE)) {
      return NULL;
    }

    $extensionLength = strlen($extension) + 1;
    $name = substr($basename, 0, -$extensionLength);
    if ($name === '') {
      return NULL;
    }

    return $name . '.' . $extension;
  }

}
