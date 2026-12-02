<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Activity log: login / logout / login gagal + create / update / delete data oleh user.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('activity_logs', function (Blueprint $table) {
            $table->id();

            // Pelaku (snapshot nama & NPK tetap ada walau user dihapus)
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('user_name')->nullable();
            $table->string('user_npk')->nullable();

            // login | logout | login_failed | created | updated | deleted
            $table->string('action', 30);

            // Data yang diubah (mis. App\Models\Sop #12 "Nozzle Check")
            $table->string('subject_type')->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('subject_label')->nullable();

            $table->foreignId('line_id')->nullable()->constrained('lines')->nullOnDelete();
            $table->json('changes')->nullable();     // updated: {field: [lama, baru]}, created/deleted: {field: nilai}

            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['action', 'created_at']);
            $table->index(['subject_type', 'subject_id']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_logs');
    }
};
