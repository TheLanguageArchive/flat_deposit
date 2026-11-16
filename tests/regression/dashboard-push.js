const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const source = fs.readFileSync(path.join(__dirname, '../../js/dashboard-live-status.js'), 'utf8');
const flush = () => new Promise(resolve => setImmediate(resolve));

async function test(pushEnabled) {
  const listeners = {};
  const intervals = [];
  const requests = [];
  const dashboard = {
    isConnected: true,
    querySelector: selector => selector === '[data-dashboard-panel="bundles"]' ? {} : null,
    querySelectorAll: () => [],
    hasAttribute: () => false,
    getAttribute: name => name === 'data-flat-deposit-status-url' ? '/status' : '',
    removeAttribute: () => {},
  };
  const Drupal = {behaviors: {}, t: value => value};
  const context = {
    Drupal, drupalSettings: pushEnabled ? {flatBrowserPush: {}} : {},
    once: () => [dashboard],
    document: {hidden: false, addEventListener: () => {}, removeEventListener: () => {}},
    window: {
      setInterval: fn => intervals.push(fn), clearInterval: () => {},
      addEventListener: (name, fn) => { listeners[name] = fn; },
      removeEventListener: name => { delete listeners[name]; },
    },
    fetch: url => {
      requests.push(url);
      return Promise.resolve({ok: true, json: () => Promise.resolve({statuses: {}})});
    },
    console, Date, Promise,
  };
  vm.runInNewContext(source, context);
  Drupal.behaviors.flatDepositDashboardLiveStatus.attach({});
  await flush();
  assert.equal(requests.length, 1, 'Load an initial status snapshot.');
  if (pushEnabled) {
    assert.equal(intervals.length, 0, 'Push mode must not start dashboard status polling.');
    listeners.flatBrowserNotification({detail: {type: 'zip.ready'}});
    await flush();
    assert.equal(requests.length, 1);
    listeners.flatBrowserNotification({detail: {type: 'archive.ready'}});
    await flush();
    assert.equal(requests.length, 2, 'An archive event triggers one status snapshot.');
    dashboard.isConnected = false;
    listeners.flatBrowserNotification({detail: {type: 'archive.ready'}});
    assert.equal(listeners.flatBrowserNotification, undefined, 'Departed dashboards detach their handler.');
  }
  else assert.equal(intervals.length, 1, 'Non-push installations retain existing dashboard behaviour.');
}

(async () => {
  await test(true);
  await test(false);
  console.log('PASS: push dashboards update on events without periodic status requests');
})().catch(error => { console.error(error); process.exitCode = 1; });
