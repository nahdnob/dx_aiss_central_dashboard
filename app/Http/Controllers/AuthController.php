<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\Auth;   // Untuk login, logout, cek status auth
use Illuminate\Support\Facades\Hash;   // Untuk hash password

use Illuminate\Http\Request;

use App\Models\User;

class AuthController extends Controller
{
    // Registrasi user baru
    public function register(Request $request) {

        // Validasi input
        $request->validate([
            'npk'      => 'required|unique:users',
            'name'     => 'required',
            'image'    => 'nullable|image|mimes:jpg,jpeg,png|max:2048',
            'password' => 'required|min:8'
        ],[
            'npk.required'      => 'NPK wajib diisi',
            'npk.unique'        => 'NPK sudah terdaftar',
            'name.required'     => 'Nama wajib diisi',
            'image.image'       => 'File harus berupa gambar',
            'image.mimes'       => 'Format gambar harus JPG, JPEG, atau PNG',
            'image.max'         => 'Ukuran gambar maksimal 2MB',
            'password.required' => 'Password wajib diisi',
            'password.min'      => 'Password minimal 8 karakter'
        ]);

        $imagePath = null;

        // Simpan foto (jika ada)
        if ($request->hasFile('image')) {

            $imagePath = $request->file('image')->store('users', 'public');
        }

        // Simpan user baru
        $user = User::create([
            'npk'      => $request->npk,
            'name'     => $request->name,
            'role'     => 'user',
            'image'    => $imagePath,
            'password' => Hash::make($request->password) // Password di-hash
        ]);

        Auth::login($user); // Auto-login setelah daftar

        return redirect()->route('dashboards.index')
            ->with('success', 'Registrasi berhasil, selamat datang!');
    }

    // User login (dikirim dari modal login di navbar)
    public function login(Request $request) {

        // Validasi input login
        $credentials = $request->validate([
            'npk'      => 'required',
            'password' => 'required'
        ]);

        if (Auth::attempt($credentials, $request->boolean('remember'))) {
            // Regenerate ID session; isi session (termasuk line terpilih) tetap ada
            $request->session()->regenerate();

            // Kembali ke halaman yang tadinya diminta (jika ada), default ke Home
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

        // Login gagal
        if ($request->wantsJson()) {
            return response()->json([
                'success' => false,
                'message' => 'NPK atau password salah',
            ], 401);
        }

        // Fallback non-JS: kembali ke Home dengan modal login terbuka
        return redirect()->route('dashboards.index', ['login' => 1])
            ->with('error', 'NPK atau password salah')
            ->withInput($request->only('npk'));
    }

    // Proses logout
    public function logout(Request $request) {

        // Dashboard tetap publik, jadi line yang sedang dipilih dipertahankan
        $line = array_filter([
            'selected_line_id'   => $request->session()->get('selected_line_id'),
            'selected_line_name' => $request->session()->get('selected_line_name'),
        ]);

        Auth::logout();

        $request->session()->invalidate();      // Hapus session
        $request->session()->regenerateToken(); // Buat CSRF token baru
        $request->session()->put($line);

        return redirect()->route('dashboards.index')->with('success', 'Logout berhasil!');
    }
}
