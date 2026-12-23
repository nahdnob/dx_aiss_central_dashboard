<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * except_time berganti arti: dulu batas BAWAH (buang durasi < except_time, noise),
 * sekarang batas ATAS (buang durasi > except_time, mis. line stop).
 *
 * Nilai lama (≤ LCL, mis. 10 s) kalau dibiarkan membuat grafik & activity log hanya
 * menampilkan pembacaan ≤ 10 s. Nilai yang tidak valid menurut aturan baru
 * (except_time < UCL) diganti default baru 120 s, minimal sebesar UCL.
 * 0 = tanpa batas, dibiarkan.
 */
return new class extends Migration
{
    private const DEFAULT_EXCEPT_TIME = 120;

    public function up(): void
    {
        DB::table('patterns')
            ->where('except_time', '>', 0)
            ->whereColumn('except_time', '<', 'max_time')
            ->update([
                'except_time' => DB::raw('GREATEST(' . self::DEFAULT_EXCEPT_TIME . ', max_time)'),
                'updated_at'  => now(),
            ]);
    }

    public function down(): void
    {
        // Nilai lama tidak disimpan; batas atas 120 s tetap valid untuk arti baru.
    }
};
