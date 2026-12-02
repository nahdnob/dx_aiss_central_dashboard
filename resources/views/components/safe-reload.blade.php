@props(['seconds' => 60])

{{-- Reload penuh berkala, tapi hanya saat server sehat (lihat resources/js/utils/safeReload.js) --}}
<meta name="safe-reload" content="{{ $seconds }}">
@vite('resources/js/entries/safeReload.js')
