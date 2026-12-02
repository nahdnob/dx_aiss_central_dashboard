<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Index komposit sensor_histories untuk query berdasarkan rentang waktu.
 *  - (line_id, sensor_id, time): scheduler sensor:complete-data (per sensor, dalam jam kerja shift)
 *  - (pattern_id, time)        : monitoring, analisis, dashboard, saran LCL/UCL, data terakhir per pattern
 *    (pattern milik satu line, jadi line_id tidak perlu ikut)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sensor_histories', function (Blueprint $table) {
            $table->index(['line_id', 'sensor_id', 'time'], 'sensor_histories_line_sensor_time_index');
            $table->index(['pattern_id', 'time'], 'sensor_histories_pattern_time_index');
        });

        // Index FK tunggal line_id & pattern_id kini tercakup index komposit. MySQL membuangnya
        // otomatis hanya bila dibuat implisit; yang dibuat eksplisit (mis. setelah rollback) dibuang di sini.
        foreach (['sensor_histories_line_id_foreign', 'sensor_histories_pattern_id_foreign'] as $index) {
            if (Schema::hasIndex('sensor_histories', $index)) {
                Schema::table('sensor_histories', fn (Blueprint $table) => $table->dropIndex($index));
            }
        }
    }

    public function down(): void
    {
        // FK line_id & pattern_id butuh index → pastikan index tunggalnya ada sebelum index komposit dihapus.
        foreach (['line_id', 'pattern_id'] as $column) {
            $index = "sensor_histories_{$column}_foreign";

            if (!Schema::hasIndex('sensor_histories', $index)) {
                Schema::table('sensor_histories', fn (Blueprint $table) => $table->index($column, $index));
            }
        }

        Schema::table('sensor_histories', function (Blueprint $table) {
            $table->dropIndex('sensor_histories_line_sensor_time_index');
            $table->dropIndex('sensor_histories_pattern_time_index');
        });
    }
};
