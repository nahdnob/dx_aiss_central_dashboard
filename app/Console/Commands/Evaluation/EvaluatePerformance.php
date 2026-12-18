<?php

namespace App\Console\Commands\Evaluation;

use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\TransferStats;
use Illuminate\Http\Client\Pool;
use Illuminate\Support\Facades\Http;

/**
 * Uji kinerja (Tabel 3.3 baris 6): waktu respons halaman monitoring lewat HTTP sungguhan.
 * Login seperti browser (token CSRF + cookie session), pilih line, lalu kirim N permintaan
 * dengan C permintaan bersamaan. Jalankan terhadap server yang dipakai saat pengujian.
 */
class EvaluatePerformance extends EvaluationCommand
{
    protected $signature = 'evaluate:performance
        {--url= : Alamat aplikasi (default: APP_URL)}
        {--path=/cycletimes/monitoring : Halaman yang diukur (boleh dengan query, mis. "/cycletimes/monitoring?date=2026-11-28&shift_id=1")}
        {--npk= : NPK akun untuk login (role user/leader/admin)}
        {--password= : Password (kosongkan agar ditanya tanpa tampil di layar)}
        {--line= : ID line yang dipilih setelah login}
        {--requests=30 : Jumlah permintaan}
        {--concurrency=1 : Permintaan bersamaan per gelombang}
        {--target=900 : Target waktu respons (ms)}
        {--csv= : Simpan waktu tiap permintaan ke CSV}';

    protected $description = 'Uji waktu respons halaman monitoring melalui HTTP (login, pilih line, N permintaan)';

    public function handle(): int
    {
        $base = rtrim($this->option('url') ?: config('app.url'), '/');
        $npk  = $this->option('npk') ?: $this->ask('NPK');
        $pass = $this->option('password') ?: $this->secret('Password');
        $line = $this->option('line') ?: $this->resolveLineId();
        $n    = max(1, (int) $this->option('requests'));
        $conc = max(1, (int) $this->option('concurrency'));

        $this->heading('UJI KINERJA HALAMAN', "$base{$this->option('path')} · $n permintaan, $conc bersamaan");

        // 1. Login seperti browser: ambil token CSRF dari form login, kirim dengan cookie session yang sama
        $jar  = new CookieJar();
        $http = fn () => Http::withOptions(['cookies' => $jar, 'allow_redirects' => false])->timeout(30);

        $home = $http()->get("$base/");
        if (!preg_match('/name="_token"\s+value="([^"]+)"/', $home->body(), $m)) {
            $this->error("Token CSRF tidak ditemukan di $base/ (status {$home->status()}). Periksa --url.");
            return self::FAILURE;
        }
        $token = $m[1];

        $login = $http()->acceptJson()->asForm()->post("$base/login", ['_token' => $token, 'npk' => $npk, 'password' => $pass]);
        if (!$login->ok() || !$login->json('success')) {
            $this->error('Login gagal (status ' . $login->status() . '): ' . ($login->json('message') ?? 'periksa NPK/password'));
            return self::FAILURE;
        }

        // Session di-regenerate saat login → ambil token baru untuk permintaan berikutnya
        $page = $http()->get("$base/");
        $token = preg_match('/name="_token"\s+value="([^"]+)"/', $page->body(), $m) ? $m[1] : $token;
        $http()->asForm()->post("$base/select-line", ['_token' => $token, 'line_id' => $line]);

        // 2. Satu permintaan pemanasan (cache view/route), tidak dihitung
        $warm = $http()->get($base . $this->option('path'));
        if ($warm->status() !== 200) {
            $this->error("Halaman mengembalikan status {$warm->status()} (302 = belum login / belum pilih line, 403 = role tidak berhak).");
            return self::FAILURE;
        }

        // 3. Ukur: gelombang berisi $conc permintaan bersamaan, waktu tiap permintaan dari statistik transfer
        $times  = [];
        $status = [];
        $bar    = $this->output->createProgressBar($n);

        for ($done = 0; $done < $n; $done += $conc) {
            $size = min($conc, $n - $done);
            $wave = [];

            $responses = Http::pool(function (Pool $pool) use ($size, $jar, $base, &$wave) {
                for ($i = 0; $i < $size; $i++) {
                    $pool->withOptions([
                        'cookies'         => $jar,
                        'allow_redirects' => false,
                        'on_stats'        => function (TransferStats $stats) use (&$wave) {
                            $wave[] = $stats->getTransferTime() * 1000;
                        },
                    ])->timeout(60)->get($base . $this->option('path'));
                }
            });

            foreach ($responses as $response) {
                $status[] = $response instanceof \Throwable ? 'error' : $response->status();
            }
            array_push($times, ...$wave);
            $bar->advance($size);
        }
        $bar->finish();
        $this->newLine(2);

        // 4. Hasil
        $s      = self::stats($times);
        $target = (float) $this->option('target');
        $ok     = count(array_filter($status, fn ($code) => $code === 200));

        $this->table(['n', 'Status 200', 'Rata-rata (ms)', 'Median (ms)', 'P95 (ms)', 'Min (ms)', 'Maks (ms)'], [[
            $s['n'], "$ok/" . count($status), $this->num($s['mean'], 0), $this->num($s['median'], 0),
            $this->num($s['p95'], 0), $this->num($s['min'], 0), $this->num($s['max'], 0),
        ]]);

        $this->info("Untuk Tabel 4.4: waktu respons rata-rata {$this->num($s['mean'], 0)} ms, P95 {$this->num($s['p95'], 0)} ms "
            . "pada $conc permintaan bersamaan ($n permintaan), " . ($s['p95'] <= $target ? 'memenuhi' : 'belum memenuhi') . " target < {$target} ms.");

        if ($ok < count($status)) {
            $this->warn('Ada respons selain 200: ' . json_encode(array_count_values(array_map('strval', $status))));
        }

        $this->writeCsv(['permintaan', 'waktu_ms', 'status'], array_map(
            fn ($t, $i) => [$i + 1, round($t, 1), $status[$i] ?? ''], $times, array_keys($times)
        ));

        return self::SUCCESS;
    }
}
