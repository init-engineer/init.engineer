// The server owns the receipt. Share only its random UUID across live tabs,
// never a draft, file, token, email or password. Nothing goes into Web Storage.
const operations = new Map();
const receiptLifetime = 600_000;
const doubleClickWindow = 2_000;

async function digest(bytes) {
    const hash = await crypto.subtle.digest('SHA-256', bytes);
    return Array.from(new Uint8Array(hash), n => n.toString(16).padStart(2, '0')).join('');
}

async function operationName(url, body) {
    const read = key => body instanceof FormData ? body.get(key) : body[key];
    const file = read('picture');
    const session = document.head?.querySelector?.('meta[name="csrf-token"]')?.content;
    const config = read('config');
    const fields = [
        config?.theme ?? read('config[theme]'), config?.font ?? read('config[font]'),
        session, url, read('content'), read('comments'), read('reply'), read('parent_id'), read('name'), read('email'),
        file ? await digest(await file.arrayBuffer()) : null,
    ];
    return 'posting:' + await digest(new TextEncoder().encode(JSON.stringify(fields))) + ':';
}

function retain(name, id, release = () => {}) {
    const channel = window.BroadcastChannel && new window.BroadcastChannel('posting-confirmed');
    const dispose = () => {
        operations.delete(name);
        channel?.close();
        release();
    };
    let timer = setTimeout(dispose, receiptLifetime);
    timer.unref?.();
    const confirmed = () => {
        clearTimeout(timer);
        timer = setTimeout(dispose, doubleClickWindow);
        timer.unref?.();
    };
    if (channel) channel.onmessage = event => {
        if (event.data === id) confirmed();
    };
    const operation = {
        id,
        confirm() {
            // Another tab may already have confirmed and retired this UUID
            // while our challenge or HTTP response was still in flight.
            if (operations.get(name) !== operation) return;
            channel?.postMessage(id);
            confirmed();
        },
    };
    operations.set(name, operation);
    return operation;
}

export async function beginSubmission(url, body) {
    const name = await operationName(url, body);
    const locks = window.navigator?.locks;
    if (!locks?.query) return operations.get(name) || retain(name, crypto.randomUUID());

    // Serialize only the key lookup. The shared lock keeps the key discoverable
    // while an HTTP request, a challenge or an uncertain result is outstanding.
    return locks.request(name, async () => {
        if (operations.has(name)) return operations.get(name);
        const { held } = await locks.query();
        const previous = held.find(lock => lock.name.startsWith(name) && lock.name !== name);
        const id = previous?.name.slice(name.length) || crypto.randomUUID();
        return new Promise((resolve, reject) => {
            locks.request(name + id, { mode: 'shared' }, () =>
                new Promise(release => resolve(retain(name, id, release)))
            ).catch(reject);
        });
    });
}

export function isContentReceipt({ status, data }) {
    if (status === 202) return data?.status === 'held';
    return [200, 201].includes(status) && Number.isSafeInteger(data?.data?.id) && data.data.id > 0;
}

const cooldowns = new WeakMap();

export function stopCountdown(owner) {
    clearTimeout(cooldowns.get(owner));
    cooldowns.delete(owner);
}

function countdown(owner, seconds, update) {
    stopCountdown(owner);
    const until = Date.now() + seconds * 1000;
    const tick = () => {
        const remaining = Math.max(0, Math.ceil((until - Date.now()) / 1000));
        update(remaining);
        if (remaining) cooldowns.set(owner, setTimeout(tick, 1000));
        else cooldowns.delete(owner);
    };
    tick();
}

export function showSubmissionError(owner, error, update = seconds => owner.retryAfter = seconds) {
    const { status, data, headers } = error.response || {};
    let text = '無法確認送出結果。請保留本頁，確認後再試，避免重複送出。';
    if (status === 429) {
        const seconds = Number(data?.retry_after || headers?.['retry-after']);
        if (Number.isSafeInteger(seconds) && seconds > 0) countdown(owner, seconds, update);
        text = data?.preserve_input && data.message || '操作過於頻繁，請稍後再試。';
    } else if (status === 422) {
        text = Object.values(data?.errors || {}).flat()[0] || '請檢查輸入內容後再試。';
    } else if ([403, 409].includes(status)) {
        text = data?.message || '目前無法送出，請確認帳號與發言狀態。';
    } else if ([401, 419].includes(status)) {
        text = '登入已逾時。請先保存輸入內容，再重新登入。';
    }
    return window.Swal.fire({
        icon: 'warning',
        title: '請確認送出結果',
        text,
        confirmButtonText: '返回編輯',
    });
}
