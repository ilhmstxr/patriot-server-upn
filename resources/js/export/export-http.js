/**
 * Shared client-side HTTP & download utilities for chunked admin exports.
 * Supports GET for standard filter exports and POST JSON (with CSRF) when selected IDs are provided.
 */

export function sleep(ms, signal) {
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

export function normalizeSelectedIds(rawIds) {
    if (!Array.isArray(rawIds)) return [];
    const seen = new Set();
    const result = [];
    for (const val of rawIds) {
        const n = Number(val);
        if (Number.isInteger(n) && n > 0 && !seen.has(n)) {
            seen.add(n);
            result.push(n);
        }
    }
    return result;
}

function resolveCsrfToken(explicitToken) {
    if (explicitToken) return explicitToken;
    const meta = document.querySelector('meta[name="csrf-token"]');
    return meta ? meta.getAttribute('content') || '' : '';
}

export async function requestExportJson(baseUrl, { params = {}, ids = [], csrfToken = '', signal, maxRetries = 5 } = {}) {
    const cleanIds = normalizeSelectedIds(ids);
    const usePost = cleanIds.length > 0;

    let targetUrl = baseUrl;
    const headers = {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
    };

    const fetchOpts = {
        method: usePost ? 'POST' : 'GET',
        credentials: 'same-origin',
        headers,
        signal,
    };

    if (usePost) {
        headers['Content-Type'] = 'application/json';
        const token = resolveCsrfToken(csrfToken);
        if (token) {
            headers['X-CSRF-TOKEN'] = token;
        }
        fetchOpts.body = JSON.stringify({ ...params, ids: cleanIds });
    } else {
        const qs = new URLSearchParams();
        for (const [k, v] of Object.entries(params)) {
            if (v !== null && v !== undefined && v !== '') {
                qs.set(k, String(v));
            }
        }
        const query = qs.toString();
        if (query) {
            targetUrl = `${baseUrl}?${query}`;
        }
    }

    let attempt = 0;

    while (true) {
        if (signal?.aborted) {
            throw new DOMException('Export dibatalkan.', 'AbortError');
        }

        const response = await fetch(targetUrl, fetchOpts);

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
                `Endpoint    : ${targetUrl}`,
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
                `Endpoint    : ${targetUrl}`,
                `Payload     : ${JSON.stringify(json).slice(0, 600)}`,
            ].join('\n');
            throw err;
        }

        return json.data;
    }
}

export function triggerBrowserDownload(blob, filename) {
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = filename;
    document.body.appendChild(a);
    a.click();
    a.remove();
    setTimeout(() => URL.revokeObjectURL(url), 10000);
}

export function formatDateStamp() {
    const d = new Date();
    const pad = (n) => String(n).padStart(2, '0');
    return `${d.getFullYear()}${pad(d.getMonth() + 1)}${pad(d.getDate())}_${pad(d.getHours())}${pad(d.getMinutes())}`;
}
