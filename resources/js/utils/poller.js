// Jeda maksimum saat server sedang error (mis. 502), supaya tidak dibanjiri request.
const MAX_BACKOFF = 60000;

export function createPoller(task, interval = 5000) {
    let timer;
    let running = false;
    let failures = 0;

    // Normal: `interval`. Setelah gagal: interval × 2^failures, maksimal MAX_BACKOFF.
    const nextDelay = () =>
        failures === 0 ? interval : Math.min(interval * 2 ** failures, Math.max(MAX_BACKOFF, interval));

    const schedule = () => {
        clearTimeout(timer);
        if (running && !document.hidden) timer = setTimeout(run, nextDelay());
    };

    const run = async () => {
        try {
            await task();
            failures = 0;
        } catch (e) {
            failures++;
            console.error(e);
        } finally {
            schedule();
        }
    };

    const onVisibility = () => {
        if (document.hidden) clearTimeout(timer);
        else if (running) run();
    };

    return {
        start() {
            if (running) return;
            running = true;
            document.addEventListener('visibilitychange', onVisibility);
            schedule();
        },
        stop() {
            running = false;
            clearTimeout(timer);
            document.removeEventListener('visibilitychange', onVisibility);
        },
    };
}
