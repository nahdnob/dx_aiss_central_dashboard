<?php

namespace App\Services\Dashboard;

use App\Models\Pattern;
use Illuminate\Database\Eloquent\Collection;

/**
 * Daftar pattern per line.
 */
class PatternService
{
    public function get(int $lineId): Collection
    {
        return Pattern::query()->where('line_id', $lineId)->get();
    }
}