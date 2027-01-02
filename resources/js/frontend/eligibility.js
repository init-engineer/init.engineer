// Use the server's whole seconds and monotonic elapsed time, never the device clock.
export function waitMessage(seconds, availableAt) {
    const days = Math.floor(seconds / 86400);
    const hours = Math.floor(seconds / 3600) % 24;
    const minutes = Math.floor(seconds / 60) % 60;
    const duration = [
        days && days + ' 天', hours && hours + ' 小時', minutes && minutes + ' 分鐘',
        seconds < 60 && seconds + ' 秒',
    ].filter(Boolean).join(' ');
    // The API returns an ISO instant in Asia/Taipei, including seconds.
    const time = availableAt.slice(0, 19).replace('T', ' ').replaceAll('-', '/');
    return '註冊滿 7 天才能發言。還需 ' + duration + '，' + time + '（台灣時間）起可發言。';
}

// One clock per editor page, shared by all reply boxes. No account data in storage.
export function trackEligibility(update) {
    let generation = 0, timer;
    function reset() {
        ++generation;
        clearTimeout(timer);
        update('正在確認發言時間…');
    }
    async function refresh() {
        reset();
        if (document.hidden) return;
        const current = generation;
        try {
            const { data } = await window.axios.get('/api/social/cards/eligibility', { timeout: 10000 });
            if (current !== generation) return;
            const rule = data.restriction;
            if (!Object.hasOwn(data, 'restriction')) throw new Error('Missing eligibility status');
            if (rule?.code !== 'registration_wait') {
                update(rule?.message || '');
                return;
            }
            const end = performance.now() + rule.remaining_seconds * 1000;
            function tick() {
                if (current !== generation) return;
                const left = Math.ceil((end - performance.now()) / 1000);
                if (left <= 0) return refresh(); // confirm before enabling, never submit
                update(waitMessage(left, rule.available_at));
                timer = setTimeout(tick, left < 60 ? 1000 : (left % 60 + 1) * 1000);
            }
            tick();
        } catch {
            // A failed refresh must not enable a still-restricted editor.
            if (current === generation) update('暫時無法確認發言時間，請稍後切回此分頁重試。');
        }
    }
    const restore = event => { if (event.persisted) refresh(); };
    document.addEventListener('visibilitychange', refresh);
    window.addEventListener('pageshow', restore);
    refresh();
    return () => {
        ++generation;
        clearTimeout(timer);
        document.removeEventListener('visibilitychange', refresh);
        window.removeEventListener('pageshow', restore);
    };
}

export const eligibility = {
    data: () => ({ waitNotice: '正在確認發言時間…' }),
    mounted() {
        if ('name' in this.$props && this.name === undefined) return;
        this.stopEligibility = trackEligibility(message => { this.waitNotice = message; });
    },
    beforeUnmount() { this.stopEligibility?.(); },
};
