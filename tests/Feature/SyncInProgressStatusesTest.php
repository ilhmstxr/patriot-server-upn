<?php

namespace Tests\Feature;

use App\Jobs\ReconcileInProgressStatusJob;
use App\Models\Kategori;
use App\Models\Penugasan;
use App\Models\Pertanyaan;
use App\Models\ResponPenugasan;
use App\Models\SubmissionTimeline;
use App\Services\PenugasanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class SyncInProgressStatusesTest extends TestCase
{
    use RefreshDatabase;

    private Pertanyaan $soal;

    protected function setUp(): void
    {
        parent::setUp();

        $kategori = Kategori::create(['nama_kategori' => 'A. Patriotisme Kebijakan']);
        $this->soal = Pertanyaan::create([
            'category_id' => $kategori->id,
            'kode_pertanyaan' => 'A.1',
            'teks_pertanyaan' => 'Kebijakan Bela Negara',
            'tipe' => 'pilihan_ganda',
        ]);
    }

    public function test_command_queues_fifo_jobs_for_each_case_without_touching_valid_in_progress(): void
    {
        SubmissionTimeline::create([
            'tahun_periode' => '2026',
            'opens_at' => Carbon::now()->subMonths(2),
            'closes_at' => Carbon::now()->subDay(),
            'is_locked' => false,
        ]);
        SubmissionTimeline::create([
            'tahun_periode' => '2027',
            'opens_at' => Carbon::now()->subDay(),
            'closes_at' => Carbon::now()->addMonth(),
            'is_locked' => false,
        ]);

        $withSummary = Penugasan::factory()->create([
            'tahun_periode' => '2026',
            'status' => 'IN_PROGRESS',
            'catatan_penilaian' => json_encode(['r1' => str_repeat('Summary lengkap. ', 4)]),
        ]);

        $withReviewerScore = Penugasan::factory()->create([
            'tahun_periode' => '2026',
            'status' => 'IN_PROGRESS',
            'catatan_penilaian' => null,
        ]);
        ResponPenugasan::create([
            'penugasan_id' => $withReviewerScore->id,
            'pertanyaan_id' => $this->soal->id,
            'skor_sistem' => 3,
            'skor_validasi_reviewer' => ['r1' => 4, 'r2' => null, 'r3' => null],
        ]);

        $noScoreClosed = Penugasan::factory()->create([
            'tahun_periode' => '2026',
            'status' => 'IN_PROGRESS',
            'catatan_penilaian' => null,
        ]);

        $noScoreOpen = Penugasan::factory()->create([
            'tahun_periode' => '2027',
            'status' => 'IN_PROGRESS',
            'catatan_penilaian' => null,
        ]);

        Queue::fake();

        $this->artisan('app:sync-in-progress-statuses')->assertExitCode(0);

        Queue::assertPushedOn('penilaian', ReconcileInProgressStatusJob::class, fn ($job) => $job->penugasanId === $withSummary->id);
        Queue::assertPushedOn('penilaian', ReconcileInProgressStatusJob::class, fn ($job) => $job->penugasanId === $noScoreClosed->id);
        Queue::assertPushedOn('penilaian', ReconcileInProgressStatusJob::class, fn ($job) => $job->penugasanId === $noScoreOpen->id);
        Queue::assertNotPushed(ReconcileInProgressStatusJob::class, fn ($job) => $job->penugasanId === $withReviewerScore->id);
    }

    public function test_command_reconciles_all_in_progress_cases_automatically(): void
    {
        SubmissionTimeline::create([
            'tahun_periode' => '2026',
            'opens_at' => Carbon::now()->subMonths(2),
            'closes_at' => Carbon::now()->subDay(),
            'is_locked' => false,
        ]);
        SubmissionTimeline::create([
            'tahun_periode' => '2027',
            'opens_at' => Carbon::now()->subDay(),
            'closes_at' => Carbon::now()->addMonth(),
            'is_locked' => false,
        ]);

        // 1. Punya executive summary -> GRADED + finalized_by
        $withSummary = Penugasan::factory()->create([
            'tahun_periode' => '2026',
            'status' => 'IN_PROGRESS',
            'catatan_penilaian' => json_encode(['r2' => str_repeat('Summary reviewer dua. ', 3)]),
        ]);

        // 2. Tidak ada summary, sudah ada skor reviewer -> tetap IN_PROGRESS
        $withReviewerScore = Penugasan::factory()->create([
            'tahun_periode' => '2026',
            'status' => 'IN_PROGRESS',
            'catatan_penilaian' => null,
        ]);
        ResponPenugasan::create([
            'penugasan_id' => $withReviewerScore->id,
            'pertanyaan_id' => $this->soal->id,
            'skor_sistem' => 3,
            'skor_validasi_reviewer' => ['r1' => 4, 'r2' => null, 'r3' => null],
        ]);

        // 3. Tidak ada summary, belum ada skor reviewer, timeline tutup -> SUBMITTED
        $noScoreClosed = Penugasan::factory()->create([
            'tahun_periode' => '2026',
            'status' => 'IN_PROGRESS',
            'catatan_penilaian' => null,
        ]);

        // 4. Tidak ada summary, belum ada skor reviewer, timeline masih buka -> ACTIVE
        $noScoreOpen = Penugasan::factory()->create([
            'tahun_periode' => '2027',
            'status' => 'IN_PROGRESS',
            'catatan_penilaian' => null,
        ]);

        $this->artisan('app:sync-in-progress-statuses')->assertExitCode(0);

        $freshSummary = $withSummary->fresh();
        $this->assertSame('GRADED', $freshSummary->status);
        $this->assertSame('r2', app(PenugasanService::class)->resolveFinalizerKey($freshSummary));

        $this->assertSame('IN_PROGRESS', $withReviewerScore->fresh()->status);
        $this->assertSame('SUBMITTED', $noScoreClosed->fresh()->status);
        $this->assertSame('ACTIVE', $noScoreOpen->fresh()->status);
    }

    public function test_dry_run_does_not_modify_database_or_dispatch_jobs(): void
    {
        $withSummary = Penugasan::factory()->create([
            'tahun_periode' => '2026',
            'status' => 'IN_PROGRESS',
            'catatan_penilaian' => json_encode(['r1' => str_repeat('Summary lengkap. ', 4)]),
        ]);

        Queue::fake();

        $this->artisan('app:sync-in-progress-statuses --dry-run')->assertExitCode(0);

        Queue::assertNothingPushed();
        $this->assertSame('IN_PROGRESS', $withSummary->fresh()->status);
    }
}
