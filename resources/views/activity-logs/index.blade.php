@extends('layouts.dashboard')

@section('content')
    <div class="p-4 sm:ml-16 mt-14 transition-all duration-300">
        <div class="p-4 min-h-[calc(100vh-5rem)]">

            {{-- HERO HEADER --}}
            <x-jumbotron title="ACTIVITY LOG" image="assets/images/setting.jpg" alt="Activity Log">
                Audit trail of all user activity in the
                <span class="font-semibold text-red-600">AISS Dashboard</span>:
                sign-ins, sign-outs, failed sign-ins and every data change, across all lines.
            </x-jumbotron>

            <div class="flex items-end justify-between">
                <x-typography.heading eyebrow="Audit Trail" title="User Activity" />
            </div>

            <x-table :headers="['Time', 'User', 'Action', 'Data', 'Line', 'Details']">

                {{-- ===== FILTER ===== --}}
                <x-slot:toolbar>
                    <form method="GET" action="{{ route('activity-logs.index') }}" class="grid w-full grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-[minmax(0,2fr)_repeat(4,minmax(0,1fr))_auto] xl:items-end">
                        <x-form.input id="log-search" name="search" label="Search" :value="request('search')" placeholder="User, NPK, or data name..." />
                        <x-form.select id="log-action" name="action" label="Action" :options="$actions" :value="request('action')" placeholder="All actions" />
                        <x-form.select id="log-subject" name="subject" label="Data" :options="$subjects" :value="request('subject')" placeholder="All data" />
                        <x-form.input id="log-from" name="from" type="date" label="From" :value="request('from')" />
                        <x-form.input id="log-to" name="to" type="date" label="To" :value="request('to')" />
                        <div class="flex gap-2">
                            <x-button type="submit" class="flex-1 xl:flex-none">Filter</x-button>
                            @if (request()->hasAny(['search', 'action', 'subject', 'from', 'to']))
                                <x-button variant="secondary" :href="route('activity-logs.index')" class="flex-1 xl:flex-none">Reset</x-button>
                            @endif
                        </div>
                    </form>
                </x-slot:toolbar>

                {{-- ===== ROWS ===== --}}
                @forelse ($logs as $log)
                    @php($action = config("activity.actions.{$log->action}"))
                    <tr class="hover:bg-gray-50/50 transition-colors duration-150 align-top">
                        {{-- Waktu --}}
                        <td class="px-5 py-4 whitespace-nowrap font-mono text-xs text-gray-500">
                            <div class="text-gray-700">{{ $log->created_at->format('d M Y') }}</div>
                            <div>{{ $log->created_at->format('H:i:s') }}</div>
                        </td>

                        {{-- Pelaku --}}
                        <td class="px-5 py-4">
                            <div class="text-sm font-semibold text-gray-800">{{ $log->user_name ?? 'Unknown' }}</div>
                            <div class="text-xs text-gray-400">
                                {{ $log->user_npk ? 'NPK ' . $log->user_npk : '' }}
                                @if ($log->ip_address)
                                    · {{ $log->ip_address }}
                                @endif
                            </div>
                        </td>

                        {{-- Aksi --}}
                        <td class="px-5 py-4 text-center">
                            <span class="inline-flex items-center px-2.5 py-1 rounded-full text-xs font-bold whitespace-nowrap {{ $action['class'] ?? 'bg-gray-100 text-gray-600' }}">
                                {{ $action['label'] ?? $log->action }}
                            </span>
                        </td>

                        {{-- Data yang diubah --}}
                        <td class="px-5 py-4">
                            @if ($log->subject_type)
                                <div class="text-[11px] font-bold tracking-wider text-gray-400 uppercase">{{ $log->subjectName() }}</div>
                                <div class="text-sm text-gray-700 break-words">{{ $log->subject_label }}</div>
                            @else
                                <span class="text-gray-300">—</span>
                            @endif
                        </td>

                        {{-- Line --}}
                        <td class="px-5 py-4 text-center text-sm text-gray-600 whitespace-nowrap">
                            {{ $log->line?->name ?? '—' }}
                        </td>

                        {{-- Detail perubahan --}}
                        <td class="px-5 py-4 text-xs text-gray-600 min-w-[260px] max-w-md">
                            @if (!empty($log->changes))
                                <details class="group/details">
                                    <summary class="cursor-pointer select-none font-semibold text-sky-600 hover:text-sky-700">
                                        {{ count($log->changes) }} {{ \Illuminate\Support\Str::plural('field', count($log->changes)) }}
                                    </summary>
                                    <dl class="mt-2 space-y-1.5">
                                        @foreach ($log->changes as $field => $value)
                                            <div>
                                                <dt class="font-bold text-gray-500">{{ \Illuminate\Support\Str::headline($field) }}</dt>
                                                <dd class="break-words">
                                                    @if ($log->action === 'updated' && is_array($value) && array_is_list($value) && count($value) === 2)
                                                        <span class="text-red-600 line-through decoration-red-300">{{ $value[0] ?? '(empty)' }}</span>
                                                        <span class="text-gray-400">→</span>
                                                        <span class="text-emerald-700">{{ $value[1] ?? '(empty)' }}</span>
                                                    @else
                                                        {{ is_array($value) ? json_encode($value) : ($value ?? '(empty)') }}
                                                    @endif
                                                </dd>
                                            </div>
                                        @endforeach
                                    </dl>
                                </details>
                            @else
                                <span class="text-gray-300">—</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <x-table.empty :colspan="6" message="No activity recorded yet." />
                @endforelse

                {{-- ===== PAGINATION ===== --}}
                <x-slot:footer>
                    <x-pagination :paginator="$logs" label="activity" variant="numbered" />
                </x-slot:footer>
            </x-table>
        </div>

        {{-- FOOTER --}}
        <x-footer />
    </div>
@endsection
