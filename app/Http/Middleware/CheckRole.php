<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Batasi route berdasarkan role user. Pemakaian: ->middleware('role:admin,leader')
 */
class CheckRole
{
    public function handle(Request $request, Closure $next, ...$roles): Response {

        $user = $request->user();

        // 1. Role tidak diizinkan → 403
        if (!$user || !in_array($user->role, $roles)) {
            abort(403, 'Akses ditolak. anda tidak memiliki akses ke halaman ini.');
        }

        // 2. Lanjut ke request berikutnya
        return $next($request);
    }
}
