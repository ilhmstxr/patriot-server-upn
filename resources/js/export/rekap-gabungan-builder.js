/**
 * Client-side 4-Sheet ExcelJS Workbook Builder for "Rekap Gabungan & Cek Reviewer".
 *
 * Seluruh kalkulasi validasi, pewarnaan baris, dan perakitan workbook (.xlsx)
 * berjalan 100% di browser agar beban CPU & memori server tetap minimal.
 *
 * 4 Sheet yang dihasilkan:
 *  1. "Ringkasan Cek"      - Dashboard gabungan + legenda 4 warna + temuan validasi + tabel rekap per PT
 *  2. "Detail Rubrik"      - Seluruh butir rubrik dengan background baris penuh (Hijau/Kuning/Oranye/Merah) + Conditional Formatting
 *  3. "Progress Reviewer"  - Rekap progres pengisian R1/R2 per kategori A/B/C + cek sinkronisasi Detail Rubrik
 *  4. "Skor Reviewer"      - Skor akhir R1/R2/DB + hitung ulang bobot 20/30/50% + validasi pembulatan & pewarnaan 4 warna
 */

const FONT_NAME = 'Calibri';
const NUM_FMT_INT = '#,##0';
const NUM_FMT_DEC2 = '#,##0.00';
const NUM_FMT_PCT2 = '0.00%';

const PALETTE = {
    headerNavy: 'FF1F4E78',
    sectionBlue: 'FF2F5597',
    totalFill: 'FFD9E1F2',
    subtleFill: 'FFF3F6FA',
    white: 'FFFFFFFF',
    textDark: 'FF1F2937',
    textMuted: 'FF4B5563',
    borderGray: 'FFBFBFBF',

    // 4 Warna aturan status cek skor R1 vs R2
    greenFill: 'FFC6EFCE',
    greenText: 'FF006100',
    yellowFill: 'FFFFEB9C',
    yellowText: 'FF7F6000',
    orangeFill: 'FFF8CBAD',
    orangeText: 'FF9C4A00',
    redFill: 'FFFFC7CE',
    redText: 'FF9C0006',
};

const THIN_BORDER = {
    top: { style: 'thin', color: { argb: PALETTE.borderGray } },
    left: { style: 'thin', color: { argb: PALETTE.borderGray } },
    bottom: { style: 'thin', color: { argb: PALETTE.borderGray } },
    right: { style: 'thin', color: { argb: PALETTE.borderGray } },
};

const TOTAL_BORDER = {
    top: { style: 'medium', color: { argb: PALETTE.headerNavy } },
    left: { style: 'thin', color: { argb: 'FF808080' } },
    bottom: { style: 'double', color: { argb: PALETTE.headerNavy } },
    right: { style: 'thin', color: { argb: 'FF808080' } },
};

function solidFill(argb) {
    return {
        type: 'pattern',
        pattern: 'solid',
        fgColor: { argb },
    };
}

function round2(n) {
    return Math.round((Number(n) + Number.EPSILON) * 100) / 100;
}

function isFilledNum(v) {
    return v !== null && v !== undefined && v !== '' && Number.isFinite(Number(v));
}

function isFilledText(v) {
    return v !== null && v !== undefined && String(v).trim() !== '';
}

function sleep(ms, signal) {
    return new Promise((resolve, reject) => {
        if (signal?.aborted) {
            reject(new DOMException('Export dibatalkan.', 'AbortError'));
            return;
        }
        const t = setTimeout(() => {
            signal?.removeEventListener('abort', onAbort);
            resolve();
        }, ms);
        const onAbort = () => {
            clearTimeout(t);
            reject(new DOMException('Export dibatalkan.', 'AbortError'));
        };
        signal?.addEventListener('abort', onAbort, { once: true });
    });
}

function getToneColors(tone) {
    switch (tone) {
        case 'green':
            return { fill: PALETTE.greenFill, accent: PALETTE.greenText };
        case 'yellow':
            return { fill: PALETTE.yellowFill, accent: PALETTE.yellowText };
        case 'orange':
            return { fill: PALETTE.orangeFill, accent: PALETTE.orangeText };
        case 'red':
            return { fill: PALETTE.redFill, accent: PALETTE.redText };
        default:
            return { fill: PALETTE.white, accent: PALETTE.textDark };
    }
}

/**
 * Evaluasi aturan 4 warna untuk pasangan skor R1 & R2.
 */
function evaluateScorePair(s1, s2, c1 = null, c2 = null) {
    const has1 = isFilledNum(s1);
    const has2 = isFilledNum(s2);
    const v1 = has1 ? round2(Number(s1)) : null;
    const v2 = has2 ? round2(Number(s2)) : null;

    if (has1 && has2) {
        if (v1 === v2) {
            return {
                tone: 'green',
                status: 'Sama',
                note: 'Skor R1 & R2 sama',
            };
        }
        const diff = round2(Math.abs(v1 - v2));
        return {
            tone: 'yellow',
            status: 'Berbeda',
            note: `Skor R1 (${v1.toFixed(2)}) != R2 (${v2.toFixed(2)}), selisih ${diff.toFixed(2)}`,
        };
    }

    if (has1 || has2) {
        if (has1 && !has2) {
            return {
                tone: 'orange',
                status: 'Salah Satu',
                note: isFilledText(c2)
                    ? 'Hanya R1 terisi (R2 skor kosong, tetapi catatan_r2 terisi!)'
                    : 'Hanya R1 terisi (R2 kosong)',
            };
        }
        return {
            tone: 'orange',
            status: 'Salah Satu',
            note: isFilledText(c1)
                ? 'Hanya R2 terisi (R1 skor kosong, tetapi catatan_r1 terisi!)'
                : 'Hanya R2 terisi (R1 kosong)',
        };
    }

    return {
        tone: 'red',
        status: 'Kosong Keduanya',
        note: (isFilledText(c1) || isFilledText(c2))
            ? 'Skor R1 & R2 kosong (ada catatan terisi!)'
            : 'Skor R1 & R2 kosong keduanya',
    };
}

/**
 * Hitung seluruh agregat, detail rubrik, dan temuan validasi lintas 3 aspek di client.
 */
function computeRekapDataset(items, questions, categoryWeights = { A: 20, B: 30, C: 50 }) {
    const sortedItems = [...items].sort((a, b) =>
        String(a.nama_institusi || '').localeCompare(String(b.nama_institusi || ''), 'id', { sensitivity: 'base' })
    );

    const wA = Number(categoryWeights?.A ?? 20);
    const wB = Number(categoryWeights?.B ?? 30);
    const wC = Number(categoryWeights?.C ?? 50);

    let countKatA = 0;
    let countKatB = 0;
    let countKatC = 0;
    for (const q of questions) {
        const k = String(q.kat_code || 'A').toUpperCase();
        if (k === 'A') countKatA++;
        else if (k === 'B') countKatB++;
        else countKatC++;
    }
    const maxA = countKatA * 5;
    const maxB = countKatB * 5;
    const maxC = countKatC * 5;
    const totalWajib = questions.length;

    const detailRows = [];
    const ptSummaries = [];

    let globalSame = 0;
    let globalDiff = 0;
    let globalOne = 0;
    let globalNone = 0;
    let globalCatWithoutScore = 0;
    let ptSkorMatchCount = 0;
    let ptLengkapCount = 0;
    const ptWithRoundingDiff = [];
    const ptWithRedRows = [];

    for (const pt of sortedItems) {
        const responses = pt.responses && typeof pt.responses === 'object' ? pt.responses : {};

        let totalDijawabPt = 0;
        let terisiR1 = 0, r1A = 0, r1B = 0, r1C = 0;
        let terisiR2 = 0, r2A = 0, r2B = 0, r2C = 0;
        let sumR1A = 0, sumR1B = 0, sumR1C = 0;
        let sumR2A = 0, sumR2B = 0, sumR2C = 0;
        let sumSysA = 0, sumSysB = 0, sumSysC = 0;
        let same = 0, diff = 0, one = 0, none = 0;
        let catWithoutSkor = 0;

        for (const q of questions) {
            const resp = responses[String(q.id)] || null;
            if (resp !== null) {
                totalDijawabPt++;
            }

            const kat = String(q.kat_code || 'A').toUpperCase();
            const sysVal = resp && isFilledNum(resp.sys) ? round2(Number(resp.sys)) : 0;
            const s1 = resp && isFilledNum(resp.r1) ? round2(Number(resp.r1)) : null;
            const s2 = resp && isFilledNum(resp.r2) ? round2(Number(resp.r2)) : null;
            const c1 = resp?.c1 ?? null;
            const c2 = resp?.c2 ?? null;
            const jp = resp?.jp ?? null;

            if (kat === 'A') sumSysA += sysVal;
            else if (kat === 'B') sumSysB += sysVal;
            else sumSysC += sysVal;

            if (s1 !== null) {
                terisiR1++;
                if (kat === 'A') { r1A++; sumR1A += s1; }
                else if (kat === 'B') { r1B++; sumR1B += s1; }
                else { r1C++; sumR1C += s1; }
            } else if (isFilledText(c1)) {
                catWithoutSkor++;
            }

            if (s2 !== null) {
                terisiR2++;
                if (kat === 'A') { r2A++; sumR2A += s2; }
                else if (kat === 'B') { r2B++; sumR2B += s2; }
                else { r2C++; sumR2C += s2; }
            } else if (isFilledText(c2)) {
                catWithoutSkor++;
            }

            const evalRes = evaluateScorePair(s1, s2, c1, c2);
            if (evalRes.tone === 'green') same++;
            else if (evalRes.tone === 'yellow') diff++;
            else if (evalRes.tone === 'orange') one++;
            else none++;

            const selisihButir = round2(Math.abs((s1 ?? 0) - (s2 ?? 0)));
            const rataButir = round2(((s1 ?? 0) + (s2 ?? 0)) / 2);

            detailRows.push({
                penugasan_id: pt.penugasan_id,
                nama_institusi: pt.nama_institusi,
                nama_kategori: q.nama_kategori,
                kode_pertanyaan: q.kode_pertanyaan,
                teks_pertanyaan: q.teks_pertanyaan,
                jawaban_peserta: jp,
                skor_sistem: sysVal,
                reviewer_1: pt.nama_reviewer_1 || '',
                skor_r1: s1,
                catatan_r1: c1,
                reviewer_2: pt.nama_reviewer_2 || '',
                skor_r2: s2,
                catatan_r2: c2,
                selisih_skor: selisihButir,
                rata_rata_butir: rataButir,
                tone: evalRes.tone,
                status_cek_skor: evalRes.status,
                keterangan_cek: evalRes.note,
            });
        }

        const calcR1 = round2(
            (maxA > 0 ? (sumR1A / maxA) * wA : 0) +
            (maxB > 0 ? (sumR1B / maxB) * wB : 0) +
            (maxC > 0 ? (sumR1C / maxC) * wC : 0)
        );
        const calcR2 = round2(
            (maxA > 0 ? (sumR2A / maxA) * wA : 0) +
            (maxB > 0 ? (sumR2B / maxB) * wB : 0) +
            (maxC > 0 ? (sumR2C / maxC) * wC : 0)
        );
        const calcSys = round2(
            (maxA > 0 ? (sumSysA / maxA) * wA : 0) +
            (maxB > 0 ? (sumSysB / maxB) * wB : 0) +
            (maxC > 0 ? (sumSysC / maxC) * wC : 0)
        );
        const skorCampuran2Rev = round2((calcR1 + calcR2) / 2);
        const skorCampuranDinamis = skorCampuran2Rev;

        const dbR1 = round2(Number(pt.db_nilai_r1 ?? 0));
        const dbR2 = round2(Number(pt.db_nilai_r2 ?? 0));
        const dbRata = round2(Number(pt.db_rata_rata ?? 0));
        const dbSys = round2(Number(pt.db_skor_sistem ?? 0));

        const skorMatch = (
            Math.abs(calcR1 - dbR1) < 0.02 &&
            Math.abs(calcR2 - dbR2) < 0.02 &&
            Math.abs(calcSys - dbSys) < 0.02
        );
        if (skorMatch) ptSkorMatchCount++;

        const dbDiff = round2(skorCampuran2Rev - dbRata);
        if (dbDiff !== 0) {
            ptWithRoundingDiff.push(pt.penugasan_id);
        }

        const isLengkap = totalWajib > 0 && terisiR1 === totalWajib && terisiR2 === totalWajib;
        if (isLengkap) ptLengkapCount++;
        if (none > 0) ptWithRedRows.push(pt.nama_institusi);

        globalSame += same;
        globalDiff += diff;
        globalOne += one;
        globalNone += none;
        globalCatWithoutScore += catWithoutSkor;

        ptSummaries.push({
            penugasan_id: pt.penugasan_id,
            nama_institusi: pt.nama_institusi,
            tahun_periode: pt.tahun_periode,
            status: pt.status,
            nama_reviewer_1: pt.nama_reviewer_1 || '',
            nama_reviewer_2: pt.nama_reviewer_2 || '',
            total_rubrik_wajib: totalWajib,
            total_dijawab_pt: totalDijawabPt,
            terisi_r1: terisiR1,
            r1_kat_a: r1A,
            r1_kat_b: r1B,
            r1_kat_c: r1C,
            terisi_r2: terisiR2,
            r2_kat_a: r2A,
            r2_kat_b: r2B,
            r2_kat_c: r2C,
            same,
            diff,
            one,
            none,
            catWithoutSkor,
            calcR1,
            calcR2,
            calcSys,
            skor_akhir_pt_r1: calcR1,
            skor_akhir_pt_r2: calcR2,
            skor_akhir_campuran_2_reviewer: skorCampuran2Rev,
            skor_akhir_campuran_dinamis: skorCampuranDinamis,
            db_nilai_r1: dbR1,
            db_nilai_r2: dbR2,
            db_rata_rata: dbRata,
            db_skor_sistem: dbSys,
            selisih_skor_akhir: round2(Math.abs(calcR1 - calcR2)),
            progMatch: true,
            skorMatch,
            dbDiff,
            isLengkap,
        });
    }

    const skorSorted = [...ptSummaries].sort((a, b) => {
        if (b.skor_akhir_campuran_2_reviewer !== a.skor_akhir_campuran_2_reviewer) {
            return b.skor_akhir_campuran_2_reviewer - a.skor_akhir_campuran_2_reviewer;
        }
        return String(a.nama_institusi || '').localeCompare(String(b.nama_institusi || ''), 'id', { sensitivity: 'base' });
    });

    return {
        ptSummaries,
        skorSorted,
        detailRows,
        totalWajib,
        weights: { A: wA, B: wB, C: wC },
        globals: {
            ptCount: ptSummaries.length,
            totalButir: detailRows.length,
            same: globalSame,
            diff: globalDiff,
            one: globalOne,
            none: globalNone,
            catWithoutScore: globalCatWithoutScore,
            ptSkorMatchCount,
            ptLengkapCount,
            ptBelumLengkapCount: ptSummaries.length - ptLengkapCount,
            ptWithRoundingDiff,
            ptWithRedRows,
        },
    };
}

function styleHeaderRow(row, height = 28) {
    row.height = height;
    row.eachCell((cell) => {
        cell.font = { name: FONT_NAME, size: 10, bold: true, color: { argb: PALETTE.white } };
        cell.fill = solidFill(PALETTE.headerNavy);
        cell.border = THIN_BORDER;
        cell.alignment = { horizontal: 'center', vertical: 'center', wrapText: true };
    });
}

/**
 * Sheet 1: "Ringkasan Cek"
 */
function populateSheet1Summary(wb, dataset, filters) {
    const ws = wb.addWorksheet('Ringkasan Cek', {
        views: [{ showGridLines: true }],
    });

    const { ptSummaries, totalWajib, weights, globals } = dataset;
    const detEnd = Math.max(2, dataset.detailRows.length + 1);
    const totalCols = 24; // A..X

    const widths = [
        5, 13, 38, 13, 12,
        28, 28, 12, 10, 10,
        11, 11, 12, 11,
        13, 13, 15,
        17, 13, 14,
        14, 14, 15, 30,
    ];
    widths.forEach((w, i) => {
        ws.getColumn(i + 1).width = w;
    });

    // Row 1: Title Banner
    ws.mergeCells('A1:X1');
    const r1 = ws.getRow(1);
    r1.height = 28;
    const c1 = ws.getCell('A1');
    c1.value = 'REKAP GABUNGAN & VALIDASI PENILAIAN REVIEWER (DAFTAR PENUGASAN)';
    c1.font = { name: FONT_NAME, size: 14, bold: true, color: { argb: PALETTE.white } };
    c1.fill = solidFill(PALETTE.headerNavy);
    c1.alignment = { horizontal: 'left', vertical: 'center' };

    // Row 2: Subtitle
    ws.mergeCells('A2:X2');
    const r2 = ws.getRow(2);
    r2.height = 18;
    const filterParts = [];
    if (Array.isArray(filters?.ids) && filters.ids.length > 0) filterParts.push(`Terpilih: ${filters.ids.length} PT`);
    if (filters?.tahun_periode) filterParts.push(`Periode: ${filters.tahun_periode}`);
    if (filters?.status) filterParts.push(`Status: ${filters.status}`);
    if (filters?.search) filterParts.push(`Pencarian: "${filters.search}"`);
    const filterLabel = filterParts.length > 0 ? `  |  Filter: ${filterParts.join(', ')}` : '  |  Filter: Semua Data';
    const c2 = ws.getCell('A2');
    c2.value = `Bobot Nilai: Kat A ${weights.A}%, Kat B ${weights.B}%, Kat C ${weights.C}%  |  Total: ${globals.ptCount} PT (${globals.totalButir} butir)${filterLabel}`;
    c2.font = { name: FONT_NAME, size: 10, italic: true, color: { argb: PALETTE.textMuted } };
    c2.fill = solidFill(PALETTE.subtleFill);
    c2.alignment = { horizontal: 'left', vertical: 'center' };

    // Row 4: Section titles (Legend & Findings)
    ws.mergeCells('A4:H4');
    ws.mergeCells('J4:X4');
    const r4 = ws.getRow(4);
    r4.height = 22;
    const secLeft = ws.getCell('A4');
    secLeft.value = 'LEGENDA WARNA & RINGKASAN CEK SKOR R1 vs R2 (DETAIL RUBRIK)';
    secLeft.font = { name: FONT_NAME, size: 10, bold: true, color: { argb: PALETTE.white } };
    secLeft.fill = solidFill(PALETTE.sectionBlue);
    secLeft.alignment = { horizontal: 'left', vertical: 'center' };

    const secRight = ws.getCell('J4');
    secRight.value = 'RINGKASAN TEMUAN VALIDASI OTOMATIS';
    secRight.font = { name: FONT_NAME, size: 10, bold: true, color: { argb: PALETTE.white } };
    secRight.fill = solidFill(PALETTE.sectionBlue);
    secRight.alignment = { horizontal: 'left', vertical: 'center' };

    // Row 5: Sub-headers
    ws.mergeCells('C5:F5');
    ws.mergeCells('J5:M5');
    ws.mergeCells('N5:O5');
    ws.mergeCells('P5:X5');
    const r5 = ws.getRow(5);
    r5.height = 20;
    const setSubHdr = (col, text) => {
        const cell = r5.getCell(col);
        cell.value = text;
        cell.font = { name: FONT_NAME, size: 10, bold: true, color: { argb: PALETTE.white } };
        cell.fill = solidFill(PALETTE.headerNavy);
        cell.border = THIN_BORDER;
        cell.alignment = { horizontal: 'center', vertical: 'center', wrapText: true };
    };
    setSubHdr(1, 'Warna');
    setSubHdr(2, 'Status Cek');
    for (let c = 3; c <= 6; c++) setSubHdr(c, c === 3 ? 'Aturan Kondisi' : '');
    setSubHdr(7, 'Jumlah Butir');
    setSubHdr(8, 'Persentase');
    for (let c = 10; c <= 13; c++) setSubHdr(c, c === 10 ? 'Aspek Pengecekan' : '');
    for (let c = 14; c <= 15; c++) setSubHdr(c, c === 14 ? 'Hasil Cek' : '');
    for (let c = 16; c <= 24; c++) setSubHdr(c, c === 16 ? 'Keterangan' : '');

    // Dynamic Findings Text
    const roundingCount = globals.ptWithRoundingDiff.length;
    const roundingIdsPreview = globals.ptWithRoundingDiff.slice(0, 8).join(', ') +
        (globals.ptWithRoundingDiff.length > 8 ? ', ...' : '');
    const anomalyNote = globals.catWithoutScore > 0
        ? ` Ada ${globals.catWithoutScore} butir catatan terisi namun skor kosong.`
        : ' Tidak ada anomali catatan tanpa skor.';
    const redNote = globals.ptWithRedRows.length > 0
        ? ` (${globals.ptWithRedRows.length} PT memiliki butir merah/kosong keduanya).`
        : ' Tidak ada butir kosong keduanya.';

    const legendItems = [
        {
            row: 6,
            colorLabel: 'HIJAU',
            status: 'Sama',
            rule: 'Skor R1 & R2 keduanya terisi dan bernilai SAMA',
            count: globals.same,
            tone: 'green',
            findAspect: 'Sinkronisasi Progress vs Detail Rubrik',
            findRes: `${globals.ptCount}/${globals.ptCount} SESUAI`,
            findTone: 'green',
            findDesc: 'Jumlah terisi_r1, terisi_r2, dan rincian Kat A/B/C pada Progress 100% cocok dengan Detail Rubrik.',
        },
        {
            row: 7,
            colorLabel: 'KUNING',
            status: 'Berbeda',
            rule: 'Skor R1 & R2 keduanya terisi tetapi bernilai BERBEDA',
            count: globals.diff,
            tone: 'yellow',
            findAspect: 'Sinkronisasi Skor Akhir DB vs Hitung Detail',
            findRes: globals.ptSkorMatchCount === globals.ptCount
                ? `${globals.ptCount}/${globals.ptCount} SESUAI`
                : `${globals.ptSkorMatchCount}/${globals.ptCount} SESUAI`,
            findTone: globals.ptSkorMatchCount === globals.ptCount ? 'green' : 'orange',
            findDesc: `Perbandingan db_nilai_r1/r2 & db_skor_sistem terhadap hitung ulang bobot Kat A(${weights.A}%)+B(${weights.B}%)+C(${weights.C}%).`,
        },
        {
            row: 8,
            colorLabel: 'ORANYE',
            status: 'Salah Satu',
            rule: 'Hanya salah satu skor (R1 saja atau R2 saja) yang terisi',
            count: globals.one,
            tone: 'orange',
            findAspect: 'Selisih Pembulatan db_rata_rata',
            findRes: roundingCount === 0 ? '0 Beda' : `${roundingCount} PT Beda`,
            findTone: roundingCount === 0 ? 'green' : 'yellow',
            findDesc: roundingCount === 0
                ? 'Seluruh skor_akhir_campuran_2_reviewer sama persis dengan db_rata_rata.'
                : `ID [${roundingIdsPreview}] memiliki selisih antara skor campuran hasil hitung detail vs db_rata_rata (umumnya pembulatan .xx5).`,
        },
        {
            row: 9,
            colorLabel: 'MERAH',
            status: 'Kosong Keduanya',
            rule: 'Skor R1 & R2 KOSONG dua-duanya (belum dinilai)',
            count: globals.none,
            tone: 'red',
            findAspect: 'Kelengkapan Penilaian & Anomali Catatan',
            findRes: globals.ptBelumLengkapCount === 0
                ? 'Semua Lengkap'
                : `${globals.ptBelumLengkapCount} PT Belum ${totalWajib}/${totalWajib}`,
            findTone: globals.ptBelumLengkapCount === 0 && globals.catWithoutScore === 0 ? 'green' : 'orange',
            findDesc: `${globals.ptLengkapCount} PT lengkap (${totalWajib}/${totalWajib}), ${globals.ptBelumLengkapCount} PT belum lengkap.${redNote}${anomalyNote}`,
        },
    ];

    for (const li of legendItems) {
        const r = li.row;
        const row = ws.getRow(r);
        row.height = 28;
        ws.mergeCells(`C${r}:F${r}`);
        ws.mergeCells(`J${r}:M${r}`);
        ws.mergeCells(`N${r}:O${r}`);
        ws.mergeCells(`P${r}:X${r}`);

        const tc = getToneColors(li.tone);
        const fc = getToneColors(li.findTone);

        const cellColor = row.getCell(1);
        cellColor.value = li.colorLabel;
        cellColor.font = { name: FONT_NAME, size: 10, bold: true, color: { argb: tc.accent } };
        cellColor.fill = solidFill(tc.fill);
        cellColor.border = THIN_BORDER;
        cellColor.alignment = { horizontal: 'center', vertical: 'center' };

        const cellStatus = row.getCell(2);
        cellStatus.value = li.status;
        cellStatus.font = { name: FONT_NAME, size: 10, bold: true, color: { argb: tc.accent } };
        cellStatus.fill = solidFill(tc.fill);
        cellStatus.border = THIN_BORDER;
        cellStatus.alignment = { horizontal: 'center', vertical: 'center' };

        for (let c = 3; c <= 6; c++) {
            const cell = row.getCell(c);
            if (c === 3) cell.value = li.rule;
            cell.font = { name: FONT_NAME, size: 10, color: { argb: PALETTE.textDark } };
            cell.fill = solidFill(tc.fill);
            cell.border = THIN_BORDER;
            cell.alignment = { horizontal: 'left', vertical: 'center', wrapText: true };
        }

        const cellCount = row.getCell(7);
        cellCount.value = {
            formula: `COUNTIF('Detail Rubrik'!$P$2:$P$${detEnd},"${li.status}")`,
            result: li.count,
        };
        cellCount.numFmt = NUM_FMT_INT;
        cellCount.font = { name: FONT_NAME, size: 10, bold: true, color: { argb: tc.accent } };
        cellCount.fill = solidFill(tc.fill);
        cellCount.border = THIN_BORDER;
        cellCount.alignment = { horizontal: 'right', vertical: 'center' };

        const cellPct = row.getCell(8);
        cellPct.value = {
            formula: `IF($G$10>0,G${r}/$G$10,0)`,
            result: globals.totalButir > 0 ? li.count / globals.totalButir : 0,
        };
        cellPct.numFmt = NUM_FMT_PCT2;
        cellPct.font = { name: FONT_NAME, size: 10, bold: true, color: { argb: tc.accent } };
        cellPct.fill = solidFill(tc.fill);
        cellPct.border = THIN_BORDER;
        cellPct.alignment = { horizontal: 'right', vertical: 'center' };

        // Findings panel (J..X)
        for (let c = 10; c <= 13; c++) {
            const cell = row.getCell(c);
            if (c === 10) cell.value = li.findAspect;
            cell.font = { name: FONT_NAME, size: 10, bold: true, color: { argb: PALETTE.textDark } };
            cell.fill = solidFill(PALETTE.subtleFill);
            cell.border = THIN_BORDER;
            cell.alignment = { horizontal: 'left', vertical: 'center', wrapText: true };
        }
        for (let c = 14; c <= 15; c++) {
            const cell = row.getCell(c);
            if (c === 14) cell.value = li.findRes;
            cell.font = { name: FONT_NAME, size: 10, bold: true, color: { argb: fc.accent } };
            cell.fill = solidFill(fc.fill);
            cell.border = THIN_BORDER;
            cell.alignment = { horizontal: 'center', vertical: 'center', wrapText: true };
        }
        for (let c = 16; c <= 24; c++) {
            const cell = row.getCell(c);
            if (c === 16) cell.value = li.findDesc;
            cell.font = { name: FONT_NAME, size: 10, color: { argb: PALETTE.textDark } };
            cell.fill = solidFill(PALETTE.white);
            cell.border = THIN_BORDER;
            cell.alignment = { horizontal: 'left', vertical: 'center', wrapText: true };
        }
    }

    // Row 10: Total Legend
    ws.mergeCells('C10:F10');
    const r10 = ws.getRow(10);
    r10.height = 22;
    const setTotCell = (col, val, align = 'left', numFmt = null) => {
        const cell = r10.getCell(col);
        cell.value = val;
        cell.font = { name: FONT_NAME, size: 10, bold: true, color: { argb: PALETTE.textDark } };
        cell.fill = solidFill(PALETTE.totalFill);
        cell.border = TOTAL_BORDER;
        cell.alignment = { horizontal: align, vertical: 'center' };
        if (numFmt) cell.numFmt = numFmt;
    };
    setTotCell(1, 'TOTAL', 'center');
    setTotCell(2, 'Semua Butir', 'left');
    for (let c = 3; c <= 6; c++) setTotCell(c, c === 3 ? `${globals.ptCount} Institusi x ${totalWajib} Butir Rubrik` : '', 'left');
    setTotCell(7, { formula: 'SUM(G6:G9)', result: globals.totalButir }, 'right', NUM_FMT_INT);
    setTotCell(8, { formula: 'SUM(H6:H9)', result: globals.totalButir > 0 ? 1 : 0 }, 'right', NUM_FMT_PCT2);

    // Row 12: Main table banner
    ws.mergeCells('A12:X12');
    const r12 = ws.getRow(12);
    r12.height = 22;
    const c12 = ws.getCell('A12');
    c12.value = `REKAP GABUNGAN PER INSTITUSI (${globals.ptCount} PERGURUAN TINGGI)`;
    c12.font = { name: FONT_NAME, size: 10, bold: true, color: { argb: PALETTE.white } };
    c12.fill = solidFill(PALETTE.sectionBlue);
    c12.alignment = { horizontal: 'left', vertical: 'center' };

    // Row 13: Table Headers
    const headers = [
        'No', 'penugasan_id', 'nama_institusi', 'tahun_periode', 'status',
        'nama_reviewer_1', 'nama_reviewer_2', 'total_rubrik', 'terisi_r1', 'terisi_r2',
        'Sama\n(Hijau)', 'Berbeda\n(Kuning)', 'Salah Satu\n(Oranye)', 'Kosong\n(Merah)',
        'skor_akhir_r1', 'skor_akhir_r2', 'selisih_skor_akhir',
        'skor_campuran_2_rev', 'db_rata_rata', 'db_skor_sistem',
        'Cek Progress\nvs Detail', 'Cek Skor\nvs Detail', 'Cek Pembulatan\nDB', 'Status Kelengkapan',
    ];
    const r13 = ws.getRow(13);
    headers.forEach((h, i) => {
        r13.getCell(i + 1).value = h;
    });
    styleHeaderRow(r13, 30);

    // Data rows (Row 14..)
    const startRow = 14;
    let sumR1Fill = 0, sumR2Fill = 0, sumS1 = 0, sumS2 = 0, sumSel = 0, sumCamp = 0, sumDbAvg = 0, sumSys = 0;

    ptSummaries.forEach((pt, idx) => {
        const r = startRow + idx;
        const row = ws.getRow(r);
        row.height = 22;

        sumR1Fill += pt.terisi_r1;
        sumR2Fill += pt.terisi_r2;
        sumS1 += pt.skor_akhir_pt_r1;
        sumS2 += pt.skor_akhir_pt_r2;
        sumSel += pt.selisih_skor_akhir;
        sumCamp += pt.skor_akhir_campuran_2_reviewer;
        sumDbAvg += pt.db_rata_rata;
        sumSys += pt.db_skor_sistem;

        const dbStatus = pt.dbDiff === 0
            ? 'SESUAI'
            : `BEDA ${pt.dbDiff > 0 ? '+' : ''}${pt.dbDiff.toFixed(2)}`;
        const kelText = pt.isLengkap
            ? `Lengkap (${totalWajib}/${totalWajib})`
            : (pt.none > 0
                ? `Belum Lengkap (R1:${pt.terisi_r1}, R2:${pt.terisi_r2}, Kosong:${pt.none})`
                : `Belum Lengkap (R1:${pt.terisi_r1}, R2:${pt.terisi_r2})`);
        const kelTone = pt.isLengkap ? 'green' : (pt.none > 0 ? 'red' : 'orange');

        const vals = [
            idx + 1,
            pt.penugasan_id,
            pt.nama_institusi,
            pt.tahun_periode,
            pt.status,
            pt.nama_reviewer_1,
            pt.nama_reviewer_2,
            pt.total_rubrik_wajib,
            pt.terisi_r1,
            pt.terisi_r2,
            { formula: `COUNTIFS('Detail Rubrik'!$A$2:$A$${detEnd},B${r},'Detail Rubrik'!$P$2:$P$${detEnd},"Sama")`, result: pt.same },
            { formula: `COUNTIFS('Detail Rubrik'!$A$2:$A$${detEnd},B${r},'Detail Rubrik'!$P$2:$P$${detEnd},"Berbeda")`, result: pt.diff },
            { formula: `COUNTIFS('Detail Rubrik'!$A$2:$A$${detEnd},B${r},'Detail Rubrik'!$P$2:$P$${detEnd},"Salah Satu")`, result: pt.one },
            { formula: `COUNTIFS('Detail Rubrik'!$A$2:$A$${detEnd},B${r},'Detail Rubrik'!$P$2:$P$${detEnd},"Kosong Keduanya")`, result: pt.none },
            pt.skor_akhir_pt_r1,
            pt.skor_akhir_pt_r2,
            { formula: `ABS(O${r}-P${r})`, result: pt.selisih_skor_akhir },
            pt.skor_akhir_campuran_2_reviewer,
            pt.db_rata_rata,
            pt.db_skor_sistem,
            pt.progMatch ? 'SESUAI' : 'BEDA',
            pt.skorMatch ? 'SESUAI' : 'BEDA',
            dbStatus,
            kelText,
        ];

        vals.forEach((v, i) => {
            const col = i + 1;
            const cell = row.getCell(col);
            cell.value = v;
            cell.border = THIN_BORDER;
            cell.font = { name: FONT_NAME, size: 10, color: { argb: PALETTE.textDark } };
            cell.fill = solidFill(PALETTE.white);

            if ([1, 2, 4, 5].includes(col)) {
                cell.alignment = { horizontal: 'center', vertical: 'center' };
            } else if ([3, 6, 7].includes(col)) {
                cell.alignment = { horizontal: 'left', vertical: 'center', wrapText: true };
            } else if (col >= 8 && col <= 14) {
                cell.numFmt = NUM_FMT_INT;
                cell.alignment = { horizontal: 'right', vertical: 'center' };
            } else if (col >= 15 && col <= 20) {
                cell.numFmt = NUM_FMT_DEC2;
                cell.alignment = { horizontal: 'right', vertical: 'center' };
            } else {
                cell.alignment = { horizontal: 'center', vertical: 'center', wrapText: true };
            }
        });

        // Accent coloring on status / count cells
        const paintTone = (col, tone, bold = false) => {
            const tc = getToneColors(tone);
            const cell = row.getCell(col);
            cell.fill = solidFill(tc.fill);
            if (bold) {
                cell.font = { name: FONT_NAME, size: 10, bold: true, color: { argb: tc.accent } };
            }
        };

        paintTone(9, pt.terisi_r1 === totalWajib ? 'green' : 'orange');
        paintTone(10, pt.terisi_r2 === totalWajib ? 'green' : 'orange');
        if (pt.same > 0) paintTone(11, 'green');
        if (pt.diff > 0) paintTone(12, 'yellow');
        if (pt.one > 0) paintTone(13, 'orange');
        if (pt.none > 0) paintTone(14, 'red');
        paintTone(17, pt.selisih_skor_akhir === 0 ? 'green' : 'yellow');
        paintTone(21, pt.progMatch ? 'green' : 'red', true);
        paintTone(22, pt.skorMatch ? 'green' : 'red', true);
        paintTone(23, pt.dbDiff === 0 ? 'green' : 'yellow', true);
        paintTone(24, kelTone, true);
    });

    // Total / Average Row
    const endRow = startRow + ptSummaries.length - 1;
    const tr = endRow + 1;
    const nPT = Math.max(1, ptSummaries.length);
    const totalRow = ws.getRow(tr);
    totalRow.height = 24;

    const totalVals = [
        '', '', `TOTAL / RATA-RATA (${ptSummaries.length} INSTITUSI)`, '', '', '', '',
        { formula: `SUM(H${startRow}:H${endRow})`, result: ptSummaries.length * totalWajib },
        { formula: `SUM(I${startRow}:I${endRow})`, result: sumR1Fill },
        { formula: `SUM(J${startRow}:J${endRow})`, result: sumR2Fill },
        { formula: `SUM(K${startRow}:K${endRow})`, result: globals.same },
        { formula: `SUM(L${startRow}:L${endRow})`, result: globals.diff },
        { formula: `SUM(M${startRow}:M${endRow})`, result: globals.one },
        { formula: `SUM(N${startRow}:N${endRow})`, result: globals.none },
        { formula: `AVERAGE(O${startRow}:O${endRow})`, result: round2(sumS1 / nPT) },
        { formula: `AVERAGE(P${startRow}:P${endRow})`, result: round2(sumS2 / nPT) },
        { formula: `AVERAGE(Q${startRow}:Q${endRow})`, result: round2(sumSel / nPT) },
        { formula: `AVERAGE(R${startRow}:R${endRow})`, result: round2(sumCamp / nPT) },
        { formula: `AVERAGE(S${startRow}:S${endRow})`, result: round2(sumDbAvg / nPT) },
        { formula: `AVERAGE(T${startRow}:T${endRow})`, result: round2(sumSys / nPT) },
        `${globals.ptCount}/${globals.ptCount} SESUAI`,
        `${globals.ptSkorMatchCount}/${globals.ptCount} SESUAI`,
        roundingCount === 0 ? '0 Beda' : `${roundingCount} Beda`,
        `${globals.ptLengkapCount} Lengkap / ${globals.ptBelumLengkapCount} Belum`,
    ];

    for (let c = 1; c <= totalCols; c++) {
        const cell = totalRow.getCell(c);
        cell.value = totalVals[c - 1];
        cell.font = { name: FONT_NAME, size: 10, bold: true, color: { argb: PALETTE.textDark } };
        cell.fill = solidFill(PALETTE.totalFill);
        cell.border = TOTAL_BORDER;

        if (c >= 8 && c <= 14) {
            cell.numFmt = NUM_FMT_INT;
            cell.alignment = { horizontal: 'right', vertical: 'center' };
        } else if (c >= 15 && c <= 20) {
            cell.numFmt = NUM_FMT_DEC2;
            cell.alignment = { horizontal: 'right', vertical: 'center' };
        } else if (c >= 21) {
            cell.alignment = { horizontal: 'center', vertical: 'center' };
        } else {
            cell.alignment = { horizontal: 'left', vertical: 'center' };
        }
    }
}

/**
 * Sheet 2: "Detail Rubrik" (Full-row background color Hijau / Kuning / Oranye / Merah + Conditional Formatting)
 */
async function populateSheet2Detail(wb, dataset, { signal, onProgress }) {
    const ws = wb.addWorksheet('Detail Rubrik', {
        views: [{ state: 'frozen', ySplit: 1 }],
    });

    const widths = [
        13, 34, 30, 15,
        36, 26, 12,
        26, 10, 34,
        26, 10, 34,
        13, 15,
        18, 38,
    ];
    widths.forEach((w, i) => {
        ws.getColumn(i + 1).width = w;
    });

    const headers = [
        'penugasan_id', 'nama_institusi', 'nama_kategori', 'kode_pertanyaan',
        'teks_pertanyaan', 'jawaban_peserta', 'skor_sistem',
        'reviewer_1', 'skor_r1', 'catatan_r1',
        'reviewer_2', 'skor_r2', 'catatan_r2',
        'selisih_skor', 'rata_rata_butir',
        'status_cek_skor', 'keterangan_cek',
    ];
    const hdrRow = ws.getRow(1);
    headers.forEach((h, i) => {
        hdrRow.getCell(i + 1).value = h;
    });
    styleHeaderRow(hdrRow, 26);

    const rows = dataset.detailRows;
    const totalRows = rows.length;

    for (let idx = 0; idx < totalRows; idx++) {
        if (idx > 0 && idx % 200 === 0) {
            onProgress?.({
                current: idx,
                total: totalRows,
                label: `Menyusun Detail Rubrik (${idx}/${totalRows} baris)...`,
            });
            await sleep(0, signal);
        }

        const d = rows[idx];
        const r = idx + 2;
        const tc = getToneColors(d.tone);
        const fill = solidFill(tc.fill);

        const formula = `IF(AND(I${r}="",L${r}=""),"Kosong Keduanya",IF(OR(I${r}="",L${r}=""),"Salah Satu",IF(I${r}=L${r},"Sama","Berbeda")))`;

        const vals = [
            d.penugasan_id,
            d.nama_institusi,
            d.nama_kategori,
            d.kode_pertanyaan,
            d.teks_pertanyaan,
            d.jawaban_peserta ?? '',
            d.skor_sistem,
            d.reviewer_1,
            d.skor_r1 !== null ? d.skor_r1 : null,
            d.catatan_r1 ?? '',
            d.reviewer_2,
            d.skor_r2 !== null ? d.skor_r2 : null,
            d.catatan_r2 ?? '',
            d.selisih_skor,
            d.rata_rata_butir,
            { formula, result: d.status_cek_skor },
            d.keterangan_cek,
        ];

        const row = ws.getRow(r);
        vals.forEach((v, i) => {
            const col = i + 1;
            const cell = row.getCell(col);
            cell.value = v;
            cell.fill = fill;
            cell.border = THIN_BORDER;

            if (col === 16) {
                cell.font = { name: FONT_NAME, size: 10, bold: true, color: { argb: tc.accent } };
                cell.alignment = { horizontal: 'center', vertical: 'top', wrapText: true };
            } else if (col === 1 || col === 4) {
                cell.font = { name: FONT_NAME, size: 10, color: { argb: PALETTE.textDark } };
                cell.alignment = { horizontal: 'center', vertical: 'top' };
            } else if ([7, 9, 12, 14, 15].includes(col)) {
                cell.font = { name: FONT_NAME, size: 10, color: { argb: PALETTE.textDark } };
                cell.numFmt = NUM_FMT_DEC2;
                cell.alignment = { horizontal: 'right', vertical: 'top' };
            } else {
                cell.font = { name: FONT_NAME, size: 10, color: { argb: PALETTE.textDark } };
                cell.alignment = { horizontal: 'left', vertical: 'top', wrapText: true };
            }
        });
    }

    const lastRow = Math.max(2, totalRows + 1);
    ws.autoFilter = `A1:Q${lastRow}`;

    // Conditional formatting dinamis agar jika user mengubah skor_r1 / skor_r2 di Excel, warna baris ikut update!
    ws.addConditionalFormatting({
        ref: `A2:Q${lastRow}`,
        rules: [
            {
                type: 'expression',
                priority: 1,
                formulae: ['AND($I2="",$L2="")'],
                style: { fill: solidFill(PALETTE.redFill) },
            },
            {
                type: 'expression',
                priority: 2,
                formulae: ['OR($I2="",$L2="")'],
                style: { fill: solidFill(PALETTE.orangeFill) },
            },
            {
                type: 'expression',
                priority: 3,
                formulae: ['AND($I2<>"",$L2<>"",$I2=$L2)'],
                style: { fill: solidFill(PALETTE.greenFill) },
            },
            {
                type: 'expression',
                priority: 4,
                formulae: ['AND($I2<>"",$L2<>"",$I2<>$L2)'],
                style: { fill: solidFill(PALETTE.yellowFill) },
            },
        ],
    });
}

/**
 * Sheet 3: "Progress Reviewer"
 */
function populateSheet3Progress(wb, dataset) {
    const ws = wb.addWorksheet('Progress Reviewer', {
        views: [{ state: 'frozen', ySplit: 1 }],
    });

    const widths = [
        13, 38, 13, 12, 28, 28,
        16, 15, 10, 10, 10, 10,
        10, 10, 10, 10,
        16, 16, 16, 32,
    ];
    widths.forEach((w, i) => {
        ws.getColumn(i + 1).width = w;
    });

    const headers = [
        'penugasan_id', 'nama_institusi', 'tahun_periode', 'status',
        'nama_reviewer_1', 'nama_reviewer_2', 'total_rubrik_wajib', 'total_dijawab_pt',
        'terisi_r1', 'r1_kat_a', 'r1_kat_b', 'r1_kat_c',
        'terisi_r2', 'r2_kat_a', 'r2_kat_b', 'r2_kat_c',
        'cek_terisi_r1_detail', 'cek_terisi_r2_detail', 'cek_sinkron_detail', 'status_progress',
    ];
    const hdrRow = ws.getRow(1);
    headers.forEach((h, i) => {
        hdrRow.getCell(i + 1).value = h;
    });
    styleHeaderRow(hdrRow, 28);

    const detEnd = Math.max(2, dataset.detailRows.length + 1);
    const totalWajib = dataset.totalWajib;

    dataset.ptSummaries.forEach((pt, idx) => {
        const r = idx + 2;
        const row = ws.getRow(r);
        row.height = 22;

        let tone, statusText;
        if (pt.terisi_r1 === totalWajib && pt.terisi_r2 === totalWajib) {
            tone = 'green';
            statusText = `Lengkap (R1 & R2 = ${totalWajib}/${totalWajib})`;
        } else if (pt.terisi_r1 === totalWajib || pt.terisi_r2 === totalWajib) {
            tone = 'orange';
            statusText = pt.terisi_r1 < totalWajib
                ? `R1 Belum Lengkap (${pt.terisi_r1}/${totalWajib})`
                : `R2 Belum Lengkap (${pt.terisi_r2}/${totalWajib})`;
        } else {
            tone = 'red';
            statusText = `R1 (${pt.terisi_r1}/${totalWajib}) & R2 (${pt.terisi_r2}/${totalWajib}) Belum Lengkap`;
        }

        const tc = getToneColors(tone);
        const fill = solidFill(tc.fill);

        const vals = [
            pt.penugasan_id,
            pt.nama_institusi,
            pt.tahun_periode,
            pt.status,
            pt.nama_reviewer_1,
            pt.nama_reviewer_2,
            pt.total_rubrik_wajib,
            pt.total_dijawab_pt,
            pt.terisi_r1,
            pt.r1_kat_a,
            pt.r1_kat_b,
            pt.r1_kat_c,
            pt.terisi_r2,
            pt.r2_kat_a,
            pt.r2_kat_b,
            pt.r2_kat_c,
            { formula: `COUNTIFS('Detail Rubrik'!$A$2:$A$${detEnd},A${r},'Detail Rubrik'!$I$2:$I$${detEnd},"<>")`, result: pt.terisi_r1 },
            { formula: `COUNTIFS('Detail Rubrik'!$A$2:$A$${detEnd},A${r},'Detail Rubrik'!$L$2:$L$${detEnd},"<>")`, result: pt.terisi_r2 },
            { formula: `IF(AND(I${r}=Q${r},M${r}=R${r}),"SESUAI","BEDA")`, result: 'SESUAI' },
            statusText,
        ];

        vals.forEach((v, i) => {
            const col = i + 1;
            const cell = row.getCell(col);
            cell.value = v;
            cell.fill = fill;
            cell.border = THIN_BORDER;

            if (col === 19 || col === 20) {
                cell.font = { name: FONT_NAME, size: 10, bold: true, color: { argb: tc.accent } };
                cell.alignment = { horizontal: 'center', vertical: 'center', wrapText: true };
            } else if ([1, 3, 4].includes(col)) {
                cell.font = { name: FONT_NAME, size: 10, color: { argb: PALETTE.textDark } };
                cell.alignment = { horizontal: 'center', vertical: 'center' };
            } else if (col >= 7 && col <= 18) {
                cell.font = { name: FONT_NAME, size: 10, color: { argb: PALETTE.textDark } };
                cell.numFmt = NUM_FMT_INT;
                cell.alignment = { horizontal: 'right', vertical: 'center' };
            } else {
                cell.font = { name: FONT_NAME, size: 10, color: { argb: PALETTE.textDark } };
                cell.alignment = { horizontal: 'left', vertical: 'center', wrapText: true };
            }
        });
    });

    const lastRow = Math.max(2, dataset.ptSummaries.length + 1);
    ws.autoFilter = `A1:T${lastRow}`;
}

/**
 * Sheet 4: "Skor Reviewer"
 */
function populateSheet4Skor(wb, dataset) {
    const ws = wb.addWorksheet('Skor Reviewer', {
        views: [{ state: 'frozen', ySplit: 1 }],
    });

    const widths = [
        13, 38, 12, 28, 14, 28, 14,
        20, 20, 12, 12, 13, 14,
        10, 10, 15, 15, 13,
        16, 13, 15, 48,
    ];
    widths.forEach((w, i) => {
        ws.getColumn(i + 1).width = w;
    });

    const headers = [
        'penugasan_id', 'nama_institusi', 'status',
        'nama_reviewer_1', 'skor_akhir_pt_r1',
        'nama_reviewer_2', 'skor_akhir_pt_r2',
        'skor_akhir_campuran_2_reviewer', 'skor_akhir_campuran_dinamis',
        'db_nilai_r1', 'db_nilai_r2', 'db_rata_rata', 'db_skor_sistem',
        'terisi_r1', 'terisi_r2',
        'hitung_r1_detail', 'hitung_r2_detail', 'selisih_r1_r2',
        'status_skor_r1_r2', 'cek_vs_detail', 'cek_db_rata_rata', 'catatan_validasi',
    ];
    const hdrRow = ws.getRow(1);
    headers.forEach((h, i) => {
        hdrRow.getCell(i + 1).value = h;
    });
    styleHeaderRow(hdrRow, 28);

    const totalWajib = dataset.totalWajib;

    dataset.skorSorted.forEach((pt, idx) => {
        const r = idx + 2;
        const row = ws.getRow(r);
        row.height = 24;

        const evalPair = evaluateScorePair(pt.skor_akhir_pt_r1, pt.skor_akhir_pt_r2);
        const tc = getToneColors(evalPair.tone);
        const fill = solidFill(tc.fill);

        const dbCheck = pt.dbDiff === 0
            ? 'SESUAI'
            : `BEDA ${pt.dbDiff > 0 ? '+' : ''}${pt.dbDiff.toFixed(2)}`;

        const notes = [];
        if (pt.terisi_r1 < totalWajib || pt.terisi_r2 < totalWajib) {
            notes.push(`Pengisian belum lengkap (R1=${pt.terisi_r1}/${totalWajib}, R2=${pt.terisi_r2}/${totalWajib}); butir kosong terhitung 0 pada skor akhir`);
        } else {
            notes.push(`Pengisian lengkap ${totalWajib}/${totalWajib}`);
        }
        if (pt.skor_akhir_pt_r1 === pt.skor_akhir_pt_r2 && pt.diff > 0) {
            notes.push(`Skor akhir sama (${pt.skor_akhir_pt_r1.toFixed(2)}) meski ${pt.diff} butir berbeda`);
        }
        if (pt.dbDiff !== 0) {
            notes.push(`Selisih pembulatan .xx5 pada db_rata_rata (${pt.dbDiff > 0 ? '+' : ''}${pt.dbDiff.toFixed(2)})`);
        }
        if (pt.catWithoutSkor > 0) {
            notes.push(`Ada ${pt.catWithoutSkor} butir catatan terisi namun skor kosong`);
        }

        const statusFormula = `IF(AND(E${r}="",G${r}=""),"Kosong Keduanya",IF(OR(E${r}="",G${r}=""),"Salah Satu",IF(E${r}=G${r},"Sama","Berbeda")))`;

        const vals = [
            pt.penugasan_id,
            pt.nama_institusi,
            pt.status,
            pt.nama_reviewer_1,
            pt.skor_akhir_pt_r1,
            pt.nama_reviewer_2,
            pt.skor_akhir_pt_r2,
            pt.skor_akhir_campuran_2_reviewer,
            pt.skor_akhir_campuran_dinamis,
            pt.db_nilai_r1,
            pt.db_nilai_r2,
            pt.db_rata_rata,
            pt.db_skor_sistem,
            pt.terisi_r1,
            pt.terisi_r2,
            pt.calcR1,
            pt.calcR2,
            { formula: `ABS(E${r}-G${r})`, result: pt.selisih_skor_akhir },
            { formula: statusFormula, result: evalPair.status },
            pt.skorMatch ? 'SESUAI' : 'BEDA',
            dbCheck,
            notes.join('; '),
        ];

        vals.forEach((v, i) => {
            const col = i + 1;
            const cell = row.getCell(col);
            cell.value = v;
            cell.fill = fill;
            cell.border = THIN_BORDER;

            if ([19, 20, 21].includes(col)) {
                cell.font = { name: FONT_NAME, size: 10, bold: true, color: { argb: tc.accent } };
                cell.alignment = { horizontal: 'center', vertical: 'center', wrapText: true };
            } else if ([1, 3].includes(col)) {
                cell.font = { name: FONT_NAME, size: 10, color: { argb: PALETTE.textDark } };
                cell.alignment = { horizontal: 'center', vertical: 'center' };
            } else if ([14, 15].includes(col)) {
                cell.font = { name: FONT_NAME, size: 10, color: { argb: PALETTE.textDark } };
                cell.numFmt = NUM_FMT_INT;
                cell.alignment = { horizontal: 'right', vertical: 'center' };
            } else if ([5, 7, 8, 9, 10, 11, 12, 13, 16, 17, 18].includes(col)) {
                cell.font = { name: FONT_NAME, size: 10, color: { argb: PALETTE.textDark } };
                cell.numFmt = NUM_FMT_DEC2;
                cell.alignment = { horizontal: 'right', vertical: 'center' };
            } else {
                cell.font = { name: FONT_NAME, size: 10, color: { argb: PALETTE.textDark } };
                cell.alignment = { horizontal: 'left', vertical: 'center', wrapText: true };
            }
        });
    });

    const lastRow = Math.max(2, dataset.skorSorted.length + 1);
    ws.autoFilter = `A1:V${lastRow}`;

    ws.addConditionalFormatting({
        ref: `A2:V${lastRow}`,
        rules: [
            {
                type: 'expression',
                priority: 1,
                formulae: ['AND($E2="",$G2="")'],
                style: { fill: solidFill(PALETTE.redFill) },
            },
            {
                type: 'expression',
                priority: 2,
                formulae: ['OR($E2="",$G2="")'],
                style: { fill: solidFill(PALETTE.orangeFill) },
            },
            {
                type: 'expression',
                priority: 3,
                formulae: ['AND($E2<>"",$G2<>"",$E2=$G2)'],
                style: { fill: solidFill(PALETTE.greenFill) },
            },
            {
                type: 'expression',
                priority: 4,
                formulae: ['AND($E2<>"",$G2<>"",$E2<>$G2)'],
                style: { fill: solidFill(PALETTE.yellowFill) },
            },
        ],
    });
}

/**
 * Entry point: susun workbook 4-sheet Rekap Gabungan sepenuhnya di browser.
 */
export async function buildRekapGabunganWorkbook({
    ExcelJS,
    items,
    rubrikQuestions,
    categoryWeights,
    filters = {},
    signal,
    onProgress,
}) {
    onProgress?.({
        current: 1,
        total: 100,
        label: `Menghitung validasi lintas ${items.length} PT & ${rubrikQuestions.length} butir rubrik...`,
    });
    await sleep(0, signal);

    const dataset = computeRekapDataset(items, rubrikQuestions, categoryWeights);

    const wb = new ExcelJS.Workbook();
    wb.creator = 'Patriot Metric';
    wb.created = new Date();
    wb.calcProperties.fullCalcOnLoad = true;

    onProgress?.({
        current: 15,
        total: 100,
        label: 'Menyusun Sheet 1: Ringkasan Cek...',
    });
    populateSheet1Summary(wb, dataset, filters);
    await sleep(0, signal);

    await populateSheet2Detail(wb, dataset, {
        signal,
        onProgress: ({ current, total, label }) => {
            const mapped = 20 + Math.round((current / Math.max(1, total)) * 60);
            onProgress?.({ current: mapped, total: 100, label });
        },
    });

    onProgress?.({
        current: 85,
        total: 100,
        label: 'Menyusun Sheet 3: Progress Reviewer...',
    });
    populateSheet3Progress(wb, dataset);
    await sleep(0, signal);

    onProgress?.({
        current: 95,
        total: 100,
        label: 'Menyusun Sheet 4: Skor Reviewer...',
    });
    populateSheet4Skor(wb, dataset);

    return {
        workbook: wb,
        stats: dataset.globals,
    };
}
