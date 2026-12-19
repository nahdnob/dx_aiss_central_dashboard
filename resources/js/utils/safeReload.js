// Pengganti <meta http-equiv="refresh">: sebelum reload, cek dulu server sehat.
// Kalau server sedang error (mis. 502 nginx karena php-cgi penuh), halaman lama
// tetap tampil dan dicoba lagi nanti — halaman error tidak pernah muncul.
const HEALTH_URL = '/up';
const RETRY_MIN = 5000;
const RETRY_MAX = 60000;

async function serverHealthy() {
    try {
        const res = await fetch(HEALTH_URL, { cache: 'no-store' });
        return res.ok;
    } catch {
        return false; // network error / server mati
    }
}

export function initSafeReload(interval) {
    let retry = RETRY_MIN;

    const attempt = async () => {
        // Jangan reload saat user sedang di modal (login / pilih line, dst.)
        if (window.Modal?.activeModal) {
            setTimeout(attempt, RETRY_MIN);
            return;
        }
        if (await serverHealthy()) {
            window.location.reload();
            return;
        }
        console.warn(`Server belum siap, reload ditunda ${retry / 1000}s`);
        setTimeout(attempt, retry);
        retry = Math.min(retry * 2, RETRY_MAX);
    };

    setTimeout(attempt, interval);
}
