<?php

namespace App\Models\Concerns;

use App\Services\Activity\ActivityLogger;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * Catat create / update / delete model ke activity log.
 * Hanya aksi user yang login (proses scheduler / seeder tidak dicatat).
 *
 * @mixin \Illuminate\Database\Eloquent\Model
 */
trait LogsActivity
{
    public static function bootLogsActivity(): void
    {
        // 1. Create → simpan nilai awal
        static::created(function ($model) {
            if (Auth::check()) {
                ActivityLogger::log('created', $model, $model->activityValues($model->getAttributes()));
            }
        });

        // 2. Update → simpan [lama, baru] per field yang berubah
        static::updated(function ($model) {
            if (!Auth::check()) {
                return;
            }

            $changes = [];
            foreach ($model->activityValues($model->getChanges()) as $field => $new) {
                $changes[$field] = [$model->activityValue($model->getOriginal($field)), $new];
            }

            // Password tidak dicatat nilainya, cukup tanda berubah
            if (array_key_exists('password', $model->getChanges())) {
                $changes['password'] = ['••••••', 'changed'];
            }

            if ($changes) {
                ActivityLogger::log('updated', $model, $changes);
            }
        });

        // 3. Delete → simpan nilai terakhir
        static::deleted(function ($model) {
            if (Auth::check()) {
                ActivityLogger::log('deleted', $model, $model->activityValues($model->getAttributes()));
            }
        });
    }

    /** Buang field hidden (password, timestamp, ...), format nilai */
    public function activityValues(array $attributes): array
    {
        $hidden = config('activity.hidden', []);
        $values = [];

        foreach ($attributes as $field => $value) {
            if (!in_array($field, $hidden, true)) {
                $values[$field] = $this->activityValue($value);
            }
        }

        return $values;
    }

    /** Nilai siap simpan: tanggal → string, teks panjang dipotong */
    public function activityValue(mixed $value): mixed
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        return is_string($value) ? Str::limit($value, 300) : $value;
    }
}
