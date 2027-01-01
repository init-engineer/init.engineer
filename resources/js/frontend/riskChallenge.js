import { beginSubmission, isContentReceipt, showSubmissionError } from './submission.js';

// The existing login widget may already be using this script. Never load it on import.
const scriptUrl = 'https://www.google.com/recaptcha/api.js';
const field = 'g-recaptcha-response';
const pending = new WeakSet();

function loadCaptcha() {
    if (window.grecaptcha?.render) return Promise.resolve(window.grecaptcha);

    return new Promise((resolve, reject) => {
        const existing = document.querySelector('script[src^="' + scriptUrl + '"]');
        const script = existing || document.createElement('script');
        const timeout = setTimeout(failed, 10000);

        function cleanup() {
            clearTimeout(timeout);
            script.removeEventListener('error', failed);
            script.removeEventListener('load', loaded);
            if (!existing) delete window.onRiskCaptchaReady;
        }
        function failed() {
            cleanup();
            if (!existing) script.remove();
            reject();
        }
        function ready() {
            cleanup();
            resolve(window.grecaptcha);
        }
        function loaded() {
            if (window.grecaptcha?.ready) window.grecaptcha.ready(ready);
            else failed();
        }

        script.addEventListener('error', failed);
        if (existing) {
            // Do not replace initializeCaptcha or execute a login form's widget.
            if (window.grecaptcha?.ready) loaded();
            else script.addEventListener('load', loaded);
        } else {
            window.onRiskCaptchaReady = ready;
            script.src = scriptUrl + '?onload=onRiskCaptchaReady&render=explicit&hl=zh-TW';
            script.async = true;
            document.head.append(script);
        }
    });
}

async function solve(siteKey) {
    const captcha = await loadCaptcha();
    // Outside all forms, so the widget cannot append its response to another submission.
    const container = document.createElement('div');
    document.body.append(container);
    let widget;
    let timeout;
    try {
        return await new Promise((resolve, reject) => {
            timeout = setTimeout(reject, 120000);
            widget = captcha.render(container, {
                sitekey: siteKey,
                size: 'invisible',
                callback: token => token ? resolve(token) : reject(),
                'expired-callback': reject,
                'error-callback': reject,
            });
            captcha.execute(widget)?.catch(reject);
        });
    } finally {
        clearTimeout(timeout);
        if (widget !== undefined) captcha.reset(widget);
        container.remove();
    }
}

function withToken(body, token) {
    if (!(body instanceof FormData)) return { ...body, [field]: token };

    const copy = new FormData();
    for (const [name, value] of body) copy.append(name, value);
    copy.set(field, token);
    return copy;
}

const prompts = {
    required: '請完成人機驗證',
    invalid: '人機驗證未通過',
    expired_or_duplicate: '驗證已過期或使用過',
    unavailable: '無法完成人機驗證',
};

async function unavailable() {
    await window.Swal.fire({
        icon: 'warning',
        title: '暫時無法驗證',
        text: '內容仍在本頁，請稍後再試。',
        confirmButtonText: '返回編輯',
        allowOutsideClick: false,
    });
    return null;
}

// A retry is safe only after an explicit pre-write rejection. Never replay an
// ambiguous response, transport error, ordinary validation failure or rate limit.
export async function postWithChallenge(owner, url, body, registrationKey, accepted = isContentReceipt) {
    if (pending.has(owner)) return null;
    pending.add(owner);
    try {
        const operation = await beginSubmission(url, body);
        const headers = { Accept: 'application/json', 'Idempotency-Key': operation.id };
        let key = registrationKey;
        let prompt;
        while (true) {
            if (prompt) {
                const answer = await window.Swal.fire({
                    title: prompts[prompt],
                    text: '內容仍在本頁，驗證通過後才送出。',
                    showCancelButton: true,
                    confirmButtonText: prompt === 'required' ? '驗證並送出' : '重新驗證並送出',
                    cancelButtonText: '返回編輯',
                    reverseButtons: true,
                    focusCancel: true,
                    allowOutsideClick: false,
                });
                if (!answer.isConfirmed) return null;
            }

            let payload = body;
            if (key !== undefined) {
                if (!key) return await unavailable();
                try {
                    payload = withToken(body, await solve(key));
                } catch {
                    prompt = 'unavailable';
                    continue;
                }
            }

            try {
                const response = await window.axios.post(url, payload, { headers });
                // A redirect to HTML or a malformed success is still an uncertain result.
                if (!accepted(response)) throw new Error('Missing submission receipt');
                operation.confirm();
                return response;
            } catch (error) {
                const { status, data } = error.response || {};
                if (registrationKey && status === 422 && data?.errors?.[field]
                    && Object.keys(data.errors).length === 1) {
                    prompt = 'invalid';
                    continue;
                }
                if (data?.code !== 'risk_challenge' || ![422, 503].includes(status)) throw error;
                if (status === 503 || !data.site_key || !['required', 'invalid', 'expired_or_duplicate'].includes(data.status)) {
                    return await unavailable();
                }
                prompt = data.status;
                key = data.site_key;
            }
        }
    } finally {
        pending.delete(owner);
    }
}

// Only the Blade partial opts into the JSON flow. Capture before plugins.js
// disables every submit button. Keep input, checkbox and file state in the form.
export function bindRiskForms() {
    for (const marker of document.querySelectorAll('[data-risk-challenge], [data-verification-resend]')) {
        const form = marker.closest('form');
        const { registrationSitekey, successUrl } = marker.dataset;
        const accepted = ({ status, data }) => successUrl
            ? status === 201 && Array.isArray(data)
            : status === 204 || (status === 202 && Array.isArray(data));
        let busy = false;
        let retryAfter = 0;
        form.addEventListener('submit', async event => {
            event.preventDefault();
            event.stopImmediatePropagation();
            if (busy || retryAfter) return;

            const buttons = Array.from(form.querySelectorAll('[type="submit"]:enabled'));
            const labels = buttons.map(button => button.textContent);
            const refresh = () => buttons.forEach((button, index) => {
                button.disabled = busy || retryAfter > 0;
                button.textContent = retryAfter ? retryAfter + ' 秒後可重試' : labels[index];
            });
            busy = true;
            refresh();
            try {
                const response = await postWithChallenge(form, form.action, new FormData(form), registrationSitekey, accepted);
                if (!response) return;
                if (successUrl) {
                    window.location.assign(successUrl);
                } else {
                    await window.Swal.fire({
                        icon: 'success',
                        title: response.status === 202 ? '驗證信已寄出' : '信箱已驗證',
                        confirmButtonText: '知道了',
                    });
                }
            } catch (error) {
                await showSubmissionError(form, error, seconds => {
                    retryAfter = seconds;
                    refresh();
                });
            } finally {
                busy = false;
                refresh();
            }
        }, true);
    }
}
