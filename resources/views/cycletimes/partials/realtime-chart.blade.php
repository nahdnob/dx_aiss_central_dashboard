{{-- Params: $data (wajib), $activePattern, $chartId, $fill, $class --}}
@php
    $activePattern = $activePattern ?? null;
    $chartId       = $chartId ?? 'realtimeChart';
    $fill          = $fill ?? false; // true: chart mengisi tinggi card (card diberi tinggi dari luar)
@endphp

{{-- Real-time Performance Chart: rata-rata cycle time per sensor hari ini untuk mode aktif --}}
<div class="bg-white rounded-2xl border border-gray-200 shadow-sm overflow-hidden h-full flex flex-col {{ $class ?? '' }}" data-ct-chart-card>
    <div class="px-4 py-3 border-b border-gray-100 flex flex-wrap items-center justify-between gap-3 shrink-0">
        <h3 class="font-bold text-gray-900 text-sm tracking-tight flex items-center gap-2">
            <span class="w-2.5 h-2.5 rounded-full bg-red-500"></span>
            <span class="text-sm font-bold text-slate-700 uppercase">Real-time Performance Chart</span>
        </h3>
        <div class="flex items-center gap-4 text-[11px] font-bold uppercase tracking-wider text-gray-500">
            <span class="flex items-center gap-1.5">
                <span class="w-3 h-3 rounded-sm bg-green-500/50 border-2 border-green-500 inline-block"></span>
                <span>Normal</span>
            </span>
            <span class="flex items-center gap-1.5">
                <span class="w-3 h-3 rounded-sm bg-red-500/50 border-2 border-red-500 inline-block"></span>
                <span>Abnormal</span>
            </span>
            <span class="flex items-center gap-1.5">
                <span class="w-6 border-t-2 border-dashed border-red-500 inline-block"></span>
                <span>SCL</span>
            </span>
        </div>
    </div>

    <div @class(['flex-1 flex flex-col justify-center', 'p-4 min-h-0' => $fill, 'p-6' => !$fill])>
        @if (count($data) > 0)
            <div @class(['relative w-full', 'flex-1 min-h-0' => $fill, 'h-80' => !$fill])>
                <canvas id="{{ $chartId }}" data-ct-chart="realtime"></canvas>
            </div>
            @php $chartConfig = [
                'labels'    => collect($data)->pluck('label'),
                'durations' => collect($data)->pluck('duration'),
                // Avg tanpa filter status (hanya jika dihitung controller)
                'durationsAll' => array_key_exists('duration_all', collect($data)->first() ?? [])
                    ? collect($data)->pluck('duration_all')
                    : null,
                'scl'     => (float) ($activePattern?->cycle_time ?? 0),
                'maxTime'   => (float) ($activePattern?->max_time ?? 0),
            ]; @endphp
            <script type="application/json" data-ct-chart-config>@json($chartConfig)</script>
        @else
            <div @class(['flex flex-col items-center justify-center text-gray-400', 'flex-1' => $fill, 'h-80' => !$fill])>
                <svg class="w-12 h-12 mb-3 opacity-30" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"/></svg>
                <p class="text-sm italic">No realtime data available yet.</p>
                <p class="text-xs mt-1">Waiting for active pattern data...</p>
            </div>
        @endif
    </div>
</div>

@pushOnce('scripts', 'chartjs-cdn')
    <script src="{{ asset('vendor/chartjs/chart.umd.min.js') }}"></script>
    <script src="{{ asset('vendor/chartjs/chart-defaults.js') }}?v={{ filemtime(public_path('vendor/chartjs/chart-defaults.js')) }}"></script>
    <script src="{{ asset('vendor/chartjs/chartjs-plugin-annotation.min.js') }}"></script>
@endPushOnce

{{-- Chart dibangun oleh resources/js/utils/cycleTimeCharts.js (juga setelah auto-refresh) --}}
@pushOnce('scripts', 'cycle-time-charts')
    @vite('resources/js/entries/cycleTimeCharts.js')
@endPushOnce
