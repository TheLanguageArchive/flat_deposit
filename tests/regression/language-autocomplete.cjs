const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const nameRole = 'flat-lang-autocomplete';
const codeRole = 'flat-lang-autocomplete-destination';
const attached = new WeakSet();
const handlers = new Map();
const Drupal = { behaviors: {} };
vm.runInNewContext(fs.readFileSync(require.resolve('../../js/language-autocomplete.js'), 'utf8'), {
  Drupal,
  Event,
  once: (id, selector, inputs) => inputs.filter((input) => {
    if (attached.has(input)) return false;
    attached.add(input);
    return true;
  }),
  jQuery: (input) => ({
    autocomplete: (command, option, handler) => {
      assert.equal(command, 'option');
      assert.equal(option, 'select');
      assert.equal(handlers.has(input), false);
      handlers.set(input, handler);
    },
  }),
});

function makeRow() {
  const row = {
    querySelectorAll: (selector) => inputs.filter((input) => selector.includes(`"${input.dataset.role}"`)),
  };
  const inputs = [nameRole, codeRole].map((role) => ({
    dataset: { role },
    value: '',
    closest: () => row,
    dispatchEvent: (event) => assert.equal(event.type, 'change'),
  }));
  return inputs;
}

const attach = Drupal.behaviors.flatDepositLanguageAutocomplete.attach;
const first = makeRow();
attach(first);
const dutch = { name: 'Dutch', code: 'ISO639-3:nld' };
assert.equal(handlers.get(first[0])({}, { item: { ...dutch, value: dutch.name } }), false);
assert.deepEqual(first.map((input) => input.value), ['Dutch', 'ISO639-3:nld']);

// A repeated row added via AJAX must link only its own fields.
const added = makeRow();
attach([...first, ...added]);
const sign = { name: 'American Sign Language', code: 'ISO639-3:ase' };
handlers.get(added[1])({}, { item: { ...sign, value: sign.code } });
assert.deepEqual(added.map((input) => input.value), ['American Sign Language', 'ISO639-3:ase']);
assert.deepEqual(first.map((input) => input.value), ['Dutch', 'ISO639-3:nld']);
console.log('PASS: linked name and code selections stay within each language row');
