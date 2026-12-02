{{-- Params: $data (wajib), $pattern, $chartId, $height, $fill, $class, $title, $subtitle, $pointRadius --}}
@php
    $pattern  = $pattern ?? null;
    $pointRadius = $pointRadius ?? 2.5;    // radius titik scatter (px)
    $chartId  = $chartId ?? 'scatterChart';
    $height   = $height ?? 'h-96';
    $fill     = $fill ?? false; // true: chart mengisi tinggi card (card diberi tinggi dari luar)
    $title    = $title ?? 'Cycle Time Trend';
    $subtitle = $subtitle ?? null;
    $posOptions = collect($data)->pluck('pos')->filter()->unique()->sort(SORT_NATURAL)->values();
    $maOptions  = [0 => 'Off', 10 => '10', 25 => '25', 50 => '50', 100 => '100', 200 => '200'];
@endphp

{{-- Cycle Time Trend: scatter seluruh pembacaan sensor + moving average, dengan batas UCL/LCL dan target --}}
<div class="bg-white rounded-2xl border border-gray-200 shadow-sm overflow-hidden flex flex-col {{ $class ?? '' }}" data-trend-card="{{ $chartId }}">
    <div class="px-4 py-3 border-b border-gray-100 flex flex-wrap items-center justify-between gap-3 shrink-0">
        <div class="min-w-0">
            <h3 class="font-bold text-gray-900 text-sm tracking-tight flex items-center gap-2">
                <span class="w-2.5 h-2.5 rounded-full bg-red-500"></span>
                <span class="text-sm font-bold text-slate-700 uppercase">{{ $title }}</span>
            </h3>
            @if ($subtitle)
                <p class="mt-0.5 ml-[18px] text-[11px] text-gray-500">{{ $subtitle }}</p>
            @endif
        </div>

        @if (count($data) > 0)
            <div class="flex flex-wrap items-center gap-3">
                {{-- Filter POS --}}
                <label class="flex items-center gap-1.5 text-[11px] font-bold uppercase tracking-wider text-gray-500">
                    Pos
                    <select data-trend-pos class="rounded-lg border border-gray-300 bg-white py-1 pl-2 pr-7 text-xs font-semibold text-gray-700 shadow-sm hover:border-gray-400 focus:outline-none focus:ring-2 focus:ring-sky-400">
                        <option value="">All</option>
                        @foreach ($posOptions as $pos)
                            <option value="{{ $pos }}">{{ $pos }}</option>
                        @endforeach
                    </select>
                </label>
                {{-- Periode moving average --}}
                <label class="flex items-center gap-1.5 text-[11px] font-bold uppercase tracking-wider text-gray-500" title="Moving average of the last N readings">
                    MA
                    <select data-trend-ma class="rounded-lg border border-gray-300 bg-white py-1 pl-2 pr-7 text-xs font-semibold text-gray-700 shadow-sm hover:border-gray-400 focus:outline-none focus:ring-2 focus:ring-sky-400">
                        @foreach ($maOptions as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
            </div>
        @endif
    </div>

    @if (count($data) > 0)
        {{-- Ringkasan data yang sedang ditampilkan (ikut filter POS) + legenda --}}
        <div class="px-4 pt-3 flex flex-wrap items-center justify-between gap-x-6 gap-y-2 shrink-0">
            <div class="flex flex-wrap items-center gap-x-5 gap-y-1 text-xs text-gray-500 tabular-nums" data-trend-stats></div>
            <div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-[11px] font-bold uppercase tracking-wider text-gray-500">
                <span class="flex items-center gap-1.5" title="Values above the chart scale, drawn at the top edge"><span class="w-0 h-0 border-x-[5px] border-x-transparent border-b-[8px] border-b-gray-400 inline-block"></span> Off-scale</span>
                <span class="flex items-center gap-1.5"><span class="w-6 border-t-[3px] border-sky-500 inline-block"></span> MA</span>
                <span class="flex items-center gap-1.5"><span class="w-6 border-t-2 border-dashed border-emerald-600 inline-block"></span> Target</span>
                <span class="flex items-center gap-1.5"><span class="w-6 border-t-2 border-red-500 inline-block"></span> UCL / LCL</span>
            </div>
        </div>
    @endif

    <div @class(['p-4 flex-1 min-h-0 flex flex-col' => $fill, 'p-4' => !$fill])>
        @if (count($data) > 0)
        <div @class(['relative w-full', 'flex-1 min-h-0' => $fill, $height => !$fill])>
            <canvas id="{{ $chartId }}"></canvas>
        </div>
        @else
        <div @class(['flex flex-col items-center justify-center text-gray-400', 'flex-1' => $fill, 'h-64' => !$fill])>
            <svg class="w-10 h-10 mb-2 opacity-30" fill="none" stroke="currentColor" viewBox="0 0 24 24"><circle cx="6" cy="6" r="1.5" fill="currentColor"/><circle cx="12" cy="10" r="1.5" fill="currentColor"/><circle cx="18" cy="4" r="1.5" fill="currentColor"/></svg>
            <p class="text-sm italic">No data to plot for the selected period.</p>
        </div>
        @endif
    </div>
</div>

@pushOnce('scripts', 'chartjs-cdn')
    <script src="{{ asset('vendor/chartjs/chart.umd.min.js') }}"></script>
    <script src="{{ asset('vendor/chartjs/chart-defaults.js') }}"></script>
    <script src="{{ asset('vendor/chartjs/chartjs-plugin-annotation.min.js') }}"></script>
@endPushOnce

@if (count($data) > 0)
    @push('scripts')
        <script>
            (function () {
                const CdnChart = window.Chart;
                const chartId  = @json($chartId);
                const raw      = @json($data);
                const RADIUS   = @json($pointRadius);
                const target   = {{ $pattern?->cycle_time ?? 0 }};
                const ucl      = {{ $pattern?->max_time ?? 0 }};
                const lcl      = {{ $pattern?->min_time ?? 0 }};
                const MA_KEY   = 'ct-trend-ma';

                // Warna: titik dalam range (normal) kuning sebagai fokus, di luar range (> UCL / < LCL) abu
                const COLOR = {
                    normal: 'rgba(234,179,8,0.75)',    // yellow-500
                    high:   'rgba(156,163,175,0.6)',   // gray-400
                    low:    'rgba(156,163,175,0.6)',   // gray-400
                    ma:     '#0ea5e9',                 // sky-500
                };

                // Skala Y: cukup ruang di atas UCL; nilai di atasnya digambar di tepi (off-scale)
                const yMax = ucl > 0 ? Math.ceil((ucl * 1.35) / 5) * 5 : undefined;

                // Status per titik: pakai batas pattern bila ada, jika tidak pakai status dari sensor
                const classify = d => {
                    if (ucl > 0 && d.y > ucl) return 'high';
                    if (lcl > 0 && d.y < lcl) return 'low';
                    if (ucl > 0 || lcl > 0)   return 'normal';
                    return d.status == 1 ? 'normal' : 'high';
                };

                const all = raw.map(d => ({ ...d, y: Number(d.y), kind: null }))
                               .map(d => ({ ...d, kind: classify(d) }));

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

                document.addEventListener('DOMContentLoaded', function () {
                    const ctx  = document.getElementById(chartId)?.getContext('2d');
                    const card = document.querySelector(`[data-trend-card="${chartId}"]`);
                    if (!ctx || !card) return;

                    const posSelect = card.querySelector('[data-trend-pos]');
                    const maSelect  = card.querySelector('[data-trend-ma]');
                    const statsEl   = card.querySelector('[data-trend-stats]');

                    const savedMa = localStorage.getItem(MA_KEY);
                    maSelect.value = [...maSelect.options].some(o => o.value === savedMa) ? savedMa : '50';

                    let rows = all;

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
                            sets.push({
                                type: 'line', label: `MA ${maSize}`,
                                data: ma.map((y, i) => ({ x: i, y })).filter(p => p.y !== null),
                                borderColor: COLOR.ma, borderWidth: 2.5, pointRadius: 0, pointHoverRadius: 0,
                                tension: 0.25, fill: false, order: 0,
                            });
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

                    const chart = new CdnChart(ctx, {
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

                    function refresh() {
                        rows = posSelect.value ? all.filter(d => d.pos === posSelect.value) : all;
                        chart.options.scales.x.max = Math.max(rows.length - 1, 1);
                        chart.data.datasets = buildDatasets();
                        chart.update();
                        renderStats();
                    }

                    posSelect.addEventListener('change', refresh);
                    maSelect.addEventListener('change', () => {
                        localStorage.setItem(MA_KEY, maSelect.value);
                        refresh();
                    });
                    renderStats();
                });
            })();
        </script>
    @endpush
@endif
