<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Pattern;
use App\Models\SensorHistory;
use App\Models\SensorSummary;
use App\Models\Sensor;
use App\Models\Shift;

use App\Services\CycleTime\CycleTimeQueryService;
use App\Services\CycleTime\RealtimeService;
use App\Services\CycleTime\FilterService;
use App\Services\CycleTime\SummaryService;
use App\Services\CycleTime\ExportService;
use App\Services\CycleTime\AnalysisService;

class CycleTimeController extends Controller
{
    public function __construct(
        private CycleTimeQueryService $queryService,
        private RealtimeService $realtimeService,
        private FilterService $filterService,
        private SummaryService $summaryService,
        private ExportService $exportService,
        private AnalysisService $analysisService,
    ) {}

    public function index()
    {
        $active          = $this->queryService->getActivePattern();
        $activePatternId = $active['id'];
        $activePattern   = $active['data'];

        $lineId = session('selected_line_id');

        $patterns = $this->queryService->getAllPatterns();
        $sensors  = Sensor::where('line_id', $lineId)->orderBy('id', 'asc')->get();

        $historyQuery = fn ($patternId) => SensorHistory::with('sensor:id,name')
            ->where('line_id', $lineId)
            ->when($patternId, fn ($q) => $q->where('pattern_id', $patternId));

        // ===== LIVE DATA: pattern aktif, shift terakhir yang punya data =====
        $realtimeSummary = $this->realtimeService->getTodaySummary($activePatternId, $lineId);
        $realtimeData    = $this->realtimeService->calculateRealtime($activePattern, $realtimeSummary);
        $recentActivity  = $this->realtimeService->getRecentActivity($activePattern, $lineId, 6);

        [$liveDate, $liveShiftId] = $this->filterService->resolve($activePatternId, null, null);
        $liveScatterData = $this->summaryService->getScatterData(
            $this->filterService->apply($historyQuery($activePatternId), $liveDate, $liveShiftId),
            $activePattern
        );

        // ===== DATA ANALYSIS: mengikuti filter tanggal / shift / pattern =====
        $filterPatternId = request('pattern_id') ?: $activePatternId;
        $filterPattern   = $filterPatternId ? Pattern::where('line_id', $lineId)->find($filterPatternId) : null;

        [$filterDate, $filterShiftId, $shifts] = $this->filterService->resolve(
            $filterPatternId,
            request('date'),
            request('shift_id')
        );

        $hourlySummaryQuery = SensorSummary::with('sensor:id,name', 'workHour:id,hour_number,time_start,time_end')
            ->where('line_id', $lineId)
            ->when($filterPatternId, fn ($q) => $q->where('pattern_id', $filterPatternId))
            ->orderBy('work_hour_id')
            ->orderBy('sensor_id');

        $hourlySummaryQuery = $this->filterService->apply(
            $hourlySummaryQuery,
            $filterDate,
            $filterShiftId,
            'created_at'
        )->whereHas('workHour', fn ($q) => $q->where('shift_id', $filterShiftId));

        $summaryData = $this->summaryService->getSummaryData($hourlySummaryQuery, $sensors, $filterPattern);
        $analysis    = $this->analysisService->get($lineId, $filterPattern, $filterDate, $filterShiftId);

        return view('cycletimes.monitoring.index', compact(
            'activePattern',
            'patterns',
            'sensors',
            'realtimeData',
            'recentActivity',
            'liveScatterData',
            'liveDate',
            'liveShiftId',
            'summaryData',
            'analysis',
            'shifts',
            'filterDate',
            'filterShiftId',
            'filterPatternId',
            'filterPattern',
        ));
    }

    public function exportCsv(Request $request)
    {
        $patternId = $request->pattern_id;
        $date      = $request->date;
        $shiftId   = $request->shift_id;

        $logs = $this->exportService->getFilteredLogs($patternId, $date, $shiftId, session('selected_line_id'));
        $pos  = $this->exportService->getPosMapping();

        return $this->exportService->streamCsv($logs, $pos, $date);
    }

    public function exportPdf(Request $request)
    {
        $data = $this->exportService->getPdfData(
            $request->pattern_id,
            $request->date,
            $request->shift_id,
            session('selected_line_id')
        );

        return view('cycletimes.monitoring.pdf', [
            'logs'        => $data['logs'],
            'filterDate'  => $data['date'],
            'shift'       => $data['shift'],
            'pattern'     => $data['pattern'],
            'posMapping'  => $data['posMapping'],
        ]);
    }
}
