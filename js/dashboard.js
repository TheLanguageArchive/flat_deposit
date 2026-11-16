(function (Drupal, once) {
  'use strict';

  Drupal.behaviors.flatDepositReportDeleteConfirmation = {
    attach: function (context) {
      once('flat-deposit-report-delete-confirmation', 'form.flat-deposit-reports-actions-form', context).forEach(function (form) {
        form.addEventListener('submit', function (event) {
          var action = event.submitter && event.submitter.dataset.flatDepositReportDelete;
          var message;
          if (action === 'selected') {
            var count = form.querySelectorAll('tbody input[type="checkbox"]:checked').length;
            if (!count) { return; }
            message = Drupal.t('Delete the @count selected reports? This cannot be undone.', {'@count': count});
          }
          else if (action === 'all') {
            message = Drupal.t('Delete all your reports? This cannot be undone.');
          }
          else if (action === 'older') {
            message = Drupal.t('Delete all your reports older than two weeks? This cannot be undone.');
          }
          if (message && !window.confirm(message)) {
            event.preventDefault();
          }
        });
      });
    }
  };

  Drupal.behaviors.flatDepositDashboardTabs = {
    attach: function (context) {
      // The tab strip is deliberately moved outside the dashboard's AJAX
      // result subtree. When flat_browser replaces that subtree with another
      // task (selection, favourites, an object view, etc.), explicitly remove
      // the relocated strip. Waiting for another dashboard to be rendered only
      // cleans dashboard-to-dashboard navigation and leaves stale tabs behind.
      if (!document.querySelector('.flat-deposit-dashboard')) {
        document.querySelectorAll('.flat-deposit-dashboard-tabs--in-top').forEach(function (stale) {
          stale.remove();
        });
      }

      once('flat-deposit-dashboard-tabs', '.flat-deposit-dashboard', context).forEach(function (dashboard) {
        var tabs = dashboard.querySelectorAll('[data-dashboard-tab]');
        var panels = dashboard.querySelectorAll('[data-dashboard-panel]');

        // Relocate the tabs strip into the flat_browser top section so it
        // sits at the same level as the Browse/Search tabs on other views.
        // AJAX-swapping the dashboard leaves any previously relocated tabs
        // stranded in the top section, so drop them before moving the new set.
        var tabsContainer = dashboard.querySelector('.flat-deposit-dashboard-tabs');
        var topSection = document.querySelector('.fb-top-section');
        if (tabsContainer && topSection) {
          topSection.querySelectorAll('.flat-deposit-dashboard-tabs--in-top').forEach(function (stale) {
            if (stale !== tabsContainer) {
              stale.remove();
            }
          });
          if (tabsContainer.parentElement !== topSection) {
            topSection.appendChild(tabsContainer);
            tabsContainer.classList.add('flat-deposit-dashboard-tabs--in-top');
          }
        }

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
            var name = tab.dataset.dashboardTab;
            if (name === 'reports') {
              var reports = dashboard.querySelector('.flat-deposit-dashboard__reports');
              if (reports && reports.classList.contains('flat-deposit-dashboard__reports--detail-open')) {
                var list = reports.querySelector('.flat-deposit-dashboard__reports-list');
                var detail = reports.querySelector('.flat-deposit-dashboard__report-detail');
                reports.classList.remove('flat-deposit-dashboard__reports--detail-open');
                if (detail) {
                  detail.hidden = true;
                  detail.innerHTML = '';
                }
                if (list) {
                  list.hidden = false;
                }
              }
            }
            activate(name);
          });
        });
      });

      once('flat-deposit-dashboard-batch-actions', '.flat-deposit-bundles-batch-actions-form', context).forEach(function (form) {
        var actionSelect = form.querySelector('.flat-deposit-dashboard__batch-action-select');
        var applyButton = form.querySelector('.flat-deposit-dashboard__batch-actions input[type="submit"], .flat-deposit-dashboard__batch-actions button[type="submit"]');
        var table = form.querySelector('.flat-deposit-dashboard__bundles-table');
        var submitting = false;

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
            var rawStatus = row.dataset.flatDepositStatus || '';
            var status = row.dataset.flatDepositStatusLabel || '';
            var metadata = row.dataset.flatDepositMetadataLabel || '';
            checkbox.disabled = !eligible;
            row.classList.toggle('flat-deposit-dashboard__row--ineligible', Boolean(action) && !eligible);
            row.classList.toggle('flat-deposit-dashboard__row--eligible', Boolean(action) && eligible);
            checkbox.classList.toggle('flat-deposit-dashboard__selection--unavailable', Boolean(action) && !eligible);
            checkbox.classList.toggle('flat-deposit-dashboard__selection--available', Boolean(action) && eligible);

            if (eligible) {
              eligibleCount += 1;
              checkbox.removeAttribute('title');
            }
            else {
              checkbox.checked = false;
              row.classList.remove('selected');
              var reason = Drupal.t('Choose an action before selecting bundles.');
              if (action === 'validate' && status === Drupal.t('Open') && metadata === Drupal.t('No')) {
                reason = Drupal.t('This bundle needs metadata before it can be selected for validation.');
              }
              else if (action === 'validate' && rawStatus === 'valid') {
                reason = Drupal.t('This bundle has already been validated and is ready to archive.');
              }
              else if (action) {
                reason = Drupal.t('This action is not available while the bundle status is @status.', {'@status': status});
              }
              checkbox.title = reason;
            }
          });

          if (applyButton) {
            applyButton.disabled = submitting || !action || eligibleCount === 0;
          }

          var selectAll = table.querySelector('thead input[type="checkbox"]');
          if (selectAll) {
            selectAll.checked = false;
            selectAll.disabled = !action || eligibleCount === 0;
            selectAll.classList.toggle('flat-deposit-dashboard__selection--available', Boolean(action) && eligibleCount > 0);
            selectAll.classList.toggle('flat-deposit-dashboard__selection--unavailable', !action || eligibleCount === 0);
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

        // The dashboard is rendered inside the FLAT Browser shell. Drupal's
        // conventional #ajax form endpoint resolves through that shell rather
        // than the form AJAX controller, so its FormAjaxException cannot be
        // converted into an AjaxResponse. Submit through the browser's JSON
        // route instead, then redraw the pane with the returned dashboard.
        form.addEventListener('submit', function (event) {
          var wrapper = form.closest('.collection-browser-wrapper');
          if (!wrapper || !Drupal.flatBrowser) {
            // Standalone dashboards use the normal form POST and redirect.
            return;
          }
          event.preventDefault();
          if (!actionSelect.value || !applyButton || applyButton.disabled) {
            return;
          }

          var submitUrl = new URL(form.action || window.location.href, window.location.origin);
          submitUrl.searchParams.set('ajax_collection_browser', '1');
          submitUrl.searchParams.set('cb_view', 'dashboard');
          var formData = new FormData(form);
          if (applyButton.name) {
            formData.set(applyButton.name, applyButton.value || '1');
          }
          submitting = true;
          applyButton.disabled = true;
          var previousError = form.querySelector('[data-flat-deposit-batch-error]');
          if (previousError) { previousError.remove(); }

          fetch(submitUrl.toString(), {
            method: 'POST',
            body: formData,
            headers: {'X-Requested-With': 'XMLHttpRequest'},
          })
            .then(function (response) {
              if (!response.ok) {
                throw new Error('Dashboard action failed: ' + response.status);
              }
              return response.json();
            })
            .then(function (data) {
              return Drupal.flatBrowser.loadDynamicAssets(data.assets || {}).then(function () {
                Drupal.flatBrowser.renderAjaxData(data, 'browse', data.node_id, false, null, null, wrapper);
              });
            })
            .catch(function (error) {
              console.error('FLAT dashboard action error:', error);
              var message = document.createElement('div');
              message.className = 'messages messages--error';
              message.setAttribute('role', 'alert');
              message.setAttribute('data-flat-deposit-batch-error', '');
              message.textContent = Drupal.t('The bundle action could not be completed. Refresh the dashboard to check the bundle status before trying again.');
              form.prepend(message);
            })
            .finally(function () {
              submitting = false;
              if (form.isConnected) { updateEligibility(); }
            });
        });
        updateEligibility();
        // Core's tableselect behaviour and browser back/forward restoration
        // can run after this behaviour. Repeat the reset on the next frame and
        // after history restoration so the header control never claims that
        // all bundles have been selected when the form has just loaded.
        requestAnimationFrame(updateEligibility);
        window.setTimeout(updateEligibility, 0);
        window.addEventListener('pageshow', function (pageEvent) {
          if (pageEvent.persisted) {
            updateEligibility();
          }
        }, {once: true});
      });

      once('flat-deposit-report-pane-link', 'a.flat-deposit-report-pane-link', context).forEach(function (link) {
        link.addEventListener('click', function (event) {
          var reports = link.closest('.flat-deposit-dashboard__reports');
          if (!reports) {
            return;
          }

          event.preventDefault();
          event.stopImmediatePropagation();
          var list = reports.querySelector('.flat-deposit-dashboard__reports-list');
          var detail = reports.querySelector('.flat-deposit-dashboard__report-detail');
          var reportUrl = link.dataset.flatDepositReportUrl;
          if (!list || !detail || !reportUrl) {
            return;
          }

          // Any lingering status message (e.g. the "Deleted N report(s)"
          // notice from the previous submit) is unrelated to the report the
          // user is about to open — clear it before showing the detail.
          var messagesSlot = document.querySelector('.collection-browser-messages');
          if (messagesSlot) {
            messagesSlot.innerHTML = '';
          }

          reports.classList.add('flat-deposit-dashboard__reports--detail-open');
          list.hidden = true;
          detail.hidden = false;
          detail.innerHTML = '<p class="flat-deposit-dashboard__report-loading">' + Drupal.t('Loading report…') + '</p>';

          fetch(reportUrl + (reportUrl.indexOf('?') === -1 ? '?' : '&') + 't=' + Date.now(), {
            cache: 'no-store',
            credentials: 'same-origin',
            headers: {
              'Cache-Control': 'no-cache',
              'X-Requested-With': 'XMLHttpRequest'
            }
          }).then(function (response) {
            if (!response.ok) {
              throw new Error('Report request failed with status ' + response.status);
            }
            return response.json();
          }).then(function (data) {
            detail.innerHTML = data.html || '<p>' + Drupal.t('The report could not be loaded.') + '</p>';
            Drupal.attachBehaviors(detail);
          }).catch(function (error) {
            console.warn('FLAT dashboard report load failed:', error);
            detail.innerHTML = '<p class="messages messages--error">' + Drupal.t('The report could not be loaded. Please try again.') + '</p>';
          });
        }, true);
      });

      once('flat-deposit-report-back', '[data-flat-deposit-report-back]', context).forEach(function (button) {
        button.addEventListener('click', function () {
          var reports = button.closest('.flat-deposit-dashboard__reports');
          if (!reports) {
            return;
          }
          var list = reports.querySelector('.flat-deposit-dashboard__reports-list');
          var detail = reports.querySelector('.flat-deposit-dashboard__report-detail');
          if (!list || !detail) {
            return;
          }
          reports.classList.remove('flat-deposit-dashboard__reports--detail-open');
          detail.hidden = true;
          detail.innerHTML = '';
          list.hidden = false;
        });
      });

    }
  };
})(Drupal, once);
