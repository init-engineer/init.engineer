import { ref } from 'vue';

export function useReview({ cid, point, yes, no }) {
    const choice = ref(point == null ? null : point > 0);
    const count = ref(yes == null ? null : { yes, no });
    const pending = ref(null);
    const error = ref('');

    // A failed POST may have reached the server. Recheck that row before allowing another vote.
    async function request(action) {
        if (pending.value !== null || choice.value !== null) return;
        pending.value = action;
        error.value = '';

        try {
            const url = '/api/social/cards/' + cid;
            const { data } = action === 'check'
                ? await window.axios.get(url + '/voted')
                : await window.axios.post(url + '/voting/' + (action === 'yes' ? 1 : 0));

            if (action === 'check' && data?.voted === false) {
                count.value = data.count ?? null;
                return;
            }
            if (data?.voted !== true || typeof data.selector !== 'boolean' || !data.count) {
                throw new Error('Invalid vote response');
            }
            choice.value = data.selector;
            count.value = data.count;
        } catch (failure) {
            const { status, data } = failure.response ?? {};
            if (status === 403 && data?.redirect) {
                const target = new URL(data.redirect, window.location.origin);
                if (target.origin === window.location.origin) {
                    window.location.assign(target.href);
                    return;
                }
            }
            if (status === 401 || status === 419) {
                error.value = '登入已過期，請重新整理頁面。';
            } else if (status === 429) {
                error.value = '操作太頻繁，請稍後再試。';
            } else if (status === 403 && data?.message) {
                error.value = data.message;
            } else {
                error.value = '無法確認投票結果，請再試一次。';
            }
        } finally {
            pending.value = null;
        }
    }

    return { choice, count, pending, error, request };
}
