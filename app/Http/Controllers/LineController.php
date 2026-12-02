<?php

namespace App\Http\Controllers;

use App\Models\Line;
use Illuminate\Http\Request;

/**
 * Pilih line aktif (disimpan di session).
 */
class LineController extends Controller
{
    /**
     * Simpan line terpilih ke session (tamu maupun user login).
     */
    public function select(Request $request)
    {
        // 1. Validasi
        $request->validate([
            'line_id' => 'required|exists:lines,id',
        ]);

        // 2. Simpan id & nama line ke session
        $line = Line::query()->findOrFail($request->line_id);

        session([
            'selected_line_id'   => $line->id,
            'selected_line_name' => $line->name,
        ]);

        // 3. Kembali ke halaman asal, default Home
        return redirect()->back(fallback: route('dashboards.index'))
            ->with('success', "{$line->name} berhasil dipilih.");
    }
}
