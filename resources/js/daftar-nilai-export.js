/**
 * Client-side Export Orchestrator for Admin Daftar Nilai (Excel .xlsx & CSV .csv).
 *
 * Server Protection Design:
 * - Server only sends lean JSON chunks via keyset cursor pagination (max 25 PT/request).
 * - Client enforces pacing delay (>= 260ms between requests => <= 100 PT/second) + auto Retry-After on HTTP 429.
 * - Supports exporting either filtered rows or explicitly selected row IDs (via POST JSON to avoid URL length limits).
 * - All score aggregation, HTML5 Canvas chart rendering, and ExcelJS zip/XML assembly happen in the client browser.
 */

import { CanvasChartRenderer } from './export/chart-renderer.js';
import { buildDaftarNilaiWorkbook } from './export/excel-builder.js';
import {
    formatDateStamp,
    normalizeSelectedIds,
    requestExportJson,
    sleep,
    triggerBrowserDownload,
} from './export/export-http.js';
import { buildDashboardCsv } from './export/rubrik-calculator.js';

let cachedExcelJsPromise = null;
async function loadExcelJs() {
    if (!cachedExcelJsPromise) {
        cachedExcelJsPromise = import('exceljs/dist/exceljs.min.js').then((m) => m.default || m);
    }
    return cachedExcelJsPromise;
}

/**
 * Fetch all PT items in throttled, keyset-paginated chunks (<= 100 PT/sec).
 */
async function fetchAllChunks({ metaUrl, chunkUrl, mode, filters = {}, csrfToken = '', signal, onProgress }) {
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
            ? `Menyiapkan export ${selectedIds.length} PT terpilih...`
            : 'Menyiapkan metadata & skema rubrik...',
    });

    const meta = await requestExportJson(metaUrl, {
        params: baseParams,
        ids: selectedIds,
        csrfToken,
        signal,
    });

    const total = Number(meta.total || 0);
    const chunkSize = Math.min(25, Math.max(1, Number(meta.chunk_size || 25)));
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
                mode,
            },
            ids: selectedIds,
            csrfToken,
            signal,
        });

        const batchItems = Array.isArray(chunkData.items) ? chunkData.items : [];
        items.push(...batchItems);

        hasMore = Boolean(chunkData.has_more && chunkData.next_cursor);
        cursor = chunkData.next_cursor || cursor;

        const maxFetchPct = mode === 'full' ? 45 : 90;
        const fetchPct = Math.min(maxFetchPct, 5 + Math.round((items.length / total) * (maxFetchPct - 5)));

        onProgress?.({
            phase: 'fetch',
            percent: fetchPct,
            title: `Mengambil data dari server (Batch ${batchNo}/${totalBatches})`,
            detail: `${items.length} / ${total} Perguruan Tinggi diambil (limit ≤ ${meta.max_per_second || 100} data/detik)`,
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

/**
 * Public API mounted on window.PatriotDaftarNilaiExport
 */
window.PatriotDaftarNilaiExport = {
    async exportExcel({ metaUrl, chunkUrl, filters = {}, csrfToken = '', signal, onProgress }) {
        const { meta, items, selectedIds } = await fetchAllChunks({
            metaUrl,
            chunkUrl,
            mode: 'full',
            filters,
            csrfToken,
            signal,
            onProgress,
        });

        if (items.length === 0) {
            throw new Error('Tidak ada data Daftar Nilai yang sesuai pilihan/filter untuk di-export.');
        }

        const ExcelJS = await loadExcelJs();
        const chartRenderer = new CanvasChartRenderer();
        try {
            const workbook = await buildDaftarNilaiWorkbook({
                ExcelJS,
                items,
                rubrikSchema: meta.rubrik_schema || [],
                chartRenderer,
                signal,
                onProgress: ({ current, total, label }) => {
                    const pct = 45 + Math.round((current / Math.max(1, total)) * 45);
                    onProgress?.({
                        phase: 'build',
                        percent: Math.min(90, pct),
                        title: 'Merender diagram & menyusun workbook Excel di browser...',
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
                detail: `Menyusun ${items.length + 1} sheet (1 Dashboard + ${items.length} PT) menjadi 1 file Excel...`,
            });

            await sleep(30, signal);

            const buffer = await workbook.xlsx.writeBuffer();
            const blob = new Blob([buffer], {
                type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            });

            const periodeTag = filters.tahun_periode ? `_${filters.tahun_periode}` : '';
            const selectedTag = selectedIds.length > 0 ? `_terpilih_${items.length}pt` : '';
            const filename = `Daftar_Nilai_Patriot_Metric${periodeTag}${selectedTag}_${formatDateStamp()}.xlsx`;
            triggerBrowserDownload(blob, filename);

            onProgress?.({
                phase: 'done',
                percent: 100,
                title: 'Export Excel Selesai!',
                detail: `File "${filename}" berhasil diunduh (${items.length + 1} sheet).`,
            });

            return { filename, count: items.length };
        } finally {
            chartRenderer.dispose();
        }
    },

    async exportCsv({ metaUrl, chunkUrl, filters = {}, csrfToken = '', signal, onProgress }) {
        const { items, selectedIds } = await fetchAllChunks({
            metaUrl,
            chunkUrl,
            mode: 'summary',
            filters,
            csrfToken,
            signal,
            onProgress,
        });

        if (items.length === 0) {
            throw new Error('Tidak ada data Daftar Nilai yang sesuai pilihan/filter untuk di-export.');
        }

        onProgress?.({
            phase: 'pack',
            percent: 95,
            title: 'Menyusun file CSV...',
            detail: `Memproses ${items.length} baris Dashboard Nilai...`,
        });

        const csvContent = buildDashboardCsv(items);
        const blob = new Blob([csvContent], { type: 'text/csv;charset=utf-8;' });

        const periodeTag = filters.tahun_periode ? `_${filters.tahun_periode}` : '';
        const selectedTag = selectedIds.length > 0 ? `_terpilih_${items.length}pt` : '';
        const filename = `Dashboard_Nilai_Patriot_Metric${periodeTag}${selectedTag}_${formatDateStamp()}.csv`;
        triggerBrowserDownload(blob, filename);

        onProgress?.({
            phase: 'done',
            percent: 100,
            title: 'Export CSV Selesai!',
            detail: `File "${filename}" berhasil diunduh (${items.length} PT).`,
        });

        return { filename, count: items.length };
    },
};
