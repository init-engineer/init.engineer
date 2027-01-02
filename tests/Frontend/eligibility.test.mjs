import assert from 'node:assert/strict';
import { test } from 'node:test';
import { trackEligibility, waitMessage } from '../../resources/js/frontend/eligibility.js';

const until = '2027-01-05T14:30:05+08:00';
const wait = left => ({ data: { restriction: left && {
    code: 'registration_wait', available_at: until, remaining_seconds: left,
} } });

test('Taiwan time and a positive duration are shown down to the last second', () => {
    assert.match(waitMessage(184500, until), /2 天 3 小時 15 分鐘，2027\/01\/05 14:30:05（台灣時間）/);
    for (const [seconds, label] of [[86400, '1 天'], [3600, '1 小時'], [60, '1 分鐘'], [59, '59 秒'], [1, '1 秒']]) {
        assert.ok(waitMessage(seconds, until).includes('還需 ' + label + '，'));
    }
});

test('one server check at expiry, resume corrects stale time and discards late responses', async t => {
    t.mock.timers.enable({ apis: ['setTimeout'] });
    let elapsed = 0, calls = 0, old, message;
    t.mock.method(performance, 'now', () => elapsed);
    const pending = new Promise(resolve => { old = resolve; });
    const replies = [wait(3), wait(null), pending, wait(61)];
    globalThis.window = new EventTarget();
    globalThis.document = new EventTarget();
    window.axios = { get: async () => replies[calls++] };
    const flush = () => new Promise(resolve => setImmediate(resolve));
    const stop = trackEligibility(value => { message = value; });
    await flush();
    assert.match(message, /3 秒/);
    elapsed = 2999;
    t.mock.timers.tick(2000);
    assert.match(message, /1 秒/);
    assert.equal(calls, 1);
    elapsed = 3999;
    t.mock.timers.tick(1000);
    await flush();
    assert.equal(message, '');
    assert.equal(calls, 2);
    const visibility = hidden => {
        document.hidden = hidden;
        document.dispatchEvent(new Event('visibilitychange'));
    };
    visibility(false);
    visibility(true);
    assert.doesNotMatch(message, /台灣時間/);
    visibility(false);
    await flush();
    old(wait(7));
    await flush();
    assert.match(message, /1 分鐘/);
    elapsed += 2000;
    t.mock.timers.tick(2000);
    assert.match(message, /59 秒/);
    stop();
    visibility(false);
    t.mock.timers.tick(60000);
    assert.equal(calls, 4);
});

test('a failed clock read cannot enable an early submission', async () => {
    globalThis.window = new EventTarget();
    globalThis.document = new EventTarget();
    window.axios = { get: async () => { throw new Error('offline'); } };
    let message;
    const stop = trackEligibility(value => { message = value; });
    await new Promise(resolve => setImmediate(resolve));
    assert.match(message, /無法確認發言時間/);
    stop();
});
