<?php

namespace Drupal\flat_deposit\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Access\AccessResult;
use Drupal\node\Entity\Node;
use Drupal\Core\Session\AccountInterface;
use Drupal\flat_deposit\Access\DepositWriteAccessTrait;
use Drupal\flat_deposit\Entity\FlatBundleInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;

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
     * Access check for metadata operations on a flat_bundle staging entity.
     *
     * flat_bundle entities are owned by the depositor who created them, so
     * they are gated by ownership (administrators always pass) plus "use
     * deposit module" — never by the generic deposit permission alone.
     */
    protected function checkBundleStagingAccess(FlatBundleInterface $flat_bundle, AccountInterface $account)
    {
        $allowed = $account->hasPermission('use deposit module')
            && $this->accountOwnsEntity($flat_bundle, $account);

        return AccessResult::allowedIf($allowed)
            ->addCacheContexts(['user'])
            ->addCacheTags(['flat_bundle:' . $flat_bundle->id()]);
    }

    /**
     * Page callback: bundle creation form below a collection.
     *
     * The route parameter {node} is the parent islandora_object collection;
     * it is preset (and locked) on the new staging entity.
     */
    public function addBundle(Node $node)
    {
        $bundle = $this->entityTypeManager()
            ->getStorage('flat_bundle')
            ->create([
                'flat_parent' => $node->id(),
                'flat_parent_title' => $node->getTitle(),
            ]);

        return $this->entityFormBuilder()->getForm($bundle, 'add');
    }

    /**
     * Redirects the legacy canonical URI to the parent-aware browser URI.
     */
    public function canonical(FlatBundleInterface $flat_bundle)
    {
        if (\Drupal::moduleHandler()->moduleExists('flat_browser')
            && !$flat_bundle->get('flat_parent')->isEmpty()) {
            return new RedirectResponse($flat_bundle->toUrl('canonical')->toString(), 302);
        }

        return $this->entityTypeManager()
            ->getViewBuilder('flat_bundle')
            ->view($flat_bundle);
    }

    public function enterMetadata()
    {
        return $this->formBuilder()->getForm('Drupal\flat_deposit\Form\BundleEnterCmdiForm');
    }

    public function editMetadata()
    {
        return $this->formBuilder()->getForm('Drupal\flat_deposit\Form\BundleEditCmdiForm');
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

    public function enterMetadataCheckAccess(FlatBundleInterface $flat_bundle, AccountInterface $account)
    {
        return $this->checkBundleStagingAccess($flat_bundle, $account);
    }

    public function editMetadataCheckAccess(FlatBundleInterface $flat_bundle, AccountInterface $account)
    {
        return $this->checkBundleStagingAccess($flat_bundle, $account);
    }

    public function updateMetadataCheckAccess(Node $node, AccountInterface $account)
    {
        return $this->checkContainerWriteAccess($node, $account, 'Compound Object');
    }
}
