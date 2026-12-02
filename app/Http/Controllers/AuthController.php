<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\Auth;   // login, logout, cek auth

use Illuminate\Http\Request;

/**
 * Login / logout (via modal di navbar). Login pakai NPK.
 * User baru dibuat admin lewat UserController.
 */
class AuthController extends Controller
{
    /**
     * Login dari modal navbar. Response JSON (AJAX) atau redirect (fallback non-JS).
     */
    public function login(Request $request) {

        // 1. Validasi
        $credentials = $request->validate([
            'npk'      => 'required',
            'password' => 'required'
        ]);

        // 2. Login berhasil
        if (Auth::attempt($credentials, $request->boolean('remember'))) {
            // 2.1 Regenerate session ID (isi session, termasuk line terpilih, tetap ada)
            $request->session()->regenerate();

            // 2.2 Redirect ke halaman yang tadi diminta, default Home
            $redirect = $request->session()->pull('url.intended', route('dashboards.index'));

            if ($request->wantsJson()) {
                return response()->json([
                    'success'  => true,
                    'redirect' => $redirect,
                ]);
            }

            return redirect()->to($redirect)
                ->with('success', 'Selamat datang, ' . Auth::user()->name . '!');
        }

        // 3. Login gagal → 401 (JSON)
        if ($request->wantsJson()) {
            return response()->json([
                'success' => false,
                'message' => 'NPK atau password salah',
            ], 401);
        }

        // 3.1 Fallback non-JS → Home dengan modal login terbuka
        return redirect()->route('dashboards.index', ['login' => 1])
            ->with('error', 'NPK atau password salah')
            ->withInput($request->only('npk'));
    }

    /**
     * Logout, line terpilih tetap dipertahankan (dashboard publik).
     */
    public function logout(Request $request) {

        // 1. Simpan line terpilih
        $line = array_filter([
            'selected_line_id'   => $request->session()->get('selected_line_id'),
            'selected_line_name' => $request->session()->get('selected_line_name'),
        ]);

        // 2. Logout, reset session & CSRF token
        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        // 3. Kembalikan line terpilih ke session baru
        $request->session()->put($line);

        return redirect()->route('dashboards.index')->with('success', 'Logout berhasil!');
    }
}
