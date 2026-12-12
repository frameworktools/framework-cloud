import { test } from 'node:test';
import assert from 'node:assert/strict';
import { saveBeforeLeaving } from '../../resources/js/autosave.js';

// A router that fires 'before' as Inertia does: a false return cancels the visit
function fakeRouter() {
    const listeners = [];
    const visits = [];
    return {
        visits,
        on(type, callback) { listeners.push(callback); return () => listeners.splice(listeners.indexOf(callback), 1); },
        visit(href, options = {}) {
            const visit = { url: new URL(href, 'https://cloud.test'), method: options.method ?? 'get', ...options };
            const cancelled = listeners.some((callback) => callback({ detail: { visit } }) === false);
            if (!cancelled) visits.push(visit.url.pathname);
            return !cancelled;
        },
    };
}
const tick = () => new Promise((resolve) => setTimeout(resolve, 5));

test('a link away waits for the pending save, then goes', async () => {
    const router = fakeRouter();
    let dirty = true;
    const saves = [];
    saveBeforeLeaving(router, { busy: () => false, unsaved: () => dirty, save: async () => { saves.push(1); dirty = false; return true; } });

    assert.equal(router.visit('/reports'), false);
    await tick();
    assert.deepEqual(saves, [1]);
    assert.deepEqual(router.visits, ['/reports']);
});

test('a failed save keeps the page', async () => {
    const router = fakeRouter();
    saveBeforeLeaving(router, { busy: () => false, unsaved: () => true, save: async () => false });

    router.visit('/reports');
    await tick();
    assert.deepEqual(router.visits, []);
});

test('nothing pending lets the link go at once, and saves pass', () => {
    const router = fakeRouter();
    saveBeforeLeaving(router, { busy: () => false, unsaved: () => false, save: async () => true });
    assert.equal(router.visit('/reports'), true);

    const dirtyRouter = fakeRouter();
    saveBeforeLeaving(dirtyRouter, { busy: () => true, unsaved: () => true, save: async () => true });
    assert.equal(dirtyRouter.visit('/reports/1', { method: 'patch' }), true);
});

test('a save in flight finishes first, and the last link clicked wins', async () => {
    const router = fakeRouter();
    let busy = true;
    let saved = 0;
    saveBeforeLeaving(router, { busy: () => busy, unsaved: () => false, save: async () => { saved++; return true; }, wait: 1 });

    router.visit('/reports');
    router.visit('/collections');
    await tick();
    assert.deepEqual(router.visits, []);
    busy = false;
    await tick();
    assert.equal(saved, 0);
    assert.deepEqual(router.visits, ['/collections']);
});

test('removing the handler stops holding visits', () => {
    const router = fakeRouter();
    const stop = saveBeforeLeaving(router, { busy: () => false, unsaved: () => true, save: async () => true });
    stop();
    assert.equal(router.visit('/reports'), true);
});

test('navigation also saves edits made during the final request', async () => {
    const router = fakeRouter();
    let edit = 1;
    let saved = 0;
    saveBeforeLeaving(router, {
        busy: () => false,
        unsaved: () => saved !== edit,
        save: async () => {
            const snapshot = edit;
            await Promise.resolve();
            edit = 2;
            saved = snapshot;
            return true;
        },
    });
    router.visit('/reports');
    await tick();
    assert.equal(saved, 2);
    assert.deepEqual(router.visits, ['/reports']);
});
