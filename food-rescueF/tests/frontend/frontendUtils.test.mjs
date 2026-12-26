import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';

import { saveRegisterDraft, getRegisterDraft, clearRegisterDraft } from '../../resources/js/lib/registerDraft.js';

const projectRoot = path.resolve(import.meta.dirname, '..', '..');

// Mirror resolveMediaUrl & formatApiError directly from resources/js/lib/api.js
const apiSrc = fs.readFileSync(path.join(projectRoot, 'resources/js/lib/api.js'), 'utf8');
const mediaMatch = apiSrc.match(/export function resolveMediaUrl[\s\S]+?\r?\n\}/);
assert.ok(mediaMatch, 'resolveMediaUrl must be exported from resources/js/lib/api.js');
const resolveMediaUrl = new Function('BASE', `return (${mediaMatch[0].replace(/^export\s+/, '')})`)('');
const fnMatch = apiSrc.match(/export function formatApiError[\s\S]+$/);
assert.ok(fnMatch, 'formatApiError must be exported from resources/js/lib/api.js');
const formatApiError = new Function(`return (${fnMatch[0].replace(/^export\s+/, '')})`)();

test('resolveMediaUrl allows safe http(s) and relative paths and rejects unsafe schemes', () => {
  assert.equal(resolveMediaUrl(null), null);
  assert.equal(resolveMediaUrl(''), null);
  assert.equal(resolveMediaUrl('   '), null);
  assert.equal(resolveMediaUrl('https://example.test/food.jpg'), 'https://example.test/food.jpg');
  assert.equal(resolveMediaUrl('/storage/foods/abc-123.png'), '/storage/foods/abc-123.png');
  assert.equal(resolveMediaUrl('javascript:alert(1)'), null);
  assert.equal(resolveMediaUrl('//evil.test/x.png'), null);
});

test('formatApiError formats strings, arrays, Laravel validation error objects, and null safely', () => {
  assert.equal(formatApiError(null), 'Something went wrong. Please try again.');
  assert.equal(formatApiError(undefined), 'Something went wrong. Please try again.');
  assert.equal(formatApiError('Invalid credentials'), 'Invalid credentials');
  assert.equal(formatApiError([{ msg: 'Field A required' }, { msg: 'Field B invalid' }]), 'Field A required Field B invalid');
  assert.equal(formatApiError({ msg: 'Direct error' }), 'Direct error');
  assert.equal(
    formatApiError({ phone: ['The phone has already been taken.'], password: ['The password confirmation does not match.'] }),
    'The phone has already been taken. The password confirmation does not match.'
  );
});

test('registerDraft preserves non-sensitive fields, never stores passwords in sessionStorage, and resets terms_accepted', () => {
  const storage = new Map();
  globalThis.sessionStorage = {
    setItem: (k, v) => storage.set(k, String(v)),
    getItem: (k) => (storage.has(k) ? storage.get(k) : null),
    removeItem: (k) => storage.delete(k),
  };

  clearRegisterDraft();
  assert.equal(getRegisterDraft(), null);

  saveRegisterDraft({
    name: 'Test User',
    email: 'test@example.com',
    phone: '+967771112223',
    role: 'volunteer',
    password: 'super-secret-password',
    password_confirmation: 'super-secret-password',
    terms_accepted: true,
  });

  // In-memory draft resets terms_accepted to false so explicit acceptance is required on return
  const mem = getRegisterDraft();
  assert.equal(mem.name, 'Test User');
  assert.equal(mem.role, 'volunteer');
  assert.equal(mem.terms_accepted, false);

  // sessionStorage MUST NOT contain passwords
  const storedRaw = storage.get('register_form_draft');
  assert.ok(storedRaw, 'draft should be written to sessionStorage');
  assert.ok(!storedRaw.includes('super-secret-password'), 'passwords must never be stored in sessionStorage');

  const storedObj = JSON.parse(storedRaw);
  assert.equal(storedObj.name, 'Test User');
  assert.equal(storedObj.phone, '+967771112223');
  assert.equal(storedObj.password, undefined);

  clearRegisterDraft();
  assert.equal(getRegisterDraft(), null);
  assert.equal(storage.has('register_form_draft'), false);
});

test('LangContext has 1:1 EN/AR parity and zero missing translation keys across all frontend source files', () => {
  const langSrc = fs.readFileSync(path.join(projectRoot, 'resources/js/context/LangContext.jsx'), 'utf8');
  const match = langSrc.match(/en:\s*\{([\s\S]*?)\r?\n  \},\r?\n  ar:\s*\{([\s\S]*?)\r?\n  \},/);
  assert.ok(match, 'LangContext must contain en and ar dictionaries');

  const extractKeys = (block) => new Set([...block.matchAll(/^\s*([a-zA-Z0-9_]+)\s*:/gm)].map((m) => m[1]));
  const enKeys = extractKeys(match[1]);
  const arKeys = extractKeys(match[2]);

  assert.deepEqual([...enKeys].filter((k) => !arKeys.has(k)), [], 'All EN keys must exist in AR');
  assert.deepEqual([...arKeys].filter((k) => !enKeys.has(k)), [], 'All AR keys must exist in EN');

  const walk = (dir) =>
    fs.readdirSync(dir, { withFileTypes: true }).flatMap((d) =>
      d.isDirectory() ? walk(path.join(dir, d.name)) : [path.join(dir, d.name)]
    );
  const files = walk(path.join(projectRoot, 'resources/js')).filter(
    (f) => /\.(js|jsx)$/.test(f) && !f.endsWith('LangContext.jsx')
  );

  const missing = [];
  for (const file of files) {
    const src = fs.readFileSync(file, 'utf8');
    for (const m of src.matchAll(/\bt\(\s*["']([a-zA-Z0-9_]+)["']\s*\)/g)) {
      if (!enKeys.has(m[1]) || !arKeys.has(m[1])) {
        missing.push(`${path.relative(projectRoot, file)} -> ${m[1]}`);
      }
    }
  }
  assert.deepEqual(missing, [], 'No missing literal translation keys allowed');

  // Verify dynamically interpolated keys
  const requiredDynamicKeys = [
    ...['available', 'partially_reserved', 'reserved', 'partially_received', 'completed', 'cancelled', 'expired'].map((s) => 'food_state_' + s),
    ...['pending', 'accepted', 'in_progress', 'completed', 'rejected', 'cancelled', 'assigned_for_delivery', 'collected_from_donor', 'in_delivery', 'delivered_to_beneficiary'].map((s) => 'request_state_' + s),
    ...['awaiting_acceptance', 'on_the_way', 'picked_up', 'in_delivery', 'delivered', 'declined', 'cancelled'].map((s) => 'delivery_state_' + s),
    ...['donor', 'beneficiary', 'volunteer'].flatMap((kind) => [
      `${kind}_complete_registration`,
      `${kind}_resume_application`,
      `${kind}_resume_unavailable`,
      `${kind}_pending_notice`,
      `${kind}_rejected_notice`,
      `${kind}_incomplete_notice`,
      `${kind}_approved_notice`,
      `${kind}_active_notice`,
    ]),
    'users_role_donor',
    'dual_confirm_delivery_prompt',
  ];
  assert.deepEqual(requiredDynamicKeys.filter((k) => !enKeys.has(k) || !arKeys.has(k)), []);
});
