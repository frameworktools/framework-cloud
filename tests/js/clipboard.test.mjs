import { test } from 'node:test';
import assert from 'node:assert/strict';
import { copyText } from '../../resources/js/clipboard.js';

const withClipboard = async (clipboard, run) => {
    const before = Object.getOwnPropertyDescriptor(globalThis, 'navigator');
    Object.defineProperty(globalThis, 'navigator', { value: { clipboard }, configurable: true });
    try { await run(); } finally { if (before) Object.defineProperty(globalThis, 'navigator', before); else delete globalThis.navigator; }
};

test('copying says it copied only when the clipboard took the text', async () => {
    const written = [];
    await withClipboard({ writeText: async (text) => { written.push(text); } }, async () => {
        assert.equal(await copyText('a'), true);
    });
    assert.deepEqual(written, ['a']);

    await withClipboard(undefined, async () => assert.equal(await copyText('b'), false));
    await withClipboard({ writeText: async () => { throw new Error('denied'); } }, async () => assert.equal(await copyText('c'), false));
});
