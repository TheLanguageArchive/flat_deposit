<?php

namespace Drupal\flat_deposit\Form\Entity;

use Drupal\Core\Entity\ContentEntityForm;
use Drupal\Core\Form\FormBuilderInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\file\Entity\File;
use Drupal\flat_deposit\Entity\FlatBundleInterface;
use Drupal\flat_deposit\Form\BundleMetadataAjaxHelper;
use Drupal\flat_deposit\Helper\BundleDirectoryValidator;
use Drupal\flat_deposit\Helper\FlatBundleHelper;
use Drupal\flat_deposit\Helper\FlatUtils;
use Drupal\flat_deposit\Helper\StagingPath;
use Drupal\flat_deposit\Helper\UnsafeStagingPathException;
use Drupal\flat_nextcloud\Nextcloud;
use Drupal\flat_workspaces\Workspaces;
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
   * Form-state key holding the archived CMDI fetched while validating.
   */
  const ARCHIVED_CMDI = 'flat_deposit_archived_cmdi';

  /**
   * {@inheritdoc}
   */
  public function form(array $form, FormStateInterface $form_state) {
    $is_update_bundle = $this->entity->get('flat_type')->value === 'update';
    // The parent is set by the collection's Add Bundle action. Never build
    // its options_select widget, which can load every collection into memory.
    $this->getFormDisplay($form_state)->removeComponent('flat_parent');
    $form = parent::form($form, $form_state);

    $request = \Drupal::request();
    $embedded = (bool) $request->query->get('embedded')
      || (bool) $request->query->get('ajax_collection_browser')
      || $request->isXmlHttpRequest()
      || $request->query->get('_wrapper_format') === 'drupal_ajax';

    $form['#prefix'] = '<div class="flat_bundle_form_wrapper">';
    $form['#suffix'] = '</div>';
    // Both the new-bundle and embedded edit forms use this class. The compact
    // metadata-and-access card is deliberately styled from the form root so
    // it has exactly the same layout in either context.
    $form['#attributes']['class'][] = 'flat-bundle-form';

    // flat_browser posts this form through its own fetch-based AJAX layer.
    // Core puts validation errors in the messenger. Render its standard
    // status-messages element in the returned AJAX form fragment.
    if ($embedded) {
      $form['flat_deposit_form_messages'] = [
        '#type' => 'status_messages',
        '#weight' => -300,
      ];
    }

    if ($embedded && !$this->entity->isNew()) {
      $form['#attributes']['class'][] = 'flat-deposit-pane-form';
      $form['#action'] = $this->entity->toUrl('edit-form', [
        'query' => ['embedded' => 1],
      ])->toString();
    }

    $form['flat_policies']['#description'] = $this->t('"Inherit from collection" leaves this bundle without a direct policy, so it follows its collection. "Public" materials can be accessed by anyone without having to log in. "Authenticated Users" means any user with a valid account for the archive. "Academic Users" are users that log in with an academic account or whose academic status has been verified. "Private" means that the materials are only accessible to the depositor. Access policies can be refined later.');

    $form['flat_metadata_visibility']['#description'] = $this->t('Hidden bundles are not visible to anyone but the depositor and the archive managers. This is to be used only in rare cases in which the name or other metadata fields reveal too much information about work in progresss. Only materials with a private access policy can be hidden.');
    $form['flat_metadata_visibility']['#states'] = [
      'visible' => [
        ':input[name="flat_policies"]' => ['value' => 'private'],
      ],
    ];

    // Keep the primary fields in a predictable order. Avoid cross-field
    // #prefix/#suffix wrappers here: base-field rendering can reorder widgets
    // around hidden form tokens, and unmatched wrappers can close the <form>
    // before later controls are rendered.
    $form['title']['#weight'] = 1;

    $form['flat_cmdi_option']['#weight'] = 10;
    $form['flat_policies']['#weight'] = 11;
    $form['flat_cmdi_file']['#weight'] = 12;
    $form['flat_metadata_visibility']['#weight'] = 13;

    // The mockup presents metadata handling as a choice between three cards.
    // Keep the existing values and element name, but render the widget as
    // radios so CSS can expose the choices without custom JavaScript.
    if (isset($form['flat_cmdi_option']['widget'])) {
      $form['flat_cmdi_option']['widget']['#type'] = 'radios';
      // The field widget normally adds an empty choice and its own heading.
      // The compact card has a separate label and defaults to online metadata.
      unset($form['flat_cmdi_option']['widget']['#empty_option'], $form['flat_cmdi_option']['widget']['#empty_value']);
      $form['flat_cmdi_option']['widget']['#options'] = [
        'new' => $this->t('Create online'),
        'import' => $this->t('Import CMDI'),
        'template' => $this->t('Use template'),
      ];
      $form['flat_cmdi_option']['widget']['#after_build'][] = [$this, 'addMetadataOptionDescriptions'];
      $form['flat_cmdi_option']['widget']['#title_display'] = 'invisible';
      // Converting the entity widget to radios bypasses the select widget's
      // normal default-value handling. Preserve the choice already stored on
      // an edit form, and default genuinely new bundles to online metadata.
      $cmdi_option = (string) $this->entity->get('flat_cmdi_option')->value;
      $form['flat_cmdi_option']['widget']['#default_value'] = in_array($cmdi_option, ['new', 'import', 'template'], TRUE)
        ? $cmdi_option
        : 'new';
    }

    // Do not show the empty choices Drupal adds to optional list fields.
    foreach (['flat_policies' => 'inherited', 'flat_metadata_visibility' => 'show'] as $field => $default) {
      if (!isset($form[$field]['widget'])) {
        continue;
      }
      unset($form[$field]['widget']['#empty_option'], $form[$field]['widget']['#empty_value']);
      if (!$is_update_bundle && $this->entity->isNew() && $this->entity->get($field)->isEmpty()) {
        $form[$field]['widget']['#default_value'] = $default;
      }
    }
    // New bundles need an initial policy. File-only updates preserve the ACL
    // already stored in Fedora, so their hidden policy widget must not take
    // part in validation.
    if (!$is_update_bundle) {
      $form['flat_policies']['#required'] = TRUE;
      $form['flat_policies']['widget']['#required'] = TRUE;
    }

    // Internal fields are never edited directly.
    foreach ([
      'flat_bundle_status',
      'flat_validated_sip_id',
      'flat_validation_fingerprint',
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
      // Legacy per-source path fields — retained as base fields for old
      // bundles but never shown; the modernized form writes flat_original_path
      // directly.
      'flat_ws_path',
      'flat_nc_path',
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

    if ($is_update_bundle) {
      // An update is a resource replacement operation. The archived bundle's
      // name, parent, access policy, metadata visibility, and CMDI must remain
      // unchanged; users can select new resources or proceed with deletions.
      foreach (['title', 'flat_cmdi_option', 'flat_cmdi_file', 'flat_policies', 'flat_metadata_visibility'] as $field) {
        if (isset($form[$field])) {
          $form[$field]['#access'] = FALSE;
        }
      }
      $form['flat_cmdi_file']['#disabled'] = TRUE;
      $form['flat_cmdi_file']['#description'] = $this->t('The CMDI file is retained while updating an existing bundle.');
    }

    // The flat_source field is no longer chosen manually — it is derived from
    // the scheme of the directory the user picks below. Keep it as a hidden
    // base field so legacy branches on it (see FlatBundleHelper) still work.
    if (isset($form['flat_source'])) {
      $form['flat_source']['#access'] = FALSE;
    }

    // List eligible sources without enumerating their directory trees.
    $providers = $this->getAvailableDirectoryProviders();
    $default_uri = $this->entity->get('flat_original_path')->isEmpty()
      ? NULL
      : $this->entity->get('flat_original_path')->value;
    $default_source = $default_uri ? self::sourceForUri($default_uri) : NULL;

    $form['bundle_source_browser'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Data folder'),
      '#description' => $is_update_bundle
        ? $this->t('Choose the folder containing the files to be added, or select "only delete files" to continue without a folder.')
        : $this->t('Choose the folder containing the files for this bundle.'),
      '#weight' => 7,
      '#tree' => FALSE,
    ];

    // A deletion-only submit ignores the source widgets, including stale
    // selections that may no longer be valid options on a rebuilt form.
    $delete_only = $is_update_bundle && isset($form_state->getUserInput()['only_delete_files']);
    $form['bundle_source_browser']['#access'] = !$delete_only;

    if (!$providers) {
      // No source module contributed anything the user can pick.
      $form['bundle_source_browser']['empty'] = [
        '#markup' => '<p>' . $this->t('No data directories are available. Ask an administrator to enable a workspace or upload area.') . '</p>',
      ];
      return $form;
    }

    // Persist the resolved source id in a hidden field so validateForm can
    // read whichever picker the user actually used.
    $form['bundle_source_browser']['flat_deposit_source_id'] = [
      '#type' => count($providers) > 1 ? 'radios' : 'hidden',
      '#title' => $this->t('Source'),
      '#options' => array_column($providers, 'label', 'id'),
      '#default_value' => $default_source && isset($providers[$default_source])
        ? $default_source
        : (string) array_key_first($providers),
      // Directory requirements are checked server-side for the Continue
      // action; the deletion-only button does not require a source.
      '#required' => !$is_update_bundle && count($providers) > 1,
      '#parents' => ['flat_deposit_source_id'],
      '#attributes' => ['class' => ['flat-deposit-source-options']],
    ];

    foreach ($providers as $id => $provider) {
      $picker_default = ($id === $default_source) ? $default_uri : NULL;
      $submitted = $form_state->getUserInput()['flat_deposit_picker'][$id] ?? NULL;
      $selected = is_string($submitted) ? $submitted : $picker_default;
      $picker_options = [];
      if ($selected && self::isValidDirectorySelection($this->currentUser(), $id, $selected)) {
        // Drupal's select validation must know the asynchronously chosen URI.
        $picker_options[$selected] = $selected;
      }
      $picker_titles = [
        'cloud' => $this->t('Nextcloud folder'),
        'local' => $this->t('Workspace folder'),
        'external' => $this->t('External upload folder'),
      ];
      $picker = [
        '#type' => 'select',
        '#title' => $picker_titles[$id] ?? $this->t('Folder in @source', ['@source' => $provider['label']]),
        '#options' => $picker_options,
        '#empty_option' => $this->t('- Select a directory -'),
        '#default_value' => $selected,
        '#parents' => ['flat_deposit_picker', $id],
      ];
      $picker['#attributes']['data-directory-source'] = $id;
      $picker['#attributes']['data-directory-url'] = \Drupal\Core\Url::fromRoute('flat_deposit.directory_options', ['source' => $id])->toString();
      if (count($providers) > 1) {
        // Only the picker for the chosen source is shown. Keep native
        // "required" off the select because the tree UI visually hides it;
        // validateForm() reports the directory requirement server-side.
        $picker['#states'] = [
          'visible' => [':input[name="flat_deposit_source_id"]' => ['value' => $id]],
        ];
      }
      $picker['#attributes']['class'][] = 'external-source-tree-source';
      $form['bundle_source_browser']['picker_' . $id] = $picker;
    }

    if (!$is_update_bundle) {
      // Keep the CMDI choice and access controls together. This is a visual
      // grouping only: the field widgets retain their original element names
      // and validation behaviour, including the visibility state that depends
      // on a private access policy. File-only updates retain the archived
      // metadata and policy, so they do not render this card at all.
      $form['metadata_access'] = [
        '#type' => 'fieldset',
        '#title' => $this->t('Metadata & access'),
        '#attributes' => [
          'class' => ['card', 'flat-deposit-metadata-access'],
        ],
        '#weight' => 6,
      ];
      $form['metadata_access']['metadata'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['flat-deposit-metadata-options']],
      ];
      $form['metadata_access']['metadata']['label'] = [
        '#markup' => '<div class="flat-deposit-field-label">' . $this->t('Metadata option') . '</div>',
        '#weight' => -10,
      ];
      foreach (['flat_cmdi_option', 'flat_cmdi_file'] as $field) {
        if (isset($form[$field])) {
          $form['metadata_access']['metadata'][$field] = $form[$field];
          unset($form[$field]);
        }
      }
      $form['metadata_access']['access'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['flat-deposit-access-grid']],
      ];
      foreach (['flat_policies', 'flat_metadata_visibility'] as $field) {
        if (isset($form[$field])) {
          $form['metadata_access']['access'][$field] = $form[$field];
          unset($form[$field]);
        }
      }
    }

    $form['#attached']['library'][] = 'flat_deposit/external_source_tree';
    $form['#attached']['library'][] = 'flat_deposit/buttons';
    if ($embedded) {
      $form['#attached']['library'][] = 'flat_deposit/bundle_form_messages';
    }

    return $form;
  }

  /**
   * Adds accessible explanatory text to each CMDI handling option.
   */
  public function addMetadataOptionDescriptions(array $element, FormStateInterface $form_state): array {
    $descriptions = [
      'new' => $this->t('Enter metadata in an online form.'),
      'import' => $this->t('Upload a CMDI file that already contains links to the files in the selected data folder.'),
      'template' => $this->t('Upload a CMDI file; any links to files will be stripped and added again for the files in the selected data folder.'),
    ];

    foreach ($descriptions as $option => $description) {
      if (isset($element[$option])) {
        $element[$option]['#description'] = $description;
      }
    }

    return $element;
  }

  /**
   * {@inheritdoc}
   */
  protected function actions(array $form, FormStateInterface $form_state): array {
    $actions = parent::actions($form, $form_state);
    if (isset($actions['submit'])) {
      if ($this->entity->get('flat_type')->value === 'update') {
        $actions['submit']['#value'] = $this->t('Continue');
      }
      else {
        $actions['submit']['#value'] = $this->entity->isNew()
          ? $this->t('Create bundle')
          : $this->t('Save bundle');
      }
      $actions['submit']['#attributes']['class'][] = 'flat-deposit-create-bundle-button';
    }
    if (isset($actions['delete'])) {
      $actions['delete']['#title'] = $this->t('Delete bundle');
      $actions['delete']['#attributes']['class'][] = 'flat-deposit-delete-link';
      $actions['delete']['#attributes']['class'][] = 'flat-deposit-button--danger';
    }
    $request = \Drupal::request();
    $embedded = (bool) $request->query->get('embedded')
      || (bool) $request->query->get('ajax_collection_browser')
      || $request->isXmlHttpRequest()
      || $request->query->get('_wrapper_format') === 'drupal_ajax';

    if ($embedded && !$this->entity->isNew() && isset($actions['submit'])) {
      $actions['submit']['#ajax'] = [
        'callback' => [$this, 'saveAjax'],
        'wrapper' => 'flat-browser-bundle-pane',
        'progress' => ['type' => 'throbber'],
        // This form is opened by the bundle-actions AJAX callback. Without an
        // explicit URL, Drupal posts Save back to that actions route, which
        // returns a page rather than processing this entity form's callback.
        'url' => $this->entity->toUrl('edit-form'),
        'options' => [
          'query' => [
            FormBuilderInterface::AJAX_FORM_REQUEST => TRUE,
            'embedded' => 1,
          ],
        ],
      ];
    }

    if ($this->entity->get('flat_type')->value === 'update' && isset($actions['submit'])) {
      // Reuse the normal entity validation/save and AJAX handlers.
      $actions['only_delete_files'] = $actions['submit'];
      $actions['only_delete_files']['#name'] = 'only_delete_files';
      $actions['only_delete_files']['#value'] = $this->t('only delete files');
      $actions['only_delete_files']['#flat_delete_only'] = TRUE;
      $actions['only_delete_files']['#weight'] = ($actions['submit']['#weight'] ?? 0) + 1;
    }

    // New bundle forms render in the browser pane on initial page load and on
    // AJAX validation rebuilds. Keep the same actions-panel wrapper in both
    // cases so the Save button does not jump between layouts.
    if (!$embedded || $this->entity->isNew()) {
      // Return to the node from which the form was opened. The bundle's
      // parent may be an ancestor collection, which is not necessarily the
      // current browser context (for example, /node/72/add-bundle).
      $route_node = \Drupal::routeMatch()->getParameter('node');
      if ($route_node instanceof \Drupal\node\NodeInterface) {
        $cancel_url = \Drupal\flat_deposit\Helper\FlatUtils::repositoryUrl($route_node)->toString();
      }
      else {
        $parent = $this->entity->get('flat_parent')->entity;
        $cancel_url = $parent
          ? \Drupal\flat_deposit\Helper\FlatUtils::repositoryUrl($parent)->toString()
          : \Drupal\Core\Url::fromRoute('flat_deposit.dashboard')->toString();
      }
      $cancel_link = '<a href="' . htmlspecialchars($cancel_url, ENT_QUOTES, 'UTF-8') . '" class="flat-deposit-cancel-link">' . $this->t('Cancel') . '</a>';
      // Prefix opens the panel and injects the Cancel link before the buttons.
      $actions['#prefix'] = \Drupal\Core\Render\Markup::create('<div class="flat-deposit-actions-panel">' . $cancel_link);
      $actions['#suffix'] = '</div>';
    }

    return $actions;
  }

  /**
   * Collects eligible sources without scanning their directory trees.
   *
   * Each provider is one of the flat_source values ('external', 'local',
   * 'cloud') so the picker maps 1:1 to the flat_source field.
   *
   * @return array<string,array{id:string,label:string|\Drupal\Core\StringTranslation\TranslatableMarkup}>
   *   Providers keyed by source id.
   */
  protected function getAvailableDirectoryProviders(): array {
    return self::directoryProviders($this->currentUser());
  }

  /**
   * Returns source choices available to an account, without directory I/O.
   */
  public static function directoryProviders($account): array {
    $providers = [];
    if (\Drupal::moduleHandler()->moduleExists('flat_nextcloud')
      && $account->hasPermission('use nextcloud')
      && \Drupal::config('flat_nextcloud.settings')->get('activated')) {
      $user = \Drupal\user\Entity\User::load($account->id());
      if ($user && $user->hasField('nextcloud_integration') && $user->get('nextcloud_integration')->value
        && $user->hasField('nextcloud_uid') && !$user->get('nextcloud_uid')->isEmpty()) {
        $providers['cloud'] = ['id' => 'cloud', 'label' => t('Nextcloud')];
      }
    }
    $external_uploads_enabled = \Drupal::config('flat_deposit.settings')->get('flat_deposit_general.external_uploads_enabled');
    // An unchecked checkbox is stored as 0, not necessarily boolean FALSE.
    // Keep NULL enabled for sites whose existing config predates this setting.
    if ($account->hasPermission('use external uploads')
      && ($external_uploads_enabled === NULL || (bool) $external_uploads_enabled)) {
      $providers['external'] = ['id' => 'external', 'label' => t('External uploads')];
    }
    if (\Drupal::moduleHandler()->moduleExists('flat_workspaces')
      && $account->hasPermission('use workspaces')
      && \Drupal::config('flat_workspaces.settings')->get('activated')) {
      $providers['local'] = ['id' => 'local', 'label' => t('Workspace')];
    }
    return $providers;
  }

  /**
   * Confines a submitted path to the current user's selected source.
   */
  public static function isValidDirectorySelection($account, string $source, string $uri): bool {
    if (!isset(self::directoryProviders($account)[$source])) {
      return FALSE;
    }
    if ($source === 'cloud') {
      return Nextcloud::isUserDirectory($account, $uri);
    }
    if ($source === 'local') {
      return Workspaces::isUserDirectory($account, $uri);
    }
    $options = $source === 'external'
      ? self::externalDirectoryOptions($account)
      : [];
    return isset($options[$uri]);
  }

  /**
   * Keeps only directories the flat ingest workflow can accept.
   *
   * The custom tree will still render parent branches when a valid child
   * directory remains, but those parent branches are no longer selectable.
   */
  protected function filterSelectableDirectoryOptions(array $options): array {
    $file_system = \Drupal::service('file_system');
    foreach ($options as $uri => $label) {
      $realpath = $file_system->realpath($uri);
      if (!$realpath || !is_dir($realpath)) {
        unset($options[$uri]);
        continue;
      }

      foreach (new \DirectoryIterator($realpath) as $item) {
        if ($item->isDot() || $item->isLink()) {
          continue;
        }
        if ($item->isDir()) {
          unset($options[$uri]);
          break;
        }
      }
    }
    return $options;
  }

  /**
   * Returns external:// upload directories available to the current user.
   *
   * Invoked from flat_deposit_flat_deposit_directory_options() as the module's
   * own contribution to the aggregated directory chooser.
   */
  public static function externalDirectoryOptions($account): array {
    $configured_root = \Drupal\flat_deposit\Helper\IngestPath::directory('external');
    try {
      $user_name = StagingPath::userSegment($account);
    }
    catch (\Drupal\flat_deposit\Helper\UnsafeStagingPathException $exception) {
      return [];
    }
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
        '%user' => $account->getAccountName(),
        '%message' => $exception->getMessage(),
      ]);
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

    if ($entity->get('flat_type')->value === 'update'
      && !empty($form_state->getTriggeringElement()['#flat_delete_only'])) {
      // Clear a previously chosen folder too, so it cannot add or replace
      // files when the depositor explicitly chooses deletions only.
      foreach (['flat_source', 'flat_original_path', 'flat_location', 'flat_ws_path', 'flat_nc_path'] as $field) {
        if ($entity->hasField($field)) {
          $entity->set($field, NULL);
        }
      }
      return $entity;
    }

    $source_id = $form_state->getValue('flat_deposit_source_id');
    $pickers = $form_state->getValue('flat_deposit_picker') ?? [];
    $chosen_uri = $source_id && isset($pickers[$source_id]) ? $pickers[$source_id] : NULL;
    if ($chosen_uri) {
      // Derive the flat_source category from the stream-wrapper scheme so
      // downstream branches (freeze/thaw, presave hooks in flat_workspaces /
      // flat_nextcloud) still route by source.
      $entity->set('flat_source', self::sourceForUri($chosen_uri));
      $entity->set('flat_original_path', $chosen_uri);
      $entity->set('flat_location', $chosen_uri);
    }

    return $entity;
  }

  /**
   * Maps a stream-wrapper URI to a flat_source allowed value.
   */
  protected static function sourceForUri(string $uri): string {
    if (str_starts_with($uri, 'local://')) {
      return 'local';
    }
    if (str_starts_with($uri, 'nextcloud://')) {
      return 'cloud';
    }
    return 'external';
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

    // The bundle and collection names are staging directory names. The
    // title field constraint reports an unsafe bundle name; the collection
    // name has no widget, so report it here.
    // buildEntity() always sets the collection name ('unassigned' without a
    // parent); an empty value is refused when the path is built.
    if ((string) $collection !== '' && !StagingPath::isSafeSegment((string) $collection)) {
      $form_state->setErrorByName('title', $this->t('Bundles cannot be added to collection %collection because its name cannot be used as a staging directory name. Contact the archive staff.', ['%collection' => (string) $collection]));
      return $entity;
    }
    if (!StagingPath::isSafeSegment((string) $bundle_name)) {
      // Normally already reported by the title constraint; also covers the
      // hidden title of an update bundle.
      $title_errors = array_filter(array_keys($form_state->getErrors()), static fn ($name) => str_starts_with((string) $name, 'title'));
      if (!$title_errors) {
        $form_state->setErrorByName('title', $this->t('Bundle names may not contain "/", "\\" or control characters, and may not be "." or "..".'));
      }
      return $entity;
    }

    $chosen_uri = $entity->get('flat_original_path')->value;
    $source_id = $entity->get('flat_source')->value;
    $error_element = 'bundle_source_browser';
    if ($chosen_uri && $source_id) {
      if (!self::isValidDirectorySelection($this->currentUser(), $source_id, $chosen_uri)) {
        $form_state->setErrorByName($error_element, $this->t('Select a valid data directory.'));
      }
      else {
        BundleDirectoryValidator::validate($chosen_uri, $entity, $form_state, $error_element);
      }
    }
    elseif (!$is_update || empty($form_state->getTriggeringElement()['#flat_delete_only'])) {
      $form_state->setErrorByName($error_element, $this->t('Select a data directory.'));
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
    // are derived from them. Check both in-progress flat_bundle entities and
    // repository child nodes already archived below the same parent.
    $exclude_id = $entity->isNew() ? NULL : $entity->id();
    $parent_nid = $entity->get('flat_parent')->target_id;
    $unique_in_staging = FlatBundleHelper::checkUniquenessNaming($parent_nid, $bundle_name, $exclude_id);
    $unique_in_repository = TRUE;
    if (!$is_update && $parent_nid) {
      $repository_titles = FlatUtils::getChildrenTitles($parent_nid);
      if ($repository_titles === FALSE) {
        $form_state->setErrorByName('title', $this->t('Unable to validate that the bundle name is unique at this location.'));
        return $entity;
      }
      $unique_in_repository = !in_array(
        mb_strtoupper($bundle_name),
        array_map('mb_strtoupper', $repository_titles),
        TRUE,
      );
    }
    if (!$unique_in_staging || !$unique_in_repository) {
      $form_state->setErrorByName('title', $this->t('Bundle with same or very similar bundle name exists'));
    }

    // Opening the update form stores nothing (see
    // BundleController::prepareUpdateStagingEntity()). Read the archived
    // CMDI now; save() stores it once the submission is otherwise valid.
    if ($is_update && !$form_state->getErrors() && $entity->get('flat_cmdi_file')->isEmpty()) {
      $cmdi = $this->fetchArchivedCmdi($entity);
      if ($cmdi === NULL) {
        $form_state->setErrorByName('', $this->t('Unable to fetch the archived bundle metadata from the archive; cannot start an update.'));
      }
      else {
        $form_state->set(self::ARCHIVED_CMDI, $cmdi);
      }
    }

    return $entity;
  }

  /**
   * Reads the CMDI of the archived bundle an update bundle replaces.
   *
   * @return string|null
   *   The CMDI XML, or NULL when the archived node or its CMDI is unavailable.
   */
  protected function fetchArchivedCmdi(FlatBundleInterface $bundle): ?string {
    $fid = (string) $bundle->get('flat_fid')->value;
    $nid = $fid === '' ? FALSE : FlatUtils::getParentNidByFid($fid);
    $cmdi = $nid ? FlatUtils::getCmdiFile($nid) : FALSE;
    return is_string($cmdi) && $cmdi !== '' ? $cmdi : NULL;
  }

  /**
   * Stores an update bundle's archived CMDI as a permanent file entity.
   *
   * The file is written to the owner's metadata area; save() then moves it
   * to record.cmdi in the bundle's metadata directory, as for an uploaded
   * CMDI file.
   *
   * @return \Drupal\file\Entity\File|null
   *   The saved file entity, or NULL when it could not be written.
   */
  protected function createArchivedCmdiFile(string $cmdi): ?File {
    $account = $this->currentUser();
    try {
      $directory = StagingPath::userMetadataArea($account, '.bundle');
    }
    catch (UnsafeStagingPathException $exception) {
      return NULL;
    }
    $file_system = \Drupal::service('file_system');
    if (!is_dir($directory) && !$file_system->mkdir($directory, NULL, TRUE)) {
      return NULL;
    }
    $uri = $directory . '/update_' . uniqid() . '.cmdi';
    if (file_put_contents($uri, $cmdi) === FALSE) {
      return NULL;
    }
    $file = File::create([
      'filename' => 'record.cmdi',
      'uri' => $uri,
      'filemime' => 'application/x-cmdi+xml',
      'uid' => $account->id(),
    ]);
    $file->setPermanent();
    $file->save();
    return $file;
  }

  /**
   * {@inheritdoc}
   */
  public function save(array $form, FormStateInterface $form_state) {
    $entity = $this->entity;
    // The owner's directory, which is also where cleanup and unfreezing look.
    // StagingPath refuses names that would leave it (validated above).
    $meta_dir = StagingPath::bundleMetadataDirectory($entity);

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

    // An update bundle retains the archived CMDI, read in validateForm().
    if ($entity->get('flat_type')->value === 'update' && $entity->get('flat_cmdi_file')->isEmpty()) {
      $cmdi = $form_state->get(self::ARCHIVED_CMDI);
      $cmdi_file = is_string($cmdi) && $cmdi !== '' ? $this->createArchivedCmdiFile($cmdi) : NULL;
      if (!$cmdi_file) {
        $this->messenger()->addError($this->t('Unable to store the archived bundle metadata; the update was not started.'));
        $form_state->setRebuild();
        return 0;
      }
      $form_state->set(self::ARCHIVED_CMDI, NULL);
      $entity->set('flat_cmdi_file', ['target_id' => $cmdi_file->id()]);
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
    $is_flat_browser_ajax = $request->query->get('ajax_collection_browser')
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
