// Chart cycle time (partials cycletimes/realtime-chart & trend-chart).
// Data chart ada di <script type="application/json" data-ct-chart-config> di dalam card,
// jadi chart bisa dibangun ulang setelah card diganti auto-refresh (innerHTML tidak menjalankan script).
//
// Struktur card:
//   <canvas data-ct-chart="realtime|trend"></canvas>
//   <script type="application/json" data-ct-chart-config>{...}</script>

// Pilihan POS per chart, supaya tidak reset setiap auto-refresh
const posState = new Map();

// Chart.js dari CDN (punya plugin annotation untuk garis SCL / target / UCL / LCL).
// Jangan pakai window.Chart langsung: app.js menimpanya dengan build Vite tanpa annotation.
const getChart = () => window.CdnChart ?? window.Chart;
const MA_KEY = 'ct-trend-ma';
const MODE_KEY = 'ct-data-mode';

// Sumber data dari tombol filter [data-ct-data-mode] (aria-pressed):
//   aktif → 'filtered' (hanya status OK, LCL..UCL), nonaktif → 'all' (semua pembacaan).
// Tanpa tombol → null, chart pakai perilaku default (bar: OK saja, scatter: semua).
const dataMode = () => {
    const btn = document.querySelector('[data-ct-data-mode]');
    return btn ? (btn.getAttribute('aria-pressed') === 'true' ? 'filtered' : 'all') : null;
};

const readConfig = (canvas) => {
    const card = canvas.closest('[data-ct-chart-card]');
    const el = card?.querySelector('[data-ct-chart-config]');
    return el ? { card, config: JSON.parse(el.textContent) } : null;
};

/* =====================================================================
 |  REALTIME: bar rata-rata CT per POS hari ini
 * ===================================================================== */

function buildRealtime(canvas, { labels, durations: okDurations, durationsAll, scl, maxTime }, animate) {
    // Mode 'all' → avg semua pembacaan (jika dikirim server)
    const durations = dataMode() === 'all' && durationsAll ? durationsAll : okDurations;

    // Tampilkan nilai cycle time di tengah setiap bar
    const barValueLabels = {
        id: 'barValueLabels',
        afterDatasetsDraw(chart) {
            const { ctx } = chart;
            const meta = chart.getDatasetMeta(0);
            ctx.save();
            ctx.font = 'bold 16px sans-serif';
            ctx.textAlign = 'center';
            ctx.textBaseline = 'middle';
            ctx.fillStyle = '#111827';
            meta.data.forEach((bar, i) => {
                const value = durations[i];
                if (value === null || value === undefined) return;
                // Lewati bar yang terlalu pendek untuk memuat teks
                if (bar.base - bar.y < 24) return;
                ctx.fillText(Number(value).toFixed(1) + 's', bar.x, (bar.y + bar.base) / 2);
            });
            ctx.restore();
        },
    };

    return new (getChart())(canvas.getContext('2d'), {
        type: 'bar',
        plugins: [barValueLabels],
        data: {
            labels,
            datasets: [{
                label: 'Cycle Time (s)',
                data: durations,
                // Gaya sama dengan chart rata-rata per jam: isi transparan + garis tepi
                backgroundColor: durations.map(v => v > scl ? 'rgba(239, 68, 68, 0.5)' : 'rgba(34, 197, 94, 0.5)'),
                borderColor: durations.map(v => v > scl ? 'rgba(239, 68, 68, 1)' : 'rgba(34, 197, 94, 1)'),
                borderWidth: 2,
                borderRadius: 4,
                barPercentage: 0.9,
                categoryPercentage: 0.9,
                maxBarThickness: 72,
            }],
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            animation: animate ? undefined : false,
            scales: {
                y: {
                    beginAtZero: true,
                    max: maxTime > 0 ? maxTime + 5 : undefined,
                    grid: { color: '#f3f4f6', drawBorder: false },
                    ticks: { font: { size: 11, weight: 'bold' }, color: '#6b7280', callback: v => v + 's' },
                },
                x: {
                    grid: { display: false },
                    ticks: { font: { size: 11, weight: '600' }, color: '#4b5563' },
                },
            },
            plugins: {
                legend: { display: false },
                datalabels: { display: false },
                tooltip: {
                    backgroundColor: '#111827',
                    titleFont: { size: 12, weight: 'bold' },
                    bodyFont: { size: 12 },
                    padding: 12,
                    cornerRadius: 10,
                    displayColors: false,
                    callbacks: {
                        label: ctx => ` ${ctx.parsed.y.toFixed(2)}s  ${ctx.parsed.y > scl ? '⚠ Abnormal' : '✓ Normal'}`,
                    },
                },
                annotation: {
                    annotations: {
                        sclLine: {
                            type: 'line',
                            yMin: scl,
                            yMax: scl,
                            borderColor: 'rgba(239,68,68,0.90)',
                            borderWidth: 2,
                            borderDash: [6, 4],
                            label: {
                                display: true,
                                content: 'SCL ' + scl + 's',
                                position: 'end',
                                backgroundColor: 'rgba(239,68,68,0.85)',
                                color: '#fff',
                                font: { size: 11, weight: 'bold' },
                                padding: { x: 8, y: 4 },
                                borderRadius: 6,
                            },
                        },
                    },
                },
            },
        },
    });
}

/* =====================================================================
 |  TREND: scatter seluruh pembacaan + moving average, batas UCL/LCL & target
 * ===================================================================== */

// Warna: titik dalam range (normal) kuning sebagai fokus, di luar range (> UCL / < LCL) abu
const COLOR = {
    normal: 'rgba(234,179,8,0.75)',    // yellow-500
    high:   'rgba(156,163,175,0.6)',   // gray-400
    low:    'rgba(156,163,175,0.6)',   // gray-400
    ma:     '#4338ca',                 // indigo-700: kontras jelas di atas titik kuning & putih
    halo:   '#ffffff',                 // garis putih di bawah MA, memisahkan dari titik
};

const fmt = v => `${v.toFixed(2)}s`;
const median = values => {
    const s = [...values].sort((a, b) => a - b), m = Math.floor(s.length / 2);
    return s.length % 2 ? s[m] : (s[m - 1] + s[m]) / 2;
};

// Moving average N nilai valid terakhir. Nilai null (off-scale) dilewati agar
// pembacaan ekstrem (mis. awal shift / mesin berhenti) tidak menyeret garis MA.
function movingAverage(values, size) {
    const win = [];
    let sum = 0;
    return values.map(v => {
        if (v !== null) {
            win.push(v);
            sum += v;
            if (win.length > size) sum -= win.shift();
        }
        return win.length ? sum / win.length : null;
    });
}

function buildTrend(canvas, card, { data: raw, radius: RADIUS, target, ucl, lcl, exceptTime = 0 }) {
    const chartId   = canvas.id;
    const posSelect = card.querySelector('[data-trend-pos]');
    const maSelect  = card.querySelector('[data-trend-ma]');
    const statsEl   = card.querySelector('[data-trend-stats]');

    // Skala Y: cukup ruang di atas UCL; nilai di atasnya digambar di tepi (off-scale)
    const yMax = ucl > 0 ? Math.ceil((ucl * 1.35) / 5) * 5 : undefined;

    // Status per titik: pakai batas pattern bila ada, jika tidak pakai status dari sensor
    const classify = d => {
        if (ucl > 0 && d.y > ucl) return 'high';
        if (lcl > 0 && d.y < lcl) return 'low';
        if (ucl > 0 || lcl > 0)   return 'normal';
        return d.status == 1 ? 'normal' : 'high';
    };

    // Mode 'filtered' → hanya pembacaan status OK (sama dengan summary)
    // Mode 'all'      → semua pembacaan, kecuali except time (> except_time pattern; 0 = tanpa batas)
    const isExcept = d => exceptTime > 0 && d.y > exceptTime;
    const mode = dataMode();
    const all = raw.map(d => ({ ...d, y: Number(d.y) })).map(d => ({ ...d, kind: classify(d) }))
        .filter(d => (mode === 'filtered' ? d.status == 1 : mode === 'all' ? !isExcept(d) : true));

    const savedMa = (() => { try { return localStorage.getItem(MA_KEY); } catch { return null; } })();
    maSelect.value = [...maSelect.options].some(o => o.value === savedMa) ? savedMa : '50';

    const savedPos = posState.get(chartId) ?? '';
    posSelect.value = [...posSelect.options].some(o => o.value === savedPos) ? savedPos : '';

    const filterRows = () => (posSelect.value ? all.filter(d => d.pos === posSelect.value) : all);
    let rows = filterRows();

    function buildDatasets() {
        const maSize = Number(maSelect.value);
        const point  = kind => rows.map((d, i) => d.kind === kind
            ? { x: i, y: yMax ? Math.min(d.y, yMax) : d.y }
            : null).filter(Boolean);
        // Titik di atas skala → segitiga di tepi atas
        const highStyles = rows.filter(d => d.kind === 'high')
            .map(d => (yMax && d.y > yMax ? 'triangle' : 'circle'));

        const sets = [
            { label: 'Normal', data: point('normal'), backgroundColor: COLOR.normal, pointRadius: RADIUS, pointHoverRadius: RADIUS * 2, order: 3 },
            { label: 'Low',    data: point('low'),    backgroundColor: COLOR.low,    pointRadius: RADIUS, pointHoverRadius: RADIUS * 2, order: 2 },
            { label: 'High',   data: point('high'),   backgroundColor: COLOR.high,   pointRadius: RADIUS,
              pointStyle: highStyles, pointHoverRadius: RADIUS * 2, order: 1 },
        ];

        if (maSize > 0) {
            const ma = movingAverage(rows.map(d => (yMax && d.y > yMax ? null : d.y)), maSize);
            const maPoints = ma.map((y, i) => ({ x: i, y })).filter(p => p.y !== null);
            const line = { type: 'line', data: maPoints, pointRadius: 0, pointHoverRadius: 0, tension: 0.25, fill: false };
            // Halo putih 4px di bawah garis MA (order lebih besar = digambar lebih dulu)
            sets.push({ ...line, label: 'MA halo', halo: true, borderColor: COLOR.halo, borderWidth: 4, order: 0.5 });
            sets.push({ ...line, label: `MA ${maSize}`, borderColor: COLOR.ma, borderWidth: 2, order: 0 });
        }
        return sets;
    }

    function renderStats() {
        const n    = rows.length;
        const high = rows.filter(d => d.kind === 'high').length;
        const low  = rows.filter(d => d.kind === 'low').length;
        const ys   = rows.map(d => d.y);
        const avg  = ys.reduce((a, b) => a + b, 0) / (n || 1);
        const pct  = v => n ? ((v / n) * 100).toFixed(1) + '%' : '-';
        const item = (label, value, cls = 'text-slate-700') =>
            `<span>${label} <b class="${cls} font-bold">${value}</b></span>`;

        statsEl.innerHTML = [
            item('Readings', n.toLocaleString()),
            item('Normal', `${(n - high - low).toLocaleString()} (${pct(n - high - low)})`, 'text-yellow-600'),
            item('&gt; UCL', `${high.toLocaleString()} (${pct(high)})`, 'text-gray-500'),
            low ? item('&lt; LCL', `${low.toLocaleString()} (${pct(low)})`, 'text-gray-500') : '',
            item('Avg', n ? fmt(avg) : '-', avg > target && target > 0 ? 'text-red-600' : 'text-slate-700'),
            item('Median', n ? fmt(median(ys)) : '-'),
            target > 0 ? item('Target', fmt(target), 'text-emerald-700') : '',
        ].join('');
    }

    const hLine = (value, color, dash = []) => ({
        type: 'line', yMin: value, yMax: value, display: value > 0,
        borderColor: color, borderWidth: 2, borderDash: dash,
    });

    const chart = new (getChart())(canvas.getContext('2d'), {
        type: 'scatter',
        data: { datasets: buildDatasets() },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            animation: false,
            scales: {
                x: {
                    type: 'linear',
                    min: 0,
                    max: Math.max(rows.length - 1, 1),
                    ticks: {
                        font: { size: 11 }, color: '#6b7280', maxTicksLimit: 12, maxRotation: 0,
                        // Label jam hanya untuk indeks yang benar-benar ada (hindari angka "5000")
                        callback: v => Number.isInteger(v) && rows[v] ? rows[v].x : '',
                    },
                    grid: { color: '#f3f4f6' },
                },
                y: {
                    beginAtZero: true,
                    max: yMax,
                    grid: { color: '#f3f4f6' },
                    ticks: { font: { size: 11, weight: 'bold' }, color: '#6b7280', callback: v => v + 's' },
                },
            },
            plugins: {
                legend: { display: false },
                datalabels: { display: false },
                tooltip: {
                    backgroundColor: '#111827',
                    titleFont: { size: 11, weight: 'bold' },
                    bodyFont: { size: 11 },
                    padding: 10,
                    cornerRadius: 8,
                    displayColors: false,
                    filter: item => !item.dataset.halo,   // halo bukan data
                    callbacks: {
                        title: items => rows[items[0].parsed.x]?.x ?? '',
                        label: item => {
                            if (item.dataset.type === 'line') return ` ${item.dataset.label}: ${fmt(item.parsed.y)}`;
                            const d = rows[item.parsed.x];
                            const status = { normal: '✓ Normal', high: '⚠ Above UCL', low: '⚠ Below LCL' }[d.kind];
                            return ` ${d.pos ?? d.sensor} · ${fmt(d.y)}  ${status}`;
                        },
                    },
                },
                annotation: {
                    annotations: {
                        ucl:    hLine(ucl, 'rgba(239,68,68,0.85)'),
                        lcl:    hLine(lcl, 'rgba(239,68,68,0.85)'),
                        target: hLine(target, 'rgba(5,150,105,0.9)', [6, 4]),
                    },
                },
            },
        },
    });

    function update() {
        rows = filterRows();
        chart.options.scales.x.max = Math.max(rows.length - 1, 1);
        chart.data.datasets = buildDatasets();
        chart.update();
        renderStats();
    }

    // onchange (bukan addEventListener): chart bisa dibangun ulang di select yang sama (ganti mode data)
    posSelect.onchange = () => {
        posState.set(chartId, posSelect.value);
        update();
    };
    maSelect.onchange = () => {
        try { localStorage.setItem(MA_KEY, maSelect.value); } catch { /* abaikan */ }
        update();
    };
    renderStats();
    return chart;
}

/* =====================================================================
 |  INIT
 * ===================================================================== */

// Hapus instance Chart.js yang canvas-nya sudah diganti auto-refresh (hindari memory leak)
function destroyDetached() {
    Object.values(getChart()?.instances ?? {}).forEach((chart) => {
        if (!chart.canvas?.isConnected) chart.destroy();
    });
}

// Tombol filter: pulihkan pilihan terakhir, lalu bangun ulang chart saat diklik
function bindDataMode() {
    const btn = document.querySelector('[data-ct-data-mode]');
    if (!btn || btn.dataset.bound) return;
    btn.dataset.bound = '1';

    // Status tombol + badge ON/OFF di popover
    const status = document.querySelector('[data-ct-data-mode-status]');
    const setPressed = (on) => {
        btn.setAttribute('aria-pressed', on ? 'true' : 'false');
        if (!status) return;
        status.textContent = on ? 'On' : 'Off';
        status.classList.toggle('bg-sky-100', on);
        status.classList.toggle('text-sky-700', on);
        status.classList.toggle('bg-gray-100', !on);
        status.classList.toggle('text-gray-600', !on);
    };

    const saved = (() => { try { return localStorage.getItem(MODE_KEY); } catch { return null; } })();
    setPressed(saved !== 'all');

    btn.addEventListener('click', () => {
        setPressed(dataMode() !== 'filtered');
        try { localStorage.setItem(MODE_KEY, dataMode()); } catch { /* abaikan */ }
        document.querySelectorAll('canvas[data-ct-chart]').forEach(c => getChart()?.getChart(c)?.destroy());
        initCycleTimeCharts(document, { animate: false });
    });
}

export function initCycleTimeCharts(root = document, { animate = true } = {}) {
    const Chart = getChart();
    if (!Chart) return;
    bindDataMode();
    destroyDetached();

    root.querySelectorAll('canvas[data-ct-chart]').forEach((canvas) => {
        if (Chart.getChart(canvas)) return; // sudah dibangun
        const found = readConfig(canvas);
        if (!found) return;

        if (canvas.dataset.ctChart === 'realtime') buildRealtime(canvas, found.config, animate);
        if (canvas.dataset.ctChart === 'trend') buildTrend(canvas, found.card, found.config);
    });
}
