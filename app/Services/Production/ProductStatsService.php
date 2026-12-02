<?php

namespace App\Services\Production;

use App\Models\ProductIn;
use App\Models\ProductOut;

/**
 * Statistik produksi line: part number terakhir & WIP.
 */
class ProductStatsService
{
    public const WIP_CAPACITY   = 680;      // pcs
    public const WIP_MIN_NORMAL = 600;      // < ini → abnormal

    public function get(?int $lineId): array
    {
        // 1. Part number terakhir: sub assy (in) & final assy (out)
        $subAssyPartNumber = ProductIn::query()->where('line_id', $lineId)
            ->latest('time_in')
            ->latest('id')
            ->value('part_number');

        $finalAssyPartNumber = ProductOut::query()->where('line_id', $lineId)
            ->latest('time_out')
            ->latest('id')
            ->value('part_number');

        // 2. WIP (pcs) = sum quantity product_ins belum di-out (1 row ≈ 2 pcs)
        $wip = (int) ProductIn::query()->where('line_id', $lineId)
            ->whereNull('product_out_id')
            ->where('is_processed', 0)
            ->sum('quantity');

        return [
            'subAssyPartNumber'   => $subAssyPartNumber,
            'finalAssyPartNumber' => $finalAssyPartNumber,
            'wip'                 => $wip,
            'wipCapacity'         => self::WIP_CAPACITY,
            'wipAbnormal'         => $wip < self::WIP_MIN_NORMAL,
        ];
    }
}
