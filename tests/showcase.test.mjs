// Checks showcase.yml against the hub's contract, so that a broken file fails here
// and not in the hub's build.
import assert from 'node:assert/strict';
import { existsSync, readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import { fileURLToPath } from 'node:url';
import Ajv2020 from 'ajv/dist/2020.js';
import addFormats from 'ajv-formats';
import { parse } from 'yaml';

const fromRoot = (path) => fileURLToPath(new URL(`../${path}`, import.meta.url));
const read = (path) => readFileSync(fromRoot(path), 'utf8');

describe('showcase.yml', () => {
  // Parsed inside each test: a syntax error is then reported as a test failure.
  const showcase = () => parse(read('showcase.yml'));

  it('matches the hub schema', () => {
    const ajv = new Ajv2020({ allErrors: true });
    addFormats(ajv);
    const validate = ajv.compile(JSON.parse(read('contracts/showcase.schema.json')));

    assert.ok(validate(showcase()), JSON.stringify(validate.errors, null, 2));
  });

  it('belongs to the website project', () => {
    assert.equal(showcase().project, 'website');
  });

  it('has unique skill slugs', () => {
    const slugs = showcase().entries.map((entry) => entry.skill);

    assert.deepEqual(slugs, [...new Set(slugs)]);
  });

  it('points only at paths that exist', () => {
    const missing = showcase()
      .entries.flatMap((entry) => [entry.source, entry.tests])
      .filter((path) => path != null && !existsSync(fromRoot(path)));

    assert.deepEqual(missing, []);
  });
});
