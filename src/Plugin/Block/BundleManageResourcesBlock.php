<?php

namespace Drupal\flat_deposit\Plugin\Block;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Block\BlockBase;
use Drupal\Core\Session\AccountInterface;
use Drupal\flat_deposit\Form\BundleManageResourcesBlockForm;

/**
 * Provides form that displays resources to be added to a bundle
 *
 * @Block(
 *   id = "bundle_manage_resources_block",
 *   admin_label = @Translation("Bundle Manage Files block"),
 *   category = @Translation("Forms")
 * )
 */
class BundleManageResourcesBlock extends BlockBase
{

    /**
     * {@inheritdoc}
     */
    public function build()
    {
        $bundle = \Drupal::routeMatch()->getParameter('flat_bundle');
        return \Drupal::formBuilder()->getForm(BundleManageResourcesBlockForm::class, $bundle);
    }

    /**
     * {@inheritdoc}
     */
    protected function blockAccess(AccountInterface $account)
    {
        // The parent-aware browser route renders this form inside its bundle
        // pane. Suppress the separately placed theme-region block there.
        if (\Drupal::routeMatch()->getRouteName() === 'flat_browser.bundle') {
            return AccessResult::forbidden()
                ->addCacheContexts(['route']);
        }

        return AccessResult::allowedIfHasPermission($account, 'use deposit module');
    }
}
