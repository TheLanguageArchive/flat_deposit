<?php

namespace Drupal\flat_deposit\Access;

use Drupal\Core\Session\AccountInterface;
use Drupal\node\NodeInterface;
use Drupal\user\Entity\Role;
use Drupal\user\EntityOwnerInterface;

/**
 * Shared per-user write-access helpers for deposit operations.
 *
 * Creating or modifying archival objects must respect the flat_permissions
 * write policy of the target node (with hierarchy fallback), not merely the
 * generic "use deposit module" permission. Staging nodes (flat_bundle) are
 * owned by the depositor and are gated by ownership instead.
 */
trait DepositWriteAccessTrait {

  /**
   * Whether $account may write to $node per the flat_permissions write policy
   * (with hierarchy fallback).
   *
   * Bypass roles (superuser, admin roles, configured write_bypass_roles) do
   * NOT satisfy this check: creating or updating archival objects always
   * requires the account to appear in the effective write policy of the target
   * node itself.
   *
   * If flat_permissions is not installed there is no policy to evaluate, so we
   * return TRUE and let the caller's "use deposit module" permission remain the
   * only gate (preserving prior behaviour rather than locking everyone out).
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node the write applies to (for "add" operations this is the parent
   *   collection the new child would be created under).
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account to check.
   */
  protected function accountHasNodeWriteAccess(NodeInterface $node, AccountInterface $account): bool {
    if (function_exists('flat_permissions_write_access_policy_only')) {
      return (bool) flat_permissions_write_access_policy_only($node->id(), $account);
    }
    return TRUE;
  }

  /**
   * Whether $account owns $entity, or may write anywhere (admins, superuser
   * and configured write-bypass roles always pass).
   *
   * Applies to any owned entity (flat_bundle, flat_report, nodes).
   */
  protected function accountOwnsEntity(EntityOwnerInterface $entity, AccountInterface $account): bool {
    if ($this->accountCanWriteAnywhere($account)) {
      return TRUE;
    }
    return (int) $entity->getOwnerId() === (int) $account->id();
  }

  /**
   * Whether $account has blanket write access to every node.
   *
   * Delegates to flat_permissions, which treats the superuser (user 1), any
   * admin role (is_admin: TRUE) and the configured
   * flat_permissions.settings:write_bypass_roles as write-everywhere. Falls
   * back to a local admin-only check if flat_permissions is unavailable.
   */
  protected function accountCanWriteAnywhere(AccountInterface $account): bool {
    if (\Drupal::hasService('flat_permissions.permissions_manager')) {
      return \Drupal::service('flat_permissions.permissions_manager')->accountHasWriteBypass($account);
    }
    return $this->accountIsAdmin($account);
  }

  /**
   * Local admin fallback (superuser or any is_admin role) used only when
   * flat_permissions is not available to evaluate write-bypass roles.
   */
  protected function accountIsAdmin(AccountInterface $account): bool {
    if ((int) $account->id() === 1) {
      return TRUE;
    }
    foreach (Role::loadMultiple($account->getRoles()) as $role) {
      if ($role->isAdmin()) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
