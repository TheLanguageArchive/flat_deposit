<?php

namespace Drupal\flat_deposit\Form;

use Drupal\flat_deposit\Entity\FlatBundleInterface;

/**
 * Builds the bundle controls shown after an in-pane metadata save.
 */
final class BundleMetadataAjaxHelper {

  public static function buildBundlePane(FlatBundleInterface $bundle): array {
    $canonical_url = $bundle->toUrl('canonical')->toString();
    $actions_form = \Drupal::formBuilder()->getForm(BundleActionsBlockForm::class, $bundle);
    $resources_form = \Drupal::formBuilder()->getForm(BundleManageResourcesBlockForm::class, $bundle);
    $actions_form['#action'] = $canonical_url;
    $resources_form['#action'] = $canonical_url;

    return [
      '#type' => 'container',
      '#attributes' => [
        'id' => 'flat-browser-bundle-pane',
        'class' => ['flat-browser-bundle-pane'],
      ],
      'messages' => ['#type' => 'status_messages'],
      'resources' => $resources_form,
      'actions' => $actions_form,
    ];
  }

}
