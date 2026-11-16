<?php

namespace Drupal\flat_deposit\Helper;

use Drupal\file\FileInterface;
use Symfony\Component\Mime\MimeTypeGuesserInterface;

/**
 * Derives a file entity's MIME type on the server.
 *
 * Used for files created through JSON:API, whose request may carry any
 * "filemime" value. The file name is tried first because Fedora-backed URIs
 * (fedora://<id>/OBJ) have no extension; the URI is the fallback.
 */
final class ServerFileMime {

  public const UNKNOWN = 'application/octet-stream';

  /**
   * Guesses the MIME type from the file name, then from the URI.
   */
  public static function guess(FileInterface $file, MimeTypeGuesserInterface $guesser): string {
    foreach ([$file->getFilename(), $file->getFileUri()] as $path) {
      if (!is_string($path) || $path === '') {
        continue;
      }
      $mime = $guesser->guessMimeType($path);
      if (is_string($mime) && $mime !== '' && $mime !== self::UNKNOWN) {
        return $mime;
      }
    }
    return self::UNKNOWN;
  }

  /**
   * Replaces any client-supplied MIME type with the server-side guess.
   */
  public static function apply(FileInterface $file, MimeTypeGuesserInterface $guesser): void {
    $file->setMimeType(self::guess($file, $guesser));
  }

}
