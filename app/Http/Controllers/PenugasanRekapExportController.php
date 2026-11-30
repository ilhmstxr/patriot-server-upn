<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

class PenugasanRekapExportController extends Controller
{
    /**
     * Batas keras jumlah PT per request untuk export Rekap Gabungan.
     * Setiap PT membawa hingga 40 butir detail rubrik + catatan R1/R2, sehingga chunk 20 PT/request
     * x 4 req/detik => maksimal 80 PT/detik agar CPU, RAM, dan koneksi DB server tetap ringan.
     */
    public const DEFAULT_CHUNK_SIZE = 20;
    public const MAX_CHUNK_SIZE = 25;
    public const MAX_REQUESTS_PER_SECOND = 4;
    public const CLIENT_PACING_MS = 260;

    private function checkAdminAccess(): ?JsonResponse
    {
        if (!auth()->check() || strtoupper((string) (auth()->user()->role ?? '')) !== 'ADMIN') {
            return response()->json([
                'success' => false,
                'message' => 'Akses export rekap gabungan hanya tersedia untuk admin.',
            ], 403);
        }

        return null;
    }

    /**
     * Rate limit per admin: maksimal 4 request/detik agar server tidak pernah terkena burst load.
     */
    private function checkRateLimit(Request $request): ?JsonResponse
    {
        $key = 'penugasan-rekap-export:' . ($request->user()?->id ?? $request->ip());

        if (RateLimiter::tooManyAttempts($key, self::MAX_REQUESTS_PER_SECOND)) {
            $retryAfter = max(1, RateLimiter::availableIn($key));

            return response()->json([
                'success' => false,
                'message' => 'Batas permintaan export per detik tercapai. Menunggu jeda otomatis...',
                'retry_after' => $retryAfter,
            ], 429, [
                'Retry-After' => (string) $retryAfter,
                'X-RateLimit-Limit' => (string) self::MAX_REQUESTS_PER_SECOND,
                'X-RateLimit-Remaining' => '0',
            ]);
        }

        RateLimiter::hit($key, 1);

        return null;
    }

    /**
     * GET /admin/api/penugasan/rekap-export-meta
     * Mengirim metadata ringan + daftar pertanyaan rubrik SEKALI SAJA (tidak diulang per chunk).
     */
    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->checkAdminAccess()) {
            return $denied;
        }
        if ($limited = $this->checkRateLimit($request)) {
            return $limited;
        }

        $tahunPeriode = $request->filled('tahun_periode') ? (int) $request->input('tahun_periode') : null;
        $status = $request->filled('status') ? strtoupper(trim((string) $request->input('status'))) : null;
        $search = $request->filled('search') ? trim((string) $request->input('search')) : null;
        $selectedIds = $this->extractFilterIds($request);

        $countQuery = DB::table('penugasans as p')
            ->leftJoin('institusis as i', 'i.id', '=', 'p.institution_id');

        if (!empty($selectedIds)) {
            $countQuery->whereIn('p.id', $selectedIds);
        }
        if ($tahunPeriode !== null) {
            $countQuery->where('p.tahun_periode', $tahunPeriode);
        }
        if ($status !== null && $status !== '') {
            $countQuery->where('p.status', $status);
        }
        if ($search !== null && $search !== '') {
            $countQuery->where('i.nama_institusi', 'like', '%' . $search . '%');
        }

        $total = (int) $countQuery->count('p.id');

        // Ambil daftar pertanyaan & kategori sekali saja, urut alami (A.1..A.5, B.1..B.20, C.1..C.15)
        $questions = DB::table('pertanyaans as q')
            ->join('kategoris as k', 'k.id', '=', 'q.category_id')
            ->select([
                'q.id',
                'q.category_id',
                'k.nama_kategori',
                'q.kode_pertanyaan',
                'q.teks_pertanyaan',
                'q.tipe',
            ])
            ->get()
            ->map(function ($row) {
                $kode = trim((string) ($row->kode_pertanyaan ?? ''));
                $katCode = $this->resolveCategoryLetter($kode, (string) ($row->nama_kategori ?? ''));

                return [
                    'id' => (int) $row->id,
                    'category_id' => (int) $row->category_id,
                    'nama_kategori' => (string) $row->nama_kategori,
                    'kode_pertanyaan' => $kode,
                    'teks_pertanyaan' => (string) $row->teks_pertanyaan,
                    'tipe' => (string) ($row->tipe ?? ''),
                    'kat_code' => $katCode,
                ];
            })
            ->sort(function (array $a, array $b): int {
                $ord = ['A' => 1, 'B' => 2, 'C' => 3];
                $ka = $ord[$a['kat_code']] ?? 9;
                $kb = $ord[$b['kat_code']] ?? 9;
                if ($ka !== $kb) {
                    return $ka <=> $kb;
                }

                $cmp = strnatcasecmp($a['kode_pertanyaan'], $b['kode_pertanyaan']);
                if ($cmp !== 0) {
                    return $cmp;
                }

                return $a['id'] <=> $b['id'];
            })
            ->values()
            ->all();

        return response()->json([
            'success' => true,
            'data' => [
                'total' => $total,
                'chunk_size' => self::DEFAULT_CHUNK_SIZE,
                'max_per_second' => self::DEFAULT_CHUNK_SIZE * self::MAX_REQUESTS_PER_SECOND,
                'delay_ms' => self::CLIENT_PACING_MS,
                'rubrik_questions' => $questions,
                'category_weights' => [
                    'A' => 20,
                    'B' => 30,
                    'C' => 50,
                ],
                'generated_at' => now()->toIso8601String(),
            ],
        ]);
    }

    /**
     * GET /admin/api/penugasan/rekap-export-chunk
     * Keyset pagination O(1) (max 25 PT/request). Hanya 2 query batch ringan per chunk.
     * Seluruh kalkulasi validasi, pewarnaan baris, dan penyusunan 4 sheet Excel diproses di browser.
     */
    public function chunk(Request $request): JsonResponse
    {
        if ($denied = $this->checkAdminAccess()) {
            return $denied;
        }
        if ($limited = $this->checkRateLimit($request)) {
            return $limited;
        }

        $cursor = max(0, (int) $request->input('cursor', 0));
        $limit = min(self::MAX_CHUNK_SIZE, max(1, (int) $request->input('limit', self::DEFAULT_CHUNK_SIZE)));
        $tahunPeriode = $request->filled('tahun_periode') ? (int) $request->input('tahun_periode') : null;
        $status = $request->filled('status') ? strtoupper(trim((string) $request->input('status'))) : null;
        $search = $request->filled('search') ? trim((string) $request->input('search')) : null;
        $selectedIds = $this->extractFilterIds($request);

        // Query 1: Ambil batch penugasan + institusi + nama reviewer
        $query = DB::table('penugasans as p')
            ->leftJoin('institusis as i', 'i.id', '=', 'p.institution_id')
            ->leftJoin('reviewers as r1', 'r1.id', '=', 'p.reviewer_1_id')
            ->leftJoin('reviewers as r2', 'r2.id', '=', 'p.reviewer_2_id')
            ->where('p.id', '>', $cursor);

        if (!empty($selectedIds)) {
            $query->whereIn('p.id', $selectedIds);
        }
        if ($tahunPeriode !== null) {
            $query->where('p.tahun_periode', $tahunPeriode);
        }
        if ($status !== null && $status !== '') {
            $query->where('p.status', $status);
        }
        if ($search !== null && $search !== '') {
            $query->where('i.nama_institusi', 'like', '%' . $search . '%');
        }

        $rows = $query
            ->orderBy('p.id', 'asc')
            ->limit($limit + 1)
            ->select([
                'p.id',
                'p.tahun_periode',
                'p.status',
                'p.nilai_reviewer_1',
                'p.nilai_reviewer_2',
                'p.nilai_rata_rata',
                'p.total_skor_sistem',
                'p.total_skor_akhir',
                'i.nama_institusi',
                'r1.nama_lengkap as nama_reviewer_1',
                'r2.nama_lengkap as nama_reviewer_2',
            ])
            ->get();

        $hasMore = $rows->count() > $limit;
        if ($hasMore) {
            $rows = $rows->slice(0, $limit)->values();
        }

        if ($rows->isEmpty()) {
            return response()->json([
                'success' => true,
                'data' => [
                    'items' => [],
                    'next_cursor' => null,
                    'has_more' => false,
                ],
            ]);
        }

        // Query 2: Batch ambil seluruh respon_penugasans + opsi_jawaban untuk chunk ini saja
        $penugasanIds = $rows->pluck('id')->all();
        $responRows = DB::table('respon_penugasans as rp')
            ->leftJoin('opsi_jawaban as oj', 'oj.id', '=', 'rp.jawaban_id')
            ->whereIn('rp.penugasan_id', $penugasanIds)
            ->select([
                'rp.penugasan_id',
                'rp.pertanyaan_id',
                'rp.jawaban_id',
                'rp.jawaban_teks',
                'oj.keterangan as opsi_keterangan',
                'rp.skor_sistem',
                'rp.skor_validasi_reviewer',
                'rp.note_reviewer',
            ])
            ->get();

        $responsesByPenugasan = [];
        foreach ($responRows as $rp) {
            $pid = (int) $rp->penugasan_id;
            $qid = (int) $rp->pertanyaan_id;

            [$r1, $r2] = $this->extractReviewerPair($rp->skor_validasi_reviewer);
            [$c1, $c2] = $this->extractNotePair($rp->note_reviewer);
            $jawabanPeserta = $this->formatJawabanPeserta($rp->opsi_keterangan, $rp->jawaban_teks);

            $responsesByPenugasan[$pid][(string) $qid] = [
                'jp' => $jawabanPeserta,
                'sys' => $rp->skor_sistem !== null ? round((float) $rp->skor_sistem, 2) : 0.0,
                'r1' => $r1,
                'r2' => $r2,
                'c1' => $c1,
                'c2' => $c2,
            ];
        }

        $items = [];
        $lastId = $cursor;

        foreach ($rows as $row) {
            $id = (int) $row->id;
            $lastId = $id;

            $items[] = [
                'penugasan_id' => $id,
                'nama_institusi' => $row->nama_institusi ?: 'Perguruan Tinggi #' . $id,
                'tahun_periode' => (int) $row->tahun_periode,
                'status' => strtoupper((string) ($row->status ?? '')),
                'nama_reviewer_1' => $row->nama_reviewer_1 ?: null,
                'nama_reviewer_2' => $row->nama_reviewer_2 ?: null,
                'db_nilai_r1' => $row->nilai_reviewer_1 !== null ? round((float) $row->nilai_reviewer_1, 2) : 0.0,
                'db_nilai_r2' => $row->nilai_reviewer_2 !== null ? round((float) $row->nilai_reviewer_2, 2) : 0.0,
                'db_rata_rata' => $row->nilai_rata_rata !== null ? round((float) $row->nilai_rata_rata, 2) : 0.0,
                'db_skor_sistem' => $row->total_skor_sistem !== null ? round((float) $row->total_skor_sistem, 2) : 0.0,
                'db_skor_akhir' => $row->total_skor_akhir !== null ? round((float) $row->total_skor_akhir, 2) : 0.0,
                'responses' => $responsesByPenugasan[$id] ?? new \stdClass(),
            ];
        }

        return response()->json([
            'success' => true,
            'data' => [
                'items' => $items,
                'next_cursor' => $hasMore ? $lastId : null,
                'has_more' => $hasMore,
            ],
        ]);
    }

    private function resolveCategoryLetter(string $kode, string $namaKategori): string
    {
        if (preg_match('/^\s*([ABC])\b/i', $kode, $m)) {
            return strtoupper($m[1]);
        }
        if (preg_match('/^\s*([123])\./', $kode, $m)) {
            return ['1' => 'A', '2' => 'B', '3' => 'C'][$m[1]];
        }
        if (preg_match('/^\s*([ABC])\./i', $namaKategori, $m)) {
            return strtoupper($m[1]);
        }
        $lower = strtolower($namaKategori);
        if (str_contains($lower, 'kebijakan')) {
            return 'A';
        }
        if (str_contains($lower, 'kelembagaan')) {
            return 'B';
        }
        if (str_contains($lower, 'mahasiswa')) {
            return 'C';
        }

        return 'A';
    }

    /**
     * Ekstrak pasangan skor [r1, r2] (range 0..5). Mengembalikan null jika belum diisi.
     *
     * @return array{0: float|null, 1: float|null}
     */
    private function extractReviewerPair(mixed $raw): array
    {
        if ($raw === null || $raw === '') {
            return [null, null];
        }

        $decoded = is_string($raw) ? json_decode($raw, true) : $raw;

        if (is_array($decoded)) {
            $r1 = (isset($decoded['r1']) && $decoded['r1'] !== '' && is_numeric($decoded['r1']))
                ? round(min(5.0, max(0.0, (float) $decoded['r1'])), 2)
                : null;
            $r2 = (isset($decoded['r2']) && $decoded['r2'] !== '' && is_numeric($decoded['r2']))
                ? round(min(5.0, max(0.0, (float) $decoded['r2'])), 2)
                : null;

            return [$r1, $r2];
        }

        if (is_numeric($decoded)) {
            return [round(min(5.0, max(0.0, (float) $decoded)), 2), null];
        }

        return [null, null];
    }

    /**
     * Ekstrak pasangan catatan [catatan_r1, catatan_r2] dari JSON note_reviewer.
     *
     * @return array{0: string|null, 1: string|null}
     */
    private function extractNotePair(mixed $raw): array
    {
        if ($raw === null || $raw === '') {
            return [null, null];
        }

        $decoded = is_string($raw) ? json_decode($raw, true) : $raw;

        if (is_array($decoded)) {
            $c1 = isset($decoded['r1']) ? trim((string) $decoded['r1']) : '';
            $c2 = isset($decoded['r2']) ? trim((string) $decoded['r2']) : '';

            return [
                $c1 !== '' ? $c1 : null,
                $c2 !== '' ? $c2 : null,
            ];
        }

        $plain = trim((string) $raw);
        return [$plain !== '' ? $plain : null, null];
    }

    /**
     * Format jawaban peserta untuk kolom jawaban_peserta (selaras dengan tampilan Detail Rubrik).
     */
    private function formatJawabanPeserta(?string $opsiKeterangan, mixed $rawJawabanTeks): ?string
    {
        $opsi = trim((string) ($opsiKeterangan ?? ''));
        if ($opsi !== '') {
            return $opsi;
        }

        if ($rawJawabanTeks === null || $rawJawabanTeks === '') {
            return null;
        }

        $decoded = is_string($rawJawabanTeks) ? json_decode($rawJawabanTeks, true) : $rawJawabanTeks;

        if (is_array($decoded)) {
            if (array_key_exists('raw_input', $decoded) && $decoded['raw_input'] !== null && $decoded['raw_input'] !== '') {
                return (string) $decoded['raw_input'];
            }
            if (array_key_exists('total_poin', $decoded)) {
                $parts = [];
                foreach (['lokal', 'regional', 'nasional', 'internasional'] as $skala) {
                    if (isset($decoded[$skala])) {
                        $val = is_array($decoded[$skala]) ? ($decoded[$skala]['nilai'] ?? 0) : $decoded[$skala];
                        if ((float) $val > 0) {
                            $parts[] = ucfirst($skala) . ': ' . $val;
                        }
                    }
                }
                if (!empty($parts)) {
                    return implode(', ', $parts) . ' (Total Poin: ' . ($decoded['total_poin'] ?? 0) . ')';
                }
            }
            if (array_key_exists('calculated', $decoded) && $decoded['calculated'] !== null && $decoded['calculated'] !== '') {
                return (string) $decoded['calculated'];
            }

            return null;
        }

        if ($decoded === null) {
            $plain = trim((string) $rawJawabanTeks);
            return ($plain !== '' && strtolower($plain) !== 'null') ? $plain : null;
        }

        $str = trim((string) $decoded);
        return ($str !== '' && strtolower($str) !== 'null') ? $str : null;
    }

    /**
     * Ekstrak daftar ID penugasan terpilih (jika export hanya untuk baris yang dipilih).
     *
     * @return array<int>
     */
    private function extractFilterIds(Request $request): array
    {
        $raw = $request->input('ids');
        if ($raw === null || $raw === '') {
            return [];
        }

        $items = is_array($raw) ? $raw : explode(',', (string) $raw);
        $ids = [];
        foreach ($items as $item) {
            $id = (int) trim((string) $item);
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }

        return array_values($ids);
    }
}
