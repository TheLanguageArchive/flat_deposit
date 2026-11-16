const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const buttons = [];
const listeners = {};
let polls = 0;
let reloads = 0;
const form = {
  isConnected: true,
  addEventListener() {}, closest: () => null,
  getAttribute: name => name === 'data-flat-deposit-bundle-id' ? '13' : '',
  querySelector: () => buttons[0], prepend: button => buttons.push(button),
};
const Drupal = {behaviors: {}, t: text => text, AjaxCommands: function () {}};
const context = {
  Drupal, drupalSettings: {flatBrowserPush: {}}, once: () => [form],
  window: {
    location: {reload: () => reloads++},
    addEventListener: (name, fn) => { listeners[name] = fn; },
    removeEventListener: name => { delete listeners[name]; },
    setInterval: () => polls++,
  },
  document: {createElement: () => ({setAttribute() {}, addEventListener(name, fn) { this.click = fn; }})},
  fetch: () => { throw new Error('Push mode must not poll.'); },
};
vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../../js/bundle-status-refresh.js'), 'utf8'), context);
Drupal.behaviors.flatDepositBundleStatusRefresh.attach({});
assert.equal(polls, 0);
Drupal.AjaxCommands.prototype.flatDepositRefreshHierarchy({}, {nodeId: 7, expectedLabel: 'Updated'});
listeners.flatBrowserNotification({detail: {type: 'bundle.status', payload: {bundle_id: '99'}}});
assert.equal(buttons.length, 0, 'Other bundles must not change this form.');
listeners.flatBrowserNotification({detail: {type: 'bundle.status', payload: {bundle_id: '13'}}});
assert.equal(buttons.length, 1);
assert.equal(reloads, 0, 'A status event must not replace a form.');
buttons[0].click();
assert.equal(reloads, 1);
form.isConnected = false;
listeners.flatBrowserNotification({detail: {type: 'bundle.status', payload: {bundle_id: '13'}}});
assert.equal(listeners.flatBrowserNotification, undefined);
console.log('PASS: revisited bundle forms and metadata readiness use push without polling or automatic reload');
