<?php

namespace App\Http\Controllers;

use App\Models\Line;
use App\Models\RiskAssessment;
use Illuminate\Http\Request;

/**
 * Dokumen Risk Assessment (RA) per line: level 1–4, security rank A / C / E.
 */
class RiskAssessmentController extends Controller
{
    /**
     * List RA + search (nama / ra_no).
     */
    public function index(Request $request)
    {
        // 1. Query RA line ini
        $search = $request->input('search');
        $query = RiskAssessment::query()->where('line_id', session('selected_line_id'))->with('line');

        // 2. Filter search
        if ($search) {
            $query->where(function ($q2) use ($search) {
                $q2->where('name', 'like', "%$search%")
                   ->orWhere('ra_no', 'like', "%$search%");
            });
        }

        // 3. Terbaru dulu, 6 per halaman
        $riskAssessments = $query->orderBy('created_at', 'desc')->paginate(6);
        $lines           = Line::query()->orderBy('name')->get();

        return view('documents.risk-assesment.index', compact('riskAssessments', 'lines'));
    }

    /**
     * Tambah RA (file wajib).
     */
    public function store(Request $request)
    {
        // 1. Validasi (file maks 10MB)
        $validated = $request->validate([
            'name'             => 'required|string|max:255',
            'ra_no'            => 'nullable|string|unique:risk_assessments,ra_no',
            'ra_level'         => 'nullable|integer|between:1,4',
            'ra_security_rank' => 'nullable|in:A,C,E',
            'ra_file'          => 'required|file|mimes:pdf,doc,docx,xls,xlsx,ppt,pptx|max:10240',
        ]);

        // 2. Set line & upload file
        $validated['line_id'] = session('selected_line_id');
        $validated['link']    = $request->file('ra_file')->store('risk_assessments', 'public');

        // 3. Simpan
        RiskAssessment::query()->create($validated);

        return redirect()->route('risk-assessments.index')->with('success', 'Risk Assessment document created successfully.');
    }

    /**
     * Update RA (file opsional).
     */
    public function update(Request $request, RiskAssessment $riskAssessment)
    {
        // 1. Validasi (ra_no unik kecuali dirinya)
        $validated = $request->validate([
            'name'             => 'required|string|max:255',
            'ra_no'            => 'nullable|string|unique:risk_assessments,ra_no,' . $riskAssessment->id,
            'ra_level'         => 'nullable|integer|between:1,4',
            'ra_security_rank' => 'nullable|in:A,C,E',
            'ra_file'          => 'nullable|file|mimes:pdf,doc,docx,xls,xlsx,ppt,pptx|max:10240',
        ]);

        // 2. Upload file baru (file lama tidak dihapus)
        if ($request->hasFile('ra_file')) {
            $validated['link'] = $request->file('ra_file')->store('risk_assessments', 'public');
        }

        // 3. Simpan
        $riskAssessment->update($validated);

        return redirect()->route('risk-assessments.index')->with('success', 'Risk Assessment document updated successfully.');
    }

    /**
     * Hapus RA.
     */
    public function destroy(RiskAssessment $riskAssessment)
    {
        $riskAssessment->delete();
        return redirect()->route('risk-assessments.index')->with('success', 'Risk Assessment document deleted successfully.');
    }
}
