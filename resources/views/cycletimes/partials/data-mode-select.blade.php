{{-- Params: $class --}}
{{-- Tombol filter sumber data bar chart & scatter (lihat cycleTimeCharts.js):
     aktif (aria-pressed=true) = status OK saja, nonaktif = semua pembacaan --}}
<span class="group relative inline-flex {{ $class ?? '' }}">
    <button type="button" data-ct-data-mode aria-pressed="true" aria-describedby="ct-data-mode-popover"
        class="inline-flex items-center justify-center w-9 h-9 rounded-xl border shadow-sm transition focus:outline-none focus-visible:ring-2 focus-visible:ring-sky-400
            border-gray-300 bg-white text-gray-500 hover:border-gray-400 hover:text-gray-700
            aria-pressed:border-transparent aria-pressed:bg-gradient-to-r aria-pressed:from-sky-500 aria-pressed:to-sky-600 aria-pressed:text-white aria-pressed:hover:brightness-110">
        <span class="sr-only">Filter data</span>
        <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="M3 4h18l-7 8.5V19l-4 2v-8.5L3 4z"/>
        </svg>
    </button>

    {{-- Popover (kiri tombol): muncul saat hover / fokus keyboard --}}
    <div id="ct-data-mode-popover" role="tooltip"
        class="pointer-events-none invisible opacity-0 transition-opacity duration-150 group-hover:visible group-hover:opacity-100 group-focus-within:visible group-focus-within:opacity-100
            absolute right-full top-1/2 -translate-y-1/2 mr-3 z-50 w-max rounded-lg border border-gray-200 bg-white text-left text-sm shadow-sm">
        {{-- Header: judul + status --}}
        <div class="flex items-center justify-between gap-2 rounded-t-lg border-b border-gray-200 bg-gray-100 px-3 py-2">
            <h3 class="font-semibold text-gray-900">Filter Data</h3>
            <span data-ct-data-mode-status class="rounded-md bg-sky-100 px-1.5 py-0.5 text-[10px] font-bold uppercase text-sky-700">On</span>
        </div>
        {{-- Body: penjelasan singkat --}}
        <div class="px-3 py-2 leading-relaxed text-gray-500 whitespace-nowrap">
            <p><b class="font-semibold text-gray-700">ON:</b> OK readings only (LCL–UCL)</p>
            <p><b class="font-semibold text-gray-700">OFF:</b> all readings, excl. except time</p>
        </div>
        {{-- Panah ke tombol --}}
        <span class="absolute left-full top-1/2 -translate-y-1/2 -ml-[5px] h-2.5 w-2.5 rotate-45 border-r border-t border-gray-200 bg-white"></span>
    </div>
</span>
