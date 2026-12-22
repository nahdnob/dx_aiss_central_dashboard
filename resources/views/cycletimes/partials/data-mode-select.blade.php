{{-- Params: $class --}}
{{-- Sumber data bar chart & scatter: status OK saja / semua pembacaan (lihat cycleTimeCharts.js) --}}
<label class="flex items-center gap-2 text-[11px] font-bold uppercase tracking-wider text-gray-500 {{ $class ?? '' }}"
    title="Filtered: only OK readings (between LCL and UCL), same as the hourly summary. All: every reading, without filter.">
    Data
    <select data-ct-data-mode class="rounded-lg border border-gray-300 bg-white py-1.5 pl-3 pr-8 text-xs font-semibold text-gray-700 shadow-sm hover:border-gray-400 focus:outline-none focus:ring-2 focus:ring-sky-400">
        <option value="filtered">Filtered (OK only)</option>
        <option value="all">All readings</option>
    </select>
</label>
