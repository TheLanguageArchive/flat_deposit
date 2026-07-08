<?php

namespace Drupal\flat_deposit\Form;

use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\flat_deposit\Controller\DashboardController;
use Drupal\flat_deposit\Entity\FlatBundle;
use Drupal\flat_deposit\Entity\FlatBundleInterface;
use Drupal\flat_deposit\Helper\BundleActionHelper;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides selectable bundle rows and workflow batch actions on the dashboard.
 */
final class BundlesBatchActionsForm extends FormBase {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected DateFormatterInterface $dateFormatter,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('date.formatter'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'flat_deposit_bundles_batch_actions_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $storage = $this->entityTypeManager->getStorage('flat_bundle');
    $ids = $storage->getQuery()
      ->condition('uid', $this->currentUser()->id())
      ->sort('changed', 'DESC')
      ->accessCheck(TRUE)
      ->pager(10)
      ->execute();

    $options = [];
    foreach ($storage->loadMultiple($ids) as $bundle) {
      if (!$bundle instanceof FlatBundleInterface) {
        continue;
      }
      $eligible_actions = $this->eligibleActions($bundle->getStatus());
      $options[$bundle->id()] = [
        '#attributes' => [
          'data-flat-deposit-bundle-id' => (string) $bundle->id(),
          'data-flat-deposit-eligible-actions' => implode(' ', $eligible_actions),
          'data-flat-deposit-status-label' => $this->statusLabel($bundle->getStatus()),
        ],
        'title' => [
          'data' => $bundle->toLink()->toRenderable(),
        ],
        'parent' => $bundle->get('flat_parent_title')->value ?: $this->t('Unknown'),
        'status' => [
          'data' => $this->statusLabel($bundle->getStatus()),
          'class' => ['views-field-flat-bundle-status'],
        ],
        'changed' => $this->dateFormatter->format((int) $bundle->get('changed')->value, 'short'),
      ];
    }

    $form['bundles'] = [
      '#type' => 'tableselect',
      '#header' => [
        'title' => $this->t('Name'),
        'parent' => $this->t('Part of collection'),
        'status' => $this->t('Status'),
        'changed' => $this->t('Last changed'),
      ],
      '#options' => $options,
      '#empty' => $this->t('No bundles in progress'),
      '#attributes' => [
        'class' => ['flat-deposit-dashboard__table', 'flat-deposit-dashboard__bundles-table'],
      ],
    ];

    $form['pager'] = ['#type' => 'pager'];
    $form['batch_action'] = [
      '#type' => 'select',
      '#title' => $this->t('Action'),
      '#options' => [
        'validate' => $this->t('Validate bundles'),
        'reopen' => $this->t('Re-open bundles'),
        'archive' => $this->t('Archive bundles'),
      ],
      '#empty_option' => $this->t('- Choose an action -'),
      '#required' => TRUE,
      '#attributes' => [
        'class' => ['flat-deposit-dashboard__batch-action-select'],
      ],
    ];
    $form['actions'] = [
      '#type' => 'actions',
      '#attributes' => ['class' => ['flat-deposit-dashboard__batch-actions']],
    ];
    $form['actions']['apply'] = $this->actionButton($this->t('Apply to selected bundles'), '::applySelected');

    $form['#cache'] = ['max-age' => 0];
    return $form;
  }

  /**
   * Builds one pane-local batch action button.
   */
  protected function actionButton($label, string $submit): array {
    return [
      '#type' => 'submit',
      '#value' => $label,
      '#submit' => [$submit],
      '#ajax' => [
        'callback' => '::refreshDashboardAjax',
        'wrapper' => 'flat-deposit-dashboard',
        'progress' => ['type' => 'throbber'],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    // The action button has a dedicated submit handler.
  }

  /**
   * Applies the selected workflow action to the selected bundles.
   */
  public function applySelected(array &$form, FormStateInterface $form_state): void {
    match ($form_state->getValue('batch_action')) {
      'validate' => $this->validateSelected($form, $form_state),
      'reopen' => $this->reopenSelected($form, $form_state),
      'archive' => $this->archiveSelected($form, $form_state),
      default => $this->messenger()->addError($this->t('Choose an action.')),
    };
    $form_state->setRebuild();
  }

  /**
   * Queues validation for eligible selected bundles.
   */
  public function validateSelected(array &$form, FormStateInterface $form_state): void {
    $bundles = $this->selectedBundles($form_state);
    if (!$bundles) {
      return;
    }

    $queued = [];
    foreach ($bundles as $bundle) {
      $errors = $this->validationErrors($bundle);
      if ($errors) {
        $this->messenger()->addError($this->t('@bundle was not queued for validation: @reasons', [
          '@bundle' => $bundle->label(),
          '@reasons' => implode('; ', $errors),
        ]));
        continue;
      }
      if (BundleActionHelper::send_request($bundle->id(), 'Validate bundle')) {
        $queued[] = $bundle->label();
      }
    }
    if ($queued) {
      $this->messenger()->addStatus($this->t('Validation queued for: @bundles.', [
        '@bundles' => implode(', ', $queued),
      ]));
    }
    $form_state->setRebuild();
  }

  /**
   * Reopens eligible selected bundles.
   */
  public function reopenSelected(array &$form, FormStateInterface $form_state): void {
    $bundles = $this->selectedBundles($form_state);
    if (!$bundles) {
      return;
    }

    $reopened = [];
    $allowed = [
      FlatBundle::STATUS_VALIDATING,
      FlatBundle::STATUS_FAILED,
      FlatBundle::STATUS_ARCHIVE_FAILED,
      FlatBundle::STATUS_VALID,
    ];
    foreach ($bundles as $bundle) {
      if (!in_array($bundle->getStatus(), $allowed, TRUE)) {
        $this->messenger()->addWarning($this->t('@bundle cannot be re-opened from status @status.', [
          '@bundle' => $bundle->label(),
          '@status' => $this->statusLabel($bundle->getStatus()),
        ]));
        continue;
      }
      $bundle->setStatus(FlatBundle::STATUS_OPEN)->save();
      $reopened[] = $bundle->label();
    }
    if ($reopened) {
      $this->messenger()->addStatus($this->t('Re-opened: @bundles.', [
        '@bundles' => implode(', ', $reopened),
      ]));
    }
    $form_state->setRebuild();
  }

  /**
   * Queues archiving for eligible selected bundles.
   */
  public function archiveSelected(array &$form, FormStateInterface $form_state): void {
    $bundles = $this->selectedBundles($form_state);
    if (!$bundles) {
      return;
    }

    $queued = [];
    foreach ($bundles as $bundle) {
      if (!in_array($bundle->getStatus(), [FlatBundle::STATUS_VALID, FlatBundle::STATUS_ARCHIVE_FAILED], TRUE)) {
        $this->messenger()->addWarning($this->t('@bundle cannot be archived from status @status.', [
          '@bundle' => $bundle->label(),
          '@status' => $this->statusLabel($bundle->getStatus()),
        ]));
        continue;
      }
      if (BundleActionHelper::send_request($bundle->id(), 'Archive bundle')) {
        $queued[] = $bundle->label();
      }
    }
    if ($queued) {
      $this->messenger()->addStatus($this->t('Archiving queued for: @bundles.', [
        '@bundles' => implode(', ', $queued),
      ]));
    }
    $form_state->setRebuild();
  }

  /**
   * Returns selected, accessible bundles still owned by the current user.
   *
   * @return \Drupal\flat_deposit\Entity\FlatBundleInterface[]
   *   Bundles keyed by entity ID.
   */
  protected function selectedBundles(FormStateInterface $form_state): array {
    $selected = array_values(array_filter($form_state->getValue('bundles', [])));
    if (!$selected) {
      $this->messenger()->addWarning($this->t('Select at least one bundle.'));
      $form_state->setRebuild();
      return [];
    }

    $storage = $this->entityTypeManager->getStorage('flat_bundle');
    $allowed_ids = $storage->getQuery()
      ->condition('id', $selected, 'IN')
      ->condition('uid', $this->currentUser()->id())
      ->accessCheck(TRUE)
      ->execute();
    return array_filter($storage->loadMultiple($allowed_ids), static fn ($bundle) => $bundle instanceof FlatBundleInterface);
  }

  /**
   * Performs the same pre-flight checks as the single-bundle validate action.
   *
   * @return string[]
   *   Human-readable failure reasons.
   */
  protected function validationErrors(FlatBundleInterface $bundle): array {
    $id = $bundle->id();
    $errors = [];
    if (!in_array($bundle->getStatus(), [FlatBundle::STATUS_OPEN, FlatBundle::STATUS_FAILED], TRUE)) {
      $errors[] = (string) $this->t('status is @status', ['@status' => $this->statusLabel($bundle->getStatus())]);
    }
    if ($bundle->get('flat_parent')->isEmpty()) {
      $errors[] = (string) $this->t('no parent collection is assigned');
    }
    $has_cmdi = !$bundle->get('flat_cmdi_file')->isEmpty();
    if (!$has_cmdi) {
      $errors[] = (string) $this->t('metadata has not been entered');
    }
    elseif (!BundleActionHelper::is_valid_xml($id, TRUE)) {
      $errors[] = (string) $this->t('the CMDI metadata is not valid XML');
    }
    if (!BundleActionHelper::bundle_file_exists($id)) {
      $errors[] = (string) $this->t('the selected data folder does not exist');
    }
    if (!BundleActionHelper::user_has_permissions($id)) {
      $errors[] = (string) $this->t('you do not have permission');
    }
    if (BundleActionHelper::bundle_max_files_exceeded($id)) {
      $errors[] = (string) $this->t('the maximum number of files is exceeded');
    }
    if (BundleActionHelper::bundle_max_file_size_exceeded($id)) {
      $errors[] = (string) $this->t('one or more files exceed the maximum size');
    }
    if (BundleActionHelper::bundle_invalid_file_names($id)) {
      $errors[] = (string) $this->t('one or more filenames are invalid');
    }
    if (BundleActionHelper::bundle_invalid_file_extensions($id)) {
      $errors[] = (string) $this->t('one or more file extensions are not allowed');
    }
    if (!BundleActionHelper::bundle_new_files($id) && !BundleActionHelper::bundle_deleted_files($id)) {
      $errors[] = (string) $this->t('there are no new or deleted files');
    }
    if (BundleActionHelper::bundle_has_subfolders($id)) {
      $errors[] = (string) $this->t('the selected folder contains subfolders');
    }

    $cmdi_option = $bundle->get('flat_type')->value === 'update'
      ? 'existing'
      : $bundle->get('flat_cmdi_option')->value;
    if ($has_cmdi
      && $cmdi_option === 'import'
      && BundleActionHelper::bundle_file_exists($id)) {
      if (BundleActionHelper::has_flat_uri($id)) {
        $errors[] = (string) $this->t('the imported CMDI refers to files already in the archive');
      }
      elseif (BundleActionHelper::bundle_files_mismatch($id)) {
        $errors[] = (string) $this->t('the imported CMDI does not match the selected files');
      }
    }
    return $errors;
  }

  /**
   * Replaces the whole dashboard so status polling and messages reattach.
   */
  public function refreshDashboardAjax(array &$form, FormStateInterface $form_state): array {
    return \Drupal::service('class_resolver')
      ->getInstanceFromDefinition(DashboardController::class)
      ->dashboard();
  }

  /**
   * Returns a user-facing workflow status label.
   */
  protected function statusLabel(?string $status): string {
    return match ($status) {
      FlatBundle::STATUS_OPEN => (string) $this->t('Open'),
      FlatBundle::STATUS_FAILED => (string) $this->t('Validation failed'),
      FlatBundle::STATUS_ARCHIVE_FAILED => (string) $this->t('Archiving failed'),
      FlatBundle::STATUS_VALIDATING => (string) $this->t('Validation in progress'),
      FlatBundle::STATUS_VALID => (string) $this->t('Valid'),
      FlatBundle::STATUS_PROCESSING => (string) $this->t('Processing'),
      FlatBundle::STATUS_ARCHIVED => (string) $this->t('Archived'),
      default => (string) $this->t('Unknown'),
    };
  }

  /**
   * Returns the workflow actions available for a bundle status.
   *
   * @return string[]
   *   Action machine names used by the batch-action selector.
   */
  protected function eligibleActions(?string $status): array {
    $actions = [];
    if (in_array($status, [FlatBundle::STATUS_OPEN, FlatBundle::STATUS_FAILED], TRUE)) {
      $actions[] = 'validate';
    }
    if (in_array($status, [
      FlatBundle::STATUS_VALIDATING,
      FlatBundle::STATUS_FAILED,
      FlatBundle::STATUS_ARCHIVE_FAILED,
      FlatBundle::STATUS_VALID,
    ], TRUE)) {
      $actions[] = 'reopen';
    }
    if (in_array($status, [FlatBundle::STATUS_VALID, FlatBundle::STATUS_ARCHIVE_FAILED], TRUE)) {
      $actions[] = 'archive';
    }
    return $actions;
  }

}
