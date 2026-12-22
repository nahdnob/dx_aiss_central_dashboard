<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use App\Models\Pattern;
use App\Models\Sensor;
use App\Services\Activity\ActivityLogger;
use App\Services\CycleTime\LimitSuggestionService;

/**
 * Setting pattern (mode) cycle time per line + mapping sensor (pattern_sensor: pos, cycle).
 */
class PatternController extends Controller
{
    /**
     * List pattern line terpilih + search.
     */
    public function index()
    {
        // 1. Pattern + sensor, sensor line ini
        $patterns = Pattern::query()->where('line_id', session('selected_line_id'))
            ->when(request('search'), fn ($q, $search) => $q->where('name', 'like', "%{$search}%"))
            ->with('sensors:id,name')
            ->orderBy('name')
            ->get();
        $sensors  = Sensor::query()->where('line_id', session('selected_line_id'))->get();

        // 2. Render view
        return view('cycletimes.setting.index', [
            'patterns' => $patterns,
            'sensors'  => $sensors
        ]);
    } 

    /**
     * Upload gambar sensor map → public/img/sensor-mapping.png (overwrite).
     */
    public function uploadMap(Request $request)
    {
        // 1. Validasi (gambar, maks 5MB)
        $request->validate([
            'map_image' => 'required|image|mimes:jpeg,png,jpg,webp|max:5120',
        ], [
            'map_image.required' => 'File gambar tidak ditemukan.',
            'map_image.image'    => 'File harus berupa gambar.',
            'map_image.mimes'    => 'Format gambar harus berupa jpeg, png, jpg, atau webp.',
            'map_image.max'      => 'Ukuran gambar maksimal 5MB.',
        ]);

        // 2. Simpan file
        if ($request->hasFile('map_image')) {

            $file           = $request->file('map_image');
            $destinationPath = public_path('img');
            $fileName        = 'sensor-mapping.png';
            
            $file->move($destinationPath, $fileName);
            
            return back()->with('success', 'Sensor Map berhasil diperbarui.');
        }

        return back()->withErrors(['map_image' => 'Terjadi kesalahan saat mengunggah gambar.']);
    }

    /** Kosong, belum dipakai (form create ada di halaman index) */
    public function create()
    {
        //
    }

    /**
     * Tambah pattern + mapping sensor.
     */
    public function store(Request $request)
    {
        // dd($request);
        // 1. Validasi (LCL < CT < UCL, except_time >= UCL)
        $request->validate([
            'name'       => ['required', 'regex:/^[a-zA-Z0-9\s\-]+$/', $this->uniqueNameRule()],
            'cycle_time' => 'required|numeric|min:0|max:3600',
            'max_time'   => 'required|numeric|min:0|max:3600|gt:cycle_time',
            'min_time'   => 'required|numeric|min:0|max:3600|lt:cycle_time',
            'except_time' => 'required|numeric|min:0|max:3600|gte:max_time',
            'sensors' => 'sometimes|array',
            'sensors.*' => 'array',
            'sensors.*.pos' => 'nullable|integer|min:1',
            'sensors.*.cycle' => 'nullable|integer|min:1',
        ], [
            'name.required'       => 'Nama mode wajib diisi.',
            'name.regex'          => 'Nama hanya boleh berisi huruf, angka, spasi, dan tanda minus (-).',
            'name.unique'         => 'Nama mode sudah digunakan.',
            'cycle_time.required' => 'Limit durasi wajib diisi.',
            'cycle_time.numeric'  => 'Limit durasi harus berupa angka.',
            'cycle_time.min'      => 'Limit durasi minimal 0 detik.',
            'cycle_time.max'      => 'Limit durasi maksimal 3600 detik.',
            'max_time.required'   => 'Durasi maksimum wajib diisi.',
            'max_time.numeric'    => 'Durasi maksimum harus berupa angka.',
            'max_time.min'        => 'Durasi maksimum minimal 0 detik.',
            'max_time.max'        => 'Durasi maksimum maksimal 3600 detik.',
            'max_time.gt'         => 'Durasi maksimum harus lebih besar dari limit durasi.',
            'min_time.required'   => 'Durasi minimum wajib diisi.',
            'min_time.numeric'    => 'Durasi minimum harus berupa angka.',
            'min_time.min'        => 'Durasi minimum minimal 0 detik.',
            'min_time.max'        => 'Durasi minimum maksimal 3600 detik.',
            'min_time.lt'         => 'Durasi minimum harus lebih kecil dari limit durasi.',
            'except_time.required' => 'Except time wajib diisi.',
            'except_time.numeric'  => 'Except time harus berupa angka.',
            'except_time.min'      => 'Except time minimal 0 detik.',
            'except_time.max'      => 'Except time maksimal 3600 detik.',
            'except_time.gte'      => 'Except time tidak boleh lebih kecil dari durasi maksimum.',
        ]);

        // 2. Simpan pattern
        $pattern = Pattern::query()->create([
            'name'       => $request->name,
            'cycle_time' => $request->cycle_time,
            'max_time'   => $request->max_time,
            'min_time'   => $request->min_time,
            'except_time' => $request->except_time,
            'line_id'    => session('selected_line_id'),
        ]);

        // 3. Sync pivot pattern_sensor (hanya sensor yang diisi pos; cycle default 1)
        $sensorsInput = $request->input('sensors', []);
        $syncData = [];
        foreach ($sensorsInput as $sensorId => $sensorConfig) {
            if (!empty($sensorConfig['pos'])) {
                $syncData[$sensorId] = [
                    'pos' => $sensorConfig['pos'],
                    'cycle' => $sensorConfig['cycle'] ?? 1,
                ];
            }
        }
        $pattern->sensors()->sync($syncData);
        $this->logSensorMapping($pattern, '');

        // 4. Redirect
        return redirect()->route('cycletimes.setting.index')->with('success', 'Mode berhasil ditambahkan.');
    }

    /** Kosong, belum dipakai */
    public function show(string $id)
    {
        //
    }

    /**
     * Data pattern untuk modal edit (AJAX only, selain itu 404).
     */
    public function edit(string $id)
    {
        $pattern = Pattern::with('sensors:id')
                          ->select('id', 'name', 'cycle_time', 'max_time', 'min_time', 'except_time')
                          ->findOrFail($id);

        if (request()->ajax()) {
            return response()->json($pattern);
        }

        return abort(404);
    }

    /**
     * Saran LCL/UCL dari data historis (I-MR). Hanya membaca; tidak menyimpan apa pun.
     */
    public function suggestLimits(Request $request, string $id, LimitSuggestionService $service)
    {
        $pattern = Pattern::query()->with('sensors')
            ->where('line_id', session('selected_line_id'))
            ->findOrFail($id);

        $validated = $request->validate([
            'days' => 'nullable|integer|in:7,14,30,60,90',
        ]);

        return response()->json($service->suggest($pattern, (int) ($validated['days'] ?? 14)));
    }

    /**
     * Update pattern + mapping sensor.
     */
    public function update(Request $request, string $id)
    {
        // 1. Pattern
        $pattern = Pattern::query()->findOrFail($id);

        // 2. Validasi (nama unik per line, kecuali dirinya)
        $request->validate([
            'name'       => ['required', 'regex:/^[a-zA-Z0-9\s\-]+$/', $this->uniqueNameRule($pattern->line_id)->ignore($pattern->id)],
            'cycle_time' => 'required|numeric|min:0|max:3600',
            'max_time'   => 'required|numeric|min:0|max:3600|gt:cycle_time',
            'min_time'   => 'required|numeric|min:0|max:3600|lt:cycle_time',
            'except_time' => 'required|numeric|min:0|max:3600|gte:max_time',
            'sensors' => 'sometimes|array',
            'sensors.*' => 'array',
            'sensors.*.pos' => 'nullable|integer|min:1',
            'sensors.*.cycle' => 'nullable|integer|min:1',
        ], [
            'name.required'       => 'Nama mode wajib diisi.',
            'name.regex'          => 'Nama hanya boleh berisi huruf, angka, spasi, dan tanda minus (-).',
            'name.unique'         => 'Nama mode sudah digunakan.',
            'cycle_time.required' => 'Limit durasi wajib diisi.',
            'cycle_time.numeric'  => 'Limit durasi harus berupa angka.',
            'cycle_time.min'      => 'Limit durasi minimal 0 detik.',
            'cycle_time.max'      => 'Limit durasi maksimal 3600 detik.',
            'max_time.required'   => 'Durasi maksimum wajib diisi.',
            'max_time.numeric'    => 'Durasi maksimum harus berupa angka.',
            'max_time.min'        => 'Durasi maksimum minimal 0 detik.',
            'max_time.max'        => 'Durasi maksimum maksimal 3600 detik.',
            'max_time.gt'         => 'Durasi maksimum harus lebih besar dari limit durasi.',
            'min_time.required'   => 'Durasi minimum wajib diisi.',
            'min_time.numeric'    => 'Durasi minimum harus berupa angka.',
            'min_time.min'        => 'Durasi minimum minimal 0 detik.',
            'min_time.max'        => 'Durasi minimum maksimal 3600 detik.',
            'min_time.lt'         => 'Durasi minimum harus lebih kecil dari limit durasi.',
            'except_time.required' => 'Except time wajib diisi.',
            'except_time.numeric'  => 'Except time harus berupa angka.',
            'except_time.min'      => 'Except time minimal 0 detik.',
            'except_time.max'      => 'Except time maksimal 3600 detik.',
            'except_time.gte'      => 'Except time tidak boleh lebih kecil dari durasi maksimum.',
        ]);

        // 3. Update pattern
        $pattern->update([
            'name'       => $request->name,
            'cycle_time' => $request->cycle_time,
            'max_time'   => $request->max_time,
            'min_time'   => $request->min_time,
            'except_time' => $request->except_time,
        ]);

        // 4. Sync pivot pattern_sensor (hanya sensor yang diisi pos; cycle default 1)
        $sensorsInput = $request->input('sensors', []);
        $syncData = [];
        foreach ($sensorsInput as $sensorId => $sensorConfig) {
            if (!empty($sensorConfig['pos'])) {
                $syncData[$sensorId] = [
                    'pos' => $sensorConfig['pos'],
                    'cycle' => $sensorConfig['cycle'] ?? 1,
                ];
            }
        }
        $before = $this->sensorMapping($pattern);
        $pattern->sensors()->sync($syncData);
        $this->logSensorMapping($pattern, $before);

        // 5. Redirect
        return redirect()->route('cycletimes.setting.index')->with('success', 'Mode berhasil diperbarui.');
    }

    /**
     * Hapus pattern.
     */
    public function destroy(string $id)
    {
        // 1. Pattern
        $pattern = Pattern::query()->findOrFail($id);

        // 2. Hapus pivot pattern_sensor
        $pattern->sensors()->detach();

        // 3. Hapus pattern
        $pattern->delete();

        // 4. Redirect
        return redirect()->route('cycletimes.setting.index')->with('success', 'Pattern berhasil dihapus.');
    }

    /**
     * Mapping sensor sebagai teks, mis. "POS 1: S01 (x2), POS 2: S02 (x1)".
     */
    private function sensorMapping(Pattern $pattern): string
    {
        return $pattern->sensors()->get()
            ->sortBy(fn ($s) => (int) $s->pivot->pos)
            ->map(fn ($s) => "POS {$s->pivot->pos}: {$s->name} (x{$s->pivot->cycle})")
            ->implode(', ');
    }

    /**
     * Activity log jika mapping sensor berubah (pivot tidak memicu event model).
     */
    private function logSensorMapping(Pattern $pattern, string $before): void
    {
        $after = $this->sensorMapping($pattern);

        if ($after !== $before) {
            ActivityLogger::log('updated', $pattern, ['sensors' => [$before ?: null, $after ?: null]]);
        }
    }

    /**
     * Rule nama unik per line (line lain boleh pakai nama sama).
     */
    private function uniqueNameRule(?int $lineId = null)
    {
        return Rule::unique('patterns', 'name')->where('line_id', $lineId ?? session('selected_line_id'));
    }
}
