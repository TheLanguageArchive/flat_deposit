(function (Drupal, once) {
  'use strict';

  Drupal.behaviors.externalSourceTree = {
    attach: function (context) {
      once('external-source-tree', '.external-source-tree-source', context).forEach(function (select) {
        var source = select.dataset.directorySource;
        var url = select.dataset.directoryUrl;
        var form = select.closest('form');
        var tree = document.createElement('div');
        tree.className = 'external-source-tree';
        tree.setAttribute('role', 'tree');
        tree.setAttribute('aria-label', Drupal.t('Data directories'));
        select.parentNode.insertBefore(tree, select);
        select.classList.add('visually-hidden');
        var loaded = false;
        var status = document.createElement('div');
        tree.appendChild(status);

        function choose(uri, button) {
          if (!uri) { return; }
          var option = Array.prototype.find.call(select.options, function (entry) { return entry.value === uri; });
          if (!option) { select.add(new Option(uri, uri)); }
          select.value = uri;
          select.dispatchEvent(new Event('change', { bubbles: true }));
          tree.querySelectorAll('.external-source-tree__folder.is-selected').forEach(function (entry) { entry.classList.remove('is-selected'); });
          button.classList.add('is-selected');
          status.textContent = '';
        }

        function rows(container, entries, cloud) {
          var list = document.createElement('ul');
          list.className = container === tree ? 'external-source-tree__root' : 'external-source-tree__children';
          list.setAttribute('role', 'group');
          entries.forEach(function (entry) {
            var row = document.createElement('li');
            row.className = 'external-source-tree__item';
            row.setAttribute('role', 'treeitem');
            var line = document.createElement('div');
            line.className = 'external-source-tree__line';
            var toggle = document.createElement('button');
            toggle.type = 'button';
            toggle.className = 'external-source-tree__toggle';
            toggle.setAttribute('aria-label', Drupal.t('Expand folder'));
            toggle.innerHTML = '<svg class="v-fb-icon" aria-hidden="true"><use xlink:href="#icon-chevron-right"></use></svg>';
            var button = document.createElement('button');
            button.type = 'button';
            button.className = 'external-source-tree__folder';
            if (entry.uri && entry.uri === select.value) { button.classList.add('is-selected'); }
            button.innerHTML = '<span class="tree-icon media-icon icon-folder external-source-tree__icon" aria-hidden="true"><svg class="v-fb-icon icon-svg"><use xlink:href="#icon-folder"></use></svg></span><span></span>';
            button.lastChild.textContent = entry.label;
            button.disabled = !entry.uri || entry.selectable === false;
            button.addEventListener('click', function () { choose(entry.uri, button); });
            line.appendChild(toggle);
            line.appendChild(button);
            row.appendChild(line);
            list.appendChild(row);
            if (cloud) {
              var empty = false;
              row.setAttribute('aria-expanded', 'false');
              toggle.addEventListener('click', function () {
                var childList = row.querySelector(':scope > ul');
                if (childList) {
                  childList.hidden = !childList.hidden;
                  toggle.classList.toggle('is-expanded', !childList.hidden);
                  row.setAttribute('aria-expanded', String(!childList.hidden));
                  return;
                }
                toggle.disabled = true;
                fetch(url + '?parent=' + encodeURIComponent(entry.uri), {credentials: 'same-origin'})
                  .then(function (response) { if (!response.ok) { throw new Error(); } return response.json(); })
                  .then(function (data) {
                    if (data.children.length) {
                      rows(row, data.children, true);
                      toggle.classList.add('is-expanded');
                    }
                    else {
                      empty = true;
                      toggle.classList.add('is-expanded', 'is-empty');
                      toggle.setAttribute('aria-label', Drupal.t('Empty folder'));
                    }
                    row.setAttribute('aria-expanded', 'true');
                  })
                  .catch(function () { status.textContent = Drupal.t('Could not load folders. Try expanding again.'); })
                  .finally(function () { toggle.disabled = empty; });
              });
            }
            else {
              // Keep the chevron in the DOM. draw() re-enables branch
              // toggles after it has reconstructed the hierarchy; removing
              // the SVG here left those branches with an invisible control.
              toggle.disabled = true;
            }
          });
          container.appendChild(list);
        }

        function active() {
          var input = form.querySelector('input[name="flat_deposit_source_id"]:checked') ||
            form.querySelector('input[type="hidden"][name="flat_deposit_source_id"]');
          return input && input.value === source;
        }

        function load() {
          if (loaded || !active()) { return; }
          loaded = true;
          status.textContent = Drupal.t('Loading folders…');
          fetch(url, {credentials: 'same-origin'})
            .then(function (response) { if (!response.ok) { throw new Error(); } return response.json(); })
            .then(function (data) {
              status.textContent = '';
              if (source === 'cloud' || source === 'local') {
                if (data.children.length) { rows(tree, data.children, true); }
                else if (!select.value) { status.textContent = Drupal.t('No folders available.'); }
                return;
              }
              if (!Object.keys(data.options).length && !select.value) {
                status.textContent = Drupal.t('No folders available.');
                return;
              }
              var root = {children: Object.create(null)};
              Object.keys(data.options).forEach(function (uri) {
                var branch = root;
                data.options[uri].split(' / ').forEach(function (part, index, parts) {
                  branch.children[part] = branch.children[part] || {label: part, uri: '', children: Object.create(null)};
                  branch = branch.children[part];
                  if (index === parts.length - 1) { branch.uri = uri; }
                });
              });
              function draw(branch, container) {
                var entries = Object.keys(branch.children).sort().map(function (key) { return branch.children[key]; });
                rows(container, entries, false);
                entries.forEach(function (entry, index) {
                  if (!Object.keys(entry.children).length) { return; }
                  var row = container.lastChild.children[index];
                  var toggle = row.querySelector('.external-source-tree__toggle');
                  var children = document.createElement('div');
                  children.hidden = true;
                  row.appendChild(children);
                  draw(entry, children);
                  toggle.disabled = false;
                  toggle.addEventListener('click', function () {
                    children.hidden = !children.hidden;
                    toggle.classList.toggle('is-expanded', !children.hidden);
                  });
                });
              }
              draw(root, tree);
            })
            .catch(function () {
              loaded = false;
              status.textContent = Drupal.t('Could not load folders. Select this source again to retry.');
            });
        }

        form.querySelectorAll('input[name="flat_deposit_source_id"]').forEach(function (input) { input.addEventListener('change', load); });
        load();
      });
    }
  };
})(Drupal, once);
