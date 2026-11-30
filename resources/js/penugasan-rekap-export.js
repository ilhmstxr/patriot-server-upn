/**
 * Client-side Export Orchestrator for Admin Daftar Penugasan — Rekap Gabungan (.xlsx).
 *
 * Server Protection Design (sama seperti Daftar Nilai Export):
 * - Server hanya mengirim JSON ringan berbasis keyset cursor pagination (default 20 PT/request, max 25).
 * - Daftar teks pertanyaan & kategori dikirim SEKALI di endpoint /meta (tidak diulang di setiap chunk).
 * - Client menerapkan pacing delay (>= 260ms antar request => <= 80 PT/detik) + auto Retry-After pada HTTP 429.
 * - Seluruh validasi lintas tabel, pewarnaan baris 4 warna, conditional formatting, dan kompresi .xlsx diproses di browser.
 */

import { buildRekapGabunganWorkbook } from './export/rekap-gabungan-builder.js';

let cachedExcelJsPromise = null;
async function loadExcelJs() {
    if (!cachedExcelJsPromise) {
        cachedExcelJsPromise = import('exceljs/dist/exceljs.min.js').then((m) => m.default || m);
    }
    return cachedExcelJsPromise;
}

function sleep(ms, signal) {
    return new Promise((resolve, reject) => {
        if (signal?.aborted) {
            reject(new DOMException('Export dibatalkan.', 'AbortError'));
            return;
        }
        const timer = setTimeout(() => {
            signal?.removeEventListener('abort', onAbort);
            resolve();
        }, ms);
        const onAbort = () => {
            clearTimeout(timer);
            reject(new DOMException('Export dibatalkan.', 'AbortError'));
        };
        signal?.addEventListener('abort', onAbort, { once: true });
    });
}

async function fetchJsonWithRetry(url, signal, maxRetries = 5) {
    let attempt = 0;

    while (true) {
        if (signal?.aborted) {
            throw new DOMException('Export dibatalkan.', 'AbortError');
        }

        const response = await fetch(url, {
            method: 'GET',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
            signal,
        });

        if (response.status === 429 && attempt < maxRetries) {
            attempt++;
            const retryHeader = Number(response.headers.get('Retry-After') || 1);
            const waitMs = Math.max(500, retryHeader * 1000) + attempt * 250;
            await sleep(waitMs, signal);
            continue;
        }

        if (!response.ok) {
            let errMsg = `Gagal mengambil data (HTTP ${response.status}).`;
            const detailLines = [
                `HTTP Status : ${response.status} ${response.statusText || ''}`.trim(),
                `Endpoint    : ${url}`,
            ];

            try {
                const rawText = await response.text();
                try {
                    const payload = JSON.parse(rawText);
                    if (payload?.message) errMsg = payload.message;
                    if (payload?.exception) detailLines.push(`Exception   : ${payload.exception}`);
                    if (payload?.file) detailLines.push(`File        : ${payload.file}${payload.line ? ':' + payload.line : ''}`);
                } catch {
                    if (rawText) {
                        detailLines.push(`Response    : ${rawText.slice(0, 600)}`);
                    }
                }
            } catch {
                // ignore body read error
            }

            const err = new Error(errMsg);
            err.details = [`Message     : ${errMsg}`, ...detailLines].join('\n');
            throw err;
        }

        const json = await response.json();
        if (!json?.success) {
            const errMsg = json?.message || 'Respons server tidak valid.';
            const err = new Error(errMsg);
            err.details = [
                `Message     : ${errMsg}`,
                `Endpoint    : ${url}`,
                `Payload     : ${JSON.stringify(json).slice(0, 600)}`,
            ].join('\n');
            throw err;
        }

        return json.data;
    }
}

function triggerBrowserDownload(blob, filename) {
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = filename;
    document.body.appendChild(a);
    a.click();
    a.remove();
    setTimeout(() => URL.revokeObjectURL(url), 10000);
}

function formatDateStamp() {
    const d = new Date();
    const pad = (n) => String(n).padStart(2, '0');
    return `${d.getFullYear()}${pad(d.getMonth() + 1)}${pad(d.getDate())}_${pad(d.getHours())}${pad(d.getMinutes())}`;
}

async function fetchAllRekapChunks({ metaUrl, chunkUrl, filters = {}, signal, onProgress }) {
    const baseParams = new URLSearchParams();
    if (filters.tahun_periode) baseParams.set('tahun_periode', String(filters.tahun_periode));
    if (filters.status) baseParams.set('status', String(filters.status));
    if (filters.search) baseParams.set('search', String(filters.search));

    onProgress?.({
        phase: 'meta',
        percent: 2,
        title: 'Memeriksa data di server...',
        detail: 'Mengambil metadata penugasan & daftar pertanyaan rubrik...',
    });

    const metaQuery = baseParams.toString();
    const meta = await fetchJsonWithRetry(metaQuery ? `${metaUrl}?${metaQuery}` : metaUrl, signal);

    const total = Number(meta.total || 0);
    const chunkSize = Math.min(25, Math.max(1, Number(meta.chunk_size || 20)));
    const delayMs = Math.max(250, Number(meta.delay_ms || 260));

    if (total === 0) {
        return { meta, items: [] };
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

        const params = new URLSearchParams(baseParams);
        params.set('cursor', String(cursor));
        params.set('limit', String(chunkSize));

        const chunkData = await fetchJsonWithRetry(`${chunkUrl}?${params.toString()}`, signal);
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

    return { meta, items };
}

window.PatriotPenugasanRekapExport = {
    async exportExcel({ metaUrl, chunkUrl, filters = {}, signal, onProgress }) {
        const { meta, items } = await fetchAllRekapChunks({
            metaUrl,
            chunkUrl,
            filters,
            signal,
            onProgress,
        });

        if (items.length === 0) {
            throw new Error('Tidak ada data Daftar Penugasan yang sesuai filter untuk di-export.');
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
        const filename = `rekap-gabungan-cek-reviewer${periodeTag}${statusTag}_${formatDateStamp()}.xlsx`;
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
