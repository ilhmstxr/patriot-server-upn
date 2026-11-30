/**
 * Client-side Export Orchestrator for Admin Daftar Penugasan — Rekap Gabungan (.xlsx).
 *
 * Server Protection Design:
 * - Server hanya mengirim JSON ringan berbasis keyset cursor pagination (default 20 PT/request, max 25).
 * - Daftar teks pertanyaan & kategori dikirim SEKALI di endpoint /meta (tidak diulang di setiap chunk).
 * - Mendukung export seluruh data terfilter maupun khusus baris PT yang dipilih (via POST JSON agar bebas batas URL).
 * - Client menerapkan pacing delay (>= 260ms antar request => <= 80 PT/detik) + auto Retry-After pada HTTP 429.
 * - Seluruh validasi lintas tabel, pewarnaan baris 4 warna, conditional formatting, dan kompresi .xlsx diproses di browser.
 */

import {
    formatDateStamp,
    normalizeSelectedIds,
    requestExportJson,
    sleep,
    triggerBrowserDownload,
} from './export/export-http.js';
import { buildRekapGabunganWorkbook } from './export/rekap-gabungan-builder.js';

let cachedExcelJsPromise = null;
async function loadExcelJs() {
    if (!cachedExcelJsPromise) {
        cachedExcelJsPromise = import('exceljs/dist/exceljs.min.js').then((m) => m.default || m);
    }
    return cachedExcelJsPromise;
}

async function fetchAllRekapChunks({ metaUrl, chunkUrl, filters = {}, csrfToken = '', signal, onProgress }) {
    const baseParams = {};
    if (filters.tahun_periode) baseParams.tahun_periode = filters.tahun_periode;
    if (filters.status) baseParams.status = filters.status;
    if (filters.search) baseParams.search = filters.search;

    const selectedIds = normalizeSelectedIds(filters.ids);

    onProgress?.({
        phase: 'meta',
        percent: 2,
        title: 'Memeriksa data di server...',
        detail: selectedIds.length > 0
            ? `Menyiapkan export ${selectedIds.length} PT terpilih & daftar pertanyaan rubrik...`
            : 'Mengambil metadata penugasan & daftar pertanyaan rubrik...',
    });

    const meta = await requestExportJson(metaUrl, {
        params: baseParams,
        ids: selectedIds,
        csrfToken,
        signal,
    });

    const total = Number(meta.total || 0);
    const chunkSize = Math.min(25, Math.max(1, Number(meta.chunk_size || 20)));
    const delayMs = Math.max(250, Number(meta.delay_ms || 260));

    if (total === 0) {
        return { meta, items: [], selectedIds };
    }

    const items = [];
    let cursor = 0;
    let hasMore = true;
    let batchNo = 0;
    const totalBatches = Math.ceil(total / chunkSize);

    while (hasMore) {
        if (signal?.aborted) {
            throw new DOMException('Export dibatalkan.', 'AbortError');
        }

        const startedAt = performance.now();
        batchNo++;

        const chunkData = await requestExportJson(chunkUrl, {
            params: {
                ...baseParams,
                cursor,
                limit: chunkSize,
            },
            ids: selectedIds,
            csrfToken,
            signal,
        });

        const batchItems = Array.isArray(chunkData.items) ? chunkData.items : [];
        items.push(...batchItems);

        hasMore = Boolean(chunkData.has_more && chunkData.next_cursor);
        cursor = chunkData.next_cursor || cursor;

        const fetchPct = Math.min(50, 5 + Math.round((items.length / total) * 45));
        onProgress?.({
            phase: 'fetch',
            percent: fetchPct,
            title: `Mengambil data penugasan (Batch ${batchNo}/${totalBatches})`,
            detail: `${items.length} / ${total} PT diambil (limit ≤ ${meta.max_per_second || 80} PT/detik)`,
        });

        if (hasMore) {
            const elapsed = performance.now() - startedAt;
            const remainingWait = Math.max(0, delayMs - elapsed);
            if (remainingWait > 0) {
                await sleep(remainingWait, signal);
            }
        }
    }

    return { meta, items, selectedIds };
}

window.PatriotPenugasanRekapExport = {
    async exportExcel({ metaUrl, chunkUrl, filters = {}, csrfToken = '', signal, onProgress }) {
        const { meta, items, selectedIds } = await fetchAllRekapChunks({
            metaUrl,
            chunkUrl,
            filters,
            csrfToken,
            signal,
            onProgress,
        });

        if (items.length === 0) {
            throw new Error('Tidak ada data Daftar Penugasan yang sesuai pilihan/filter untuk di-export.');
        }

        const ExcelJS = await loadExcelJs();
        const { workbook, stats } = await buildRekapGabunganWorkbook({
            ExcelJS,
            items,
            rubrikQuestions: meta.rubrik_questions || [],
            categoryWeights: meta.category_weights || { A: 20, B: 30, C: 50 },
            filters,
            signal,
            onProgress: ({ current, total, label }) => {
                const pct = 50 + Math.round((current / Math.max(1, total)) * 40);
                onProgress?.({
                    phase: 'build',
                    percent: Math.min(90, pct),
                    title: 'Menyusun workbook 4-sheet & pewarnaan di browser...',
                    detail: label,
                });
            },
        });

        if (signal?.aborted) {
            throw new DOMException('Export dibatalkan.', 'AbortError');
        }

        onProgress?.({
            phase: 'pack',
            percent: 94,
            title: 'Mengompresi file Excel (.xlsx)...',
            detail: `Menyusun 4 sheet (${items.length} PT, ${stats.totalButir} butir rubrik) menjadi 1 file Excel...`,
        });

        await sleep(30, signal);

        const buffer = await workbook.xlsx.writeBuffer();
        const blob = new Blob([buffer], {
            type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        });

        const periodeTag = filters.tahun_periode ? `_${filters.tahun_periode}` : '';
        const statusTag = filters.status ? `_${String(filters.status).toLowerCase()}` : '';
        const selectedTag = selectedIds.length > 0 ? `_terpilih_${items.length}pt` : '';
        const filename = `rekap-gabungan-cek-reviewer${periodeTag}${statusTag}${selectedTag}_${formatDateStamp()}.xlsx`;
        triggerBrowserDownload(blob, filename);

        onProgress?.({
            phase: 'done',
            percent: 100,
            title: 'Export Rekap Gabungan Selesai!',
            detail: `File "${filename}" berhasil diunduh (${items.length} PT, ${stats.totalButir} butir).`,
        });

        return { filename, count: items.length, stats };
    },
};
