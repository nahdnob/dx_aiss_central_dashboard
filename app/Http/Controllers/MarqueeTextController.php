<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

use App\Models\MarqueeText;

/**
 * Teks berjalan (marquee) dashboard. Hanya 1 baris di tabel.
 */
class MarqueeTextController extends Controller{

	/**
	 * Update teks (AJAX), response JSON.
	 */
	public function update(Request $request){

		// 1. Validasi
		$request->validate([
			'text' => 'required|string|max:255',
		]);

		// 2. Ambil baris pertama, belum ada → buat baru
		$marquee = MarqueeText::query()->first();

		if (!$marquee) {
			$marquee = new MarqueeText();
		}

		// 3. Simpan
		$marquee->text = $request->text;
		$marquee->save();

		return response()->json(['success' => true, 'message' => 'Teks berhasil diperbarui!']);
	}
}
