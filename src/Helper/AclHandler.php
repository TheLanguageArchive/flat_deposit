<?php

namespace Drupal\flat_deposit\Helper;

/**
 * Parses POSIX ACL output from `getfacl` for a file or folder.
 *
 * Ported from the byte-identical `class.AclHandler.inc` shipped with
 * flat_workspaces and flat_nextcloud. Consolidated here so both submodules
 * (and any other consumer) can share one implementation.
 */
class AclHandler {

  private $header = [];
  private $info = [];

  /**
   * Parsed access ACL entries, including entries with no permissions.
   *
   * @var array<int,array{class:string,id:?string,permissions:string}>
   */
  private array $entries = [];

  /**
   * @param string $fName
   *   Full path to file or folder.
   */
  public function __construct($fName) {
    $output = [];
    $status = 1;
    exec('getfacl --absolute-names -- ' . escapeshellarg($fName) . ' 2>/dev/null', $output, $status);
    if ($status !== 0 || !$output) {
      return;
    }

    $this->parse($output);
  }

  /**
   * Parses getfacl output and applies the ACL mask to affected entries.
   */
  private function parse(array $lines): void {
    $parsed = [];
    $mask = NULL;

    foreach ($lines as $line) {
      if (preg_match('/^# (file|owner|group|flags): (.*)$/', $line, $matches)) {
        $this->header[$matches[1] === 'file' ? 'name' : $matches[1]] = $matches[2];
        continue;
      }

      // Default ACLs describe newly created children, not access to this path.
      if (str_starts_with($line, 'default:')) {
        continue;
      }

      if (!preg_match('/^(user|group|mask|other):([^:]*):([rwx-]{3})(?:\\s+#effective:([rwx-]{3}))?$/', trim($line), $matches)) {
        continue;
      }

      $entry = [
        'type' => $matches[1],
        'qualifier' => $matches[2],
        'permissions' => $matches[3],
        'effective' => $matches[4] ?? NULL,
      ];
      if ($entry['type'] === 'mask') {
        $mask = $entry['permissions'];
      }
      $parsed[] = $entry;
    }

    foreach ($parsed as $entry) {
      if ($entry['type'] === 'mask') {
        continue;
      }

      $class = match ($entry['type']) {
        'user' => $entry['qualifier'] === '' ? 'owner' : 'named user',
        'group' => $entry['qualifier'] === '' ? 'owning group' : 'named group',
        default => 'other',
      };
      $id = match ($class) {
        'owner' => $this->header['owner'] ?? NULL,
        'owning group' => $this->header['group'] ?? NULL,
        'named user', 'named group' => $entry['qualifier'],
        default => NULL,
      };

      $permissions = $entry['effective'] ?: $entry['permissions'];
      if (!$entry['effective'] && $mask !== NULL && in_array($class, ['named user', 'owning group', 'named group'], TRUE)) {
        $permissions = $this->applyMask($permissions, $mask);
      }

      $this->entries[] = [
        'class' => $class,
        'id' => $id,
        'permissions' => $permissions,
      ];
      $this->addPermissionsToInfo($class, $id, $permissions);
    }
  }

  private function applyMask(string $permissions, string $mask): string {
    $effective = '';
    for ($index = 0; $index < 3; $index++) {
      $effective .= $permissions[$index] !== '-' && $mask[$index] !== '-'
        ? $permissions[$index]
        : '-';
    }
    return $effective;
  }

  public function getInfo(): array {
    return $this->info;
  }

  public function getHeader(): array {
    return $this->header;
  }

  private function addPermissionsToInfo(string $class, ?string $id, string $permissions): void {
    if ($permissions[0] === 'r') {
      $this->addToInfo('read', $class, $id);
    }
    if ($permissions[1] === 'w') {
      $this->addToInfo('write', $class, $id);
    }
    if ($permissions[2] === 'x') {
      $this->addToInfo('execute', $class, $id);
    }
  }

  private function addToInfo(string $permission_type, string $entry_type, ?string $id = NULL): void {
    if (isset($id)) {
      $this->info[$permission_type][$entry_type][] = $id;
    }
    else {
      $this->info[$permission_type][$entry_type] = TRUE;
    }
  }

  public function checkWriteAccess($id) {
    return $this->checkAccess((string) $id, 'w');
  }

  public function checkReadAccess($id) {
    return $this->checkAccess((string) $id, 'r');
  }

  /**
   * Evaluates a POSIX access ACL in owner, named-user, group, other order.
   */
  private function checkAccess(string $id, string $permission): bool {
    foreach ($this->entries as $entry) {
      if ($entry['class'] === 'owner' && $entry['id'] === $id) {
        return str_contains($entry['permissions'], $permission);
      }
    }

    foreach ($this->entries as $entry) {
      if ($entry['class'] === 'named user' && $entry['id'] === $id) {
        return str_contains($entry['permissions'], $permission);
      }
    }

    $groups = $this->groupsFor($id);
    $matched_group = FALSE;
    $group_access = FALSE;
    foreach ($this->entries as $entry) {
      if (in_array($entry['class'], ['owning group', 'named group'], TRUE)
        && $entry['id'] !== NULL
        && in_array($entry['id'], $groups, TRUE)) {
        $matched_group = TRUE;
        $group_access = $group_access || str_contains($entry['permissions'], $permission);
      }
    }
    if ($matched_group) {
      return $group_access;
    }

    foreach ($this->entries as $entry) {
      if ($entry['class'] === 'other') {
        return str_contains($entry['permissions'], $permission);
      }
    }
    return FALSE;
  }

  /**
   * Gets Unix groups when the supplied Drupal identity is known to NSS.
   */
  private function groupsFor(string $id): array {
    $output = [];
    $status = 1;
    exec('id -Gn ' . escapeshellarg($id) . ' 2>/dev/null', $output, $status);
    if ($status !== 0 || !$output) {
      return [];
    }
    return preg_split('/\\s+/', trim(implode(' ', $output))) ?: [];
  }

}
