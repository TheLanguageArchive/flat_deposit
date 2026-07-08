<?php

namespace Drupal\flat_deposit\Form\Entity;

use Drupal\Core\Entity\ContentEntityForm;
use Drupal\Core\Form\FormStateInterface;
use Drupal\file\Entity\File;
use Drupal\flat_deposit\Form\BundleMetadataAjaxHelper;
use Drupal\flat_deposit\Helper\FlatBundleHelper;
use Symfony\Component\HttpFoundation\JsonResponse;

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

    $request = \Drupal::request();
    $embedded = (bool) $request->query->get('embedded')
      || (bool) $request->query->get('ajax_flat_browser')
      || $request->query->get('_wrapper_format') === 'drupal_ajax';

    $form['#prefix'] = '<div class="flat_bundle_form_wrapper">';
    $form['#suffix'] = '</div>';

    if ($embedded && !$this->entity->isNew()) {
      $form['#attributes']['class'][] = 'flat-deposit-pane-form';
      $form['#action'] = $this->entity->toUrl('edit-form', [
        'query' => ['embedded' => 1],
      ])->toString();
    }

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

    // External data is uploaded out-of-band below the user's directory in
    // the configured external:// root. Let the depositor select that existing
    // directory instead of silently creating a new empty directory on save.
    $external_options = $this->getExternalDirectoryOptions();
    $external_default = NULL;
    if (!$this->entity->get('flat_original_path')->isEmpty()
      && str_starts_with($this->entity->get('flat_original_path')->value, 'external://')) {
      $external_default = $this->entity->get('flat_original_path')->value;
    }
    $form['external_source_browser'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('External data directory'),
      '#description' => $this->t('Choose the folder containing the files for this bundle.'),
      '#weight' => 7,
      '#states' => [
        'visible' => [
          ':input[name="flat_source"]' => ['value' => 'external'],
        ],
      ],
    ];
    $form['external_source_browser']['external_source_path'] = [
      '#type' => 'select',
      '#title' => $this->t('Folder'),
      '#options' => $external_options,
      '#empty_option' => $external_options
        ? $this->t('- Select a directory -')
        : $this->t('- No directories available -'),
      '#default_value' => $external_default,
      '#parents' => ['external_source_path'],
      '#attributes' => [
        'class' => ['external-source-tree-source'],
      ],
      '#states' => [
        'required' => [
          ':input[name="flat_source"]' => ['value' => 'external'],
        ],
      ],
    ];
    $form['#attached']['library'][] = 'flat_deposit/external_source_tree';

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  protected function actions(array $form, FormStateInterface $form_state): array {
    $actions = parent::actions($form, $form_state);
    $request = \Drupal::request();
    $embedded = (bool) $request->query->get('embedded')
      || (bool) $request->query->get('ajax_flat_browser')
      || $request->query->get('_wrapper_format') === 'drupal_ajax';

    if ($embedded && !$this->entity->isNew() && isset($actions['submit'])) {
      $actions['submit']['#ajax'] = [
        'callback' => [$this, 'saveAjax'],
        'wrapper' => 'flat-browser-bundle-pane',
        'progress' => ['type' => 'throbber'],
      ];
    }

    return $actions;
  }

  /**
   * Returns external upload directories available to the current user.
   *
   * Directory values use the external:// stream-wrapper URI while labels are
   * relative to the user's upload root. Symlinks are not followed.
   *
   * @return string[]
   *   Directory labels keyed by external:// URI.
   */
  protected function getExternalDirectoryOptions() {
    $configured_root = $this->config('flat_deposit.settings')
      ->get('flat_deposit_general.external');
    $user_name = str_replace('@', '_at_', $this->currentUser()->getAccountName());
    $user_root = $configured_root ? rtrim($configured_root, '/') . '/' . $user_name : NULL;

    if (!$user_root || !is_dir($user_root) || !is_readable($user_root)) {
      return [];
    }

    $options = [];
    try {
      $iterator = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($user_root, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::SELF_FIRST
      );
      foreach ($iterator as $item) {
        if (!$item->isDir() || $item->isLink()) {
          continue;
        }

        $relative_path = substr($item->getPathname(), strlen($user_root) + 1);
        if ($relative_path !== '') {
          $uri = 'external://' . $user_name . '/' . str_replace(DIRECTORY_SEPARATOR, '/', $relative_path);
          $options[$uri] = str_replace(DIRECTORY_SEPARATOR, ' / ', $relative_path);
        }
      }
    }
    catch (\UnexpectedValueException $exception) {
      \Drupal::logger('flat_deposit')->warning('Unable to list external upload directories for %user: %message', [
        '%user' => $this->currentUser()->getAccountName(),
        '%message' => $exception->getMessage(),
      ]);
    }
    natcasesort($options);

    return $options;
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

    $external_path = $form_state->getValue('external_source_path');
    if ($external_path) {
      // A directory chosen in the external-source browser is authoritative.
      // This also protects against custom AJAX wrappers submitting a stale
      // flat_source widget value while correctly submitting the directory.
      $entity->set('flat_source', 'external');
      $entity->set('flat_original_path', $external_path);
      $entity->set('flat_location', $external_path);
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

    if ($entity->get('flat_source')->value === 'external') {
      $external_path = $entity->get('flat_original_path')->value;
      $external_options = $this->getExternalDirectoryOptions();
      if (!$external_path || !isset($external_options[$external_path])) {
        $form_state->setErrorByName('external_source_path', $this->t('Select a valid external data directory.'));
      }
    }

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
      // External source: use the existing upload directory selected in the
      // form. It is both the live location and the unfreeze return target.
      $resource_dir = $entity->get('flat_original_path')->value;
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
    $request = \Drupal::request();
    $is_drupal_ajax = $request->query->get('_wrapper_format') === 'drupal_ajax';
    $is_flat_browser_ajax = $request->query->get('ajax_flat_browser')
      || $request->headers->get('X-Requested-With') === 'XMLHttpRequest';
    if ($is_drupal_ajax) {
      // A pane-embedded entity form uses Drupal's own AJAX pipeline. Its
      // callback below supplies the replacement markup, so suppress the
      // normal entity-form redirect and do not replace the AjaxResponse with
      // flat_browser's fetch-oriented JSON format.
      $form_state->disableRedirect();
    }
    elseif ($is_flat_browser_ajax) {
      // Entity forms normally issue a 303 redirect after saving. Return the
      // bundle controls as flat_browser JSON instead, keeping the result in
      // the pane that contained the add form.
      $bundle_build = BundleMetadataAjaxHelper::buildBundlePane($entity);
      $results_html = (string) \Drupal::service('renderer')->renderRoot($bundle_build);
      $parent_id = $entity->get('flat_parent')->target_id;

      $form_state->setResponse(new JsonResponse([
        'results' => $results_html,
        'node_id' => $parent_id ?: 'root',
        'collection_title' => $entity->label(),
        'show_tabs' => FALSE,
        'table_html' => '',
        'viewers_html' => '',
        'meta_html' => '',
        'active_view' => 'list',
        'active_tab' => 'browse',
        'is_collection' => TRUE,
        'is_browser_active' => TRUE,
        'cb_view' => 'bundle',
        'canonical_url' => $entity->toUrl('canonical')->toString(),
        'action_buttons' => [],
        'actions_html' => '',
        'attachments' => $bundle_build['#attached'] ?? [],
        'assets' => ['js' => [], 'css' => []],
      ]));
    }
    else {
      $form_state->setRedirect('entity.flat_bundle.canonical', ['flat_bundle' => $entity->id()]);
    }

    return $result;
  }

  /**
   * Keeps an edited bundle in the current flat_browser pane.
   */
  public function saveAjax(array &$form, FormStateInterface $form_state): array {
    if ($form_state->hasAnyErrors()) {
      return [
        '#type' => 'container',
        '#attributes' => [
          'id' => 'flat-browser-bundle-pane',
          'class' => ['flat-browser-bundle-pane'],
        ],
        'entity_form' => $form,
      ];
    }

    return BundleMetadataAjaxHelper::buildBundlePane($this->entity);
  }

}
