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
    }
  };
})(Drupal, once);
