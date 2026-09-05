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
   * @param string $fName
   *   Full path to file or folder.
   */
  public function __construct($fName) {
    $acl_string = shell_exec("getfacl " . escapeshellarg($fName));

    if (empty($acl_string)) {
      return NULL;
    }

    $acl_array = array_filter(explode("\n", $acl_string));

    $this->setHeader($acl_array);

    foreach ($acl_array as $item) {
      $str_array = explode(':', $item);
      $class = $this->getEntryType($str_array);
      $this->setAccess($class, $str_array);
    }
  }

  private function setHeader(array &$acl_array): void {
    $this->header['name'] = str_replace('# file: ', '', $acl_array[0]);
    $this->header['owner'] = str_replace('# owner: ', '', $acl_array[1]);
    $this->header['group'] = str_replace('# group: ', '', $acl_array[2]);

    unset($acl_array[0], $acl_array[1], $acl_array[2]);

    foreach ($acl_array as $key => $string) {
      if (strpos($string, '# flags: ') === 0) {
        $this->header['flags'] = str_replace('# flags: ', '', $acl_array[$key]);
        unset($acl_array[$key]);
      }
    }
  }

  public function getInfo(): array {
    return $this->info;
  }

  public function getHeader(): array {
    return $this->header;
  }

  private function getEntryType(array $permission_entry): string {
    switch ($permission_entry[0]) {
      case 'user':
        return strlen($permission_entry[1]) === 0 ? 'owner' : 'named user';

      case 'group':
        return strlen($permission_entry[1]) === 0 ? 'owning group' : 'named group';

      default:
        return $permission_entry[0];
    }
  }

  private function setAccess(string $class, array $permissions): void {
    $read = strpos($permissions[2], 'r') !== FALSE;
    $write = (bool) strpos($permissions[2], 'w');
    $execute = (bool) strpos($permissions[2], 'x');

    $id = NULL;
    switch ($class) {
      case 'owner':
        $id = $this->getHeader()['owner'];
        break;

      case 'named user':
        $id = $permissions[1];
        break;

      case 'owning group':
        $id = $this->getHeader()['group'];
        break;

      case 'named group':
        $id = $permissions[1];
        break;

      case 'other':
      default:
        $read = FALSE;
        $write = FALSE;
        $execute = FALSE;
    }

    if ($read) {
      $this->addToInfo('read', $class, $id);
    }
    if ($write) {
      $this->addToInfo('write', $class, $id);
    }
    if ($execute) {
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
    if (isset($this->info['write']['owner']) && is_numeric(array_search($id, $this->info['write']['owner']))) {
      return 'ID is owner of file or directory';
    }

    if (isset($this->info['write']['named user'])
      && is_numeric(array_search($id, $this->info['write']['named user']))) {
      return 'ID is named user of file or directory';
    }

    $groups = shell_exec("id -Gn " . escapeshellarg($id));
    if (empty($groups)) {
      return FALSE;
    }
    $groups_array = explode(' ', trim($groups));

    if (isset($this->info['write']['owning group'])
      && in_array((string) $this->info['write']['owning group'][0], $groups_array, TRUE)) {
      return 'ID is member of owning group of file or directory';
    }

    if (isset($this->info['write']['named group'])) {
      foreach ($this->info['write']['named group'] as $group_entry) {
        if (is_numeric(array_search($group_entry, $groups_array))) {
          return 'ID is member of a named group that has writing permissions for file or directory';
        }
      }
    }
    return FALSE;
  }

  public function checkReadAccess($id) {
    if (isset($this->info['read']['owner']) && is_numeric(array_search($id, $this->info['read']['owner']))) {
      return 'ID is owner of file or directory';
    }

    if (isset($this->info['read']['named user'])
      && is_numeric(array_search($id, $this->info['read']['named user']))) {
      return 'ID is named user of file or directory';
    }

    $groups = shell_exec("id -Gn " . escapeshellarg($id));
    if (empty($groups)) {
      return FALSE;
    }
    $groups_array = explode(' ', trim($groups));

    if (isset($this->info['read']['owning group'][0])
      && in_array((string) $this->info['read']['owning group'][0], $groups_array, TRUE)) {
      return 'ID is member of owning group of file or directory';
    }

    if (isset($this->info['read']['named group'])) {
      foreach ($this->info['read']['named group'] as $group_entry) {
        if (is_numeric(array_search($group_entry, $groups_array))) {
          return 'ID is member of a named group that has read permissions for file or directory';
        }
      }
    }
    return FALSE;
  }

}
