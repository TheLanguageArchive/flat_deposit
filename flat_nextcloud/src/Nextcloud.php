<?php

namespace Drupal\flat_nextcloud;

use Drupal\Core\Session\AccountInterface;
use Drupal\flat_deposit\Helper\AclHandler;
use Drupal\user\Entity\User;

/**
 * Enumerates a user's Nextcloud directories via the nextcloud:// wrapper.
 *
 * Ported from the pre-D10 procedural helpers in inc/class.Nextcloud.inc.
 * The interactive Nextcloud navigation container is gone — replaced by the
 * unified directory chooser in FlatBundleForm — and the node.pages loadInclude
 * is removed.
 */
class Nextcloud {

  /**
   * Returns every writable Nextcloud subdirectory available to $account.
   *
   * Keys are nextcloud:// stream-wrapper URIs; values are labels relative to
   * the user's Nextcloud "files" root. Contributed to the shared bundle
   * source chooser via hook_flat_deposit_directory_options.
   */
  public static function listWritableDirectories(AccountInterface $account): array {
    $user = User::load($account->id());
    if (!$user) {
      return [];
    }
    $uid = $user->hasField('nextcloud_uid') && !$user->get('nextcloud_uid')->isEmpty()
      ? $user->get('nextcloud_uid')->value
      : '';
    $enabled = $user->hasField('nextcloud_integration') && !$user->get('nextcloud_integration')->isEmpty()
      ? (bool) $user->get('nextcloud_integration')->value
      : FALSE;
    if (!$enabled || !$uid) {
      return [];
    }

    $root_uri = "nextcloud://$uid/files";
    if (!file_exists($root_uri)) {
      return [];
    }

    $options = [];
    self::collectWritableSubdirs($root_uri, $root_uri, '', $options);
    return $options;
  }

  protected static function collectWritableSubdirs(string $current_uri, string $root_uri, string $label_prefix, array &$options): void {
    // Nextcloud files under {uid}/files/ are owned by that user by definition
    // (per-user storage silo), so listing is gated only on directory shape —
    // no filesystem ACL check like flat_workspaces needs.
    $subDirs = self::listAccessibleFolderContent(
      $current_uri,
      $root_uri,
      ['hasValidDirectoryName', 'isDir', 'isNotDot', 'isNotDoubleDot'],
    );
    foreach ($subDirs as $sub) {
      $child_uri = "$current_uri/$sub";
      $child_label = $label_prefix === '' ? $sub : "$label_prefix / $sub";
      $options[$child_uri] = $child_label;
      self::collectWritableSubdirs($child_uri, $root_uri, $child_label, $options);
    }
  }

  public static function listAccessibleFolderContent(string $directory, ?string $root, array $filters = []): array {
    $content = [];
    if (!file_exists($directory)) {
      return $content;
    }

    if ($directory === $root) {
      $filters[] = 'isNotDoubleDot';
    }

    $results = @scandir($directory);
    if ($results === FALSE) {
      return $content;
    }

    foreach ($results as $result) {
      $full_path = "$directory/$result";
      if (self::passedAllChecks($full_path, $filters)) {
        $content[] = $result;
      }
    }

    return $content;
  }

  public static function passedAllChecks(string $path, array $filters): bool {
    foreach ($filters as $filter) {
      if (!self::$filter($path)) {
        return FALSE;
      }
    }
    return TRUE;
  }

  public static function hasValidDirectoryName(string $directory): bool {
    $dir_name = basename($directory);
    if ($dir_name === '.' || $dir_name === '..') {
      return TRUE;
    }
    return (bool) preg_match('/^(?!\\.)[\w .-]+$/', $dir_name);
  }

  public static function isDir(string $directory): bool {
    return is_dir($directory);
  }

  public static function isNotDot(string $directory): bool {
    return basename($directory) !== '.';
  }

  public static function isNotDoubleDot(string $directory): bool {
    return basename($directory) !== '..';
  }

  public static function hasSubfolders(string $directory): bool {
    if (!is_dir($directory)) {
      return FALSE;
    }
    $content = \Drupal::service('file_system')->scanDirectory($directory, '/.*/', ['recurse' => FALSE]);
    foreach ($content as $item) {
      if (is_dir($item->uri)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  public static function webUserHasWritePermissions(string $directory): bool {
    if (!is_dir($directory)) {
      return FALSE;
    }
    $realpath = \Drupal::service('file_system')->realpath($directory);
    if (!$realpath) {
      return FALSE;
    }
    $acl = new AclHandler($realpath);
    if (empty($acl->getInfo())) {
      return FALSE;
    }
    return (bool) $acl->checkWriteAccess(exec('whoami'));
  }

  public static function isDirInUse(string $directory): bool {
    $ids = \Drupal::entityTypeManager()->getStorage('flat_bundle')->getQuery()
      ->accessCheck(FALSE)
      ->condition('flat_original_path', $directory)
      ->execute();
    return !empty($ids);
  }

}
