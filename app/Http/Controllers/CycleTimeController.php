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
 * Cycle Time Monitoring.
 *  - LIVE     : pattern aktif, shift terakhir
 *  - ANALYSIS : sesuai filter (tanggal / shift / pattern)
 *  - EXPORT   : CSV & PDF
 */
class CycleTimeController extends Controller
{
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
     * Bagian "Live Data" dalam satu request (auto-refresh mode "slots"):
     * mode, bar chart realtime, activity log, dan trend shift berjalan.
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
     * 2. Live: pattern aktif, shift terakhir yang ada data.
     */
    private function liveData($lineId, $activePatternId, ?Pattern $activePattern): array
    {
        // 2.1 Avg CT per POS hari ini
        $todaySummary = $this->realtimeService->getTodaySummary($activePatternId, $lineId);
        $realtimeData = $this->realtimeService->calculateRealtime($activePattern, $todaySummary);

        // 2.2 6 log sensor terbaru
        $recentActivity = $this->realtimeService->getRecentActivity($activePattern, $lineId, 6);

        // 2.3 Tanggal & shift dari data terakhir
        [$liveDate, $liveShiftId] = $this->filterService->resolve($activePatternId, null, null);

        // 2.4 Scatter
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
     * 3. Analysis: sesuai filter request.
     */
    private function analysisData($lineId, $activePatternId): array
    {
        // 3.1 Pattern (default: aktif)
        $filterPatternId = request('pattern_id') ?: $activePatternId;
        $filterPattern   = $filterPatternId
            ? Pattern::query()->where('line_id', $lineId)->find($filterPatternId)
            : null;

        // 3.2 Tanggal & shift (default: data terakhir)
        [$filterDate, $filterShiftId, $shifts] = $this->filterService->resolve(
            $filterPatternId,
            request('date'),
            request('shift_id')
        );

        // 3.3 Summary per POS per jam (max / avg / min)
        $sensors     = Sensor::query()->where('line_id', $lineId)->orderBy('id')->get();
        $summaryData = $this->summaryService->getSummaryData(
            $this->hourlySummaryQuery($lineId, $filterPatternId, $filterDate, $filterShiftId),
            $sensors,
            $filterPattern
        );

        // 3.4 Qty vs CT, normal / abnormal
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
     * sensor_histories per line & pattern.
     */
    private function sensorHistoryQuery($lineId, $patternId)
    {
        return SensorHistory::with('sensor:id,name')
            ->where('line_id', $lineId)
            ->when($patternId, fn ($q) => $q->where('pattern_id', $patternId));
    }

    /**
     * sensor_summaries per jam kerja dalam 1 shift, order by jam lalu sensor.
     */
    private function hourlySummaryQuery($lineId, $patternId, $date, $shiftId)
    {
        $query = SensorSummary::with('sensor:id,name', 'workHour:id,hour_number,time_start,time_end')
            ->where('line_id', $lineId)
            ->when($patternId, fn ($q) => $q->where('pattern_id', $patternId))
            ->orderBy('work_hour_id')
            ->orderBy('sensor_id');

        // Filter time window shift + work_hours milik shift tsb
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
