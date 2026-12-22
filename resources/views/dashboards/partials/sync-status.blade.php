{{-- Indikator kalibrasi sync produksi (in / out membaca ulang file yang terlewat). WIP belum final selama kalibrasi. --}}
@if ($calibrating)
    <span class="inline-flex items-center gap-1.5 text-sky-600 text-xs font-bold tracking-wide"
          title="Sinkronisasi data produksi sedang mengejar data yang terlewat. Data WIP belum final.">
        <svg class="w-3.5 h-3.5 animate-spin" fill="none" viewBox="0 0 24 24" aria-hidden="true">
            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path>
        </svg>
        Calibrating...
    </span>
@endif
