@props([
    'id',
    'maxWidth' => 'max-w-md',
    'accent'   => true,
    'padded'   => true,
])

<!-- Overlay -->
<div id="{{ $id }}-overlay"
    data-modal-overlay
    class="hidden fixed inset-0 bg-black/50 z-40 transition-opacity duration-300">
</div>

<!-- Modal Wrapper -->
<div id="{{ $id }}"
     role="dialog"
     aria-modal="true"
     {{ $attributes->class([
        'hidden fixed top-1/2 left-1/2 -translate-x-1/2 -translate-y-1/2',
        'opacity-0 scale-95 z-50 transition-all duration-300',
        'w-[calc(100%-2rem)]',
        $maxWidth,
     ]) }}>

    {{-- Panel: konsisten untuk semua modal --}}
    <div class="flex overflow-hidden rounded-2xl border border-gray-100 bg-white shadow-2xl">

        @if($accent)
            {{-- Aksen vertikal di kiri: merah → biru muda (mengikuti ilustrasi halaman login) --}}
            <div class="w-1.5 shrink-0 bg-gradient-to-b from-red-600 via-rose-400 to-sky-300"></div>
        @endif

        <div @class(['min-w-0 flex-1', 'p-6' => $padded])>
            {{ $slot }}
        </div>
    </div>
</div>