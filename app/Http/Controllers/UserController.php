<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

/**
 * Manajemen user (admin only).
 */
class UserController extends Controller
{
    /**
     * List user + search (nama / NPK / email).
     */
    public function index(Request $request)
    {
        // 1. Filter search
        $search = $request->input('search');
        $query  = User::query();

        if ($search) {
            $query->where('name', 'like', "%$search%")
                  ->orWhere('npk', 'like', "%$search%")
                  ->orWhere('email', 'like', "%$search%");
        }

        // 2. Terbaru dulu, 10 per halaman
        $users = $query->orderBy('created_at', 'desc')->paginate(10)->withQueryString();

        return view('users.index', compact('users'));
    }

    /**
     * Tambah user.
     */
    public function store(Request $request)
    {
        // 1. Validasi
        $validated = $request->validate([
            'name'     => 'required|string|max:255',
            'npk'      => 'required|string|unique:users,npk|max:50',
            'email'    => 'nullable|email|unique:users,email|max:255',
            'role'     => 'required|in:admin,leader,user',
            'password' => 'required|string|min:6',
            'image'    => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
        ]);

        // 2. Hash password
        $validated['password'] = Hash::make($validated['password']);

        // 3. Upload foto
        if ($request->hasFile('image')) {
            $validated['image'] = $request->file('image')->store('users', 'public');
        }

        // 4. Simpan
        User::query()->create($validated);

        return redirect()->route('users.index')->with('success', 'User berhasil ditambahkan.');
    }

    /**
     * Update user.
     */
    public function update(Request $request, User $user)
    {
        // 1. Validasi (NPK & email unik kecuali dirinya)
        $validated = $request->validate([
            'name'     => 'required|string|max:255',
            'npk'      => 'required|string|max:50|unique:users,npk,' . $user->id,
            'email'    => 'nullable|email|max:255|unique:users,email,' . $user->id,
            'role'     => 'required|in:admin,leader,user',
            'password' => 'nullable|string|min:6',
            'image'    => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
        ]);

        // 2. Password kosong → tidak diubah
        if (!empty($validated['password'])) {
            $validated['password'] = Hash::make($validated['password']);
        } else {
            unset($validated['password']);
        }

        // 3. Ganti foto: hapus lama, upload baru
        if ($request->hasFile('image')) {
            if ($user->image && Storage::disk('public')->exists($user->image)) {
                Storage::disk('public')->delete($user->image);
            }
            $validated['image'] = $request->file('image')->store('users', 'public');
        }

        // 4. Simpan
        $user->update($validated);

        return redirect()->route('users.index')->with('success', 'User berhasil diperbarui.');
    }

    /**
     * Hapus user + foto.
     */
    public function destroy(User $user)
    {
        if ($user->image && Storage::disk('public')->exists($user->image)) {
            Storage::disk('public')->delete($user->image);
        }

        $user->delete();

        return redirect()->route('users.index')->with('success', 'User berhasil dihapus.');
    }
}
