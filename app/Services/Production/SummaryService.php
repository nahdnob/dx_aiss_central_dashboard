<?php

namespace App\Services\Production;

use App\Models\ProductIn;
use App\Models\ProductOut;
use App\Models\ProductSummary;

/**
 * product_summaries: 1 baris per run part number (range id product_ins first_id..last_id).
 */
class SummaryService
{
    /**
     * Update / buat summary untuk 1 product_in.
     */
    public function updateSummary(ProductIn $in): void {

        // 1. Summary terakhir di line ini
        $latest = ProductSummary::query()->where('line_id', $in->line_id)
            ->orderByDesc('id')
            ->first();

        // 2. product_in lama (run sebelumnya, mis. baru di-FIFO) → hitung ulang qty summary-nya saja
        if ($latest && $in->id < $latest->first_id) {
            $summary = ProductSummary::query()->where('line_id', $in->line_id)
                ->where('first_id', '<=', $in->id)
                ->where('last_id', '>=', $in->id)
                ->first();

            if ($summary) {
                $this->recalculateQty($summary);
            }
            return;
        }

        // 3. Part number sama → perpanjang range; beda / belum ada → summary baru
        if ($latest && $latest->part_number === $in->part_number) {
            $latest->last_id = max($latest->last_id, $in->id);
            $summary = $latest;
        } else {
            $summary = new ProductSummary([
                'line_id'     => $in->line_id,
                'part_number' => $in->part_number,
                'first_id'    => $in->id,
                'last_id'     => $in->id,
            ]);
        }

        // 4. Hitung ulang qty & simpan
        $this->recalculateQty($summary);
    }

    /**
     * qty_in = total quantity, qty_out = quantity yang sudah is_processed (dalam range id).
     */
    private function recalculateQty(ProductSummary $summary): void
    {
        $sum = ProductIn::query()->where('line_id', $summary->line_id)
            ->whereBetween('id', [$summary->first_id, $summary->last_id])
            ->selectRaw('
                SUM(quantity) as qty_in,
                SUM(CASE WHEN is_processed = 1 THEN quantity ELSE 0 END) as qty_out
            ')
            ->first();

        $summary->qty_in  = $sum->qty_in ?? 0;
        $summary->qty_out = $sum->qty_out ?? 0;
        $summary->save();
    }
}