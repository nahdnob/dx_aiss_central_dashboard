<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use Illuminate\Http\Request;

/**
 * Activity log semua line (admin only): login / logout + create / update / delete data.
 */
class ActivityLogController extends Controller
{
    /**
     * List log + filter search / action / jenis data / tanggal.
     */
    public function index(Request $request)
    {
        // 1. Validasi filter
        $filters = $request->validate([
            'search'  => 'nullable|string|max:100',
            'action'  => 'nullable|string|in:' . implode(',', array_keys(config('activity.actions'))),
            'subject' => 'nullable|string|in:' . implode(',', array_keys(config('activity.subjects'))),
            'from'    => 'nullable|date',
            'to'      => 'nullable|date|after_or_equal:from',
        ]);

        // 2. Query + filter
        $logs = ActivityLog::query()
            ->with('line:id,name')
            ->when($filters['search'] ?? null, fn ($q, $s) => $q->where(fn ($q) => $q
                ->where('user_name', 'like', "%{$s}%")
                ->orWhere('user_npk', 'like', "%{$s}%")
                ->orWhere('subject_label', 'like', "%{$s}%")))
            ->when($filters['action'] ?? null, fn ($q, $a) => $q->where('action', $a))
            ->when($filters['subject'] ?? null, fn ($q, $t) => $q->where('subject_type', $t))
            ->when($filters['from'] ?? null, fn ($q, $d) => $q->whereDate('created_at', '>=', $d))
            ->when($filters['to'] ?? null, fn ($q, $d) => $q->whereDate('created_at', '<=', $d))

            // 3. Terbaru dulu, 20 per halaman
            ->latest('id')
            ->paginate(20)
            ->withQueryString();

        return view('activity-logs.index', [
            'logs'     => $logs,
            'actions'  => collect(config('activity.actions'))->map(fn ($a) => $a['label'])->all(),
            'subjects' => config('activity.subjects'),
        ]);
    }
}
