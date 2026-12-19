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
     * Pattern aktif = pattern_histories terbaru di line ini.
     * Return: ['id' => pattern_id, 'data' => Pattern + sensors]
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
     * Semua pattern di line ini (ASC by name).
     */
    public function getAllPatterns()
    {
        return Pattern::query()->where('line_id', session('selected_line_id'))->orderBy('name')->get();
    }
}
