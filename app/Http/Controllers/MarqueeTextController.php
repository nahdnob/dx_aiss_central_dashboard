<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\MarqueeText;
use Illuminate\Http\Request;

/**
 * Teks berjalan (marquee) di Home, 1 teks per line (admin & leader).
 */
class MarqueeTextController extends Controller
{
    /**
     * Halaman control marquee line terpilih.
     */
    public function index()
    {
        $lineId = session('selected_line_id');

        // 1. Teks saat ini
        $marquee = MarqueeText::query()->where('line_id', $lineId)->first();

        // 2. 10 perubahan terakhir line ini (dari activity log)
        $history = ActivityLog::query()
            ->where('subject_type', MarqueeText::class)
            ->where('line_id', $lineId)
            ->latest('id')
            ->limit(10)
            ->get();

        return view('marquee-texts.index', compact('marquee', 'history'));
    }

    /**
     * Simpan teks (buat baru jika line belum punya). Teks kosong → marquee dihapus / disembunyikan.
     */
    public function update(Request $request)
    {
        // 1. Validasi
        $validated = $request->validate([
            'text' => 'nullable|string|max:255',
        ], [
            'text.max' => 'Teks maksimal 255 karakter.',
        ]);

        $lineId = session('selected_line_id');
        $text   = trim((string) ($validated['text'] ?? ''));

        // 2. Kosong → hapus lewat model (event delete tercatat di activity log)
        if ($text === '') {
            /** @var MarqueeText|null $marquee */
            $marquee = MarqueeText::query()->where('line_id', $lineId)->first();
            $marquee?->delete();

            return redirect()->route('marquee-texts.index')->with('success', 'Marquee text dihapus.');
        }

        // 3. Simpan / update teks line ini
        MarqueeText::query()->updateOrCreate(['line_id' => $lineId], ['text' => $text]);

        return redirect()->route('marquee-texts.index')->with('success', 'Marquee text berhasil disimpan.');
    }
}
