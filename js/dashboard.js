(function (Drupal, once) {
  'use strict';

  Drupal.behaviors.flatDepositDashboardTabs = {
    attach: function (context) {
      once('flat-deposit-dashboard-tabs', '.flat-deposit-dashboard', context).forEach(function (dashboard) {
        var tabs = dashboard.querySelectorAll('[data-dashboard-tab]');
        var panels = dashboard.querySelectorAll('[data-dashboard-panel]');

        function activate(name) {
          tabs.forEach(function (tab) {
            var active = tab.dataset.dashboardTab === name;
            tab.classList.toggle('active', active);
            tab.setAttribute('aria-selected', active ? 'true' : 'false');
          });
          panels.forEach(function (panel) {
            panel.classList.toggle('active', panel.dataset.dashboardPanel === name);
          });
        }

        tabs.forEach(function (tab) {
          tab.addEventListener('click', function () {
            activate(tab.dataset.dashboardTab);
          });
        });
      });

      once('flat-deposit-dashboard-batch-actions', '.flat-deposit-bundles-batch-actions-form', context).forEach(function (form) {
        var actionSelect = form.querySelector('.flat-deposit-dashboard__batch-action-select');
        var applyButton = form.querySelector('.flat-deposit-dashboard__batch-actions input[type="submit"], .flat-deposit-dashboard__batch-actions button[type="submit"]');
        var table = form.querySelector('.flat-deposit-dashboard__bundles-table');

        if (!actionSelect || !table) {
          return;
        }

        function updateEligibility() {
          var action = actionSelect.value;
          var eligibleCount = 0;

          table.querySelectorAll('tbody tr[data-flat-deposit-bundle-id]').forEach(function (row) {
            var checkbox = row.querySelector('input[type="checkbox"]');
            if (!checkbox) {
              return;
            }

            var eligibleActions = (row.dataset.flatDepositEligibleActions || '').split(/\s+/).filter(Boolean);
            var eligible = Boolean(action) && eligibleActions.indexOf(action) !== -1;
            var status = row.dataset.flatDepositStatusLabel || '';
            checkbox.disabled = !eligible;
            row.classList.toggle('flat-deposit-dashboard__row--ineligible', Boolean(action) && !eligible);

            if (eligible) {
              eligibleCount += 1;
              checkbox.removeAttribute('title');
              row.removeAttribute('title');
            }
            else {
              checkbox.checked = false;
              row.classList.remove('selected');
              var reason = action
                ? Drupal.t('This action is not available while the bundle status is @status.', {'@status': status})
                : Drupal.t('Choose an action before selecting bundles.');
              checkbox.title = reason;
              row.title = reason;
            }
          });

          if (applyButton) {
            applyButton.disabled = !action || eligibleCount === 0;
          }

          var selectAll = table.querySelector('thead input[type="checkbox"]');
          if (selectAll) {
            selectAll.checked = false;
            selectAll.disabled = !action || eligibleCount === 0;
          }
        }

        var selectAll = table.querySelector('thead input[type="checkbox"]');
        if (selectAll) {
          selectAll.addEventListener('click', function (event) {
            // Core tableselect captures the initially enabled checkbox set.
            // Stop its delegated handler so changing the action cannot cause
            // it to select rows that are currently disabled.
            event.stopPropagation();
            table.querySelectorAll('tbody input[type="checkbox"]:not(:disabled)').forEach(function (checkbox) {
              checkbox.checked = selectAll.checked;
              checkbox.closest('tr').classList.toggle('selected', selectAll.checked);
              checkbox.dispatchEvent(new Event('change', {bubbles: true}));
            });
          });
        }

        actionSelect.addEventListener('change', updateEligibility);
        form.addEventListener('flatDepositBundleStatusesUpdated', updateEligibility);
        updateEligibility();
      });

      once('flat-deposit-report-pane-link', 'a.flat-deposit-report-pane-link', context).forEach(function (link) {
        link.addEventListener('click', function (event) {
          var wrapper = link.closest('.collection-browser-wrapper');
          if (!wrapper || !Drupal.flatBrowser || typeof Drupal.flatBrowser.ajaxLoad !== 'function') {
            return;
          }

          event.preventDefault();
          var url = new URL(link.href, window.location.origin);
          url.searchParams.set('cb_view', 'report');
          url.searchParams.set('ajax_flat_browser', '1');
          var nodeMatch = url.pathname.match(/\/node\/(\d+)\//);
          var nodeId = nodeMatch ? nodeMatch[1] : wrapper.dataset.collectionId;
          Drupal.flatBrowser.ajaxLoad(url.toString(), 'browse', nodeId, false, 'report', wrapper);
          window.history.pushState({nodeId: nodeId, cb_view: 'report'}, '', link.href);
        });
      });

    }
  };
})(Drupal, once);
