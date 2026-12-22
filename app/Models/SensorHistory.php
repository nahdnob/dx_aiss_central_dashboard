<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SensorHistory extends Model
{
    use HasFactory;

    protected $fillable = [
        'sensor_summary_id',
        'pattern_id',
        'sensor_id',
        'line_id',
        'time',
        'duration',
        'status'
    ];

    /**
     * Scope: buang data except time (duration > except_time pattern, mis. line stop / istirahat).
     * except_time 0 / null → tanpa batas. Record dengan duration null (belum dihitung) tetap ikut.
     */
    public function scopeWithinExceptTime($query)
    {
        $table = $this->getTable();

        return $query->where(function ($q) use ($table) {
            $q->whereNull("{$table}.duration")
              ->orWhereRaw(
                  "{$table}.duration <= COALESCE(NULLIF((SELECT patterns.except_time FROM patterns WHERE patterns.id = {$table}.pattern_id), 0), {$table}.duration)"
              );
        });
    }

    public function pattern()
    {
        return $this->belongsTo(Pattern::class);
    }

    public function sensor()
    {
        return $this->belongsTo(Sensor::class);
    }

    public function line()
    {
        return $this->belongsTo(Line::class);
    }
}
