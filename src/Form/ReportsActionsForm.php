<?php

namespace Drupal\flat_deposit\Form;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides bulk actions for the current user's deposit reports.
 *
 * Reports are stored as nodes of type 'blog' owned by the user.
 */
class ReportsActionsForm extends FormBase {

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  public function __construct(EntityTypeManagerInterface $entity_type_manager) {
    $this->entityTypeManager = $entity_type_manager;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('entity_type.manager')
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'flat_deposit_reports_actions_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $form['actions'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['container-inline']],
    ];

    $form['actions']['delete_all_reports'] = [
      '#type' => 'submit',
      '#value' => $this->t('Delete all reports'),
      '#submit' => ['::deleteAllSubmit'],
    ];

    $form['actions']['delete_all_reports_2_weeks'] = [
      '#type' => 'submit',
      '#value' => $this->t('Delete all reports older than 2 weeks'),
      '#submit' => ['::deleteOlderThanTwoWeeksSubmit'],
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    // All buttons use their own submit handlers.
  }

  /**
   * Submit handler for deleting all of the current user's reports.
   */
  public function deleteAllSubmit(array &$form, FormStateInterface $form_state) {
    $count = $this->deleteReports();
    $this->messenger()->addStatus($this->t('Deleted @count reports.', ['@count' => $count]));
  }

  /**
   * Submit handler for deleting the current user's reports older than 2 weeks.
   */
  public function deleteOlderThanTwoWeeksSubmit(array &$form, FormStateInterface $form_state) {
    $count = $this->deleteReports(strtotime('-2 weeks'));
    $this->messenger()->addStatus($this->t('Deleted @count reports older than 2 weeks.', ['@count' => $count]));
  }

  /**
   * Deletes the current user's report nodes via the entity API.
   *
   * @param int|null $changed_before
   *   If given, only delete reports last changed at or before this timestamp.
   *
   * @return int
   *   The number of deleted reports.
   */
  protected function deleteReports($changed_before = NULL) {
    $storage = $this->entityTypeManager->getStorage('node');
    $query = $storage->getQuery()
      ->condition('type', 'blog')
      ->condition('uid', $this->currentUser()->id())
      ->accessCheck(FALSE);
    if ($changed_before !== NULL) {
      $query->condition('changed', $changed_before, '<=');
    }
    $nids = $query->execute();

    foreach (array_chunk($nids, 50) as $chunk) {
      $storage->delete($storage->loadMultiple($chunk));
    }

    return count($nids);
  }

}
