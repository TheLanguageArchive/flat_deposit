<?php

namespace Drupal\flat_deposit\Access;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Entity\EntityAccessControlHandler;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * Access control handler shared by the flat_bundle, flat_collection and
 * flat_report entity types.
 *
 * Replaces the former hook_node_access() implementation: deposit staging
 * content and reports are visible and editable only to their owner and to
 * archive managers.
 */
class FlatDepositEntityAccessControlHandler extends EntityAccessControlHandler {

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(EntityInterface $entity, $operation, AccountInterface $account) {
    if ($account->hasPermission('admin deposit module') || $account->hasPermission('manage all flat deposit content')) {
      return AccessResult::allowed()->cachePerPermissions();
    }

    $is_owner = $account->id() && $account->id() == $entity->getOwnerId();

    if ($is_owner && $account->hasPermission('use deposit module')) {
      return AccessResult::allowed()
        ->cachePerPermissions()
        ->cachePerUser()
        ->addCacheableDependency($entity);
    }

    // Preserve the explicit deny of the former hook_node_access():
    // non-owners must never see another depositor's staging content.
    return AccessResult::forbidden()
      ->cachePerPermissions()
      ->cachePerUser()
      ->addCacheableDependency($entity);
  }

  /**
   * {@inheritdoc}
   */
  protected function checkCreateAccess(AccountInterface $account, array $context, $entity_bundle = NULL) {
    return AccessResult::allowedIfHasPermissions($account, [
      'create flat deposit content',
      'admin deposit module',
    ], 'OR');
  }

}
