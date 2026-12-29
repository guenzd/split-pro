/* oxlint-disable typescript/no-floating-promises */
import assert from 'node:assert/strict';
import { it } from 'node:test';
import { browserLanguage } from '../src/i18n.ts';

it('selects the first supported browser language and falls back to German', () => {
  assert.equal(browserLanguage(['it-IT', 'fr-CA', 'en-GB']), 'fr');
  assert.equal(browserLanguage(['en-GB', 'de-DE']), 'en');
  assert.equal(browserLanguage(['de-AT', 'en-US']), 'de');
  assert.equal(browserLanguage(['ja-JP']), 'de');
});
