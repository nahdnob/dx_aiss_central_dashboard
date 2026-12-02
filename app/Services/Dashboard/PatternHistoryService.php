<?php

namespace App\Services\Dashboard;

use App\Models\PatternHistory;

/**
 * Pattern history terakhir (pattern aktif) per line.
 */
class PatternHistoryService
{
    public function get(int $lineId): PatternHistory|null
    {
        return PatternHistory::query()->where('line_id', $lineId)->latest()->first();
    }
}