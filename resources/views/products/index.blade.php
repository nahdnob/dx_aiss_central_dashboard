@extends('layouts.system-manager')

@section('content')
<div class="p-4 sm:ml-16 mt-14 transition-all duration-300">
    <div class="p-4 min-h-[calc(100vh-5rem)]">
        {{-- ===== HERO HEADER ===== --}}
        <x-layout.page-hero title="PRODUCTION" image="assets/images/production.jpg" alt="Production">
            This is the real-time monitoring of product flow on the
            <span class="font-semibold text-red-600">AISS production line</span>.
            Track part numbers, quantities, and timestamps across all input/output points.
        </x-layout.page-hero>
        {{-- Satu request polling mengisi ketiga slot (lihat ProductController::live) --}}
        <x-auto-refresh :url="route('products.live')" :interval="5000" data-refresh-mode="slots">
            {{-- ===== SUMMARY CARDS ===== --}}
            <div data-refresh-slot="stats" class="block mb-6">
                @include('products.partials.stats')
            </div>
            {{-- ===== PRODUCTION SUMMARY ===== --}}
            <div data-refresh-slot="summary">
                @include('products.partials.summary')
            </div>
            {{-- ===== PRODUCTION LOG ===== --}}
            <div data-refresh-slot="log">
                @include('products.partials.log')
            </div>
        </x-auto-refresh>
    </div>
    <x-layout.footer />
</div>
@endsection
@pushOnce('scripts')
    @vite('resources/js/entries/autoRefresh.js')
@endPushOnce
