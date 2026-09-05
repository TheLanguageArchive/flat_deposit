(function (Drupal, once) {
  'use strict';

  Drupal.behaviors.flatDepositBundleFormMessages = {
    attach: function (context) {
      once('flat-deposit-bundle-form-messages', '.flat_bundle_form_wrapper', context).forEach(function (wrapper) {
        var browser = wrapper.closest('.collection-browser-wrapper');
        if (!browser) {
          return;
        }

        var slot = browser.querySelector('.collection-browser-messages');
        if (!slot) {
          var main = browser.querySelector('.collection-browser-main');
          if (!main) {
            return;
          }
          slot = document.createElement('div');
          slot.className = 'collection-browser-messages';
          main.insertBefore(slot, main.firstChild);
        }

        var messages = wrapper.querySelectorAll('[data-drupal-messages], [data-drupal-messages-fallback], .messages[role="alert"], .messages--error, .alert-danger[role="alert"]');
        if (!messages.length) {
          return;
        }

        slot.innerHTML = '';
        messages.forEach(function (message) {
          if ((message.innerText || message.textContent || '').trim() === '') {
            return;
          }
          slot.appendChild(message);
        });
      });
    }
  };
})(Drupal, once);
