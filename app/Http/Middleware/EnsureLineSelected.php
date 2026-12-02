<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Wajib pilih line dulu (session selected_line_id) sebelum buka halaman per line.
 */
class EnsureLineSelected
{
    public function handle(Request $request, Closure $next): Response
    {
        // 1. Belum pilih line → redirect ke dashboard
        if (!session()->has('selected_line_id')) {
            return redirect()->route('dashboards.index')
                ->with('info', 'Silakan pilih Line terlebih dahulu melalui tombol Select Line pada dashboard.');
        }

        // 2. Lanjut ke request berikutnya
        return $next($request);
    }
}
