<?php

namespace App\Support;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Cek akses folder (terutama share jaringan \\HOST\...) dengan timeout.
 *
 * is_dir / file_exists bisa hang tanpa batas jika share tidak merespons
 * (mis. kredensial belum tersimpan) → scheduler macet tanpa log.
 * Solusi: cek di proses terpisah yang bisa di-kill saat timeout.
 */
class NetworkPath
{
    /**
     * @return array{ok: bool, reason: ?string}
     */
    public static function check(string $path, int $timeoutSeconds = 10): array
    {
        $path = rtrim($path, '\\/');

        // 1. Path lokal → cek langsung
        if (!str_starts_with($path, '\\\\') && !str_starts_with($path, '//')) {
            return is_dir($path)
                ? ['ok' => true, 'reason' => null]
                : ['ok' => false, 'reason' => 'not_found'];
        }

        // 2. Path jaringan → cek via proses terpisah (Windows / Linux)
        $process = Process::fromShellCommandline(
            PHP_OS_FAMILY === 'Windows'
                ? 'if exist "' . $path . '\\" (exit 0) else (exit 1)'
                : 'test -d ' . escapeshellarg($path)
        );
        $process->setTimeout($timeoutSeconds);

        // 3. Jalankan, timeout → gagal
        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            return ['ok' => false, 'reason' => "timeout_{$timeoutSeconds}s"];
        }

        // 4. Exit code 0 → folder ada
        return $process->isSuccessful()
            ? ['ok' => true, 'reason' => null]
            : ['ok' => false, 'reason' => 'not_found_or_access_denied'];
    }
}
