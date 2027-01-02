import assert from 'node:assert/strict';
import { test } from 'node:test';
import { useReview } from '../../resources/js/frontend/components/social/review.js';

const saved = { data: { voted: true, selector: false, count: { yes: 2, no: 1 } } };

test('a full page uses its initial vote state without sending per-row requests', () => {
    const rows = Array.from({ length: 100 }, (_, cid) => useReview({ cid }));
    assert.ok(rows.every(row => row.choice.value === null && row.count.value === null));
    const admin = useReview({ cid: 1, yes: 0, no: 0 });
    assert.equal(admin.choice.value, null);
    assert.deepEqual(admin.count.value, { yes: 0, no: 0 });
    assert.equal(useReview({ cid: 2, point: -1, yes: 2, no: 1 }).choice.value, false);
});

test('only the first click is sent and the server determines the displayed vote', async () => {
    const sent = [];
    globalThis.window = { axios: { post: async url => { sent.push(url); return saved; } } };
    const row = useReview({ cid: 42 });
    await Promise.all([row.request('yes'), row.request('no')]);
    await row.request('yes');
    assert.deepEqual(sent, ['/api/social/cards/42/voting/1']);
    assert.equal(row.choice.value, false);
    assert.deepEqual(row.count.value, saved.data.count);
});

test('a failed submission can be checked again without blocking other rows or resubmitting', async () => {
    let attempts = 0;
    globalThis.window = { axios: {
        async post(url) {
            if (url === '/api/social/cards/1/voting/1') throw new Error('offline');
            return saved;
        },
        async get(url) {
            assert.equal(url, '/api/social/cards/1/voted');
            return ++attempts === 1 ? { data: '<html>redirect</html>' } : saved;
        },
    } };
    const row = useReview({ cid: 1 });
    await row.request('yes');
    assert.equal(row.pending.value, null);
    assert.ok(row.error.value);
    const other = useReview({ cid: 2 });
    await other.request('no');
    assert.equal(other.choice.value, false);
    await row.request('check');
    assert.ok(row.error.value);
    assert.equal(row.pending.value, null);
    await row.request('check');
    assert.equal(row.error.value, '');
    assert.equal(row.choice.value, false);
});

test('an unrecorded vote can be sent again after a rate limit', async () => {
    globalThis.window = { axios: {
        async post() { throw { response: { status: 429 } }; },
        async get() { return { data: { voted: false } }; },
    } };
    const row = useReview({ cid: 3 });
    await row.request('no');
    assert.equal(row.pending.value, null);
    assert.match(row.error.value, /稍後/);
    await row.request('check');
    assert.equal(row.error.value, '');
    assert.equal(row.choice.value, null);
    window.axios.post = async () => saved;
    await row.request('no');
    assert.equal(row.choice.value, false);
});
