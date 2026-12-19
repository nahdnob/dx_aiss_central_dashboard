import { initSafeReload } from '../utils/safeReload';

// Interval (detik) dari <meta name="safe-reload" content="60">
const meta = document.querySelector('meta[name="safe-reload"]');
const seconds = Number(meta?.content) || 60;

initSafeReload(seconds * 1000);
