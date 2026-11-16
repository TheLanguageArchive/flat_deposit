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
          var topSection = main.querySelector('.fb-top-section');
          main.insertBefore(slot, topSection ? topSection.nextSibling : main.firstChild);
        }

        var messages = wrapper.querySelectorAll('[data-drupal-messages], [data-drupal-messages-fallback]');
        if (!messages.length) {
          messages = wrapper.querySelectorAll('.messages[role], .alert[role]');
        }
        if (!messages.length) {
          return;
        }

        slot.innerHTML = '';
        messages.forEach(function (message) {
          if (!message.hasAttribute('data-drupal-messages') && !message.hasAttribute('data-drupal-messages-fallback') && (message.innerText || message.textContent || '').trim() === '') {
            return;
          }
          slot.appendChild(message);
        });
      });
    }
  };
})(Drupal, once);
