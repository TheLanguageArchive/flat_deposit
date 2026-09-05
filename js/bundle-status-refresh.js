(function (Drupal, once) {
  'use strict';

  var REFRESH_INTERVAL = 5000;

  Drupal.AjaxCommands.prototype.flatDepositOpenDashboard = function (ajax, response) {
    var wrapper = document.querySelector('.collection-browser-wrapper');
    var parentId = response.parentId;
    var dashboardUrl = response.dashboardUrl || '/dashboard';
    var depositQueued = response.depositQueued || '';
    var depositNotice = response.depositNotice || '';
    var depositNoticeLabel = response.depositNoticeLabel || '';

    if (wrapper && Drupal.flatBrowser && typeof Drupal.flatBrowser.ajaxLoad === 'function') {
      var ajaxUrl = '/node-browser/ajax/' + encodeURIComponent(parentId) + '?cb_view=dashboard&ajax_collection_browser=1';
      if (depositQueued) {
        ajaxUrl += '&deposit_queued=' + encodeURIComponent(depositQueued);
      }
      if (depositNotice) {
        ajaxUrl += '&deposit_notice=' + encodeURIComponent(depositNotice);
        ajaxUrl += '&deposit_notice_label=' + encodeURIComponent(depositNoticeLabel);
      }
      Drupal.flatBrowser.ajaxLoad(
        ajaxUrl,
        'browse',
        parentId,
        false,
        'dashboard',
        wrapper
      );
      window.history.replaceState({nodeId: parentId, cb_view: 'dashboard'}, '', dashboardUrl);
    }
    else {
      if (depositQueued) {
        var url = new URL(dashboardUrl, window.location.origin);
        url.searchParams.set('deposit_queued', depositQueued);
        dashboardUrl = url.toString();
      }
      if (depositNotice) {
        var noticeUrl = new URL(dashboardUrl, window.location.origin);
        noticeUrl.searchParams.set('deposit_notice', depositNotice);
        noticeUrl.searchParams.set('deposit_notice_label', depositNoticeLabel);
        dashboardUrl = noticeUrl.toString();
      }
      window.location.assign(dashboardUrl);
    }
  };

  Drupal.AjaxCommands.prototype.flatDepositRefreshHierarchy = function (ajax, response) {
    scheduleHierarchyRefresh(
      response.nodeId || (Drupal.flatBrowser && Drupal.flatBrowser.currentNodeId) || 'root',
      response.expectedLabel || '',
      response.redirectUrl || ''
    );
  };

  // Metadata forms are rendered in the main pane while the navigation tree
  // lives in the sidebar. Poll its data endpoint invisibly until Solr has
  // indexed the submitted label, then redraw the visible tree once.
  var hierarchyRefreshesInProgress = {};

  function scheduleHierarchyRefresh(nodeId, expectedLabel, redirectUrl, knownParentId) {
    var wrapper = document.querySelector('.collection-browser-wrapper');
    if (!Drupal.flatBrowser || typeof Drupal.flatBrowser.refreshHierarchy !== 'function') {
      return;
    }

    expectedLabel = expectedLabel.trim();
    var refreshKey = String(nodeId) + ':' + expectedLabel;
    if (hierarchyRefreshesInProgress[refreshKey]) {
      if (redirectUrl) {
        hierarchyRefreshesInProgress[refreshKey].redirectUrl = redirectUrl;
      }
      return;
    }
    var refreshState = {redirectUrl: redirectUrl || ''};
    hierarchyRefreshesInProgress[refreshKey] = refreshState;

    var completed = false;
    var nodeLabel = document.querySelector('.tree-node-label[data-node-id="' + CSS.escape(String(nodeId)) + '"]');
    var parentId = knownParentId || (nodeLabel ? nodeLabel.getAttribute('data-pid') : null);
    if (!parentId && nodeLabel) {
      var parentChildren = nodeLabel.closest('.tree-children');
      var parentNodeLabel = parentChildren && parentChildren.parentElement
        ? parentChildren.parentElement.querySelector(':scope > .tree-node-label')
        : null;
      parentId = parentNodeLabel ? parentNodeLabel.getAttribute('data-node-id') : null;
    }

    function finish() {
      completed = true;
      delete hierarchyRefreshesInProgress[refreshKey];
    }

    function refreshVisibleTree() {
      return Drupal.flatBrowser.refreshHierarchy({
        refresh_hierarchy: true,
        node_id: nodeId,
        force_nocache: true
      }, wrapper);
    }

    function refreshCurrentBreadcrumb() {
      var tree = document.querySelector('.flat-node-browser-tree');
      var currentNodeId = (tree && tree.getAttribute('data-current-node'))
        || (drupalSettings.flatBrowser && drupalSettings.flatBrowser.currentNodeId)
        || null;
      if (String(nodeId) !== String(currentNodeId)) {
        return;
      }
      var currentBreadcrumb = document.querySelector('.collection-browser-breadcrumb li.current');
      if (currentBreadcrumb) {
        currentBreadcrumb.textContent = expectedLabel;
      }
    }

    function redirectToNodeView() {
      if (refreshState.redirectUrl) {
        window.location.assign(refreshState.redirectUrl);
      }
    }

    function indexedLabelIsReady() {
      var childrenNodeId = parentId || 'root';
      var url = '/node-browser/children/' + encodeURIComponent(childrenNodeId) + '?nocache=1&t=' + Date.now();
      return fetch(url, {headers: {'X-Requested-With': 'XMLHttpRequest'}})
        .then(function (response) {
          if (!response.ok) {
            throw new Error('Tree index check failed');
          }
          return response.json();
        })
        .then(function (data) {
          var nodes = data.nodes || data;
          // Accept both the standard array and the keyed batch response.
          if (!Array.isArray(nodes) && nodes && typeof nodes === 'object') {
            nodes = Object.values(nodes).flat();
          }
          return Array.isArray(nodes) && nodes.some(function (item) {
            return String(item.id) === String(nodeId) && item.label === expectedLabel;
          });
        });
    }

    if (!expectedLabel) {
      window.setTimeout(function () {
        refreshVisibleTree();
        redirectToNodeView();
        finish();
      }, 1000);
      return;
    }

    function pollForIndexedLabel(delay) {
      window.setTimeout(function () {
        if (completed || !wrapper || !wrapper.isConnected) {
          if (!completed) {
            finish();
          }
          return;
        }
        indexedLabelIsReady().then(function (ready) {
          if (ready) {
            refreshVisibleTree();
            refreshCurrentBreadcrumb();
            redirectToNodeView();
            finish();
          }
          else {
            pollForIndexedLabel(Math.min(Math.round(delay * 1.5), 2000));
          }
        }).catch(function () {
          pollForIndexedLabel(Math.min(Math.round(delay * 1.5), 2000));
        });
      }, delay);
    }

    pollForIndexedLabel(500);
  }

  Drupal.behaviors.flatDepositMetadataTreeRefresh = {
    attach: function (context) {
      once(
        'flat-deposit-metadata-tree-refresh',
        'form.flat-bundle-update-cmdi-form, form.flat-collection-update-form',
        context
      ).forEach(function (form) {
        var submitButton = form.querySelector('input[type="submit"][name="submit"], button[type="submit"][name="submit"]');
        if (!submitButton) {
          return;
        }

        // Drupal's AJAX submit buttons use mousedown and can replace the form
        // before click or submit listeners run. Capture the event before the
        // core handler starts its request.
        submitButton.addEventListener('mousedown', function () {
          var nodeMatch = form.action.match(/\/node\/(\d+)\//);
          var titleField = form.querySelector('[name="template_container[elements][title_field][0]"]');
          var nodeId = nodeMatch ? nodeMatch[1] : null;
          var expectedLabel = titleField ? titleField.value : '';

          // Drupal's own AJAX handler has already received the submit event
          // when this timer runs. This fallback is intentionally independent
          // of its returned commands, which can be replaced by the form's
          // callback response.
          window.setTimeout(function () {
            scheduleHierarchyRefresh(nodeId, expectedLabel, '');
          }, 500);
        }, true);
      });
    }
  };

  Drupal.behaviors.flatDepositRedirectedMetadataTreeRefresh = {
    attach: function (context) {
      once('flat-deposit-redirected-metadata-tree-refresh', 'html', context).forEach(function () {
        var currentUrl = new URL(window.location.href);
        var nodeId = currentUrl.searchParams.get('flat_deposit_poll_node');
        var parentId = currentUrl.searchParams.get('flat_deposit_poll_parent');
        var expectedLabel = currentUrl.searchParams.get('flat_deposit_poll_label');
        if (!nodeId || !expectedLabel) {
          return;
        }

        scheduleHierarchyRefresh(nodeId, expectedLabel, '', parentId || 'root');

        currentUrl.searchParams.delete('flat_deposit_poll_node');
        currentUrl.searchParams.delete('flat_deposit_poll_parent');
        currentUrl.searchParams.delete('flat_deposit_poll_label');
        window.history.replaceState(window.history.state, '', currentUrl.toString());
      });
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
            url.searchParams.set('ajax_collection_browser', '1');
            url.searchParams.set('t', Date.now());

            fetch(url.toString(), {
              credentials: 'same-origin',
              headers: {'X-Requested-With': 'XMLHttpRequest'}
            }).then(function (response) {
              if (response.status === 403 || response.status === 404) {
                if (wrapper && Drupal.flatBrowser && typeof Drupal.flatBrowser.ajaxLoad === 'function') {
                  window.clearInterval(timer);
                  Drupal.flatBrowser.ajaxLoad(
                    '/node-browser/ajax/' + encodeURIComponent(parentId) + '?cb_view=dashboard&ajax_collection_browser=1&deposit_archived=1',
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
                  archivedUrl.searchParams.set('deposit_archived', '1');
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
