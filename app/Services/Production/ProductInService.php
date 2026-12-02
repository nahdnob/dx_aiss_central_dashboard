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

    public function __construct(
        protected SummaryService $summaryService,   // update product_summaries
        protected ShiftResolver $shifts             // shift & folder aktif
    ) {}

    /**
     * Sync semua line yang punya pokayoke_path.
     */
    public function sync(): void {

        foreach (Line::query()->whereNotNull('pokayoke_path')->get() as $line) {
            $this->syncLine($line);
        }
    }

    /**
     * Sync 1 line: initial load / kalibrasi (ganti hari) / lanjut dari part_id terakhir.
     */
    private function syncLine(Line $line): void {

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
            SyncState::markCaughtUp(SyncState::IN, $line->id);
            return;
        }

        // 4. Data terakhir beda hari → kalibrasi (baca ulang semua folder yang terlewat)
        $lastDate = Carbon::parse($lastData->time_in)->toDateString();
        $nowDate  = $today->toDateString();

        if ($lastDate !== $nowDate) {
            // Status calibrating: WIP belum boleh auto-close. Gagal di tengah → tetap belum caught up
            SyncState::markCalibrating(SyncState::IN, $line->id);
            $this->calibrate($line, $lastData, $lastDate, $nowDate);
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
        SyncState::markCaughtUp(SyncState::IN, $line->id);
    }

    /**
     * Path: {pokayoke_path}\{yyyy}\{m}\{dd}\{DAY|NIGHT}\PRODUCTION DATA\Data Scan.txt
     */
    private function getFilePath(Line $line, $date, string $shift): string
    {
        return $line->pokayoke_path . '\\'
                . $date->year . '\\'
                . $date->month . '\\'
                . $date->format('d') . '\\'
                . $shift . '\\PRODUCTION DATA\\Data Scan.txt';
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

            // 2. Parse baris, hanya judgement OK
            $parsed = $this->parseLine($data[$i]);

            if ($parsed && $parsed['judgement'] === 'OK') {

                // 3. Simpan product_in
                $product = $this->save($line, $currentDate, $folder, $parsed);

                if ($product) {
                    // 4. Update summary, skip jika data lama sudah masuk range summary (first_id..last_id)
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

        // 2. Loop per tanggal & per folder shift
        while ($currentDate->lte($endDate)) {

            foreach ($shifts as $shift) {

                $filePath = $this->getFilePath($line, $currentDate, $shift);

                if (!file_exists($filePath)) {
                    continue;
                }

                $startIndex = 0;

                // 2.1 Folder data terakhir → lanjut setelah part_id terakhir
                if ($currentDate->toDateString() === $lastFolderDate) {

                    $data = file($filePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

                    $foundIndex = collect($data)->search(
                        fn ($row) => str_contains($row, $lastData->part_id)
                    );

                    $startIndex = ($foundIndex !== false) ? $foundIndex + 1 : 0;
                }

                // 2.2 Proses file (count = jumlah file)
                $this->processFile($line, $currentDate, $shift, $filePath, $startIndex);
                $count++;
            }

            $currentDate->addDay();
        }

        return $count;
    }
}
