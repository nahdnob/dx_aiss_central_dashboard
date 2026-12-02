<?php

namespace App\Services\Activity;

use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Tulis activity log. Gagal menulis log tidak boleh menggagalkan aksi user.
 */
class ActivityLogger
{
    /**
     * Catat 1 aktivitas.
     *
     * @param string      $action  login | logout | login_failed | created | updated | deleted
     * @param Model|null  $subject data yang diubah
     * @param array       $changes detail perubahan
     * @param User|null   $user    pelaku (default: user login)
     * @param string|null $npk     NPK pelaku jika user tidak ada (login gagal)
     */
    public static function log(string $action, ?Model $subject = null, array $changes = [], ?User $user = null, ?string $npk = null): void
    {
        try {
            $user ??= auth()->user();
            $request = request();

            ActivityLog::query()->create([
                // 1. Pelaku
                'user_id'       => $user?->id,
                'user_name'     => $user?->name,
                'user_npk'      => $user?->npk ?? $npk,

                // 2. Aksi & data
                'action'        => $action,
                'subject_type'  => $subject ? $subject::class : null,
                'subject_id'    => $subject?->getKey(),
                'subject_label' => $subject ? Str::limit(self::label($subject), 250) : null,
                'line_id'       => $subject?->getAttribute('line_id') ?? session('selected_line_id'),
                'changes'       => $changes ?: null,

                // 3. Asal request
                'ip_address'    => $request?->ip(),
                'user_agent'    => Str::limit((string) $request?->userAgent(), 250, ''),
            ]);
        } catch (\Throwable $e) {
            Log::warning('[ACTIVITY-LOG][WRITE_FAIL]', ['action' => $action, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Label data: activityLabel() di model, fallback name / asset_no / #id.
     */
    private static function label(Model $subject): string
    {
        if (method_exists($subject, 'activityLabel')) {
            return (string) $subject->activityLabel();
        }

        return (string) ($subject->getAttribute('name') ?? '#' . $subject->getKey());
    }
}
