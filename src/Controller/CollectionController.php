<?php

namespace Drupal\flat_deposit\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\node\Entity\Node;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Session\AccountInterface;
use Drupal\flat_deposit\Access\DepositWriteAccessTrait;


class CollectionController extends ControllerBase
{
    use DepositWriteAccessTrait;

    /**
     * Shared access check for collection deposit operations.
     *
     * Requires the node to be an islandora_object Collection, the account to
     * hold "use deposit module", AND the account to have write access to the
     * node per the flat_permissions write policy (with hierarchy fallback).
     */
    protected function checkCollectionWriteAccess(Node $node, AccountInterface $account)
    {
        $model = NULL;
        if ($node->bundle() === 'islandora_object'
            && !$node->get('field_model')->isEmpty()) {
            $model = $node->get('field_model')->referencedEntities()[0]->getName();
        }

        $allowed = $node->bundle() === 'islandora_object'
            && $model === 'Collection'
            && $account->hasPermission('use deposit module')
            && $this->accountHasNodeWriteAccess($node, $account);

        return AccessResult::allowedIf($allowed)
            ->addCacheContexts(['user'])
            // Depend on every node whose write policy or membership decides access.
            ->addCacheTags(\Drupal::service('flat_permissions.permissions_manager')->policyCacheTags((int) $node->id(), 'write'));
    }

    public function addCollection(Node $node)
    {
        $form = \Drupal::formBuilder()->getForm('Drupal\flat_deposit\Form\CollectionAddForm', $node);

        return $form;
    }

    public function updateCollection()
    {

        $form = \Drupal::formBuilder()->getForm('Drupal\flat_deposit\Form\CollectionUpdateForm');
        return $form;
    }

    public function addCollectionCheckAccess(Node $node, AccountInterface $account)
    {
        // For "add collection", $node is the parent collection the new child
        // would be created under; require write access to that parent.
        return $this->checkCollectionWriteAccess($node, $account);
    }

    public function updateCollectionCheckAccess(Node $node, AccountInterface $account)
    {
        return $this->checkCollectionWriteAccess($node, $account);
    }
}
