<?php

namespace App\Services\Dashboard;

use App\Models\MarqueeText;

/**
 * Teks berjalan (marquee) dashboard per line.
 */
class MarqueeTextService
{
    /** Marquee line ini, null jika line belum dipilih / belum diisi */
    public function get(?int $lineId): MarqueeText|null
    {
        return $lineId ? MarqueeText::query()->where('line_id', $lineId)->first() : null;
    }
}
