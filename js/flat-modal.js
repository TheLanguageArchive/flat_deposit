(function ($, Drupal, drupalSettings) {

  // because of ajax, attach gets called a lot
  var FlatDepositModalAttached = false;

  var attach = function (context, settings) {

      // Drupal renders the real load selector with the fieldset inputs, while
      // the save control is rendered through the fieldset action template.
      // Keep the genuine AJAX select, but place its compact button immediately
      // beside the save button after every AJAX form replacement.
      $('[data-role^="flat-cmdi-presets-loadable-"]', context).each(function () {
        var select = $(this);
        var selectItem = select.closest('.js-form-item');
        var saveMenu = select.closest('fieldset').find('[data-role="open-flat-modal"]').first().closest('.dropdown');

        if (selectItem.length && saveMenu.length) {
          // Gin adds .form-select automatically. Its surface styling wins over
          // the compact Flat button treatment, but is not needed for the
          // native select's AJAX behaviour.
          select.removeClass('form-select');
          selectItem.detach().insertBefore(saveMenu).addClass('flat-cmdi-preset-load-control');
        }
      });

      if (true === FlatDepositModalAttached) {
        return;
      }

      FlatDepositModalAttached = true;

      var isModalOpen = false;

      // The metadata forms are used with themes that do not always ship the
      // Bootstrap JavaScript plugin. Keep the preset UI functional in both
      // Bootstrap 5 and plain Drupal pages.
      var modalTemplates = settings.flat_deposit && settings.flat_deposit.flat_modal
        ? settings.flat_deposit.flat_modal
        : {};

      function showModal(modal) {
        // This small feedback dialog does not need a page-blocking backdrop.
        // Bootstrap's modal instance adds one, which can end up above the
        // dialog in this theme and prevent confirmation buttons from working.
        modal.addClass('show').attr('aria-hidden', 'false').css('display', 'flex');
        isModalOpen = true;
      }

      function hideModal(modal) {
        modal.removeClass('show').attr('aria-hidden', 'true').css('display', 'none');
        isModalOpen = false;
      }

      $('body').on('shown.bs.modal', '[data-role="flat-modal"]', function (e) {
        isModalOpen = true;
      });

      $('body').on('hidden.bs.modal', '[data-role="flat-modal"]', function (e) {
        isModalOpen = false;
      });

      $('body').on('click', '[data-role="flat-modal"] [data-dismiss="modal"]:not([data-role="confirm-flat-modal"])', function (event) {
        event.preventDefault();
        hideModal($('[data-role="flat-modal"]'));
      });

      $('body').on('click', '[data-role="flat-preset-dropdown"]', function (event) {
        // The theme's Bootstrap 5 dropdown code cannot resolve these nested
        // metadata controls reliably. Handle this small menu directly.
        event.preventDefault();
        event.stopImmediatePropagation();
        var toggle = $(this);
        var menu = toggle.closest('.dropdown').children('.dropdown-menu');
        var open = menu.hasClass('show');
        $('.flat-deposit-button-wrap').closest('.dropdown').children('.dropdown-menu').removeClass('show');
        menu.toggleClass('show', !open);
        toggle.attr('aria-expanded', String(!open));
      });

      $('body').on('click', function (event) {
        if ($(event.target).closest('.flat-deposit-button-wrap, .dropdown-menu').length) {
          return;
        }
        $('.flat-deposit-button-wrap').closest('.dropdown').children('.dropdown-menu').removeClass('show');
      });

      $('body').on('keydown', '[data-cmdi-enter="true"]', function (event) {

        var keycode = (event.keyCode ? event.keyCode : event.which);
        var element = $(this);

        if (keycode == '13') {

          // enter detected, submit label
          element.siblings('[data-role="open-flat-modal"]:first').trigger('click');
        }
      });

      $('body').on('click', '[data-role="open-flat-modal"]', function (event) {

        event.preventDefault();

        var modal = $('[data-role="flat-modal"]');
        var content = $('[data-role="flat-modal-content"]');
        var button = $(this);
        var data = button.data('cmdi-data');
        var label = $('[data-role="cmdi-label-' + data.cmdi_id + '"]').val();

        // updating label form field
        $('input[name="' + data.label_name + '"]').val(label);

        if (label.trim() === '') {

          // empty label, show error message
          content.html(modalTemplates.flat_modal_blank || 'Please provide a label.');

          // show modal
          if (false === isModalOpen) {
            showModal(modal);
          }

          // and exit event
          return;

        }

        // inject loader
        content.html(modalTemplates.flat_modal_loader || 'Saving…');

        // show modal
        if (false === isModalOpen) {
          showModal(modal);
        }

        // prepare post data
        var postData = JSON.stringify({

          cmdi_data: {

            cmdi_id: data.cmdi_id,
            profile: data.profile,
            label: label,
            component_id: data.component_id,
          },
        });

        jQuery.post(data.url, postData, function (result) {

          if (result && result.type === 'error') {

            // error
            content.html(result.modal);

            window.setTimeout(function () {
              hideModal(modal);
            }, 2000);

            return;
          }

          if (result && result.type === 'exists') {

            // label exists in db, show confirmation
            content.html(result.modal);

            return;
          }

          if (result && result.type === 'new') {

            // label is not found in db, trigger save
            $('button[name="' + data.save_name + '"]').trigger('saving_' + data.cmdi_id);

            // and show success modal, and fade it out
            content.html(result.modal);

            window.setTimeout(function () {
              hideModal(modal);
            }, 2000);

            return;
          }
        });
      });

      $('body').on('click', '[data-role="confirm-flat-modal"]', function (event) {

        event.preventDefault();

        var modal = $('[data-role="flat-modal"]');
        var button = $(this);
        var cmdi_id = button.data('cmdi-id');

        hideModal(modal);
        $('button[name="save_cmdi_preset_' + cmdi_id + '"]').trigger('saving_' + cmdi_id);
      });

      $('body').on('click', '[data-role="delete-flat-cmdi-preset"]', function (event) {

        event.preventDefault();

        var modal = $('[data-role="flat-modal"]');
        var content = $('[data-role="flat-modal-content"]');
        var button = $(this);
        var id = button.data('cmdi-preset-id');

        content.html(modalTemplates.flat_modal_confirm_delete || 'Delete this preset?');
        $('[data-role="confirm-delete-flat-modal"]').data('cmdi-preset-id', id);

        if (false === isModalOpen) {
          showModal(modal);
        }
      });

      $('body').on('click', '[data-role="confirm-delete-flat-modal"]', function (event) {

        event.preventDefault();

        var modal = $('[data-role="flat-modal"]');
        var content = $('[data-role="flat-modal-content"]');
        var button = $(this);
        var id = button.data('cmdi-preset-id');
        var url = button.data('cmdi-preset-delete-url');

        content.html(modalTemplates.flat_modal_loader || 'Deleting…');

        if (false === isModalOpen) {
          showModal(modal);
        }

        var postData = JSON.stringify({
          cmdi_template: id
        });

        jQuery.post(url, postData, function (result) {

          if (result && result.type === 'error') {

            // error
            content.html(result.modal);

            window.setTimeout(function () {
              hideModal(modal);
            }, 2000);

            return;
          }

          if (result && result.type === 'deleted') {

            var element = $('[data-role="available-preset-' + id + '"]');
            var total = element.parent().children('li').length;
            var block = element.parent().parent(); // dropdown div of load action

            // remove available template
            element.remove();

            if ((total - 1) <= 0) {

              // no more templates available, remove block
              block.remove();
            }

            // show success modal, and fade it out
            content.html(result.modal);

            window.setTimeout(function () {
              hideModal(modal);
            }, 2000);

            return;
          }
        });
      });

      $('body').on('click', '[data-role="load-flat-cmdi-preset"]', function (event) {

        event.preventDefault();

        var el = $(this);
        var component_id = el.data('component-id');
        var cmdi_preset_id = el.data('cmdi-preset-id');

        // Drupal's AJAX handler listens for the browser's native change event.
        // jQuery's shorthand .change() updates the select but does not reliably
        // reach that listener, leaving the visible choice selected without
        // submitting a preset-load request.
        var select = document.querySelector('[data-role="flat-cmdi-preset-loadable-' + component_id + '"]');
        if (select) {
          select.value = cmdi_preset_id;

          // The link is not itself a Form API AJAX element. Invoke the AJAX
          // object Drupal has already bound to the hidden select, so this is a
          // real form submission rather than an unreliable synthetic event.
          var ajax = Drupal.ajax.instances.find(function (instance) {
            return instance && instance.element === select;
          });
          select.setAttribute('data-flat-preset-ajax', ajax ? 'found' : 'missing');

          if (ajax) {
            ajax.execute();
          }
        }
      });
    };

  if (Drupal && Drupal.behaviors) {
    Drupal.behaviors.FlatDepositModal = { attach: attach };
  }
  else {
    $(function () {
      attach(document, drupalSettings);
    });
  }

})(jQuery, window.Drupal || null, window.drupalSettings || {});
