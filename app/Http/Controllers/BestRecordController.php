<?php

namespace App\Http\Controllers;

use App\Models\Ncd;

use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;

/**
 * CRUD NCD (claim) per line → sumber data Best Record.
 */
class BestRecordController extends Controller
{
    /**
     * List NCD + search (tanggal / claim / action).
     */
    public function index(Request $request){

        // 1. Query NCD line ini
        $q     = $request->input('search');
        $query = Ncd::query()->where('line_id', session('selected_line_id'));

        // 2. Filter search
        if ($q) {

            $query->where(function ($q2) use ($q) {

                $q2->where('date', 'like', "%{$q}%")
                   ->orWhere('claim', 'like', "%{$q}%")
                   ->orWhere('action', 'like', "%{$q}%");
            });
        }

        // 3. Terbaru dulu, 10 per halaman
        $ncds = $query->orderBy('date', 'desc')->paginate(10);

        return view('best-records.index', compact('ncds'));
    }

    /**
     * Tambah NCD.
     */
    public function store(Request $request):RedirectResponse{

		// 1. Validasi
		$request->validate([
			'date'   => 'required|date',
			'claim'  => 'required|string',
			'action' => 'required|string',
		],[
            'date.required'   => 'Tanggal is required!',
            'claim.required'  => 'Claim is required!',
            'action.required' => 'Action is required!',
        ]);

		// 2. Simpan
		Ncd::query()->create([
			'date'          => $request->input('date'),
			'claim'         => $request->input('claim'),
			'action'        => $request->input('action'),
			'line_id'       => session('selected_line_id'),
		]);

		// 3. Redirect
		return redirect()->route('best-records.index')->with(['success' => 'Data Berhasil Disimpan!']);
	}

    /**
     * Update NCD.
     */
    public function update(Request $request, $id):RedirectResponse{

        // 1. Validasi
        $request->validate([
            'date'   => 'required|date',
            'claim'  => 'required|string',
            'action' => 'required|string',
        ],[
            'date.required'   => 'Tanggal is required!',
            'claim.required'  => 'Claim is required!',
            'action.required' => 'Action is required!',
        ]);

        // 2. Simpan (hanya NCD line terpilih, line_id tidak ikut diubah)
        $ncd = $this->findForLine($id);
        $ncd->update($request->only('date', 'claim', 'action'));

        return redirect()->route('best-records.index')->with(['success' => 'Data Berhasil Diperbarui!']);
    }

    /**
     * Hapus NCD.
     */
    public function destroy($id):RedirectResponse{

        $ncd = $this->findForLine($id);
        $ncd->delete();

        return redirect()->route('best-records.index')->with(['success' => 'Data Berhasil Dihapus!']);
    }

    /**
     * NCD milik line terpilih; line lain → 404.
     */
    private function findForLine($id): Ncd
    {
        return Ncd::query()->where('line_id', session('selected_line_id'))->findOrFail($id);
    }
}
