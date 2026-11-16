<?php

namespace Drupal\flat_deposit\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Access\AccessResult;
use Drupal\node\Entity\Node;
use Drupal\Core\Session\AccountInterface;
use Drupal\flat_deposit\Access\DepositWriteAccessTrait;
use Drupal\flat_deposit\Entity\FlatBundle;
use Drupal\flat_deposit\Entity\FlatBundleInterface;
use Drupal\flat_deposit\Helper\FlatBundleHelper;
use Drupal\flat_deposit\Helper\FlatUtils;
use Drupal\flat_deposit\Helper\StagingPath;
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
            // Depend on every node whose write policy or membership decides access.
            ->addCacheTags(\Drupal::service('flat_permissions.permissions_manager')->policyCacheTags((int) $node->id(), 'write'));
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

    /**
     * Builds the bundle-actions form on its stable AJAX endpoint.
     */
    public function bundleActions(FlatBundleInterface $flat_bundle)
    {
        return $this->formBuilder()->getForm(
            'Drupal\flat_deposit\Form\BundleActionsBlockForm',
            $flat_bundle
        );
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

    /**
     * Page callback: opens the bundle-properties form pre-populated with the
     * archived bundle's context so the depositor can pick a data directory
     * containing replacement/new files and then land on the staging page.
     *
     * Standalone route for browsers that don't have the flat_browser pane
     * loader; flat_browser.update_bundle handles the AJAX-embedded variant.
     */
    public function updateBundle(Node $node)
    {
        $bundle = self::prepareUpdateStagingEntity($node);
        if ($bundle instanceof RedirectResponse) {
            return $bundle;
        }
        return $this->entityFormBuilder()->getForm($bundle, 'add');
    }

    /**
     * Builds an unsaved update-flavour flat_bundle from an archived node.
     *
     * Pre-populates flat_type='update', flat_fid and the parent on a fresh
     * staging entity. flat_location / flat_source are intentionally left
     * empty so the standard entity form's directory picker prompts for them.
     *
     * Opening the update form (a GET, which may also be a prefetch or a
     * cross-site embed) has no side effects: the archived CMDI is only read
     * here to check it is available. No file or directory is written and no
     * file entity is created; FlatBundleForm fetches the CMDI again when the
     * form is submitted and stores it as the bundle's record.cmdi (see
     * FlatBundleForm::fetchArchivedCmdi() and ::createArchivedCmdiFile()).
     *
     * Shared by BundleController::updateBundle (standalone route) and
     * flat_browser's cb_view=update_bundle pane render.
     *
     * @return \Drupal\flat_deposit\Entity\FlatBundleInterface|\Symfony\Component\HttpFoundation\RedirectResponse
     *   The unsaved entity, or a RedirectResponse back to the archived node
     *   when preparation failed (a status message is set on the messenger).
     */
    public static function prepareUpdateStagingEntity(Node $node)
    {
        $user = \Drupal::currentUser();
        $messenger = \Drupal::messenger();

        if (!$node->hasField('field_fid') || $node->get('field_fid')->isEmpty()) {
            $messenger->addError(t('This bundle has no Fedora identifier; cannot start an update.'));
            return new RedirectResponse(FlatUtils::repositoryUrl($node)->toString());
        }
        $archivedFid = (string) $node->get('field_fid')->value;

        $parentNid = FlatUtils::getParentNid($node->id());
        $parentTitle = 'unassigned';
        if ($parentNid) {
            $parentNode = \Drupal::entityTypeManager()->getStorage('node')->load($parentNid);
            if ($parentNode) {
                $parentTitle = $parentNode->getTitle();
            }
        }

        // Read-only preflight: do not offer a form that could never be saved.
        $cmdiXml = FlatUtils::getCmdiFile($node->id());
        if (!is_string($cmdiXml) || $cmdiXml === '') {
            $messenger->addError(t('Unable to fetch the archived bundle metadata from the archive; cannot start an update.'));
            return new RedirectResponse(FlatUtils::repositoryUrl($node)->toString());
        }

        try {
            // Only validates the account name; the directory is created on submit.
            StagingPath::userMetadataArea($user, '.bundle');
        }
        catch (\Drupal\flat_deposit\Helper\UnsafeStagingPathException $exception) {
            $messenger->addError(t('Your account name cannot be used for a staging directory; cannot start an update.'));
            return new RedirectResponse(FlatUtils::repositoryUrl($node)->toString());
        }

        return \Drupal::entityTypeManager()->getStorage('flat_bundle')->create([
            'title' => $node->getTitle(),
            'uid' => $user->id(),
            'flat_type' => 'update',
            'flat_fid' => $archivedFid,
            'flat_parent' => $parentNid ?: NULL,
            'flat_parent_title' => $parentTitle,
            'flat_cmdi_option' => 'import',
            'flat_bundle_status' => FlatBundle::STATUS_OPEN,
        ]);
    }

    public function updateBundleCheckAccess(Node $node, AccountInterface $account)
    {
        $access = $this->checkContainerWriteAccess($node, $account, 'Compound Object');
        if (!$access->isAllowed()) {
            return $access;
        }

        $fid = $node->hasField('field_fid') ? (string) $node->get('field_fid')->value : '';
        if (FlatBundleHelper::hasActiveUpdateForFid($fid)) {
            return AccessResult::forbidden()
                ->addCacheContexts(['user'])
                ->addCacheTags(['node:' . $node->id()])
                ->setCacheMaxAge(0);
        }

        return $access->setCacheMaxAge(0);
    }

    public function updateMetadata()
    {
        return \Drupal::formBuilder()->getForm('Drupal\flat_deposit\Form\BundleUpdateCmdiForm');
    }

    public function enterMetadataCheckAccess(FlatBundleInterface $flat_bundle, AccountInterface $account)
    {
        return $this->checkBundleStagingAccess($flat_bundle, $account);
    }

    public function editMetadataCheckAccess(FlatBundleInterface $flat_bundle, AccountInterface $account)
    {
        if ($flat_bundle->get('flat_type')->value === 'update') {
            return AccessResult::forbidden()
                ->addCacheTags(['flat_bundle:' . $flat_bundle->id()]);
        }

        return $this->checkBundleStagingAccess($flat_bundle, $account);
    }

    public function updateMetadataCheckAccess(Node $node, AccountInterface $account)
    {
        return $this->checkContainerWriteAccess($node, $account, 'Compound Object');
    }
}
