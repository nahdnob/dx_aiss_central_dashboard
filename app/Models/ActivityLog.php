<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 1 baris activity log (lihat App\Services\Activity\ActivityLogger).
 */
class ActivityLog extends Model
{
    public const UPDATED_AT = null;     // log tidak pernah diubah

    protected $fillable = [
        'user_id', 'user_name', 'user_npk', 'action',
        'subject_type', 'subject_id', 'subject_label',
        'line_id', 'changes', 'ip_address', 'user_agent',
    ];

    protected function casts(): array
    {
        return [
            'changes'    => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function line()
    {
        return $this->belongsTo(Line::class);
    }

    /** Nama data untuk tampilan, mis. App\Models\RiskAssessment → "Risk Assessment" */
    public function subjectName(): ?string
    {
        if (!$this->subject_type) {
            return null;
        }

        return config('activity.subjects')[$this->subject_type]
            ?? \Illuminate\Support\Str::headline(class_basename($this->subject_type));
    }
}
