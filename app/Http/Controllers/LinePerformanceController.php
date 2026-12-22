<?php

namespace App\Http\Controllers;

use App\Models\LinePerformance;

use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;

/**
 * CRUD line performance (target vs actual OEE per bulan) line terpilih.
 */
class LinePerformanceController extends Controller
{
	/**
	 * List per line, urut tahun & bulan terbaru, 10 per halaman.
	 */
	public static function index() {

		$linePerformances = LinePerformance::query()->select('id', 'line_id', 'month', 'year', 'target', 'actual')
										   ->where('line_id', session('selected_line_id'))
										   ->orderBy('year', 'desc')
										   ->orderByRaw("FIELD(month,'January','February','March','April','May','June', 'July','August','September','October','November','December') DESC")
										   ->paginate(10);

		return view('line-performances.index', compact('linePerformances'));
	}

	/**
	 * Tambah data.
	 */
	public function store(Request $request):RedirectResponse {

		// 1. Validasi (angka, maks 2 desimal)
		$request->validate([
			'line-performance-month'  => 'required|string',
			'line-performance-year'   => 'required|string',
			'line-performance-target' => 'required|regex:/^\d+(\.\d{1,2})?$/',
			'line-performance-actual' => 'required|regex:/^\d+(\.\d{1,2})?$/',
		]);

		// 2. Normalisasi desimal koma → titik
		$targetValue = str_replace(',', '.', $request->input('line-performance-target'));
		$actualValue = str_replace(',', '.', $request->input('line-performance-actual'));

		// 3. Simpan
		LinePerformance::query()->create([
			'month'         => $request->input('line-performance-month'),
			'year'          => $request->input('line-performance-year'),
			'target'        => $targetValue,
			'actual'        => $actualValue,
			'line_id'       => session('selected_line_id'),
		]);

		// 4. Redirect
		return redirect()->route('line-performance.index')->with(['success' => 'Data Berhasil Disimpan!']);
	}

	/**
	 * Data untuk modal edit (JSON).
	 */
	public function edit(string $id) {

		$linep = $this->findForLine($id);

		return response()->json($linep);
	}

	/**
	 * Update data.
	 */
	public function update(Request $request, $id):RedirectResponse {

		// 1. Validasi (angka, maks 2 desimal)
		$request->validate([
			'month'  => 'required|string',
			'year'   => 'required|string',
			'target' => 'required|regex:/^\d+(\.\d{1,2})?$/',
			'actual' => 'required|regex:/^\d+(\.\d{1,2})?$/',
		]);

		// 2. Data lama (hanya line terpilih)
		$linep = $this->findForLine($id);

		// 3. Normalisasi desimal koma → titik, lalu update
		$targetValue = str_replace(',', '.', $request->input('target'));
		$actualValue = str_replace(',', '.', $request->input('actual'));

		$linep->update([
			'month'  => $request->input('month'),
			'year'   => $request->input('year'),
			'target' => $targetValue,
			'actual' => $actualValue,
		]);

		// 4. Redirect
		return redirect()->route('line-performance.index')->with(['success' => 'Data Berhasil Diupdate!']);
	}

	/**
	 * Hapus data.
	 */
	public function destroy($id){

		$linePerformance = $this->findForLine($id);

    	$linePerformance->delete();

    return redirect()->route('line-performance.index')->with(['success' => 'Data Berhasil Dihapus!']);
	}

	/**
	 * Data milik line terpilih; line lain → 404.
	 */
	private function findForLine($id): LinePerformance
	{
		return LinePerformance::query()->select('id', 'line_id', 'month', 'year', 'target', 'actual')
										   ->where('line_id', session('selected_line_id'))
										   ->findOrFail($id);
	}
}
