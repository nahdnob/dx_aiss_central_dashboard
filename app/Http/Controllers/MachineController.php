<?php

namespace App\Http\Controllers;

use App\Models\Machine;
use App\Models\Sop;
use App\Services\Activity\ActivityLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Master mesin per line + relasi SOP (machine_sop).
 * Route memakai asset_no sebagai {id}.
 */
class MachineController extends Controller
{
    /**
     * List mesin line terpilih + search.
     */
    public function index(Request $request)
    {
        // 1. Keyword search
        $search = $request->input('search');

        // 2. Query dasar: mesin line ini + jumlah SOP
        $query = Machine::query()->select('id', 'asset_no', 'asset_name', 'acquisition_date', 'line_id')
            ->withCount('sops as sops_count')
            ->where('line_id', session('selected_line_id'));

        // 3. Filter search (asset_no / asset_name), di-group agar tidak bentrok dengan filter line
        if ($search) {

            $query->where(function ($q) use ($search) {

                $q->where('asset_no', 'like', "%{$search}%")->orWhere('asset_name', 'like', "%{$search}%");
            });
        }

        // 4. Terbaru dulu, 10 per halaman, query string tetap saat pindah halaman
        $machines = $query->orderBy('created_at', 'desc')->paginate(10)->withQueryString();

        // 5. Render view
        return view('machines.index', compact('machines'));
    }

    /**
     * Tambah mesin.
     */
    public function store(Request $request)
    {
        // 1. Validasi
        $validated = $request->validate([
            'asset_no'         => 'required|string|unique:machines,asset_no|max:100',
            'asset_name'       => 'required|string|max:255',
            'acquisition_date' => 'nullable|date',
            'image_path'       => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
        ],[
            'asset_no.unique'  => 'The asset number must be unique.',
            'image_path.mimes' => 'The image must be an image (JPG, JPEG, PNG, or WebP).',
            'image_path.max'   => 'The image size must not exceed 2MB.',
        ]);

        // 2. Upload gambar (nama random 40 char → cegah overwrite) ke storage/app/public/machines/images
        if ($request->hasFile('image_path')) {

            $file = $request->file('image_path');

            $filename = Str::random(40) . '.' . $file->getClientOriginalExtension();

            $file->storeAs('machines/images', $filename, 'public');

            $validated['image_path'] = $filename;
        }

        // 3. Set line dari session
        $validated['line_id'] = session('selected_line_id');

        // 4. Simpan
        Machine::query()->create($validated);

        // 5. Redirect
        return redirect()->route('machines.index')->with('success', 'Machine added successfully.');
    }

    /**
     * Detail mesin + SOP + DASG.
     */
    public function show($id)
    {
        // 1. Mesin by asset_no + SOP (risk assessment & DASG)
        $machine = Machine::query()->where('asset_no', $id)
            ->with(['sops.riskAssessment','sops.dasgs',])
            ->firstOrFail();

        $sops = $machine->sops;

        // 2. Gabung DASG semua SOP: unik, urut nama, reset key
        $allDasgs = $sops->flatMap(fn($sop) => $sop->dasgs)
            ->unique('id')
            ->sortBy('name')
            ->values();

        // 3. Render view
        return view('machines.partial', compact(
            'machine',
            'sops',
            'allDasgs'
        ));
    }

    /**
     * Halaman edit mesin (info + SOP terhubung).
     */
    public function edit($id)
    {
        // 1. Mesin by asset_no + SOP terhubung
        $machine = Machine::query()->where('asset_no', $id)->with('sops')->firstOrFail();

        // 2. SOP yang belum terhubung (untuk dropdown attach)
        $linkedSopIds = $machine->sops->pluck('id')->toArray();

        $availableSops = Sop::query()->whereNotIn('id', $linkedSopIds)->orderBy('name')->get();

        // 3. Render view
        return view('machines.edit', compact(
            'machine',
            'availableSops'
        ));
    }

    /**
     * Update info mesin.
     */
    public function update(Request $request, $id)
    {
        // 1. Mesin by asset_no
        $machine = Machine::query()->where('asset_no', $id)->firstOrFail();

        // 2. Validasi
        $validated = $request->validate([
            'asset_name'       => 'required|string|max:255',
            'acquisition_date' => 'nullable|date',
            'manufacturer'     => 'nullable|string|max:255',
            'image_path'       => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
            'model'            => 'nullable|string|max:255',
            'status'           => 'nullable|string|max:255',
        ]);

        // 3. Ganti gambar: hapus file lama, upload baru (nama random 40 char)
        if ($request->hasFile('image_path')) {

            if (
                $machine->image_path &&
                Storage::disk('public')->exists('machines/images/' . $machine->image_path)
            ) {
                Storage::disk('public')->delete('machines/images/' . $machine->image_path);
            }

            $file = $request->file('image_path');

            $filename = Str::random(40) . '.' . $file->getClientOriginalExtension();

            $file->storeAs('machines/images', $filename, 'public');

            $validated['image_path'] = $filename;
        }

        // 4. Paksa line_id = line session (cegah pindah line lewat request)
        $validated['line_id'] = session('selected_line_id');

        // 5. Simpan
        $machine->update($validated);

        // 6. Redirect
        return redirect()->route('machines.edit', $id)->with('success', 'Machine information updated successfully.');
    }

    /**
     * Hubungkan SOP ke mesin (machine_sop).
     */
    public function attachSop(Request $request, $id)
    {

        // 1. Mesin by asset_no
        $machine = Machine::query()->where('asset_no', $id)->firstOrFail();

        // 2. Validasi sop_id
        $request->validate(['sop_id' => 'required|integer|exists:sops,id',]);

        $sopId = $request->input('sop_id');

        // 3. Attach jika belum terhubung (cegah pivot dobel) + activity log
        if (!$machine->sops()->where('sop_id', $sopId)->exists()) {

            $machine->sops()->attach($sopId);
            ActivityLogger::log('updated', $machine, ['sop' => [null, Sop::query()->whereKey($sopId)->value('name')]]);
        }

        // 4. Redirect
        return redirect()->route('machines.edit', $id)->with('success', 'SOP linked to machine successfully.');
    }

    /**
     * Lepas SOP dari mesin.
     */
    public function detachSop($id, $sopId)
    {
        // 1. Mesin by asset_no
        $machine = Machine::query()->where('asset_no', $id)->firstOrFail();

        // 2. Hapus baris pivot machine_sop + activity log
        if ($machine->sops()->detach($sopId)) {
            ActivityLogger::log('updated', $machine, ['sop' => [Sop::query()->whereKey($sopId)->value('name'), null]]);
        }

        // 3. Redirect
        return redirect()->route('machines.edit', $id)->with('success', 'SOP unlinked from machine.');
    }

    /**
     * Hapus mesin.
     */
    public function destroy($id)
    {
        // 1. Mesin by asset_no
        $machine = Machine::query()->where('asset_no', $id)->firstOrFail();

        // 2. Hapus file gambar (disimpan di machines/images/)
        if (
            $machine->image_path &&
            Storage::disk('public')->exists('machines/images/' . $machine->image_path)
        ) {
            Storage::disk('public')->delete('machines/images/' . $machine->image_path);
        }

        // 3. Hapus record
        $machine->delete();

        // 4. Redirect
        return redirect()->route('machines.index')->with('success', 'Machine deleted successfully.');
    }
}
