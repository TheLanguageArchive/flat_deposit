(function (Drupal, once) {
  'use strict';

  var REFRESH_INTERVAL = 5000;

  Drupal.AjaxCommands.prototype.flatDepositOpenDashboard = function (ajax, response) {
    var wrapper = document.querySelector('.collection-browser-wrapper');
    var parentId = response.parentId;
    var dashboardUrl = response.dashboardUrl || '/dashboard';

    if (wrapper && Drupal.flatBrowser && typeof Drupal.flatBrowser.ajaxLoad === 'function') {
      Drupal.flatBrowser.ajaxLoad(
        '/node-browser/ajax/' + encodeURIComponent(parentId) + '?cb_view=dashboard&ajax_flat_browser=1',
        'browse',
        parentId,
        false,
        'dashboard',
        wrapper
      );
      window.history.replaceState({nodeId: parentId, cb_view: 'dashboard'}, '', dashboardUrl);
    }
    else {
      window.location.assign(dashboardUrl);
    }
  };

  Drupal.behaviors.flatDepositBundleStatusRefresh = {
    attach: function (context) {
      once('flat-deposit-bundle-status-refresh', '[data-flat-deposit-bundle-refresh]', context).forEach(function (form) {
        var refreshInProgress = false;
        var timer = window.setInterval(function () {
          if (!form.isConnected) {
            window.clearInterval(timer);
            return;
          }

          if (refreshInProgress || document.hidden || document.body.classList.contains('ajax-loading')) {
            return;
          }

          var refreshUrl = form.getAttribute('data-flat-deposit-bundle-refresh-url');
          var parentId = form.getAttribute('data-flat-deposit-bundle-parent-id');
          var dashboardUrl = form.getAttribute('data-flat-deposit-dashboard-url') || '/dashboard';
          var wrapper = form.closest('.collection-browser-wrapper');

          if (wrapper && refreshUrl && Drupal.flatBrowser && typeof Drupal.flatBrowser.ajaxLoad === 'function') {
            refreshInProgress = true;
            var url = new URL(refreshUrl, window.location.origin);
            url.searchParams.set('cb_view', 'bundle');
            url.searchParams.set('ajax_flat_browser', '1');
            url.searchParams.set('t', Date.now());

            fetch(url.toString(), {
              credentials: 'same-origin',
              headers: {'X-Requested-With': 'XMLHttpRequest'}
            }).then(function (response) {
              if (response.status === 403 || response.status === 404) {
                if (wrapper && Drupal.flatBrowser && typeof Drupal.flatBrowser.ajaxLoad === 'function') {
                  window.clearInterval(timer);
                  Drupal.flatBrowser.ajaxLoad(
                    '/node-browser/ajax/' + encodeURIComponent(parentId) + '?cb_view=dashboard&ajax_flat_browser=1&flat_deposit_archived=1',
                    'browse',
                    parentId,
                    false,
                    'dashboard',
                    wrapper
                  );
                  window.history.replaceState({nodeId: parentId, cb_view: 'dashboard'}, '', dashboardUrl);
                }
                else {
                  var archivedUrl = new URL(dashboardUrl, window.location.origin);
                  archivedUrl.searchParams.set('flat_deposit_archived', '1');
                  window.location.assign(archivedUrl.toString());
                }
                return null;
              }
              if (!response.ok) {
                throw new Error('Bundle refresh failed with status ' + response.status);
              }
              return response.json();
            }).then(function (data) {
              if (!data || !form.isConnected) {
                return;
              }
              return Drupal.flatBrowser.loadDynamicAssets(data.assets).then(function () {
                var requestNum = ++Drupal.flatBrowser.lastRequestNum;
                Drupal.flatBrowser.renderAjaxData(data, 'browse', parentId, false, 'bundle', requestNum, wrapper);
              });
            }).catch(function (error) {
              // A transient refresh failure should not interrupt processing;
              // the next five-second tick will try again.
              console.warn('FLAT bundle status refresh failed:', error);
            }).finally(function () {
              refreshInProgress = false;
            });
          }
          else {
            window.location.reload();
          }
        }, REFRESH_INTERVAL);
      });
    }
  };
})(Drupal, once);
