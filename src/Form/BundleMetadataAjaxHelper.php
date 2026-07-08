<?php

namespace Drupal\flat_deposit\Form;

use Drupal\flat_deposit\Entity\FlatBundleInterface;

/**
 * Builds the bundle controls shown after an in-pane metadata save.
 */
final class BundleMetadataAjaxHelper {

  public static function buildBundlePane(FlatBundleInterface $bundle, ?array $actions_form = NULL): array {
    // Metadata forms retain the bundle entity that was passed into their
    // original form build. After an AJAX save that object can still contain
    // the pre-save empty flat_cmdi_file field, causing the rebuilt action form
    // to miss the newly available Validate next step. Always make workflow
    // decisions from the freshly persisted staging entity.
    $storage = \Drupal::entityTypeManager()->getStorage('flat_bundle');
    $storage->resetCache([$bundle->id()]);
    $bundle = $storage->load($bundle->id()) ?? $bundle;

    $canonical_url = $bundle->toUrl('canonical')->toString();
    $actions_form ??= \Drupal::formBuilder()->getForm(BundleActionsBlockForm::class, $bundle);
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
