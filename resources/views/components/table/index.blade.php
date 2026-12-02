@props([
    'headers' => [],
    'dense'   => false, {{-- true: padding header lebih rapat, untuk tabel dengan banyak kolom --}}
])

<div {{ $attributes->merge(['class' => 'bg-white rounded-2xl border border-gray-200 shadow-sm overflow-hidden']) }}>
    @isset($toolbar)
        <div class="p-4 border-b border-gray-100 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
            {{ $toolbar }}
        </div>
    @endisset

    <div class="overflow-x-auto">
        <table class="tabular-nums w-full text-sm text-left">
            <thead>
                <tr class="bg-gray-50 border-b border-gray-150 text-center text-gray-500 font-bold text-[11px] tracking-wider uppercase">
                    @foreach ($headers as $header)
                        <th @class(['py-3', 'px-2 whitespace-nowrap' => $dense, 'px-5' => !$dense])>{{ $header }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100 bg-white">
                {{ $slot }}
            </tbody>
        </table>
    </div>

    {{-- Footer (pagination, dll) --}}
    @isset($footer)
        {{ $footer }}
    @endisset
</div>
