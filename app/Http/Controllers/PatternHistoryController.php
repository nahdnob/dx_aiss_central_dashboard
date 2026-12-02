<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\PatternHistory;

/**
 * Ganti pattern aktif line (insert pattern_histories).
 */
class PatternHistoryController extends Controller
{
    public function store(Request $request){

        // 1. Validasi
        $request->validate([
            'pattern' => 'required|exists:patterns,id',
            'line_id' => 'required|exists:lines,id',
        ]);

        // 2. Pattern aktif saat ini
        $latestPattern = PatternHistory::query()->where('line_id', $request->line_id)->latest()->first();

        // 3. Insert hanya jika pattern berubah
        if(!$latestPattern || $latestPattern->pattern_id != $request->pattern){
            PatternHistory::query()->create([
                'pattern_id' => $request->pattern,
                'line_id'    => $request->line_id,
            ]);

            return redirect()->back()
            ->with('success', 'Pattern has been successfully changed');
        }

        return redirect()->back();
    }
}
