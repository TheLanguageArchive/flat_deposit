(function ($, Drupal, once) {
  'use strict';

  const nameRole = 'flat-lang-autocomplete';
  const codeRole = 'flat-lang-autocomplete-destination';
  const selector = `input.form-autocomplete[data-role="${nameRole}"], input.form-autocomplete[data-role="${codeRole}"]`;

  Drupal.behaviors.flatDepositLanguageAutocomplete = {
    attach(context) {
      once('flat-deposit-language-autocomplete', selector, context).forEach((input) => {
        // Core initializes the widget first. Each CMDI field holds one value.
        $(input).autocomplete('option', 'select', (event, { item }) => {
          input.value = item.value;

          const row = input.closest('fieldset');
          const isName = input.dataset.role === nameRole;
          const pairedRole = isName ? codeRole : nameRole;
          const pairedInput = row && Array.from(row.querySelectorAll(`input[data-role="${pairedRole}"]`))
            .find((candidate) => candidate.closest('fieldset') === row);
          if (pairedInput) {
            pairedInput.value = isName ? item.code : item.name;
            pairedInput.dispatchEvent(new Event('change', { bubbles: true }));
          }

          // Skip Drupal's default comma-separated selection handler.
          return false;
        });
      });
    },
  };
})(jQuery, Drupal, once);
