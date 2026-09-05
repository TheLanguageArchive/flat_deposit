(function (Drupal, once) {
  'use strict';

  Drupal.behaviors.externalSourceTree = {
    attach: function (context) {
      once('external-source-tree', '.external-source-tree-source', context).forEach(function (select) {
        var tree = document.createElement('div');
        tree.className = 'external-source-tree';
        tree.setAttribute('role', 'tree');
        tree.setAttribute('aria-label', Drupal.t('External data directories'));

        var root = { children: Object.create(null) };
        Array.prototype.slice.call(select.options).forEach(function (option) {
          if (!option.value) {
            return;
          }

          var parts = option.text.split(' / ');
          var branch = root;
          parts.forEach(function (part, index) {
            branch.children[part] = branch.children[part] || {
              label: part,
              value: '',
              children: Object.create(null)
            };
            branch = branch.children[part];
            if (index === parts.length - 1) {
              branch.value = option.value;
            }
          });
        });

        function renderBranch(branch, depth) {
          var list = document.createElement('ul');
          list.className = depth === 0 ? 'external-source-tree__root' : 'external-source-tree__children';
          list.setAttribute('role', 'group');

          Object.keys(branch.children).sort(function (a, b) {
            return a.localeCompare(b, undefined, { sensitivity: 'base' });
          }).forEach(function (key) {
            var item = branch.children[key];
            var hasChildren = Object.keys(item.children).length > 0;
            var row = document.createElement('li');
            row.className = 'external-source-tree__item';
            row.setAttribute('role', 'treeitem');
            row.setAttribute('aria-expanded', hasChildren ? 'false' : 'true');

            var line = document.createElement('div');
            line.className = 'external-source-tree__line';
            line.style.setProperty('--external-tree-depth', depth);

            var toggle = document.createElement('button');
            toggle.type = 'button';
            toggle.className = 'external-source-tree__toggle';
            toggle.setAttribute('aria-label', hasChildren ? Drupal.t('Expand folder') : '');
            toggle.disabled = !hasChildren;
            toggle.innerHTML = hasChildren ? '<span aria-hidden="true">›</span>' : '';
            line.appendChild(toggle);

            var choose = document.createElement('button');
            choose.type = 'button';
            choose.className = 'external-source-tree__folder';
            choose.innerHTML = '<span class="tree-icon media-icon icon-folder external-source-tree__icon" aria-hidden="true"><svg class="v-fb-icon icon-svg"><use xlink:href="#icon-folder"></use></svg></span><span></span>';
            choose.lastChild.textContent = item.label;
            choose.disabled = !item.value;
            line.appendChild(choose);
            row.appendChild(line);

            if (hasChildren) {
              var children = renderBranch(item, depth + 1);
              children.hidden = true;
              row.appendChild(children);
              toggle.addEventListener('click', function () {
                var expanded = row.getAttribute('aria-expanded') === 'true';
                row.setAttribute('aria-expanded', expanded ? 'false' : 'true');
                toggle.classList.toggle('is-expanded', !expanded);
                children.hidden = expanded;
              });
            }

            choose.addEventListener('click', function () {
              select.value = item.value;
              select.dispatchEvent(new Event('change', { bubbles: true }));
              tree.querySelectorAll('.external-source-tree__folder.is-selected').forEach(function (folder) {
                folder.classList.remove('is-selected');
              });
              choose.classList.add('is-selected');
              tree.querySelectorAll('[aria-selected="true"]').forEach(function (selectedRow) {
                selectedRow.removeAttribute('aria-selected');
              });
              row.setAttribute('aria-selected', 'true');
            });

            if (item.value && item.value === select.value) {
              choose.classList.add('is-selected');
              row.setAttribute('aria-selected', 'true');
              window.setTimeout(function () {
                var parent = row.parentElement;
                while (parent && parent !== tree) {
                  if (parent.classList.contains('external-source-tree__children')) {
                    parent.hidden = false;
                    var parentItem = parent.parentElement;
                    parentItem.setAttribute('aria-expanded', 'true');
                    parentItem.firstElementChild.firstElementChild.classList.add('is-expanded');
                  }
                  parent = parent.parentElement;
                }
              }, 0);
            }

            list.appendChild(row);
          });

          return list;
        }

        tree.appendChild(renderBranch(root, 0));
        select.parentNode.insertBefore(tree, select);
        select.classList.add('visually-hidden');
      });
    }
  };
})(Drupal, once);
