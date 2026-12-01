<x-dynamic-component :component="isset($adminReadonly) && $adminReadonly ? 'layouts.app' : 'layouts.reviewer'" :hideNav="isset($adminReadonly) && $adminReadonly" :hideFooter="isset($adminReadonly) && $adminReadonly">
    @php
    $reqId = isset($id) ? $id : request('id', '1');
    @endphp
    <x-slot:title>DETAIL PENILAIAN PESERTA</x-slot:title>
    <div x-data="{
        activeTab: 'penilaian',
        isSaving: false,
        lastSaved: '',
        isDone: false,
        adminReadonly: {{ isset($adminReadonly) && $adminReadonly ? 'true' : 'false' }},
        loading: true,
        isLocking: false,
        showLockConfirm: false,
        catatan_penilaian: '',
        catatan_penilaian_r1: '',
        catatan_penilaian_r2: '',
        konfirmasi_catatan: false,
        pesertaId: {{ $reqId }},
        
        // Data dari API
        reviewerKey: null,
        Penugasan: {},
        institusi: {},
        profil_peserta: {},
        nama_pic: '',
        jabatan_pic: '',
        email_pic: '',
        no_hp_pic: '',
        rubrikData: [],

        // Jawaban dan Link (Diambil dari mapping rubrikData)
        answers: {},
        links: {},
        
        // Data Penilaian Reviewer
        reviewerScores: {},
        reviewerNotes: {},
        reviewerScoresR1: {},
        reviewerScoresR2: {},
        reviewerNotesR1: {},
        reviewerNotesR2: {},
        unlockedQuestions: {},

        // Antrean FIFO Penyimpanan Skor Reviewer (Client-Side)
        saveQueue: [],
        isProcessingSaveQueue: false,
        pendingSaveCount: 0,

        // Cloud Sync & 30-Second Auto-Retry State (In-Memory, Multi-Device Safe)
        cloudStatus: 'synced', // 'synced' | 'pending' | 'syncing'
        pendingRetryScores: {}, // { [qId]: score }
        pendingRetryNotes: {},  // { [qId]: note }
        retryTimer: null,
        retrySecondsLeft: 0,
        retryCountdownInterval: null,
        retryAttempt: 0,
        isRetrying: false,
        lastSyncError: '', // Detail teknis kendala sinkronisasi
        syncErrorType: 'general', // 'database' | 'general'
        isErrorCopied: false,
        showErrorPopover: false,

        get pendingRetryCount() {
            return Object.keys(this.pendingRetryScores).length;
        },

        markRetryNeeded(questionId, score, note, errMsg = '', errType = 'general') {
            if (this.adminReadonly || this.isDone) return;
            this.pendingRetryScores[questionId] = score;
            this.pendingRetryNotes[questionId] = note;
            this.cloudStatus = 'pending';
            if (errMsg) {
                this.lastSyncError = errMsg;
            }
            this.syncErrorType = errType;
            this.scheduleSyncRetry(30);
        },

        // Kirim skor lalu tunggu sampai job antrean benar-benar menyimpan ke database.
        // Melempar Error dengan properti errorType ('database' | 'general') jika gagal.
        async postScoresAndConfirm(scores, notes) {
            const headers = {
                'Authorization': 'Bearer ' + localStorage.getItem('auth_token'),
                'Content-Type': 'application/json',
                'Accept': 'application/json'
            };
            const fail = (message, errorType = 'general') => {
                const err = new Error(message);
                err.errorType = errorType;
                return err;
            };
            const readJson = async (res) => { try { return await res.json(); } catch (e) { return {}; } };

            const res = await fetch(`/api/penugasan/reviewer/tasks/${this.pesertaId}/save-scores`, {
                method: 'POST', headers, body: JSON.stringify({ scores, notes })
            });
            if (res.status === 401) {
                // Sesi tidak berlaku lagi: retry tidak akan pernah berhasil, arahkan ke login
                this.handleUnauthenticated();
                throw fail('Sesi berakhir, silakan login ulang.');
            }
            const data = await readJson(res);
            if (res.status === 409 || data.errors?.error_type === 'locked') {
                // Reviewer lain sudah finalisasi: kunci form, jangan dicoba ulang
                this.handleReviewLocked(data.message);
                throw fail(data.message || 'Penilaian sudah difinalisasi.', 'locked');
            }
            if (!res.ok || !data.success) {
                throw fail(data.message || ('HTTP ' + res.status), data.errors?.error_type || 'general');
            }
            const jobId = data.data?.job_id;
            if (!jobId) {
                throw fail('Server tidak mengembalikan ID penyimpanan.');
            }

            // Polling status job: maks ~30 detik
            for (let i = 0; i < 30; i++) {
                await new Promise(r => setTimeout(r, i < 5 ? 500 : 1000));
                const sRes = await fetch(`/api/penugasan/reviewer/tasks/${this.pesertaId}/save-status/${jobId}`, { headers });
                const sData = await readJson(sRes);
                if (!sRes.ok || !sData.success) {
                    throw fail(sData.message || ('HTTP ' + sRes.status), sData.errors?.error_type || 'general');
                }
                const st = sData.data?.status;
                if (st === 'success') return true;
                if (st === 'failed' && sData.data?.error_type === 'locked') {
                    this.handleReviewLocked(sData.data?.message);
                    throw fail(sData.data?.message || 'Penilaian sudah difinalisasi.', 'locked');
                }
                if (st === 'failed') {
                    throw fail(sData.data?.message || 'Gagal menyimpan ke database.', sData.data?.error_type || 'general');
                }
            }
            throw fail('Penyimpanan belum diproses (antrean tertahan / waktu tunggu habis)', 'database');
        },

        // Salah satu reviewer PT sudah finalisasi: seluruh form reviewer ikut terkunci
        handleReviewLocked(message) {
            if (this.isDone) return;
            this.isDone = true;
            this.showLockConfirm = false;
            this.clearAllRetries();
            this.savePendingEdits({});
            try { sessionStorage.removeItem(this.getCacheKey()); } catch (e) {}
            this.fetchData();
            if (window.Swal) {
                Swal.fire({
                    icon: 'info',
                    title: 'Penilaian Sudah Difinalisasi',
                    text: message || 'Penilaian PT ini sudah difinalisasi reviewer lain. Nilai tidak dapat diubah lagi.',
                    confirmButtonColor: '#1b5e20'
                });
            }
        },

        copyErrorToClipboard() {
            const errText = this.lastSyncError || 'Terjadi kesalahan pada server saat sinkronisasi data.';
            const textToCopy = `[Error Sistem Patriot]\nKendala: Sedang mengalami kendala sinkronisasi pada server.\nDetail: ${errText}\nPeserta ID: ${this.pesertaId}\nWaktu: ${new Date().toLocaleString('id-ID')}`;
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(textToCopy).then(() => {
                    this.isErrorCopied = true;
                    setTimeout(() => { this.isErrorCopied = false; }, 2500);
                }).catch(() => {
                    this.fallbackCopyText(textToCopy);
                });
            } else {
                this.fallbackCopyText(textToCopy);
            }
        },

        fallbackCopyText(text) {
            const textArea = document.createElement('textarea');
            textArea.value = text;
            textArea.style.position = 'fixed';
            textArea.style.left = '-999999px';
            document.body.appendChild(textArea);
            textArea.focus();
            textArea.select();
            try {
                document.execCommand('copy');
                this.isErrorCopied = true;
                setTimeout(() => { this.isErrorCopied = false; }, 2500);
            } catch (err) {}
            document.body.removeChild(textArea);
        },

        unmarkRetry(questionId) {
            delete this.pendingRetryScores[questionId];
            delete this.pendingRetryNotes[questionId];
            if (this.pendingRetryCount === 0) {
                this.cloudStatus = 'synced';
                this.clearRetryTimer();
                this.retryAttempt = 0;
            }
        },

        clearAllRetries() {
            this.pendingRetryScores = {};
            this.pendingRetryNotes = {};
            this.cloudStatus = 'synced';
            this.clearRetryTimer();
            this.retryAttempt = 0;
        },

        clearRetryTimer() {
            if (this.retryCountdownInterval) {
                clearInterval(this.retryCountdownInterval);
                this.retryCountdownInterval = null;
            }
            this.retrySecondsLeft = 0;
        },

        scheduleSyncRetry(baseSeconds = 30) {
            if (this.adminReadonly || this.isDone) return;
            // Jika countdown sudah berjalan dan masih ada waktu yang wajar, jangan ditimpa
            if (this.retryCountdownInterval && this.retrySecondsLeft > 0) return;

            this.clearRetryTimer();
            const jitter = Math.floor(Math.random() * 5); // 0-4 detik acak untuk mencegah lonjakan request serentak
            this.retrySecondsLeft = baseSeconds + jitter;

            this.retryCountdownInterval = setInterval(() => {
                this.retrySecondsLeft--;
                if (this.retrySecondsLeft <= 0) {
                    this.clearRetryTimer();
                    this.executeBatchRetry();
                }
            }, 1000);
        },

        async executeBatchRetry() {
            if (this.isRetrying || this.adminReadonly || this.isDone) return;
            const qIds = Object.keys(this.pendingRetryScores);
            if (qIds.length === 0) {
                this.cloudStatus = 'synced';
                this.clearRetryTimer();
                return;
            }

            this.isRetrying = true;
            this.cloudStatus = 'syncing';
            this.clearRetryTimer();

            const scoresBatch = { ...this.pendingRetryScores };
            const notesBatch = { ...this.pendingRetryNotes };

            try {
                await this.postScoresAndConfirm(scoresBatch, notesBatch);

                // Berhasil tersimpan di database!
                for (const qId of Object.keys(scoresBatch)) {
                    delete this.pendingRetryScores[qId];
                    delete this.pendingRetryNotes[qId];
                    if (this.saveStatus[qId] === 'pending_retry' || this.saveStatus[qId] === 'saving') {
                        this.saveStatus[qId] = 'saved';
                        setTimeout(() => { if (this.saveStatus[qId] === 'saved') this.saveStatus[qId] = ''; }, 2000);
                    }
                }

                this.updateCache();
                let d = new Date();
                this.lastSaved = d.getHours().toString().padStart(2, '0') + ':' + d.getMinutes().toString().padStart(2, '0');

                if (this.pendingRetryCount === 0) {
                    this.cloudStatus = 'synced';
                    this.retryAttempt = 0;
                    this.lastSyncError = '';
                    this.showErrorPopover = false;
                } else {
                    // Masih ada pertanyaan yang diedit saat batch request sedang berlangsung
                    this.cloudStatus = 'pending';
                    this.scheduleSyncRetry(30);
                }
            } catch (err) {
                const errDetail = err?.message || 'Server connection failed / 500 error';
                console.warn('Auto-retry batch sync gagal, menjadwalkan ulang dalam 30s:', err);
                this.retryAttempt++;
                this.cloudStatus = 'pending';
                this.lastSyncError = `Batch sync gagal (${errDetail})`;
                this.syncErrorType = err?.errorType || 'general';
                for (const qId of Object.keys(scoresBatch)) {
                    this.saveStatus[qId] = 'pending_retry';
                }
                const nextDelay = Math.min(60, 30 + (this.retryAttempt * 5));
                this.scheduleSyncRetry(nextDelay);
            } finally {
                this.isRetrying = false;
                this.$nextTick(() => { if (window.lucide) window.lucide.createIcons(); });
            }
        },

        getCacheKey() {
            return (this.adminReadonly ? 'admin_detail_cache_v3_' : 'reviewer_detail_cache_v2_') + this.pesertaId;
        },

        getPendingEditsKey() {
            return 'reviewer_pending_edits_v2_' + this.pesertaId;
        },

        loadPendingEdits() {
            try {
                const raw = sessionStorage.getItem(this.getPendingEditsKey());
                return raw ? JSON.parse(raw) : {};
            } catch (e) {
                return {};
            }
        },

        savePendingEdits(map) {
            try {
                if (Object.keys(map).length === 0) {
                    sessionStorage.removeItem(this.getPendingEditsKey());
                } else {
                    sessionStorage.setItem(this.getPendingEditsKey(), JSON.stringify(map));
                }
            } catch (e) {}
        },

        markPendingEdit(questionId, score, note) {
            if (this.adminReadonly || this.isDone) return;
            const pending = this.loadPendingEdits();
            pending[questionId] = {
                score: (score !== null && score !== undefined && score !== '' && !isNaN(score)) ? parseInt(score, 10) : null,
                note: note || '',
                ts: Date.now()
            };
            this.savePendingEdits(pending);
        },

        enqueueSave(saveFn) {
            this.pendingSaveCount++;
            this.isSaving = true;
            return new Promise((resolve, reject) => {
                this.saveQueue.push({ saveFn, resolve, reject });
                this.processSaveQueue();
            });
        },

        async processSaveQueue() {
            if (this.isProcessingSaveQueue) return;
            this.isProcessingSaveQueue = true;
            while (this.saveQueue.length > 0) {
                const item = this.saveQueue.shift(); // FIFO: Ambil antrean terdepan terlebih dahulu
                try {
                    const res = await item.saveFn();
                    item.resolve(res);
                } catch (err) {
                    item.reject(err);
                } finally {
                    this.pendingSaveCount = Math.max(0, this.pendingSaveCount - 1);
                }
            }
            this.isProcessingSaveQueue = false;
            this.isSaving = this.pendingSaveCount > 0;
        },

        // Sinkronisasi pembaruan cache sessionStorage agar konsisten & mutakhir
        updateCache() {
            const cacheKey = this.getCacheKey();
            try {
                const cachedRaw = sessionStorage.getItem(cacheKey);
                if (cachedRaw) {
                    const cached = JSON.parse(cachedRaw);
                    if (cached && cached.rubrik) {
                        cached.rubrik.forEach(cat => {
                            cat.pertanyaan.forEach(q => {
                                if (this.reviewerScores[q.id] !== undefined) {
                                    if (!q.jawaban_peserta) q.jawaban_peserta = {};
                                    const s = this.reviewerScores[q.id];
                                    q.jawaban_peserta.skor_validasi_reviewer = (s !== null && s !== '' && !isNaN(s))
                                        ? parseInt(s, 10)
                                        : null;
                                }
                                if (this.reviewerNotes[q.id] !== undefined) {
                                    if (!q.jawaban_peserta) q.jawaban_peserta = {};
                                    q.jawaban_peserta.note_reviewer = this.reviewerNotes[q.id] || null;
                                }
                            });
                        });
                        sessionStorage.setItem(cacheKey, JSON.stringify(cached));
                    }
                }
            } catch(e) {
                console.warn('Gagal memperbarui cache sessionStorage:', e);
            }
        },

        formatScore(val) {
            const num = Number(val || 0);
            if (!isFinite(num) || num === 0) return '0';
            const rounded = Math.round(num * 100) / 100;
            return Number.isInteger(rounded) ? String(rounded) : String(parseFloat(rounded.toFixed(2)));
        },

        // Floating Drawer & Flags
        drawerOpen: false,
        flags: {},
        saveStatus: {}, // 'saving' | 'saved' | '' per question
      
        toggleFlag(questionId) {
            if (this.isDone) return;
            this.flags[questionId] = !this.flags[questionId];
            try { sessionStorage.setItem('reviewer_flags_' + this.pesertaId, JSON.stringify(this.flags)); } catch(e) {}
        },
        isFlagged(questionId) {
            return !!this.flags[questionId];
        },
        isHtml(val) {
            if (typeof val !== 'string') return false;
            return /<[a-z][\s\S]*>/i.test(val);
        },
        scrollToQuestion(qId) {
            const catIdx = this.rubrikData.findIndex(c => c.pertanyaan.some(q => q.id == qId));
            if (catIdx !== -1) this.openCategories[catIdx] = true;

            this.$nextTick(() => {
                const el = document.getElementById('q-' + qId);
                if (el) {
                    el.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    el.classList.add('ring-2', 'ring-[#1b5e20]', 'ring-offset-2');
                    setTimeout(() => el.classList.remove('ring-2', 'ring-[#1b5e20]', 'ring-offset-2'), 1500);
                }
            });
            this.drawerOpen = false;
        },

        hasScoreValue(val) {
            return val !== null && val !== undefined && val !== '' && !isNaN(val);
        },

        hasReviewerScoreR1(qId) {
            return this.hasScoreValue(this.reviewerScoresR1[qId]);
        },

        hasReviewerScoreR2(qId) {
            return this.hasScoreValue(this.reviewerScoresR2[qId]);
        },

        // Cek apakah reviewer sudah mengisi skor untuk pertanyaan tertentu
        hasReviewerScore(qId) {
            if (this.adminReadonly) {
                return this.hasReviewerScoreR1(qId) || this.hasReviewerScoreR2(qId) || this.hasScoreValue(this.reviewerScores[qId]);
            }
            return this.hasScoreValue(this.reviewerScores[qId]);
        },

        fillStatus(qId) {
            if (this.adminReadonly) {
                const hasR1 = this.hasReviewerScoreR1(qId);
                const hasR2 = this.hasReviewerScoreR2(qId);
                const r2Assigned = !!(this.Penugasan && (this.Penugasan.reviewer_2_id || this.Penugasan.reviewer_2_name));
                if (hasR1 && (hasR2 || !r2Assigned)) return 2;
                if (hasR1 || hasR2) return 1;
                return 0;
            }
            const hasScore = this.hasReviewerScore(qId);
            const note  = this.reviewerNotes[qId];
            const hasNote  = !!(note && String(note).trim() !== '');
            if (hasScore) return 2;       // hijau: skor sudah diisi reviewer
            if (hasNote)  return 1;       // kuning: baru catatan, belum skor
            return 0;                     // kosong: belum ada apa-apa
        },
        get allQuestions() {
            return this.rubrikData.flatMap(c => c.pertanyaan);
        },
        get totalQuestions() {
            return this.allQuestions.length;
        },
        get totalScoredCountR1() {
            return this.allQuestions.filter(q => this.hasReviewerScoreR1(q.id)).length;
        },
        get totalScoredCountR2() {
            return this.allQuestions.filter(q => this.hasReviewerScoreR2(q.id)).length;
        },
        get progressPercentageR1() {
            return this.totalQuestions > 0 ? Math.round((this.totalScoredCountR1 / this.totalQuestions) * 100) : 0;
        },
        get progressPercentageR2() {
            return this.totalQuestions > 0 ? Math.round((this.totalScoredCountR2 / this.totalQuestions) * 100) : 0;
        },
        get totalScoredCount() {
            return this.allQuestions.filter(q => this.hasReviewerScore(q.id)).length;
        },
        get totalAnswered() {
            return this.totalScoredCount;
        },
        get totalFlagged() {
            return this.allQuestions.filter(q => this.isFlagged(q.id)).length;
        },
        get progressPercentage() {
            return this.totalQuestions > 0 ? Math.round((this.totalScoredCount / this.totalQuestions) * 100) : 0;
        },
        get isNoneScored() {
            return this.totalScoredCount === 0;
        },
        get isAllScored() {
            return this.totalQuestions > 0 && this.totalScoredCount >= this.totalQuestions;
        },
        get isPartiallyScored() {
            return this.totalScoredCount > 0 && !this.isAllScored;
        },
        
        openCategories: {},
        get isReviewerEvaluating() {
            // Jika halaman dibuka oleh reviewer yang ditugaskan (bukan admin readonly)
            return !this.adminReadonly;
        },
        get showReviewScore() {
            return this.isReviewerEvaluating || ['GRADED', 'FINALIZED', 'PUBLISHED'].includes(this.Penugasan.status);
        },
        get hasilCategories() {
            return this.rubrikData.map(cat => {
                let items = cat.pertanyaan.map(q => {
                    let hasR1 = this.hasReviewerScoreR1(q.id);
                    let hasR2 = this.hasReviewerScoreR2(q.id);
                    let scoreR1 = hasR1 ? parseInt(this.reviewerScoresR1[q.id], 10) : null;
                    let scoreR2 = hasR2 ? parseInt(this.reviewerScoresR2[q.id], 10) : null;

                    let hasScore = this.hasReviewerScore(q.id);
                    let revScore = 0;
                    if (this.adminReadonly) {
                        if (hasR1 && hasR2) {
                            revScore = Math.round(((scoreR1 + scoreR2) / 2) * 100) / 100;
                        } else if (hasR1) {
                            revScore = scoreR1;
                        } else if (hasR2) {
                            revScore = scoreR2;
                        } else if (this.hasScoreValue(this.reviewerScores[q.id])) {
                            revScore = Number(this.reviewerScores[q.id]);
                        }
                    } else {
                        revScore = hasScore ? parseInt(this.reviewerScores[q.id], 10) : 0;
                    }
                    
                    let jawabanText = this.answers[q.id] || 'Belum diisi';
                    try {
                        const parsed = typeof jawabanText === 'object' ? jawabanText : JSON.parse(jawabanText);
                        if (parsed && typeof parsed === 'object') {
                            if (parsed.calculated_percentage !== undefined) {
                                jawabanText = `Input: ${parsed.raw_input || '-'} | Sistem: ${parsed.calculated_percentage}% ${parsed.label || ''}`;
                            } else if (parsed.total_poin !== undefined) {
                                jawabanText = `Total Poin: ${parsed.total_poin} (L:${parsed.lokal?.nilai||0}, R:${parsed.regional?.nilai||0}, N:${parsed.nasional?.nilai||0}, I:${parsed.internasional?.nilai||0})`;
                            }
                        }
                    } catch(e) {}

                    // Di sisi reviewer: HANYA menampilkan skor yang diisi reviewer!
                    // Jika reviewer belum mengisi pertanyaan ini, nilainya 0 / belum dinilai (TIDAK BOLEH fallback ke skor sistem peserta).
                    let displayScore = hasScore ? Number(revScore) : 0;

                    return {
                        id: q.id,
                        no: q.kode_pertanyaan,
                        title: q.teks_pertanyaan,
                        score: displayScore,
                        score_r1: scoreR1,
                        score_r2: scoreR2,
                        has_score_r1: hasR1,
                        has_score_r2: hasR2,
                        max: 5,
                        jawaban: jawabanText,
                        tautan: this.links[q.id] || '',
                        catatan: this.reviewerNotes[q.id] || (q.jawaban_peserta?.note_reviewer || ''),
                        catatan_r1: this.reviewerNotesR1[q.id] || '',
                        catatan_r2: this.reviewerNotesR2[q.id] || '',
                        has_score: hasScore,
                        is_validated: hasScore
                    };
                });

                let scoredItems = items.filter(item => item.has_score);
                let scoredItemsR1 = items.filter(item => item.has_score_r1);
                let scoredItemsR2 = items.filter(item => item.has_score_r2);
                let scoredCount = scoredItems.length;
                let scoredCountR1 = scoredItemsR1.length;
                let scoredCountR2 = scoredItemsR2.length;
                let totalItemsCount = items.length;
                let isCategoryComplete = totalItemsCount > 0 && scoredCount >= totalItemsCount;
                let isCategoryEmpty = scoredCount === 0;

                // Total skor akumulasi reviewer di kategori ini
                let totalScore = scoredItems.reduce((sum, item) => sum + item.score, 0);
                let totalScoreR1 = scoredItemsR1.reduce((sum, item) => sum + (item.score_r1 || 0), 0);
                let totalScoreR2 = scoredItemsR2.reduce((sum, item) => sum + (item.score_r2 || 0), 0);
                let maxScore = totalItemsCount * 5;
                let bobot = cat.bobot_persentase || 0;

                // Perhitungan capaian skor per kategori langsung aktif real-time saat pengisian
                // Rumus identik dengan backend PenugasanService::recapAndSaveSkor: round((totalScore / maxScore) * bobot, 2)
                let capaianSkor = maxScore > 0 ? Math.round(((totalScore / maxScore) * bobot) * 100) / 100 : 0;
                let capaianR1 = maxScore > 0 ? Math.round(((totalScoreR1 / maxScore) * bobot) * 100) / 100 : 0;
                let capaianR2 = maxScore > 0 ? Math.round(((totalScoreR2 / maxScore) * bobot) * 100) / 100 : 0;

                if (this.adminReadonly) {
                    if (scoredCountR1 > 0 && scoredCountR2 > 0) {
                        capaianSkor = Math.round(((capaianR1 + capaianR2) / 2) * 100) / 100;
                    } else if (scoredCountR1 > 0) {
                        capaianSkor = capaianR1;
                    } else if (scoredCountR2 > 0) {
                        capaianSkor = capaianR2;
                    } else {
                        capaianSkor = 0;
                    }
                }

                return {
                    name: cat.kategori,
                    score: totalScore,
                    score_r1: totalScoreR1,
                    score_r2: totalScoreR2,
                    max: maxScore,
                    bobot: bobot,
                    capaian_skor: capaianSkor,
                    capaian_r1: capaianR1,
                    capaian_r2: capaianR2,
                    scored_count: scoredCount,
                    scored_count_r1: scoredCountR1,
                    scored_count_r2: scoredCountR2,
                    total_count: totalItemsCount,
                    is_complete: isCategoryComplete,
                    is_empty: isCategoryEmpty,
                    items: items
                };
            });
        },
        get hasilTotalScore() {
            return this.hasilCategories.reduce((sum, cat) => sum + cat.score, 0);
        },
        get hasilTotalCapaianR1() {
            const total = this.hasilCategories.reduce((sum, cat) => sum + (cat.capaian_r1 || 0), 0);
            return Math.min(100, Math.round(total * 100) / 100);
        },
        get hasilTotalCapaianR2() {
            const total = this.hasilCategories.reduce((sum, cat) => sum + (cat.capaian_r2 || 0), 0);
            return Math.min(100, Math.round(total * 100) / 100);
        },
        get hasilTotalCapaian() {
            if (this.adminReadonly && this.Penugasan && this.Penugasan.total_skor_akhir !== null && this.Penugasan.total_skor_akhir !== undefined && Number(this.Penugasan.total_skor_akhir) > 0) {
                return Math.min(100, Math.round(Number(this.Penugasan.total_skor_akhir) * 100) / 100);
            }
            if (this.isNoneScored) return 0;
            const total = this.hasilCategories.reduce((sum, cat) => sum + cat.capaian_skor, 0);
            return Math.min(100, Math.round(total * 100) / 100);
        },
        get hasilTotalMax() {
            return this.hasilCategories.reduce((sum, cat) => sum + cat.max, 0);
        },

        initOpenCategories() {
            // Jangan reset accordion yang sudah dibuka/ditutup user saat data di-refresh
            this.rubrikData.forEach((_, idx) => {
                if (this.openCategories[idx] === undefined) {
                    this.openCategories[idx] = {{ config('rubrik.accordion_default_open', false) ? 'true' : 'false' }};
                }
            });
        },

        toggleCategory(idx) {
            this.openCategories[idx] = !this.openCategories[idx];
        },

        isCategoryOpen(idx) {
            return this.openCategories[idx] !== false;
        },

        async init() {
            try {
                const savedFlags = sessionStorage.getItem('reviewer_flags_' + this.pesertaId);
                if (savedFlags) this.flags = JSON.parse(savedFlags);
            } catch(e) {}
            const cacheKey = this.getCacheKey();
            try {
                const cached = sessionStorage.getItem(cacheKey);
                if (cached) {
                    this.applyData(JSON.parse(cached));
                    this.loading = false;
                    this.fetchData(); // background refresh (stale-while-revalidate)
                } else {
                    await this.fetchData();
                }
            } catch(e) {
                await this.fetchData();
            }

            // Listeners untuk Multi-Device Resilient Sync & Tab Resumption
            document.addEventListener('visibilitychange', () => {
                if (document.visibilityState !== 'visible') return;
                if (this.pendingRetryCount > 0) {
                    this.clearRetryTimer();
                    this.executeBatchRetry();
                } else {
                    // Tab kembali aktif: tarik data terbaru (mis. sudah diubah dari device lain)
                    this.refreshFromServer();
                }
            });

            // Halaman dipulihkan dari back-forward cache (umum di mobile): init() tidak jalan ulang
            window.addEventListener('pageshow', (e) => {
                if (e.persisted) this.refreshFromServer();
            });

            window.addEventListener('online', () => {
                if (this.pendingRetryCount > 0) {
                    this.clearRetryTimer();
                    this.executeBatchRetry();
                }
            });

            window.addEventListener('beforeunload', (e) => {
                if (this.pendingRetryCount > 0) {
                    e.preventDefault();
                    e.returnValue = '';
                }
            });

            // No global $watch — save is triggered per question via @blur melalui antrean FIFO
        },

        async saveQuestionScore(questionId) {
            if (this.loading || this.isDone) return;
            this.saveStatus[questionId] = 'saving';
            const scores = {};
            const notes = {};
            const skor = this.reviewerScores[questionId];
            const note = this.reviewerNotes[questionId];
            const hasValidScore = (skor !== null && skor !== undefined && skor !== '' && !isNaN(skor));
            
            scores[questionId] = hasValidScore ? parseInt(skor, 10) : '';
            // Hanya simpan catatan jika sudah memenuhi syarat minimal 20 karakter
            const trimmedNote = note ? note.trim() : '';
            notes[questionId] = trimmedNote.length >= 20 ? note : '';

            // Perbarui cache lokal & catat pending edit secara optimis agar aman saat refresh di tengah antrean FIFO
            this.markPendingEdit(questionId, hasValidScore ? parseInt(skor, 10) : null, trimmedNote.length >= 20 ? note : '');
            this.updateCache();

            // Eksekusi penyimpanan dengan konsep antrean FIFO (First-In First-Out)
            return this.enqueueSave(async () => {
                try {
                    await this.postScoresAndConfirm(scores, notes);

                    // Pertahankan & perbarui cache sessionStorage secara mutakhir
                    this.updateCache();
                    this.unmarkRetry(questionId);

                    this.saveStatus[questionId] = (hasValidScore || trimmedNote.length >= 20) ? 'saved' : '';
                    setTimeout(() => { if (this.saveStatus[questionId] === 'saved') this.saveStatus[questionId] = ''; }, 2000);
                } catch (e) {
                    const errDetail = e?.message || 'Server 500 / Network Error';
                    console.error('Gagal menyimpan skor via FIFO queue, dijadwalkan sync ulang 30s:', e);
                    this.saveStatus[questionId] = 'pending_retry';
                    this.markRetryNeeded(questionId, hasValidScore ? parseInt(skor, 10) : '', trimmedNote.length >= 20 ? note : '', `Gagal menyimpan soal #${questionId} (${errDetail})`, e?.errorType || 'general');
                } finally {
                    let d = new Date();
                    this.lastSaved = d.getHours().toString().padStart(2, '0') + ':' + d.getMinutes().toString().padStart(2, '0');
                }
            });
        },

        async saveScores() {
            const scores = {};
            const notes  = {};
            for (const [qId, skor] of Object.entries(this.reviewerScores)) {
                scores[qId] = (skor !== null && skor !== undefined && skor !== '' && !isNaN(skor)) ? parseInt(skor, 10) : '';
            }
            for (const [qId, note] of Object.entries(this.reviewerNotes)) {
                notes[qId] = note || '';
            }
            this.updateCache();
            // Eksekusi penyimpanan dengan konsep antrean FIFO
            return this.enqueueSave(async () => {
                try {
                    await this.postScoresAndConfirm(scores, notes);
                    // Pertahankan & perbarui cache sessionStorage
                    this.updateCache();
                    this.clearAllRetries();
                } catch (e) {
                    const errDetail = e?.message || 'Server 500 / Network Error';
                    console.error('Gagal menyimpan semua skor reviewer via FIFO queue, dijadwalkan retry 30s:', e);
                    const errMsg = `Gagal menyimpan semua nilai (${errDetail})`;
                    this.lastSyncError = errMsg;
                    for (const [qId, skor] of Object.entries(this.reviewerScores)) {
                        const sVal = (skor !== null && skor !== undefined && skor !== '' && !isNaN(skor)) ? parseInt(skor, 10) : '';
                        const nVal = this.reviewerNotes[qId] || '';
                        if (sVal !== '' || (nVal && nVal.trim().length >= 20)) {
                            this.markRetryNeeded(qId, sVal, nVal, errMsg, e?.errorType || 'general');
                        }
                    }
                }
            });
        },

        get submissionStatus() {
            const s = this.Penugasan.status;
            const map = {
                'ACTIVE'      : { label: 'Belum Submit',     color: 'bg-slate-100 text-slate-600',       icon: 'clock' },
                'IN_PROGRESS' : { label: 'Sedang Dinilai',   color: 'bg-blue-50 text-blue-600',          icon: 'pen-line' },
                'SUBMITTED'   : { label: 'Menunggu Review',  color: 'bg-purple-50 text-purple-600',      icon: 'hourglass' },
                'GRADED'      : { label: 'Sudah Dinilai',    color: 'bg-emerald-50 text-emerald-600',    icon: 'check-circle-2' },
                'FINALIZED'   : { label: 'Finalized',        color: 'bg-amber-50 text-amber-600',        icon: 'check-square' },
                'PUBLISHED'   : { label: 'Published',        color: 'bg-cyan-50 text-cyan-600',          icon: 'globe' },
                'REJECTED'    : { label: 'Ditolak',          color: 'bg-rose-50 text-rose-600',          icon: 'x-circle' },
            };
            return map[s] || { label: s || '...', color: 'bg-slate-100 text-slate-500', icon: 'info' };
        },

        validateBeforeFinalize() {
            const unanswered = this.allQuestions.filter(q => {
                const score = this.reviewerScores[q.id];
                const note = this.reviewerNotes[q.id];
                const hasScore = (score !== null && score !== undefined && score !== '');
                const hasNote = (note !== null && note !== undefined && note.trim() !== '' && note.trim().length >= 20);
                return !hasScore || !hasNote;
            });
            if (unanswered.length > 0) {
                const firstQ = unanswered[0];
                const el = document.getElementById('q-' + firstQ.id);
                if (el) {
                    el.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    el.classList.add('ring-2', 'ring-red-400', 'ring-offset-2');
                    setTimeout(() => el.classList.remove('ring-2', 'ring-red-400', 'ring-offset-2'), 3000);
                }
                Swal.fire({
                    icon: 'warning',
                    title: 'Belum Lengkap',
                    text: 'Masih ada ' + unanswered.length + ' pertanyaan yang belum dinilai. Silakan lengkapi terlebih dahulu.',
                    confirmButtonColor: '#1b5e20'
                });
                return;
            }
            this.showLockConfirm = true;
            this.$nextTick(() => { if (window.lucide) window.lucide.createIcons(); });
        },

        async lockReview() {
            const cleanCatatan = (this.catatan_penilaian || '').trim();
            if (cleanCatatan.length < 50) {
                Swal.fire({
                    icon: 'warning',
                    title: 'Catatan Belum Lengkap',
                    text: 'Catatan penilaian / executive summary wajib diisi minimal 50 karakter (saat ini ' + cleanCatatan.length + ' karakter).',
                    confirmButtonColor: '#1b5e20'
                });
                return;
            }
            if (!this.konfirmasi_catatan) {
                Swal.fire({
                    icon: 'warning',
                    title: 'Pernyataan Konfirmasi',
                    text: 'Harap centang konfirmasi bahwa reviewer sudah menilai dan mengisi catatan penilaian.',
                    confirmButtonColor: '#1b5e20'
                });
                return;
            }

            this.isLocking = true;
            try {
                if (this.pendingRetryCount > 0) {
                    await this.executeBatchRetry();
                    if (this.pendingRetryCount > 0) {
                        throw new Error('Tidak dapat memfinalisasi: masih ada ' + this.pendingRetryCount + ' nilai yang belum tersinkron ke server. Mohon periksa koneksi internet Anda.');
                    }
                }
                await this.saveScores();
                if (this.pendingRetryCount > 0) {
                    throw new Error(this.syncErrorType === 'database'
                        ? 'Maaf, sistem sedang mengalami gangguan sehingga sebagian nilai belum tersimpan. Silakan hubungi admin sebelum melakukan finalisasi.'
                        : 'Sebagian nilai belum tersimpan. Silakan coba lagi beberapa saat lagi atau hubungi admin.');
                }
                const res = await fetch(`/api/penugasan/reviewer/tasks/${this.pesertaId}/finalize`, {
                    method: 'POST',
                    headers: {
                        'Authorization': 'Bearer ' + localStorage.getItem('auth_token'),
                        'Content-Type': 'application/json',
                        'Accept': 'application/json'
                    },
                    body: JSON.stringify({
                        catatan_penilaian: cleanCatatan
                    })
                });
                const result = await res.json();
                if (res.ok && result.success) {
                    this.showLockConfirm = false;
                    sessionStorage.removeItem(this.getCacheKey());
                    sessionStorage.removeItem(this.getPendingEditsKey());
                    sessionStorage.removeItem('reviewer_tasks_cache');
                    sessionStorage.removeItem('reviewer_flags_' + this.pesertaId);
                    this.flags = {};
                    await this.fetchData();
                    Swal.fire({
                        icon: 'success',
                        title: 'Finalisasi Berhasil',
                        text: 'Penilaian dan catatan penilaian (executive summary) berhasil disimpan. Status peserta berubah menjadi GRADED.',
                        confirmButtonColor: '#1b5e20'
                    });
                } else if (res.status === 409) {
                    this.handleReviewLocked(result.message);
                } else {
                    Swal.fire({
                        icon: 'error',
                        title: 'Gagal Finalisasi',
                        text: result.message || 'Gagal memfinalisasi penilaian.',
                        confirmButtonColor: '#1b5e20'
                    });
                }
            } catch(e) {
                console.error(e);
                Swal.fire({
                    icon: 'error',
                    title: 'Terjadi Kesalahan',
                    text: e.message || 'Terjadi kesalahan jaringan.',
                    confirmButtonColor: '#1b5e20'
                });
            } finally {
                this.isLocking = false;
            }
        },

        // Struktur rubrik (urutan id pertanyaan); jika sama, refresh cukup menambal nilai yang berubah
        rubrikSignature(rubrik) {
            return (rubrik || []).map(k => (k.pertanyaan || []).map(q => q.id).join(',')).join('|');
        },

        // Ganti objek hanya jika isinya berbeda, agar Alpine tidak me-render ulang bagian yang tidak berubah
        replaceIfChanged(prop, value) {
            if (JSON.stringify(this[prop]) !== JSON.stringify(value)) this[prop] = value;
        },

        // Tulis nilai per pertanyaan hanya jika berbeda
        setIfChanged(map, key, value) {
            if (map[key] !== value) map[key] = value;
        },

        // Pertanyaan yang sedang diproses lokal tidak boleh ditimpa data server
        isQuestionBusy(qId) {
            return this.pendingRetryScores[qId] !== undefined
                || this.saveStatus[qId] === 'saving'
                || this.saveStatus[qId] === 'pending_retry';
        },

        applyData(data, fromServer = false) {
            const newRubrik = data.rubrik || [];
            const isPatch = fromServer
                && this.rubrikData.length > 0
                && this.rubrikSignature(this.rubrikData) === this.rubrikSignature(newRubrik);

            this.reviewerKey = data.reviewer_key || null;
            this.replaceIfChanged('Penugasan', data.Penugasan || {});
            this.replaceIfChanged('institusi', data.institusi || {});
            this.replaceIfChanged('profil_peserta', data.profil_peserta || {});

            if (isPatch) {
                // Struktur sama: tambal jawaban_peserta per pertanyaan yang berubah saja
                const oldById = {};
                this.rubrikData.forEach(k => k.pertanyaan.forEach(q => { oldById[q.id] = q; }));
                newRubrik.forEach(k => k.pertanyaan.forEach(q => {
                    const oldQ = oldById[q.id];
                    if (oldQ && JSON.stringify(oldQ.jawaban_peserta) !== JSON.stringify(q.jawaban_peserta)) {
                        oldQ.jawaban_peserta = q.jawaban_peserta;
                    }
                }));
            } else {
                this.rubrikData = newRubrik;
            }
            this.initOpenCategories();
            this.nama_pic       = data.nama_pic;
            this.jabatan_pic    = data.jabatan_pic;
            this.email_pic      = data.email_pic;
            this.no_hp_pic      = data.no_hp_pic;
            if (this.Penugasan && this.Penugasan.catatan_penilaian) {
                this.catatan_penilaian = this.Penugasan.catatan_penilaian;
            }
            this.catatan_penilaian_r1 = (this.Penugasan && this.Penugasan.catatan_penilaian_r1) ? this.Penugasan.catatan_penilaian_r1 : '';
            this.catatan_penilaian_r2 = (this.Penugasan && this.Penugasan.catatan_penilaian_r2) ? this.Penugasan.catatan_penilaian_r2 : '';
            // Reviewer hanya boleh menilai saat SUBMITTED / IN_PROGRESS.
            // Begitu salah satu reviewer finalisasi (GRADED dst.), semua reviewer PT ini terkunci.
            this.isDone = !['SUBMITTED', 'IN_PROGRESS'].includes(this.Penugasan.status);
            if (this.adminReadonly) this.isDone = true;

            const pendingEdits = (!this.isDone && fromServer) ? this.loadPendingEdits() : {};
            const now = Date.now();
            let pendingChanged = false;

            this.rubrikData.forEach(kategori => {
                kategori.pertanyaan.forEach(q => {
                    let dbScore = null;
                    let dbNote = '';
                    let dbScoreR1 = null;
                    let dbScoreR2 = null;
                    let dbNoteR1 = '';
                    let dbNoteR2 = '';
                    if (q.jawaban_peserta) {
                        this.setIfChanged(this.answers, q.id, q.jawaban_peserta.opsi_dipilih
                            ? q.jawaban_peserta.opsi_dipilih.keterangan
                            : q.jawaban_peserta.jawaban_teks);
                        this.setIfChanged(this.links, q.id, q.jawaban_peserta.tautan_bukti_drive);
                        const rawScore = q.jawaban_peserta.skor_validasi_reviewer;
                        if (rawScore !== null && rawScore !== undefined && rawScore !== '' && typeof rawScore !== 'object' && !isNaN(rawScore)) {
                            dbScore = this.adminReadonly ? parseFloat(rawScore) : parseInt(rawScore, 10);
                        }
                        if (q.jawaban_peserta.note_reviewer && typeof q.jawaban_peserta.note_reviewer === 'string') {
                            dbNote = q.jawaban_peserta.note_reviewer;
                        }
                        const rawR1 = q.jawaban_peserta.skor_r1;
                        if (rawR1 !== null && rawR1 !== undefined && rawR1 !== '' && !isNaN(rawR1)) {
                            dbScoreR1 = parseInt(rawR1, 10);
                        }
                        const rawR2 = q.jawaban_peserta.skor_r2;
                        if (rawR2 !== null && rawR2 !== undefined && rawR2 !== '' && !isNaN(rawR2)) {
                            dbScoreR2 = parseInt(rawR2, 10);
                        }
                        if (q.jawaban_peserta.note_r1 && typeof q.jawaban_peserta.note_r1 === 'string') {
                            dbNoteR1 = q.jawaban_peserta.note_r1;
                        }
                        if (q.jawaban_peserta.note_r2 && typeof q.jawaban_peserta.note_r2 === 'string') {
                            dbNoteR2 = q.jawaban_peserta.note_r2;
                        }
                    } else {
                        this.setIfChanged(this.answers, q.id, 'Belum diisi');
                        this.setIfChanged(this.links, q.id, '');
                    }

                    this.setIfChanged(this.reviewerScoresR1, q.id, dbScoreR1);
                    this.setIfChanged(this.reviewerScoresR2, q.id, dbScoreR2);
                    this.setIfChanged(this.reviewerNotesR1, q.id, dbNoteR1);
                    this.setIfChanged(this.reviewerNotesR2, q.id, dbNoteR2);

                    // Indikator yang sedang disimpan / menunggu retry dibiarkan memakai nilai lokal
                    if (fromServer && this.isQuestionBusy(q.id)) return;

                    // Jika masih ada edit lokal baru yang sedang diproses antrean FIFO server (TTL 30 detik),
                    // pertahankan nilai lokal agar background refresh tidak menimpa progres reviewer.
                    const pending = pendingEdits[q.id];
                    if (pending && (now - pending.ts) < 30000) {
                        if (dbScore === pending.score && (pending.note === '' || dbNote === pending.note)) {
                            delete pendingEdits[q.id];
                            pendingChanged = true;
                            this.setIfChanged(this.reviewerScores, q.id, dbScore);
                            this.setIfChanged(this.reviewerNotes, q.id, dbNote);
                        } else {
                            this.setIfChanged(this.reviewerScores, q.id, pending.score);
                            this.setIfChanged(this.reviewerNotes, q.id, pending.note || dbNote);
                        }
                    } else {
                        if (pending) {
                            delete pendingEdits[q.id];
                            pendingChanged = true;
                        }
                        // Jangan timpa input jika sedang ada request simpan aktif
                        if (!fromServer || this.pendingSaveCount === 0 || this.reviewerScores[q.id] === undefined) {
                            this.setIfChanged(this.reviewerScores, q.id, dbScore);
                            this.setIfChanged(this.reviewerNotes, q.id, dbNote);
                        }
                    }
                });
            });

            if (this.isDone) {
                this.savePendingEdits({});
            } else if (pendingChanged) {
                this.savePendingEdits(pendingEdits);
            }
        },

        // Token dicabut (mis. akun yang sama login di device lain): hapus cache lama lalu ke halaman login
        handleUnauthenticated() {
            if (this._redirectingToLogin) return;
            this._redirectingToLogin = true;
            this.clearRetryTimer();
            try {
                sessionStorage.removeItem(this.getCacheKey());
                sessionStorage.removeItem(this.getPendingEditsKey());
                sessionStorage.removeItem('reviewer_tasks_cache');
                ['auth_token', 'auth_user', 'user_status', 'token_expires_at'].forEach(k => localStorage.removeItem(k));
            } catch (e) {}
            window.location.href = '/masuk';
        },

        // Refresh data dari server tanpa menimpa edit lokal yang belum tersimpan
        lastFetchAt: 0,
        refreshFromServer() {
            if (this.loading) return;
            // Indikator yang menunggu retry dilewati di applyData, jadi refresh tetap boleh jalan;
            // hanya ditahan saat request simpan sedang berjalan agar tidak balapan
            if (this.pendingSaveCount > 0 || this.isRetrying) return;
            if (Date.now() - this.lastFetchAt < 3000) return; // cegah request beruntun
            this.fetchData();
        },

        async fetchData() {
            this.lastFetchAt = Date.now();
            const cacheKey = this.getCacheKey();
            const apiUrl = this.adminReadonly
                ? `/admin/api/penugasan/${this.pesertaId}`
                : `/api/penugasan/reviewer/tasks/detail/${this.pesertaId}`;
            try {
                const token = localStorage.getItem('auth_token');
                // Token hanya disertakan jika ada, Admin menggunakan session cookies bawaan browser
                const headers = { 'Accept': 'application/json' };
                if (token) headers['Authorization'] = 'Bearer ' + token;
                const response = await fetch(apiUrl, { headers, cache: 'no-store' });
                // Token dicabut (mis. akun login di device lain): jangan terus menampilkan cache lama
                if (response.status === 401 && !this.adminReadonly) {
                    this.handleUnauthenticated();
                    return;
                }
                const result = await response.json();
                if (response.ok && result.success) {
                    try { sessionStorage.setItem(cacheKey, JSON.stringify(result.data)); } catch(e) {}
                    this.applyData(result.data, true);
                    this.updateCache();
                }
            } catch (error) {
                console.error('Error fetching data:', error);
            } finally {
                this.loading = false;
                this.$nextTick(() => { if (typeof lucide !== 'undefined') lucide.createIcons(); });
            }
        },

        get agamaData() {
            if (!this.profil_peserta || !this.profil_peserta.agama) return [];
            const labels = {
                'islam': 'Islam',
                'kristen': 'Kristen',
                'katolik': 'Katolik',
                'hindu': 'Hindu',
                'buddha': 'Buddha',
                'konghucu': 'Konghucu'
            };
            return Object.entries(this.profil_peserta.agama).map(([name, count]) => ({
                name: labels[name.toLowerCase()] || (name.charAt(0).toUpperCase() + name.slice(1)),
                count: count
            }));
        },

        get dokumenPendukung() {
            if (!this.profil_peserta || !this.profil_peserta.berkas_pendukung) return {};
            try {
                return typeof this.profil_peserta.berkas_pendukung === 'string' 
                    ? JSON.parse(this.profil_peserta.berkas_pendukung) 
                    : this.profil_peserta.berkas_pendukung;
            } catch (e) {
                return {};
            }
        },

        get logoUrl() {
            const docs = this.dokumenPendukung;
            return docs.logo_pt || docs.logo || this.institusi.logo_url || null;
        },

        parseEvidence(val) {
            if (Array.isArray(val)) return val;
            if (typeof val === 'string') return val.split(',').map(s => s.trim()).filter(s => s !== '');
            return val ? [val] : [];
        },

        parseAnswerJson(val) {
            if (!val) return null;
            if (typeof val === 'object') return val;
            try {
                const parsed = JSON.parse(val);
                return (parsed && typeof parsed === 'object') ? parsed : null;
            } catch (e) {
                return null;
            }
        },
    }" class="flex-1 flex flex-col min-h-[calc(100vh-120px)] bg-[#f8fafc] font-['Plus_Jakarta_Sans',sans-serif]">

        {{-- Loading State — konsisten dengan dashboard peserta --}}
        <div x-show="loading">
            <x-dashboard.loading
                title="Memuat Data Peserta..."
                caption="Sistem sedang menyiapkan data profil dan rubrik penilaian." />
        </div>

        {{-- Konten — pakai x-show agar tab switch instan tanpa re-render DOM --}}
        <div x-show="!loading" x-cloak class="flex-1 flex flex-col h-full">
            {{-- Page Header --}}
            <div class="bg-white border-b border-[#e2e8f0] px-[20px] md:px-[40px] pt-[20px] md:pt-[28px] shadow-sm">
                <template x-if="!adminReadonly">
                    <a href="{{ route('reviewer.dashboard') }}" wire:navigate
                       @click="if (pendingRetryCount > 0) { if (!confirm('Masih ada ' + pendingRetryCount + ' nilai yang belum tersinkron ke Cloud. Yakin ingin keluar sebelum sinkronisasi selesai?')) { $event.preventDefault(); return false; } }"
                       class="inline-flex items-center gap-[6px] text-[#62748e] hover:text-[#1b5e20] text-[13px] font-semibold mb-[8px] transition-colors">
                        <i data-lucide="arrow-left" class="w-[14px] h-[14px]"></i> Kembali ke Daftar Plotting
                    </a>
                </template>
                <template x-if="adminReadonly">
                    <a href="/admin/penugasans" class="inline-flex items-center gap-[6px] text-[#62748e] hover:text-[#1b5e20] text-[13px] font-semibold mb-[8px] transition-colors">
                        <i data-lucide="arrow-left" class="w-[14px] h-[14px]"></i> Kembali ke Admin Panel
                    </a>
                </template>

                <div class="flex flex-col md:flex-row items-start justify-between md:items-end mb-[20px] gap-4">
                    <div>
                        <h1 class="font-bold text-[#1d293d] text-[20px] md:text-[26px] tracking-tight flex flex-col md:flex-row items-start md:items-center gap-[8px] md:gap-[12px]">
                            Menu Penilaian - <span x-text="institusi.nama_institusi"></span>
                            {{-- Dynamic Status Badge --}}
                            <span class="inline-flex items-center gap-[6px] px-[12px] py-[4px] rounded-full text-[13px] md:text-[14px] font-bold mt-1 md:mt-0"
                                :class="submissionStatus.color">
                                <i :data-lucide="submissionStatus.icon" class="w-[16px] h-[16px]"
                                    x-init="$watch('submissionStatus', () => $nextTick(() => { if(typeof lucide !== 'undefined') lucide.createIcons(); }))"></i>
                                <span x-text="submissionStatus.label"></span>
                            </span>
                        </h1>
                        <p class="text-[#62748e] text-[13px] md:text-[15px] mt-[6px]">Review isian data, periksa dokumen, dan berikan skor final (1-5).</p>
                    </div>

                    {{-- Mode Pratinjau Admin Badge --}}
                    <template x-if="adminReadonly">
                        <div class="shrink-0 flex items-center gap-2" x-cloak>
                            <div class="inline-flex items-center gap-2 px-3 py-1.5 rounded-full bg-slate-100 border border-slate-200 text-slate-700 text-[12px] font-bold shadow-xs">
                                <i data-lucide="shield" class="w-3.5 h-3.5 text-[#1b5e20]"></i>
                                <span>Mode Pratinjau Admin</span>
                            </div>
                        </div>
                    </template>

                    {{-- Cloud Sync Status Indicator (Reviewer Multi-Device Safe) --}}
                    <div class="shrink-0 flex items-center gap-2" x-show="!adminReadonly" x-cloak>
                        {{-- Synced (Aman di Cloud) --}}
                        <template x-if="cloudStatus === 'synced' && !isSaving && !isRetrying">
                            <div class="inline-flex items-center gap-2 px-3 py-1.5 rounded-full bg-[#ecfdf5] border border-[#a7f3d0] text-[#065f46] text-[12px] font-bold shadow-xs transition-all">
                                <span class="w-2 h-2 rounded-full bg-[#10b981]"></span>
                                <i data-lucide="cloud" class="w-3.5 h-3.5 text-[#059669]"></i>
                                <span>Tersimpan</span>
                                <span x-show="lastSaved" class="text-[10px] text-[#047857]/80 font-normal border-l border-[#a7f3d0] pl-2" x-text="'Pukul ' + lastSaved"></span>
                            </div>
                        </template>

                        {{-- Syncing (Sedang Menghubungkan) --}}
                        <template x-if="cloudStatus === 'syncing' || isRetrying || (isSaving && cloudStatus !== 'pending')">
                            <div class="inline-flex items-center gap-2 px-3 py-1.5 rounded-full bg-[#eff6ff] border border-[#bfdbfe] text-[#1e40af] text-[12px] font-bold shadow-xs transition-all">
                                <i data-lucide="refresh-cw" class="w-3.5 h-3.5 text-[#2563eb] animate-spin"></i>
                                <span>Menyinkronkan...</span>
                            </div>
                        </template>

                        {{-- Pending Retry 30s dengan Popover Hover & Salin Pesan Eror --}}
                        <template x-if="cloudStatus === 'pending' && !isRetrying">
                            <div class="relative inline-block"
                                 @mouseenter="showErrorPopover = true; $nextTick(() => { if (window.lucide) window.lucide.createIcons(); })"
                                 @mouseleave="showErrorPopover = false">
                                
                                {{-- Status Pill Formal & Ringkas --}}
                                <div class="inline-flex items-center gap-2 px-3 py-1.5 rounded-full bg-[#fffbeb] hover:bg-[#fef3c7] border border-[#fde68a] text-[#92400e] text-[12px] font-bold shadow-xs transition-all cursor-pointer">
                                    <span class="w-2 h-2 rounded-full bg-[#f59e0b] animate-ping"></span>
                                    <i data-lucide="cloud-off" class="w-3.5 h-3.5 text-[#d97706]"></i>
                                    <span>
                                        <span x-text="pendingRetryCount"></span> Data Belum Tersimpan
                                        <span x-show="retrySecondsLeft > 0" class="font-medium text-[#b45309]">(Sync dlm <span class="font-bold font-mono" x-text="retrySecondsLeft"></span>s)</span>
                                    </span>
                                    <button type="button"
                                            @click.stop="executeBatchRetry()"
                                            class="ml-1 px-2.5 py-0.5 text-[11px] font-bold rounded-md bg-[#fef3c7] hover:bg-[#fde68a] text-[#78350f] border border-[#fcd34d] transition-colors cursor-pointer shadow-xs">
                                        Sync Sekarang
                                    </button>
                                </div>

                                {{-- Popup Hover Informasi Eror & Tombol Salin --}}
                                <div x-show="showErrorPopover"
                                     x-transition:enter="transition ease-out duration-150"
                                     x-transition:enter-start="opacity-0 translate-y-1"
                                     x-transition:enter-end="opacity-100 translate-y-0"
                                     x-transition:leave="transition ease-in duration-100"
                                     x-transition:leave-start="opacity-100 translate-y-0"
                                     x-transition:leave-end="opacity-0 translate-y-1"
                                     style="display: none;"
                                     class="absolute right-0 top-full mt-2 w-[320px] sm:w-[360px] bg-white rounded-xl shadow-xl border border-amber-200 p-3.5 z-50 text-left">
                                    
                                    {{-- Pesan Eror Formal --}}
                                    <div class="flex items-start gap-2.5 mb-2.5">
                                        <div class="w-7 h-7 rounded-lg bg-amber-100 flex items-center justify-center shrink-0 text-amber-700 mt-0.5">
                                            <i data-lucide="alert-circle" class="w-4 h-4"></i>
                                        </div>
                                        <div class="min-w-0 flex-1">
                                            <template x-if="syncErrorType === 'database'">
                                                <div>
                                                    <h4 class="text-[12px] font-bold text-slate-800">Nilai Belum Dapat Disimpan</h4>
                                                    <p class="text-[11px] text-slate-600 mt-0.5 leading-relaxed">
                                                        Maaf, sistem sedang mengalami gangguan sehingga nilai yang bertanda <b class="text-red-600">Gagal Tersimpan</b> belum masuk. Silakan <b>hubungi admin</b>. Perubahan Anda tidak hilang dan akan dicoba simpan ulang otomatis, mohon jangan tutup halaman ini.
                                                    </p>
                                                </div>
                                            </template>
                                            <template x-if="syncErrorType !== 'database'">
                                                <div>
                                                    <h4 class="text-[12px] font-bold text-slate-800">Nilai Belum Tersimpan</h4>
                                                    <p class="text-[11px] text-slate-600 mt-0.5 leading-relaxed">
                                                        Nilai yang bertanda <b class="text-red-600">Gagal Tersimpan</b> belum masuk ke sistem. Perubahan Anda tidak hilang dan akan dicoba simpan ulang otomatis. Jika masih gagal, silakan hubungi admin.
                                                    </p>
                                                </div>
                                            </template>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </template>
                    </div>
                </div>

                {{-- Tabs --}}
                <div class="flex gap-[24px]">
                    <button @click="activeTab = 'profil'"
                        class="py-[16px] text-[14px] font-bold transition-colors border-b-[3px]"
                        :class="activeTab === 'profil' ? 'text-[#1b5e20] border-[#1b5e20]' : 'text-[#64748b] border-transparent hover:text-[#1b5e20]'">
                        <i data-lucide="user" class="w-[16px] h-[16px] inline-block mr-1 mb-0.5"></i> Data Profil Peserta
                    </button>
                    <button @click="activeTab = 'penilaian'"
                        class="py-[16px] text-[14px] font-bold transition-colors border-b-[3px]"
                        :class="activeTab === 'penilaian' ? 'text-[#1b5e20] border-[#1b5e20]' : 'text-[#64748b] border-transparent hover:text-[#1b5e20]'">
                        <i data-lucide="file-text" class="w-[16px] h-[16px] inline-block mr-1 mb-0.5"></i> Form Penilaian Rubrik
                    </button>
                    <button @click="activeTab = 'hasil'"
                        class="py-[16px] text-[14px] font-bold transition-colors border-b-[3px] flex items-center gap-2"
                        :class="activeTab === 'hasil' ? 'text-[#1b5e20] border-[#1b5e20]' : 'text-[#64748b] border-transparent hover:text-[#1b5e20]'">
                        <span><i data-lucide="bar-chart-2" class="w-[16px] h-[16px] inline-block mr-1 mb-0.5"></i> Hasil Penilaian</span>
                        <span class="px-2 py-0.5 text-[11px] rounded-full font-semibold transition-colors"
                            :class="isAllScored ? 'bg-emerald-100 text-[#1b5e20]' : (isNoneScored ? 'bg-slate-100 text-slate-500' : 'bg-amber-100 text-amber-700')"
                            x-text="totalScoredCount + '/' + totalQuestions"></span>
                    </button>
                </div>
            </div>

            {{-- Content Area --}}
            <div class="flex-1 overflow-y-auto px-[20px] md:px-[40px] py-[32px]">
                <div class="max-w-[1000px] mx-auto">

                    {{-- TAB: DATA PROFIL PESERTA --}}
                    <div x-show="activeTab === 'profil'" x-transition.opacity.duration.300ms style="display: none;">

                        {{-- Skor Overview --}}
                        @if(isset($adminReadonly) && $adminReadonly)
                        <div class="bg-white p-[24px] rounded-[12px] border border-[#cbd5e1] mb-6">
                            <h3 class="font-bold text-[#1b5e20] text-[15px] mb-4 border-b border-[#e2e8f0] pb-2">Ringkasan Skor & Penilaian Reviewer</h3>
                            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-[16px]">
                                <div class="bg-[#f8fafc] p-4 rounded-[8px] border border-[#e2e8f0] text-center flex flex-col justify-center">
                                    <p class="text-[11px] font-bold text-[#64748b] uppercase tracking-wider mb-1.5">Status</p>
                                    <div>
                                        <span class="inline-flex items-center gap-[6px] px-[12px] py-[4px] rounded-full text-[12px] font-bold" :class="submissionStatus.color">
                                            <span x-text="submissionStatus.label"></span>
                                        </span>
                                    </div>
                                </div>
                                <div class="bg-[#f8fafc] p-4 rounded-[8px] border border-[#e2e8f0] text-center flex flex-col justify-center">
                                    <p class="text-[11px] font-bold text-[#64748b] uppercase tracking-wider mb-1">Skor Sistem</p>
                                    <p class="text-[22px] font-bold text-[#1d293d]" x-text="Penugasan.total_skor_sistem ?? 'N/A'"></p>
                                </div>
                                <div class="bg-[#ecfdf5]/60 p-4 rounded-[8px] border border-[#a7f3d0] text-center flex flex-col justify-center">
                                    <p class="text-[11px] font-bold text-[#047857] uppercase tracking-wider mb-1">Skor Reviewer 1</p>
                                    <p class="text-[22px] font-bold text-[#065f46]" x-text="totalScoredCountR1 > 0 ? formatScore(hasilTotalCapaianR1) : (Penugasan.nilai_reviewer_1 && Number(Penugasan.nilai_reviewer_1) > 0 ? formatScore(Penugasan.nilai_reviewer_1) : 'Belum Dinilai')"></p>
                                    <p class="text-[11px] text-[#047857]/80 font-medium truncate mt-0.5" x-text="Penugasan.reviewer_1_name || 'Belum diplot'"></p>
                                </div>
                                <div class="bg-[#eff6ff]/70 p-4 rounded-[8px] border border-[#bfdbfe] text-center flex flex-col justify-center">
                                    <p class="text-[11px] font-bold text-[#1d4ed8] uppercase tracking-wider mb-1">Skor Reviewer 2</p>
                                    <p class="text-[22px] font-bold text-[#1e40af]" x-text="totalScoredCountR2 > 0 ? formatScore(hasilTotalCapaianR2) : (Penugasan.nilai_reviewer_2 && Number(Penugasan.nilai_reviewer_2) > 0 ? formatScore(Penugasan.nilai_reviewer_2) : 'Belum Dinilai')"></p>
                                    <p class="text-[11px] text-[#1d4ed8]/80 font-medium truncate mt-0.5" x-text="Penugasan.reviewer_2_name || 'Belum diplot'"></p>
                                </div>
                                <div class="bg-[#f8fafc] p-4 rounded-[8px] border border-[#cbd5e1] text-center flex flex-col justify-center">
                                    <p class="text-[11px] font-bold text-[#64748b] uppercase tracking-wider mb-1">Total Skor Akhir</p>
                                    <p class="text-[22px] font-bold text-[#1b5e20]" x-text="Penugasan.total_skor_akhir ?? 'N/A'"></p>
                                    <p class="text-[10px] text-[#64748b] font-medium mt-0.5">Nilai Final / Rata-rata</p>
                                </div>
                            </div>
                        </div>
                        @endif

                        {{-- Group A: Identitas Institusi --}}
                        <div class="bg-white p-[24px] rounded-[12px] border border-[#cbd5e1] mb-6">
                            <div class="flex flex-col md:flex-row justify-between items-start gap-4 mb-4 border-b border-[#e2e8f0] pb-2">
                                <h3 class="font-bold text-[#1b5e20] text-[15px]">A. Identitas Perguruan Tinggi</h3>
                                <template x-if="logoUrl">
                                    <a :href="logoUrl" target="_blank" class="block w-16 h-16 overflow-hidden rounded-full bg-white border-2 border-slate-200 p-1 hover:border-[#1b5e20] transition-colors shadow-sm">
                                        <img :src="logoUrl" class="w-full h-full object-contain" alt="Logo Perguruan Tinggi">
                                    </a>
                                </template>
                            </div>
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-[24px] mb-6">
                                <div>
                                    <p class="text-[13px] font-bold text-[#64748b] uppercase tracking-wider mb-1">Nama Perguruan Tinggi</p>
                                    <p class="text-[15px] font-semibold text-[#1d293d]" x-text="institusi.nama_institusi"></p>
                                </div>
                                <div>
                                    <p class="text-[13px] font-bold text-[#64748b] uppercase tracking-wider mb-1">Jenis Perguruan Tinggi</p>
                                    <p class="text-[15px] font-semibold text-[#1d293d]" x-text="institusi.jenis_institusi"></p>
                                </div>
                            </div>
                            <div class="mb-6">
                                <p class="text-[13px] font-bold text-[#64748b] uppercase tracking-wider mb-1">Visi</p>
                                <p class="text-[15px] font-medium text-[#45556c] leading-relaxed bg-[#f8fafc] p-4 rounded-[8px] border border-[#e2e8f0]" x-text="profil_peserta.visi || '-'"></p>
                            </div>
                            <div>
                                <p class="text-[13px] font-bold text-[#64748b] uppercase tracking-wider mb-1">Misi</p>
                                <p class="text-[15px] font-medium text-[#45556c] leading-relaxed bg-[#f8fafc] p-4 rounded-[8px] border border-[#e2e8f0] whitespace-pre-line" x-text="profil_peserta.misi || '-'"></p>
                            </div>
                        </div>

                        {{-- Group B & C: Akademik & Kemahasiswaan --}}
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-6 mb-6">
                            <div class="bg-white p-[24px] rounded-[12px] border border-[#cbd5e1]">
                                <h3 class="font-bold text-[#1b5e20] text-[15px] mb-4 border-b border-[#e2e8f0] pb-2">B. Akademik & SDM</h3>
                                <div class="space-y-4">
                                    <div class="flex justify-between items-center border-b border-dashed border-[#e2e8f0] pb-2">
                                        <span class="text-[14px] text-[#64748b] font-medium">Jumlah Fakultas</span>
                                        <span class="text-[15px] text-[#1d293d] font-bold" x-text="profil_peserta.jml_fakultas || 0"></span>
                                    </div>
                                    <div class="flex justify-between items-center border-b border-dashed border-[#e2e8f0] pb-2">
                                        <span class="text-[14px] text-[#64748b] font-medium">Program Studi</span>
                                        <span class="text-[15px] text-[#1d293d] font-bold" x-text="profil_peserta.jml_prodi || 0"></span>
                                    </div>
                                    <div class="flex justify-between items-center border-b border-dashed border-[#e2e8f0] pb-2">
                                        <span class="text-[14px] text-[#64748b] font-medium">Dosen</span>
                                        <span class="text-[15px] text-[#1d293d] font-bold" x-text="profil_peserta.jml_dosen || 0"></span>
                                    </div>
                                    <div class="flex justify-between items-center pb-2">
                                        <span class="text-[14px] text-[#64748b] font-medium">Tenaga Akademik (Tendik)</span>
                                        <span class="text-[15px] text-[#1d293d] font-bold" x-text="profil_peserta.jml_tendik || 0"></span>
                                    </div>
                                </div>
                            </div>

                            <div class="bg-white p-[24px] rounded-[12px] border border-[#cbd5e1]">
                                <h3 class="font-bold text-[#1b5e20] text-[15px] mb-4 border-b border-[#e2e8f0] pb-2">C. Data Kemahasiswaan</h3>
                                <div class="space-y-4">
                                    <div class="flex justify-between items-center border-b border-dashed border-[#e2e8f0] pb-2">
                                        <span class="text-[14px] text-[#64748b] font-medium">Mahasiswa Aktif</span>
                                        <span class="text-[15px] text-[#1d293d] font-bold" x-text="profil_peserta.jml_mhs || 0"></span>
                                    </div>
                                    <div class="flex justify-between items-center border-b border-dashed border-[#e2e8f0] pb-2">
                                        <span class="text-[14px] text-[#64748b] font-medium">Organisasi Mahasiswa (Ormawa)</span>
                                        <span class="text-[15px] text-[#1d293d] font-bold" x-text="profil_peserta.jml_ormawa || 0"></span>
                                    </div>
                                    <div class="flex justify-between items-center pb-2">
                                        <span class="text-[14px] text-[#64748b] font-medium">Unit Kegiatan Mahasiswa (UKM)</span>
                                        <span class="text-[15px] text-[#1d293d] font-bold" x-text="profil_peserta.jml_ukm || 0"></span>
                                    </div>
                                </div>
                            </div>
                        </div>

                        {{-- Group D: Kontak PIC --}}
                        <div class="bg-white p-[24px] rounded-[12px] border border-[#cbd5e1] mb-6">
                            <h3 class="font-bold text-[#1b5e20] text-[15px] mb-4 border-b border-[#e2e8f0] pb-2">D. Kontak PIC</h3>
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                                <div>
                                    <p class="text-[13px] font-bold text-[#64748b] uppercase tracking-wider mb-1">Nama PIC</p>
                                    <p class="text-[15px] font-semibold text-[#1d293d]" x-text="nama_pic || '-'"></p>
                                </div>
                                <div>
                                    <p class="text-[13px] font-bold text-[#64748b] uppercase tracking-wider mb-1">Jabatan PIC</p>
                                    <p class="text-[15px] font-semibold text-[#1d293d]" x-text="jabatan_pic || '-'"></p>
                                </div>
                                <div>
                                    <p class="text-[13px] font-bold text-[#64748b] uppercase tracking-wider mb-1">Email Resmi</p>
                                    <p class="text-[15px] font-semibold text-blue-600" x-text="email_pic || '-'"></p>
                                </div>
                                <div>
                                    <p class="text-[13px] font-bold text-[#64748b] uppercase tracking-wider mb-1">No. WhatsApp</p>
                                    <p class="text-[15px] font-semibold text-[#1d293d]" x-text="no_hp_pic || '-'"></p>
                                </div>
                            </div>
                        </div>

                        {{-- Group E: Demografi --}}
                        <div class="bg-white p-[24px] rounded-[12px] border border-[#cbd5e1] mb-6">
                            <h3 class="font-bold text-[#1b5e20] text-[15px] mb-4 border-b border-[#e2e8f0] pb-2">E. Demografi Agama Mahasiswa</h3>
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-x-12 gap-y-0">
                                <!-- Kolom Kiri: 4 baris -->
                                <div class="space-y-4 md:border-r md:border-dashed md:border-[#e2e8f0] md:pr-6">
                                    <template x-for="(agama, i) in agamaData.slice(0, 4)" :key="'l-' + i">
                                        <div class="flex justify-between items-center border-b border-dashed border-[#e2e8f0] pb-2">
                                            <span class="text-[14px] text-[#64748b] font-medium" x-text="agama.name"></span>
                                            <span class="text-[15px] text-[#1d293d] font-bold" x-text="agama.count"></span>
                                        </div>
                                    </template>
                                </div>
                                <!-- Kolom Kanan: 3 baris -->
                                <div class="space-y-4 md:pl-6">
                                    <template x-for="(agama, i) in agamaData.slice(4, 7)" :key="'r-' + i">
                                        <div class="flex justify-between items-center border-b border-dashed border-[#e2e8f0] pb-2">
                                            <span class="text-[14px] text-[#64748b] font-medium" x-text="agama.name"></span>
                                            <span class="text-[15px] text-[#1d293d] font-bold" x-text="agama.count"></span>
                                        </div>
                                    </template>
                                </div>
                            </div>
                        </div>

                        {{-- Group F: Dokumen Pendukung --}}
                        <div class="bg-white p-[24px] rounded-[12px] border border-[#cbd5e1] mb-6">
                            <h3 class="font-bold text-[#1b5e20] text-[15px] mb-4 border-b border-[#e2e8f0] pb-2">F. Dokumen Pendukung</h3>
                            <div class="space-y-4">
                                <div class="flex justify-between items-center border-b border-dashed border-[#e2e8f0] pb-2">
                                    <span class="text-[14px] text-[#64748b] font-medium">Surat Pernyataan</span>
                                    <template x-if="dokumenPendukung.surat_pernyataan">
                                        <a :href="dokumenPendukung.surat_pernyataan" target="_blank" class="text-[14px] font-semibold text-blue-600 hover:text-blue-800 hover:underline inline-flex items-center gap-1">
                                            <i data-lucide="external-link" class="w-[14px] h-[14px]"></i> Lihat Dokumen
                                        </a>
                                    </template>
                                    <template x-if="!dokumenPendukung.surat_pernyataan">
                                        <span class="text-[14px] text-[#94a3b8] italic">Belum diunggah</span>
                                    </template>
                                </div>
                                <div class="flex justify-between items-center border-b border-dashed border-[#e2e8f0] pb-2">
                                    <span class="text-[14px] text-[#64748b] font-medium">SK Pendirian</span>
                                    <template x-if="dokumenPendukung.sk_pendirian">
                                        <a :href="dokumenPendukung.sk_pendirian" target="_blank" class="text-[14px] font-semibold text-blue-600 hover:text-blue-800 hover:underline inline-flex items-center gap-1">
                                            <i data-lucide="external-link" class="w-[14px] h-[14px]"></i> Lihat Dokumen
                                        </a>
                                    </template>
                                    <template x-if="!dokumenPendukung.sk_pendirian">
                                        <span class="text-[14px] text-[#94a3b8] italic">Belum diunggah</span>
                                    </template>
                                </div>
                                {{-- SK Akreditasi AIPT - dinonaktifkan
                        <div class="flex justify-between items-center border-b border-dashed border-[#e2e8f0] pb-2">
                            <span class="text-[14px] text-[#64748b] font-medium">SK Akreditasi</span>
                            <template x-if="dokumenPendukung.sk_akreditasi">
                                <a :href="dokumenPendukung.sk_akreditasi" target="_blank" class="text-[14px] font-semibold text-blue-600 hover:text-blue-800 hover:underline inline-flex items-center gap-1">
                                    <i data-lucide="external-link" class="w-[14px] h-[14px]"></i> Lihat Dokumen
                                </a>
                            </template>
                            <template x-if="!dokumenPendukung.sk_akreditasi">
                                <span class="text-[14px] text-[#94a3b8] italic">Belum diunggah</span>
                            </template>
                        </div>
                        --}}
                                <div class="flex justify-between items-center border-b border-dashed border-[#e2e8f0] pb-2">
                                    <span class="text-[14px] text-[#64748b] font-medium">Profil PT</span>
                                    <template x-if="dokumenPendukung.profil_pt">
                                        <a :href="dokumenPendukung.profil_pt" target="_blank" class="text-[14px] font-semibold text-blue-600 hover:text-blue-800 hover:underline inline-flex items-center gap-1">
                                            <i data-lucide="external-link" class="w-[14px] h-[14px]"></i> Lihat Dokumen
                                        </a>
                                    </template>
                                    <template x-if="!dokumenPendukung.profil_pt">
                                        <span class="text-[14px] text-[#94a3b8] italic">Belum diunggah</span>
                                    </template>
                                </div>
                                <div class="flex justify-between items-center pb-2">
                                    <span class="text-[14px] text-[#64748b] font-medium">Struktur Organisasi</span>
                                    <template x-if="dokumenPendukung.struktur_organisasi">
                                        <a :href="dokumenPendukung.struktur_organisasi" target="_blank" class="text-[14px] font-semibold text-blue-600 hover:text-blue-800 hover:underline inline-flex items-center gap-1">
                                            <i data-lucide="external-link" class="w-[14px] h-[14px]"></i> Lihat Dokumen
                                        </a>
                                    </template>
                                    <template x-if="!dokumenPendukung.struktur_organisasi">
                                        <span class="text-[14px] text-[#94a3b8] italic">Belum diunggah</span>
                                    </template>
                                </div>
                            </div>
                        </div>

                    </div>

                    {{-- TAB: FORM PENILAIAN RUBRIK --}}
                    <div x-show="activeTab === 'penilaian'" x-transition.opacity.duration.300ms class="space-y-[24px] md:space-y-[32px]">
                        <template x-for="(categoryData, cIdx) in rubrikData" :key="cIdx">
                            <div class="space-y-[16px]">
                                {{-- Category Header --}}
                                <button type="button"
                                    @click="toggleCategory(cIdx)"
                                    class="w-full flex items-center justify-between border-b-[2px] border-[#e2e8f0] pb-[8px] mb-[16px] cursor-pointer group">
                                    <div class="flex items-center gap-3">
                                        <svg xmlns="http://www.w3.org/2000/svg"
                                            class="w-5 h-5 text-[#1b5e20] transition-transform duration-300"
                                            :class="isCategoryOpen(cIdx) ? 'rotate-90' : 'rotate-0'"
                                            viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                                            <polyline points="9 18 15 12 9 6" />
                                        </svg>
                                        <h2 class="text-[18px] font-bold text-[#1b5e20] uppercase group-hover:text-[#15461c] transition-colors" x-text="categoryData.kategori"></h2>
                                    </div>
                                    <span class="text-[14px] font-bold text-[#62748e] bg-white border border-[#e2e8f0] px-[12px] py-[4px] rounded-full shadow-sm" x-text="'Max: ' + categoryData.bobot_maksimal + ' skor'"></span>
                                </button>

                                {{-- Questions (Accordion Content) --}}
                                <div x-show="isCategoryOpen(cIdx)"
                                    x-transition:enter="transition ease-out duration-200"
                                    x-transition:enter-start="opacity-0"
                                    x-transition:enter-end="opacity-100"
                                    x-transition:leave="transition ease-in duration-150"
                                    x-transition:leave-start="opacity-100"
                                    x-transition:leave-end="opacity-0">
                                    <template x-for="q in categoryData.pertanyaan" :key="q.id">
                                        <div :id="'q-' + q.id" class="relative border rounded-[12px] p-[20px] md:p-[28px] flex flex-col md:flex-row md:items-start gap-[20px] md:gap-[32px] overflow-hidden mb-[16px] transition-all duration-300" :class="isFlagged(q.id) ? 'border-red-500 ring-1 ring-red-100' : 'border-[#cbd5e1]'" :style="'background-color:' + ['#eff6ff','#f0f0ff','#ecfeff'][cIdx % 3]">

                                            {{-- ===== 🔖 Bookmark Flag ===== --}}
                                            <button type="button"
                                                @click.stop="toggleFlag(q.id)"
                                                :disabled="isDone"
                                                :title="isDone ? 'Tidak dapat diubah' : (isFlagged(q.id) ? 'Hapus flag' : 'Tandai pertanyaan ini')"
                                                class="absolute top-0 right-4 z-10 focus:outline-none"
                                                :class="isDone ? 'cursor-not-allowed opacity-60' : ''"
                                                style="width: 24px;">
                                                <span class="block w-full transition-all duration-300"
                                                    :style="isFlagged(q.id)
                                  ? 'height:35px; background:#ef4444; clip-path:polygon(0 0,100% 0,100% 100%,50% 80%,0 100%); box-shadow:0 6px 14px rgba(239,68,68,0.45);'
                                  : 'height:20px; background:#cbd5e1; clip-path:polygon(0 0,100% 0,100% 100%,50% 75%,0 100%); box-shadow:none;'">
                                                </span>
                                            </button>

                                            {{-- Left Column: Question & Evidence --}}
                                            <div class="flex-1 space-y-[16px]">
                                                <div class="flex gap-[16px]">
                                                    <div class="w-[36px] h-[36px] rounded-full bg-[#f2fcf3] border border-[#1b5e20]/30 flex items-center justify-center font-bold text-[#1b5e20] text-[15px] shrink-0" x-text="q.kode_pertanyaan">
                                                    </div>
                                                    <div>
                                                        <h3 class="font-bold text-[#1d293d] text-[16px] leading-[24px]" x-text="q.teks_pertanyaan"></h3>
                                                    </div>
                                                </div>

                                                <div class="bg-amber-50 border border-amber-200 rounded-[8px] p-[16px] ml-[52px]">
                                                    <h4 class="text-[12px] font-bold text-amber-800 mb-[8px] uppercase tracking-[0.4px]">Syarat Bukti Valid:</h4>
                                                    <template x-if="isHtml(q.kebutuhan_bukti)">
                                                        <div class="text-[13px] font-semibold text-amber-900/80 leading-[18px] richtext-content" x-html="q.kebutuhan_bukti"></div>
                                                    </template>
                                                    <template x-if="!isHtml(q.kebutuhan_bukti)">
                                                        <ul class="text-[13px] font-semibold text-amber-900/80 space-y-[6px]">
                                                            <template x-for="(req, rIdx) in parseEvidence(q.kebutuhan_bukti)" :key="rIdx">
                                                                <li class="flex gap-[6px] items-start">
                                                                    <span class="mt-[2px] w-[4px] h-[4px] bg-amber-500 rounded-full shrink-0"></span>
                                                                    <span class="leading-[18px]" x-text="req"></span>
                                                                </li>
                                                            </template>
                                                        </ul>
                                                    </template>

                                                    <template x-if="q.opsi_jawaban && q.opsi_jawaban.length > 0">
                                                        <div class="mt-[16px] pt-[12px] border-t border-orange-100/50">
                                                            <h4 class="text-[12px] font-bold text-orange-700 mb-[8px] uppercase tracking-[0.4px]">Daftar Panduan / Skor:</h4>
                                                            <ul class="text-[13px] font-medium text-orange-800/80 space-y-[4px]">
                                                                <template x-for="(opt, oIdx) in q.opsi_jawaban" :key="oIdx">
                                                                    <li class="leading-[18px] flex gap-[6px] items-start">
                                                                        <span class="shrink-0 mt-[2px] inline-flex items-center justify-center min-w-[44px] px-[6px] py-[1px] rounded-full text-[11px] font-bold bg-orange-100 text-orange-700"
                                                                            x-text="(opt.opsi_jawaban !== null && opt.opsi_jawaban !== undefined && opt.opsi_jawaban !== '' ? opt.opsi_jawaban : (opt.value ?? 0)) + ' Poin'"></span>
                                                                        <span x-text="opt.keterangan || opt.opsi_jawaban || '-'"></span>
                                                                    </li>
                                                                </template>
                                                            </ul>
                                                        </div>
                                                    </template>
                                                </div>
                                            </div>

                                            {{-- Right Column: Answers & Scoring Form --}}
                                            <div class="flex-1 md:self-start flex flex-col space-y-[20px] bg-[#f8fafc] border border-[#e2e8f0] rounded-[8px] p-[20px]">

                                                {{-- Peserta's Answer --}}
                                                <div>
                                                    <h4 class="text-[12px] font-bold text-[#64748b] uppercase tracking-[0.5px] mb-[6px]">Jawaban Klaim Peserta:</h4>

                                                    {{-- Standard Display (Non-JSON) --}}
                                                    <template x-if="!parseAnswerJson(answers[q.id])">
                                                        <div class="bg-white border border-[#cbd5e1] rounded-[8px] p-[12px] text-[#1d293d] font-bold text-[14px] flex items-start gap-2 shadow-sm">
                                                            <i data-lucide="check-circle-2" class="w-[18px] h-[18px] text-blue-600 shrink-0 mt-0.5"></i>
                                                            <span x-text="answers[q.id] || 'Belum diisi / Belum disubmit'"></span>
                                                        </div>
                                                    </template>

                                                    {{-- Structured JSON Display --}}
                                                    <template x-if="parseAnswerJson(answers[q.id])">
                                                        <div class="space-y-3">
                                                            {{-- B.13 & C.10 Special Case --}}
                                                            <template x-if="q.kode_pertanyaan === 'B.13' || q.kode_pertanyaan === 'C.10'">
                                                                <div class="bg-white border border-[#cbd5e1] rounded-[8px] p-4 shadow-sm space-y-3">
                                                                    <div class="grid grid-cols-2 gap-3">
                                                                        <div class="p-2 bg-slate-50 rounded border border-slate-200">
                                                                            <p class="text-[10px] text-slate-500 font-bold uppercase">Lokal</p>
                                                                            <p class="text-[14px] font-bold text-slate-700" x-text="parseAnswerJson(answers[q.id]).lokal?.nilai || 0"></p>
                                                                        </div>
                                                                        <div class="p-2 bg-slate-50 rounded border border-slate-200">
                                                                            <p class="text-[10px] text-slate-500 font-bold uppercase">Regional</p>
                                                                            <p class="text-[14px] font-bold text-slate-700" x-text="parseAnswerJson(answers[q.id]).regional?.nilai || 0"></p>
                                                                        </div>
                                                                        <div class="p-2 bg-slate-50 rounded border border-slate-200">
                                                                            <p class="text-[10px] text-slate-500 font-bold uppercase">Nasional</p>
                                                                            <p class="text-[14px] font-bold text-slate-700" x-text="parseAnswerJson(answers[q.id]).nasional?.nilai || 0"></p>
                                                                        </div>
                                                                        <div class="p-2 bg-slate-50 rounded border border-slate-200">
                                                                            <p class="text-[10px] text-slate-500 font-bold uppercase">Internasional</p>
                                                                            <p class="text-[14px] font-bold text-slate-700" x-text="parseAnswerJson(answers[q.id]).internasional?.nilai || 0"></p>
                                                                        </div>
                                                                    </div>
                                                                    <div class="pt-2 border-t border-slate-100 flex justify-between items-center">
                                                                        <span class="text-[12px] font-bold text-slate-600">Total Poin:</span>
                                                                        <span class="text-[16px] font-extrabold text-[#1b5e20]" x-text="parseAnswerJson(answers[q.id]).total_poin || 0"></span>
                                                                    </div>
                                                                </div>
                                                            </template>

                                                            {{-- System Calculated Display (C.2, B.18, etc.) --}}
                                                            <template x-if="q.kode_pertanyaan !== 'B.13' && q.kode_pertanyaan !== 'C.10' && parseAnswerJson(answers[q.id])">
                                                                <div class="space-y-2">
                                                                    <div class="bg-white border border-[#cbd5e1] rounded-[8px] p-[12px] text-[#1d293d] font-bold text-[14px] flex items-start gap-2 shadow-sm">
                                                                        <i data-lucide="hash" class="w-[18px] h-[18px] text-slate-500 shrink-0 mt-0.5"></i>
                                                                        <div>
                                                                            <p class="text-[10px] text-slate-500 font-bold uppercase mb-0.5">Input Mentah</p>
                                                                            <span x-text="parseAnswerJson(answers[q.id]).raw_input || '-'"></span>
                                                                        </div>
                                                                    </div>
                                                                    <template x-if="parseAnswerJson(answers[q.id]).calculated_percentage !== null && parseAnswerJson(answers[q.id]).calculated_percentage !== undefined || parseAnswerJson(answers[q.id]).label">
                                                                        <div class="bg-[#f0fdf4] border border-[#bbf7d0] rounded-[8px] p-[12px] text-[#166534] font-bold text-[14px] flex items-start gap-2 shadow-sm border-l-4">
                                                                            <i data-lucide="cpu" class="w-[18px] h-[18px] text-[#166534] shrink-0 mt-0.5"></i>
                                                                            <div>
                                                                                <p class="text-[10px] text-[#166534] font-bold uppercase mb-0.5">Kalkulasi Sistem</p>
                                                                                <span x-text="((parseAnswerJson(answers[q.id]).calculated_percentage !== null && parseAnswerJson(answers[q.id]).calculated_percentage !== undefined) ? parseAnswerJson(answers[q.id]).calculated_percentage + '%' : '') + ((parseAnswerJson(answers[q.id]).calculated_percentage !== null && parseAnswerJson(answers[q.id]).calculated_percentage !== undefined && parseAnswerJson(answers[q.id]).label) ? ' ' : '') + (parseAnswerJson(answers[q.id]).label || '')"></span>
                                                                            </div>
                                                                        </div>
                                                                    </template>
                                                                </div>
                                                            </template>
                                                        </div>
                                                    </template>
                                                </div>

                                                {{-- Peserta's Link Evidence --}}
                                                <div>
                                                    <h4 class="text-[12px] font-bold text-[#64748b] uppercase tracking-[0.5px] mb-[6px]">Tautan BUKTI / Dokumen:</h4>
                                                    <a :href="links[q.id] || '#'" target="_blank"
                                                        :title="links[q.id] || 'Tidak ada tautan'"
                                                        class="inline-flex items-center gap-[10px] w-full min-w-0 bg-white border border-[#cbd5e1] text-[#1b5e20] hover:border-[#1b5e20] hover:bg-[#f2fcf3] px-[16px] py-[12px] rounded-[8px] transition-colors group shadow-sm overflow-hidden">
                                                        <i data-lucide="link-2" class="w-[15px] h-[15px] text-[#90a1b9] group-hover:text-[#1b5e20] shrink-0"></i>
                                                        <span class="text-[13px] font-semibold truncate flex-1 min-w-0"
                                                            x-text="links[q.id] ? (links[q.id].length > 55 ? links[q.id].substring(0, 55) + '...' : links[q.id]) : 'Tidak ada tautan'"></span>
                                                        <i data-lucide="external-link" class="w-[14px] h-[14px] text-[#90a1b9] group-hover:text-[#1b5e20] shrink-0"></i>
                                                    </a>
                                                </div>

                                                {{-- Admin Readonly View: Skor & Catatan Reviewer 1 & 2 --}}
                                                <template x-if="adminReadonly">
                                                    <div class="pt-[16px] border-t border-[#cbd5e1] space-y-3">
                                                        {{-- Card Reviewer 1 --}}
                                                        <div class="bg-white border border-[#a7f3d0] rounded-[10px] p-[14px] shadow-xs space-y-2.5">
                                                            <div class="flex items-center justify-between gap-2 pb-2 border-b border-slate-100">
                                                                <div class="min-w-0">
                                                                    <span class="inline-flex items-center gap-1.5 text-[11px] font-bold uppercase tracking-wider text-[#047857]">
                                                                        <span class="w-2 h-2 rounded-full bg-[#10b981]"></span>
                                                                        Reviewer 1
                                                                    </span>
                                                                    <p class="text-[12px] font-semibold text-slate-700 truncate" x-text="Penugasan.reviewer_1_name || 'Belum diplot'"></p>
                                                                </div>
                                                                <template x-if="hasReviewerScoreR1(q.id)">
                                                                    <div class="shrink-0 inline-flex items-center gap-1.5 bg-[#ecfdf5] border border-[#10b981]/30 px-3 py-1 rounded-lg">
                                                                        <span class="text-[11px] font-semibold text-[#047857]">Skor:</span>
                                                                        <span class="text-[15px] font-extrabold text-[#065f46]" x-text="reviewerScoresR1[q.id] + ' / 5'"></span>
                                                                    </div>
                                                                </template>
                                                                <template x-if="!hasReviewerScoreR1(q.id)">
                                                                    <span class="shrink-0 px-2.5 py-1 rounded-lg bg-slate-100 border border-slate-200 text-[11px] font-bold text-slate-400">Belum Dinilai</span>
                                                                </template>
                                                            </div>
                                                            <div>
                                                                <p class="text-[11px] font-bold text-slate-500 uppercase tracking-wider mb-1">Catatan Reviewer 1:</p>
                                                                <template x-if="reviewerNotesR1[q.id] && reviewerNotesR1[q.id].trim() !== ''">
                                                                    <p class="text-[13px] text-slate-700 bg-[#f8fafc] border border-slate-200/80 rounded-lg p-2.5 leading-relaxed whitespace-pre-line" x-text="reviewerNotesR1[q.id]"></p>
                                                                </template>
                                                                <template x-if="!reviewerNotesR1[q.id] || reviewerNotesR1[q.id].trim() === ''">
                                                                    <p class="text-[12px] text-slate-400 italic">Belum ada catatan dari Reviewer 1</p>
                                                                </template>
                                                            </div>
                                                        </div>

                                                        {{-- Card Reviewer 2 --}}
                                                        <div class="bg-white border border-[#bfdbfe] rounded-[10px] p-[14px] shadow-xs space-y-2.5">
                                                            <div class="flex items-center justify-between gap-2 pb-2 border-b border-slate-100">
                                                                <div class="min-w-0">
                                                                    <span class="inline-flex items-center gap-1.5 text-[11px] font-bold uppercase tracking-wider text-[#1d4ed8]">
                                                                        <span class="w-2 h-2 rounded-full bg-[#3b82f6]"></span>
                                                                        Reviewer 2
                                                                    </span>
                                                                    <p class="text-[12px] font-semibold text-slate-700 truncate" x-text="Penugasan.reviewer_2_name || 'Belum diplot'"></p>
                                                                </div>
                                                                <template x-if="hasReviewerScoreR2(q.id)">
                                                                    <div class="shrink-0 inline-flex items-center gap-1.5 bg-[#eff6ff] border border-[#3b82f6]/30 px-3 py-1 rounded-lg">
                                                                        <span class="text-[11px] font-semibold text-[#1d4ed8]">Skor:</span>
                                                                        <span class="text-[15px] font-extrabold text-[#1e40af]" x-text="reviewerScoresR2[q.id] + ' / 5'"></span>
                                                                    </div>
                                                                </template>
                                                                <template x-if="!hasReviewerScoreR2(q.id)">
                                                                    <span class="shrink-0 px-2.5 py-1 rounded-lg bg-slate-100 border border-slate-200 text-[11px] font-bold text-slate-400">Belum Dinilai</span>
                                                                </template>
                                                            </div>
                                                            <div>
                                                                <p class="text-[11px] font-bold text-slate-500 uppercase tracking-wider mb-1">Catatan Reviewer 2:</p>
                                                                <template x-if="reviewerNotesR2[q.id] && reviewerNotesR2[q.id].trim() !== ''">
                                                                    <p class="text-[13px] text-slate-700 bg-[#f8fafc] border border-slate-200/80 rounded-lg p-2.5 leading-relaxed whitespace-pre-line" x-text="reviewerNotesR2[q.id]"></p>
                                                                </template>
                                                                <template x-if="!reviewerNotesR2[q.id] || reviewerNotesR2[q.id].trim() === ''">
                                                                    <p class="text-[12px] text-slate-400 italic">Belum ada catatan dari Reviewer 2</p>
                                                                </template>
                                                            </div>
                                                        </div>
                                                    </div>
                                                </template>

                                                {{-- Reviewer Form Input --}}
                                                <div x-show="!adminReadonly" class="pt-[16px] border-t border-[#cbd5e1] relative">

                                                    {{-- Unlock overlay --}}
                                                    <div x-show="!isDone && !unlockedQuestions[q.id] && !hasScoreValue(reviewerScores[q.id])"
                                                        @click="unlockedQuestions[q.id] = true"
                                                        class="absolute inset-0 z-10 bg-white/80 backdrop-blur-[1px] rounded-[8px] flex items-center justify-center cursor-pointer hover:bg-white/60 transition-all group">
                                                        <div class="flex items-center gap-2 px-4 py-2 bg-white border border-[#cbd5e1] rounded-lg shadow-sm group-hover:border-[#1b5e20] group-hover:shadow-md transition-all">
                                                            <i data-lucide="mouse-pointer-click" class="w-4 h-4 text-[#64748b] group-hover:text-[#1b5e20]"></i>
                                                            <span class="text-[13px] font-semibold text-[#64748b] group-hover:text-[#1b5e20]">Klik untuk mulai menilai</span>
                                                        </div>
                                                    </div>
                                                    {{-- Input Score --}}
                                                    <div class="mb-[16px]">
                                                        <h4 class="text-[13px] font-bold text-[#1d293d] mb-[8px] flex items-center justify-between gap-[6px]">
                                                            <span class="flex items-center gap-[6px]">Berikan Score Final <span class="text-red-500">*</span></span>
                                                            {{-- Inline save indicator kecil --}}
                                                            <span x-show="saveStatus[q.id] === 'saving'" style="display:none;" class="text-[10px] text-orange-500 font-medium inline-flex items-center gap-1">
                                                                <i data-lucide="loader-2" class="w-3 h-3 animate-spin"></i> Menyimpan
                                                            </span>
                                                            <span x-show="saveStatus[q.id] === 'saved'" style="display:none;" class="text-[10px] text-[#1b5e20] font-semibold inline-flex items-center gap-1">
                                                                <i data-lucide="check" class="w-3 h-3"></i> Tersimpan
                                                            </span>
                                                            <span x-show="saveStatus[q.id] === 'pending_retry'" style="display:none;" class="text-[10px] text-red-600 font-semibold inline-flex items-center gap-1"
                                                                  title="Nilai ini belum tersimpan. Sistem akan mencoba menyimpan ulang secara otomatis.">
                                                                <i data-lucide="alert-triangle" class="w-3 h-3"></i> Gagal Tersimpan
                                                            </span>
                                                        </h4>
                                                        <div class="flex items-center gap-[12px]">
                                                            <template x-if="isDone && !hasScoreValue(reviewerScores[q.id])">
                                                                <span class="w-[80px] px-[12px] py-[10px] rounded-[8px] border-2 bg-[#f1f5f9] border-[#cbd5e1] text-[#94a3b8] text-[18px] font-bold text-center">N/A</span>
                                                            </template>
                                                            <template x-if="!isDone || hasScoreValue(reviewerScores[q.id])">
                                                                <input
                                                                    type="number"
                                                                    min="0"
                                                                    max="5"
                                                                    step="1"
                                                                    placeholder="0-5"
                                                                    class="w-[80px] px-[12px] py-[10px] rounded-[8px] border-2 text-[18px] font-bold focus:outline-none focus:border-[#1b5e20] hover:border-[#1b5e20]/60 transition-colors text-center"
                                                                    :class="isDone ? 'bg-[#f1f5f9] border-[#cbd5e1] text-[#94a3b8]' : 'border-[#cbd5e1] text-[#1b5e20] bg-white'"
                                                                    :disabled="isDone"
                                                                    x-model.number="reviewerScores[q.id]"
                                                                    @input="
                                                                        let v = reviewerScores[q.id];
                                                                        if (v === '' || v === null || v === undefined) {
                                                                            reviewerScores[q.id] = null;
                                                                        } else {
                                                                            v = parseInt(v, 10);
                                                                            if (isNaN(v)) {
                                                                                reviewerScores[q.id] = null;
                                                                            } else {
                                                                                if (v < 0) v = 0;
                                                                                if (v > 5) v = 5;
                                                                                reviewerScores[q.id] = v;
                                                                            }
                                                                        }
                                                                    "
                                                                    @blur="saveQuestionScore(q.id)"
                                                                    @wheel.prevent />
                                                            </template>
                                                            <span class="text-[13px] text-[#64748b] font-medium leading-tight max-w-[200px]">Maks 5. Ketik 0 jika bukti tidak valid.</span>
                                                        </div>
                                                    </div>

                                                    {{-- Input Catatan --}}
                                                    <div>
                                                        <div class="flex items-center justify-between mb-[8px]">
                                                            <h4 class="text-[13px] font-bold text-[#1d293d]">
                                                                Catatan Penilai / Alasan: <span class="text-red-500">*</span>
                                                            </h4>
                                                            <span class="text-[11px] text-[#94a3b8] font-medium">min. 20 karakter</span>
                                                        </div>
                                                        <template x-if="isDone && (!reviewerNotes[q.id] || reviewerNotes[q.id].trim() === '')">
                                                            <div class="w-full text-[14px] p-[12px] rounded-[8px] border-2 bg-[#f1f5f9] border-[#cbd5e1] text-[#94a3b8] italic">Belum diisi</div>
                                                        </template>
                                                        <template x-if="!isDone || (reviewerNotes[q.id] && reviewerNotes[q.id].trim() !== '')">
                                                            <textarea
                                                                rows="3"
                                                                placeholder="Tuliskan alasan mengapa skor diberikan, atau hal yang kurang dari bukti validasi..."
                                                                class="w-full text-[14px] p-[12px] rounded-[8px] border-2 focus:outline-none focus:border-[#1b5e20] hover:border-[#1b5e20]/60 transition-colors resize-y"
                                                                :class="isDone ? 'bg-[#f1f5f9] border-[#cbd5e1] text-[#94a3b8]' : (
                                        !reviewerNotes[q.id] || (reviewerNotes[q.id] || '').trim() === '' ? 'border-red-300 bg-white text-[#1d293d]' :
                                        (reviewerNotes[q.id] || '').trim().length < 20 ? 'border-amber-400 bg-white text-[#1d293d]' :
                                        'border-emerald-400 bg-white text-[#1d293d]'
                                    )"
                                                                :disabled="isDone"
                                                                x-model="reviewerNotes[q.id]"
                                                                @blur="saveQuestionScore(q.id)"></textarea>
                                                        </template>
                                                        {{-- Character counter + warning --}}
                                                        <div class="flex items-center justify-between mt-[4px]">
                                                            {{-- Pesan: wajib diisi --}}
                                                            <div x-show="!isDone && (!reviewerNotes[q.id] || reviewerNotes[q.id].trim() === '')"
                                                                style="display:none;"
                                                                class="flex items-center gap-[4px] text-red-500">
                                                                <svg class="w-[12px] h-[12px] shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                                                                </svg>
                                                                <span class="text-[11px] font-medium">Catatan wajib diisi (min. 20 karakter)</span>
                                                            </div>
                                                            {{-- Pesan: kurang dari 20 --}}
                                                            <div x-show="!isDone && reviewerNotes[q.id] && reviewerNotes[q.id].trim() !== '' && (reviewerNotes[q.id] || '').trim().length < 20"
                                                                style="display:none;"
                                                                class="flex items-center gap-[4px] text-orange-600">
                                                                <svg class="w-[12px] h-[12px] shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                                                                </svg>
                                                                <span class="text-[11px] font-medium" x-text="'Masih kurang ' + (20 - (reviewerNotes[q.id] || '').trim().length) + ' karakter lagi'"></span>
                                                            </div>
                                                            <span class="text-[11px] font-medium ml-auto"
                                                                :class="
                                            !reviewerNotes[q.id] || (reviewerNotes[q.id] || '').trim() === '' ? 'text-red-400' :
                                            (reviewerNotes[q.id] || '').trim().length < 20 ? 'text-orange-500' :
                                            'text-emerald-600'
                                          "
                                                                x-text="(reviewerNotes[q.id] ? (reviewerNotes[q.id] || '').trim().length : 0) + ' / 20 min'"></span>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>

                                        </div>
                                    </template>
                                </div>
                            </div>
                        </template>
                    </div>

                    {{-- TAB: HASIL PENILAIAN --}}
                    <div x-show="activeTab === 'hasil'" x-transition.opacity.duration.300ms style="display: none;" class="space-y-5">

                        {{-- Banner Total Penilaian --}}
                        <div class="rounded-lg p-6 md:p-8 flex flex-col md:flex-row items-start md:items-center justify-between gap-5 relative overflow-hidden bg-[#1b5e20]">
                            <div class="relative z-10 flex-1">
                                <div class="flex items-center gap-2 bg-white/20 border border-white/30 rounded-lg px-3 py-1.5 mb-3 w-fit">
                                    <svg class="w-3.5 h-3.5 text-white shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                                    </svg>
                                    <p class="text-[11px] text-white/90 font-semibold" x-text="isDone ? 'Nilai Final — Telah Divalidasi Reviewer' : 'Skor Sementara Hasil Penilaian Reviewer'"></p>
                                </div>

                                <h2 class="text-white font-bold text-[22px] md:text-[28px] leading-tight tracking-tight">
                                    Total Penilaian <span x-text="new Date().getFullYear()"></span>
                                </h2>
                                <p class="text-white/70 text-[13px] md:text-[14px] font-medium mt-1" x-text="institusi.nama_institusi"></p>

                                {{-- Progress Penilaian Reviewer Bar (Single Reviewer Mode) --}}
                                <template x-if="!adminReadonly">
                                    <div class="mt-4 max-w-[420px] bg-black/20 border border-white/10 rounded-lg p-2.5 backdrop-blur-sm">
                                        <div class="flex items-center justify-between text-[11px] text-white/90 mb-1 font-medium">
                                            <span class="flex items-center gap-1.5">
                                                <i data-lucide="check-circle-2" class="w-3.5 h-3.5 text-white"></i> Progres Penilaian
                                            </span>
                                            <span class="font-bold" x-text="totalScoredCount + ' / ' + totalQuestions + ' Indikator (' + progressPercentage + '%)'"></span>
                                        </div>
                                        <div class="w-full bg-white/20 rounded-full h-2 overflow-hidden">
                                            <div class="bg-white h-2 rounded-full transition-all duration-300" :style="'width: ' + progressPercentage + '%'"></div>
                                        </div>
                                        <p class="text-[10px] text-white/75 mt-1.5"
                                            x-text="isNoneScored ? 'Belum ada indikator yang dinilai — mulai isi pada tab Form Penilaian Rubrik.' : (isAllScored ? 'Seluruh indikator telah dinilai dan dihitung sesuai bobot rubrik.' : (totalScoredCount + ' indikator telah dinilai, tersisa ' + (totalQuestions - totalScoredCount) + ' indikator lagi.'))"></p>
                                    </div>
                                </template>

                                {{-- Admin Mode: Ringkasan Skor & Progres Reviewer 1 & Reviewer 2 --}}
                                <template x-if="adminReadonly">
                                    <div class="mt-4 grid grid-cols-1 sm:grid-cols-2 gap-3 max-w-[560px]">
                                        <div class="bg-black/20 border border-white/15 rounded-xl p-3 backdrop-blur-sm">
                                            <div class="flex items-center justify-between gap-2 mb-1">
                                                <span class="text-[10px] font-bold uppercase tracking-wider text-emerald-200">Reviewer 1</span>
                                                <span class="text-[16px] font-extrabold text-white" x-text="totalScoredCountR1 > 0 ? formatScore(hasilTotalCapaianR1) : '0'"></span>
                                            </div>
                                            <p class="text-[12px] font-semibold text-white/90 truncate mb-2" x-text="Penugasan.reviewer_1_name || 'Belum diplot'"></p>
                                            <div class="w-full bg-white/20 rounded-full h-1.5 overflow-hidden mb-1">
                                                <div class="bg-emerald-300 h-1.5 rounded-full transition-all duration-300" :style="'width: ' + progressPercentageR1 + '%'"></div>
                                            </div>
                                            <p class="text-[10px] text-white/75 font-medium" x-text="totalScoredCountR1 + ' / ' + totalQuestions + ' Indikator (' + progressPercentageR1 + '%)'"></p>
                                        </div>

                                        <div class="bg-black/20 border border-white/15 rounded-xl p-3 backdrop-blur-sm">
                                            <div class="flex items-center justify-between gap-2 mb-1">
                                                <span class="text-[10px] font-bold uppercase tracking-wider text-sky-200">Reviewer 2</span>
                                                <span class="text-[16px] font-extrabold text-white" x-text="totalScoredCountR2 > 0 ? formatScore(hasilTotalCapaianR2) : '0'"></span>
                                            </div>
                                            <p class="text-[12px] font-semibold text-white/90 truncate mb-2" x-text="Penugasan.reviewer_2_name || 'Belum diplot'"></p>
                                            <div class="w-full bg-white/20 rounded-full h-1.5 overflow-hidden mb-1">
                                                <div class="bg-sky-300 h-1.5 rounded-full transition-all duration-300" :style="'width: ' + progressPercentageR2 + '%'"></div>
                                            </div>
                                            <p class="text-[10px] text-white/75 font-medium" x-text="totalScoredCountR2 + ' / ' + totalQuestions + ' Indikator (' + progressPercentageR2 + '%)'"></p>
                                        </div>
                                    </div>
                                </template>
                            </div>

                            {{-- Circle Score --}}
                            <div class="relative z-10 shrink-0">
                                <div class="relative w-[170px] h-[170px] md:w-[190px] md:h-[190px]">
                                    <svg class="w-full h-full -rotate-90" viewBox="0 0 120 120">
                                        <circle cx="60" cy="60" r="52" fill="none" stroke="rgba(255,255,255,0.15)" stroke-width="10" />
                                        <circle cx="60" cy="60" r="52" fill="none" stroke="white" stroke-width="10"
                                            stroke-dasharray="326.72"
                                            :stroke-dashoffset="326.72 - (326.72 * (Math.min(100, Math.max(0, hasilTotalCapaian))) / 100)"
                                            stroke-linecap="round"
                                            class="transition-all duration-500 ease-out" />
                                    </svg>
                                    <div class="absolute inset-0 flex flex-col items-center justify-center">
                                        <span class="text-white font-extrabold text-[28px] md:text-[32px] leading-none tracking-tight whitespace-nowrap"
                                            x-text="formatScore(hasilTotalCapaian)"></span>
                                        <span class="text-white/80 text-[10px] font-bold tracking-[0.2em] uppercase mt-2 text-center"
                                            x-text="adminReadonly ? 'Skor Akhir' : (showReviewScore ? 'Skor Final' : 'Estimasi Skor')"></span>
                                    </div>
                                </div>
                            </div>
                        </div>

                        {{-- Rincian Poin per Kategori --}}
                        <div class="space-y-4">
                            <div class="flex items-center gap-3 px-1 py-2">
                                <div class="w-[34px] h-[34px] bg-white border border-[#e0e0e0] rounded-lg flex items-center justify-center shrink-0 shadow-sm">
                                    <i data-lucide="bar-chart-2" class="w-[17px] h-[17px] text-[#1b5e20]"></i>
                                </div>
                                <h2 class="font-bold text-[#1d293d] text-[14px] tracking-wider uppercase">Rincian Poin per Kategori</h2>
                            </div>

                            <template x-for="(cat, idx) in hasilCategories" :key="idx">
                                <div class="bg-white border border-[#e0e0e0] rounded-xl overflow-hidden shadow-sm hover:shadow-md transition-shadow duration-300">
                                    <button @click="toggleCategory(idx)"
                                        class="w-full flex items-center justify-between px-6 py-5 hover:bg-[#fcfdfd] transition-colors text-left group">
                                        <div class="flex items-center gap-4">
                                            <div class="w-10 h-10 rounded-full flex items-center justify-center transition-colors duration-300 border border-[#e2e8f0]"
                                                :class="openCategories[idx] ? 'bg-[#e8f5e9] text-[#1b5e20] border-[#c8e6c9]' : 'bg-[#f1f5f9] text-[#475569]'">
                                                <i data-lucide="folder" class="w-5 h-5" x-show="!openCategories[idx]"></i>
                                                <i data-lucide="folder-open" class="w-5 h-5" x-show="openCategories[idx]" style="display:none;"></i>
                                            </div>
                                            <div>
                                                <div class="flex flex-wrap items-center gap-2">
                                                    <h3 class="font-bold text-[#1d293d] text-[15px] group-hover:text-[#1b5e20] transition-colors" x-text="cat.name"></h3>
                                                    <template x-if="!adminReadonly">
                                                        <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-semibold"
                                                            :class="cat.is_empty ? 'bg-slate-100 text-slate-500' : (cat.is_complete ? 'bg-emerald-50 text-[#1b5e20] border border-emerald-200' : 'bg-amber-50 text-amber-700 border border-amber-200')"
                                                            x-text="cat.is_empty ? ('Belum dinilai (0/' + cat.total_count + ')') : (cat.is_complete ? ('Lengkap (' + cat.scored_count + '/' + cat.total_count + ')') : (cat.scored_count + '/' + cat.total_count + ' dinilai'))"></span>
                                                    </template>
                                                    <template x-if="adminReadonly">
                                                        <div class="flex flex-wrap items-center gap-1.5">
                                                            <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-semibold bg-emerald-50 text-[#047857] border border-emerald-200"
                                                                x-text="'R1: ' + cat.scored_count_r1 + '/' + cat.total_count + ' dinilai'"></span>
                                                            <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-semibold bg-blue-50 text-[#1d4ed8] border border-blue-200"
                                                                x-text="'R2: ' + cat.scored_count_r2 + '/' + cat.total_count + ' dinilai'"></span>
                                                        </div>
                                                    </template>
                                                </div>
                                                <p class="text-[11px] text-[#64748b] font-medium uppercase tracking-wider mt-0.5">Klik untuk melihat detail pertanyaan</p>
                                            </div>
                                        </div>

                                        <div class="flex items-center gap-4 md:gap-6 shrink-0">
                                            <template x-if="!adminReadonly">
                                                <div class="text-right border-r border-[#e2e8f0] pr-4 md:pr-6">
                                                    <p class="text-[10px] font-bold text-[#94a3b8] uppercase tracking-widest mb-1">Capaian Skor</p>
                                                    <div class="flex items-baseline gap-1 justify-end">
                                                        <span class="text-[18px] font-extrabold"
                                                            :class="cat.is_empty ? 'text-[#94a3b8]' : 'text-[#1b5e20]'"
                                                            x-text="formatScore(cat.capaian_skor)"></span>
                                                    </div>
                                                    <p class="text-[10px] text-[#64748b] font-medium mt-0.5">
                                                        dari bobot <span x-text="Number(cat.bobot || 0).toFixed(0)"></span>
                                                    </p>
                                                </div>
                                            </template>
                                            <template x-if="adminReadonly">
                                                <div class="flex items-center gap-4 border-r border-[#e2e8f0] pr-4 md:pr-6">
                                                    <div class="text-right">
                                                        <p class="text-[10px] font-bold text-[#059669] uppercase tracking-widest mb-0.5">Skor R1</p>
                                                        <span class="text-[16px] font-extrabold"
                                                            :class="cat.scored_count_r1 === 0 ? 'text-[#94a3b8]' : 'text-[#047857]'"
                                                            x-text="formatScore(cat.capaian_r1)"></span>
                                                        <p class="text-[10px] text-[#64748b] font-medium">bobot <span x-text="Number(cat.bobot || 0).toFixed(0)"></span></p>
                                                    </div>
                                                    <div class="h-8 w-px bg-[#e2e8f0]"></div>
                                                    <div class="text-right">
                                                        <p class="text-[10px] font-bold text-[#2563eb] uppercase tracking-widest mb-0.5">Skor R2</p>
                                                        <span class="text-[16px] font-extrabold"
                                                            :class="cat.scored_count_r2 === 0 ? 'text-[#94a3b8]' : 'text-[#1d4ed8]'"
                                                            x-text="formatScore(cat.capaian_r2)"></span>
                                                        <p class="text-[10px] text-[#64748b] font-medium">bobot <span x-text="Number(cat.bobot || 0).toFixed(0)"></span></p>
                                                    </div>
                                                </div>
                                            </template>
                                            <div class="w-9 h-9 rounded-full flex items-center justify-center bg-[#f1f5f9] border border-[#e2e8f0] group-hover:bg-[#e8f5e9] group-hover:border-[#c8e6c9] transition-all duration-300">
                                                <span class="transition-transform duration-300 inline-block" :class="openCategories[idx] ? 'rotate-180' : 'rotate-0'">
                                                    <i data-lucide="chevron-down" class="w-[20px] h-[20px] text-[#475569] group-hover:text-[#1b5e20]"></i>
                                                </span>
                                            </div>
                                        </div>
                                    </button>

                                    <div x-show="openCategories[idx]"
                                        style="display: none;"
                                        class="bg-[#fcfdfd] border-t border-[#f1f5f9]">
                                        <div class="divide-y divide-[#f1f5f9]">
                                            <template x-for="(item, iIdx) in cat.items" :key="iIdx">
                                                <div class="px-6 py-5 hover:bg-white transition-colors">
                                                    <div class="flex flex-col sm:flex-row sm:items-start justify-between gap-4 mb-4">
                                                        <div class="flex items-start gap-4">
                                                            <div class="w-7 h-7 rounded-lg bg-[#f1f5f9] flex items-center justify-center shrink-0 mt-0.5">
                                                                <span class="text-[12px] font-bold text-[#475569]" x-text="item.no"></span>
                                                            </div>
                                                            <p class="text-[14px] font-semibold text-[#1e293b] leading-relaxed max-w-[500px]" x-text="item.title"></p>
                                                        </div>

                                                        {{-- Single Reviewer Score Pill --}}
                                                        <template x-if="!adminReadonly">
                                                            <div class="shrink-0 flex flex-col items-end gap-1.5">
                                                                <template x-if="item.has_score">
                                                                    <div class="flex flex-col items-end">
                                                                        <span class="text-[9px] font-bold text-[#059669] uppercase tracking-[0.1em] mb-1">Skor Reviewer</span>
                                                                        <div class="flex items-center gap-1.5 bg-[#ecfdf5] border border-[#10b981]/20 px-3 py-1.5 rounded-lg">
                                                                            <i data-lucide="check-circle" class="w-3.5 h-3.5 text-[#059669]"></i>
                                                                            <span class="text-[13px] font-bold text-[#047857]" x-text="parseInt(item.score) + ' / ' + item.max"></span>
                                                                        </div>
                                                                    </div>
                                                                </template>
                                                                <template x-if="!item.has_score">
                                                                    <div class="flex flex-col items-end">
                                                                        <span class="text-[9px] font-bold text-[#94a3b8] uppercase tracking-[0.1em] mb-1">Status</span>
                                                                        <div class="flex items-center gap-1.5 bg-[#f8fafc] border border-[#cbd5e1] px-3 py-1.5 rounded-lg">
                                                                            <span class="text-[12px] font-bold text-[#94a3b8]">Belum Dinilai (0 / 5)</span>
                                                                        </div>
                                                                    </div>
                                                                </template>
                                                            </div>
                                                        </template>

                                                        {{-- Admin Mode: Skor Reviewer 1 & Skor Reviewer 2 Side-by-Side --}}
                                                        <template x-if="adminReadonly">
                                                            <div class="shrink-0 flex flex-wrap items-center sm:justify-end gap-2.5 ml-[44px] sm:ml-0">
                                                                {{-- Skor R1 --}}
                                                                <div class="flex flex-col items-start sm:items-end">
                                                                    <span class="text-[9px] font-bold text-[#059669] uppercase tracking-[0.08em] mb-1">Skor Reviewer 1</span>
                                                                    <template x-if="item.has_score_r1">
                                                                        <div class="flex items-center gap-1.5 bg-[#ecfdf5] border border-[#10b981]/25 px-3 py-1.5 rounded-lg">
                                                                            <i data-lucide="check-circle" class="w-3.5 h-3.5 text-[#059669]"></i>
                                                                            <span class="text-[13px] font-bold text-[#047857]" x-text="item.score_r1 + ' / ' + item.max"></span>
                                                                        </div>
                                                                    </template>
                                                                    <template x-if="!item.has_score_r1">
                                                                        <div class="flex items-center gap-1.5 bg-[#f8fafc] border border-[#cbd5e1] px-2.5 py-1.5 rounded-lg">
                                                                            <span class="text-[11px] font-bold text-[#94a3b8]">Belum Dinilai</span>
                                                                        </div>
                                                                    </template>
                                                                </div>

                                                                {{-- Skor R2 --}}
                                                                <div class="flex flex-col items-start sm:items-end">
                                                                    <span class="text-[9px] font-bold text-[#2563eb] uppercase tracking-[0.08em] mb-1">Skor Reviewer 2</span>
                                                                    <template x-if="item.has_score_r2">
                                                                        <div class="flex items-center gap-1.5 bg-[#eff6ff] border border-[#3b82f6]/25 px-3 py-1.5 rounded-lg">
                                                                            <i data-lucide="check-circle" class="w-3.5 h-3.5 text-[#2563eb]"></i>
                                                                            <span class="text-[13px] font-bold text-[#1d4ed8]" x-text="item.score_r2 + ' / ' + item.max"></span>
                                                                        </div>
                                                                    </template>
                                                                    <template x-if="!item.has_score_r2">
                                                                        <div class="flex items-center gap-1.5 bg-[#f8fafc] border border-[#cbd5e1] px-2.5 py-1.5 rounded-lg">
                                                                            <span class="text-[11px] font-bold text-[#94a3b8]">Belum Dinilai</span>
                                                                        </div>
                                                                    </template>
                                                                </div>
                                                            </div>
                                                        </template>
                                                    </div>

                                                    <div class="ml-[44px] space-y-4">
                                                        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                                                            <div class="space-y-1.5">
                                                                <p class="text-[11px] font-bold text-[#64748b] uppercase tracking-wider flex items-center gap-1.5">
                                                                    <i data-lucide="message-square" class="w-3.5 h-3.5"></i> Jawaban Peserta
                                                                </p>
                                                                <div class="bg-white border border-[#f1f5f9] rounded-lg p-3 text-[13px] text-[#334155] font-medium leading-relaxed shadow-sm whitespace-pre-line" x-text="item.jawaban"></div>
                                                            </div>
                                                            <div class="space-y-1.5">
                                                                <p class="text-[11px] font-bold text-[#64748b] uppercase tracking-wider flex items-center gap-1.5">
                                                                    <i data-lucide="link" class="w-3.5 h-3.5"></i> Tautan Bukti
                                                                </p>
                                                                <div class="bg-white border border-[#f1f5f9] rounded-lg p-3 shadow-sm overflow-hidden">
                                                                    <template x-if="item.tautan">
                                                                        <a :href="item.tautan" target="_blank"
                                                                            class="text-[13px] font-bold text-[#1b5e20] hover:text-[#15461c] hover:underline flex items-center gap-2 truncate">
                                                                            <i data-lucide="external-link" class="w-3.5 h-3.5 shrink-0"></i>
                                                                            <span class="truncate" x-text="item.tautan"></span>
                                                                        </a>
                                                                    </template>
                                                                    <template x-if="!item.tautan">
                                                                        <span class="text-[13px] text-[#94a3b8] italic">Tidak ada lampiran</span>
                                                                    </template>
                                                                </div>
                                                            </div>
                                                        </div>

                                                        {{-- Single Reviewer Mode: Catatan Reviewer --}}
                                                        <template x-if="!adminReadonly && item.catatan">
                                                            <div class="bg-gradient-to-r from-[#fffbeb] to-[#fffde0] border-l-4 border-[#f59e0b] rounded-r-lg p-4 shadow-sm mt-3">
                                                                <p class="text-[11px] font-bold text-[#92400e] uppercase tracking-widest mb-1.5 flex items-center gap-2">
                                                                    <i data-lucide="info" class="w-4 h-4"></i> Catatan Reviewer
                                                                </p>
                                                                <p class="text-[13px] font-semibold text-[#78350f] leading-relaxed whitespace-pre-line" x-text="item.catatan"></p>
                                                            </div>
                                                        </template>

                                                        {{-- Admin Mode: Catatan Reviewer 1 & Catatan Reviewer 2 --}}
                                                        <template x-if="adminReadonly">
                                                            <div class="grid grid-cols-1 md:grid-cols-2 gap-4 pt-1">
                                                                {{-- Catatan R1 --}}
                                                                <div class="rounded-r-lg rounded-l-sm border-l-4 p-3.5 shadow-xs"
                                                                    :class="item.catatan_r1 ? 'bg-gradient-to-r from-[#ecfdf5]/80 to-[#f0fdf4]/40 border-[#10b981]' : 'bg-slate-50 border-slate-300'">
                                                                    <div class="flex items-center justify-between gap-2 mb-1.5">
                                                                        <p class="text-[11px] font-bold uppercase tracking-wider flex items-center gap-1.5"
                                                                            :class="item.catatan_r1 ? 'text-[#065f46]' : 'text-slate-500'">
                                                                            <i data-lucide="message-square-text" class="w-3.5 h-3.5"></i> Catatan Reviewer 1
                                                                        </p>
                                                                        <span class="text-[10px] font-medium text-slate-500 truncate max-w-[140px]" x-text="Penugasan.reviewer_1_name || ''"></span>
                                                                    </div>
                                                                    <template x-if="item.catatan_r1">
                                                                        <p class="text-[13px] font-medium text-[#064e3b] leading-relaxed whitespace-pre-line" x-text="item.catatan_r1"></p>
                                                                    </template>
                                                                    <template x-if="!item.catatan_r1">
                                                                        <p class="text-[12px] text-slate-400 italic">Belum ada catatan dari Reviewer 1</p>
                                                                    </template>
                                                                </div>

                                                                {{-- Catatan R2 --}}
                                                                <div class="rounded-r-lg rounded-l-sm border-l-4 p-3.5 shadow-xs"
                                                                    :class="item.catatan_r2 ? 'bg-gradient-to-r from-[#eff6ff]/80 to-[#f8fafc] border-[#3b82f6]' : 'bg-slate-50 border-slate-300'">
                                                                    <div class="flex items-center justify-between gap-2 mb-1.5">
                                                                        <p class="text-[11px] font-bold uppercase tracking-wider flex items-center gap-1.5"
                                                                            :class="item.catatan_r2 ? 'text-[#1e40af]' : 'text-slate-500'">
                                                                            <i data-lucide="message-square-text" class="w-3.5 h-3.5"></i> Catatan Reviewer 2
                                                                        </p>
                                                                        <span class="text-[10px] font-medium text-slate-500 truncate max-w-[140px]" x-text="Penugasan.reviewer_2_name || ''"></span>
                                                                    </div>
                                                                    <template x-if="item.catatan_r2">
                                                                        <p class="text-[13px] font-medium text-[#1e3a8a] leading-relaxed whitespace-pre-line" x-text="item.catatan_r2"></p>
                                                                    </template>
                                                                    <template x-if="!item.catatan_r2">
                                                                        <p class="text-[12px] text-slate-400 italic">Belum ada catatan dari Reviewer 2</p>
                                                                    </template>
                                                                </div>
                                                            </div>
                                                        </template>
                                                    </div>
                                                </div>
                                            </template>
                                        </div>
                                    </div>
                                </div>
                            </template>
                        </div>

                        {{-- Catatan Penilaian (Executive Summary) Hasil Card (tampil setelah finalisasi / GRADED+) --}}
                        <template x-if="!adminReadonly && ['GRADED', 'FINALIZED', 'PUBLISHED'].includes(Penugasan.status)">
                            <div class="bg-white border border-[#e0e0e0] rounded-xl p-6 shadow-sm">
                                <div class="flex items-center gap-3 pb-3 border-b border-slate-100 mb-3">
                                    <div class="w-9 h-9 rounded-lg bg-emerald-50 text-[#1b5e20] flex items-center justify-center shrink-0 border border-emerald-100">
                                        <i data-lucide="clipboard-signature" class="w-5 h-5"></i>
                                    </div>
                                    <div>
                                        <h4 class="font-bold text-[#1d293d] text-[15px]">Catatan Penilaian (Executive Summary)</h4>
                                        <p class="text-[11px] text-[#64748b]">Ulasan menyeluruh yang dicantumkan pada laporan resume hasil penilaian</p>
                                    </div>
                                </div>
                                <template x-if="catatan_penilaian && catatan_penilaian.trim().length > 0">
                                    <p class="text-[13px] text-slate-700 leading-relaxed whitespace-pre-line" x-text="catatan_penilaian"></p>
                                </template>
                                <template x-if="!catatan_penilaian || catatan_penilaian.trim().length === 0">
                                    <p class="text-[13px] text-slate-400 italic">catatan belum terisi</p>
                                </template>
                            </div>
                        </template>

                        {{-- Admin Mode: Catatan Penilaian (Executive Summary) Reviewer 1 & 2 --}}
                        <template x-if="adminReadonly && ['GRADED', 'FINALIZED', 'PUBLISHED'].includes(Penugasan.status)">
                            <div class="bg-white border border-[#e0e0e0] rounded-xl p-6 shadow-sm">
                                <div class="flex items-center gap-3 pb-4 border-b border-slate-100 mb-4">
                                    <div class="w-9 h-9 rounded-lg bg-emerald-50 text-[#1b5e20] flex items-center justify-center shrink-0 border border-emerald-100">
                                        <i data-lucide="clipboard-signature" class="w-5 h-5"></i>
                                    </div>
                                    <div>
                                        <h4 class="font-bold text-[#1d293d] text-[15px]">Catatan Penilaian Akhir (Executive Summary)</h4>
                                        <p class="text-[11px] text-[#64748b]">Ulasan menyeluruh dari masing-masing reviewer saat finalisasi penilaian</p>
                                    </div>
                                </div>
                                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                                    <div class="rounded-xl border border-[#a7f3d0] bg-[#ecfdf5]/30 p-4">
                                        <div class="flex items-center justify-between gap-2 mb-2 pb-2 border-b border-emerald-100">
                                            <span class="text-[11px] font-bold uppercase tracking-wider text-[#047857]">Catatan Penilaian Reviewer 1</span>
                                            <span class="text-[11px] font-semibold text-slate-600 truncate" x-text="Penugasan.reviewer_1_name || 'Belum diplot'"></span>
                                        </div>
                                        <template x-if="catatan_penilaian_r1 && catatan_penilaian_r1.trim().length > 0">
                                            <p class="text-[13px] text-slate-700 leading-relaxed whitespace-pre-line" x-text="catatan_penilaian_r1"></p>
                                        </template>
                                        <template x-if="!catatan_penilaian_r1 || catatan_penilaian_r1.trim().length === 0">
                                            <p class="text-[13px] text-slate-400 italic">catatan belum terisi</p>
                                        </template>
                                    </div>

                                    <div class="rounded-xl border border-[#bfdbfe] bg-[#eff6ff]/30 p-4">
                                        <div class="flex items-center justify-between gap-2 mb-2 pb-2 border-b border-blue-100">
                                            <span class="text-[11px] font-bold uppercase tracking-wider text-[#1d4ed8]">Catatan Penilaian Reviewer 2</span>
                                            <span class="text-[11px] font-semibold text-slate-600 truncate" x-text="Penugasan.reviewer_2_name || 'Belum diplot'"></span>
                                        </div>
                                        <template x-if="catatan_penilaian_r2 && catatan_penilaian_r2.trim().length > 0">
                                            <p class="text-[13px] text-slate-700 leading-relaxed whitespace-pre-line" x-text="catatan_penilaian_r2"></p>
                                        </template>
                                        <template x-if="!catatan_penilaian_r2 || catatan_penilaian_r2.trim().length === 0">
                                            <p class="text-[13px] text-slate-400 italic">catatan belum terisi</p>
                                        </template>
                                    </div>
                                </div>
                            </div>
                        </template>
                    </div>

                </div>
            </div>

            {{-- Footer sticky area --}}
            <div x-show="!isDone && activeTab === 'penilaian'" class="bg-white border-t border-[#e2e8f0] px-[20px] md:px-[40px] py-[16px] flex flex-col sm:flex-row justify-between items-center gap-[16px] shrink-0 z-10 shadow-[0_-2px_10px_rgba(0,0,0,0.05)]">
                <div class="flex flex-col sm:flex-row items-start sm:items-center gap-[4px] sm:gap-[12px]">
                    <div class="flex items-center gap-[8px] text-[13px] font-bold text-[#1d293d]">
                        <span class="w-[8px] h-[8px] rounded-full bg-green-400 animate-pulse shrink-0"></span>
                        Pastikan Seluruh Nilai Sudah Terisi Sebelum Finalisasi
                    </div>
                    <span class="text-[12px] font-medium text-[#64748b]">Data tersimpan otomatis. Klik Finalisasi jika sudah yakin.</span>
                </div>
                <div class="flex items-center gap-[10px]">
                    {{-- Finalisasi Penilaian --}}
                    <button
                        @click="validateBeforeFinalize()"
                        :disabled="isLocking"
                        class="w-full sm:w-auto bg-[#1b5e20] hover:bg-[#15461c] disabled:opacity-60 text-white px-[24px] py-[10px] rounded-[8px] text-[14px] font-bold flex items-center justify-center gap-[8px] transition-colors shadow-sm focus:ring-4 focus:ring-[#1b5e20]/30 outline-none">
                        <i data-lucide="lock" class="w-[16px] h-[16px]"></i>
                        <span x-text="isLocking ? 'Menyimpan...' : 'Finalisasi Penilaian'"></span>
                    </button>
                </div>
            </div>

            {{-- Executive Summary / Catatan Penilaian Finalisasi Modal --}}
            <div x-show="showLockConfirm" x-cloak
                class="fixed inset-0 z-[100] flex items-center justify-center bg-black/60 backdrop-blur-sm px-4 py-6 overflow-y-auto"
                x-transition:enter="transition ease-out duration-200"
                x-transition:enter-start="opacity-0"
                x-transition:enter-end="opacity-100"
                x-transition:leave="transition ease-in duration-150"
                x-transition:leave-start="opacity-100"
                x-transition:leave-end="opacity-0">
                <div class="bg-white rounded-2xl shadow-2xl w-full max-w-[620px] p-6 sm:p-8 border border-slate-200 my-auto text-left"
                    @click.away="if (!isLocking) showLockConfirm = false">
                    
                    {{-- Header Modal --}}
                    <div class="flex items-start gap-4 mb-5 pb-4 border-b border-slate-100">
                        <div class="w-12 h-12 rounded-xl bg-emerald-50 text-[#1b5e20] flex items-center justify-center shrink-0 border border-emerald-100 shadow-sm">
                            <i data-lucide="clipboard-signature" class="w-6 h-6"></i>
                        </div>
                        <div class="flex-1 min-w-0">
                            <div class="flex items-center gap-2">
                                <h3 class="font-bold text-[#1d293d] text-lg">Catatan Penilaian / Executive Summary</h3>
                                <span class="bg-emerald-100 text-[#1b5e20] text-[11px] font-semibold px-2 py-0.5 rounded-full">Finalisasi</span>
                            </div>
                            <p class="text-xs text-slate-500 mt-0.5">
                                Masukkan ulasan menyeluruh untuk <strong class="text-slate-700 font-semibold" x-text="institusi.nama_institusi || 'Perguruan Tinggi'"></strong> yang akan diterbitkan pada Laporan Resume Hasil Penilaian.
                            </p>
                        </div>
                    </div>

                    {{-- Form Input Catatan Penilaian --}}
                    <div class="space-y-4">
                        <div>
                            <div class="flex items-center justify-between mb-1.5">
                                <label for="catatan_penilaian_input" class="text-xs font-bold text-slate-700 uppercase tracking-wider flex items-center gap-1.5">
                                    <i data-lucide="file-text" class="w-3.5 h-3.5 text-slate-400"></i> Catatan Penilaian (Executive Summary)
                                    <span class="text-rose-500">*</span>
                                </label>
                                <span class="text-xs font-semibold"
                                    :class="catatan_penilaian.trim().length >= 50 ? 'text-emerald-600' : 'text-slate-400'">
                                    <span x-text="catatan_penilaian.trim().length"></span> / 50 karakter
                                </span>
                            </div>

                            <textarea id="catatan_penilaian_input"
                                x-model="catatan_penilaian"
                                :disabled="isLocking"
                                rows="6"
                                placeholder="Tuliskan ulasan menyeluruh, evaluasi implementasi nilai Bela Negara, catatan improvisasi penelitian, pengabdian masyarakat, saran peningkatan fasilitas, dan rekomendasi target tindak lanjut bagi institusi ini (minimal 50 karakter)..."
                                class="w-full text-sm text-slate-800 bg-white border rounded-xl p-3.5 focus:ring-2 focus:ring-[#1b5e20]/20 focus:border-[#1b5e20] outline-none transition placeholder:text-slate-400 resize-y leading-relaxed"
                                :class="catatan_penilaian.trim().length > 0 && catatan_penilaian.trim().length < 50 ? 'border-amber-400 bg-amber-50/20' : (catatan_penilaian.trim().length >= 50 ? 'border-emerald-300 focus:border-[#1b5e20]' : 'border-slate-200')"></textarea>

                            <div class="flex items-center justify-between mt-1.5 text-xs">
                                <template x-if="catatan_penilaian.trim().length < 50">
                                    <span class="text-amber-600 font-medium flex items-center gap-1">
                                        <i data-lucide="alert-circle" class="w-3.5 h-3.5"></i>
                                        Minimal 50 karakter (kurang <span x-text="50 - catatan_penilaian.trim().length"></span> karakter lagi)
                                    </span>
                                </template>
                                <template x-if="catatan_penilaian.trim().length >= 50">
                                    <span class="text-emerald-600 font-medium flex items-center gap-1">
                                        <i data-lucide="check-circle-2" class="w-3.5 h-3.5"></i>
                                        Panjang karakter telah memenuhi syarat minimal
                                    </span>
                                </template>
                            </div>
                        </div>

                        {{-- Checkbox Konfirmasi Reviewer --}}
                        <div class="bg-slate-50 border border-slate-200 rounded-xl p-3.5 hover:bg-slate-100/60 transition-colors">
                            <label class="flex items-start gap-3 cursor-pointer select-none">
                                <input type="checkbox"
                                    x-model="konfirmasi_catatan"
                                    :disabled="isLocking"
                                    class="mt-0.5 w-4 h-4 text-[#1b5e20] rounded border-slate-300 focus:ring-[#1b5e20] cursor-pointer">
                                <span class="text-xs text-slate-700 font-medium leading-relaxed">
                                    kami, reviewer sudah menilai dan mengisi catatan penilaian
                                </span>
                            </label>
                        </div>

                        {{-- Notice Tindakan Final --}}
                        <div class="flex items-start gap-2.5 p-3 rounded-lg bg-emerald-50/70 border border-emerald-100 text-[11px] text-[#1b5e20] leading-relaxed">
                            <i data-lucide="info" class="w-4 h-4 shrink-0 mt-0.5 text-[#1b5e20]"></i>
                            <span>
                                Setelah difinalisasi, status peserta akan berubah menjadi <strong>GRADED</strong> dan lembar catatan ini akan dicetak langsung pada halaman depan Laporan Resume Hasil Penilaian.
                            </span>
                        </div>
                    </div>

                    {{-- Actions Modal --}}
                    <div class="flex items-center justify-end gap-3 mt-6 pt-4 border-t border-slate-100">
                        <button type="button"
                            @click="showLockConfirm = false"
                            :disabled="isLocking"
                            class="px-4 py-2.5 rounded-xl border border-slate-200 text-xs font-semibold text-slate-600 hover:bg-slate-50 hover:border-slate-300 transition-colors disabled:opacity-50">
                            Batal
                        </button>
                        <button type="button"
                            @click="lockReview()"
                            :disabled="catatan_penilaian.trim().length < 50 || !konfirmasi_catatan || isLocking"
                            class="px-5 py-2.5 rounded-xl bg-[#1b5e20] text-white text-xs font-bold hover:bg-[#15461c] transition-all flex items-center gap-2 shadow-sm disabled:opacity-50 disabled:cursor-not-allowed disabled:hover:bg-[#1b5e20]">
                            <template x-if="isLocking">
                                <div class="w-4 h-4 border-2 border-white/30 border-t-white rounded-full animate-spin"></div>
                            </template>
                            <template x-if="!isLocking">
                                <i data-lucide="lock" class="w-4 h-4"></i>
                            </template>
                            <span x-text="isLocking ? 'Memproses Finalisasi...' : 'Ya, Finalisasi Penilaian'"></span>
                        </button>
                    </div>
                </div>
            </div>

            {{-- ================================================================== --}}
            {{-- 🧭 FLOATING QUIZ NAVIGATION DRAWER                                --}}
            {{-- ================================================================== --}}
            <div x-show="!loading && activeTab === 'penilaian'" style="display:none;" x-cloak>
                {{-- Toggle Arrow Button --}}
                <button
                    type="button"
                    @click="drawerOpen = !drawerOpen"
                    class="fixed right-0 z-40 bg-[#1b5e20] text-white shadow-lg flex items-center justify-center"
                    :style="{
                  top: (typeof showBar !== 'undefined' && showBar) ? 'calc(120px + ((100vh - 120px) / 2) - 32px)' : 'calc(50vh - 32px)',
                  width: '28px',
                  height: '64px',
                  borderRadius: '8px 0 0 8px',
                  transition: 'top 0.3s ease'
              }"
                    :title="drawerOpen ? 'Tutup Navigator' : 'Buka Navigator'">
                    <svg xmlns="http://www.w3.org/2000/svg"
                        class="w-4 h-4 transition-transform duration-300"
                        viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                        <polyline points="15 18 9 12 15 6" />
                    </svg>
                </button>

                {{-- Drawer Backdrop --}}
                <div
                    x-show="drawerOpen"
                    x-transition.opacity.duration.200ms
                    @click="drawerOpen = false"
                    class="fixed inset-0 bg-black/20 z-30"
                    style="display:none;">
                </div>

                {{-- Drawer Panel --}}
                <div
                    x-show="drawerOpen"
                    x-transition:enter="transition ease-out duration-250"
                    x-transition:enter-start="translate-x-full"
                    x-transition:enter-end="translate-x-0"
                    x-transition:leave="transition ease-in duration-200"
                    x-transition:leave-start="translate-x-0"
                    x-transition:leave-end="translate-x-full"
                    class="fixed right-0 w-[280px] bg-white shadow-2xl z-40 flex flex-col"
                    :style="{
                  top: (typeof showBar !== 'undefined' && showBar) ? '120px' : '0px',
                  height: (typeof showBar !== 'undefined' && showBar) ? 'calc(100vh - 120px)' : '100vh',
                  transition: 'top 0.3s ease, height 0.3s ease'
              }">

                    {{-- Drawer Header --}}
                    <div class="px-4 py-4 border-b border-[#e0e0e0] flex items-center justify-between shrink-0">
                        <div>
                            <h3 class="font-bold text-[#1d293d] text-[13px] uppercase tracking-wide">Navigator</h3>
                            <p class="text-[11px] text-[#62748e] mt-0.5">
                                <span class="font-semibold text-[#1b5e20]" x-text="totalAnswered"></span>
                                / <span x-text="allQuestions.length"></span> dinilai
                                <template x-if="totalFlagged > 0">
                                    <span class="ml-2 text-red-500 font-semibold">
                                        · <span x-text="totalFlagged"></span> flag
                                    </span>
                                </template>
                            </p>
                        </div>
                        <button type="button" @click="drawerOpen = false" class="text-[#90a1b9] hover:text-[#45556c] p-1 rounded">
                            <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <line x1="18" y1="6" x2="6" y2="18" />
                                <line x1="6" y1="6" x2="18" y2="18" />
                            </svg>
                        </button>
                    </div>

                    {{-- Legend --}}
                    <div class="px-4 pt-3 pb-2 flex flex-wrap items-center gap-3 text-[10px] font-medium text-[#62748e] shrink-0">
                        <span class="flex items-center gap-1.5"><span class="w-3 h-3 rounded-sm bg-[#1b5e20]"></span> Dinilai</span>
                        <span class="flex items-center gap-1.5"><span class="w-3 h-3 rounded-sm bg-yellow-400"></span> Sebagian</span>
                        <span class="flex items-center gap-1.5"><span class="w-3 h-3 rounded-sm bg-[#e0e0e0]"></span> Kosong</span>
                        <span class="flex items-center gap-1.5"><span class="w-3 h-3 rounded-sm bg-red-500"></span> Ditandai</span>
                    </div>

                    {{-- Question Grid --}}
                    <div class="flex-1 overflow-y-auto px-4 py-2 space-y-5 pb-8">
                        <template x-for="(catData, ci) in rubrikData" :key="ci">
                            <div>
                                <p class="text-[10px] font-bold text-[#62748e] uppercase tracking-wider mb-2" x-text="catData.kategori"></p>
                                <div class="flex flex-wrap gap-1.5">
                                    <template x-for="q in catData.pertanyaan" :key="q.id">
                                        <button
                                            type="button"
                                            @click="scrollToQuestion(q.id)"
                                            :title="'Indikator ' + q.kode_pertanyaan + (isFlagged(q.id) ? ' (Flag)' : '') + (fillStatus(q.id) === 2 ? ' ✓' : fillStatus(q.id) === 1 ? ' (sebagian)' : '')"
                                            class="relative w-9 h-9 rounded text-[11px] font-bold transition-all duration-150 focus:outline-none hover:scale-110 hover:shadow-md overflow-hidden"
                                            :class="isFlagged(q.id) ? 'text-white' : fillStatus(q.id) === 2 ? 'text-white' : 'text-[#62748e]'"
                                            :style="isFlagged(q.id) ? 'background:#ef4444;' : fillStatus(q.id) === 2 ? 'background:#1b5e20;' : fillStatus(q.id) === 1 ? 'background:#facc15;' : 'background:#e0e0e0;'"
                                            x-text="q.kode_pertanyaan">
                                        </button>
                                    </template>
                                </div>
                            </div>
                        </template>
                    </div>
                </div>
            </div>
        </div>{{-- end !loading --}}
    </div>
</x-dynamic-component>