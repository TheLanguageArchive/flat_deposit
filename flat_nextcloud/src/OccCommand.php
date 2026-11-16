<?php

namespace Drupal\flat_nextcloud;

/** Builds the fixed container SSH invocation for a Nextcloud file scan. */
final class OccCommand {
  public const DEFAULT_PATH = '/var/www/html/occ';
  public const KNOWN_HOSTS = '/etc/flat/ssh/known_hosts';

  public static function isValidPath(string $path): bool {
    return str_starts_with($path, '/')
      && basename($path) === 'occ'
      && !preg_match('/[\\x00-\\x1f\\x7f]/', $path)
      && !array_intersect(explode('/', $path), ['.', '..']);
  }

  /**
   * Local argv bypasses the shell; SSH's remote command is separately quoted.
   *
   * @return string[]
   */
  public static function scan(string $occ_path, string $scan_path): array {
    if (!self::isValidPath($occ_path)) {
      throw new \InvalidArgumentException('The occ path must be an absolute path to an occ file, without traversal or control characters.');
    }
    if (str_contains($scan_path, "\0")) {
      throw new \InvalidArgumentException('The Nextcloud scan path contains a null byte.');
    }
    $remote = 'php -f ' . escapeshellarg($occ_path)
      . ' -- files:scan ' . escapeshellarg('--path=' . $scan_path);
    // The host key is pinned via the NEXTCLOUD_SSH_KNOWN_HOSTS secret, which the
    // container entrypoint installs as KNOWN_HOSTS. The server side accepts
    // only this exact command (nextcloud/flat-occ-scan forced command).
    return [
      '/usr/bin/ssh', '-i', '/etc/flat/ssh/id_nextcloud',
      '-o', 'BatchMode=yes', '-o', 'StrictHostKeyChecking=yes',
      '-o', 'UserKnownHostsFile=' . self::KNOWN_HOSTS, '-o', 'GlobalKnownHostsFile=/dev/null',
      '-o', 'ConnectTimeout=10', 'www-data@nextcloud', $remote,
    ];
  }
}
