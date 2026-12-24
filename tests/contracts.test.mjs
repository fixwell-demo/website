// Checks the event schemas, and that what the plugin really produces matches them.
// Needs PHP and the plugin's Composer autoloader (`make deps`).
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import { fileURLToPath } from 'node:url';
import Ajv2020 from 'ajv/dist/2020.js';
import addFormats from 'ajv-formats';

const fromRoot = (path) => fileURLToPath(new URL(`../${path}`, import.meta.url));

const compile = (name) => {
  // Union types such as ["string", "null"] are used by the contract.
  const ajv = new Ajv2020({ allErrors: true, allowUnionTypes: true });
  addFormats(ajv);

  return ajv.compile(JSON.parse(readFileSync(fromRoot(`contracts/${name}`), 'utf8')));
};

// Run inside each test: a PHP failure is then reported as a test failure.
const exampleEvents = () =>
  execFileSync('php', [fromRoot('wp-content/plugins/fixwell-connect/tests/fixtures/example-events.php')], {
    encoding: 'utf8',
  })
    .trim()
    .split('\n')
    .map((body) => JSON.parse(body));

describe('contracts', () => {
  for (const name of ['inquiry.created.json', 'runs.schema.json']) {
    it(`${name} compiles as JSON Schema 2020-12`, () => {
      assert.equal(typeof compile(name), 'function');
    });
  }

  it('accepts the events the plugin builds', () => {
    const validate = compile('inquiry.created.json');
    const events = exampleEvents();

    assert.equal(events.length, 2);
    for (const event of events) {
      assert.ok(validate(event), JSON.stringify(validate.errors, null, 2));
    }
  });

  const wrong = {
    'an extra property': (event) => ({ ...event, data: { ...event.data, ip: '192.0.2.1' } }),
    'an unknown service': (event) => ({ ...event, data: { ...event.data, service: 'roofing' } }),
    'consent not given': (event) => ({ ...event, data: { ...event.data, consent: false } }),
  };

  for (const [what, change] of Object.entries(wrong)) {
    it(`rejects an event with ${what}`, () => {
      assert.equal(compile('inquiry.created.json')(change(exampleEvents()[0])), false);
    });
  }
});
