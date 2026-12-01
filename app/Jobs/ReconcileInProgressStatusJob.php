<?php

namespace App\Jobs;

use App\Services\PenugasanService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ReconcileInProgressStatusJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Aman di-retry karena mengevaluasi ulang state terbaru dengan lockForUpdate() secara idempoten.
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
        $newStatus = $penugasanService->reconcileInProgressStatus($this->penugasanId);

        if ($newStatus !== null) {
            Log::info("ReconcileInProgressStatusJob: Penugasan ID {$this->penugasanId} berubah dari IN_PROGRESS ke {$newStatus}.");
        }
    }
}
