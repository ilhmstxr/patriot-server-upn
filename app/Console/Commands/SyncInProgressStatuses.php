<?php

namespace App\Console\Commands;

use App\Models\Penugasan;
use App\Services\PenugasanService;
use Illuminate\Console\Command;

class SyncInProgressStatuses extends Command
{
    protected $signature = 'app:sync-in-progress-statuses
                            {--dry-run : Simulasi tanpa mengubah database atau mengirim job ke antrean}';

    protected $description = 'Sinkronisasi sekali jalan untuk penugasan berstatus IN_PROGRESS sesuai kondisi data (via antrean FIFO penilaian)';

    public function handle(PenugasanService $penugasanService): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $records = Penugasan::where('status', 'IN_PROGRESS')->orderBy('id')->get();

        if ($records->isEmpty()) {
            $this->info('Tidak ada data penugasan berstatus IN_PROGRESS.');
            return 0;
        }

        if ($dryRun) {
            $this->warn('[MODE DRY-RUN] Tidak ada perubahan yang disimpan atau job yang dikirim ke antrean.');
        }

        $rows = [];
        $queuedCount = 0;

        foreach ($records as $penugasan) {
            $hasSummary = $penugasanService->hasExecutiveSummary($penugasan);
            $hasReviewerScore = $penugasanService->hasAnyReviewerScore((int) $penugasan->id);
            $targetStatus = $penugasanService->determineInProgressTargetStatus($penugasan);

            if ($targetStatus === 'IN_PROGRESS') {
                $aksi = 'Tetap IN_PROGRESS (sedang dinilai reviewer)';
            } elseif ($dryRun) {
                $aksi = "Akan dikirim ke antrean FIFO -> {$targetStatus}";
            } else {
                $penugasanService->dispatchReconcileInProgressStatus((int) $penugasan->id);
                $queuedCount++;
                $aksi = "Dikirim ke antrean FIFO -> {$targetStatus}";
            }

            $rows[] = [
                $penugasan->id,
                $penugasan->tahun_periode,
                $hasSummary ? 'Ada' : 'Tidak ada',
                $hasReviewerScore ? 'Ada' : 'Tidak ada',
                $targetStatus,
                $aksi,
            ];
        }

        $this->table(
            ['ID', 'Tahun', 'Executive Summary', 'Skor Reviewer', 'Target Status', 'Aksi'],
            $rows
        );

        if (!$dryRun) {
            $this->info("Selesai: {$queuedCount} penugasan dikirim ke antrean FIFO 'penilaian'.");
        }

        return 0;
    }
}
