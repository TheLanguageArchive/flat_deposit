<?php

namespace Drupal\flat_deposit\Access;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Entity\EntityAccessControlHandler;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\flat_deposit\Entity\FlatBundleInterface;

/**
 * Access control handler shared by the flat_bundle and flat_report entity
 * types.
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
    $is_manager = $account->hasPermission('admin deposit module') || $account->hasPermission('manage all flat deposit content');
    $changes_bundle = $entity instanceof FlatBundleInterface && in_array($operation, ['update', 'delete'], TRUE);

    // DoorKeeper reads the frozen staging data while a job runs. Deleting or
    // editing the bundle then can leave a partial ingest without a job
    // record. Owners are locked out while the status or the job record says
    // a job is in flight. Managers are only locked out by an unsettled job
    // record, so they can still remove bundles with a stale legacy status.
    if ($changes_bundle) {
      $locked = $is_manager ? $entity->hasUnsettledJob() : $entity->isLockedForChanges();
      if ($locked) {
        return AccessResult::forbidden('The bundle is being validated or archived, or awaits review by the archive staff.')
          ->cachePerPermissions()
          ->cachePerUser()
          ->addCacheableDependency($entity)
          ->setCacheMaxAge(0);
      }
    }

    if ($is_manager) {
      $result = AccessResult::allowed()->cachePerPermissions();
    }
    elseif ($account->id() && $account->id() == $entity->getOwnerId() && $account->hasPermission('use deposit module')) {
      $result = AccessResult::allowed()
        ->cachePerPermissions()
        ->cachePerUser()
        ->addCacheableDependency($entity);
    }
    else {
      // Preserve the explicit deny of the former hook_node_access():
      // non-owners must never see another depositor's staging content.
      return AccessResult::forbidden()
        ->cachePerPermissions()
        ->cachePerUser()
        ->addCacheableDependency($entity);
    }

    // The job record is not a cacheable dependency: a job can start to block
    // changes without the entity being saved.
    return $changes_bundle ? $result->setCacheMaxAge(0) : $result;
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
