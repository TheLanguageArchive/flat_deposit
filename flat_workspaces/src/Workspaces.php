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
   * Lists one level of the configured workspace hierarchy.
   *
   * An empty parent returns configured departments without touching the
   * filesystem. Department expansion lists its workspaces, workspace
   * expansion enters archive_folder, and subsequent requests list exactly one
   * directory level. NULL means the requested parent is outside the configured
   * hierarchy; an empty array means a valid parent has no accessible children.
   */
  public static function listDirectoryChildren(AccountInterface $account, string $parent = ''): ?array {
    $config = \Drupal::config('flat_workspaces.settings');
    $departments = $config->get('department_mapping') ?: [];
    $workspace_folder = trim((string) $config->get('workspace_folder'), '/');
    $archive_folder = trim((string) $config->get('archive_folder'), '/');
    if (!$departments || $workspace_folder === '' || $archive_folder === '') {
      return [];
    }

    if ($parent === '') {
      $children = [];
      foreach (array_keys($departments) as $department) {
        $children[] = [
          'uri' => "local://$department",
          'label' => $department,
          'selectable' => FALSE,
        ];
      }
      usort($children, static fn(array $a, array $b): int => strnatcasecmp($a['label'], $b['label']));
      return $children;
    }

    $segments = self::localUriSegments($parent);
    if ($segments === NULL || !isset($departments[$segments[0]])) {
      return NULL;
    }
    $department = $segments[0];

    // A department node expands directly to the workspaces inside the fixed
    // workspace_folder; the structural folder itself is not shown.
    if (count($segments) === 1) {
      $workspaces_uri = "local://$department/$workspace_folder";
      $workspaces = self::listAccessibleFolderContent(
        $workspaces_uri,
        NULL,
        [
          'hasValidDirectoryName',
          'isDir',
          static fn(string $path): bool => self::accountHasPermissions($path, 'read', $account),
          'webUserHasReadPermissions',
          'isNotDot',
          'isNotDoubleDot',
        ],
      );
      $children = array_map(static fn(string $workspace): array => [
        'uri' => "$workspaces_uri/$workspace",
        'label' => $workspace,
        'selectable' => FALSE,
      ], $workspaces);
      usort($children, static fn(array $a, array $b): int => strnatcasecmp($a['label'], $b['label']));
      return $children;
    }

    if ($segments[1] !== $workspace_folder || count($segments) === 2) {
      return NULL;
    }
    $workspace_uri = "local://$department/$workspace_folder/{$segments[2]}";
    if (!self::workspaceIsAccessible($workspace_uri, $account)) {
      return NULL;
    }

    // A workspace node expands directly into its fixed archive_folder.
    if (count($segments) === 3) {
      $directory = "$workspace_uri/$archive_folder";
    }
    else {
      if (count($segments) < 5 || $segments[3] !== $archive_folder
        || !self::isUserDirectory($account, $parent)) {
        return NULL;
      }
      $directory = $parent;
    }

    $subdirectories = self::listAccessibleFolderContent(
      $directory,
      $directory,
      [
        'hasValidDirectoryName',
        'isDir',
        static fn(string $path): bool => self::accountHasPermissions($path, 'write', $account),
        'webUserHasWritePermissions',
        'isNotDot',
        'isNotDoubleDot',
      ],
    );
    $children = array_map(static fn(string $subdirectory): array => [
      'uri' => "$directory/$subdirectory",
      'label' => $subdirectory,
      'selectable' => TRUE,
    ], $subdirectories);
    usort($children, static fn(array $a, array $b): int => strnatcasecmp($a['label'], $b['label']));
    return $children;
  }

  /**
   * Checks a submitted local URI without enumerating the workspace tree.
   */
  public static function isUserDirectory(AccountInterface $account, string $uri): bool {
    $segments = self::localUriSegments($uri);
    if ($segments === NULL) {
      return FALSE;
    }

    $config = \Drupal::config('flat_workspaces.settings');
    $departments = $config->get('department_mapping') ?: [];
    $workspace_folder = trim((string) $config->get('workspace_folder'), '/');
    $archive_folder = trim((string) $config->get('archive_folder'), '/');
    if (count($segments) < 5 || !isset($departments[$segments[0]])
      || $segments[1] !== $workspace_folder || $segments[3] !== $archive_folder) {
      return FALSE;
    }
    foreach (array_slice($segments, 2) as $segment) {
      if (!self::hasValidDirectoryName($segment)) {
        return FALSE;
      }
    }

    $workspace_uri = "local://{$segments[0]}/$workspace_folder/{$segments[2]}";
    $archive_uri = "$workspace_uri/$archive_folder";
    $archive_path = \Drupal::service('file_system')->realpath($archive_uri);
    $path = \Drupal::service('file_system')->realpath($uri);
    if (!$archive_path || !$path || !is_dir($path)
      || !str_starts_with($path, rtrim($archive_path, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
      return FALSE;
    }

    return self::workspaceIsAccessible($workspace_uri, $account)
      && self::accountHasPermissions($uri, 'write', $account)
      && self::webUserHasWritePermissions($uri);
  }

  /**
   * Splits a local:// URI and rejects ambiguous or traversal components.
   */
  protected static function localUriSegments(string $uri): ?array {
    if (!str_starts_with($uri, 'local://')) {
      return NULL;
    }
    $target = substr($uri, strlen('local://'));
    if ($target === '' || str_contains($target, '\\')) {
      return NULL;
    }
    $segments = explode('/', $target);
    if (array_intersect($segments, ['', '.', '..'])) {
      return NULL;
    }
    return $segments;
  }

  protected static function workspaceIsAccessible(string $workspace_uri, AccountInterface $account): bool {
    return is_dir($workspace_uri)
      && self::accountHasPermissions($workspace_uri, 'read', $account)
      && self::webUserHasReadPermissions($workspace_uri);
  }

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
        [
          'isDir',
          static fn(string $path): bool => self::accountHasPermissions($path, 'read', $account),
          'webUserHasReadPermissions',
          'isNotDot',
          'isNotDoubleDot',
        ],
      );
      foreach ($workspaces as $workspace) {
        $workspace_root = "$workspaces_uri/$workspace" . ($archive_folder !== '' ? "/$archive_folder" : '');
        self::collectWritableSubdirs($workspace_root, $workspace_root, "$department / $workspace", $options, $account);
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
  protected static function collectWritableSubdirs(string $current_uri, string $root_uri, string $label_prefix, array &$options, AccountInterface $account): void {
    $subDirs = self::listAccessibleFolderContent(
      $current_uri,
      $root_uri,
      [
        'hasValidDirectoryName',
        'isDir',
        static fn(string $path): bool => self::accountHasPermissions($path, 'write', $account),
        'webUserHasWritePermissions',
        'isNotDot',
        'isNotDoubleDot',
      ],
    );
    foreach ($subDirs as $sub) {
      $child_uri = "$current_uri/$sub";
      $child_label = "$label_prefix / $sub";
      $options[$child_uri] = $child_label;
      self::collectWritableSubdirs($child_uri, $root_uri, $child_label, $options, $account);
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
      $passed = is_string($filter) ? self::$filter($path) : $filter($path);
      if (!$passed) {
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
    $account = $as_current_user ? \Drupal::currentUser() : NULL;
    return self::accountHasPermissions($directory, $mode, $account);
  }

  /**
   * Checks access for a Drupal account, or for the PHP worker when NULL.
   */
  protected static function accountHasPermissions(string $directory, string $mode, ?AccountInterface $account): bool {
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

    if ($account) {
      $username = $account->getAccountName();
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
