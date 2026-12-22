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
        $original = rtrim($path, '\\/');
        $path     = self::resolve($original);

        // 1. Path lokal (dan bukan share yang di-mount) → cek langsung
        $isNetwork = $path !== $original
            || str_starts_with($path, '\\\\')
            || str_starts_with($path, '//');

        if (!$isNetwork) {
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

    /**
     * Terjemahkan path share Windows (\\HOST\Share\...) ke folder mount di Linux/Docker.
     *
     * Peta diambil dari env NETWORK_PATH_MAP, format:
     *   \\192.168.250.105\Users=/mnt/smb-105;\\192.168.250.182\Users=/mnt/smb-182
     * Env kosong (mis. di Laragon/Windows) → path dikembalikan apa adanya.
     */
    public static function resolve(string $path): string
    {
        $map = config('network_paths.map', []);

        if (empty($map)) {
            return $path;
        }

        $normalized = str_replace('/', '\\', $path);

        foreach ($map as $from => $to) {
            $from = rtrim(str_replace('/', '\\', $from), '\\');

            // Windows tidak case-sensitive → bandingkan tanpa memperhatikan huruf besar/kecil
            if (stripos($normalized, $from) !== 0) {
                continue;
            }

            $rest = substr($normalized, strlen($from));

            // Pastikan cocok per folder utuh (\\HOST\Users tidak cocok dengan \\HOST\UsersX)
            if ($rest !== '' && $rest[0] !== '\\') {
                continue;
            }

            return rtrim($to, '/') . str_replace('\\', '/', $rest);
        }

        return $path;
    }
}
