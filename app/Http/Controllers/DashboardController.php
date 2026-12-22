<?php

namespace App\Http\Controllers;

use App\Models\SensorHistory;
use App\Models\Sop;
use App\Services\CycleTime\CycleTimeQueryService;
use App\Services\CycleTime\FilterService;
use App\Services\CycleTime\RealtimeService;
use App\Services\CycleTime\SummaryService;
use App\Services\Dashboard\BestRecordService;
use App\Services\Dashboard\LinePerformanceService;
use App\Services\Dashboard\MarqueeTextService;
use App\Services\Dashboard\ProductService;
use App\Services\Production\ProductStatsService;
use App\Services\Production\SyncState;
use Illuminate\Http\JsonResponse;
use Illuminate\View\View;

/**
 * Home dashboard (publik). Data per line hanya dimuat jika line sudah dipilih.
 */
class DashboardController extends Controller
{
    public function __construct(
        private BestRecordService $bestRecordService,           // best record NCD
        private LinePerformanceService $linePerformanceService, // OEE
        private MarqueeTextService $marqueeTextService,         // teks berjalan
        private CycleTimeQueryService $cycleTimeQueryService,   // pattern
        private RealtimeService $realtimeService,               // CT live
        private FilterService $filterService,                   // tanggal & shift
        private SummaryService $summaryService,                 // scatter
        private ProductStatsService $productStatsService,       // kartu produksi
        private ProductService $productService,                 // tabel WIP
    ) {}

    /**
     * Halaman Home.
     */
    public function index(): View
    {
        $lineId = session('selected_line_id');

        // 1. Best Record & 3. Line Performance (line terpilih)
        $bestRecord       = $this->bestRecordService->get($lineId ? (int) $lineId : null);
        $linePerformances = $this->linePerformanceService->get($lineId ? (int) $lineId : null)['linePerformances'];

        // Data per line (kosong jika belum pilih line)
        $lineData = $lineId ? [
            // 2. Degree of Security Rank
            'matrix'        => $this->securityMatrix($lineId),

            // 4. Real-time Performance Chart + Mode
            ...$this->cycleTimeData($lineId),

            // 5. Kartu produksi + WIP
            ...$this->productStatsService->get($lineId),
            'products'      => $this->productService->get($lineId),
            'calibrating'   => SyncState::isLineCalibrating((int) $lineId),
        ] : [];

        // 6. Render view
        return view('dashboards.index', [
            'selectedLineId'   => $lineId,
            'best_record'      => $bestRecord,
            'linePerformances' => $linePerformances,
            'marqueeText'      => $this->marqueeTextService->get($lineId),
            ...$lineData,
        ]);
    }

    /**
     * Partial tabel WIP line terpilih (auto-refresh AJAX). Belum pilih line → kosong.
     */
    public function fetchProductsTable()
    {
        $lineId   = session('selected_line_id');
        $products = $lineId ? $this->productService->get((int) $lineId) : [];

        return view('dashboards.partials.product-table', compact('products'));
    }

    /**
     * Tabel WIP + status kalibrasi dalam 1 request (auto-refresh mode "slots").
     */
    public function fetchWip(): JsonResponse
    {
        $lineId      = session('selected_line_id');
        $products    = $lineId ? $this->productService->get((int) $lineId) : [];
        $calibrating = $lineId && SyncState::isLineCalibrating((int) $lineId);

        return response()
            ->json([
                'table' => view('dashboards.partials.product-table', compact('products'))->render(),
                'sync'  => view('dashboards.partials.sync-status', compact('calibrating'))->render(),
            ])
            ->header('Cache-Control', 'no-store');
    }

    /**
     * Data CT: pattern aktif, avg CT per POS, aktivitas terbaru, trend scatter.
     */
    private function cycleTimeData(int $lineId): array
    {
        // 1. Pattern aktif
        $active        = $this->cycleTimeQueryService->getActivePattern();
        $activePattern = $active['data'];

        // 2. Avg CT per POS hari ini (status OK & semua data, dipilih via dropdown)
        $summary      = $this->realtimeService->getTodaySummary($active['id'], $lineId);
        $realtimeData = $this->realtimeService->calculateRealtime(
            $activePattern,
            $summary,
            $this->realtimeService->getTodayAllAverages($summary)
        );

        $historyQuery = fn () => SensorHistory::query()->where('line_id', $lineId)
            ->when($active['id'], fn ($q) => $q->where('pattern_id', $active['id']));

        // 3. Trend scatter: shift terakhir yang ada data (sama dengan default CT Monitoring)
        [$date, $shiftId] = $this->filterService->resolve($active['id'], null, null);
        $trendData = $this->summaryService->getScatterData(
            $this->filterService->apply($historyQuery()->with('sensor:id,name'), $date, $shiftId),
            $activePattern
        );

        return [
            'activePattern'  => $activePattern,
            'patterns'       => $this->cycleTimeQueryService->getAllPatterns(),
            'realtimeData'   => $realtimeData,
            'recentActivity' => $this->realtimeService->getRecentActivity($activePattern, $lineId, 5),
            'trendData'      => $trendData,
        ];
    }

    /**
     * Matrix jumlah SOP per security rank (A, C) & level (1–4); E = SOP tanpa RA.
     */
    private function securityMatrix(int $lineId): array
    {
        $countSops = fn (string $rank, int $level) => Sop::query()->where('line_id', $lineId)
            ->whereHas('riskAssessment', fn ($q) => $q->where('ra_security_rank', $rank)->where('ra_level', $level))
            ->count();

        $matrix = [];

        foreach (['A', 'C'] as $rank) {
            foreach ([1, 2, 3, 4] as $level) {
                $matrix[$rank][$level] = $countSops($rank, $level);
            }
        }

        $matrix['E']['no_ra'] = Sop::query()->where('line_id', $lineId)->whereDoesntHave('riskAssessment')->count();

        return $matrix;
    }
}
