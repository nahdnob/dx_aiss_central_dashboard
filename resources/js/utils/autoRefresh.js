import { fetchHtml, fetchJson } from '../services/http';
import { createPoller } from './poller';

const pollers = new WeakMap();

export function initAutoRefresh(root = document) {
    root.querySelectorAll('[data-refresh-url]').forEach((el) => {
        if (pollers.has(el)) return; // sudah aktif

        const interval = Number(el.dataset.refreshInterval) || 5000;

        const poller = createPoller(async () => {
            if (!el.isConnected) {
                poller.stop();
                pollers.delete(el);
                return;
            }

            const url = el.dataset.refreshUrl + window.location.search;

            if (el.dataset.refreshMode === 'slots') {
                // Endpoint mengembalikan { slotName: html, ... } → isi tiap [data-refresh-slot]
                const parts = await fetchJson(url);
                if (parts === null) return;

                el.querySelectorAll('[data-refresh-slot]').forEach((slot) => {
                    const html = parts[slot.dataset.refreshSlot];
                    // Lewati slot yang sedang dipakai user (mis. dropdown/form sedang difokus)
                    if (slot.contains(document.activeElement)) return;
                    if (typeof html === 'string') slot.innerHTML = html;
                });
            } else {
                const html = await fetchHtml(url);
                if (html === null) return;

                el.innerHTML = html;
            }
            el.dispatchEvent(new CustomEvent('refresh:updated', { bubbles: true }));
        }, interval);

        pollers.set(el, poller);
        poller.start();
    });
}

export function stopAutoRefresh(el) {
    pollers.get(el)?.stop();
    pollers.delete(el);
}