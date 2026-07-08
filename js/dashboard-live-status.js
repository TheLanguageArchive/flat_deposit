(function (Drupal, once) {
  'use strict';

  var REFRESH_INTERVAL = 2000;

  Drupal.behaviors.flatDepositDashboardLiveStatus = {
    attach: function (context) {
      once('flat-deposit-dashboard-live-status-v2', '[data-flat-deposit-dashboard-refresh]', context).forEach(function (dashboard) {
        var refreshInProgress = false;
        var timer = window.setInterval(function () {
          if (!dashboard.isConnected) {
            window.clearInterval(timer);
            return;
          }
          if (refreshInProgress || document.hidden) {
            return;
          }

          var bundlesPanel = dashboard.querySelector('[data-dashboard-panel="bundles"]');
          var statusUrl = dashboard.getAttribute('data-flat-deposit-status-url');
          if (!statusUrl || !bundlesPanel || !bundlesPanel.classList.contains('active')) {
            return;
          }

          refreshInProgress = true;
          fetch(statusUrl + (statusUrl.indexOf('?') === -1 ? '?' : '&') + 't=' + Date.now(), {
            cache: 'no-store',
            credentials: 'same-origin',
            headers: {
              'Cache-Control': 'no-cache',
              'X-Requested-With': 'XMLHttpRequest'
            }
          }).then(function (response) {
            if (!response.ok) {
              throw new Error('Dashboard status request failed with status ' + response.status);
            }
            return response.json();
          }).then(function (data) {
            var statuses = data.statuses || {};
            var stillPending = false;
            var actionsByStatus = {
              open: 'validate',
              failed: 'validate reopen',
              archive_failed: 'reopen archive',
              validating: 'reopen',
              valid: 'reopen archive',
              processing: '',
              archived: ''
            };
            var labelsByStatus = {
              open: Drupal.t('Open'),
              failed: Drupal.t('Validation failed'),
              archive_failed: Drupal.t('Archiving failed'),
              validating: Drupal.t('Validation in progress'),
              valid: Drupal.t('Valid'),
              processing: Drupal.t('Processing'),
              archived: Drupal.t('Archived')
            };

            dashboard.querySelectorAll('a[href*="/flat-bundle/"]').forEach(function (link) {
              var match = link.getAttribute('href').match(/\/flat-bundle\/(\d+)/);
              var row = link.closest('tr');
              if (!match || !row) {
                return;
              }
              var id = match[1];
              if (!Object.prototype.hasOwnProperty.call(statuses, id)) {
                row.remove();
                return;
              }

              var status = statuses[id];
              var statusLabel = labelsByStatus[status] || Drupal.t('Unknown');
              row.dataset.flatDepositEligibleActions = actionsByStatus[status] || '';
              row.dataset.flatDepositStatusLabel = statusLabel;
              var statusCell = row.querySelector('.views-field-flat-bundle-status');
              if (statusCell) {
                statusCell.textContent = statusLabel;
              }
              if (status === 'validating' || status === 'processing') {
                stillPending = true;
              }
            });

            var batchForm = dashboard.querySelector('.flat-deposit-bundles-batch-actions-form');
            if (batchForm) {
              batchForm.dispatchEvent(new CustomEvent('flatDepositBundleStatusesUpdated'));
            }

            if (!stillPending) {
              window.clearInterval(timer);
              dashboard.removeAttribute('data-flat-deposit-dashboard-refresh');
            }
          }).catch(function (error) {
            console.warn('FLAT dashboard live status failed:', error);
          }).finally(function () {
            refreshInProgress = false;
          });
        }, REFRESH_INTERVAL);
      });
    }
  };
})(Drupal, once);
