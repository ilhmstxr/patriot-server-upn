<?php

namespace Tests\Feature;

use App\Filament\Resources\DaftarNilaiResource;
use App\Jobs\PromoteInProgressWithSummaryJob;
use App\Models\Institusi;
use App\Models\Kategori;
use App\Models\Penugasan;
use App\Models\Pertanyaan;
use App\Models\ResponPenugasan;
use App\Models\Reviewer;
use App\Models\User;
use App\Services\PenugasanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReviewerFinalizationFlowTest extends TestCase
{
    use RefreshDatabase;

    private Penugasan $penugasan;
    private User $peserta;
    private User $rev1User;
    private User $rev2User;
    private Pertanyaan $soal;

    protected function setUp(): void
    {
        parent::setUp();

        $this->peserta = User::create([
            'email' => 'pt@example.test', 'password' => bcrypt('password123'),
            'role' => 'PESERTA', 'status' => 'ACTIVE', 'email_verified_at' => now(),
        ]);
        $this->rev1User = User::create([
            'email' => 'r1@example.test', 'password' => bcrypt('password123'),
            'role' => 'REVIEWER', 'status' => 'ACTIVE',
        ]);
        $this->rev2User = User::create([
            'email' => 'r2@example.test', 'password' => bcrypt('password123'),
            'role' => 'REVIEWER', 'status' => 'ACTIVE',
        ]);
        $r1 = Reviewer::create(['user_id' => $this->rev1User->id, 'nama_lengkap' => 'Penilai Satu', 'nip' => '1']);
        $r2 = Reviewer::create(['user_id' => $this->rev2User->id, 'nama_lengkap' => 'Penilai Dua', 'nip' => '2']);

        $institusi = Institusi::create([
            'id' => (string) Str::uuid(), 'nama_institusi' => 'Universitas Uji', 'jenis_institusi' => 'PTN',
        ]);

        $kategori = Kategori::create(['nama_kategori' => 'A. Patriotisme Kebijakan']);
        $this->soal = Pertanyaan::create([
            'category_id' => $kategori->id, 'kode_pertanyaan' => 'A.1',
            'teks_pertanyaan' => 'Kebijakan Bela Negara', 'tipe' => 'pilihan_ganda',
        ]);

        $this->penugasan = Penugasan::create([
            'user_id' => $this->peserta->id, 'institution_id' => $institusi->id,
            'tahun_periode' => 2026, 'status' => 'SUBMITTED', 'nama_pic' => 'PIC', 'no_hp_pic' => '08123456789',
            'reviewer_1_id' => $r1->id, 'reviewer_2_id' => $r2->id,
        ]);
        ResponPenugasan::create([
            'penugasan_id' => $this->penugasan->id, 'pertanyaan_id' => $this->soal->id, 'skor_sistem' => 3,
        ]);
    }

    private function simpanSkor(string $key, int $skor): void
    {
        app(PenugasanService::class)->saveReviewerScores(
            $this->penugasan->fresh(), $key,
            [$this->soal->id => $skor],
            [$this->soal->id => "Catatan indikator dari reviewer {$key} sudah lengkap."]
        );
    }

    public function test_skor_pertama_reviewer_mengubah_status_menjadi_in_progress(): void
    {
        $this->simpanSkor('r2', 4);

        $this->assertSame('IN_PROGRESS', $this->penugasan->fresh()->status);
    }

    public function test_satu_reviewer_finalisasi_langsung_graded_dan_mengunci_reviewer_lain(): void
    {
        $this->simpanSkor('r1', 4);
        $this->simpanSkor('r2', 2);

        $summary = str_repeat('Executive summary reviewer dua. ', 3);
        $this->actingAs($this->rev2User, 'sanctum')
            ->postJson("/api/penugasan/reviewer/tasks/{$this->penugasan->id}/finalize", ['catatan_penilaian' => $summary])
            ->assertOk();

        $fresh = $this->penugasan->fresh();
        $this->assertSame('GRADED', $fresh->status);
        $this->assertSame('r2', app(PenugasanService::class)->resolveFinalizerKey($fresh));

        // Reviewer 1 tidak bisa finalisasi lagi
        $this->actingAs($this->rev1User, 'sanctum')
            ->postJson("/api/penugasan/reviewer/tasks/{$this->penugasan->id}/finalize", ['catatan_penilaian' => $summary])
            ->assertStatus(409);

        // ...dan tidak bisa menyimpan skor lagi
        $this->actingAs($this->rev1User, 'sanctum')
            ->postJson("/api/penugasan/reviewer/tasks/{$this->penugasan->id}/save-scores", ['scores' => [$this->soal->id => 5], 'notes' => []])
            ->assertStatus(409);

        $this->assertSame('GRADED', $this->penugasan->fresh()->status);
    }

    public function test_tetapkan_nilai_final_hanya_untuk_graded(): void
    {
        $this->penugasan->forceFill(['status' => 'GRADED', 'total_skor_akhir' => 72.5])->saveQuietly();
        $submitted = $this->penugasan->replicate()->fill(['status' => 'SUBMITTED', 'total_skor_akhir' => 60, 'tahun_periode' => 2025]);
        $submitted->saveQuietly();

        DaftarNilaiResource::tetapkanNilaiFinal(collect([$this->penugasan->fresh(), $submitted->fresh()]));

        $this->assertSame('FINALIZED', $this->penugasan->fresh()->status);
        $this->assertEquals(72.5, $this->penugasan->fresh()->total_skor_akhir);
        $this->assertSame('SUBMITTED', $submitted->fresh()->status);
    }

    public function test_peserta_melihat_nilai_final_dan_summary_finalizer_saat_published(): void
    {
        $this->simpanSkor('r1', 5);
        $this->simpanSkor('r2', 2);
        $this->penugasan->forceFill([
            'status' => 'PUBLISHED',
            'total_skor_akhir' => 81.25,
            'catatan_penilaian' => json_encode([
                'r1' => 'Summary R1 tidak boleh tampil',
                'r2' => 'Summary dari reviewer dua yang klik finalisasi',
                'r3' => null,
                'finalized_by' => 'r2',
            ]),
        ])->saveQuietly();

        $token = $this->peserta->createToken('test')->plainTextToken;
        $res = $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->getJson('/api/penugasan/peserta/hasil')
            ->assertOk();

        $res->assertJsonPath('data.is_published', true);
        $this->assertEquals(81.25, $res->json('data.total_capaian_skor'));
        $res->assertJsonPath('data.catatan_penilaian', 'Summary dari reviewer dua yang klik finalisasi');
        $res->assertJsonPath('data.categories.0.items.0.score', 2);
    }

    public function test_peserta_belum_melihat_nilai_reviewer_sebelum_published(): void
    {
        $this->simpanSkor('r2', 2);
        $this->penugasan->forceFill(['status' => 'FINALIZED', 'total_skor_akhir' => 81.25])->saveQuietly();

        $token = $this->peserta->createToken('test')->plainTextToken;
        $res = $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->getJson('/api/penugasan/peserta/hasil')
            ->assertOk();

        $res->assertJsonPath('data.is_published', false);
        $res->assertJsonPath('data.catatan_penilaian', null);
    }

    public function test_in_progress_dengan_executive_summary_dipromosikan_ke_graded_via_antrean_fifo(): void
    {
        $this->simpanSkor('r1', 4);
        $this->penugasan->forceFill([
            'status' => 'IN_PROGRESS',
            'catatan_penilaian' => json_encode([
                'r1' => str_repeat('Executive summary lama sebelum aturan baru. ', 2),
                'r2' => null,
                'r3' => null,
            ]),
        ])->saveQuietly();

        Queue::fake();

        // Save scores pada data anomali harus memicu antrean FIFO 'penilaian' dan menolak edit (409)
        $this->actingAs($this->rev2User, 'sanctum')
            ->postJson("/api/penugasan/reviewer/tasks/{$this->penugasan->id}/save-scores", [
                'scores' => [$this->soal->id => 3],
                'notes' => [],
            ])
            ->assertStatus(409);

        Queue::assertPushedOn('penilaian', PromoteInProgressWithSummaryJob::class, function ($job) {
            return $job->penugasanId === $this->penugasan->id;
        });
    }

    public function test_job_fifo_mempromosikan_in_progress_dengan_executive_summary_ke_graded(): void
    {
        $this->simpanSkor('r1', 4);
        $this->penugasan->forceFill([
            'status' => 'IN_PROGRESS',
            'catatan_penilaian' => json_encode([
                'r1' => str_repeat('Executive summary lama sebelum aturan baru. ', 2),
                'r2' => null,
                'r3' => null,
            ]),
        ])->saveQuietly();

        PromoteInProgressWithSummaryJob::dispatchSync($this->penugasan->id);

        $fresh = $this->penugasan->fresh();
        $this->assertSame('GRADED', $fresh->status);
        $this->assertSame('r1', app(PenugasanService::class)->resolveFinalizerKey($fresh));
    }

    public function test_in_progress_tanpa_executive_summary_tidak_berubah_menjadi_graded(): void
    {
        $this->simpanSkor('r1', 4);
        $this->penugasan->forceFill([
            'status' => 'IN_PROGRESS',
            'catatan_penilaian' => json_encode(['r1' => null, 'r2' => '', 'r3' => null]),
        ])->saveQuietly();

        PromoteInProgressWithSummaryJob::dispatchSync($this->penugasan->id);

        $this->assertSame('IN_PROGRESS', $this->penugasan->fresh()->status);
    }
}
