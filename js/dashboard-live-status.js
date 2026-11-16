(function (Drupal, drupalSettings, once) {
  'use strict';

  var REFRESH_INTERVAL = 2000;

  function noCacheUrl(url) {
    return url + (url.indexOf('?') === -1 ? '?' : '&') + 't=' + Date.now();
  }

  function fetchJson(url, failureMessage) {
    return fetch(noCacheUrl(url), {
      cache: 'no-store',
      credentials: 'same-origin',
      headers: {
        'Cache-Control': 'no-cache',
        'X-Requested-With': 'XMLHttpRequest'
      }
    }).then(function (response) {
      if (!response.ok) {
        throw new Error(failureMessage + ' with status ' + response.status);
      }
      return response.json();
    });
  }

  function statusLabel(status) {
    var labelsByStatus = {
      open: Drupal.t('Open'),
      valid: Drupal.t('Valid'),
      failed: Drupal.t('Validation failed'),
      archive_failed: Drupal.t('Archiving failed'),
      validating: Drupal.t('Validating'),
      archiving: Drupal.t('Archiving'),
      processing: Drupal.t('Archiving'),
      archived: Drupal.t('Archived')
    };
    if (labelsByStatus[status]) {
      return labelsByStatus[status];
    }
    if (status) {
      return status.replace(/_/g, ' ').replace(/\b\w/g, function (letter) {
        return letter.toUpperCase();
      });
    }
    return Drupal.t('Unknown');
  }

  function eligibleActions(status, metadataAvailable) {
    var actions = [];
    if (status === 'open' && metadataAvailable) {
      actions.push('validate');
    }
    if (['validating', 'failed', 'archive_failed', 'valid', 'archiving', 'processing'].indexOf(status) !== -1) {
      actions.push('reopen');
    }
    if (['valid', 'archive_failed'].indexOf(status) !== -1) {
      actions.push('archive');
    }
    return actions;
  }

  function refreshBundleStatuses(dashboard, statusUrl) {
    return fetchJson(statusUrl, 'Dashboard status request failed').then(function (data) {
      var statuses = data.statuses || {};
      var stillPending = false;
      dashboard.querySelectorAll('a[href*="/bundle/"]').forEach(function (link) {
        var match = link.getAttribute('href').match(/\/bundle\/(\d+)/);
        var row = link.closest('tr');
        if (!match || !row) {
          return;
        }
        var id = match[1];
        if (!Object.prototype.hasOwnProperty.call(statuses, id)) {
          row.remove();
          return;
        }

        var entry = statuses[id];
        var status = typeof entry === 'string' ? entry : entry.status;
        if (!status) {
          return;
        }
        status = String(status).toLowerCase();

        var currentLabel = row.dataset.flatDepositStatusLabel || '';
        var metadataAvailable = typeof entry === 'string'
          ? row.dataset.flatDepositMetadataLabel === Drupal.t('Yes')
          : Boolean(entry.metadata_available);
        if (typeof entry !== 'string' && typeof entry.metadata_available === 'undefined') {
          metadataAvailable = row.dataset.flatDepositMetadataLabel === Drupal.t('Yes') || entry.metadata_label === Drupal.t('Yes');
        }
        var serverLabel = typeof entry === 'string' ? '' : (entry.label || '');
        var label = serverLabel && serverLabel !== Drupal.t('Unknown')
          ? serverLabel
          : statusLabel(status);
        if (label === Drupal.t('Unknown') && currentLabel && currentLabel !== Drupal.t('Unknown')) {
          label = currentLabel;
        }
        var metadataLabel = typeof entry === 'string'
          ? (row.dataset.flatDepositMetadataLabel || '')
          : (entry.metadata_label || (metadataAvailable ? Drupal.t('Yes') : Drupal.t('No')));
        var actions = typeof entry === 'string'
          ? eligibleActions(status, metadataAvailable)
          : (entry.eligible_actions || eligibleActions(status, metadataAvailable));

        row.dataset.flatDepositStatus = status;
        row.dataset.flatDepositEligibleActions = actions.join(' ');
        row.dataset.flatDepositStatusLabel = label;
        row.dataset.flatDepositMetadataLabel = metadataLabel;
        var statusCell = row.querySelector('.views-field-flat-bundle-status');
        if (statusCell) {
          var reportUrl = typeof entry === 'string' ? null : (entry.report_url || null);
          if (reportUrl) {
            var link = document.createElement('a');
            link.href = reportUrl;
            link.textContent = label;
            statusCell.replaceChildren(link);
          } else {
            statusCell.textContent = label;
          }
        }
        var metadataCell = row.querySelector('.views-field-flat-bundle-metadata');
        if (metadataCell && metadataLabel) {
          metadataCell.textContent = metadataLabel;
        }
        if (status === 'validating' || status === 'archiving' || status === 'processing') {
          stillPending = true;
        }
      });

      var batchForm = dashboard.querySelector('.flat-deposit-bundles-batch-actions-form');
      if (batchForm) {
        batchForm.dispatchEvent(new CustomEvent('flatDepositBundleStatusesUpdated'));
      }

      if (!stillPending) {
        dashboard.removeAttribute('data-flat-deposit-dashboard-refresh');
      }
    });
  }

  function refreshReports(dashboard, reportsUrl) {
    return fetchJson(reportsUrl, 'Dashboard reports request failed').then(function (data) {
      var current = dashboard.querySelector('.flat-deposit-dashboard__reports');
      if (!current || !data.html) {
        return;
      }
      if (current.classList.contains('flat-deposit-dashboard__reports--detail-open')) {
        return;
      }

      var signature = data.signature || '';
      if (current.getAttribute('data-flat-deposit-reports-signature') === signature) {
        return;
      }

      var wrapper = document.createElement('div');
      wrapper.innerHTML = data.html;
      var replacement = wrapper.firstElementChild;
      if (!replacement) {
        return;
      }

      current.replaceWith(replacement);
      Drupal.attachBehaviors(replacement);
    });
  }

  Drupal.behaviors.flatDepositDashboardLiveStatus = {
    attach: function (context) {
      once('flat-deposit-dashboard-live-status-v3', '.flat-deposit-dashboard', context).forEach(function (dashboard) {
        var refreshInProgress = false;
        var refreshAgain = false;
        var refresh = function () {
          if (!dashboard.isConnected) {
            window.clearInterval(timer);
            return;
          }
          if (refreshInProgress) {
            refreshAgain = true;
            return;
          }
          if (document.hidden) return;

          var bundlesPanel = dashboard.querySelector('[data-dashboard-panel="bundles"]');
          var reportsPanel = dashboard.querySelector('[data-dashboard-panel="reports"]');
          var statusUrl = dashboard.getAttribute('data-flat-deposit-status-url');
          var reportsUrl = dashboard.getAttribute('data-flat-deposit-reports-url');
          var hasPendingBundles = dashboard.hasAttribute('data-flat-deposit-dashboard-refresh');
          // A dashboard can be inserted by flat_browser after the bundle has
          // been queued, before its pending marker is available in the
          // rendered fragment. Keep the visible bundles panel live instead
          // of relying on that one-time marker; otherwise it never observes
          // the transition from validating to valid.
          var refreshStatuses = statusUrl && bundlesPanel;
          var refreshReportList = reportsUrl && (
            hasPendingBundles ||
            (reportsPanel && reportsPanel.classList.contains('active'))
          );

          if (!refreshStatuses && !refreshReportList) {
            return;
          }

          refreshInProgress = true;
          var requests = [];
          if (refreshStatuses) {
            requests.push(refreshBundleStatuses(dashboard, statusUrl));
          }
          if (refreshReportList) {
            requests.push(refreshReports(dashboard, reportsUrl));
          }

          Promise.all(requests).catch(function (error) {
            console.warn('FLAT dashboard live refresh failed:', error);
          }).finally(function () {
            refreshInProgress = false;
            if (refreshAgain) {
              refreshAgain = false;
              refresh();
            }
          });
        };
        refresh();
        var timer;
        if (drupalSettings.flatBrowserPush) {
          var wake = function (event) {
            if (!dashboard.isConnected) {
              window.removeEventListener('flatBrowserNotification', wake);
              return;
            }
            if (event.detail.type === 'bundle.status' || event.detail.type === 'archive.ready') refresh();
          };
          window.addEventListener('flatBrowserNotification', wake);
          // A tab hidden when the event arrived needs one snapshot on return.
          document.addEventListener('visibilitychange', function visible() {
            if (!dashboard.isConnected) document.removeEventListener('visibilitychange', visible);
            else if (!document.hidden) refresh();
          });
        }
        else timer = window.setInterval(refresh, REFRESH_INTERVAL);
      });
    }
  };
})(Drupal, drupalSettings, once);
