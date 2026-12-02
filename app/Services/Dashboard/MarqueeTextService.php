<?php

namespace App\Services\Dashboard;

use App\Models\MarqueeText;

/**
 * Teks berjalan (marquee) dashboard: ambil baris pertama.
 */
class MarqueeTextService
{
    public function get(): MarqueeText|null
    {
        return MarqueeText::query()->first();
    }
}