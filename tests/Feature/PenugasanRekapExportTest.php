<?php

namespace Tests\Feature;

use App\Filament\Resources\Penugasans\Pages\ListPenugasans;
use App\Http\Controllers\PenugasanRekapExportController;
use App\Models\Institusi;
use App\Models\Kategori;
use App\Models\OpsiJawaban;
use App\Models\Penugasan;
use App\Models\Pertanyaan;
use App\Models\ResponPenugasan;
use App\Models\Reviewer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class PenugasanRekapExportTest extends TestCase
{
    use RefreshDatabase;

    private function createAdmin(): User
    {
        return User::create([
            'email' => 'admin-rekap-export@example.test',
            'password' => bcrypt('password123'),
            'role' => 'ADMIN',
            'status' => 'ACTIVE',
            'email_verified_at' => now(),
        ]);
    }

    private function createPeserta(string $email): User
    {
        return User::create([
            'email' => $email,
            'password' => bcrypt('password123'),
            'role' => 'PESERTA',
            'status' => 'ACTIVE',
            'email_verified_at' => now(),
        ]);
    }

    public function test_non_admin_cannot_access_rekap_export_endpoints(): void
    {
        $peserta = $this->createPeserta('peserta-rekap-blocked@example.test');

        $this->actingAs($peserta)
            ->getJson(route('admin.penugasan.rekap-export.meta'))
            ->assertStatus(403);

        $this->actingAs($peserta)
            ->getJson(route('admin.penugasan.rekap-export.chunk'))
            ->assertStatus(403);
    }

    public function test_meta_returns_chunk_config_and_naturally_sorted_rubrik_questions(): void
    {
        $admin = $this->createAdmin();
        $peserta = $this->createPeserta('pt-meta@example.test');
        $institusi = Institusi::create([
            'id' => (string) Str::uuid(),
            'nama_institusi' => 'Universitas Rekap Test',
            'jenis_institusi' => 'PTN',
        ]);

        Penugasan::create([
            'user_id' => $peserta->id,
            'institution_id' => $institusi->id,
            'tahun_periode' => 2026,
            'status' => 'SUBMITTED',
            'nama_pic' => 'PIC Test',
            'no_hp_pic' => '08123456789',
        ]);

        $katA = Kategori::create(['nama_kategori' => 'A. VARIABEL PATRIOTISME KEBIJAKAN']);
        $katB = Kategori::create(['nama_kategori' => 'B. VARIABEL PATRIOTISME KELEMBAGAAN']);
        Pertanyaan::create([
            'category_id' => $katB->id,
            'kode_pertanyaan' => 'B.10',
            'teks_pertanyaan' => 'Pertanyaan B10',
            'tipe' => 'isian_singkat',
        ]);
        Pertanyaan::create([
            'category_id' => $katB->id,
            'kode_pertanyaan' => 'B.2',
            'teks_pertanyaan' => 'Pertanyaan B2',
            'tipe' => 'isian_singkat',
        ]);
        Pertanyaan::create([
            'category_id' => $katA->id,
            'kode_pertanyaan' => 'A.1',
            'teks_pertanyaan' => 'Pertanyaan A1',
            'tipe' => 'pilihan_ganda',
        ]);

        $response = $this->actingAs($admin)
            ->getJson(route('admin.penugasan.rekap-export.meta'));

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.chunk_size', PenugasanRekapExportController::DEFAULT_CHUNK_SIZE)
            ->assertJsonPath('data.category_weights.A', 20)
            ->assertJsonPath('data.category_weights.B', 30)
            ->assertJsonPath('data.category_weights.C', 50);

        $codes = collect($response->json('data.rubrik_questions'))->pluck('kode_pertanyaan')->all();
        $this->assertSame(['A.1', 'B.2', 'B.10'], $codes);
    }

    public function test_chunk_returns_lean_responses_with_scores_notes_and_jawaban_peserta(): void
    {
        $admin = $this->createAdmin();
        $peserta = $this->createPeserta('pt-chunk@example.test');
        $revUser1 = User::create([
            'email' => 'rev1-rekap@example.test',
            'password' => bcrypt('password123'),
            'role' => 'REVIEWER',
            'status' => 'ACTIVE',
        ]);
        $revUser2 = User::create([
            'email' => 'rev2-rekap@example.test',
            'password' => bcrypt('password123'),
            'role' => 'REVIEWER',
            'status' => 'ACTIVE',
        ]);
        $r1 = Reviewer::create(['user_id' => $revUser1->id, 'nama_lengkap' => 'Reviewer Satu', 'nip' => '101']);
        $r2 = Reviewer::create(['user_id' => $revUser2->id, 'nama_lengkap' => 'Reviewer Dua', 'nip' => '102']);

        $institusi = Institusi::create([
            'id' => (string) Str::uuid(),
            'nama_institusi' => 'Institut Teknologi Rekap',
            'jenis_institusi' => 'PTS',
        ]);

        $penugasan = Penugasan::create([
            'user_id' => $peserta->id,
            'institution_id' => $institusi->id,
            'tahun_periode' => 2026,
            'status' => 'SUBMITTED',
            'nama_pic' => 'PIC Rekap',
            'no_hp_pic' => '0899999999',
            'reviewer_1_id' => $r1->id,
            'reviewer_2_id' => $r2->id,
            'nilai_reviewer_1' => 16.00,
            'nilai_reviewer_2' => 20.00,
            'total_skor_sistem' => 20.00,
        ]);

        $katA = Kategori::create(['nama_kategori' => 'A. VARIABEL PATRIOTISME KEBIJAKAN']);
        $qA1 = Pertanyaan::create([
            'category_id' => $katA->id,
            'kode_pertanyaan' => 'A.1',
            'teks_pertanyaan' => 'Kebijakan Bela Negara',
            'tipe' => 'pilihan_ganda',
        ]);
        $qA2 = Pertanyaan::create([
            'category_id' => $katA->id,
            'kode_pertanyaan' => 'A.2',
            'teks_pertanyaan' => 'Jumlah Kegiatan',
            'tipe' => 'isian_singkat',
        ]);

        $opsi = OpsiJawaban::create([
            'pertanyaan_id' => $qA1->id,
            'opsi_jawaban' => '5',
            'value' => 5,
            'keterangan' => 'Ada kebijakan lengkap',
        ]);

        ResponPenugasan::create([
            'penugasan_id' => $penugasan->id,
            'pertanyaan_id' => $qA1->id,
            'jawaban_id' => $opsi->id,
            'skor_sistem' => 5,
            'skor_validasi_reviewer' => ['r1' => 0, 'r2' => 4],
            'note_reviewer' => ['r1' => 'Catatan R1', 'r2' => 'Catatan R2'],
        ]);

        ResponPenugasan::create([
            'penugasan_id' => $penugasan->id,
            'pertanyaan_id' => $qA2->id,
            'jawaban_teks' => ['raw_input' => '12'],
            'skor_sistem' => 4,
            'skor_validasi_reviewer' => ['r1' => 5],
            'note_reviewer' => ['r2' => 'Ada catatan tapi skor R2 kosong'],
        ]);

        $res = $this->actingAs($admin)
            ->getJson(route('admin.penugasan.rekap-export.chunk', [
                'tahun_periode' => 2026,
                'status' => 'SUBMITTED',
                'limit' => 500,
            ]));

        $res->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.has_more', false)
            ->assertJsonCount(1, 'data.items');

        $item = $res->json('data.items.0');
        $this->assertSame('Institut Teknologi Rekap', $item['nama_institusi']);
        $this->assertSame('Reviewer Satu', $item['nama_reviewer_1']);
        $this->assertSame('Reviewer Dua', $item['nama_reviewer_2']);
        $this->assertEquals(16.0, $item['db_nilai_r1']);
        $this->assertEquals(20.0, $item['db_nilai_r2']);

        $resp1 = $item['responses'][(string) $qA1->id];
        $this->assertSame('Ada kebijakan lengkap', $resp1['jp']);
        $this->assertEquals(0, $resp1['r1']); // 0 harus tetap 0, bukan null!
        $this->assertEquals(4, $resp1['r2']);
        $this->assertSame('Catatan R1', $resp1['c1']);
        $this->assertSame('Catatan R2', $resp1['c2']);

        $resp2 = $item['responses'][(string) $qA2->id];
        $this->assertSame('12', $resp2['jp']);
        $this->assertEquals(5, $resp2['r1']);
        $this->assertNull($resp2['r2']);
        $this->assertSame('Ada catatan tapi skor R2 kosong', $resp2['c2']);
    }

    public function test_chunk_endpoint_enforces_per_second_rate_limit(): void
    {
        $admin = $this->createAdmin();
        RateLimiter::clear('penugasan-rekap-export:' . $admin->id);

        for ($i = 0; $i < PenugasanRekapExportController::MAX_REQUESTS_PER_SECOND; $i++) {
            $this->actingAs($admin)
                ->getJson(route('admin.penugasan.rekap-export.chunk'))
                ->assertOk();
        }

        $this->actingAs($admin)
            ->getJson(route('admin.penugasan.rekap-export.chunk'))
            ->assertStatus(429)
            ->assertJsonPath('success', false);
    }

    public function test_selected_ids_post_filter_and_bulk_action_export_only_selected_rows(): void
    {
        $admin = $this->createAdmin();
        $pUser1 = $this->createPeserta('pt-sel-1@example.test');
        $pUser2 = $this->createPeserta('pt-sel-2@example.test');
        $pUser3 = $this->createPeserta('pt-sel-3@example.test');

        $inst1 = Institusi::create(['id' => (string) Str::uuid(), 'nama_institusi' => 'PT Terpilih 1', 'jenis_institusi' => 'PTN']);
        $inst2 = Institusi::create(['id' => (string) Str::uuid(), 'nama_institusi' => 'PT Tidak Dipilih', 'jenis_institusi' => 'PTN']);
        $inst3 = Institusi::create(['id' => (string) Str::uuid(), 'nama_institusi' => 'PT Terpilih 3', 'jenis_institusi' => 'PTS']);

        $pen1 = Penugasan::create(['user_id' => $pUser1->id, 'institution_id' => $inst1->id, 'tahun_periode' => 2026, 'status' => 'SUBMITTED', 'nama_pic' => 'P1', 'no_hp_pic' => '081']);
        $pen2 = Penugasan::create(['user_id' => $pUser2->id, 'institution_id' => $inst2->id, 'tahun_periode' => 2026, 'status' => 'SUBMITTED', 'nama_pic' => 'P2', 'no_hp_pic' => '082']);
        $pen3 = Penugasan::create(['user_id' => $pUser3->id, 'institution_id' => $inst3->id, 'tahun_periode' => 2026, 'status' => 'SUBMITTED', 'nama_pic' => 'P3', 'no_hp_pic' => '083']);

        RateLimiter::clear('penugasan-rekap-export:' . $admin->id);

        $this->actingAs($admin)
            ->postJson(route('admin.penugasan.rekap-export.meta'), ['ids' => [$pen1->id, $pen3->id]])
            ->assertOk()
            ->assertJsonPath('data.total', 2);

        $chunkRes = $this->actingAs($admin)
            ->postJson(route('admin.penugasan.rekap-export.chunk'), ['ids' => [$pen1->id, $pen3->id]])
            ->assertOk()
            ->assertJsonCount(2, 'data.items');

        $returnedIds = collect($chunkRes->json('data.items'))->pluck('penugasan_id')->all();
        $this->assertSame([$pen1->id, $pen3->id], $returnedIds);

        Livewire::actingAs($admin)
            ->test(ListPenugasans::class)
            ->callTableBulkAction('export_rekap_gabungan_selected', [$pen1, $pen3])
            ->assertDispatched('penugasan-rekap:start-export', function (string $event, array $params) use ($pen1, $pen3): bool {
                return ($params['filters']['ids'] ?? []) === [$pen1->id, $pen3->id];
            })
            ->selectTableRecords([$pen1->id, $pen3->id])
            ->callAction('export_rekap_gabungan')
            ->assertDispatched('penugasan-rekap:start-export', function (string $event, array $params) use ($pen1, $pen3): bool {
                return ($params['filters']['ids'] ?? []) === [$pen1->id, $pen3->id];
            });
    }
}
