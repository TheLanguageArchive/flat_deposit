<?php

namespace Drupal\flat_workspaces;

use Drupal\Core\Session\AccountInterface;
use Drupal\flat_deposit\Helper\AclHandler;

/**
 * Enumerates local workspace directories and checks per-user ACL access.
 *
 * Ported from the pre-D10 procedural helpers in inc/class.Workspaces.inc.
 * Only the pieces that survive the modernized bundle-creation flow are kept:
 * the interactive Department/Workspace/Subfolder navigation container is
 * gone (replaced by the unified directory chooser in FlatBundleForm), and
 * the node.pages loadInclude is removed.
 */
class Workspaces {

  /**
   * Returns every writable workspace subdirectory available to $account.
   *
   * Keys are local:// stream-wrapper URIs; values are human-facing labels
   * relative to the department root. Used by hook_flat_deposit_directory_options
   * to contribute this module's entries to the shared bundle-source chooser.
   */
  public static function listWritableDirectories(AccountInterface $account): array {
    $config = \Drupal::config('flat_workspaces.settings');
    $departments = $config->get('department_mapping') ?: [];
    $workspace_folder = (string) $config->get('workspace_folder');
    $archive_folder = (string) $config->get('archive_folder');
    if (!$departments || $workspace_folder === '') {
      return [];
    }

    $options = [];
    foreach (array_keys($departments) as $department) {
      $workspaces_uri = "local://$department/$workspace_folder";
      $workspaces = self::listAccessibleFolderContent(
        $workspaces_uri,
        NULL,
        ['isDir', 'userHasReadPermissions', 'webUserHasReadPermissions', 'isNotDot', 'isNotDoubleDot'],
      );
      foreach ($workspaces as $workspace) {
        $workspace_root = "$workspaces_uri/$workspace" . ($archive_folder !== '' ? "/$archive_folder" : '');
        self::collectWritableSubdirs($workspace_root, $workspace_root, "$department / $workspace", $options);
      }
    }
    return $options;
  }

  /**
   * Recursively harvests writable subdirectories of the given root.
   *
   * Only leaf-candidate directories are added — but every level under the
   * archive_folder is listed, since the top-level "no subfolders" rule is
   * enforced later by BundleDirectoryValidator.
   */
  protected static function collectWritableSubdirs(string $current_uri, string $root_uri, string $label_prefix, array &$options): void {
    $subDirs = self::listAccessibleFolderContent(
      $current_uri,
      $root_uri,
      ['hasValidDirectoryName', 'isDir', 'userHasWritePermissions', 'webUserHasWritePermissions', 'isNotDot', 'isNotDoubleDot'],
    );
    foreach ($subDirs as $sub) {
      $child_uri = "$current_uri/$sub";
      $child_label = "$label_prefix / $sub";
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

  public static function isAccessibleDir(string $directory): bool {
    return is_dir($directory) && is_readable($directory);
  }

  public static function isAccessible(string $directory): bool {
    return is_readable($directory);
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

  public static function isArchiveFolder(string $directory): bool {
    if (!is_dir($directory)) {
      return FALSE;
    }
    $archive_folder = \Drupal::config('flat_workspaces.settings')->get('archive_folder');
    return basename($directory) === $archive_folder;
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

  public static function userHasReadPermissions(string $directory): bool {
    return self::checkAcl($directory, 'read', TRUE);
  }

  public static function webUserHasReadPermissions(string $directory): bool {
    return self::checkAcl($directory, 'read', FALSE);
  }

  public static function userHasWritePermissions(string $directory): bool {
    return self::checkAcl($directory, 'write', TRUE);
  }

  public static function webUserHasWritePermissions(string $directory): bool {
    return self::checkAcl($directory, 'write', FALSE);
  }

  protected static function checkAcl(string $directory, string $mode, bool $as_current_user): bool {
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

    if ($as_current_user) {
      $username = \Drupal::currentUser()->getAccountName();
      $id = $username === 'admin' ? exec('whoami') : $username;
      $id = str_replace('@mpi.nl', '', $id);
    }
    else {
      $id = exec('whoami');
    }

    return $mode === 'write'
      ? (bool) $acl->checkWriteAccess($id)
      : (bool) $acl->checkReadAccess($id);
  }

  public static function isDirInUse(string $directory): bool {
    $ids = \Drupal::entityTypeManager()->getStorage('flat_bundle')->getQuery()
      ->accessCheck(FALSE)
      ->condition('flat_original_path', $directory)
      ->execute();
    return !empty($ids);
  }

}
