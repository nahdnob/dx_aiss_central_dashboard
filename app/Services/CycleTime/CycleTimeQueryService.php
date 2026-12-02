<?php

namespace App\Services\CycleTime;

use App\Models\Pattern;
use App\Models\PatternHistory;

/**
 * Query pattern untuk line terpilih (session selected_line_id).
 */
class CycleTimeQueryService
{
    /**
     * Pattern aktif = pattern_histories terakhir di line ini. Return: [id, data]
     */
    public function getActivePattern()
    {
        $lineId    = session('selected_line_id');
        $patternId = PatternHistory::query()->where('line_id', $lineId)
            ->latest()
            ->value('pattern_id');

        return [
            'id'   => $patternId,
            'data' => $patternId
                ? Pattern::with('sensors')->find($patternId)
                : null
        ];
    }

    /**
     * Semua pattern di line ini, urut nama.
     */
    public function getAllPatterns()
    {
        return Pattern::query()->where('line_id', session('selected_line_id'))->orderBy('name')->get();
    }
}
