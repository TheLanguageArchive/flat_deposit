<?php

namespace Drupal\flat_deposit\Form;

use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides the reports table with bulk actions for the current user.
 *
 * Reports are flat_report entities owned by the user.
 */
class ReportsActionsForm extends FormBase {

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The date formatter.
   *
   * @var \Drupal\Core\Datetime\DateFormatterInterface
   */
  protected $dateFormatter;

  public function __construct(EntityTypeManagerInterface $entity_type_manager, DateFormatterInterface $date_formatter) {
    $this->entityTypeManager = $entity_type_manager;
    $this->dateFormatter = $date_formatter;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('date.formatter'),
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
    $form['#attributes']['class'][] = 'flat-deposit-reports-actions-form';
    // This form is embedded in the browser dashboard, where Drupal's default
    // form-action placeholder is not resolved before the markup reaches the
    // browser. Submit to the real dashboard route instead.
    $form['#action'] = Url::fromRoute('flat_deposit.dashboard', [], [
      'query' => ['dashboard_tab' => 'reports'],
    ])->toString();

    $storage = $this->entityTypeManager->getStorage('flat_report');
    $ids = $storage->getQuery()
      ->condition('uid', $this->currentUser()->id())
      ->sort('created', 'DESC')
      ->accessCheck(TRUE)
      ->pager(25, 1)
      ->execute();

    $options = [];
    foreach ($storage->loadMultiple($ids) as $report) {
      $view_url = Url::fromRoute('flat_deposit.dashboard', [], [
        'query' => [
          'dashboard_tab' => 'reports',
          'deposit_report' => $report->id(),
        ],
      ]);
      $detail_url = Url::fromRoute('flat_deposit.dashboard_report', [
        'flat_report' => $report->id(),
      ]);
      $link = [
        '#type' => 'link',
        '#title' => $report->label(),
        '#url' => $view_url,
        '#attributes' => [
          'class' => ['flat-deposit-report-pane-link'],
          'data-flat-deposit-report-id' => (string) $report->id(),
          'data-flat-deposit-report-url' => $detail_url->toString(),
        ],
      ];
      $options[$report->id()] = [
        'title' => ['data' => $link],
        'created' => $this->dateFormatter->format((int) $report->get('created')->value, 'short'),
      ];
    }

    $form['reports'] = [
      '#type' => 'tableselect',
      '#header' => [
        'title' => $this->t('Report'),
        'created' => $this->t('Created'),
      ],
      '#options' => $options,
      '#empty' => $this->t('No reports available.'),
      '#attributes' => ['class' => ['flat-deposit-dashboard__table', 'flat-deposit-dashboard__selection-table']],
    ];

    $form['pager'] = ['#type' => 'pager', '#element' => 1];

    $form['actions'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['container-inline']],
    ];

    if ($options) {
      $form['actions']['delete_selected'] = [
        '#type' => 'submit',
        '#value' => $this->t('Delete selected reports'),
        '#submit' => ['::deleteSelectedSubmit'],
        '#attributes' => ['data-flat-deposit-report-delete' => 'selected'],
      ];
    }

    $form['actions']['delete_all_reports'] = [
      '#type' => 'submit',
      '#value' => $this->t('Delete all reports'),
      '#submit' => ['::deleteAllSubmit'],
      '#attributes' => ['data-flat-deposit-report-delete' => 'all'],
    ];

    $form['actions']['delete_all_reports_2_weeks'] = [
      '#type' => 'submit',
      '#value' => $this->t('Delete all reports older than 2 weeks'),
      '#submit' => ['::deleteOlderThanTwoWeeksSubmit'],
      '#attributes' => ['data-flat-deposit-report-delete' => 'older'],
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
   * Submit handler for deleting the reports selected via checkboxes.
   */
  public function deleteSelectedSubmit(array &$form, FormStateInterface $form_state) {
    $selected = array_filter((array) $form_state->getValue('reports'));
    if (!$selected) {
      $this->messenger()->addWarning($this->t('No reports selected.'));
      $this->redirectToReportsTab($form_state);
      return;
    }
    $storage = $this->entityTypeManager->getStorage('flat_report');
    $reports = $storage->loadMultiple(array_keys($selected));
    $deletable = array_filter($reports, static fn($r) => $r->access('delete'));
    if ($deletable) {
      $storage->delete($deletable);
    }
    $this->messenger()->addStatus($this->t('Deleted @count report(s).', ['@count' => count($deletable)]));
    $this->redirectToReportsTab($form_state);
  }

  /**
   * Submit handler for deleting all of the current user's reports.
   */
  public function deleteAllSubmit(array &$form, FormStateInterface $form_state) {
    $count = $this->deleteReports();
    $this->messenger()->addStatus($this->t('Deleted @count reports.', ['@count' => $count]));
    $this->redirectToReportsTab($form_state);
  }

  /**
   * Submit handler for deleting the current user's reports older than 2 weeks.
   */
  public function deleteOlderThanTwoWeeksSubmit(array &$form, FormStateInterface $form_state) {
    $count = $this->deleteReports(strtotime('-2 weeks'));
    $this->messenger()->addStatus($this->t('Deleted @count reports older than 2 weeks.', ['@count' => $count]));
    $this->redirectToReportsTab($form_state);
  }

  /**
   * Keeps the user on the reports tab after a submit.
   */
  protected function redirectToReportsTab(FormStateInterface $form_state): void {
    $form_state->setRedirect('flat_deposit.dashboard', [], [
      'query' => ['dashboard_tab' => 'reports'],
    ]);
  }

  /**
   * Deletes the current user's flat_report entities.
   *
   * @param int|null $created_before
   *   If given, only delete reports created at or before this timestamp.
   *
   * @return int
   *   The number of deleted reports.
   */
  protected function deleteReports($created_before = NULL) {
    $storage = $this->entityTypeManager->getStorage('flat_report');
    $query = $storage->getQuery()
      ->condition('uid', $this->currentUser()->id())
      ->accessCheck(FALSE);
    if ($created_before !== NULL) {
      $query->condition('created', $created_before, '<=');
    }
    $nids = $query->execute();

    foreach (array_chunk($nids, 50) as $chunk) {
      $storage->delete($storage->loadMultiple($chunk));
    }

    return count($nids);
  }

}
