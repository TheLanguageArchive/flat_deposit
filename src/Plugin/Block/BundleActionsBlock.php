<?php

namespace Drupal\flat_deposit\Plugin\Block;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Block\BlockBase;
use Drupal\Core\Session\AccountInterface;
use Drupal\flat_deposit\Entity\FlatBundleInterface;
use Drupal\flat_deposit\Form\BundleActionsBlockForm;
use Drupal\flat_deposit\Form\BundleUpdateResourcesForm;

/**
 * Provides Action buttons for FLAT Deposit Bundles
 *
 * @Block(
 *   id = "bundle_actions_block",
 *   admin_label = @Translation("Bundle Actions block"),
 *   category = @Translation("Forms")
 * )
 */
class BundleActionsBlock extends BlockBase
{

    /**
     * {@inheritdoc}
     */
    public function build()
    {
        $bundle = \Drupal::routeMatch()->getParameter('flat_bundle');
        $build = [];

        if ($bundle instanceof FlatBundleInterface && $bundle->get('flat_type')->value === 'update') {
            $build['update_resources'] = \Drupal::formBuilder()->getForm(BundleUpdateResourcesForm::class, $bundle);
        }

        $build['actions'] = \Drupal::formBuilder()->getForm(BundleActionsBlockForm::class, $bundle);

        return $build;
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
