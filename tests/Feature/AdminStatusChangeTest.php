<?php

namespace Tests\Feature;

use App\Models\Institusi;
use App\Models\Kategori;
use App\Models\Penugasan;
use App\Models\Pertanyaan;
use App\Models\ResponPenugasan;
use App\Models\Reviewer;
use App\Models\SubmissionTimeline;
use App\Models\User;
use App\Services\PenugasanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminStatusChangeTest extends TestCase
{
    use RefreshDatabase;

    private Penugasan $penugasan;
    private User $rev1User;
    private Pertanyaan $soal;
    private ResponPenugasan $respon;

    protected function setUp(): void
    {
        parent::setUp();

        $peserta = User::create([
            'email' => 'pt@example.test',
            'password' => bcrypt('password123'),
            'role' => 'PESERTA',
            'status' => 'ACTIVE',
            'email_verified_at' => now(),
        ]);
        $this->rev1User = User::create([
            'email' => 'r1@example.test',
            'password' => bcrypt('password123'),
            'role' => 'REVIEWER',
            'status' => 'ACTIVE',
        ]);
        $r1 = Reviewer::create([
            'user_id' => $this->rev1User->id,
            'nama_lengkap' => 'Penilai Satu',
            'nip' => '1',
        ]);

        $institusi = Institusi::create([
            'id' => (string) Str::uuid(),
            'nama_institusi' => 'Universitas Uji',
            'jenis_institusi' => 'PTN',
        ]);

        $kategori = Kategori::create(['nama_kategori' => 'A. Patriotisme Kebijakan']);
        $this->soal = Pertanyaan::create([
            'category_id' => $kategori->id,
            'kode_pertanyaan' => 'A.1',
            'teks_pertanyaan' => 'Kebijakan Bela Negara',
            'tipe' => 'pilihan_ganda',
        ]);

        $this->penugasan = Penugasan::create([
            'user_id' => $peserta->id,
            'institution_id' => $institusi->id,
            'tahun_periode' => 2026,
            'status' => 'GRADED',
            'nama_pic' => 'PIC',
            'no_hp_pic' => '08123456789',
            'reviewer_1_id' => $r1->id,
            'total_skor_akhir' => 80,
            'catatan_penilaian' => json_encode([
                'r1' => str_repeat('Executive summary awal yang salah. ', 2),
                'r2' => null,
                'r3' => null,
                'finalized_by' => 'r1',
            ]),
        ]);

        $this->respon = ResponPenugasan::create([
            'penugasan_id' => $this->penugasan->id,
            'pertanyaan_id' => $this->soal->id,
            'skor_sistem' => 3,
            'skor_validasi_reviewer' => ['r1' => 4, 'r2' => null, 'r3' => null],
            'note_reviewer' => ['r1' => 'Catatan indikator reviewer satu yang sudah lengkap.', 'r2' => null, 'r3' => null],
        ]);
    }

    public function test_rollback_graded_ke_in_progress_mereset_executive_summary_dan_membuka_reviewer(): void
    {
        SubmissionTimeline::create([
            'tahun_periode' => '2026',
            'opens_at' => Carbon::now()->subMonth(),
            'closes_at' => Carbon::now()->subDay(),
            'results_published_at' => Carbon::now()->addMonth(),
            'is_locked' => false,
        ]);

        $service = app(PenugasanService::class);

        // Opsi yang tampil pada GRADED (setelah closes_at, sebelum publish, ada skor reviewer): hanya IN_PROGRESS & FINALIZED
        $this->assertSame(['IN_PROGRESS', 'FINALIZED'], array_keys($service->getAllowedStatusOptions($this->penugasan)));
        $this->assertSame(['IN_PROGRESS'], array_keys($service->getAllowedStatusOptions($this->penugasan, false, ['GRADED', 'IN_PROGRESS', 'SUBMITTED'])));

        $updated = $service->changeStatusSafely($this->penugasan->id, 'IN_PROGRESS');

        $this->assertSame('IN_PROGRESS', $updated->status);
        $this->assertNull($updated->catatan_penilaian);

        // Reviewer bisa kembali menyimpan skor & memfinalisasi ulang tanpa terkena lock 409
        $this->actingAs($this->rev1User, 'sanctum')
            ->postJson("/api/penugasan/reviewer/tasks/{$this->penugasan->id}/save-scores", [
                'scores' => [$this->soal->id => 5],
                'notes' => [$this->soal->id => 'Catatan perbaikan dari reviewer satu yang sudah lengkap.'],
            ])
            ->assertOk();

        $this->actingAs($this->rev1User, 'sanctum')
            ->postJson("/api/penugasan/reviewer/tasks/{$this->penugasan->id}/finalize", [
                'catatan_penilaian' => str_repeat('Executive summary baru hasil perbaikan. ', 2),
            ])
            ->assertOk();

        $this->assertSame('GRADED', $this->penugasan->fresh()->status);
    }

    public function test_submitted_dan_in_progress_konsisten_dengan_keberadaan_skor_reviewer(): void
    {
        SubmissionTimeline::create([
            'tahun_periode' => '2026',
            'opens_at' => Carbon::now()->subMonth(),
            'closes_at' => Carbon::now()->subDay(),
            'results_published_at' => Carbon::now()->addMonth(),
            'is_locked' => false,
        ]);

        $service = app(PenugasanService::class);

        // Sudah ada skor reviewer -> tidak boleh ke SUBMITTED (harus IN_PROGRESS)
        try {
            $service->changeStatusSafely($this->penugasan->id, 'SUBMITTED');
            $this->fail('Seharusnya ditolak karena sudah ada skor reviewer.');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('IN_PROGRESS', $e->getMessage());
        }

        // Hapus skor reviewer -> opsi rollback hanya SUBMITTED, tidak boleh IN_PROGRESS
        $this->respon->update(['skor_validasi_reviewer' => ['r1' => null, 'r2' => null, 'r3' => null]]);

        $this->assertSame(['SUBMITTED'], array_keys($service->getAllowedStatusOptions($this->penugasan, false, ['GRADED', 'IN_PROGRESS', 'SUBMITTED'])));

        try {
            $service->changeStatusSafely($this->penugasan->id, 'IN_PROGRESS');
            $this->fail('Seharusnya ditolak karena belum ada skor reviewer.');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('SUBMITTED', $e->getMessage());
        }

        $updated = $service->changeStatusSafely($this->penugasan->id, 'SUBMITTED');
        $this->assertSame('SUBMITTED', $updated->status);
        $this->assertNull($updated->catatan_penilaian);
    }

    public function test_opsi_dan_perubahan_setelah_melewati_results_published_at(): void
    {
        $now = Carbon::parse('2026-12-04 12:00:00');
        Carbon::setTestNow($now);

        $timeline = SubmissionTimeline::create([
            'tahun_periode' => '2026',
            'opens_at' => $now->copy()->subMonths(2),
            'closes_at' => $now->copy()->subMonth(),
            'results_published_at' => $now->copy(), // tepat pada jam pengumuman (>=)
            'is_locked' => false,
        ]);

        $service = app(PenugasanService::class);

        // GRADED setelah publish: tidak boleh rollback ke IN_PROGRESS/SUBMITTED/ACTIVE/UNVERIFIED, hanya boleh maju ke FINALIZED
        $this->assertSame(['FINALIZED'], array_keys($service->getAllowedStatusOptions($this->penugasan)));
        $this->assertSame([], $service->getAllowedStatusOptions($this->penugasan, false, ['GRADED', 'IN_PROGRESS', 'SUBMITTED']));
        $this->assertSame([], $service->getAllowedCreateStatusOptions('2026'));

        try {
            $service->changeStatusSafely($this->penugasan->id, 'IN_PROGRESS');
            $this->fail('Seharusnya ditolak karena results_published_at sudah tiba.');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('results_published_at', $e->getMessage());
        }

        // FINALIZED setelah publish: boleh maju ke PUBLISHED atau kembali ke GRADED (belum tampil ke peserta)
        $this->penugasan->forceFill(['status' => 'FINALIZED'])->saveQuietly();
        $this->assertSame(['GRADED', 'PUBLISHED'], array_keys($service->getAllowedStatusOptions($this->penugasan)));
        $this->assertSame('PUBLISHED', $service->changeStatusSafely($this->penugasan->id, 'PUBLISHED')->status);

        // PUBLISHED setelah publish: terkunci total (0 opsi perubahan; includeCurrent hanya PUBLISHED)
        $published = $this->penugasan->fresh();
        $this->assertSame([], $service->getAllowedStatusOptions($published));
        $this->assertSame(['PUBLISHED'], array_keys($service->getAllowedStatusOptions($published, true)));

        // Jika admin memundurkan results_published_at ke masa depan, rollback kembali tersedia
        $timeline->update(['results_published_at' => $now->copy()->addWeek()]);
        $this->assertSame(['IN_PROGRESS', 'GRADED', 'FINALIZED'], array_keys($service->getAllowedStatusOptions($published)));

        Carbon::setTestNow();
    }

    public function test_rollback_ke_active_dan_unverified_mengikuti_timeline_dan_skor_reviewer(): void
    {
        $timeline = SubmissionTimeline::create([
            'tahun_periode' => '2026',
            'opens_at' => Carbon::now()->subMonth(),
            'closes_at' => Carbon::now()->addWeek(),
            'results_published_at' => Carbon::now()->addMonth(),
            'is_locked' => false,
        ]);

        $service = app(PenugasanService::class);

        // Meskipun closes_at masih buka, GRADED dengan skor reviewer TIDAK boleh kembali ke ACTIVE atau UNVERIFIED
        $this->assertArrayNotHasKey('ACTIVE', $service->getAllowedStatusOptions($this->penugasan));
        $this->assertArrayNotHasKey('UNVERIFIED', $service->getAllowedStatusOptions($this->penugasan));

        // Ubah menjadi SUBMITTED tanpa skor reviewer & tanpa summary
        $this->respon->update(['skor_validasi_reviewer' => null, 'note_reviewer' => null]);
        $this->penugasan->forceFill(['status' => 'SUBMITTED', 'catatan_penilaian' => null])->saveQuietly();

        // Saat closes_at masih buka -> ACTIVE tersedia (UNVERIFIED tetap tidak karena sudah SUBMITTED)
        $this->assertSame(['ACTIVE'], array_keys($service->getAllowedStatusOptions($this->penugasan)));

        // Saat closes_at sudah lewat -> ACTIVE hilang & ditolak
        $timeline->update(['closes_at' => Carbon::now()->subMinute()]);
        $this->assertSame([], $service->getAllowedStatusOptions($this->penugasan));

        try {
            $service->changeStatusSafely($this->penugasan->id, 'ACTIVE');
            $this->fail('Seharusnya ditolak karena closes_at sudah lewat.');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('ACTIVE', $e->getMessage());
        }

        // Saat dikunci admin (is_locked = true) meski closes_at di masa depan -> ACTIVE hilang
        $timeline->update(['closes_at' => Carbon::now()->addWeek(), 'is_locked' => true]);
        $this->assertSame([], $service->getAllowedStatusOptions($this->penugasan));

        // Buka kembali -> SUBMITTED -> ACTIVE -> UNVERIFIED diizinkan
        $timeline->update(['is_locked' => false]);
        $active = $service->changeStatusSafely($this->penugasan->id, 'ACTIVE');
        $this->assertSame('ACTIVE', $active->status);
        $this->assertSame(['UNVERIFIED', 'SUBMITTED'], array_keys($service->getAllowedStatusOptions($active)));
        $this->assertSame('UNVERIFIED', $service->changeStatusSafely($active->id, 'UNVERIFIED')->status);
    }

    public function test_sebelum_opens_at_dan_loncat_status_ilegal_ditolak(): void
    {
        $timeline = SubmissionTimeline::create([
            'tahun_periode' => '2026',
            'opens_at' => Carbon::now()->addDay(),
            'closes_at' => Carbon::now()->addMonth(),
            'results_published_at' => Carbon::now()->addMonths(2),
            'is_locked' => false,
        ]);

        $service = app(PenugasanService::class);
        $this->assertSame(['UNVERIFIED'], array_keys($service->getAllowedCreateStatusOptions('2026')));

        $this->respon->update(['skor_validasi_reviewer' => null]);
        $this->penugasan->forceFill(['status' => 'UNVERIFIED', 'catatan_penilaian' => null])->saveQuietly();
        $this->assertSame([], $service->getAllowedStatusOptions($this->penugasan));

        // Setelah opens_at -> UNVERIFIED hanya boleh ke ACTIVE (tidak boleh loncat ke SUBMITTED/GRADED)
        $timeline->update(['opens_at' => Carbon::now()->subDay()]);
        $this->assertSame(['ACTIVE'], array_keys($service->getAllowedStatusOptions($this->penugasan)));

        // IN_PROGRESS dengan executive summary hanya boleh ke GRADED (tidak boleh loncat langsung ke FINALIZED)
        $this->respon->update(['skor_validasi_reviewer' => ['r1' => 4, 'r2' => null, 'r3' => null]]);
        $this->penugasan->forceFill([
            'status' => 'IN_PROGRESS',
            'catatan_penilaian' => json_encode(['r1' => str_repeat('Summary lengkap. ', 4)]),
            'total_skor_akhir' => 80,
        ])->saveQuietly();
        $this->assertSame(['GRADED'], array_keys($service->getAllowedStatusOptions($this->penugasan)));

        // IN_PROGRESS tanpa executive summary -> tidak boleh ke GRADED
        $this->penugasan->forceFill(['catatan_penilaian' => null])->saveQuietly();
        $this->assertSame([], $service->getAllowedStatusOptions($this->penugasan));

        // FINALIZED sebelum results_published_at -> tidak boleh ke PUBLISHED
        $this->penugasan->forceFill(['status' => 'FINALIZED'])->saveQuietly();
        $this->assertArrayNotHasKey('PUBLISHED', $service->getAllowedStatusOptions($this->penugasan));
    }

    public function test_rollback_finalized_ke_graded_tetap_mempertahankan_executive_summary(): void
    {
        SubmissionTimeline::create([
            'tahun_periode' => '2026',
            'opens_at' => Carbon::now()->subMonth(),
            'closes_at' => Carbon::now()->subDay(),
            'results_published_at' => Carbon::now()->addWeek(),
            'is_locked' => false,
        ]);

        $this->penugasan->forceFill(['status' => 'FINALIZED'])->saveQuietly();

        $updated = app(PenugasanService::class)->changeStatusSafely($this->penugasan->id, 'GRADED');

        $this->assertSame('GRADED', $updated->status);
        $this->assertNotNull($updated->catatan_penilaian);
        $this->assertSame('r1', app(PenugasanService::class)->resolveFinalizerKey($updated));
    }
}
