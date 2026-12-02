<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PatternHistory extends Model
{
    use \App\Models\Concerns\LogsActivity;   // activity log create / update / delete

    protected $fillable = ['pattern_id', 'line_id'];

    public function pattern()
    {
        return $this->belongsTo(Pattern::class);
    }

    public function line()
    {
        return $this->belongsTo(Line::class);
    }

    /** Label di activity log */
    public function activityLabel(): string
    {
        return 'Pattern: ' . ($this->pattern?->name ?? $this->pattern_id);
    }
}
