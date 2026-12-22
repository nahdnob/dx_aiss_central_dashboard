@extends('layouts.dashboard')

@php
    $filterShift = $shifts->firstWhere('id', $filterShiftId);
    $target      = (float) ($filterPattern?->cycle_time ?? 0);
    $fmtSec      = fn ($v) => $v === null ? '-' : number_format($v, 2) . 's';
    $fmtSec1     = fn ($v) => $v === null ? '-' : number_format($v, 1) . 's';

    // Rata-rata per jam: gabungan jam dari semua POS (urut), untuk tabel & chart
    $hours = collect($summaryData)->flatMap(fn ($s) => array_keys($s['jam']))->unique()->sort()->values();
@endphp

@section('content')
    <div class="p-4 sm:ml-16 mt-14 transition-all duration-300">
        <div class="p-4 min-h-[calc(100vh-5rem)]">
            {{-- ===== HERO HEADER ===== --}}
            <div class="group relative bg-white rounded-2xl border border-gray-200 shadow-sm mb-8 overflow-hidden">
                {{-- Monitoring Image --}}
                <div class="absolute left-0 top-0 h-full w-[420px] z-10">
                    <img class="w-full h-full object-cover"
                        src="{{ asset('assets/images/stopwatch.jpg') }}"
                        alt="Cycle Time Monitoring">
                    <div class="absolute inset-0 bg-gradient-to-r from-transparent via-white/10 to-white"></div>
                </div>
                {{-- Decorative Right Background --}}
                <div class="absolute right-0 top-0 w-64 h-full bg-gradient-to-l from-red-50 to-transparent z-20"></div>
                {{-- Decorative Glow Circle --}}
                <div class="absolute right-12 top-1/2 -translate-y-1/2 w-40 h-40 rounded-full bg-red-500/10 blur-3xl z-30"></div>
                {{-- Title & Description --}}
                <div class="relative z-40 flex flex-col lg:flex-row lg:items-center justify-between gap-4 px-8 py-5 pl-[380px] min-h-[140px]">
                    <div>
                        <h1 class="text-2xl font-bold text-gray-900 tracking-tight">CYCLE TIME MONITORING</h1>
                        <p class="mt-2 text-sm text-gray-500 leading-relaxed max-w-lg">
                            Real-time sensor performance &amp; cycle efficiency for
                            <span class="font-semibold text-red-600">AISS production line</span>.
                        </p>
                    </div>
                </div>
            </div>

            {{-- ============================================================ --}}
            {{-- ===== LIVE DATA: bar chart, scatter, activity log ===== --}}
            {{-- ============================================================ --}}
            <section class="mb-10" aria-labelledby="live-heading">
                <div class="flex flex-wrap items-end justify-between gap-2 mb-3 ml-2">
                    <div>
                        <p class="text-xs font-bold tracking-wider text-red-600 uppercase flex items-center gap-2">
                            <span class="relative flex h-2 w-2">
                                <span class="absolute inline-flex h-full w-full animate-ping rounded-full bg-red-500 opacity-75"></span>
                                <span class="relative inline-flex h-2 w-2 rounded-full bg-red-600"></span>
                            </span>
                            Live Data
                        </p>
                        <h2 id="live-heading" class="text-xl font-bold text-slate-700">Current Shift Performance</h2>
                    </div>

                    @include('cycletimes.partials.data-mode-select', ['class' => 'mr-2'])
                </div>

                {{-- Satu request polling mengisi semua slot (lihat CycleTimeController::live) --}}
                <x-utility.auto-refresh :url="route('cycletimes.monitoring.live')" :interval="15000" data-refresh-mode="slots">
                    {{-- Mode: pilih pattern aktif + info SCL / LCL / UCL (sama dengan dashboard) --}}
                    <div data-refresh-slot="mode" class="mb-6">
                        @include('cycletimes.partials.mode-panel', ['patterns' => $patterns, 'activePattern' => $activePattern])
                    </div>

                    <div class="grid grid-cols-1 xl:grid-cols-3 gap-6 mb-6">
                        <div data-refresh-slot="realtime" class="xl:col-span-2">
                            @include('cycletimes.partials.realtime-chart', [
                                'data'          => $realtimeData,
                                'activePattern' => $activePattern,
                            ])
                        </div>
                        <div data-refresh-slot="activity" class="xl:col-span-1">
                            @include('cycletimes.partials.activity-log', [
                                'logs'  => $recentActivity['logs'],
                                'total' => $recentActivity['total'],
                            ])
                        </div>
                    </div>

                    <div data-refresh-slot="trend">
                        @include('cycletimes.partials.trend-chart', [
                            'chartId'  => 'liveTrendChart',
                            'data'     => $liveScatterData,
                            'pattern'  => $activePattern,
                            'subtitle' => 'Each dot = 1 sensor reading in the current shift',
                        ])
                    </div>
                </x-utility.auto-refresh>
            </section>

            {{-- ============================================================ --}}
            {{-- ===== DATA ANALYSIS: filter & export, ringkasan, per POS, per jam ===== --}}
            {{-- ============================================================ --}}
            <section aria-labelledby="analysis-heading">
                <div class="flex flex-wrap items-end justify-between gap-2 mb-3 ml-2">
                    <div>
                        <p class="text-xs font-bold tracking-wider text-red-600 uppercase">Data Analysis</p>
                        <h2 id="analysis-heading" class="text-xl font-bold text-slate-700">Historical Report</h2>
                    </div>
                    @if ($analysis['window'])
                        <p class="text-xs text-gray-500">
                            Pattern <b class="text-slate-700">{{ $filterPattern?->name ?? '-' }}</b>
                            · {{ $filterShift?->name ?? '-' }}
                            · <span title="Shift work-hour range; used for both Qty In and CT data">{{ $analysis['window'][0] }} – {{ $analysis['window'][1] }}</span>
                        </p>
                    @endif
                </div>

                {{-- ----- Filter & Export ----- --}}
                <div class="bg-white rounded-2xl border border-gray-200 shadow-sm p-5 mb-6">
                    <form method="GET" action="{{ route('cycletimes.monitoring.index') }}" class="flex flex-wrap items-end justify-between gap-4">
                        <div class="flex flex-wrap items-end gap-4 flex-1">
                            {{-- Date Input --}}
                            <div class="min-w-[150px]">
                                <label for="filter-date" class="block text-[11px] font-bold tracking-wider text-gray-500 uppercase mb-1.5 ml-1">Date</label>
                                <input id="filter-date" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm text-gray-700 bg-white focus:outline-none focus:ring-2 focus:ring-sky-400 focus:border-transparent transition shadow-sm hover:border-gray-400 disabled:bg-gray-100 disabled:text-gray-400 disabled:cursor-not-allowed"
                                    type="date"
                                    name="date"
                                    value="{{ $filterDate }}"
                                    required >
                            </div>
                            {{-- Shift Select --}}
                            <div class="min-w-[200px]">
                                <label for="filter-shift" class="block text-[11px] font-bold tracking-wider text-gray-500 uppercase mb-1.5 ml-1">Shift</label>
                                <select id="filter-shift" name="shift_id" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm text-gray-700 bg-white focus:outline-none focus:ring-2 focus:ring-sky-400 focus:border-transparent transition shadow-sm hover:border-gray-400 disabled:bg-gray-100 disabled:text-gray-400 disabled:cursor-not-allowed" required>
                                    <option value="">-- Select Shift --</option>
                                    @foreach($shifts as $shift)
                                        <option value="{{ $shift->id }}" {{ $filterShiftId == $shift->id ? 'selected' : '' }}>
                                            {{ $shift->name }} ({{ \Carbon\Carbon::parse($shift->time_start)->format('H:i') }} - {{ \Carbon\Carbon::parse($shift->time_end)->format('H:i') }})
                                        </option>
                                    @endforeach
                                </select>
                            </div>
                            {{-- Pattern Select --}}
                            <div class="min-w-[200px]">
                                <label for="filter-pattern" class="block text-[11px] font-bold tracking-wider text-gray-500 uppercase mb-1.5 ml-1">Pattern</label>
                                <select id="filter-pattern" name="pattern_id" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm text-gray-700 bg-white focus:outline-none focus:ring-2 focus:ring-sky-400 focus:border-transparent transition shadow-sm hover:border-gray-400 disabled:bg-gray-100 disabled:text-gray-400 disabled:cursor-not-allowed" required>
                                    <option value="">-- Select Pattern --</option>
                                    @foreach($patterns as $pattern)
                                        <option value="{{ $pattern->id }}" {{ $filterPatternId == $pattern->id ? 'selected' : '' }}>
                                            {{ $pattern->name }}
                                        </option>
                                    @endforeach
                                </select>
                            </div>
                            {{-- Search & Reset Buttons --}}
                            <div class="flex items-center gap-2">
                                <button type="submit" class="px-5 py-2.5 text-sm font-bold text-white bg-gradient-to-r from-sky-500 to-sky-600 rounded-xl hover:brightness-110 shadow-sm transition shrink-0 uppercase">
                                    Search
                                </button>
                                @if(request()->filled('date') || request()->filled('shift_id'))
                                    <a href="{{ route('cycletimes.monitoring.index') }}" class="px-4 py-2.5 text-sm font-bold text-gray-600 bg-gray-100 rounded-xl hover:bg-gray-200 transition shrink-0 uppercase">
                                        Reset
                                    </a>
                                @endif
                            </div>
                        </div>
                        {{-- Export Buttons --}}
                        <div class="flex items-center gap-2">
                            <a class="flex items-center gap-2 px-4 py-2.5 bg-gradient-to-r from-emerald-500 to-teal-600 hover:brightness-110 text-white text-sm font-bold rounded-xl shadow-sm transition uppercase"
                                href="{{ route('cycletimes.monitoring.export-csv', ['date' => $filterDate, 'shift_id' => $filterShiftId, 'pattern_id' => $filterPatternId]) }}"
                                title="Export to CSV">
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path>
                                </svg>
                                <span>CSV</span>
                            </a>
                            <a class="flex items-center gap-2 px-4 py-2.5 bg-gradient-to-r from-red-500 to-rose-600 hover:brightness-110 text-white text-sm font-bold rounded-xl shadow-sm transition uppercase"
                                href="{{ route('cycletimes.monitoring.export-pdf', ['date' => $filterDate, 'shift_id' => $filterShiftId, 'pattern_id' => $filterPatternId]) }}"
                                title="Export to PDF"
                                target="_blank">
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 21h10a2 2 0 002-2V9.414a1 1 0 00-.293-.707l-5.414-5.414A1 1 0 0012.586 3H7a2 2 0 00-2 2v14a2 2 0 002 2z"></path>
                                </svg>
                                <span>PDF</span>
                            </a>
                        </div>
                    </form>
                </div>

                @if (!$analysis['hasData'])
                    <div class="bg-white rounded-2xl border border-dashed border-gray-300 p-12 mb-6 flex flex-col items-center justify-center text-gray-500">
                        <svg class="w-12 h-12 mb-4 text-gray-300" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M9 17v-6m4 6V7m4 10v-3M5 21h14" /></svg>
                        <p class="text-sm font-medium">No production or cycle time data for this filter.</p>
                    </div>
                @else
                    {{-- ----- KPI: Qty vs CT, Normal, Abnormal, Bottleneck ----- --}}
                    <div class="grid grid-cols-2 lg:grid-cols-3 2xl:grid-cols-6 gap-4 mb-6">
                        {{-- Qty In --}}
                        <div class="bg-white rounded-2xl border border-gray-200 shadow-sm p-4">
                            <p class="text-[11px] font-bold tracking-wider text-gray-500 uppercase">Qty In (Product In)</p>
                            <p class="mt-1 text-2xl font-extrabold tabular-nums text-slate-800">{{ number_format($analysis['qty']) }} <span class="text-sm font-semibold text-gray-500">pcs</span></p>
                            <p class="mt-1 text-xs text-gray-500">{{ number_format($analysis['qtyEntries']) }} entries</p>
                        </div>
                        {{-- CT pcs --}}
                        <div class="bg-white rounded-2xl border border-gray-200 shadow-sm p-4" title="Median across POS of (readings × cycle). See the per-POS table below for details.">
                            <p class="text-[11px] font-bold tracking-wider text-gray-500 uppercase">CT Counted</p>
                            <p class="mt-1 text-2xl font-extrabold tabular-nums text-slate-800">{{ number_format($analysis['ctPcs']) }} <span class="text-sm font-semibold text-gray-500">pcs</span></p>
                            <p class="mt-1 text-xs text-gray-500">{{ number_format($analysis['readings']) }} readings · median of {{ $analysis['posCount'] }} POS</p>
                        </div>
                        {{-- Kecocokan Qty vs CT --}}
                        @php
                            $match = $analysis['matchRate'];
                            $matchCls = $match === null ? 'text-slate-800' : ($match >= 95 && $match <= 105 ? 'text-emerald-600' : ($match >= 85 && $match <= 115 ? 'text-amber-600' : 'text-red-600'));
                        @endphp
                        <div class="bg-white rounded-2xl border border-gray-200 shadow-sm p-4" title="CT Counted ÷ Qty In. 100% = every incoming pcs was read by the CT sensors.">
                            <p class="text-[11px] font-bold tracking-wider text-gray-500 uppercase">CT vs Qty</p>
                            <p class="mt-1 text-2xl font-extrabold tabular-nums {{ $matchCls }}">{{ $match === null ? '-' : $match . '%' }}</p>
                            <p class="mt-1 text-xs text-gray-500">
                                Gap <b class="{{ $analysis['gap'] < 0 ? 'text-red-600' : 'text-slate-700' }}">{{ $analysis['gap'] > 0 ? '+' : '' }}{{ number_format($analysis['gap']) }}</b> pcs
                            </p>
                        </div>
                        {{-- Normal --}}
                        <div class="bg-white rounded-2xl border border-gray-200 shadow-sm p-4">
                            <p class="text-[11px] font-bold tracking-wider text-gray-500 uppercase">Normal</p>
                            <p class="mt-1 text-2xl font-extrabold tabular-nums text-emerald-600">{{ number_format($analysis['normal']) }}</p>
                            <div class="mt-2 h-1.5 rounded-full bg-gray-100 overflow-hidden">
                                <div class="h-full bg-emerald-500" style="width: {{ $analysis['normalRate'] }}%"></div>
                            </div>
                            <p class="mt-1 text-xs text-gray-500">{{ $analysis['normalRate'] }}% of readings</p>
                        </div>
                        {{-- Abnormal --}}
                        <div class="bg-white rounded-2xl border border-gray-200 shadow-sm p-4">
                            <p class="text-[11px] font-bold tracking-wider text-gray-500 uppercase">Abnormal</p>
                            <p class="mt-1 text-2xl font-extrabold tabular-nums text-red-600">{{ number_format($analysis['abnormal']) }}</p>
                            <div class="mt-2 h-1.5 rounded-full bg-gray-100 overflow-hidden">
                                <div class="h-full bg-red-500" style="width: {{ $analysis['abnormalRate'] }}%"></div>
                            </div>
                            <p class="mt-1 text-xs text-gray-500">
                                {{ $analysis['abnormalRate'] }}% ·
                                <span class="text-red-600 font-semibold">{{ number_format($analysis['aboveUcl']) }} &gt; UCL</span> ·
                                <span class="text-amber-600 font-semibold">{{ number_format($analysis['belowLcl']) }} &lt; LCL</span>
                            </p>
                        </div>
                        {{-- Bottleneck --}}
                        @php $bn = $analysis['bottleneck']; @endphp
                        <div class="bg-white rounded-2xl border border-gray-200 shadow-sm p-4" title="POS with the highest average cycle time">
                            <p class="text-[11px] font-bold tracking-wider text-gray-500 uppercase">Bottleneck</p>
                            <p class="mt-1 text-2xl font-extrabold tabular-nums text-slate-800">{{ $bn['label'] ?? '-' }}</p>
                            <p class="mt-1 text-xs text-gray-500">
                                @if ($bn)
                                    Avg <b class="{{ $target > 0 && $bn['avg'] > $target ? 'text-red-600' : 'text-slate-700' }}">{{ $fmtSec($bn['avg']) }}</b>
                                    @if ($bn['vs_target']) · {{ $bn['vs_target'] }}% target @endif
                                @else
                                    -
                                @endif
                            </p>
                        </div>
                    </div>

                    {{-- ----- Statistik per POS ----- --}}
                    <div class="bg-white rounded-2xl border border-gray-200 shadow-sm overflow-hidden mb-6">
                        <div class="p-4 border-b border-gray-100 flex flex-wrap items-center justify-between gap-2">
                            <h3 class="font-bold text-gray-900 text-sm tracking-tight flex items-center gap-2">
                                <span class="w-2.5 h-2.5 rounded-full bg-red-500"></span>
                                <span class="text-sm font-bold text-slate-700 uppercase">Statistics per POS</span>
                            </h3>
                            <p class="text-[11px] text-gray-500">
                                Target {{ $fmtSec1($target ?: null) }}
                            </p>
                        </div>
                        <div class="overflow-x-auto">
                            <table class="tabular-nums w-full text-left text-xs">
                                <thead class="bg-gray-50 border-b border-gray-100 uppercase text-[11px] tracking-wider text-gray-500">
                                    <tr>
                                        <th class="px-4 py-3 font-bold text-center">POS</th>
                                        <th class="px-4 py-3 font-bold text-center" title="Items per reading">Cycle</th>
                                        <th class="px-4 py-3 font-bold text-center">Readings</th>
                                        <th class="px-4 py-3 font-bold text-center" title="Readings × cycle">Pcs</th>
                                        <th class="px-4 py-3 font-bold text-center min-w-[140px]" title="Pcs counted ÷ Qty In">Coverage vs Qty</th>
                                        <th class="px-4 py-3 font-bold text-center">Normal</th>
                                        <th class="px-4 py-3 font-bold text-center min-w-[140px]">Abnormal</th>
                                        <th class="px-4 py-3 font-bold text-center">Avg</th>
                                        <th class="px-4 py-3 font-bold text-center" title="Average ÷ target cycle time">vs Target</th>
                                        <th class="px-4 py-3 font-bold text-center">Min – Max</th>
                                        <th class="px-4 py-3 font-bold text-center" title="Coefficient of variation (std ÷ avg). Lower = more stable.">CV</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100">
                                    @foreach ($analysis['positions'] as $p)
                                        @php $isBottleneck = $bn && $bn['label'] === $p['label']; @endphp
                                        <tr @class(['hover:bg-gray-50/70', 'bg-red-50/40' => $isBottleneck])>
                                            <td class="px-4 py-3 font-bold text-slate-700 whitespace-nowrap">
                                                {{ $p['label'] }}
                                                @if ($isBottleneck)
                                                    <span class="ml-1 rounded bg-red-100 px-1.5 py-0.5 text-[11px] font-bold uppercase text-red-700">Bottleneck</span>
                                                @endif
                                                <span class="block text-[11px] font-normal text-gray-500">{{ $p['sensor'] }}</span>
                                            </td>
                                            <td class="px-4 py-3 text-right text-gray-600">×{{ $p['cycle'] }}</td>
                                            <td class="px-4 py-3 text-right text-gray-600">{{ number_format($p['total']) }}</td>
                                            <td class="px-4 py-3 text-right font-semibold text-slate-700">{{ number_format($p['pcs']) }}</td>
                                            <td class="px-4 py-3">
                                                @if ($p['coverage'] !== null)
                                                    <div class="flex items-center gap-2">
                                                        <div class="h-1.5 flex-1 rounded-full bg-gray-100 overflow-hidden">
                                                            <div @class(['h-full', 'bg-emerald-500' => $p['coverage'] >= 95, 'bg-amber-500' => $p['coverage'] >= 85 && $p['coverage'] < 95, 'bg-red-500' => $p['coverage'] < 85])
                                                                style="width: {{ min($p['coverage'], 100) }}%"></div>
                                                        </div>
                                                        <span class="w-12 text-right font-semibold text-gray-600">{{ $p['coverage'] }}%</span>
                                                    </div>
                                                @else
                                                    <span class="text-gray-400">-</span>
                                                @endif
                                            </td>
                                            <td class="px-4 py-3 text-right text-emerald-700 font-semibold">{{ number_format($p['normal']) }}</td>
                                            <td class="px-4 py-3">
                                                <div class="flex items-center gap-2">
                                                    <div class="h-1.5 flex-1 rounded-full bg-gray-100 overflow-hidden">
                                                        <div class="h-full bg-red-500" style="width: {{ min($p['rate'], 100) }}%"></div>
                                                    </div>
                                                    <span class="w-24 text-right font-semibold text-red-600">{{ number_format($p['abnormal']) }} <span class="font-normal text-gray-500">({{ $p['rate'] }}%)</span></span>
                                                </div>
                                            </td>
                                            <td @class(['px-4 py-3 text-right font-bold', 'text-red-600' => $target > 0 && $p['avg'] > $target, 'text-slate-700' => !($target > 0 && $p['avg'] > $target)])>{{ $fmtSec($p['avg']) }}</td>
                                            <td class="px-4 py-3 text-right text-gray-600">{{ $p['vs_target'] !== null ? $p['vs_target'] . '%' : '-' }}</td>
                                            <td class="px-4 py-3 text-right text-gray-600 whitespace-nowrap">{{ $fmtSec1($p['min']) }} – {{ $fmtSec1($p['max']) }}</td>
                                            <td class="px-4 py-3 text-right text-gray-600">{{ $p['cv'] !== null ? $p['cv'] . '%' : '-' }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                @endif

                {{-- ----- Rata-rata per jam (semua POS) ----- --}}
                <div class="bg-white rounded-2xl border border-gray-200 shadow-sm overflow-hidden">
                    <div class="p-4 border-b border-gray-100 flex flex-wrap items-center justify-between gap-2">
                        <h3 class="font-bold text-gray-900 text-sm tracking-tight flex items-center gap-2">
                            <span class="w-2.5 h-2.5 rounded-full bg-red-500"></span>
                            <span class="text-sm font-bold text-slate-700 uppercase">Hourly Average</span>
                        </h3>
                        <p class="text-[11px] text-gray-500">Red cell = average above target · small numbers = min – max</p>
                    </div>
                    @if ($hours->isNotEmpty())
                        <div class="p-4">
                            <div class="h-72 w-full mb-5">
                                <canvas id="hourlyAvgChart"></canvas>
                            </div>
                            <div class="overflow-x-auto rounded-xl border border-gray-100">
                                <table class="tabular-nums w-full text-xs">
                                    <thead class="bg-gray-50 border-b border-gray-100 uppercase text-[11px] tracking-wider text-gray-500">
                                        <tr>
                                            <th class="px-4 py-3 text-center font-bold">POS</th>
                                            @foreach ($hours as $hour)
                                                <th class="px-3 py-3 text-center font-bold whitespace-nowrap">Hour {{ $hour }}</th>
                                            @endforeach
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-gray-100">
                                        @foreach ($summaryData as $summary)
                                            <tr class="hover:bg-gray-50/50">
                                                <td class="px-4 py-2.5 font-bold text-slate-700 whitespace-nowrap">
                                                    {{ $summary['label'] }}
                                                    <span class="block text-[11px] font-normal text-gray-500">{{ $summary['sensor_name'] }}</span>
                                                </td>
                                                @foreach ($hours as $hour)
                                                    @php
                                                        $v    = $summary['jam'][$hour] ?? null;
                                                        $over = $v && $target > 0 && $v['avg'] > $target;
                                                    @endphp
                                                    <td @class(['px-3 py-2 text-center whitespace-nowrap', 'bg-red-50' => $over])>
                                                        @if ($v && $v['avg'] > 0)
                                                            <span @class(['block font-bold', 'text-red-600' => $over, 'text-slate-700' => !$over])>{{ $v['avg'] }}s</span>
                                                            <span class="block text-[11px] text-gray-500">{{ $v['min'] }} – {{ $v['max'] }}</span>
                                                        @else
                                                            <span class="text-gray-300">-</span>
                                                        @endif
                                                    </td>
                                                @endforeach
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    @else
                        <div class="p-12 flex flex-col items-center justify-center text-gray-500">
                            <svg class="w-12 h-12 mb-4 text-gray-300" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" /></svg>
                            <p class="text-sm font-medium">No hourly summary data for this filter yet.</p>
                        </div>
                    @endif
                </div>
            </section>
        </div>
        <x-footer />
    </div>
@endsection

@pushOnce('scripts', 'chartjs-cdn')
    <script src="{{ asset('vendor/chartjs/chart.umd.min.js') }}"></script>
    <script src="{{ asset('vendor/chartjs/chart-defaults.js') }}?v={{ filemtime(public_path('vendor/chartjs/chart-defaults.js')) }}"></script>
    <script src="{{ asset('vendor/chartjs/chartjs-plugin-annotation.min.js') }}"></script>
@endPushOnce

@if ($hours->isNotEmpty())
    @push('scripts')
        <script>
            document.addEventListener('DOMContentLoaded', function () {
                const canvas = document.getElementById('hourlyAvgChart');
                if (!canvas) return;

                const summaries = @json($summaryData);
                const hours     = @json($hours);
                const target    = {{ $target }};
                const ucl       = {{ $filterPattern?->max_time ?? 0 }};
                // Palet kategorikal urut POS, diawali sky sesuai tema. Tanpa merah (dipakai untuk
                // abnormal) & hijau emerald (garis target). Lolos cek buta warna & kontras.
                const PALETTE   = ['#0284c7', '#ea580c', '#0d9488', '#7c3aed', '#a16207', '#db2777', '#4f46e5'];

                new window.Chart(canvas.getContext('2d'), {
                    type: 'line',
                    data: {
                        labels: hours.map(h => `Hour ${h}`),
                        datasets: summaries.map((s, i) => ({
                            label: s.label,
                            data: hours.map(h => s.jam[h]?.avg || null),
                            borderColor: PALETTE[i % PALETTE.length],
                            backgroundColor: PALETTE[i % PALETTE.length],
                            borderWidth: 2,
                            pointRadius: 3,
                            pointHoverRadius: 5,
                            tension: 0.25,
                            spanGaps: true,
                        })),
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        interaction: { mode: 'index', intersect: false },
                        scales: {
                            x: { grid: { display: false }, ticks: { font: { size: 11, weight: 'bold' }, color: '#6b7280' } },
                            y: {
                                beginAtZero: true,
                                suggestedMax: ucl > 0 ? ucl + 5 : undefined,
                                grid: { color: '#f3f4f6' },
                                ticks: { font: { size: 11 }, color: '#6b7280', callback: v => v + 's' },
                            },
                        },
                        plugins: {
                            datalabels: { display: false },
                            legend: { position: 'bottom', labels: { boxWidth: 10, boxHeight: 10, usePointStyle: true, font: { size: 11, weight: 'bold' } } },
                            tooltip: {
                                backgroundColor: '#111827',
                                padding: 10,
                                callbacks: {
                                    label: item => {
                                        const v = summaries[item.datasetIndex].jam[hours[item.dataIndex]];
                                        return v ? ` ${item.dataset.label}: ${v.avg}s  (min ${v.min} · max ${v.max})` : '';
                                    },
                                },
                            },
                            annotation: {
                                annotations: {
                                    target: {
                                        type: 'line', yMin: target, yMax: target, display: target > 0,
                                        borderColor: 'rgba(5,150,105,0.9)', borderWidth: 2, borderDash: [6, 4],
                                        label: {
                                            display: true, content: `Target ${target}s`, position: 'start',
                                            backgroundColor: 'rgba(5,150,105,0.9)', color: '#fff',
                                            font: { size: 11, weight: 'bold' }, padding: { x: 6, y: 3 }, borderRadius: 4,
                                        },
                                    },
                                },
                            },
                        },
                    },
                });
            });
        </script>
    @endpush
@endif
