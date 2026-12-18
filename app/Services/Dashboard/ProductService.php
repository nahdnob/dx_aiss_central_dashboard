<?php

namespace App\Services\Dashboard;

use App\Models\ProductIn;
use App\Models\ProductOut;
use App\Models\Shift;
use App\Models\WorkHour;
use App\Services\Production\SyncState;

use Carbon\Carbon;

use function Symfony\Component\Clock\now;

/**
 * Tabel WIP dashboard + penutupan WIP yang sudah selesai.
 */
class ProductService
{
    /**
     * Data tabel WIP. READ ONLY (tidak write ke product_ins) → tidak deadlock dengan sync.
     * WIP selesai ditutup oleh closeFinishedProducts() dari command sync.
     */
    public function get(){

        // 1. product_ins yang masih open
        $products = $this->openProducts();

        if (empty($products)) {
            return [];
        }

        // 2. Beri status tahap WIP
        [$statusApplied] = $this->applyStatus($products);

        if (empty($statusApplied)) {
            return [];
        }

        // 3. Gabung baris berurutan dengan part number & status sama
        return $this->groupProducts($statusApplied);
    }

    /**
     * Tutup WIP selesai (is_processed = 1) 1 line. Dipanggil command sync di dalam ProductWriteLock line tsb.
     */
    public function closeFinishedProducts(int $lineId): int
    {
        // 1. Skip jika sync in / out line ini belum caught up (kalibrasi): product out belum lengkap
        //    → WIP yang sebenarnya sudah out ikut tertutup, FIFO product out gagal
        if (!SyncState::isLineCaughtUp($lineId)) {
            return 0;
        }

        // 2. Terlewat FIFO (part number Final Assy sudah berganti)
        $closed = $this->closeSkippedProducts($lineId);

        // 3. Melewati semua tahap WIP line ini (kumulatif qty > 740)
        [, $overflow] = $this->applyStatus($this->openProducts($lineId));

        foreach (array_chunk($overflow, 500) as $partIds) {
            $closed += ProductIn::query()->where('line_id', $lineId)
                ->whereIn('part_id', $partIds)
                ->where('is_processed', 0)
                ->update(['is_processed' => 1]);
        }

        return $closed;
    }

    /**
     * product_ins open (belum out & belum processed), terbaru dulu. $lineId null = semua line.
     */
    private function openProducts(?int $lineId = null): array
    {
        return ProductIn::query()->select('part_id', 'part_number', 'time_in', 'quantity', 'created_at')
            ->when($lineId !== null, fn ($q) => $q->where('line_id', $lineId))
            ->whereNull('product_out_id')
            ->where('is_processed', 0)
            ->orderBy('time_in', 'desc')
            ->get()
            ->toArray();
    }

    /**
     * Final Assy jalan FIFO: jika part number Final Assy sudah berganti, product_ins yang masuk
     * SEBELUM batch part number tsb dianggap selesai (tidak ter-scan out) → is_processed = 1.
     *
     * Syarat (dicek closeFinishedProducts): sync in & out line tsb sudah caught up.
     */
    private function closeSkippedProducts(int $lineId): int
    {
        // 1. Part number Final Assy terakhir
        $finalPartNumber = ProductOut::query()->where('line_id', $lineId)
            ->latest('time_out')
            ->latest('id')
            ->value('part_number');

        if (!$finalPartNumber) {
            return 0;
        }

        // 2. time_in tertua product_ins open dengan part number tsb
        $oldestCurrent = ProductIn::query()->where('line_id', $lineId)
            ->whereNull('product_out_id')
            ->where('is_processed', 0)
            ->where('part_number', $finalPartNumber)
            ->min('time_in');

        if (!$oldestCurrent) {
            return 0;
        }

        // 3. Tutup semua yang masuk sebelumnya
        return ProductIn::query()->where('line_id', $lineId)
            ->whereNull('product_out_id')
            ->where('is_processed', 0)
            ->where('time_in', '<', $oldestCurrent)
            ->update(['is_processed' => 1]);
    }

    /**
     * Status tahap WIP dari kumulatif qty (terbaru → terlama).
     * Return: [baris + status, part_id yang lewat semua tahap (overflow)]
     */
    private function applyStatus(array $products): array {

        $results  = [];
        $overflow = [];
        $count    = 0;      // kumulatif qty (pcs)

        foreach ($products as $product)
        {
            $next = $count + (int) $product['quantity'];

            // 1. Tahap berdasarkan kumulatif qty
            $status = match (true) {

                $next <= 100 => 'SUB ASSY',
                $next <= 340 => 'PREHEAT',
                $next <= 580 => 'HARDENING',
                $next <= 740 => 'INSPECTION', // termasuk eks range "PENDING" (661–740)

                default      => null,
            };

            // 2. > 740 → overflow (kandidat ditutup)
            if (!$status) {
                $overflow[] = $product['part_id'];
                continue;
            }

            $results[] = [
                'part_number' => $product['part_number'],
                'quantity'    => $product['quantity'],
                'time_in'     => $product['time_in'],
                'status'      => $status,
            ];

            $count = $next;
        }

        return [$results, $overflow];
    }

    /**
     * Gabung baris berurutan dengan part number & status sama (qty dijumlah).
     */
    private function groupProducts(array $items): array
    {
        $result  = [];
        $current = null;
        $qty     = 0;

        foreach ($items as $item) {

            if ($current === null) {

                $current = $item;
                $qty     = $item['quantity'];
                continue;
            }

            // Beda part number / status → tutup grup, mulai grup baru
            if ($item['part_number'] !== $current['part_number'] || $item['status'] !== $current['status']) {

                $result[] = $this->makeRow($current, $qty);
                $current  = $item;
                $qty      = $item['quantity'];

            } else {
                $qty += $item['quantity'];
                // Urut time_in DESC → simpan jam scan PERTAMA grup ini
                $current['time_in'] = $item['time_in'];
            }
        }

        if ($current !== null) {
            $result[] = $this->makeRow($current, $qty);
        }

        return $result;
    }

    /** 1 baris tabel WIP + estimasi selesai */
    private function makeRow(array $item, int $qty): array {

        return [

            'part_number' => $item['part_number'],
            'quantity'    => $qty,
            'time_in'     => $item['time_in'],
            'status'      => $item['status'],
            'estimate'    => $this->estimateTime($item['time_in']),
        ];
    }

    /**
     * Estimasi selesai = time_in + 2 jam + durasi istirahat yang terlewati.
     */
    private function estimateTime(string $timeIn): string {

        // 1. Estimasi dasar +2 jam
        $shiftId = $this->getShiftId($timeIn);
        $start   = Carbon::parse($timeIn);
        $end     = $start->copy()->addHours(2);

        // 2. Tambah menit istirahat yang overlap dengan range tsb
        $workHours = WorkHour::query()->where('shift_id', $shiftId)
                             ->orderBy('hour_number')
                             ->get();

        $breakMinutes = 0;
        $baseDate     = $start->copy()->startOfDay();

        foreach ($workHours as $wh) {

            if (!$wh->break_start) {
                continue;
            }

            $breakStart = $baseDate->copy()->setTimeFromTimeString($wh->break_start);
            $breakEnd   = $baseDate->copy()->setTimeFromTimeString($wh->break_end);

            if ($breakEnd->lessThan($breakStart)) {
                $breakEnd->addDay();
            }

            if ($end > $breakStart && $start < $breakEnd) {
                $breakMinutes += $breakEnd->diffInMinutes($breakStart);
            }
        }

        return $end->addMinutes($breakMinutes)->format('Y-m-d H:i:s');
    }

    /** shift_id dari jam (shift lewat tengah malam tidak tercakup) */
    private function getShiftId(string $time): ?int {

        return Shift::query()->where(function ($query) use ($time) {

            $query->where('time_start', '<=', $time)->where('time_end', '>', $time);

        })->value('id');
    }

    
}