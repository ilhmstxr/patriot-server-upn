<?php

namespace App\Jobs;

use App\Services\PenugasanService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class PromoteInProgressWithSummaryJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Aman di-retry karena membaca state terbaru dari database dengan lockForUpdate() dan idempoten.
     */
    public int $tries = 3;

    public int $backoff = 5;

    public int $penugasanId;

    public function __construct(int $penugasanId)
    {
        $this->penugasanId = $penugasanId;
        $this->onQueue('penilaian');
    }

    public function handle(PenugasanService $penugasanService): void
    {
        $promoted = $penugasanService->promoteInProgressWithSummary($this->penugasanId);

        if ($promoted) {
            Log::info("PromoteInProgressWithSummaryJob: Penugasan ID {$this->penugasanId} dipromosikan dari IN_PROGRESS ke GRADED.");
        }
    }
}
