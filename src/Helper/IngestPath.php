<?php

namespace Drupal\flat_deposit\Helper;

/**
 * Resolves the fixed FLAT working directories below one ingest root.
 */
final class IngestPath {

  /**
   * Returns the configured ingest root without a trailing slash.
   */
  public static function root(): string {
    // PHP-FPM commonly clears its process environment. s6-overlay retains the
    // container environment as files, so read that fixed location as well as
    // getenv(). This keeps the module functional when it is deployed without
    // rebuilding Drupal's generated settings.php.
    $root = trim((string) getenv('FLAT_INGEST_DIR'));
    if ($root === '') {
      foreach ([
        '/var/run/s6/container_environment/FLAT_INGEST_DIR',
        '/run/s6/container_environment/FLAT_INGEST_DIR',
      ] as $environment_file) {
        if (is_file($environment_file) && is_readable($environment_file)) {
          $root = trim((string) file_get_contents($environment_file));
          if ($root !== '') {
            break;
          }
        }
      }
    }
    if ($root === '') {
      $root = trim((string) \Drupal::config('flat_deposit.settings')
        ->get('flat_deposit_general.ingest_dir'));
    }
    $root = rtrim($root, '/');
    if ($root === '') {
      throw new \RuntimeException('The FLAT ingest directory is not configured.');
    }
    if ($root[0] !== '/' || str_contains($root, "\0")) {
      throw new \RuntimeException('FLAT_INGEST_DIR must be an absolute path.');
    }
    return $root;
  }

  /**
   * Returns a path below the ingest root.
   */
  public static function directory(string $relative): string {
    if ($relative === '' || $relative[0] === '/' || preg_match('@(^|/)\.\.?(/|$)@', $relative)) {
      throw new \InvalidArgumentException('The ingest directory name must be a safe relative path.');
    }
    return self::root() . '/' . $relative;
  }

}
