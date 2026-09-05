(function (Drupal, once) {
  'use strict';

  Drupal.behaviors.flatDepositResourceSort = {
    attach: function (context) {
      once('flat-deposit-resource-sort', '.flat-deposit-update-resources-table', context).forEach(function (table) {
        var body = table.tBodies[0];
        if (!body) {
          return;
        }

        var buttons = table.querySelectorAll('.flat-deposit-table-sort');
        var sortRows = function (column, direction) {
          var rows = Array.prototype.slice.call(body.rows);
          rows.sort(function (first, second) {
            var firstValue = (first.cells[column].textContent || '').trim();
            var secondValue = (second.cells[column].textContent || '').trim();
            var comparison = firstValue.localeCompare(secondValue, undefined, {sensitivity: 'base'});
            return direction === 'ascending' ? comparison : -comparison;
          });
          rows.forEach(function (row) {
            body.appendChild(row);
          });
        };

        buttons.forEach(function (button) {
          button.addEventListener('click', function () {
            var column = Number(button.getAttribute('data-sort-column'));
            var direction = button.getAttribute('aria-sort') === 'ascending' ? 'descending' : 'ascending';
            buttons.forEach(function (otherButton) {
              otherButton.setAttribute('aria-sort', 'none');
            });
            button.setAttribute('aria-sort', direction);
            sortRows(column, direction);
          });
        });

        sortRows(0, 'ascending');
      });
    }
  };

  Drupal.behaviors.flatDepositPreviousAccessHelp = {
    attach: function (context) {
      once('flat-deposit-previous-access-help', '.flat-deposit-access-help', context).forEach(function (button) {
        button.addEventListener('click', function () {
          var content = document.getElementById(button.getAttribute('aria-controls'));
          if (!content) {
            return;
          }
          content.removeAttribute('hidden');
          if (!content.flatDepositHelpDialog) {
            content.flatDepositHelpDialog = Drupal.dialog(content, {
              title: Drupal.t('Previous version access'),
              width: 520,
              classes: {
                'ui-dialog': 'flat-deposit-access-help-modal'
              },
              close: function () {
                content.setAttribute('hidden', 'hidden');
              }
            });
          }
          content.flatDepositHelpDialog.showModal();
        });
      });

      once('flat-deposit-previous-access-help-overlay', 'body', context).forEach(function () {
        document.addEventListener('mousedown', function (event) {
          if (!event.target.closest || !event.target.closest('.ui-widget-overlay')) {
            return;
          }
          var content = document.querySelector('.ui-dialog.flat-deposit-access-help-modal .flat-deposit-access-help-dialog');
          if (content && content.flatDepositHelpDialog) {
            content.flatDepositHelpDialog.close();
          }
        }, true);
      });
    }
  };
}(Drupal, once));
