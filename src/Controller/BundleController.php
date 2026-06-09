<?php

namespace Drupal\flat_deposit\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\node\Entity\NodeType;
use Drupal\Core\Access\AccessResult;
use Drupal\node\Entity\Node;
use Drupal\Core\Session\AccountInterface;
use Drupal\flat_deposit\Access\DepositWriteAccessTrait;

class BundleController extends ControllerBase
{
    use DepositWriteAccessTrait;

    /**
     * Access check for operations that create/modify an islandora_object
     * container (Collection or Compound Object).
     *
     * Requires the expected model, "use deposit module", AND write access to
     * the node per the flat_permissions write policy (with hierarchy fallback).
     */
    protected function checkContainerWriteAccess(Node $node, AccountInterface $account, string $required_model)
    {
        $model = NULL;
        if ($node->bundle() === 'islandora_object'
            && !$node->get('field_model')->isEmpty()) {
            $model = $node->get('field_model')->referencedEntities()[0]->getName();
        }

        $allowed = $node->bundle() === 'islandora_object'
            && $model === $required_model
            && $account->hasPermission('use deposit module')
            && $this->accountHasNodeWriteAccess($node, $account);

        return AccessResult::allowedIf($allowed)
            ->addCacheContexts(['user'])
            ->addCacheTags(['node:' . $node->id(), 'flat_permissions_policy:' . $node->id()]);
    }

    /**
     * Access check for metadata operations on a flat_bundle staging node.
     *
     * flat_bundle nodes are owned by the depositor who created them, so they
     * are gated by ownership (administrators always pass) plus "use deposit
     * module" — never by the generic deposit permission alone.
     */
    protected function checkBundleStagingAccess(Node $node, AccountInterface $account)
    {
        $allowed = $node->bundle() === 'flat_bundle'
            && $account->hasPermission('use deposit module')
            && $this->accountOwnsNode($node, $account);

        return AccessResult::allowedIf($allowed)
            ->addCacheContexts(['user'])
            ->addCacheTags(['node:' . $node->id()]);
    }

    public function addBundle()
    {

        /*         $user = \Drupal::currentUser();
        $userId = $user->id();
        $userName = $user->getAccountName();
        $pid = null;

        // Query all flat_collection nodes that are owned by the user and have no empty fedora_fid (flat_fid) value.
        // Resulting nodes will be added as options with the node's nid as option-key and node's title as option-labels.
        module_load_include('inc', 'flat_deposit', 'inc/class.FlatCollection');
        $user_collection_nodes = \FlatCollection::getUserCollectionNodes($userId, $pid);

        //dd($user_collection_nodes);

        if (!empty($user_collection_nodes['node']) and count($user_collection_nodes['node']) == 1) {
            foreach ($user_collection_nodes['node'] as $node) {
                $parent_nid = $node->nid;

                $parent_node = \Drupal::entityTypeManager()->getStorage('node')->load($parent_nid);
                $parent_title = $parent_node->title;
                $custom = ['parent_nid' => $parent_nid, 'parent_title' => $parent_title];
            }

        } else {

            $custom = null;
            \Drupal::messenger()->addMessage(t('No active parent collections available.'), 'warning');

        } */

        \Drupal::moduleHandler()->loadInclude('node', 'inc', 'node.pages');

        $node_type = 'flat_bundle';
        $node = \Drupal::entityTypeManager()
            ->getStorage('node')
            ->create([
                'type' => $node_type,
            ]);


        $form = \Drupal::service('entity.form_builder')
            ->getForm($node);

        return $form;
    }

    public function enterMetadata()
    {
        \Drupal::moduleHandler()->loadInclude('node', 'inc', 'node.pages');

        $form = \Drupal::formBuilder()->getForm('Drupal\flat_deposit\Form\BundleEnterCmdiForm');

        return $form;
    }

    public function editMetadata()
    {
        \Drupal::moduleHandler()->loadInclude('node', 'inc', 'node.pages');

        $form = \Drupal::formBuilder()->getForm('Drupal\flat_deposit\Form\BundleEditCmdiForm');

        return $form;
    }

    public function addBundleCheckAccess(Node $node, AccountInterface $account)
    {
        // $node is the parent Collection the bundle would be created under;
        // require write access to that collection.
        return $this->checkContainerWriteAccess($node, $account, 'Collection');
    }

    public function updateBundle()
    {
    }

    public function updateBundleCheckAccess(Node $node, AccountInterface $account)
    {
        return $this->checkContainerWriteAccess($node, $account, 'Compound Object');
    }

    public function updateMetadata()
    {
    }

    public function enterMetadataCheckAccess(Node $node, AccountInterface $account)
    {
        return $this->checkBundleStagingAccess($node, $account);
    }

    public function editMetadataCheckAccess(Node $node, AccountInterface $account)
    {
        return $this->checkBundleStagingAccess($node, $account);
    }

    public function updateMetadataCheckAccess(Node $node, AccountInterface $account)
    {
        return $this->checkContainerWriteAccess($node, $account, 'Compound Object');
    }
}
