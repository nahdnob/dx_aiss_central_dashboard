@props([
    'pattern',
    'prefix',
])

{{-- Saran LCL/UCL dari data historis (SPC I-MR). Hanya mengisi form; menyimpan tetap lewat tombol Save. --}}
<div x-data="limitSuggest({
        url: @js(route('cycletimes.setting.suggest-limits', $pattern->id)),
        minInput: @js($prefix . '-min-time'),
        maxInput: @js($prefix . '-max-time'),
     })"
     class="mt-4 rounded-xl border border-sky-100 bg-sky-50/40 p-4">

    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <p class="text-[10px] font-bold tracking-widest text-sky-700 uppercase">Suggest Limits &middot; SPC I-MR</p>
            <p class="text-xs text-gray-500">Hitung LCL/UCL dari data siklus aktual: x&#772; &plusmn; 2.66 &times; MR&#772; per POS.</p>
        </div>
        <div class="flex items-center gap-2">
            <select x-model.number="days" class="h-9 border border-gray-200 rounded-lg px-2 text-sm text-gray-700 bg-white focus:outline-none focus:ring-2 focus:ring-sky-400">
                <option value="7">7 hari</option>
                <option value="14">14 hari</option>
                <option value="30">30 hari</option>
                <option value="60">60 hari</option>
                <option value="90">90 hari</option>
            </select>
            <button type="button" @click="calculate()" :disabled="loading"
                    class="h-9 px-4 text-xs font-bold uppercase text-white bg-gradient-to-r from-sky-500 to-sky-600 rounded-lg hover:brightness-110 shadow-sm transition disabled:opacity-60 disabled:cursor-wait">
                <span x-show="!loading">Calculate</span>
                <span x-show="loading" x-cloak>Menghitung&hellip;</span>
            </button>
        </div>
    </div>

    <p x-show="error" x-cloak x-text="error" class="mt-3 text-xs font-semibold text-red-600"></p>

    <template x-if="result">
        <div class="mt-4 space-y-3">
            <p class="text-[11px] text-gray-500">
                Data <span class="font-semibold" x-text="result.period.from + ' s/d ' + result.period.to"></span>
                &middot; minimal <span x-text="result.min_points"></span> siklus valid per POS
                &middot; titik di luar batas awal dibuang sekali (Phase I).
            </p>

            {{-- Statistik per POS --}}
            <div class="overflow-x-auto rounded-lg border border-gray-100 bg-white">
                <table class="w-full text-xs tabular-nums">
                    <thead class="bg-gray-50 text-[10px] uppercase tracking-wider text-gray-400">
                        <tr>
                            <th class="px-3 py-2 text-left">POS</th>
                            <th class="px-3 py-2 text-right" title="Siklus dipakai / dibuang Phase I">n (excl.)</th>
                            <th class="px-3 py-2 text-right">Mean</th>
                            <th class="px-3 py-2 text-right" title="σ = MR̄ / 1.128">&sigma;</th>
                            <th class="px-3 py-2 text-right">LCL</th>
                            <th class="px-3 py-2 text-right">UCL</th>
                            <th class="px-3 py-2 text-right" title="> 1 atau < -1: distribusi miring">Skew</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        <template x-for="p in result.positions" :key="p.sensor_id">
                            <tr :class="p.sufficient ? 'text-gray-700' : 'text-gray-400'">
                                <td class="px-3 py-2 font-bold whitespace-nowrap">
                                    <span x-text="p.label"></span>
                                    <span x-show="!p.sufficient" class="ml-1 text-[9px] font-semibold uppercase text-amber-600">data kurang</span>
                                </td>
                                <td class="px-3 py-2 text-right">
                                    <span x-text="p.used ?? p.n"></span><span x-show="p.excluded" class="text-gray-400" x-text="' (' + p.excluded + ')'"></span>
                                </td>
                                <td class="px-3 py-2 text-right" x-text="fmt(p.mean)"></td>
                                <td class="px-3 py-2 text-right" x-text="fmt(p.sigma)"></td>
                                <td class="px-3 py-2 text-right font-semibold" x-text="fmt(p.lcl)"></td>
                                <td class="px-3 py-2 text-right font-semibold" x-text="fmt(p.ucl)"></td>
                                <td class="px-3 py-2 text-right" :class="Math.abs(p.skewness) > 1 ? 'text-amber-600 font-bold' : ''" x-text="p.skewness ?? '–'"></td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </div>

            {{-- Saran untuk pattern --}}
            <template x-if="result.suggested">
                <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3">
                    <div class="text-xs text-gray-700 space-y-0.5">
                        <p class="font-bold text-emerald-800">Saran untuk pattern (batas terluas dari semua POS)</p>
                        <p>
                            LCL <span class="font-bold tabular-nums" x-text="result.suggested.lcl + 's'"></span>
                            <span class="text-gray-400" x-text="'(' + result.suggested.lcl_from + ', sekarang ' + result.pattern.min_time + 's)'"></span>
                            &middot;
                            UCL <span class="font-bold tabular-nums" x-text="result.suggested.ucl + 's'"></span>
                            <span class="text-gray-400" x-text="'(' + result.suggested.ucl_from + ', sekarang ' + result.pattern.max_time + 's)'"></span>
                        </p>
                        <p x-show="applied" x-cloak class="font-semibold text-emerald-700">Sudah diisi ke form. Klik <span class="underline">Save Changes</span> untuk menyimpan.</p>
                    </div>
                    <button type="button" @click="apply()"
                            class="h-9 px-4 text-xs font-bold uppercase text-white bg-gradient-to-r from-emerald-500 to-teal-600 rounded-lg hover:brightness-110 shadow-sm transition">
                        Apply to form
                    </button>
                </div>
            </template>

            <template x-if="!result.suggested">
                <p class="rounded-lg border border-dashed border-gray-300 bg-white px-4 py-3 text-xs text-gray-500">
                    Belum ada POS dengan data cukup pada periode ini. Coba periode lebih panjang, atau tunggu data produksi terkumpul.
                </p>
            </template>

            {{-- Peringatan --}}
            <template x-if="result.warnings.length">
                <ul class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-xs text-amber-800 space-y-1 list-disc list-inside">
                    <template x-for="w in result.warnings">
                        <li x-text="w"></li>
                    </template>
                </ul>
            </template>
        </div>
    </template>
</div>

@pushOnce('scripts', 'limit-suggest')
    <script>
        window.limitSuggest = function ({ url, minInput, maxInput }) {
            return {
                days: 14,
                loading: false,
                error: null,
                result: null,
                applied: false,

                fmt(v) {
                    return v === null || v === undefined ? '–' : Number(v).toFixed(2);
                },

                async calculate() {
                    this.loading = true;
                    this.error = null;
                    this.applied = false;
                    try {
                        const res = await fetch(`${url}?days=${this.days}`, {
                            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                        });
                        if (!res.ok) throw new Error(`HTTP ${res.status}`);
                        this.result = await res.json();
                    } catch (e) {
                        this.result = null;
                        this.error = 'Gagal menghitung saran limit (' + e.message + ').';
                    } finally {
                        this.loading = false;
                    }
                },

                apply() {
                    const s = this.result?.suggested;
                    if (!s) return;
                    for (const [id, value] of [[minInput, s.lcl], [maxInput, s.ucl]]) {
                        const input = document.getElementById(id);
                        if (!input) continue;
                        input.value = value;
                        input.dispatchEvent(new Event('input', { bubbles: true }));
                        input.classList.add('ring-2', 'ring-emerald-400');
                        setTimeout(() => input.classList.remove('ring-2', 'ring-emerald-400'), 1500);
                    }
                    this.applied = true;
                },
            };
        };
    </script>
@endPushOnce
