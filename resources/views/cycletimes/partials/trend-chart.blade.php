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
<div class="bg-white rounded-2xl border border-gray-200 shadow-sm overflow-hidden flex flex-col {{ $class ?? '' }}" data-trend-card="{{ $chartId }}" data-ct-chart-card>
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
                <span class="flex items-center gap-1.5"><span class="w-6 border-t-2 border-indigo-700 inline-block"></span> MA</span>
                <span class="flex items-center gap-1.5"><span class="w-6 border-t-2 border-dashed border-emerald-600 inline-block"></span> Target</span>
                <span class="flex items-center gap-1.5"><span class="w-6 border-t-2 border-red-500 inline-block"></span> UCL / LCL</span>
            </div>
        </div>
    @endif

    <div @class(['p-4 flex-1 min-h-0 flex flex-col' => $fill, 'p-4' => !$fill])>
        @if (count($data) > 0)
        <div @class(['relative w-full', 'flex-1 min-h-0' => $fill, $height => !$fill])>
            <canvas id="{{ $chartId }}" data-ct-chart="trend"></canvas>
        </div>
        @php $chartConfig = [
            'data'   => $data,
            'radius' => $pointRadius,
            'target' => (float) ($pattern?->cycle_time ?? 0),
            'ucl'    => (float) ($pattern?->max_time ?? 0),
            'lcl'    => (float) ($pattern?->min_time ?? 0),
            // Except time pattern: dibuang saat filter data OFF
            'exceptTime' => (float) ($pattern?->except_time ?? 0),
        ]; @endphp
        <script type="application/json" data-ct-chart-config>@json($chartConfig)</script>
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
    <script src="{{ asset('vendor/chartjs/chart-defaults.js') }}?v={{ filemtime(public_path('vendor/chartjs/chart-defaults.js')) }}"></script>
    <script src="{{ asset('vendor/chartjs/chartjs-plugin-annotation.min.js') }}"></script>
@endPushOnce

{{-- Chart dibangun oleh resources/js/utils/cycleTimeCharts.js (juga setelah auto-refresh) --}}
@pushOnce('scripts', 'cycle-time-charts')
    @vite('resources/js/entries/cycleTimeCharts.js')
@endPushOnce
