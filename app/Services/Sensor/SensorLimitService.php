<?php

namespace App\Services\Sensor;

use App\Models\Pattern;

/**
 * Batas CT pattern: UCL = max_time, LCL = min_time.
 */
class SensorLimitService
{
    public function get(int $patternId): array
    {
        $pattern = Pattern::query()->findOrFail($patternId);

        return [
            'ucl' => $pattern->max_time,
            'lcl' => $pattern->min_time,
        ];
    }
}
