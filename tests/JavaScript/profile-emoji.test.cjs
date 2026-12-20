'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const M = require('../../public/assets/model.js');

test('Emoji detection covers compound emoji and preserves ordinary text', () => {
  for (const text of ['😀', '👩🏾‍💻', '🇩🇪', '🇨🇭', '❤️', '1️⃣', '#\u20e3', '©️', '👍🏽', '👨‍👩‍👧‍👦']) {
    assert.equal(M.containsEmoji('Hello ' + text), true, text);
  }
  for (const text of ['Zoë 𠮷 — Köln', '日本語', '+49 (0) 221 #123 *', 'Acme™ © ® ↗', '1.400 USD']) {
    assert.equal(M.containsEmoji(text), false, text);
  }
});

test('Personal and organization bios retain emoji on publication', () => {
  for (const profileType of ['person', 'organization']) {
    const draft = M.empty(profileType);
    draft.handle = 'test-profile';
    if (profileType === 'organization') draft.organizationName = 'Acme Inc';
    draft.bio = 'Hello 👋 from Köln 🇩🇪';
    draft.visibility.bio = true;
    assert.deepEqual(M.validate(draft), {});
    assert.equal(M.project(draft).bio, draft.bio);
  }
});

test('Emoji errors identify the affected field or row even when private or disabled', () => {
  const draft = M.example();
  draft.jobTitle = 'Editor ✍️';
  draft.city = 'Köln 🇩🇪';
  draft.phones = [{number: '1️⃣', public: false}];
  draft.links = [{label: 'Site 💻', url: 'https://example.com', public: false}];
  draft.extensions.services = {enabled: false, items: [{name: 'Design', description: 'Logo 🎨'}]};
  draft.extensions.career.experience = [{role: 'Developer 👩🏾‍💻'}];
  draft.legalNotice = {enabled: true, text: 'Office 📬'};
  const errors = M.validate(draft);
  for (const key of ['jobTitle', 'city', 'phone0', 'link0', 'service0', 'careerExperience0', 'legalNotice']) {
    assert.equal(errors[key], 'Emojis are only allowed in the bio.', key);
  }
  assert.equal(M.validateLegalNotice(draft.legalNotice), M.EMOJI_MESSAGE);
  assert.equal(M.publicationState({savedDraft: draft, savedAt: '2026-12-16'}).reason, 'invalid');
});
