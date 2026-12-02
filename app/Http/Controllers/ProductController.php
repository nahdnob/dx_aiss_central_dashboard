<?php

namespace App\Http\Controllers;

use App\Models\ProductSummary;
use App\Models\ProductIn;
use App\Services\Production\ProductStatsService;
use App\Services\Production\SummaryService;

use Illuminate\Http\Request;

/**
 * Halaman produksi: kartu statistik, summary per part number, log product in.
 * Tiap bagian punya endpoint partial untuk auto-refresh (no-store cache).
 */
class ProductController extends Controller
{
    public function __construct(
        private SummaryService $summaryService,     // product_summaries
        private ProductStatsService $statsService,  // part number terakhir & WIP
    ) {}

    /**
     * Halaman lengkap.
     */
    public function index(Request $request)
    {
        return view('products.index', [
            ...$this->statsData(),
            ...$this->summaryData(),
            ...$this->logData($request),
        ]);
    }

    /** Partial kartu statistik */
    public function stats()
    {
        return response()
            ->view('products.partials.stats', $this->statsData())
            ->header('Cache-Control', 'no-store');
    }

    /**
     * Semua bagian halaman Production dalam satu request (dipakai auto-refresh
     * mode "slots"), supaya polling cukup 1 request, bukan 3.
     */
    public function live(Request $request)
    {
        return response()
            ->json([
                'stats'   => view('products.partials.stats', $this->statsData())->render(),
                'summary' => view('products.partials.summary', $this->summaryData())->render(),
                'log'     => view('products.partials.log', $this->logData($request))->render(),
            ])
            ->header('Cache-Control', 'no-store');
    }

    /* =====================================================================
     |  DATA
     * ===================================================================== */

    /**
     * Statistik line terpilih.
     */
    private function statsData(): array
    {
        return $this->statsService->get(session('selected_line_id'));
    }

    /**
     * Summary per part number + total in / out.
     */
    private function summaryData(): array
    {
        $lineId = session('selected_line_id');

        // 1. Subquery: time_out terakhir dalam range id summary (first_id..last_id)
        $timeOutSub = ProductIn::query()
            ->join('product_outs', 'product_outs.id', '=', 'product_ins.product_out_id')
            ->whereColumn('product_ins.line_id', 'product_summaries.line_id')
            ->whereColumn('product_ins.id', '>=', 'product_summaries.first_id')
            ->whereColumn('product_ins.id', '<=', 'product_summaries.last_id')
            ->selectRaw('MAX(product_outs.time_out)');

        // 2. Summary urut time_in pertama terbaru, 10 per halaman (param page_products)
        $products = ProductSummary::query()->where('line_id', $lineId)
            ->select('product_summaries.*')
            ->addSelect(['last_time_out' => $timeOutSub])
            ->with('firstProductIn:id,part_number,time_in')
            ->orderByDesc(
                ProductIn::query()->select('time_in')
                    ->whereColumn('product_ins.id', 'product_summaries.first_id')
            )
            ->orderByDesc('product_summaries.id')
            ->paginate(10, ['*'], 'page_products')
            ->withPath(route('products.index'))
            ->withQueryString();

        // 3. Total qty & summary yang sedang berjalan (id terakhir)
        $totalIn   = ProductSummary::query()->where('line_id', $lineId)->sum('qty_in');
        $totalOut  = ProductSummary::query()->where('line_id', $lineId)->sum('qty_out');
        $runningId = ProductSummary::query()->where('line_id', $lineId)->max('id');

        return compact('products', 'totalIn', 'totalOut', 'runningId');
    }

    /**
     * Log product_ins + product_out pasangannya, search by part_id.
     */
    private function logData(Request $request): array
    {
        $search = $request->input('search');
        $lineId = session('selected_line_id');

        // 10 per halaman (param page_parts)
        $datas = ProductIn::query()->where('line_id', $lineId)
            ->select('id', 'product_out_id', 'part_id', 'part_number', 'time_in', 'quantity')
            ->with('productOut:id,tag_id,part_number,time_out')
            ->when($search, fn ($q) => $q->where('part_id', 'like', "%{$search}%"))
            ->orderBy('time_in', 'desc')
            ->paginate(10, ['*'], 'page_parts')
            ->withPath(route('products.index'))
            ->withQueryString();

        return compact('datas');
    }
}
