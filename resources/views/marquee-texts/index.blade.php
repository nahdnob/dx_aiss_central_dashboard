@extends('layouts.dashboard')

@section('content')
    <div class="p-4 sm:ml-16 mt-14 transition-all duration-300">
        <div class="p-4 min-h-[calc(100vh-5rem)]">

            {{-- HERO HEADER --}}
            <x-jumbotron title="MARQUEE TEXT" image="assets/images/production.jpg" alt="Marquee Text">
                Manage the running text shown at the bottom of the
                <span class="font-semibold text-red-600">Home dashboard</span>
                for <span class="font-semibold">{{ session('selected_line_name') }}</span>.
                Leave the text empty to hide it.
            </x-jumbotron>

            <div class="grid grid-cols-1 xl:grid-cols-3 gap-6">

                {{-- ===== FORM + PREVIEW ===== --}}
                <div class="xl:col-span-2">
                    <x-typography.heading eyebrow="Operations Input" title="Running Text" />
                    <x-card class="p-5">
                        <form action="{{ route('marquee-texts.update') }}" method="POST" class="space-y-4">
                            @csrf
                            @method('PUT')

                            {{-- 1. Input teks + counter --}}
                            <div>
                                <div class="flex items-end justify-between mb-1">
                                    <label for="marquee-text" class="block text-[11px] font-bold tracking-wider text-gray-500 uppercase">Text</label>
                                    <span class="text-[11px] font-medium text-gray-400"><span id="marquee-count">0</span>/255</span>
                                </div>
                                <textarea id="marquee-text" name="text" rows="3" maxlength="255"
                                    placeholder="e.g., Safety first! Zero accident target this month."
                                    @class([
                                        'w-full border rounded-lg px-3 py-2.5 text-sm text-gray-700 placeholder:text-gray-400 bg-white shadow-sm focus:outline-none focus:ring-2 focus:border-transparent transition resize-y',
                                        'border-red-400 focus:ring-red-400' => $errors->has('text'),
                                        'border-gray-300 hover:border-gray-400 focus:ring-sky-400' => !$errors->has('text'),
                                    ])>{{ old('text', $marquee?->text) }}</textarea>
                                @error('text')
                                    <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                                @enderror
                            </div>

                            {{-- 2. Preview (sama dengan tampilan di Home) --}}
                            <div>
                                <p class="mb-1 text-[11px] font-bold tracking-wider text-gray-500 uppercase">Preview</p>
                                <div class="rounded-sm border border-yellow-300 bg-[#fff333] shadow-sm overflow-hidden">
                                    <marquee id="marquee-preview" behavior="scroll" direction="left" scrollamount="10"
                                        class="block py-2 text-2xl font-semibold text-red-500">{{ old('text', $marquee?->text) }}</marquee>
                                </div>
                                <p id="marquee-empty" class="mt-1 text-xs text-gray-400 hidden">Text is empty, the marquee will be hidden on Home.</p>
                            </div>

                            {{-- 3. Tombol --}}
                            <div class="flex flex-col-reverse sm:flex-row sm:items-center sm:justify-between gap-3 border-t border-gray-100 pt-4">
                                <p class="text-xs text-gray-400">
                                    @if ($marquee)
                                        Last updated {{ $marquee->updated_at?->format('d M Y H:i') }}
                                    @else
                                        No marquee text for this line yet.
                                    @endif
                                </p>
                                <x-button variant="success" type="submit" class="w-full sm:w-auto">
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/>
                                    </svg>
                                    Save Text
                                </x-button>
                            </div>
                        </form>
                    </x-card>
                </div>

                {{-- ===== RIWAYAT PERUBAHAN ===== --}}
                <div>
                    <x-typography.heading eyebrow="History" title="Recent Changes" />
                    <x-card class="divide-y divide-gray-100">
                        @forelse ($history as $log)
                            <div class="p-4">
                                <div class="flex items-center justify-between gap-2">
                                    <span class="text-sm font-semibold text-gray-800 truncate">{{ $log->user_name ?? 'System' }}</span>
                                    <span class="shrink-0 px-2 py-0.5 rounded-full text-[11px] font-bold {{ config("activity.actions.{$log->action}.class") }}">
                                        {{ config("activity.actions.{$log->action}.label", $log->action) }}
                                    </span>
                                </div>
                                <p class="mt-1 text-xs text-gray-400 tabular-nums">{{ $log->created_at->format('d M Y H:i') }}</p>
                                @php($text = $log->action === 'updated' ? data_get($log->changes, 'text.1') : data_get($log->changes, 'text'))
                                @if (filled($text))
                                    <p class="mt-2 text-sm text-gray-600 break-words">{{ $text }}</p>
                                @endif
                            </div>
                        @empty
                            <p class="p-6 text-center text-sm text-gray-400">No changes recorded yet.</p>
                        @endforelse
                    </x-card>
                </div>
            </div>
        </div>

        {{-- FOOTER --}}
        <x-footer />
    </div>
@endsection

@push('scripts')
<script>
    // Counter karakter + preview live
    (() => {
        const input   = document.getElementById('marquee-text');
        const preview = document.getElementById('marquee-preview');
        const count   = document.getElementById('marquee-count');
        const empty   = document.getElementById('marquee-empty');

        const render = () => {
            const text = input.value.trim();
            preview.textContent = text;
            count.textContent   = input.value.length;
            preview.parentElement.classList.toggle('hidden', text === '');
            empty.classList.toggle('hidden', text !== '');
        };

        input.addEventListener('input', render);
        render();
    })();
</script>
@endpush
