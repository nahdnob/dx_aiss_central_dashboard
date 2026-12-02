<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Marquee text: 1 baris per line.
 */
return new class extends Migration
{
    public function up(): void
    {
        // 1. Hapus duplikat, sisakan baris terbaru (id terbesar) per line
        $keepIds = DB::table('marquee_texts')
            ->selectRaw('MAX(id) AS id')
            ->groupBy('line_id')
            ->pluck('id');

        DB::table('marquee_texts')->whereNotIn('id', $keepIds)->delete();

        // 2. Unique per line
        Schema::table('marquee_texts', function (Blueprint $table) {
            $table->unique('line_id');
        });
    }

    public function down(): void
    {
        Schema::table('marquee_texts', function (Blueprint $table) {
            // FK line_id butuh index → buat index biasa sebelum unique dihapus
            $table->index('line_id');
            $table->dropUnique(['line_id']);
        });
    }
};
