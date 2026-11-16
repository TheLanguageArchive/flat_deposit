// Run with Node.js; exercise the real dashboard submit behavior and payload.
const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const source = fs.readFileSync(require('node:path').join(__dirname, '../../js/dashboard.js'), 'utf8');
const flush = () => new Promise(resolve => setImmediate(resolve));
function harness(embedded = true) {
  const handlers = {};
  const requests = [];
  const messages = [];
  const wrapper = {};
  const checkbox = {disabled: false, checked: true, classList: {toggle() {}}, removeAttribute() {}};
  const row = {
    dataset: {flatDepositEligibleActions: 'validate reopen', flatDepositStatus: 'open'},
    querySelector: () => checkbox, classList: {toggle() {}, remove() {}},
  };
  const table = {querySelectorAll: () => [row], querySelector: () => null};
  const action = {value: 'validate', addEventListener() {}};
  const button = {name: 'op', value: 'Apply to selected bundles', disabled: false};
  const form = {
    action: 'https://archive.test/dashboard', isConnected: true,
    querySelector(selector) {
      if (selector.includes('batch-action-select')) return action;
      if (selector.includes('batch-actions')) return button;
      if (selector.includes('bundles-table')) return table;
      return messages.find(message => message.attributes['data-flat-deposit-batch-error'] !== undefined) || null;
    },
    addEventListener: (name, callback) => { handlers[name] = callback; },
    closest: () => embedded ? wrapper : null,
    prepend(message) { messages.push(message); },
  };
  const Drupal = {
    behaviors: {}, t: text => text,
    flatBrowser: {
      loadDynamicAssets: () => Promise.resolve(),
      renderAjaxData(data, tab, id, push, mode, term, target) { assert.equal(target, wrapper); Drupal.rendered = data; },
    },
  };
  const context = {
    Drupal, once: (name, selector) => selector === '.flat-deposit-bundles-batch-actions-form' ? [form] : [],
    document: {
      querySelector: () => ({}), querySelectorAll: () => [],
      createElement() {
        const element = {attributes: {}, setAttribute(name, value) { this.attributes[name] = value; }};
        element.remove = () => { messages.splice(messages.indexOf(element), 1); };
        return element;
      },
    },
    window: {location: {origin: 'https://archive.test'}, setTimeout() {}, addEventListener() {}},
    requestAnimationFrame() {}, URL,
    console: {error() {}},
    FormData: class {
      constructor() { this.values = new Map([['form_id', 'flat_deposit_bundles_batch_actions_form'], ['batch_action', action.value], ['bundles[17]', '17']]); }
      set(name, value) { this.values.set(name, value); }
    },
    fetch(url, options) {
      return new Promise((resolve, reject) => requests.push({url, options, resolve, reject}));
    },
  };
  vm.runInNewContext(source, context);
  Drupal.behaviors.flatDepositDashboardTabs.attach({});
  return {form, button, requests, handlers, messages, Drupal};
}
(async () => {
  const test = harness();
  const event = {preventDefault() { this.prevented = true; }};
  test.handlers.submit(event);
  assert.equal(event.prevented, true);
  assert.equal(test.requests.length, 1);
  const request = test.requests[0];
  const url = new URL(request.url);
  assert.equal(url.pathname, '/dashboard');
  assert.equal(url.searchParams.get('ajax_collection_browser'), '1');
  assert.equal(url.searchParams.get('cb_view'), 'dashboard');
  assert.equal(request.options.method, 'POST');
  assert.equal(request.options.body.values.get('op'), 'Apply to selected bundles');
  assert.equal(request.options.body.values.get('bundles[17]'), '17');
  test.handlers.flatDepositBundleStatusesUpdated();
  assert.equal(test.button.disabled, true, 'Status polling must not enable a pending submit');
  test.handlers.submit(event);
  assert.equal(test.requests.length, 1, 'Double submit must not send another request');
  request.resolve({ok: true, json: async () => ({results: '<div>Validation started</div>', node_id: 'root'})});
  await flush();
  assert.ok(test.Drupal.rendered.results.includes('Validation started'));
  assert.equal(test.button.disabled, false);
  test.handlers.submit(event);
  test.requests[1].resolve({ok: false, status: 500});
  await flush();
  assert.equal(test.messages.length, 1);
  assert.equal(test.messages[0].attributes.role, 'alert');
  assert.ok(test.messages[0].textContent.includes('Refresh the dashboard'));
  assert.equal(test.button.disabled, false, 'Failure must restore the action button');
  test.handlers.submit(event);
  assert.equal(test.messages.length, 0, 'A new submission must clear the old client error');
  test.requests[2].reject(new Error('offline'));
  await flush();
  assert.equal(test.messages.length, 1, 'Network errors must be visible');
  const native = harness(false);
  const nativeEvent = {preventDefault() { this.prevented = true; }};
  native.handlers.submit(nativeEvent);
  assert.equal(nativeEvent.prevented, undefined, 'Standalone dashboards must use native submission');
  assert.equal(native.requests.length, 0);
  console.log('PASS: dashboard POST payload, redraw, duplicate prevention, polling, visible failures and native fallback');
})().catch(error => { console.error(error); process.exitCode = 1; });
