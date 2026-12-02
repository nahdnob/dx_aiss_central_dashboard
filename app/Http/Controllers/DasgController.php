<?php

namespace App\Http\Controllers;

use App\Models\Dasg;
use App\Models\Line;
use Illuminate\Http\Request;

/**
 * Dokumen DASG per line.
 */
class DasgController extends Controller
{
    /**
     * List DASG + search (nama / detail standard).
     */
    public function index(Request $request)
    {
        // 1. Query DASG line ini
        $search = $request->input('search');
        $query  = Dasg::query()->select('id', 'name', 'detail_standard', 'revision', 'link', 'line_id')
                      ->where('line_id', session('selected_line_id'))
                      ->with(['line' => function ($q) {
                          $q->select('id', 'name');
                      }]);

        // 2. Filter search
        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%$search%")
                  ->orWhere('detail_standard', 'like', "%$search%");
            });
        }

        // 3. Terbaru dulu, 15 per halaman
        $dasgs = $query->orderBy('created_at', 'desc')->paginate(15);
        $lines = Line::query()->orderBy('name')->get();

        return view('documents.dasg.index', compact('dasgs', 'lines'));
    }

    /**
     * Tambah DASG (file wajib).
     */
    public function store(Request $request)
    {
        // 1. Validasi (sop_no / ra_no dilarang dikirim, file maks 10MB)
        $validated = $request->validate([
            'name'            => 'required|string|max:255',
            'detail_standard' => 'nullable|string',
            'sop_no'          => 'prohibited',
            'ra_no'           => 'prohibited',
            'dasg_file'       => 'required|file|mimes:pdf,doc,docx,xls,xlsx,ppt,pptx|max:10240',
        ]);

        // 2. Set line & upload file
        $validated['line_id'] = session('selected_line_id');
        $validated['link'] = $request->file('dasg_file')->store('dasgs', 'public');

        // 3. Simpan
        Dasg::query()->create($validated);

        return redirect()->route('dasgs.index')->with('success', 'DASg document created successfully.');
    }

    /**
     * Update DASG (file opsional).
     */
    public function update(Request $request, Dasg $dasg)
    {
        // 1. Validasi
        $validated = $request->validate([
            'name'            => 'required|string|max:255',
            'detail_standard' => 'nullable|string',
            'revision'        => 'required|integer|min:1',
            'line_id'         => 'nullable|integer|exists:lines,id',
            'dasg_file'       => 'nullable|file|mimes:pdf,doc,docx,xls,xlsx,ppt,pptx|max:10240',
        ]);

        // 2. Upload file baru (file lama tidak dihapus)
        if ($request->hasFile('dasg_file')) {
            $validated['link'] = $request->file('dasg_file')->store('dasgs', 'public');
        }

        // 3. Simpan
        $dasg->update($validated);

        return redirect()->route('dasgs.index')->with('success', 'DASg document updated successfully.');
    }

    /**
     * Hapus DASG.
     */
    public function destroy(Dasg $dasg)
    {
        $dasg->delete();
        return redirect()->route('dasgs.index')->with('success', 'DASg document deleted successfully.');
    }
}
