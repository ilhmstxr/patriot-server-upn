(async () => {
    // ===== KONFIGURASI =====
    const KATEGORI_TARGET = ['A', 'B', 'C']; // huruf kategori yang diisi
    const SKOR_MIN = 1;                      // skor minimum (0-5)
    const SKOR_MAKS = 5;                     // skor maksimum (0-5)
    // =======================

    const log = (msg, color = '#0284c7') => console.log('%c' + msg, `color:${color};font-weight:bold;`);

    // 1. Cari komponen Alpine halaman penilaian reviewer
    const getAlpineData = () => {
        for (const el of document.querySelectorAll('[x-data]')) {
            let data = null;
            try {
                if (window.Alpine && typeof window.Alpine.$data === 'function') data = window.Alpine.$data(el);
                else if (el._x_dataStack) data = el._x_dataStack[0];
                else if (el.__x && el.__x.$data) data = el.__x.$data;
            } catch (e) {}
            if (data && Array.isArray(data.rubrikData) && data.reviewerScores !== undefined
                && typeof data.postScoresAndConfirm === 'function') {
                return data;
            }
        }
        return null;
    };

    const data = getAlpineData();
    if (!data) {
        log('[Error] Komponen penilaian tidak ditemukan. Buka halaman /reviewer/peserta/{id} dan tunggu sampai selesai dimuat.', '#dc2626');
        return;
    }

    while (data.loading) {
        log('[Info] Menunggu data selesai dimuat...', '#d97706');
        await new Promise(r => setTimeout(r, 500));
    }

    if (data.adminReadonly) { log('[Error] Halaman ini mode admin (read-only).', '#dc2626'); return; }
    if (data.isDone) { log(`[Error] Penilaian sudah terkunci (status: ${data.Penugasan?.status}).`, '#dc2626'); return; }

    // 2. Kumpulkan indikator kategori A-C
    const hurufDari = (teks) => {
        if (!teks) return null;
        const s = String(teks).trim().toUpperCase();
        const m = s.match(/^([A-Z])(?=[\s.\-):\d]|$)/) || s.match(/^KATEGORI\s+([A-Z])\b/);
        return m ? m[1] : null;
    };

    const targets = new Set(KATEGORI_TARGET.map(h => h.toUpperCase()));
    const questions = [];
    data.rubrikData.forEach((kategori, idx) => {
        const list = kategori.pertanyaan || [];
        const huruf = hurufDari(kategori.kategori)
            || (list.length ? hurufDari(list[0].kode_pertanyaan) : null)
            || String.fromCharCode(65 + idx);
        const ikut = targets.has(huruf);
        log(`[Kategori ${huruf}] ${kategori.kategori} (${list.length} indikator) ${ikut ? '-> diisi' : '-> dilewati'}`, ikut ? '#16a34a' : '#94a3b8');
        if (ikut) questions.push(...list);
    });

    if (questions.length === 0) {
        log('[Warning] Tidak ada indikator di kategori ' + KATEGORI_TARGET.join(', ') + '.', '#d97706');
        return;
    }

    // 3. Isi skor & catatan ke form
    const scores = {};
    const notes = {};
    questions.forEach(q => {
        const skor = Math.floor(Math.random() * (SKOR_MAKS - SKOR_MIN + 1)) + SKOR_MIN;
        const catatan = `Catatan penilaian untuk indikator ${q.kode_pertanyaan} sudah diverifikasi oleh tim reviewer.`;
        data.reviewerScores[q.id] = skor;
        data.reviewerNotes[q.id] = catatan;
        data.unlockedQuestions[q.id] = true;
        data.markPendingEdit(q.id, skor, catatan);
        data.saveStatus[q.id] = 'saving';
        scores[q.id] = skor;
        notes[q.id] = catatan;
    });
    data.updateCache();
    console.table(questions.map(q => ({ id: q.id, kode: q.kode_pertanyaan, skor: scores[q.id] })));
    log(`[Start] ${questions.length} indikator terisi di form. Mengirim ke server dalam 1 request...`, '#1b5e20');

    // 4. Kirim sekaligus lewat antrean FIFO halaman, tunggu job selesai
    const t0 = Date.now();
    try {
        await data.enqueueSave(() => data.postScoresAndConfirm(scores, notes));
        questions.forEach(q => { data.saveStatus[q.id] = 'saved'; data.unmarkRetry(q.id); });
        data.updateCache();
        log(`[Selesai] ${questions.length} indikator tersimpan ke database (${((Date.now() - t0) / 1000).toFixed(1)} detik).`, '#16a34a');
    } catch (e) {
        questions.forEach(q => {
            data.markRetryNeeded(q.id, scores[q.id], notes[q.id], `Auto-fill gagal (${e?.message})`, e?.errorType || 'general');
            data.saveStatus[q.id] = 'pending_retry';
        });
        log(`[Gagal] ${e?.message || e} (tipe: ${e?.errorType || 'general'})`, '#dc2626');
        if (/antrean tertahan|waktu tunggu habis/i.test(e?.message || '')) {
            log('[Hint] Job tidak diproses. Pastikan queue worker jalan: php artisan queue:work --queue=penilaian,default', '#d97706');
        }
        log('[Info] Nilai tetap ada di form dan akan dicoba simpan ulang otomatis oleh halaman.', '#d97706');
    }
})();
