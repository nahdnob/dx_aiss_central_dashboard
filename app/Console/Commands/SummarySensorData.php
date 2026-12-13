<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

use App\Services\Sensor\SensorSummaryService;

/**
 * Command sensor:summary-data → jalankan SensorSummaryService.
 * Update avg / max / min sensor_summaries. Jadwal: tiap menit.
 */
class SummarySensorData extends Command
{
    protected $signature = 'sensor:summary-data';

    protected $description = 'Summarize sensor data automatically';

    public function __construct(
        private SensorSummaryService $service
    ) {
        parent::__construct();
    }

    public function handle()
    {
        Log::info('[COMMAND][SENSOR][START] summary-data');

        try {

            // 1. Run service
            $this->service->run();

            $this->info('Sensor data summarized successfully.');
            Log::info('[COMMAND][SENSOR][SUCCESS] summary-data');

            return Command::SUCCESS;

        } catch (\Throwable $e) {

            // 2. Error → log & trace
            Log::error('[COMMAND][SENSOR][FAILED]', [
                'message' => $e->getMessage(),
                'file'    => $e->getFile(),
                'line'    => $e->getLine(),
                'trace'   => $e->getTraceAsString(),
            ]);

            $this->error('Failed to summarize sensor data.');

            return Command::FAILURE;
        }
    }
}
