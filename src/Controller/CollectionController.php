<?php

namespace Drupal\flat_deposit\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Session\AccountInterface;
use Symfony\Component\HttpFoundation\Response;
use Drupal\search_api\Entity\Index;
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
            ->addCacheTags(['node:' . $node->id(), 'flat_permissions_policy:' . $node->id()]);
    }

    public function addCollection()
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

        /*         $node_type = 'flat_collection';
        $node = \Drupal::entityTypeManager()
            ->getStorage('node')
            ->create([
                'type' => $node_type,
            ]);


        $form = \Drupal::service('entity.form_builder')
            ->getForm($node); */

        $form = \Drupal::formBuilder()->getForm('Drupal\flat_deposit\Form\CollectionAddForm');

        return $form;
    }

    public function updateCollection()
    {

        $form = \Drupal::formBuilder()->getForm('Drupal\flat_deposit\Form\CollectionUpdateForm');
        return $form;
    }

    public function getFedoraId()
    {
        $mapper = \Drupal::service('islandora.entity_mapper');
        $path = $mapper->getFedoraPath($entity->uuid());

        return $path;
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

    public function activateCollection()
    {

        // Get the current node from the route.
        $node = \Drupal::routeMatch()->getParameter('node');

        if ($node instanceof Node) {
            // Get the field values.
            $parents = $this->getFedoraId();

            /*             return new Response(
                var_dump($parents),
                Response::HTTP_OK
            ); */
        }
    }

    public function activateCollectionCheckAccess(Node $node, AccountInterface $account)
    {
        return $this->checkCollectionWriteAccess($node, $account);
    }
}
