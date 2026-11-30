<?php

namespace App\Http\Controllers;

use App\Models\Line;
use Illuminate\Http\Request;

class LineController extends Controller
{
    /**
     * Simpan pilihan line ke session (bisa oleh tamu maupun user login).
     */
    public function select(Request $request)
    {
        $request->validate([
            'line_id' => 'required|exists:lines,id',
        ]);

        $line = Line::findOrFail($request->line_id);

        session([
            'selected_line_id'   => $line->id,
            'selected_line_name' => $line->name,
        ]);

        // Kembali ke halaman asal; default ke Home
        return redirect()->back(fallback: route('dashboards.index'))
            ->with('success', "{$line->name} berhasil dipilih.");
    }
}
