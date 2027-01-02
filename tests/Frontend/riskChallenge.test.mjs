import assert from 'node:assert/strict';
import { test } from 'node:test';
import { postWithChallenge } from '../../resources/js/frontend/riskChallenge.js';
import { beginSubmission, showSubmissionError, stopCountdown } from '../../resources/js/frontend/submission.js';
import { submitPublication } from '../../resources/js/frontend/components/social/publish.js';

const field = 'g-recaptcha-response';
const reject = (status, code = 422) => ({
    response: { status: code, data: { code: 'risk_challenge', status, site_key: 'public-test' } },
});
const success = { status: 201, data: { data: { id: 1 } } };
const draft = Object.freeze({ content: 'synthetic draft', config: { theme: 'black-green', font: 'auraka' } });

function mock(responses, confirmations = [], solves = []) {
    const requests = [], dialogs = [], resets = [], ids = [];
    let widget;
    globalThis.document = {
        body: { append() {} },
        createElement() { return { remove() {} }; },
    };
    globalThis.window = {
        axios: { async post(url, body, { headers }) {
            ids.push(headers['Idempotency-Key']);
            requests.push(body);
            const next = responses.shift();
            if (next !== success) throw next;
            return next;
        } },
        Swal: { async fire(options) {
            dialogs.push(options);
            return { isConfirmed: confirmations.shift() };
        } },
        grecaptcha: {
            render(_, options) { widget = options; return 42; },
            execute() {
                const result = solves.shift();
                if (result === 'expired' || result === 'error') widget[result + '-callback']();
                else {
                    widget.callback(result);
                    widget.callback('duplicate-callback');
                }
            },
            reset(id) { resets.push(id); },
        },
    };
    return { requests, dialogs, resets, ids };
}

test('ordinary submission never prompts or executes a widget', async () => {
    const { requests, dialogs, resets } = mock([success]);
    assert.equal(await postWithChallenge({}, '/article', draft), success);
    assert.deepEqual(requests, [draft]);
    assert.deepEqual([dialogs, resets], [[], []]);
});

test('double click, widget failure, expiry and duplicate callback do not duplicate a write', async () => {
    const { requests, dialogs, resets, ids } = mock(
        [reject('required'), reject('expired_or_duplicate'), success],
        [true, true, true, true], ['expired', 'error', 'old', 'new'],
    );
    const owner = {};
    const first = postWithChallenge(owner, '/article', draft);
    assert.equal(await postWithChallenge(owner, '/article', draft), null);
    assert.equal(await first, success);
    assert.deepEqual(requests, [draft, { ...draft, [field]: 'old' }, { ...draft, [field]: 'new' }]);
    assert.match(ids[0], /^[a-f\d]{8}-[a-f\d]{4}-4[a-f\d]{3}-[89ab][a-f\d]{3}-[a-f\d]{12}$/);
    assert.equal(new Set(ids).size, 1);
    assert.equal(dialogs.length, 4);
    assert.deepEqual(resets, [42, 42, 42, 42]);
    assert.equal(field in draft, false);
});

test('cancel retains multipart content and file, user can then resubmit with a fresh token', async () => {
    const body = new FormData();
    body.append('content', draft.content);
    body.append('picture', new File(['synthetic'], 'synthetic.png', { type: 'image/png' }));
    const { requests, dialogs } = mock([reject('required'), reject('required'), success], [false, true], ['new']);
    const form = {};
    assert.equal(await postWithChallenge(form, '/picture', body), null);
    assert.equal(requests.length, 1);
    assert.equal(await postWithChallenge(form, '/picture', body), success);
    assert.equal(requests.length, 3);
    assert.equal(dialogs.length, 2);
    assert.equal(requests[2].get('picture'), body.get('picture'));
    assert.equal(requests[2].get('content'), draft.content);
    assert.deepEqual(requests[2].getAll(field), ['new']);
    assert.equal(body.has(field), false);
});

test('configuration failure never renders a widget or retries', async () => {
    const { requests, dialogs, resets } = mock([reject('misconfigured', 503)], [true]);
    assert.equal(await postWithChallenge({}, '/resend', draft), null);
    assert.equal(requests.length, 1);
    assert.equal(resets.length, 0);
    assert.match(dialogs[0].text, /稍後再試/);
});

test('ordinary validation, quota and uncertain network results never replay', async () => {
    for (const error of [{ response: { status: 422 } }, reject('required', 429), new Error('offline')]) {
        const { requests, dialogs } = mock([error]);
        await assert.rejects(postWithChallenge({}, '/article', draft), e => e === error);
        assert.deepEqual(requests, [draft]);
        assert.equal(dialogs.length, 0);
    }
});

test('existing registration protection sends exactly one token with the first request', async () => {
    const { requests, dialogs, resets } = mock([success], [], ['legacy-token']);
    assert.equal(await postWithChallenge({}, '/register', draft, 'public-test'), success);
    assert.deepEqual(requests, [{ ...draft, [field]: 'legacy-token' }]);
    assert.deepEqual(resets, [42]);
    assert.equal(dialogs.length, 0);
});

test('no script until consent, then a load error can be retried without sending the draft', async () => {
    const { requests, dialogs } = mock([reject('required'), reject('required'), success], [false, true, true], ['fresh']);
    const captcha = window.grecaptcha;
    delete window.grecaptcha;
    document.querySelector = () => null;
    document.createElement = () => Object.assign(new EventTarget(), { remove() {} });
    const urls = [];
    document.head = { append(script) {
        urls.push(script.src);
        if (urls.length === 1) script.dispatchEvent(new Event('error'));
        else {
            window.grecaptcha = captcha;
            window.onRiskCaptchaReady();
        }
    } };

    const form = {};
    assert.equal(await postWithChallenge(form, '/article', draft), null);
    assert.deepEqual(urls, []);
    assert.equal(await postWithChallenge(form, '/article', draft), success);
    assert.equal(urls.length, 2);
    assert(urls.every(url => url === 'https://www.google.com/recaptcha/api.js?onload=onRiskCaptchaReady&render=explicit&hl=zh-TW'));
    assert.deepEqual(requests, [draft, draft, { ...draft, [field]: 'fresh' }]);
    assert.match(dialogs[2].title, /無法完成人機驗證/);
});

test('legacy registration failures require confirmation and never reuse the original token', async () => {
    const invalid = { response: { status: 422, data: { errors: { [field]: ['invalid'] } } } };
    const { requests, dialogs } = mock([invalid, success], [true], ['old', 'new']);
    assert.equal(await postWithChallenge({}, '/register', draft, 'public-test'), success);
    assert.equal(dialogs.length, 1);
    assert.deepEqual(requests.map(request => request[field]), ['old', 'new']);
});

test('manual retries keep the operation after uncertain results, edits and different targets change it', async () => {
    const { ids } = mock([new Error('lost'), success, success, success]);
    const original = { comments: 'Synthetic message' };
    const url = '/cards/30/comments';
    await assert.rejects(postWithChallenge({}, url, original), /lost/);
    await postWithChallenge({}, url, original);
    await postWithChallenge({}, url, { comments: 'Edited message' });
    await postWithChallenge({}, '/cards/31/comments', original);
    assert.equal(ids[0], ids[1]);
    assert.equal(new Set(ids).size, 3);
});

test('file bytes change the key, but filenames and challenge tokens do not', async () => {
    mock([]);
    async function key(bytes, name, token) {
        const body = new FormData();
        body.append('picture', new File([bytes], name));
        body.append('content', 'Test picture');
        body.append(field, token);
        return (await beginSubmission('/picture', body)).id;
    }
    assert.equal(await key('abc', 'a.png', 'old'), await key('abc', 'b.png', 'new'));
    assert.notEqual(await key('abc', 'a.png', 'old'), await key('xyz', 'a.png', 'old'));
});

test('a redirect, a malformed receipt and a held card never display a public link', async () => {
    const { dialogs } = mock([]);
    const responses = [
        { status: 200, data: '<html>login</html>' },
        { status: 201, data: { data: {} } },
        { status: 202, data: { status: 'held' } },
    ];
    const ids = [];
    window.axios.post = async (_, body, { headers }) => {
        ids.push(headers['Idempotency-Key']);
        assert.equal(body, draft);
        return responses.shift();
    };
    const editor = {
        final: null, listItems: ['confirm', 'complete'], $nextTick() {},
        changeSteps(from, to) { assert.deepEqual([from, to], this.listItems); },
    };
    for (const result of [null, null, 'held']) {
        await submitPublication(editor, 'article', draft);
        assert.equal(editor.final, result);
    }
    assert.equal(new Set(ids).size, 1);
    assert.equal(dialogs.length, 2);
    assert(dialogs.every(d => d.icon === 'warning' && !d.html));
});

test('quota countdown uses server seconds and does not auto-submit', async () => {
    const { requests, dialogs } = mock([]);
    const editor = {};
    await showSubmissionError(editor, { response: { status: 429, headers: { 'retry-after': '5' } } });
    assert.equal(editor.retryAfter, 5);
    stopCountdown(editor);
    assert.equal(requests.length, 0);
    assert.equal(dialogs.length, 1);
});

test('two tabs share a pending UUID, a late confirmation cannot retire the next operation', async () => {
    // Separate module instances exercise independent page memory and real Node 24 Web Locks.
    const tab = await import('../../resources/js/frontend/submission.js?second-tab');
    mock([]);
    window.navigator = navigator;
    window.BroadcastChannel = BroadcastChannel;
    const [first, second] = await Promise.all([
        beginSubmission('/tabs', draft),
        tab.beginSubmission('/tabs', draft),
    ]);
    assert.equal(first.id, second.id);
    first.confirm();
    await new Promise(resolve => setTimeout(resolve, 2200));
    const next = await tab.beginSubmission('/tabs', draft);
    assert.notEqual(next.id, first.id);
    second.confirm();
    assert.equal((await beginSubmission('/tabs', draft)).id, next.id);
    next.confirm();
});

test('article receipts distinguish theme and font while ignoring challenge responses', async () => {
    mock([]);
    const start = async body => (await beginSubmission('/styled', body)).id;
    const id = await start(draft);
    assert.equal(await start({ ...draft, [field]: 'new' }), id);
    for (const config of [{ theme: 'pink' }, { font: 'kaiu' }]) {
        assert.notEqual(await start({ ...draft, config: { ...draft.config, ...config } }), id);
    }
});

test('replies share a retry key only for the same parent', async () => {
    mock([]);
    const url = '/cards/7/comments';
    const body = { comments: 'Same local reply' };
    const first = await beginSubmission(url, { ...body, parent_id: 1 });
    assert.equal(first.id, (await beginSubmission(url, { ...body, parent_id: 1 })).id);
    assert.notEqual(first.id, (await beginSubmission(url, { ...body, parent_id: 2 })).id);
    assert.notEqual(first.id, (await beginSubmission(url, body)).id);
});
