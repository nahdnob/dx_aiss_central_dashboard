<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Pattern;
use App\Models\SensorHistory;
use App\Models\SensorSummary;
use App\Models\Sensor;

use App\Services\CycleTime\CycleTimeQueryService;
use App\Services\CycleTime\RealtimeService;
use App\Services\CycleTime\FilterService;
use App\Services\CycleTime\SummaryService;
use App\Services\CycleTime\ExportService;
use App\Services\CycleTime\AnalysisService;

/**
 * Halaman Cycle Time Monitoring.
 *
 * Mode:
 *  - LIVE     → pattern aktif, shift terakhir yang ada data
 *  - ANALYSIS → sesuai filter (tanggal, shift & pattern)
 *  - EXPORT   → CSV & PDF
 */
class CycleTimeController extends Controller
{
    /**
     * Dependency injection
     */
    public function __construct(
        private CycleTimeQueryService $queryService,    // pattern
        private RealtimeService $realtimeService,       // live
        private FilterService $filterService,           // tanggal, shift, time window
        private SummaryService $summaryService,         // scatter, summary per jam
        private ExportService $exportService,           // CSV / PDF
        private AnalysisService $analysisService,       // qty vs CT
    ) {}

    /* =====================================================================
     |  MONITORING
     * ===================================================================== */

    /**
     * Halaman monitoring (LIVE + ANALYSIS).
     */
    public function index()
    {
        $lineId = session('selected_line_id');

        // 1. Pattern aktif
        $active        = $this->queryService->getActivePattern();
        $activePattern = $active['data'];

        // 2. Data live
        $live = $this->liveData($lineId, $active['id'], $activePattern);

        // 3. Data analysis
        $analysis = $this->analysisData($lineId, $active['id']);

        // 4. Render view
        return view('cycletimes.monitoring.index', [
            'activePattern' => $activePattern,
            'patterns'      => $this->queryService->getAllPatterns(),
            'sensors'       => $analysis['sensors'],
            ...$live,
            ...$analysis['view'],
        ]);
    }

    /**
     * Partial "Live Data" untuk auto-refresh (JSON berisi HTML per slot):
     * mode, bar chart realtime, activity log & trend shift berjalan.
     */
    public function live()
    {
        $lineId = session('selected_line_id');

        $active        = $this->queryService->getActivePattern();
        $activePattern = $active['data'];
        $live          = $this->liveData($lineId, $active['id'], $activePattern);

        return response()
            ->json([
                'mode' => view('cycletimes.partials.mode-panel', [
                    'patterns'      => $this->queryService->getAllPatterns(),
                    'activePattern' => $activePattern,
                ])->render(),
                'realtime' => view('cycletimes.partials.realtime-chart', [
                    'data'          => $live['realtimeData'],
                    'activePattern' => $activePattern,
                ])->render(),
                'activity' => view('cycletimes.partials.activity-log', [
                    'logs'  => $live['recentActivity']['logs'],
                    'total' => $live['recentActivity']['total'],
                ])->render(),
                'trend' => view('cycletimes.partials.trend-chart', [
                    'chartId'  => 'liveTrendChart',
                    'data'     => $live['liveScatterData'],
                    'pattern'  => $activePattern,
                    'subtitle' => 'Each dot = 1 sensor reading in the current shift',
                ])->render(),
            ])
            ->header('Cache-Control', 'no-store');
    }

    /**
     * Data LIVE: pattern aktif, shift terakhir yang ada data.
     */
    private function liveData($lineId, $activePatternId, ?Pattern $activePattern): array
    {
        // 1. Avg CT per POS hari ini (status OK & semua data, dipilih via dropdown)
        $todaySummary = $this->realtimeService->getTodaySummary($activePatternId, $lineId);
        $realtimeData = $this->realtimeService->calculateRealtime(
            $activePattern,
            $todaySummary,
            $this->realtimeService->getTodayAllAverages($todaySummary)
        );

        // 2. 6 log history terbaru
        $recentActivity = $this->realtimeService->getRecentActivity($activePattern, $lineId, 6);

        // 3. Tanggal & shift dari history terbaru
        [$liveDate, $liveShiftId] = $this->filterService->resolve($activePatternId, null, null);

        // 4. Scatter trend shift tsb
        $liveScatterData = $this->summaryService->getScatterData(
            $this->filterService->apply(
                $this->sensorHistoryQuery($lineId, $activePatternId),
                $liveDate,
                $liveShiftId
            ),
            $activePattern
        );

        return compact('realtimeData', 'recentActivity', 'liveScatterData', 'liveDate', 'liveShiftId');
    }

    /**
     * Data ANALYSIS: sesuai filter request.
     */
    private function analysisData($lineId, $activePatternId): array
    {
        // 1. Pattern (default: aktif)
        $filterPatternId = request('pattern_id') ?: $activePatternId;
        $filterPattern   = $filterPatternId
            ? Pattern::query()->where('line_id', $lineId)->find($filterPatternId)
            : null;

        // 2. Tanggal & shift (default: history terbaru)
        [$filterDate, $filterShiftId, $shifts] = $this->filterService->resolve(
            $filterPatternId,
            request('date'),
            request('shift_id')
        );

        // 3. Max / avg / min per POS per jam kerja
        $sensors     = Sensor::query()->where('line_id', $lineId)->orderBy('id')->get();
        $summaryData = $this->summaryService->getSummaryData(
            $this->hourlySummaryQuery($lineId, $filterPatternId, $filterDate, $filterShiftId),
            $sensors,
            $filterPattern
        );

        // 4. Qty vs CT, normal / abnormal
        $analysis = $this->analysisService->get($lineId, $filterPattern, $filterDate, $filterShiftId);

        return [
            'sensors' => $sensors,
            'view'    => compact(
                'summaryData',
                'analysis',
                'shifts',
                'filterDate',
                'filterShiftId',
                'filterPatternId',
                'filterPattern',
            ),
        ];
    }

    /* =====================================================================
     |  QUERY
     * ===================================================================== */

    /**
     * Base query sensor_histories per line & pattern.
     */
    private function sensorHistoryQuery($lineId, $patternId)
    {
        return SensorHistory::with('sensor:id,name')
            ->where('line_id', $lineId)
            ->when($patternId, fn ($q) => $q->where('pattern_id', $patternId));
    }

    /**
     * sensor_summaries 1 shift, order by jam kerja → sensor.
     */
    private function hourlySummaryQuery($lineId, $patternId, $date, $shiftId)
    {
        $query = SensorSummary::with('sensor:id,name', 'workHour:id,hour_number,time_start,time_end')
            ->where('line_id', $lineId)
            ->when($patternId, fn ($q) => $q->where('pattern_id', $patternId))
            ->orderBy('work_hour_id')
            ->orderBy('sensor_id');

        // Filter time window shift & jam kerja milik shift tsb
        return $this->filterService
            ->apply($query, $date, $shiftId, 'created_at')
            ->whereHas('workHour', fn ($q) => $q->where('shift_id', $shiftId));
    }

    /* =====================================================================
     |  EXPORT
     * ===================================================================== */

    /**
     * Download CSV.
     */
    public function exportCsv(Request $request)
    {
        // 1. Log sesuai filter
        $logs = $this->exportService->getFilteredLogs(
            $request->pattern_id,
            $request->date,
            $request->shift_id,
            session('selected_line_id')
        );

        // 2. Mapping POS: [pattern_id][sensor_id] => pos
        $posMapping = $this->exportService->getPosMapping();

        // 3. Stream CSV
        return $this->exportService->streamCsv($logs, $posMapping, $request->date);
    }

    /**
     * Laporan PDF (print view).
     */
    public function exportPdf(Request $request)
    {
        // 1. Data laporan
        $data = $this->exportService->getPdfData(
            $request->pattern_id,
            $request->date,
            $request->shift_id,
            session('selected_line_id')
        );

        // 2. Render view
        return view('cycletimes.monitoring.pdf', [
            'logs'       => $data['logs'],
            'filterDate' => $data['date'],
            'shift'      => $data['shift'],
            'pattern'    => $data['pattern'],
            'posMapping' => $data['posMapping'],
        ]);
    }
}
