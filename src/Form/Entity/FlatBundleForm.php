<?php

namespace Drupal\flat_deposit\Form\Entity;

use Drupal\Core\Entity\ContentEntityForm;
use Drupal\Core\Form\FormStateInterface;
use Drupal\file\Entity\File;
use Drupal\flat_deposit\Helper\FlatBundleHelper;

/**
 * Add/edit form for FLAT bundle entities.
 *
 * Replaces the former node form alters in flat_deposit_form_node_form_alter()
 * and the flat_bundle_node_form_add_* handlers. Only the "create" behavior of
 * the old form is ported: the old edit/update branches were dead code (the
 * switch variable was unconditionally overridden to 'create').
 *
 * @todo Re-introduce dedicated edit/update behavior (locking title and
 *   collection on non-open bundles) once the update-bundle workflow is
 *   reinstated.
 */
class FlatBundleForm extends ContentEntityForm {

  /**
   * {@inheritdoc}
   */
  public function form(array $form, FormStateInterface $form_state) {
    $form = parent::form($form, $form_state);

    $form['#prefix'] = '<div class="flat_bundle_form_wrapper">';
    $form['#suffix'] = '</div>';

    $form['flat_policies']['#description'] = $this->t('Select which access policy should be applied to the files within this bundle. "Public" materials can be accessed by anyone without having to log in. "Authenticated Users" means any user with a valid account for the archive. "Academic Users" are users that log in with an academic account or whose academic status has been verified. "Private" means that the materials are only accessible to the depositor. Access policies can be refined later.');

    $form['flat_metadata_visibility']['#description'] = $this->t('Hidden bundles are not visible to anyone but the depositor and the archive managers. This is to be used only in rare cases in which the name or other metadata fields reveal too much information about work in progresss. Only materials with a private access policy can be hidden.');
    $form['flat_metadata_visibility']['#states'] = [
      'visible' => [
        ':input[name="flat_policies"]' => ['value' => 'private'],
      ],
    ];

    // Internal fields are never edited directly.
    foreach ([
      'flat_bundle_status',
      'flat_bundle_exception',
      'flat_external',
      'flat_type',
      'flat_fid',
      'flat_fid_super',
      'flat_original_path',
      'flat_parent_title',
      'flat_deleted_resources',
      'flat_encrypted_resources',
      'flat_location',
    ] as $field) {
      if (isset($form[$field])) {
        $form[$field]['#access'] = FALSE;
      }
    }

    // The CMDI file upload only applies when importing or using a template.
    $form['flat_cmdi_file']['#states'] = [
      'visible' => [
        [
          [':input[name="flat_cmdi_option"]' => ['value' => 'import']],
          'or',
          [':input[name="flat_cmdi_option"]' => ['value' => 'template']],
        ],
      ],
      'required' => [
        [
          [':input[name="flat_cmdi_option"]' => ['value' => 'import']],
          'or',
          [':input[name="flat_cmdi_option"]' => ['value' => 'template']],
        ],
      ],
    ];

    // Collection selection: when the bundle was created via the add-bundle
    // route below a collection, the parent is preset and locked. Otherwise
    // offer the user's own active collections.
    if (!$this->entity->get('flat_parent')->isEmpty()) {
      $form['flat_parent']['#disabled'] = TRUE;
    }
    else {
      $form['flat_parent']['widget']['#options'] = ['_none' => $this->t('- Select a collection -')] + $this->getUserCollectionOptions();
    }

    return $form;
  }

  /**
   * Returns islandora_object collections owned by the current user.
   *
   * Port of the former flat_deposit_get_user_active_collections() callback.
   *
   * @return string[]
   *   Node labels keyed by node ID.
   */
  protected function getUserCollectionOptions() {
    $options = [];
    $storage = $this->entityTypeManager->getStorage('node');
    $nids = $storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('type', 'islandora_object')
      ->condition('uid', $this->currentUser()->id())
      ->execute();
    foreach ($storage->loadMultiple($nids) as $node) {
      $options[$node->id()] = $node->label();
    }
    return $options;
  }

  /**
   * {@inheritdoc}
   *
   * Derives the denormalized collection title and the original path from the
   * submitted values; both fields have no visible widget.
   */
  public function buildEntity(array $form, FormStateInterface $form_state) {
    $entity = parent::buildEntity($form, $form_state);

    $parent = $entity->get('flat_parent')->entity;
    $entity->set('flat_parent_title', $parent ? $parent->label() : 'unassigned');

    if ($entity->get('flat_source')->value === 'external') {
      $user_name = str_replace('@', '_at_', $this->currentUser()->getAccountName());
      $collection = $entity->get('flat_parent_title')->value;
      $entity->set('flat_original_path', "external://$user_name/$collection/" . $entity->label());
    }

    return $entity;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    $entity = parent::validateForm($form, $form_state);

    $bundle_name = $entity->label();
    $collection = $entity->get('flat_parent_title')->value;
    $cmdi_option = $entity->get('flat_cmdi_option')->value;
    $is_update = $entity->get('flat_type')->value === 'update';
    $fid = $entity->get('flat_cmdi_file')->target_id;

    if (in_array($cmdi_option, ['import', 'template'], TRUE) && !$is_update) {
      if (!$fid) {
        $form_state->setErrorByName('flat_cmdi_file', $this->t('No file was specified or it has an incorrect file extension (should be .cmdi)'));
        return $entity;
      }

      $file = File::load($fid);
      \Drupal::moduleHandler()->loadInclude('flat_deposit', 'inc', 'Helpers/CMDI/class.CmdiHandler');
      $file_system = \Drupal::service('file_system');
      $cmdi = \CmdiHandler::simplexml_load_cmdi_file($file_system->realpath($file->getFileUri()));

      if (!$cmdi) {
        $form_state->setErrorByName('flat_cmdi_file', $this->t('Your uploaded CMDI file is not a valid XML file'));
        return $entity;
      }

      $validateMdSelfLink = $cmdi->validateMdSelfLink();
      if ($validateMdSelfLink !== TRUE) {
        $form_state->setErrorByName('flat_cmdi_file', $validateMdSelfLink);
        return $entity;
      }

      if ($cmdi->getCmdiProfileType() !== 'bundle') {
        $form_state->setErrorByName('flat_cmdi_file', $this->t('Your uploaded CMDI file has a profile that is not accepted as a Bundle profile. See the deposit manual for more information about accepted CMDI profiles.'));
        return $entity;
      }

      // Set the title of the uploaded CMDI file to the bundle title.
      $cmdi->setTitle($bundle_name);
      if (!$cmdi->asXML($file->getFileUri())) {
        $form_state->setErrorByName('flat_cmdi_file', $this->t('Unable to save CMDI file'));
        return $entity;
      }
    }

    // Bundle names must be unique within a collection: staging directories
    // are derived from them.
    $exclude_id = $entity->isNew() ? NULL : $entity->id();
    if (!FlatBundleHelper::checkUniquenessNaming($this->currentUser()->id(), $collection, $bundle_name, $exclude_id)) {
      $form_state->setErrorByName('title', $this->t('Bundle with same or very similar bundle name exists'));
    }

    return $entity;
  }

  /**
   * {@inheritdoc}
   */
  public function save(array $form, FormStateInterface $form_state) {
    $entity = $this->entity;
    $user = $this->currentUser();
    $user_name = str_replace('@', '_at_', $user->getAccountName());
    $collection = $entity->get('flat_parent_title')->value;
    $bundle_name = $entity->label();

    $meta_dir = "metadata://$user_name/$collection/$bundle_name";

    $source = $entity->get('flat_source')->value;
    if (in_array($source, ['local', 'cloud'], TRUE)) {
      // For local/cloud sources the flat_nextcloud/flat_workspaces presave
      // hooks set both flat_original_path and flat_location.
      $resource_dir = $entity->get('flat_original_path')->value;
    }
    else {
      // External source: the depositor drops files into a directory under the
      // configured external:// root. That directory is both the "live"
      // location (flat_location, read by the manage-resources form and frozen
      // at validation) and the return target on unfreeze (flat_original_path).
      $resource_dir = "external://$user_name/$collection/$bundle_name";
      $entity->set('flat_original_path', $resource_dir);
      $entity->set('flat_location', $resource_dir);
    }

    $file_system = \Drupal::service('file_system');
    foreach ([$resource_dir, $meta_dir] as $dir) {
      if ($dir && !file_exists($dir)) {
        $file_system->mkdir($dir, NULL, TRUE);
      }
    }

    // Rename the uploaded CMDI file to record.cmdi in the metadata dir.
    if ($fid = $entity->get('flat_cmdi_file')->target_id) {
      $file = File::load($fid);
      if ($file) {
        $file->setPermanent();
        $file->save();
        $moved = \Drupal::service('file.repository')->move($file, $meta_dir . '/record.cmdi');
        if (!$moved) {
          $this->messenger()->addError($this->t('Error during move of metadata file'));
        }
      }
    }

    $result = parent::save($form, $form_state);

    $this->messenger()->addStatus($this->t('Bundle %title has been saved.', ['%title' => $entity->label()]));
    $form_state->setRedirect('entity.flat_bundle.canonical', ['flat_bundle' => $entity->id()]);

    return $result;
  }

}
