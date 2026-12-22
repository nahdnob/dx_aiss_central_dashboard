<?php

namespace App\Services\Production;

use App\Models\Line;
use App\Models\ProductOut;
use App\Models\ProductIn;

use App\Services\Production\FifoService;
use App\Services\Production\SummaryService;
use App\Support\NetworkPath;

use Carbon\Carbon;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Collection;

/**
 * Sync product out dari file kanban (Data.txt) → product_outs, lalu alokasi FIFO ke product_ins.
 */
class ProductOutService
{
    /** Batas waktu kalibrasi run ini (microtime), null = tanpa batas */
    private ?float $deadline = null;

    public function __construct(
        private FifoService $fifoService,           // alokasi out → in
        private SummaryService $summaryService,     // update product_summaries
        private ShiftResolver $shifts               // shift & folder aktif
    ) {}

    /**
     * Line yang punya kanban_path. Command sync tiap line di dalam ProductWriteLock line tsb
     * (overlap antar run dicegah withoutOverlapping scheduler).
     */
    public function lines()
    {
        return Line::query()->whereNotNull('kanban_path')->get();
    }

    /**
     * Sync 1 line. Return: jumlah data baru.
     */
    public function sync(Line $line): int {

        // 1. Cek akses folder jaringan, skip jika tidak bisa
        $access = NetworkPath::check($line->kanban_path);

        if (!$access['ok']) {
            Log::error('[PRODUCT-OUT][PATH_UNREACHABLE]', [
                'line_id' => $line->id,
                'path'    => $line->kanban_path,
                'reason'  => $access['reason'],
            ]);
            return 0;
        }

        // 2. Batas waktu 1 run line ini (retry + sync), sisanya lanjut di run berikutnya
        $this->deadline = microtime(true) + ProductWriteLock::CALIBRATION_BUDGET;

        // 3. Retry alokasi yang tertunda, lalu sync data baru
        $this->retryUnallocated($line);

        return $this->syncLine($line);
    }

    /**
     * Sync 1 line: initial load / kalibrasi (ganti hari) / lanjut dari tag terakhir.
     * Lewat batas waktu (deadline dari sync()) → berhenti, belum caught up.
     */
    private function syncLine(Line $line): int {

        Log::info('[PRODUCT-OUT][SYNC_START]', ['line_id' => $line->id]);

        // 1. Shift aktif, data terakhir, path file shift ini
        $today    = now();
        $now      = $today->format('H:i:s');   // untuk log FILE_PATH_NULL
        $shift    = $this->shifts->current($today);
        $lastData = ProductOut::query()->where('line_id', $line->id)->orderByDesc('id')->first();

        $folderDate = $shift['folder_date'] ?? $today->copy();
        $filePath   = ($shift && $shift['folder'])
            ? $this->getFilePath($line, $folderDate, $shift['folder'])
            : null;

        // 2. Belum ada data → initial load dari file shift ini
        if ($lastData === null) {

            if (!$filePath) {
                Log::warning('[PRODUCT-OUT][FILE_PATH_NULL]', ['line_id' => $line->id, 'shift_id' => $shift['id'] ?? null, 'time' => $now]);
                return 0;
            }

            $count = $this->processFile($line, $folderDate, $shift['folder'], $filePath);
            $this->markCaughtUpIfDone($line);
            Log::info('[PRODUCT-OUT][SYNC_END]', ['line_id' => $line->id, 'processed' => $count, 'mode' => 'initial']);
            return $count;
        }

        // 3. Data terakhir beda hari → kalibrasi (baca ulang semua folder yang terlewat)
        $lastDate = Carbon::parse($lastData->time_out)->toDateString();
        $nowDate  = $today->toDateString();

        if ($lastDate !== $nowDate) {
            // Status calibrating: WIP belum boleh auto-close. Gagal di tengah → tetap belum caught up
            // Lewat batas waktu → stop, lanjut dari data terakhir di run berikutnya (tetap calibrating)
            SyncState::markCalibrating(SyncState::OUT, $line->id);
            $count = $this->calibrate($line, $lastData, $lastDate, $nowDate);

            if ($this->timeUp()) {
                Log::info('[PRODUCT-OUT][CALIBRATION_PAUSED]', [
                    'line_id'   => $line->id,
                    'processed' => $count,
                    'last_out'  => ProductOut::query()->where('line_id', $line->id)->max('time_out'),
                ]);
                return $count;
            }

            SyncState::markCaughtUp(SyncState::OUT, $line->id);
            Log::info('[PRODUCT-OUT][SYNC_END]', ['line_id' => $line->id, 'processed' => $count, 'mode' => 'calibration']);
            return $count;
        }

        // 4. Hari sama → file shift ini wajib ada
        if (!$filePath || !file_exists($filePath)) {
            Log::warning('[PRODUCT-OUT][FILE_PATH_NULL]', ['line_id' => $line->id, 'shift_id' => $shift['id'] ?? null, 'time' => $now]);
            return 0;
        }

        // 5. Cari baris tag_id terakhir di file
        $data = file($filePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        $lastIndex = collect($data)->search(
            fn ($row) => str_contains($row, $lastData->tag_id)
        );

        // 5.1 Sudah baris terakhir → tidak ada data baru
        if ($lastIndex !== false && $lastIndex === array_key_last($data)) {
            SyncState::markCaughtUp(SyncState::OUT, $line->id);
            Log::info('[PRODUCT-OUT][NO_NEW_DATA]', ['line_id' => $line->id]);
            return 0;
        }

        // 6. Proses mulai baris setelahnya (tidak ketemu → dari awal)
        $startIndex = $lastIndex === false ? 0 : $lastIndex + 1;

        $count = $this->processFile($line, $folderDate, $shift['folder'], $filePath, $startIndex);
        $this->markCaughtUpIfDone($line);

        Log::info('[PRODUCT-OUT][SYNC_END]', ['line_id' => $line->id, 'processed' => $count]);

        return $count;
    }

    /**
     * Path: {kanban_path}\{yyyy}\{m}\{dd}\{DAY|NIGHT}\KANBAN DATA\Data.txt
     */
    private function getFilePath(Line $line, $date, string $shift): string {

        return NetworkPath::resolve($line->kanban_path . '\\'
                . $date->year . '\\'
                . $date->month . '\\'
                . $date->format('d') . '\\'
                . $shift . '\\KANBAN DATA\\Data.txt');
    }

    /**
     * Proses file mulai $startIndex: simpan baris OK, lalu update summary product_ins yang teralokasi.
     */
    private function processFile(Line $line, $currentDate, string $folder, string $filePath, int $startIndex = 0): int {

        // 1. Baca file
        if (!file_exists($filePath)) {

            Log::warning('[PRODUCT-OUT][FILE_NOT_FOUND]', [
                'line_id' => $line->id,
                'path'    => $filePath
            ]);

            return 0;
        }

        try {
            $data = file($filePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        } catch (\Throwable $e) {

            Log::error('[PRODUCT-OUT][READ_FILE_ERROR]', [
                'line_id' => $line->id,
                'message' => $e->getMessage()
            ]);

            return 0;
        }

        $count = 0;
        $affected = collect();      // product_ins yang ter-update FIFO

        try {
            // 2. Parse & simpan tiap baris (hanya judgement OK)
            for ($i = $startIndex; $i < count($data); $i++) {

                // Lewat batas waktu kalibrasi → berhenti (summary tetap di-update di finally)
                if ($this->timeUp()) {
                    break;
                }

                $parsed = $this->parseLine($data[$i]);

                if (!$parsed || $parsed['judgement'] !== 'OK') {
                    continue;
                }

                $changed = $this->save($line, $currentDate, $folder, $parsed);

                if ($changed !== null) {
                    $count++;
                    $affected = $affected->merge($changed);
                }
            }
        } finally {
            // 3. Update summary sekali per product_in (tetap jalan walau loop error)
            foreach ($affected->unique('id')->sortBy('id') as $in) {
                try {
                    $this->summaryService->updateSummary($in);
                } catch (\Throwable $e) {
                    Log::error('[PRODUCT-OUT][SUMMARY_FAIL]', [
                        'product_in_id' => $in->id,
                        'error'         => $e->getMessage(),
                    ]);
                }
            }
        }

        return $count;
    }

    /**
     * Parse 1 baris Data.txt (kolom dipisah spasi). Kolom < 15 → invalid.
     */
    private function parseLine(string $line): ?array {

        $cols = preg_split('/\s+/', trim($line));
        $n    = count($cols);

        if ($n < 15) {
            return null;
        }

        $timeOut = str_replace('.', ':', $cols[0] ?? '');   // 07.45.10 → 07:45:10

        return [
            'timeOut'    => $timeOut,
            'quantity'   => $cols[6] ?? null,
            'partNumber' => substr($cols[$n - 3], 0, 13),   // JK039100-2720 / JK039100-22400Y
            'tagId'      => $cols[$n - 4],                  // 00000D510...
            'judgement'   => $cols[$n - 1],                 // OK
        ];
    }

    /**
     * Simpan 1 product_out (unik per tag_id) lalu alokasi FIFO.
     * Return: product_ins yang terdampak, null jika data sudah ada / invalid.
     */
    private function save(Line $line, $currentDate, string $folder, array $parsed): ?Collection
    {
        // 1. Validasi field wajib
        if (empty($parsed['tagId']) || empty($parsed['partNumber']) || empty($parsed['timeOut'])) {
            return null;
        }

        // 2. Tanggal asli (shift malam lewat tengah malam → +1 hari)
        $parsed['timeOut'] = date('H:i:s', strtotime($parsed['timeOut']));

        $baseDate = $this->shifts->resolveDate($currentDate, $folder, $parsed['timeOut']);

        $dateTimeOut = $baseDate->format('Y-m-d') . ' ' . $parsed['timeOut'];

        // 3. Insert jika tag_id belum ada
        $productOut = ProductOut::query()->firstOrCreate(
            [
                'tag_id' => $parsed['tagId'],
            ],
            [
                'part_number' => $parsed['partNumber'],
                'time_out'    => $dateTimeOut,
                'quantity'    => (int) $parsed['quantity'],
                'line_id'     => $line->id,
            ]
        );

        if (!$productOut->wasRecentlyCreated) {
            return null;
        }

        // 4. Alokasi FIFO ke product_ins
        return $this->fifoService->process($productOut);
    }

    /**
     * Kalibrasi: proses semua folder DAY / NIGHT dari tanggal data terakhir s/d hari ini.
     */
    private function calibrate(Line $line, $lastData, string $lastDate, string $nowDate): int {

        $count    = 0;
        $lastTime = Carbon::parse($lastData->time_out)->format('H:i:s');

        // 1. Folder data terakhir (sebelum workday start → folder hari sebelumnya)
        $lastFolderDate = $lastTime < $this->shifts->workdayStart()
            ? Carbon::parse($lastDate)->subDay()->toDateString()
            : $lastDate;

        $currentDate = Carbon::parse($lastFolderDate)->startOfDay();
        $endDate     = Carbon::parse($nowDate)->startOfDay();
        $shifts      = ['DAY', 'NIGHT'];

        // 2. Titik lanjut di folder data terakhir (start index per shift, null = skip)
        $resume = $this->resumePoints($line, $currentDate, $lastData->tag_id);

        // 3. Loop per tanggal & per folder shift
        while ($currentDate->lte($endDate)) {

            foreach ($shifts as $shift) {

                // 3.1 Lewat batas waktu → stop
                if ($this->timeUp()) {
                    return $count;
                }

                $filePath = $this->getFilePath($line, $currentDate, $shift);

                if (!file_exists($filePath)) {
                    continue;
                }

                $startIndex = 0;

                // 3.2 Folder data terakhir → lanjut setelah tag_id terakhir, file sebelumnya skip
                if ($currentDate->toDateString() === $lastFolderDate) {

                    if ($resume[$shift] === null) {
                        continue;
                    }

                    $startIndex = $resume[$shift];
                }

                // 3.3 Proses file
                $count += $this->processFile($line, $currentDate, $shift, $filePath, $startIndex);
            }

            $currentDate->addDay();
        }

        return $count;
    }

    /**
     * Retry alokasi FIFO untuk product_outs yang belum punya product_ins, lalu update summary.
     */
    private function retryUnallocated(Line $line): void
    {
        // Retry maks 1/3 batas waktu, sisanya untuk sync data baru
        $retryDeadline = min($this->deadline ?? INF, microtime(true) + ProductWriteLock::CALIBRATION_BUDGET / 3);

        ProductOut::query()->where('line_id', $line->id)
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))->from('product_ins')
                ->whereColumn('product_ins.product_out_id', 'product_outs.id');
            })
            ->orderBy('time_out')
            ->orderBy('id')
            ->each(function ($out) use ($retryDeadline) {
                // Lewat batas waktu retry → stop, sisanya di-retry run berikutnya
                if (microtime(true) >= $retryDeadline) {
                    return false;
                }

                $ins = $this->fifoService->process($out);

                foreach ($ins->sortBy('id') as $in) {
                    try {
                        $this->summaryService->updateSummary($in);
                    } catch (\Throwable $e) {
                        Log::error('[PRODUCT-OUT][RETRY_SUMMARY_FAIL]', [
                            'product_in_id' => $in->id,
                            'error'         => $e->getMessage(),
                        ]);
                    }
                }
            });
    }

    /**
     * Start index per folder shift di tanggal data terakhir. Ketemu di NIGHT → DAY sudah selesai (null = skip),
     * agar lanjutan kalibrasi tidak memproses ulang file DAY penuh. Tidak ketemu → dari awal.
     */
    private function resumePoints(Line $line, Carbon $date, string $needle): array
    {
        $find = function (string $shift) use ($line, $date, $needle) {
            $filePath = $this->getFilePath($line, $date, $shift);

            if (!file_exists($filePath)) {
                return false;
            }

            return collect(file($filePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES))
                ->search(fn ($row) => str_contains($row, $needle));
        };

        if (($night = $find('NIGHT')) !== false) {
            return ['DAY' => null, 'NIGHT' => $night + 1];
        }

        if (($day = $find('DAY')) !== false) {
            return ['DAY' => $day + 1, 'NIGHT' => 0];
        }

        return ['DAY' => 0, 'NIGHT' => 0];
    }

    /** Batas waktu run ini sudah lewat */
    private function timeUp(): bool
    {
        return $this->deadline !== null && microtime(true) >= $this->deadline;
    }

    /** Caught up hanya jika file terbaca sampai habis (tidak terpotong batas waktu) */
    private function markCaughtUpIfDone(Line $line): void
    {
        if (!$this->timeUp()) {
            SyncState::markCaughtUp(SyncState::OUT, $line->id);
        }
    }
}
