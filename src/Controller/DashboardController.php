<?php

namespace Drupal\flat_deposit\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Render\RendererInterface;
use Drupal\Core\Url;
use Drupal\flat_deposit\Entity\FlatBundle;
use Drupal\flat_deposit\Entity\FlatBundleInterface;
use Drupal\flat_deposit\Entity\FlatReport;
use Drupal\flat_deposit\Form\BundlesBatchActionsForm;
use Drupal\flat_deposit\Form\ReportsActionsForm;
use Drupal\flat_deposit\Ingest\BundleIngestProcessor;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Provides the report tab of the current user's deposit dashboard.
 */
class DashboardController extends ControllerBase {

  public function __construct(
    protected EntityTypeManagerInterface $dashboardEntityTypeManager,
    protected DateFormatterInterface $dateFormatter,
    protected RendererInterface $renderer,
    protected BundleIngestProcessor $bundleIngestProcessor,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('date.formatter'),
      $container->get('renderer'),
      $container->get('flat_deposit.bundle_ingest_processor'),
    );
  }

  /**
   * Renders a reloadable dashboard inside the full collection-browser shell.
   */
  public function dashboardPage(): array|JsonResponse {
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
    $request = \Drupal::request();
    $selected_report_id = $request->query->get('deposit_report');
    $active_tab = $request->query->get('dashboard_tab') === 'reports' || $selected_report_id
      ? 'reports'
      : 'bundles';

    $pending = (bool) $this->dashboardEntityTypeManager->getStorage('flat_bundle')->getQuery()
      ->condition('uid', $this->currentUser()->id())
      ->condition('flat_bundle_status', [
        FlatBundle::STATUS_VALIDATING,
        FlatBundle::STATUS_ARCHIVING,
        FlatBundle::STATUS_PROCESSING,
      ], 'IN')
      ->accessCheck(TRUE)
      ->count()
      ->execute();

    $attributes = [
      'class' => ['flat-deposit-dashboard'],
      'data-flat-deposit-status-url' => Url::fromRoute('flat_deposit.dashboard_statuses')->toString(),
      'data-flat-deposit-reports-url' => Url::fromRoute('flat_deposit.dashboard_reports')->toString(),
    ];
    if ($pending) {
      $attributes['data-flat-deposit-dashboard-refresh'] = 'true';
    }

    // status_messages is normally deferred via BigPipe placeholder, which
    // never resolves in the flat_browser dashboard path (that uses
    // renderer->render() rather than renderRoot()). Emit the notification as
    // an inline #theme => status_messages so it renders synchronously.
    $inline_messages = [];
    if ((bool) $request->query->get('deposit_archived')) {
      $inline_messages['status'][] = $this->t('The bundle has been archived.');
    }
    $queued_operation = $request->query->get('deposit_queued');
    if ($queued_operation === 'validation') {
      $inline_messages['status'][] = $this->t('Bundle validation has started.');
    }
    elseif ($queued_operation === 'archiving') {
      $inline_messages['status'][] = $this->t('Bundle archiving has started.');
    }
    if ($request->query->get('deposit_notice') === 'deleted') {
      $inline_messages['status'][] = $this->t('The bundle %label has been deleted.', [
        '%label' => $request->query->get('deposit_notice_label') ?: $this->t('item'),
      ]);
    }
    $notice_message = $inline_messages
      ? [
        '#theme' => 'status_messages',
        '#message_list' => $inline_messages,
        '#status_headings' => [
          'status' => $this->t('Status message'),
          'error' => $this->t('Error message'),
          'warning' => $this->t('Warning message'),
        ],
      ]
      : [];
    $ajax_messages = [];
    // BrowserController removes the AJAX query flag before building this
    // pane. Use the request header too, and render messages synchronously so
    // form errors and queue confirmations survive the JSON pane replacement.
    if ($request->isXmlHttpRequest() || $request->query->get('ajax_collection_browser')) {
      $messages = $this->messenger()->deleteAll();
      if ($messages) {
        $ajax_messages = [
          '#theme' => 'status_messages',
          '#message_list' => $messages,
          '#status_headings' => [
            'status' => $this->t('Status message'),
            'error' => $this->t('Error message'),
            'warning' => $this->t('Warning message'),
          ],
        ];
      }
    }

    return [
      '#type' => 'container',
      '#attributes' => ['id' => 'flat-deposit-dashboard'] + $attributes,
      '#attached' => ['library' => [
        'flat_deposit/dashboard',
        'flat_deposit/dashboard_live_status',
      ]],
      '#cache' => [
        'contexts' => [
          'user',
          'url.query_args:dashboard_tab',
          'url.query_args:deposit_archived',
          'url.query_args:deposit_queued',
          'url.query_args:deposit_notice',
          'url.query_args:deposit_notice_label',
          'url.query_args:deposit_report',
        ],
        'tags' => ['flat_bundle_list'],
        'max-age' => 0,
      ],
      // Browser AJAX swaps only the main pane, so render queued status
      // messages here. On full pages the theme's message block handles them.
      'messages' => $ajax_messages,
      'notice' => $notice_message,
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
            'class' => array_filter([
              'flat-deposit-dashboard-tab',
              $active_tab === 'bundles' ? 'active' : NULL,
            ]),
            'type' => 'button',
            'role' => 'tab',
            'aria-selected' => $active_tab === 'bundles' ? 'true' : 'false',
            'aria-controls' => 'flat-deposit-dashboard-bundles',
            'data-dashboard-tab' => 'bundles',
          ],
        ],
        'reports' => [
          '#type' => 'html_tag',
          '#tag' => 'button',
          '#value' => $this->t('My reports'),
          '#attributes' => [
            'class' => array_filter([
              'flat-deposit-dashboard-tab',
              $active_tab === 'reports' ? 'active' : NULL,
            ]),
            'type' => 'button',
            'role' => 'tab',
            'aria-selected' => $active_tab === 'reports' ? 'true' : 'false',
            'aria-controls' => 'flat-deposit-dashboard-reports',
            'data-dashboard-tab' => 'reports',
          ],
        ],
      ],
      'bundles' => [
        '#type' => 'container',
        '#attributes' => [
          'id' => 'flat-deposit-dashboard-bundles',
          'class' => array_filter([
            'flat-deposit-dashboard-panel',
            $active_tab === 'bundles' ? 'active' : NULL,
          ]),
          'role' => 'tabpanel',
          'data-dashboard-panel' => 'bundles',
        ],
        'form' => $bundles,
      ],
      'reports' => [
        '#type' => 'container',
        '#attributes' => [
          'id' => 'flat-deposit-dashboard-reports',
          'class' => array_filter([
            'flat-deposit-dashboard-panel',
            $active_tab === 'reports' ? 'active' : NULL,
          ]),
          'role' => 'tabpanel',
          'data-dashboard-panel' => 'reports',
        ],
        'content' => $this->buildReports($selected_report_id ? (int) $selected_report_id : NULL),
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
      if (!$bundle instanceof FlatBundleInterface || !$bundle->access('view', $this->currentUser())) {
        continue;
      }
      if (in_array($bundle->getStatus(), [
        FlatBundle::STATUS_VALIDATING,
        FlatBundle::STATUS_ARCHIVING,
        FlatBundle::STATUS_PROCESSING,
      ], TRUE)) {
        // Archive completion deletes the staging entity.
        if (!$this->bundleIngestProcessor->refreshStatus($bundle)) {
          continue;
        }
      }
      $metadata_available = $this->metadataAvailable($bundle);
      $entry = [
        'status' => $bundle->getStatus(),
        'label' => $this->statusLabel($bundle->getStatus()),
        'metadata_available' => $metadata_available,
        'metadata_label' => $metadata_available ? (string) $this->t('Yes') : (string) $this->t('No'),
        'eligible_actions' => $this->eligibleActions($bundle, $metadata_available),
      ];
      $report_url = $this->failureReportUrl($bundle);
      if ($report_url !== NULL) {
        $entry['report_url'] = $report_url->toString();
      }
      $statuses[(string) $bundle->id()] = $entry;
    }

    return new JsonResponse([
      'statuses' => $statuses,
      'archive_completions' => \Drupal\flat_deposit\Ingest\ArchiveCompletion::forCurrentUser(),
    ], 200, [
      'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
      'Pragma' => 'no-cache',
    ]);
  }

  /**
   * Reconciles pending archiving jobs and returns their durable receipts.
   */
  public function archiveEvents(): JsonResponse {
    $storage = $this->dashboardEntityTypeManager->getStorage('flat_bundle');
    $ids = $storage->getQuery()
      ->condition('uid', $this->currentUser()->id())
      ->condition('flat_bundle_status', [
        FlatBundle::STATUS_ARCHIVING,
        FlatBundle::STATUS_PROCESSING,
      ], 'IN')
      ->accessCheck(TRUE)
      ->execute();
    foreach ($storage->loadMultiple($ids) as $bundle) {
      if ($bundle instanceof FlatBundleInterface && $bundle->access('view', $this->currentUser())) {
        $this->bundleIngestProcessor->refreshStatus($bundle);
      }
    }
    return new JsonResponse([
      'archive_completions' => \Drupal\flat_deposit\Ingest\ArchiveCompletion::forCurrentUser(),
    ], 200, [
      'Cache-Control' => 'private, no-store, no-cache, must-revalidate, max-age=0',
      'Pragma' => 'no-cache',
    ]);
  }

  /** Records that the current user has seen one archive notification. */
  public function acknowledgeArchive(): JsonResponse {
    $id = (string) \Drupal::request()->request->get('id', '');
    $acknowledged = \Drupal\flat_deposit\Ingest\ArchiveCompletion::acknowledgeForCurrentUser($id);
    return new JsonResponse(['acknowledged' => $acknowledged], $acknowledged ? 200 : 404, [
      'Cache-Control' => 'private, no-store',
    ]);
  }

  /**
   * Returns freshly rendered report-table markup for the current user.
   */
  public function reports(): JsonResponse {
    $build = $this->buildReports();
    $build['#cache']['max-age'] = 0;
    $html = (string) $this->renderer->renderRoot($build);

    return new JsonResponse([
      'html' => $html,
      'signature' => $this->reportsSignature(),
    ], 200, [
      'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
      'Pragma' => 'no-cache',
    ]);
  }

  /**
   * Returns one report detail for display inside the dashboard reports tab.
   */
  public function report(FlatReport $flat_report): JsonResponse {
    if (!$flat_report->access('view')) {
      return new JsonResponse([
        'html' => '<p>' . $this->t('You do not have access to this report.') . '</p>',
      ], 403, [
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
      ]);
    }

    $build = $this->buildReportDetail($flat_report);

    return new JsonResponse([
      'html' => (string) $this->renderer->renderRoot($build),
      'title' => $flat_report->label(),
    ], 200, [
      'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
      'Pragma' => 'no-cache',
    ]);
  }

  /**
   * Builds the report overview for the current user.
   */
  protected function buildReports(?int $selected_report_id = NULL): array {
    $storage = $this->dashboardEntityTypeManager->getStorage('flat_report');

    $build = [
      '#type' => 'container',
      '#attributes' => [
        'class' => array_filter([
          'flat-deposit-dashboard__reports',
          $selected_report_id ? 'flat-deposit-dashboard__reports--detail-open' : NULL,
        ]),
        'data-flat-deposit-reports-signature' => $this->reportsSignature(),
      ],
      '#cache' => [
        'contexts' => ['user', 'url.query_args:pagers', 'url.query_args:deposit_report'],
        'tags' => ['flat_report_list'],
      ],
    ];

    $list_attributes = ['class' => ['flat-deposit-dashboard__reports-list']];
    if ($selected_report_id) {
      $list_attributes['hidden'] = 'hidden';
    }
    $build['list'] = [
      '#type' => 'container',
      '#attributes' => $list_attributes,
    ];
    $build['list']['form'] = $this->formBuilder()->getForm(ReportsActionsForm::class);

    $detail_attributes = ['class' => ['flat-deposit-dashboard__report-detail']];
    if (!$selected_report_id) {
      $detail_attributes['hidden'] = 'hidden';
    }
    $build['detail'] = [
      '#type' => 'container',
      '#attributes' => $detail_attributes,
    ];
    if ($selected_report_id) {
      $selected_report = $storage->load($selected_report_id);
      if ($selected_report instanceof FlatReport && $selected_report->access('view')) {
        $build['detail']['content'] = $this->buildReportDetail($selected_report);
      }
      else {
        $build['detail']['error'] = [
          '#markup' => '<p>' . $this->t('The selected report could not be loaded.') . '</p>',
        ];
      }
    }

    return $build;
  }

  /**
   * Builds one report detail for the dashboard reports tab.
   */
  protected function buildReportDetail(FlatReport $flat_report): array {
    $body = $flat_report->get('body')->first();

    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['flat-deposit-dashboard__report-detail-content']],
      'back' => [
        '#type' => 'html_tag',
        '#tag' => 'button',
        '#value' => $this->t('Back to reports'),
        '#attributes' => [
          'type' => 'button',
          'class' => ['flat-deposit-dashboard__report-back'],
          'data-flat-deposit-report-back' => 'true',
        ],
      ],
      'title' => [
        '#type' => 'html_tag',
        '#tag' => 'h3',
        '#value' => $flat_report->label(),
        '#attributes' => ['class' => ['flat-deposit-dashboard__report-title']],
      ],
      'created' => [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('Created @date', [
          '@date' => $this->dateFormatter->format((int) $flat_report->get('created')->value, 'short'),
        ]),
        '#attributes' => ['class' => ['flat-deposit-dashboard__report-created']],
      ],
      'body' => [
        '#type' => 'processed_text',
        '#text' => $body ? (string) $body->value : '',
        '#format' => $body ? (string) $body->format : 'plain_text',
      ],
      '#cache' => ['max-age' => 0],
    ];
  }

  /**
   * Builds a compact value that changes when the current report list changes.
   */
  protected function reportsSignature(): string {
    $storage = $this->dashboardEntityTypeManager->getStorage('flat_report');
    $ids = $storage->getQuery()
      ->condition('uid', $this->currentUser()->id())
      ->sort('created', 'DESC')
      ->accessCheck(TRUE)
      ->pager(25, 1)
      ->execute();

    return implode(':', $ids);
  }

  /**
   * Returns the dashboard URL of the most recent failure report for a bundle,
   * or NULL when the bundle is not in a failed state or has no report yet.
   */
  protected function failureReportUrl(FlatBundleInterface $bundle): ?Url {
    $status = $bundle->getStatus();
    if (!in_array($status, [FlatBundle::STATUS_FAILED, FlatBundle::STATUS_ARCHIVE_FAILED], TRUE)) {
      return NULL;
    }
    $action = $status === FlatBundle::STATUS_FAILED ? 'Validation' : 'Archiving';
    $title = FlatReport::workflowTitle($bundle->label(), $action, FALSE);

    $ids = $this->dashboardEntityTypeManager->getStorage('flat_report')
      ->getQuery()
      ->condition('uid', $this->currentUser()->id())
      ->condition('title', $title)
      ->sort('created', 'DESC')
      ->range(0, 1)
      ->accessCheck(TRUE)
      ->execute();

    if (empty($ids)) {
      return NULL;
    }
    $report = $this->dashboardEntityTypeManager->getStorage('flat_report')->load(reset($ids));
    return $report?->toUrl('canonical');
  }

  /**
   * Returns TRUE when a bundle has an attached metadata file.
   */
  protected function metadataAvailable(FlatBundleInterface $bundle): bool {
    return !$bundle->get('flat_cmdi_file')->isEmpty();
  }

  /**
   * Returns a user-facing workflow status label.
   */
  protected function statusLabel(?string $status): string {
    return match ($status) {
      FlatBundle::STATUS_OPEN => (string) $this->t('Open'),
      FlatBundle::STATUS_VALID => (string) $this->t('Valid'),
      FlatBundle::STATUS_FAILED => (string) $this->t('Validation failed'),
      FlatBundle::STATUS_ARCHIVE_FAILED => (string) $this->t('Archiving failed'),
      FlatBundle::STATUS_VALIDATING => (string) $this->t('Validating'),
      FlatBundle::STATUS_ARCHIVING,
      FlatBundle::STATUS_PROCESSING => (string) $this->t('Archiving'),
      FlatBundle::STATUS_ARCHIVED => (string) $this->t('Archived'),
      default => $status ? ucfirst(str_replace('_', ' ', $status)) : (string) $this->t('Unknown'),
    };
  }

  /**
   * Returns the workflow actions currently available for a dashboard row.
   *
   * @return string[]
   *   Action machine names used by the batch-action selector.
   */
  protected function eligibleActions(FlatBundleInterface $bundle, bool $metadata_available): array {
    $status = $bundle->getStatus();
    $actions = [];
    if ($status === FlatBundle::STATUS_OPEN && $metadata_available) {
      $actions[] = 'validate';
    }
    if (in_array($status, [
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
