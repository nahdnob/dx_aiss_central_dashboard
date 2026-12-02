<?php

namespace App\Http\Controllers;

use App\Models\Dasg;
use App\Models\Line;
use App\Models\RiskAssessment;
use App\Models\Sop;
use App\Services\Activity\ActivityLogger;

use Illuminate\Support\Facades\Storage;
use Illuminate\Http\Request;

/**
 * Dokumen SOP per line + relasi Risk Assessment (1 RA → 1 SOP) & DASG (many-to-many).
 */
class SopController extends Controller
{
    /**
     * List SOP + search, data dropdown RA / DASG / line.
     */
    public function index(Request $request)
    {
        // 1. Query SOP line ini
        $search = $request->input('search');
        $lineId = session('selected_line_id');
        $query  = Sop::query()->where('line_id', $lineId)->with(['riskAssessment', 'dasgs', 'line']);

        // 2. Filter search (nama / sop_no)
        if ($search) {
            $query->where(function ($q2) use ($search) {
                $q2->where('name', 'like', "%$search%")
                   ->orWhere('sop_no', 'like', "%$search%");
            });
        }

        // 3. SOP (6 per halaman) + data dropdown
        $sops            = $query->orderBy('created_at', 'desc')->paginate(6);
        $riskAssessments = RiskAssessment::query()->where('line_id', $lineId)->orderBy('created_at', 'desc')->get();
        $dasgs           = Dasg::query()->where('line_id', $lineId)->orderBy('created_at', 'desc')->get();
        $lines           = Line::query()->orderBy('name')->get();

        // 4. Render view
        return view('documents.sop.index', compact('sops', 'riskAssessments', 'dasgs', 'lines'));
    }

    /**
     * Tambah SOP.
     */
    public function store(Request $request)
    {
        // 1. Validasi (file maks 10MB)
        $validated = $request->validate([
            'name'     => 'required|string|max:255',
            'sop_no'   => 'nullable|string|unique:sops,sop_no',
            'link'     => 'nullable|string|max:255',
            'sop_file' => 'nullable|file|mimes:pdf,doc,docx,xls,xlsx,ppt,pptx|max:10240',
            'ra_id'    => 'nullable|exists:risk_assessments,id',
        ]);

        $validated['line_id'] = session('selected_line_id');

        // 2. Upload file → link = path file
        if ($request->hasFile('sop_file')) {
            $validated['link'] = $request->file('sop_file')->store('sops', 'public');
        }

        // 3. Simpan SOP
        $sop = Sop::query()->create(collect($validated)->except('ra_id')->toArray());

        // 4. Hubungkan RA terpilih ke SOP ini
        if ($request->filled('ra_id')) {
            RiskAssessment::query()->where('id', $request->ra_id)->update(['sop_id' => $sop->id]);
        }

        return redirect()->route('sops.index')->with('success', 'SOP document created successfully.');
    }

    /**
     * Update SOP + relasi RA & DASG.
     */
    public function update(Request $request, Sop $sop){

        // 1. Validasi
        $validated = $request->validate([
            'name'     => 'required|string|max:255',
            'sop_no'   => 'nullable|string|unique:sops,sop_no,' . $sop->id,
            'link'     => 'nullable|string|max:255',
            'revision' => 'required|integer|min:1',
            'sop_file' => 'nullable|file|mimes:pdf,doc,docx,xls,xlsx,ppt,pptx|max:10240',
            'ra_id'    => 'nullable|integer|exists:risk_assessments,id',
        ]);

        // 2. Ganti file: hapus file lama, upload baru
        if ($request->hasFile('sop_file')) {
            if ($sop->link) {
                Storage::disk('public')->delete($sop->link);
            }
            $validated['link'] = $request->file('sop_file')->store('sops', 'public');
        }

        // 3. Update SOP
        $sop->update(collect($validated)->except('ra_id')->toArray());

        // 4. Lepas RA lama (jika ganti RA)
        RiskAssessment::query()->where('sop_id', $sop->id)
            ->where('id', '!=', $request->ra_id)
            ->update(['sop_id' => null]);

        // 5. Pasang RA baru
        if ($request->filled('ra_id')) {
            RiskAssessment::query()->where('id', $request->ra_id)->update(['sop_id' => $sop->id]);
        }

        // 6. Sync DASG (+ activity log jika berubah)
        $dasgIds = $request->input('dasg_ids', []);
        $before  = $sop->dasgs()->orderBy('name')->pluck('name')->implode(', ');
        $sop->dasgs()->sync($dasgIds);
        $after   = $sop->dasgs()->orderBy('name')->pluck('name')->implode(', ');

        if ($after !== $before) {
            ActivityLogger::log('updated', $sop, ['dasgs' => [$before ?: null, $after ?: null]]);
        }

        return redirect()->route('sops.index')->with('success', 'SOP document updated successfully.');
    }

    /**
     * Hapus SOP.
     */
    public function destroy(Sop $sop)
    {
        $sop->delete();

        return redirect()->route('sops.index')->with('success', 'SOP document deleted successfully.');
    }
}
