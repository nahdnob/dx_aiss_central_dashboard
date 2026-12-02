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
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Collection;

/**
 * Sync product out dari file kanban (Data.txt) → product_outs, lalu alokasi FIFO ke product_ins.
 */
class ProductOutService
{
    public function __construct(
        private FifoService $fifoService,           // alokasi out → in
        private SummaryService $summaryService,     // update product_summaries
        private ShiftResolver $shifts               // shift & folder aktif
    ) {}

    /**
     * Sync semua line yang punya kanban_path. Return: jumlah data baru.
     */
    public function sync(): int {

        // 1. Lock agar tidak jalan dobel (TTL 300 detik)
        $lock = Cache::lock('product-out-sync', 300);

        if (!$lock->get()) {
            Log::warning('[PRODUCT-OUT][LOCKED]');
            return 0;
        }

        try {

            $count = 0;

            foreach (Line::query()->whereNotNull('kanban_path')->get() as $line) {

                // 2. Cek akses folder jaringan, skip jika tidak bisa
                $access = NetworkPath::check($line->kanban_path);

                if (!$access['ok']) {
                    Log::error('[PRODUCT-OUT][PATH_UNREACHABLE]', [
                        'line_id' => $line->id,
                        'path'    => $line->kanban_path,
                        'reason'  => $access['reason'],
                    ]);
                    continue;
                }

                // 3. Retry alokasi yang tertunda, lalu sync data baru
                $this->retryUnallocated($line);
                $count += $this->syncLine($line);
            }

            return $count;

        } finally {

            // 4. Lepas lock
            $lock->release();
        }
    }

    /**
     * Sync 1 line: initial load / kalibrasi (ganti hari) / lanjut dari tag terakhir.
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
            SyncState::markCaughtUp(SyncState::OUT, $line->id);
            Log::info('[PRODUCT-OUT][SYNC_END]', ['line_id' => $line->id, 'processed' => $count, 'mode' => 'initial']);
            return $count;
        }

        // 3. Data terakhir beda hari → kalibrasi (baca ulang semua folder yang terlewat)
        $lastDate = Carbon::parse($lastData->time_out)->toDateString();
        $nowDate  = $today->toDateString();

        if ($lastDate !== $nowDate) {
            // Status calibrating: WIP belum boleh auto-close. Gagal di tengah → tetap belum caught up
            SyncState::markCalibrating(SyncState::OUT, $line->id);
            $count = $this->calibrate($line, $lastData, $lastDate, $nowDate);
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
        SyncState::markCaughtUp(SyncState::OUT, $line->id);

        Log::info('[PRODUCT-OUT][SYNC_END]', ['line_id' => $line->id, 'processed' => $count]);

        return $count;
    }

    /**
     * Path: {kanban_path}\{yyyy}\{m}\{dd}\{DAY|NIGHT}\KANBAN DATA\Data.txt
     */
    private function getFilePath(Line $line, $date, string $shift): string {

        return $line->kanban_path . '\\'
                . $date->year . '\\'
                . $date->month . '\\'
                . $date->format('d') . '\\'
                . $shift . '\\KANBAN DATA\\Data.txt';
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

        // 2. Loop per tanggal & per folder shift
        while ($currentDate->lte($endDate)) {

            foreach ($shifts as $shift) {

                $filePath = $this->getFilePath($line, $currentDate, $shift);

                if (!file_exists($filePath)) {
                    continue;
                }

                $startIndex = 0;

                // 2.1 Folder data terakhir → lanjut setelah tag_id terakhir
                if ($currentDate->toDateString() === $lastFolderDate) {

                    $data = file($filePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

                    $foundIndex = collect($data)->search(
                        fn ($row) => str_contains($row, $lastData->tag_id)
                    );

                    $startIndex = ($foundIndex !== false) ? $foundIndex + 1 : 0;
                }

                // 2.2 Proses file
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
        ProductOut::query()->where('line_id', $line->id)
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))->from('product_ins')
                ->whereColumn('product_ins.product_out_id', 'product_outs.id');
            })
            ->orderBy('time_out')
            ->orderBy('id')
            ->each(function ($out) {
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
}
