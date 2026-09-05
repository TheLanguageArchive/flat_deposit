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

    // Update-flavour staging bundles get an extra pane showing the archived
    // resources so the depositor can mark them for removal before submitting.
    // Additions/replacements are still handled by the standard resources form
    // (files dropped into flat_location).
    $pane = [
      '#type' => 'container',
      '#attributes' => [
        'id' => 'flat-browser-bundle-pane',
        'class' => ['flat-browser-bundle-pane'],
      ],
      'messages' => ['#type' => 'status_messages'],
      'resources' => $resources_form,
    ];
    if ($bundle->get('flat_type')->value === 'update') {
      $update_resources_form = \Drupal::formBuilder()->getForm(BundleUpdateResourcesForm::class, $bundle);
      $update_resources_form['#action'] = $canonical_url;
      $pane['update_resources'] = $update_resources_form;
    }
    $pane['actions'] = $actions_form;
    return $pane;
  }

}
