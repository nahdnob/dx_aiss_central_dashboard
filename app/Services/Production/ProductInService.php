<?php

namespace App\Services\Production;

use App\Models\Line;
use App\Models\ProductIn;
use App\Models\ProductSummary;
use App\Services\Production\SummaryService;
use App\Support\NetworkPath;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Sync product in dari file pokayoke (Data Scan.txt) → product_ins + product_summaries.
 */
class ProductInService
{

    /** Batas waktu kalibrasi run ini (microtime), null = tanpa batas */
    private ?float $deadline = null;

    public function __construct(
        protected SummaryService $summaryService,   // update product_summaries
        protected ShiftResolver $shifts             // shift & folder aktif
    ) {}

    /**
     * Line yang punya pokayoke_path. Command sync tiap line di dalam ProductWriteLock line tsb.
     */
    public function lines()
    {
        return Line::query()->whereNotNull('pokayoke_path')->get();
    }

    /**
     * Sync 1 line: initial load / kalibrasi (ganti hari) / lanjut dari part_id terakhir.
     * 1 run dibatasi CALIBRATION_BUDGET detik, sisanya lanjut di run berikutnya.
     */
    public function syncLine(Line $line): void {

        $this->deadline = microtime(true) + ProductWriteLock::CALIBRATION_BUDGET;

        // 1. Cek akses folder jaringan
        $access = NetworkPath::check($line->pokayoke_path);

        if (!$access['ok']) {
            Log::error('[PRODUCT-IN][PATH_UNREACHABLE]', [
                'line_id' => $line->id,
                'path'    => $line->pokayoke_path,
                'reason'  => $access['reason'],
            ]);
            return;
        }

        // 2. Shift aktif, data terakhir, path file shift ini
        $today    = now();
        $shift    = $this->shifts->current($today);
        $lastData = ProductIn::query()->where('line_id', $line->id)->orderByDesc('id')->first();

        $folderDate = $shift['folder_date'] ?? $today->copy();
        $filePath   = ($shift && $shift['folder'])
            ? $this->getFilePath($line, $folderDate, $shift['folder'])
            : null;

        // 3. Belum ada data → initial load dari file shift ini
        if ($lastData === null) {

            if ($filePath === null) {
                return;
            }

            $this->processFile($line, $folderDate, $shift['folder'], $filePath);
            $this->markCaughtUpIfDone($line);
            return;
        }

        // 4. Data terakhir beda hari → kalibrasi (baca ulang semua folder yang terlewat)
        $lastDate = Carbon::parse($lastData->time_in)->toDateString();
        $nowDate  = $today->toDateString();

        if ($lastDate !== $nowDate) {
            // Status calibrating: WIP belum boleh auto-close. Gagal di tengah → tetap belum caught up
            // Lewat batas waktu → stop, lanjut dari data terakhir di run berikutnya (tetap calibrating)
            SyncState::markCalibrating(SyncState::IN, $line->id);
            $this->calibrate($line, $lastData, $lastDate, $nowDate);

            if ($this->timeUp()) {
                Log::info('[PRODUCT-IN][CALIBRATION_PAUSED]', [
                    'line_id' => $line->id,
                    'last_in' => ProductIn::query()->where('line_id', $line->id)->max('time_in'),
                ]);
                return;
            }

            SyncState::markCaughtUp(SyncState::IN, $line->id);
            return;
        }

        // 5. Hari sama → file shift ini wajib ada
        if ($filePath === null || !file_exists($filePath)) {
            return;
        }

        // 6. Cari baris part_id terakhir di file
        $data = file($filePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        $lastIndex = collect($data)->search(
            fn ($row) => str_contains($row, $lastData->part_id)
        );

        // 6.1 Sudah baris terakhir → tidak ada data baru
        if ($lastIndex !== false && $lastIndex === array_key_last($data)) {
            SyncState::markCaughtUp(SyncState::IN, $line->id);
            return;
        }

        // 7. Proses mulai baris setelahnya (tidak ketemu → dari awal)
        $startIndex = $lastIndex === false ? 0 : $lastIndex + 1;

        $this->processFile($line, $folderDate, $shift['folder'], $filePath, $startIndex);
        $this->markCaughtUpIfDone($line);
    }

    /**
     * Path: {pokayoke_path}\{yyyy}\{m}\{dd}\{DAY|NIGHT}\PRODUCTION DATA\Data Scan.txt
     */
    private function getFilePath(Line $line, $date, string $shift): string
    {
        return NetworkPath::resolve($line->pokayoke_path . '\\'
                . $date->year . '\\'
                . $date->month . '\\'
                . $date->format('d') . '\\'
                . $shift . '\\PRODUCTION DATA\\Data Scan.txt');
    }

    /**
     * Proses file mulai $startIndex: simpan baris OK + update summary.
     */
    private function processFile(Line $line, $currentDate, string $folder, string $filePath, int $startIndex = 0): void{

        // 1. Baca file
        if (!file_exists($filePath)) {
            return;
        }

        $data = file($filePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        for ($i = $startIndex; $i < count($data); $i++) {

            // 2. Lewat batas waktu kalibrasi → berhenti (data tersimpan s/d baris ini)
            if ($this->timeUp()) {
                return;
            }

            // 3. Parse baris, hanya judgement OK
            $parsed = $this->parseLine($data[$i]);

            if ($parsed && $parsed['judgement'] === 'OK') {

                // 4. Simpan product_in
                $product = $this->save($line, $currentDate, $folder, $parsed);

                if ($product) {
                    // 5. Update summary, skip jika data lama sudah masuk range summary (first_id..last_id)
                    $alreadyCovered = !$product->wasRecentlyCreated
                        && ProductSummary::query()->where('line_id', $product->line_id)
                            ->where('first_id', '<=', $product->id)
                            ->where('last_id', '>=', $product->id)
                            ->exists();

                    if (!$alreadyCovered) {
                        try {
                            $this->summaryService->updateSummary($product);
                        } catch (\Throwable $e) {
                            Log::error('[PRODUCT-IN][SUMMARY_FAIL]', [
                                'part_id' => $product->part_id,
                                'error'   => $e->getMessage(),
                            ]);
                        }
                    }
                }
            }
        }
    }

    /**
     * Parse 1 baris Data Scan.txt. Posisi kolom beda tergantung panjang part number (kolom 3).
     */
    private function parseLine(string $line): ?array
    {
        $cols = preg_split('/[\t\s]+/', trim($line));

        if (!isset($cols[3])) {
            return null;
        }

        // Format A: part number pendek (< 15 char)
        if (strlen($cols[3]) < 15) {

            return [
                'timeIn'     => $cols[0]  ?? null,
                'partNumber' => $cols[3]  ?? null,
                'partId'     => $cols[10] ?? null,
                'judgement'  => $cols[12] ?? null,
            ];
        }

        // Format B: part number panjang → ambil 13 char pertama
        return [
            'timeIn'     => $cols[0]  ?? null,
            'partNumber' => substr($cols[3], 0, 13),
            'partId'     => $cols[9]  ?? null,
            'judgement'  => $cols[11] ?? null,
        ];
    }

    /**
     * Simpan 1 product_in (unik per line + part_id). Default quantity 2 pcs per scan.
     */
    private function save(Line $line, $currentDate, string $folder, array $parsed, int $quantity = 2): ?ProductIn {

        // 1. Validasi field wajib
        if (empty($parsed['partId']) || empty($parsed['partNumber']) || empty($parsed['timeIn'])) {
            return null;
        }

        // 2. Tanggal asli (shift malam lewat tengah malam → +1 hari)
        $baseDate = $this->shifts->resolveDate($currentDate, $folder, $parsed['timeIn']);

        $dateTimeIn = $baseDate->format('Y-m-d') . ' ' . $parsed['timeIn'];

        // 3. Insert jika belum ada
        return ProductIn::query()->firstOrCreate(
            [
                'line_id' => $line->id,
                'part_id' => $parsed['partId'],
            ],
            [
                'part_number' => $parsed['partNumber'],
                'time_in'     => $dateTimeIn,
                'quantity'    => $quantity,
            ]
        );
    }

    /**
     * Kalibrasi: proses semua folder DAY / NIGHT dari tanggal data terakhir s/d hari ini.
     */
    private function calibrate(Line $line, $lastData, string $lastDate, string $nowDate): int {

        $count    = 0;
        $lastTime = Carbon::parse($lastData->time_in)->format('H:i:s');

        // 1. Folder data terakhir (sebelum workday start → folder hari sebelumnya)
        $lastFolderDate = $lastTime < $this->shifts->workdayStart()
            ? Carbon::parse($lastDate)->subDay()->toDateString()
            : $lastDate;

        $currentDate = Carbon::parse($lastFolderDate)->startOfDay();
        $endDate     = Carbon::parse($nowDate)->startOfDay();
        $shifts      = ['DAY', 'NIGHT'];

        // 2. Titik lanjut di folder data terakhir (start index per shift, null = skip)
        $resume = $this->resumePoints($line, $currentDate, $lastData->part_id);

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

                // 3.2 Folder data terakhir → lanjut setelah part_id terakhir, file sebelumnya skip
                if ($currentDate->toDateString() === $lastFolderDate) {

                    if ($resume[$shift] === null) {
                        continue;
                    }

                    $startIndex = $resume[$shift];
                }

                // 3.3 Proses file (count = jumlah file)
                $this->processFile($line, $currentDate, $shift, $filePath, $startIndex);
                $count++;
            }

            $currentDate->addDay();
        }

        return $count;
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
            SyncState::markCaughtUp(SyncState::IN, $line->id);
        }
    }
}
