{{-- Form login dua panel (ditampilkan di modal #login-modal, dibuka dari profile navbar / sidebar) --}}
<div class="relative flex w-full min-h-[480px]">
    {{-- Tombol tutup --}}
    <button type="button" data-modal-close aria-label="Close"
        class="absolute top-4 right-4 z-20 rounded-full p-1.5 text-gray-400 hover:bg-gray-100 hover:text-gray-600 focus:outline-none focus:ring-2 focus:ring-red-500/30">
        <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
        </svg>
    </button>

    {{-- Panel kiri: branding (disembunyikan di mobile) --}}
    <div class="relative hidden sm:flex w-5/12 flex-col justify-between overflow-hidden p-7"
        style="background: url('{{ asset('assets/images/denso-background.png') }}') center center / cover no-repeat; background-color: white;">
        <div class="relative z-10">
            <img src="{{ asset('img/denso_logo.png') }}" class="h-20 w-auto object-contain" alt="DENSO">
        </div>
        <div class="relative z-10">
            <p class="text-xs text-gray-400 tracking-wide">© {{ date('Y') }} DENSO CORPORATION</p>
        </div>
    </div>

    {{-- Panel kanan: form login --}}
    <div class="flex-1 bg-white flex items-center justify-center px-8 sm:px-10 py-10">
        <form id="login-form" method="POST" action="{{ route('login') }}" class="w-full max-w-sm space-y-5" novalidate>
            @csrf

            {{-- Logo (khusus mobile) --}}
            <img src="{{ asset('img/denso_logo.png') }}" class="h-12 w-auto object-contain sm:hidden" alt="DENSO">

            {{-- Header: judul dan subjudul --}}
            <div class="pb-1">
                <p class="text-sm font-semibold text-slate-400 uppercase">AISS Central Dashboard</p>
                <h1 id="login-modal-title" class="text-3xl font-extrabold text-slate-700 mb-4">Welcome Back!</h1>
                <p class="text-sm text-gray-500">Please enter your details</p>
            </div>

            {{-- Pesan error (diisi lewat JS, atau dari fallback non-JS) --}}
            <div id="login-error" class="{{ session('error') ? 'flex' : 'hidden' }} items-start gap-2 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700" role="alert" aria-live="assertive">
                <svg class="w-5 h-5 shrink-0 mt-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                </svg>
                <span id="login-error-text">{{ session('error') }}</span>
            </div>

            {{-- Input NPK --}}
            <div>
                <label for="npk" class="block mb-2 text-xs font-semibold uppercase tracking-wide text-gray-500">NPK</label>
                <div class="relative group">
                    <div class="absolute inset-y-0 left-0 flex items-center pl-4 pointer-events-none">
                        <svg class="w-5 h-5 text-gray-400 group-focus-within:text-red-500 transition-colors" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"/>
                        </svg>
                    </div>
                    <input type="text" name="npk" id="npk" value="{{ old('npk') }}" placeholder="e.g. 219XXXX" class="bg-white border border-gray-300 text-gray-900 rounded-full shadow-sm hover:border-gray-400 focus:ring-2 focus:ring-red-500/30 focus:border-red-500 block w-full pl-11 p-3.5 transition-all duration-200 placeholder-gray-400 font-medium disabled:bg-gray-100 disabled:text-gray-400 disabled:cursor-not-allowed" autocomplete="username" autocapitalize="off" spellcheck="false" data-modal-focus required>
                </div>
            </div>

            {{-- Input password: tombol tampilkan/sembunyikan dan peringatan Caps Lock --}}
            <div>
                <label for="password" class="block text-xs font-semibold uppercase tracking-wide text-gray-500 mb-2">Password</label>
                <div class="relative group">
                    <div class="absolute inset-y-0 left-0 flex items-center pl-4 pointer-events-none">
                        <svg class="w-5 h-5 text-gray-400 group-focus-within:text-red-500 transition-colors" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"/>
                        </svg>
                    </div>
                    <input type="password" name="password" id="password" placeholder="Enter your password" class="bg-white border border-gray-300 text-gray-900 rounded-full shadow-sm hover:border-gray-400 focus:ring-2 focus:ring-red-500/30 focus:border-red-500 block w-full pl-11 pr-12 p-3.5 transition-all duration-200 placeholder-gray-400 font-medium disabled:bg-gray-100 disabled:text-gray-400 disabled:cursor-not-allowed" autocomplete="current-password" required>
                    <button type="button" id="toggle-password" class="absolute inset-y-0 right-0 flex items-center pr-4 text-gray-400 hover:text-gray-600 focus:outline-none focus:text-red-500" aria-label="Show password" aria-pressed="false">
                        <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/>
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/>
                        </svg>
                    </button>
                </div>
                <p id="caps-warning" class="hidden mt-1.5 text-xs text-amber-600">Caps Lock is on.</p>
            </div>

            {{-- Tombol submit --}}
            <button type="submit" id="login-submit-btn" class="w-full text-white bg-gradient-to-r from-red-600 to-rose-900 hover:from-red-700 hover:to-rose-950 focus:ring-4 focus:outline-none focus:ring-red-300 font-bold rounded-full text-base px-5 py-3.5 text-center transform transition-all active:scale-[0.98] shadow-lg shadow-red-500/30 disabled:opacity-60 disabled:cursor-not-allowed">
                <span id="login-submit-label">Sign In</span>
            </button>

            {{-- Teks bantuan --}}
            <p class="text-xs text-gray-400 text-center">
                Forgot your password or can't sign in? Contact your system administrator.
            </p>
        </form>
    </div>
</div>
