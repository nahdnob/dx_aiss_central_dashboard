import { initCycleTimeCharts } from '../utils/cycleTimeCharts';

document.addEventListener('DOMContentLoaded', () => initCycleTimeCharts());

// Setelah auto-refresh mengganti isi card, bangun ulang chart-nya (tanpa animasi masuk)
document.addEventListener('refresh:updated', (e) => initCycleTimeCharts(e.target, { animate: false }));
