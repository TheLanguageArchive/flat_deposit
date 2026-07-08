<?php

namespace Drupal\flat_deposit\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Url;
use Drupal\flat_deposit\Form\BundlesBatchActionsForm;
use Drupal\flat_deposit\Form\ReportsActionsForm;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;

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
   * Renders a reloadable dashboard inside the full collection-browser shell.
   */
  public function dashboardPage(): array {
    if (\Drupal::moduleHandler()->moduleExists('flat_browser')) {
      $root_id = \Drupal::config('flat_browser.settings')->get('root_node') ?: 1;
      $root = $this->dashboardEntityTypeManager->getStorage('node')->load($root_id);
      \Drupal::request()->query->set('cb_view', 'dashboard');

      $browser = \Drupal::service('class_resolver')->getInstanceFromDefinition(
        'Drupal\\flat_browser\\Controller\\BrowserController'
      );
      return $browser->page($root);
    }

    return $this->dashboard();
  }

  /**
   * Builds the dashboard for both full-page and FLAT Browser pane rendering.
   */
  public function dashboard(): array {
    $bundles = $this->formBuilder()->getForm(BundlesBatchActionsForm::class);

    $pending = (bool) $this->dashboardEntityTypeManager->getStorage('flat_bundle')->getQuery()
      ->condition('uid', $this->currentUser()->id())
      ->condition('flat_bundle_status', ['validating', 'processing'], 'IN')
      ->accessCheck(TRUE)
      ->count()
      ->execute();

    $attributes = [
      'class' => ['flat-deposit-dashboard'],
      'data-flat-deposit-status-url' => Url::fromRoute('flat_deposit.dashboard_statuses')->toString(),
    ];
    if ($pending) {
      $attributes['data-flat-deposit-dashboard-refresh'] = 'true';
    }

    $archive_message = [];
    if ((bool) \Drupal::request()->query->get('flat_deposit_archived')) {
      $this->messenger()->addStatus($this->t('The bundle has been archived.'));
      $archive_message = ['#type' => 'status_messages'];
    }

    return [
      '#type' => 'container',
      '#attributes' => ['id' => 'flat-deposit-dashboard'] + $attributes,
      '#attached' => ['library' => [
        'flat_deposit/dashboard',
        'flat_deposit/dashboard_live_status',
      ]],
      '#cache' => [
        'contexts' => ['user', 'url.query_args:flat_deposit_archived'],
        'tags' => ['flat_bundle_list'],
      ],
      'messages' => $archive_message ?: ['#type' => 'status_messages'],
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
        'form' => $bundles,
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
   * Returns uncached live status values for the current user's bundles.
   */
  public function statuses(): JsonResponse {
    $storage = $this->dashboardEntityTypeManager->getStorage('flat_bundle');
    $ids = $storage->getQuery()
      ->condition('uid', $this->currentUser()->id())
      ->accessCheck(TRUE)
      ->execute();

    $statuses = [];
    foreach ($storage->loadMultiple($ids) as $bundle) {
      $statuses[(string) $bundle->id()] = $bundle->getStatus();
    }

    return new JsonResponse(['statuses' => $statuses], 200, [
      'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
      'Pragma' => 'no-cache',
    ]);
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
    $root_id = \Drupal::config('flat_browser.settings')->get('root_node') ?: 1;
    foreach ($storage->loadMultiple($ids) as $report) {
      $links = [];
      $view_url = \Drupal::moduleHandler()->moduleExists('flat_browser')
        ? Url::fromRoute('flat_browser.report', [
          'node' => $root_id,
          'flat_report' => $report->id(),
        ])
        : $report->toUrl('canonical');
      $pane_attributes = \Drupal::moduleHandler()->moduleExists('flat_browser')
        ? [
          'class' => ['flat-deposit-report-pane-link'],
          'data-flat-deposit-report-id' => (string) $report->id(),
        ]
        : [];
      if ($report->access('view')) {
        $links['view'] = [
          'title' => $this->t('View'),
          'url' => $view_url,
          'attributes' => $pane_attributes,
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
          'title' => [
            'data' => [
              '#type' => 'link',
              '#title' => $report->label(),
              '#url' => $view_url,
              '#attributes' => $pane_attributes,
            ],
          ],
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
