<?php

use App\Http\Controllers\ActivityLogController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BestRecordController;
use App\Http\Controllers\CycleTimeController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DasgController;
use App\Http\Controllers\LineController;
use App\Http\Controllers\LinePerformanceController;
use App\Http\Controllers\MachineController;
use App\Http\Controllers\MarqueeTextController;
use App\Http\Controllers\PatternController;
use App\Http\Controllers\PatternHistoryController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\RiskAssessmentController;
use App\Http\Controllers\SopController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

// Public routes — dashboard (Home) adalah halaman pertama untuk semua pengunjung.
// Login dilakukan lewat modal (menu profile di navbar).
Route::get('/', [DashboardController::class, 'index'])->name('dashboards.index');
Route::redirect('/dashboards', '/');
Route::post('/login', [AuthController::class, 'login'])->name('login');
Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
Route::post('/select-line', [LineController::class, 'select'])->name('line-selector.select');
Route::get('/machines/{id}', [MachineController::class, 'show'])->name('machines.show');
Route::get('/fetch-products-table', [DashboardController::class, 'fetchProductsTable'])->name('products.fetchTable');
Route::get('/fetch-products-wip', [DashboardController::class, 'fetchWip'])->name('products.fetchWip');

// Kartu statistik produksi di Home (read-only, ikut auto-refresh untuk tamu juga).
Route::get('/products/stats', [ProductController::class, 'stats'])
    ->middleware('line.selected')
    ->name('products.stats');

Route::middleware('auth')->group(function () {
    // Features available to every signed-in role.
    Route::middleware('role:admin,leader,user')->group(function () {
        Route::middleware('line.selected')->group(function () {
            Route::resource('machines', MachineController::class)
                ->except(['show'])
                ->parameters(['machines' => 'id']);
            Route::post('/machines/{id}/sop', [MachineController::class, 'attachSop'])->name('machines.sop.attach');
            Route::delete('/machines/{id}/sop/{sopId}', [MachineController::class, 'detachSop'])->name('machines.sop.detach');

            Route::get('/dasgs', [DasgController::class, 'index'])->name('dasgs.index');
            Route::get('/sops', [SopController::class, 'index'])->name('sops.index');
            Route::get('/risk-assessments', [RiskAssessmentController::class, 'index'])->name('risk-assessments.index');

            Route::get('/cycletimes/monitoring', [CycleTimeController::class, 'index'])->name('cycletimes.monitoring.index');
            Route::get('/cycletimes/monitoring/live', [CycleTimeController::class, 'live'])->name('cycletimes.monitoring.live');
            Route::get('/cycletimes/monitoring/export-csv', [CycleTimeController::class, 'exportCsv'])->name('cycletimes.monitoring.export-csv');
            Route::get('/cycletimes/monitoring/export-pdf', [CycleTimeController::class, 'exportPdf'])->name('cycletimes.monitoring.export-pdf');
        });
    });

    // Data management shared by admins and leaders.
    Route::middleware('role:admin,leader')->group(function () {
        Route::resource('pattern-histories', PatternHistoryController::class);

        Route::middleware('line.selected')->group(function () {
            Route::resource('best-records', BestRecordController::class);
            Route::resource('line-performance', LinePerformanceController::class);
            Route::get('/marquee-texts', [MarqueeTextController::class, 'index'])->name('marquee-texts.index');
            Route::put('/marquee-texts', [MarqueeTextController::class, 'update'])->name('marquee-texts.update');
            Route::get('/products/live', [ProductController::class, 'live'])->name('products.live');
            Route::resource('products', ProductController::class);

            Route::resource('dasgs', DasgController::class)
                ->only(['store', 'update', 'destroy']);
            Route::resource('sops', SopController::class)
                ->only(['store', 'update', 'destroy']);
            Route::resource('risk-assessments', RiskAssessmentController::class)
                ->only(['store', 'update', 'destroy']);

            Route::post('/cycletimes/setting/upload-map', [PatternController::class, 'uploadMap'])
                ->name('cycletimes.setting.upload-map');
            Route::get('/cycletimes/setting/{setting}/suggest-limits', [PatternController::class, 'suggestLimits'])
                ->name('cycletimes.setting.suggest-limits');
            Route::resource('cycletimes/setting', PatternController::class)->names([
                'index' => 'cycletimes.setting.index',
                'store' => 'cycletimes.setting.store',
                'update' => 'cycletimes.setting.update',
                'destroy' => 'cycletimes.setting.destroy',
            ]);
        });
    });

    // User management is exclusive to admins.
    Route::middleware('role:admin')->group(function () {
        Route::resource('users', UserController::class)->only(['index', 'store', 'update', 'destroy']);
        Route::get('/activity-logs', [ActivityLogController::class, 'index'])->name('activity-logs.index');
    });
});
