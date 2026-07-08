<?php

namespace Drupal\flat_deposit\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\flat_deposit\Form\ReportsActionsForm;
use Drupal\views\Views;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides the report tab of the current user's deposit dashboard.
 */
class DashboardController extends ControllerBase {

  public function __construct(
    protected EntityTypeManagerInterface $dashboardEntityTypeManager,
    protected DateFormatterInterface $dateFormatter,
  ) {}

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
   * Builds the dashboard for both full-page and FLAT Browser pane rendering.
   */
  public function dashboard(): array {
    $view = Views::getView('flat_dashboard');
    $bundles = $view
      ? $view->buildRenderable('default')
      : ['#markup' => $this->t('The bundle overview is unavailable.')];

    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['flat-deposit-dashboard']],
      '#attached' => ['library' => ['flat_deposit/dashboard']],
      'tabs' => [
        '#type' => 'container',
        '#attributes' => [
          'class' => ['flat-deposit-dashboard-tabs'],
          'role' => 'tablist',
          'aria-label' => $this->t('Dashboard sections'),
        ],
        'bundles' => [
          '#type' => 'html_tag',
          '#tag' => 'button',
          '#value' => $this->t('My bundles'),
          '#attributes' => [
            'class' => ['flat-deposit-dashboard-tab', 'active'],
            'type' => 'button',
            'role' => 'tab',
            'aria-selected' => 'true',
            'aria-controls' => 'flat-deposit-dashboard-bundles',
            'data-dashboard-tab' => 'bundles',
          ],
        ],
        'reports' => [
          '#type' => 'html_tag',
          '#tag' => 'button',
          '#value' => $this->t('My reports'),
          '#attributes' => [
            'class' => ['flat-deposit-dashboard-tab'],
            'type' => 'button',
            'role' => 'tab',
            'aria-selected' => 'false',
            'aria-controls' => 'flat-deposit-dashboard-reports',
            'data-dashboard-tab' => 'reports',
          ],
        ],
      ],
      'bundles' => [
        '#type' => 'container',
        '#attributes' => [
          'id' => 'flat-deposit-dashboard-bundles',
          'class' => ['flat-deposit-dashboard-panel', 'active'],
          'role' => 'tabpanel',
          'data-dashboard-panel' => 'bundles',
        ],
        'view' => $bundles,
      ],
      'reports' => [
        '#type' => 'container',
        '#attributes' => [
          'id' => 'flat-deposit-dashboard-reports',
          'class' => ['flat-deposit-dashboard-panel'],
          'role' => 'tabpanel',
          'data-dashboard-panel' => 'reports',
        ],
        'content' => $this->buildReports(),
      ],
    ];
  }

  /**
   * Builds the report overview for the current user.
   */
  protected function buildReports(): array {
    $storage = $this->dashboardEntityTypeManager->getStorage('flat_report');
    $ids = $storage->getQuery()
      ->condition('uid', $this->currentUser()->id())
      ->sort('created', 'DESC')
      ->accessCheck(TRUE)
      ->pager(25, 1)
      ->execute();

    $rows = [];
    foreach ($storage->loadMultiple($ids) as $report) {
      $links = [];
      if ($report->access('view')) {
        $links['view'] = [
          'title' => $this->t('View'),
          'url' => $report->toUrl('canonical'),
        ];
      }
      if ($report->access('delete')) {
        $links['delete'] = [
          'title' => $this->t('Delete'),
          'url' => $report->toUrl('delete-form'),
        ];
      }

      $rows[] = [
        'data' => [
          'title' => $report->toLink()->toRenderable(),
          'created' => $this->dateFormatter->format((int) $report->get('created')->value, 'short'),
          'operations' => [
            'data' => [
              '#type' => 'operations',
              '#links' => $links,
            ],
          ],
        ],
      ];
    }

    $build = [
      '#type' => 'container',
      '#attributes' => ['class' => ['flat-deposit-dashboard__reports']],
      '#cache' => [
        'contexts' => ['user', 'url.query_args:pagers'],
        'tags' => ['flat_report_list'],
      ],
    ];

    if ($rows) {
      $build['actions'] = $this->formBuilder()->getForm(ReportsActionsForm::class);
    }
    $build['reports'] = [
      '#type' => 'table',
      '#header' => [
        'title' => $this->t('Report'),
        'created' => $this->t('Created'),
        'operations' => $this->t('Actions'),
      ],
      '#rows' => $rows,
      '#empty' => $this->t('No reports available.'),
      '#attributes' => ['class' => ['flat-deposit-dashboard__table']],
    ];
    $build['pager'] = ['#type' => 'pager', '#element' => 1];

    return $build;
  }

}
