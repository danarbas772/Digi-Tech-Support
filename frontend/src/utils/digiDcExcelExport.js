import ExcelJS from 'exceljs';
import { normalizeGenderValue } from './genderHelper';

const SHIFT_WORK_CODES = ['X', 'A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'O', 'P'];
const SHIFT_SUMMARY_COLS = [
  { code: 'L',    bg: 'FFFFFF', fg: '000000', bold: true,  size: 12 },
  { code: 'X',    bg: '009999', fg: 'FFFFFF', bold: true,  size: 11 },
  { code: 'A',    bg: '009999', fg: 'FFFFFF', bold: true,  size: 11 },
  { code: 'B',    bg: '009999', fg: 'FFFFFF', bold: true,  size: 11 },
  { code: 'C',    bg: '009999', fg: 'FFFFFF', bold: true,  size: 11 },
  { code: 'D',    bg: '009999', fg: 'FFFFFF', bold: true,  size: 11 },
  { code: 'E',    bg: '009999', fg: 'FFFFFF', bold: true,  size: 11 },
  { code: 'F',    bg: '009999', fg: 'FFFFFF', bold: true,  size: 11 },
  { code: 'G',    bg: '009999', fg: 'FFFFFF', bold: true,  size: 11 },
  { code: 'H',    bg: '009999', fg: 'FFFFFF', bold: true,  size: 11 },
  { code: 'I',    bg: '009999', fg: 'FFFFFF', bold: true,  size: 11 },
  { code: 'O',    bg: '009999', fg: 'FFFFFF', bold: true,  size: 11 },
  { code: 'P',    bg: '009999', fg: 'FFFFFF', bold: true,  size: 11 },
  { code: 'TR1',  bg: '00B0F0', fg: '000000', bold: true,  size: 10 },
  { code: 'TR2',  bg: '385723', fg: 'FFFFFF', bold: true,  size: 10 },
  { code: 'CUTI', bg: '7030A0', fg: 'FFFFFF', bold: true,  size: 10 },
  { code: 'CTD',  bg: 'E11D48', fg: 'FFFFFF', bold: true,  size: 10 },
  { code: 'CTSK', bg: '92D050', fg: '000000', bold: true,  size: 10 },
];

const WEEKDAYS_EN = ['MONDAY', 'TUESDAY', 'WEDNESDAY', 'THURSDAY', 'FRIDAY', 'SATURDAY', 'SUNDAY'];

const THIN_BORDER = {
  top: { style: 'thin', color: { argb: 'FF000000' } },
  left: { style: 'thin', color: { argb: 'FF000000' } },
  bottom: { style: 'thin', color: { argb: 'FF000000' } },
  right: { style: 'thin', color: { argb: 'FF000000' } },
};

function colLetter(colIndex) {
  let n = colIndex;
  let str = '';
  while (n > 0) {
    const mod = (n - 1) % 26;
    str = String.fromCharCode(65 + mod) + str;
    n = Math.floor((n - 1) / 26);
  }
  return str;
}

function sanitizeSheetName(rawName, usedSet) {
  let base = String(rawName || 'JADWAL_CUTI_OFF')
    .replace(/[\\/?*[\]:]/g, ' ')
    .replace(/\s+/g, ' ')
    .trim();
  if (base.length > 31 && base.toUpperCase().startsWith('CSO ')) {
    base = base.slice(4).trim();
  }
  if (base.length > 31 && base.toUpperCase().startsWith('NON CSO - ')) {
    base = base.slice(10).trim();
  }
  base = base.replace(/MIDDLE MANAGEMENT /gi, 'MM ').trim();
  if (!base) base = 'JADWAL_CUTI_OFF';

  let candidate = base.slice(0, 31).trim();
  let counter = 2;
  while (usedSet.has(candidate.toUpperCase())) {
    const suffix = ` (${counter})`;
    candidate = base.slice(0, 31 - suffix.length).trim() + suffix;
    counter++;
  }
  usedSet.add(candidate.toUpperCase());
  return candidate;
}

function styleCell(cell, opts = {}) {
  const {
    bg = null,
    fg = '000000',
    bold = false,
    italic = false,
    size = 11,
    align = 'center',
    vAlign = 'middle',
    wrapText = false,
    border = true,
    numFmt = null,
  } = opts;

  if (bg) {
    cell.fill = {
      type: 'pattern',
      pattern: 'solid',
      fgColor: { argb: bg.length === 8 ? bg : `FF${bg.replace('#', '')}` },
    };
  }

  cell.font = {
    name: 'Calibri',
    size,
    bold: !!bold,
    italic: !!italic,
    color: { argb: fg.length === 8 ? fg : `FF${fg.replace('#', '')}` },
  };

  cell.alignment = {
    horizontal: align,
    vertical: vAlign,
    wrapText: !!wrapText,
  };

  if (border) {
    cell.border = THIN_BORDER;
  }

  if (numFmt) {
    cell.numFmt = numFmt;
  }
}

function styleRange(ws, r1, c1, r2, c2, opts) {
  for (let r = r1; r <= r2; r++) {
    const row = ws.getRow(r);
    for (let c = c1; c <= c2; c++) {
      styleCell(row.getCell(c), opts);
    }
  }
}

function formatStatusBadgeLabel(statusFilter) {
  const s = String(statusFilter || '').toUpperCase();
  if (s === 'PENDING') return 'PENGAJUAN NAKER (PENDING)';
  if (s === 'FORECAST' || s === 'APPROVED') return 'FORECAST DC (ACC DC)';
  if (s === 'ACTUAL') return 'JADWAL ACTUAL (ACC PERUSAHAAN)';
  return 'SEMUA STATUS JADWAL';
}

function buildMatrixWorksheet(workbook, sheetName, bannerTitle, matrixData, nakers, statusFilter) {
  const year = Number(matrixData.year || new Date().getFullYear());
  const month = Number(matrixData.month || (new Date().getMonth() + 1));
  const daysInMonth = Number(matrixData.days_in_month || 30);
  const dates = Array.isArray(matrixData.dates) ? matrixData.dates : [];

  const DATE_START_COL = 9;   // I
  const DATE_END_COL = 39;    // AM (31 slot tanggal tetap agar AN..BH konsisten)
  const SHIFT_START_COL = 40; // AN
  const SHIFT_END_COL = SHIFT_START_COL + SHIFT_SUMMARY_COLS.length - 1; // BE (18 kolom: L..CTSK)
  const COL_HARI_KERJA = SHIFT_END_COL + 1; // BF
  const COL_TOTAL_HARI = SHIFT_END_COL + 2; // BG
  const COL_KESESUAIAN = SHIFT_END_COL + 3; // BH
  const MAX_COL = COL_KESESUAIAN;

  const LAST_COL_LETTER = colLetter(MAX_COL);
  const LAST_DATE_COL_LETTER = colLetter(DATE_END_COL);
  const LAST_VISIBLE_DATE_COL = DATE_START_COL + daysInMonth - 1;
  const LAST_VISIBLE_DATE_LETTER = colLetter(LAST_VISIBLE_DATE_COL);
  const SHIFT_START_LETTER = colLetter(SHIFT_START_COL);
  const SHIFT_WORK_START_LETTER = colLetter(SHIFT_START_COL + 1); // AO (X)
  const SHIFT_END_LETTER = colLetter(SHIFT_END_COL);
  const COL_CUTI_INDEX = SHIFT_START_COL + SHIFT_SUMMARY_COLS.findIndex(s => s.code === 'CUTI');
  const COL_CUTI_LETTER = colLetter(COL_CUTI_INDEX);
  const COL_HARI_KERJA_LETTER = colLetter(COL_HARI_KERJA);
  const COL_TOTAL_HARI_LETTER = colLetter(COL_TOTAL_HARI);
  const COL_KESESUAIAN_LETTER = colLetter(COL_KESESUAIAN);

  const ws = workbook.addWorksheet(sheetName, {
    properties: { tabColor: { argb: 'FFFFFF00' } },
    views: [
      {
        state: 'frozen',
        xSplit: 4,
        ySplit: 7,
        topLeftCell: 'E8',
        activeCell: 'E8',
        showGridLines: true,
        zoomScale: 75,
      },
    ],
    pageSetup: {
      orientation: 'landscape',
      paperSize: 9,
      fitToPage: true,
      fitToWidth: 1,
      fitToHeight: 0,
      margins: { left: 0.25, right: 0.25, top: 0.3, bottom: 0.3, header: 0.2, footer: 0.2 },
    },
  });

  // Set exact column widths matching template
  ws.getColumn(1).width = 8.8;   // NO
  ws.getColumn(2).width = 38.4;  // NAMA
  ws.getColumn(3).width = 20.0;  // USERNAME SIP
  ws.getColumn(4).width = 14.0;  // NO AKUN FINGER
  ws.getColumn(5).width = 12.5;  // JENIS KELAMIN
  ws.getColumn(6).width = 9.0;   // LEVEL
  ws.getColumn(7).width = 26.0;  // LAYANAN
  ws.getColumn(8).width = 26.0;  // TEAM LEADER

  for (let c = DATE_START_COL; c <= DATE_END_COL; c++) {
    const col = ws.getColumn(c);
    col.width = 7.2;
    const dayNum = c - DATE_START_COL + 1;
    if (dayNum > daysInMonth) {
      col.hidden = true;
    }
  }

  SHIFT_SUMMARY_COLS.forEach((s, idx) => {
    ws.getColumn(SHIFT_START_COL + idx).width = s.code.length >= 4 ? 6.2 : 5.4;
  });
  ws.getColumn(COL_HARI_KERJA).width = 12.0;
  ws.getColumn(COL_TOTAL_HARI).width = 9.0;
  ws.getColumn(COL_KESESUAIAN).width = 21.0;

  // ── ROW 1: YELLOW TITLE BANNER (A1:BH1) ──
  ws.getRow(1).height = 30;
  ws.mergeCells(`A1:${LAST_COL_LETTER}1`);
  const titleCell = ws.getCell('A1');
  titleCell.value = String(bannerTitle || 'DIGI DC - REKAP JADWAL CUTI & OFF').toUpperCase();
  styleRange(ws, 1, 1, 1, MAX_COL, {
    bg: 'FFFF00',
    fg: '000000',
    bold: true,
    size: 16,
    align: 'center',
    vAlign: 'middle',
    border: false,
  });

  ws.getRow(2).height = 12;
  ws.getRow(3).height = 12;

  // ── ROW 4: JADWAL + STATUS INFO ──
  ws.getRow(4).height = 20;
  ws.mergeCells('A4:C4');
  ws.getCell('A4').value = 'JADWAL';
  styleRange(ws, 4, 1, 4, 3, {
    bg: '009999',
    fg: 'FFFFFF',
    bold: true,
    size: 14,
    align: 'center',
    vAlign: 'middle',
    border: true,
  });

  ws.mergeCells('D4:H4');
  ws.getCell('D4').value = `${(matrixData.month_name || '').toUpperCase()} • ${formatStatusBadgeLabel(statusFilter)}`;
  styleRange(ws, 4, 4, 4, 8, {
    bg: 'E6FFFA',
    fg: '0F766E',
    bold: true,
    size: 10,
    align: 'center',
    vAlign: 'middle',
    border: true,
  });

  // ── ROWS 5..7: MAIN TABLE HEADERS ──
  ws.getRow(5).height = 17;
  ws.getRow(6).height = 16;
  ws.getRow(7).height = 18;

  const profileHeaders = [
    { col: 'A', label: 'NO', size: 12 },
    { col: 'B', label: 'NAMA', size: 12 },
    { col: 'C', label: 'USERNAME SIP', size: 11 },
    { col: 'D', label: 'NO AKUN FINGER', size: 11 },
    { col: 'E', label: 'JENIS KELAMIN', size: 11 },
    { col: 'F', label: 'LEVEL', size: 11 },
    { col: 'G', label: 'LAYANAN', size: 12 },
    { col: 'H', label: 'TEAM LEADER', size: 12 },
  ];

  profileHeaders.forEach((ph, idx) => {
    const colIdx = idx + 1;
    ws.mergeCells(`${ph.col}5:${ph.col}7`);
    ws.getCell(`${ph.col}5`).value = ph.label;
    styleRange(ws, 5, colIdx, 7, colIdx, {
      bg: '009999',
      fg: 'FFFFFF',
      bold: true,
      size: ph.size,
      align: 'center',
      vAlign: 'middle',
      wrapText: true,
    });
  });

  // Month Banner I5:AM5
  ws.mergeCells(`I5:${LAST_DATE_COL_LETTER}5`);
  const monthNamesEn = [
    'January', 'February', 'March', 'April', 'May', 'June',
    'July', 'August', 'September', 'October', 'November', 'December',
  ];
  ws.getCell('I5').value = {
    formula: 'TEXT(I7,"MMMM")',
    result: monthNamesEn[month - 1] || '',
  };
  styleRange(ws, 5, DATE_START_COL, 5, DATE_END_COL, {
    bg: '009999',
    fg: 'FFFFFF',
    bold: true,
    size: 12,
    align: 'center',
    vAlign: 'middle',
  });

  // Date columns I..AM rows 6 & 7
  for (let d = 1; d <= 31; d++) {
    const c = DATE_START_COL + d - 1;
    const cl = colLetter(c);
    const dMeta = dates[d - 1];

    if (d <= daysInMonth) {
      const jsDate = new Date(Date.UTC(year, month - 1, d));
      const dayNameEn = dMeta?.day_name_en || jsDate.toLocaleDateString('en-US', { weekday: 'long', timeZone: 'UTC' });
      const isWeekend = dMeta ? !!dMeta.is_weekend : (jsDate.getUTCDay() === 0 || jsDate.getUTCDay() === 6);

      ws.getCell(`${cl}6`).value = {
        formula: `TEXT(${cl}7,"dddd")`,
        result: dayNameEn,
      };
      styleCell(ws.getCell(`${cl}6`), {
        bg: isWeekend ? 'FF0000' : '009999',
        fg: 'FFFFFF',
        bold: isWeekend,
        size: 8.5,
        align: 'center',
        vAlign: 'middle',
      });

      if (d === 1) {
        ws.getCell(`${cl}7`).value = jsDate;
      } else {
        const prevCl = colLetter(c - 1);
        ws.getCell(`${cl}7`).value = {
          formula: `${prevCl}7+1`,
          result: jsDate,
        };
      }
      styleCell(ws.getCell(`${cl}7`), {
        bg: '009999',
        fg: 'FFFFFF',
        bold: true,
        size: 12,
        align: 'center',
        vAlign: 'middle',
        numFmt: 'dd',
      });
    } else {
      styleCell(ws.getCell(`${cl}6`), { bg: '009999', fg: 'FFFFFF', size: 8.5 });
      styleCell(ws.getCell(`${cl}7`), { bg: '009999', fg: 'FFFFFF', size: 12 });
    }
  }

  // JUMLAH SHIFT header (AN5:BE6)
  ws.mergeCells(`${SHIFT_START_LETTER}5:${SHIFT_END_LETTER}6`);
  ws.getCell(`${SHIFT_START_LETTER}5`).value = 'JUMLAH SHIFT';
  styleRange(ws, 5, SHIFT_START_COL, 6, SHIFT_END_COL, {
    bg: '009999',
    fg: 'FFFFFF',
    bold: true,
    size: 12,
    align: 'center',
    vAlign: 'middle',
  });

  SHIFT_SUMMARY_COLS.forEach((s, idx) => {
    const c = SHIFT_START_COL + idx;
    const cell = ws.getRow(7).getCell(c);
    cell.value = s.code;
    styleCell(cell, {
      bg: s.bg,
      fg: s.fg,
      bold: s.bold,
      size: s.size,
      align: 'center',
      vAlign: 'middle',
    });
  });

  // TOTAL HARI KERJA, TOTAL HARI, KESESUAIAN (BF5:BH7)
  const rightHeaders = [
    { col: COL_HARI_KERJA, letter: COL_HARI_KERJA_LETTER, label: 'TOTAL HARI KERJA' },
    { col: COL_TOTAL_HARI, letter: COL_TOTAL_HARI_LETTER, label: 'TOTAL HARI' },
    { col: COL_KESESUAIAN, letter: COL_KESESUAIAN_LETTER, label: 'KESESUAIAN JUMLAH PENJADWALAN' },
  ];
  rightHeaders.forEach(rh => {
    ws.mergeCells(`${rh.letter}5:${rh.letter}7`);
    ws.getCell(`${rh.letter}5`).value = rh.label;
    styleRange(ws, 5, rh.col, 7, rh.col, {
      bg: '009999',
      fg: 'FFFFFF',
      bold: true,
      size: 11,
      align: 'center',
      vAlign: 'middle',
      wrapText: true,
    });
  });

  // ── DATA ROWS (8 .. 7 + nakers.length) ──
  const DATA_START_ROW = 8;
  const safeNakers = nakers.length > 0 ? nakers : [];
  const DATA_END_ROW = Math.max(DATA_START_ROW, DATA_START_ROW + safeNakers.length - 1);

  safeNakers.forEach((nk, idx) => {
    const r = DATA_START_ROW + idx;
    const row = ws.getRow(r);
    row.height = 17;

    // A: NO
    row.getCell(1).value = idx + 1;
    styleCell(row.getCell(1), { bold: true, size: 11, align: 'center' });

    // B: NAMA
    row.getCell(2).value = nk.nama || '';
    styleCell(row.getCell(2), { bold: true, size: 11, align: 'left' });

    // C: USERNAME SIP
    row.getCell(3).value = nk.username_sip || '';
    styleCell(row.getCell(3), { bold: true, size: 11, align: 'center' });

    // D: NO AKUN FINGER
    const rawFinger = String(nk.finger_id ?? '').trim();
    row.getCell(4).value = /^\d+$/.test(rawFinger) ? Number(rawFinger) : rawFinger;
    styleCell(row.getCell(4), { bold: true, size: 11, align: 'center' });

    // E: JENIS KELAMIN
    const jk = normalizeGenderValue(nk.gender);
    row.getCell(5).value = jk;
    styleCell(row.getCell(5), {
      bg: jk === 'WANITA' ? 'F4B083' : (jk === 'PRIA' ? 'A5A5A5' : null),
      fg: '000000',
      bold: true,
      size: 11,
      align: 'center',
    });

    // F: LEVEL
    row.getCell(6).value = nk.level || 'CSO';
    styleCell(row.getCell(6), { bold: true, size: 11, align: 'center' });

    // G: LAYANAN (yellow highlight matching template)
    row.getCell(7).value = nk.layanan || '';
    styleCell(row.getCell(7), {
      bg: 'FFFF00',
      fg: '000000',
      bold: true,
      size: 10.5,
      align: 'center',
    });

    // H: TEAM LEADER
    row.getCell(8).value = nk.team_leader || '';
    styleCell(row.getCell(8), { bold: true, size: 10.5, align: 'center' });

    // I..AM: Daily cells
    let rowL = 0;
    let rowCuti = 0;
    let rowCtd = 0;
    let rowCtsk = 0;

    for (let d = 1; d <= 31; d++) {
      const c = DATE_START_COL + d - 1;
      const cell = row.getCell(c);

      if (d > daysInMonth) {
        styleCell(cell, { bold: true, size: 11, align: 'center' });
        continue;
      }

      const dayData = nk.days?.[d] || null;
      if (dayData) {
        const isCtd = dayData.request_type === 'CTD' || dayData.type === 'CTD';
        const isCtsk = dayData.type === 'CTSK' || dayData.request_type === 'CTSK_MELAHIRKAN' || dayData.request_type === 'CTSK_MENIKAH';
        const symbol = isCtd ? 'CTD' : (isCtsk ? 'CTSK' : (dayData.type === 'L' ? 'L' : 'CUTI'));
        cell.value = symbol;

        if (symbol === 'L') {
          rowL++;
          styleCell(cell, { bg: 'FFFFFF', fg: '000000', bold: true, size: 11, align: 'center' });
        } else if (symbol === 'CUTI') {
          rowCuti++;
          styleCell(cell, { bg: '7030A0', fg: 'FFFFFF', bold: true, size: 10, align: 'center' });
        } else if (symbol === 'CTSK') {
          rowCtsk++;
          styleCell(cell, { bg: '92D050', fg: '000000', bold: true, size: 10, align: 'center' });
        } else {
          rowCtd++;
          styleCell(cell, { bg: 'E11D48', fg: 'FFFFFF', bold: true, size: 10, align: 'center' });
        }

        const statusNote = dayData.company_approved
          ? 'Actual (ACC Perusahaan)'
          : (dayData.status === 'PENDING' ? 'Pengajuan Naker (Pending)' : (dayData.is_switched ? 'Forecast DC (Switch)' : 'Forecast DC (ACC DC)'));
        const noteLines = [`Status: ${statusNote}`];
        if (dayData.request_type === 'CTSK_MELAHIRKAN') noteLines.push('Jenis: CTSK Melahirkan');
        else if (dayData.request_type === 'CTSK_MENIKAH') noteLines.push('Jenis: CTSK Menikah');
        if (dayData.alasan) noteLines.push(`Alasan: ${dayData.alasan}`);
        if (dayData.switch_notes) noteLines.push(`Catatan DC: ${dayData.switch_notes}`);
        if (dayData.company_notes) noteLines.push(`ACC Perusahaan: ${dayData.company_notes}`);
        cell.note = noteLines.join('\n');
      } else {
        styleCell(cell, { bg: 'FFFFFF', fg: '000000', bold: true, size: 11, align: 'center' });
      }
    }

    // AN..BE: COUNTIF formulas per shift/status
    SHIFT_SUMMARY_COLS.forEach((s, sIdx) => {
      const c = SHIFT_START_COL + sIdx;
      const cl = colLetter(c);
      const cell = row.getCell(c);
      let res = 0;
      if (s.code === 'L') res = rowL;
      else if (s.code === 'CUTI') res = rowCuti;
      else if (s.code === 'CTD') res = rowCtd;
      else if (s.code === 'CTSK') res = rowCtsk;

      cell.value = {
        formula: `COUNTIF($I${r}:$AM${r},${cl}$7)`,
        result: res,
      };
      const isOverCuti = s.code === 'CUTI' && rowCuti > 2;
      styleCell(cell, {
        bg: isOverCuti ? 'FFC7CE' : null,
        fg: isOverCuti ? '9C0006' : '000000',
        bold: true,
        size: 11,
        align: 'center',
      });
    });

    // BF: TOTAL HARI KERJA
    const totalKerjaVal = rowCuti + rowCtd + rowCtsk;
    row.getCell(COL_HARI_KERJA).value = {
      formula: `SUM(${SHIFT_WORK_START_LETTER}${r}:${SHIFT_END_LETTER}${r})`,
      result: totalKerjaVal,
    };
    styleCell(row.getCell(COL_HARI_KERJA), { bold: true, size: 11, align: 'center' });

    // BG: TOTAL HARI
    const totalAllVal = rowL + rowCuti + rowCtd + rowCtsk;
    row.getCell(COL_TOTAL_HARI).value = {
      formula: `SUM(${SHIFT_START_LETTER}${r}:${SHIFT_END_LETTER}${r})`,
      result: totalAllVal,
    };
    styleCell(row.getCell(COL_TOTAL_HARI), { bold: true, size: 11, align: 'center' });

    // BH: KESESUAIAN JUMLAH PENJADWALAN
    const isSesuai = totalAllVal === daysInMonth;
    row.getCell(COL_KESESUAIAN).value = {
      formula: `IF(${COL_TOTAL_HARI_LETTER}${r}=${daysInMonth},"Sesuai","PERLU PENGECEKAN")`,
      result: isSesuai ? 'Sesuai' : 'PERLU PENGECEKAN',
    };
    styleCell(row.getCell(COL_KESESUAIAN), {
      bg: isSesuai ? 'C6EFCE' : 'FFC7CE',
      fg: isSesuai ? '006100' : '9C0006',
      bold: true,
      size: 10.5,
      align: 'center',
    });
  });

  // Keep a clean empty placeholder row if there are zero nakers so formulas remain valid
  if (safeNakers.length === 0) {
    const row = ws.getRow(DATA_START_ROW);
    row.height = 17;
    styleRange(ws, DATA_START_ROW, 1, DATA_START_ROW, MAX_COL, { size: 11 });
    ws.getCell(`B${DATA_START_ROW}`).value = 'Tidak ada data naker';
  }

  // ── SECTION: TOTAL SHIFTING AGENT (matches rows 20..38 of template) ──
  const sumStartRow = DATA_END_ROW + 2;
  ws.getRow(sumStartRow).height = 20;
  ws.mergeCells(`A${sumStartRow}:C${sumStartRow}`);
  ws.getCell(`A${sumStartRow}`).value = 'TOTAL SHIFTING AGENT';
  styleRange(ws, sumStartRow, 1, sumStartRow, 3, {
    bg: '009999',
    fg: 'FFFFFF',
    bold: true,
    size: 13,
    align: 'center',
    vAlign: 'middle',
  });

  const shiftRowsStart = sumStartRow + 1;
  const shiftRowsEnd = shiftRowsStart + SHIFT_WORK_CODES.length - 1;

  SHIFT_WORK_CODES.forEach((code, idx) => {
    const r = shiftRowsStart + idx;
    ws.getRow(r).height = 16;
    ws.mergeCells(`A${r}:C${r}`);
    ws.mergeCells(`D${r}:H${r}`);
    ws.getCell(`A${r}`).value = code;
    styleRange(ws, r, 1, r, 8, { bold: true, size: 11, align: 'center' });

    for (let d = 1; d <= daysInMonth; d++) {
      const c = DATE_START_COL + d - 1;
      const cl = colLetter(c);
      const cell = ws.getRow(r).getCell(c);
      cell.value = {
        formula: `COUNTIF(${cl}$${DATA_START_ROW}:${cl}$${DATA_END_ROW},$A${r})`,
        result: 0,
      };
      styleCell(cell, { bold: true, size: 11, align: 'center' });
    }
  });

  // ON DUTY row
  const onDutyRow = shiftRowsEnd + 1;
  ws.getRow(onDutyRow).height = 18;
  ws.mergeCells(`A${onDutyRow}:C${onDutyRow}`);
  ws.mergeCells(`D${onDutyRow}:H${onDutyRow}`);
  ws.getCell(`A${onDutyRow}`).value = 'ON DUTY';
  styleRange(ws, onDutyRow, 1, onDutyRow, LAST_VISIBLE_DATE_COL, {
    bg: '00B0F0',
    fg: 'FFFFFF',
    bold: true,
    size: 11,
    align: 'center',
  });
  for (let d = 1; d <= daysInMonth; d++) {
    const c = DATE_START_COL + d - 1;
    const cl = colLetter(c);
    ws.getRow(onDutyRow).getCell(c).value = {
      formula: `SUM(${cl}${shiftRowsStart}:${cl}${shiftRowsEnd})`,
      result: 0,
    };
  }

  // Compute daily totals from safeNakers
  const dailyL = {};
  const dailyCuti = {};
  const dailyCtd = {};
  const dailyCtsk = {};
  for (let d = 1; d <= daysInMonth; d++) {
    let cL = 0, cCuti = 0, cCtd = 0, cCtsk = 0;
    safeNakers.forEach(nk => {
      const cell = nk.days?.[d];
      if (!cell) return;
      if (cell.request_type === 'CTD' || cell.type === 'CTD') cCtd++;
      else if (cell.type === 'CTSK' || cell.request_type === 'CTSK_MELAHIRKAN' || cell.request_type === 'CTSK_MENIKAH') cCtsk++;
      else if (cell.type === 'L') cL++;
      else cCuti++;
    });
    dailyL[d] = cL;
    dailyCuti[d] = cCuti;
    dailyCtd[d] = cCtd;
    dailyCtsk[d] = cCtsk;
  }

  // L, CUTI, CTD, CTSK rows
  const offSummaryRows = [
    { code: 'L',    bg: 'FFFFFF', fg: '000000', counts: dailyL },
    { code: 'CUTI', bg: '7030A0', fg: 'FFFFFF', counts: dailyCuti },
    { code: 'CTD',  bg: 'E11D48', fg: 'FFFFFF', counts: dailyCtd },
    { code: 'CTSK', bg: '92D050', fg: '000000', counts: dailyCtsk },
  ];

  const offStartRow = onDutyRow + 1;
  offSummaryRows.forEach((item, idx) => {
    const r = offStartRow + idx;
    ws.getRow(r).height = 17;
    ws.mergeCells(`A${r}:C${r}`);
    ws.mergeCells(`D${r}:H${r}`);
    ws.getCell(`A${r}`).value = item.code;
    styleRange(ws, r, 1, r, LAST_VISIBLE_DATE_COL, {
      bg: item.bg,
      fg: item.fg,
      bold: true,
      size: 11,
      align: 'center',
    });

    for (let d = 1; d <= daysInMonth; d++) {
      const c = DATE_START_COL + d - 1;
      const cl = colLetter(c);
      ws.getRow(r).getCell(c).value = {
        formula: `COUNTIF(${cl}$${DATA_START_ROW}:${cl}$${DATA_END_ROW},$A${r})`,
        result: item.counts[d] || 0,
      };
    }
  });
  const cutiRow = offStartRow + 1;
  const ctskRow = offStartRow + offSummaryRows.length - 1;

  // OFF DUTY row
  const offDutyRow = ctskRow + 1;
  ws.getRow(offDutyRow).height = 18;
  ws.mergeCells(`A${offDutyRow}:C${offDutyRow}`);
  ws.mergeCells(`D${offDutyRow}:H${offDutyRow}`);
  ws.getCell(`A${offDutyRow}`).value = 'OFF DUTY';
  styleRange(ws, offDutyRow, 1, offDutyRow, LAST_VISIBLE_DATE_COL, {
    bg: '44546A',
    fg: 'FFFFFF',
    bold: true,
    size: 11,
    align: 'center',
  });
  for (let d = 1; d <= daysInMonth; d++) {
    const c = DATE_START_COL + d - 1;
    const cl = colLetter(c);
    const totalOffDay = (dailyL[d] || 0) + (dailyCuti[d] || 0) + (dailyCtd[d] || 0) + (dailyCtsk[d] || 0);
    ws.getRow(offDutyRow).getCell(c).value = {
      formula: `SUM(${cl}${offStartRow}:${cl}${ctskRow})`,
      result: totalOffDay,
    };
  }

  // ALL row
  const allRow = offDutyRow + 1;
  ws.getRow(allRow).height = 18;
  ws.mergeCells(`A${allRow}:C${allRow}`);
  ws.mergeCells(`D${allRow}:H${allRow}`);
  ws.getCell(`A${allRow}`).value = 'ALL';
  styleRange(ws, allRow, 1, allRow, LAST_VISIBLE_DATE_COL, {
    bg: 'F1F5F9',
    fg: '000000',
    bold: true,
    size: 11,
    align: 'center',
  });
  for (let d = 1; d <= daysInMonth; d++) {
    const c = DATE_START_COL + d - 1;
    const cl = colLetter(c);
    const totalOffDay = (dailyL[d] || 0) + (dailyCuti[d] || 0) + (dailyCtd[d] || 0) + (dailyCtsk[d] || 0);
    ws.getRow(allRow).getCell(c).value = {
      formula: `${cl}${onDutyRow}+${cl}${offDutyRow}`,
      result: totalOffDay,
    };
  }

  // ── HELPER FOR TARGET FSS & TARGET FSS FDB BLOCKS ──
  const buildTargetBlock = (startRow, titleText, isFdb = false, extraRefRow = null) => {
    ws.getRow(startRow).height = 20;
    ws.mergeCells(`A${startRow}:C${startRow}`);
    ws.getCell(`A${startRow}`).value = titleText;
    styleRange(ws, startRow, 1, startRow, 3, {
      bg: '009999',
      fg: 'FFFFFF',
      bold: true,
      size: 13,
      align: 'center',
    });

    const headerRow = startRow + 1;
    ws.getRow(headerRow).height = 17;
    ws.getRow(headerRow).getCell(1).value = 'SHIFT';
    WEEKDAYS_EN.forEach((dayName, idx) => {
      ws.getRow(headerRow).getCell(2 + idx).value = dayName;
    });
    styleRange(ws, headerRow, 1, headerRow, 8, {
      bg: '009999',
      fg: 'FFFFFF',
      bold: true,
      size: 10.5,
      align: 'center',
    });

    const bodyStart = headerRow + 1;
    const bodyEnd = bodyStart + SHIFT_WORK_CODES.length - 1;

    SHIFT_WORK_CODES.forEach((code, idx) => {
      const r = bodyStart + idx;
      const sumShiftRow = shiftRowsStart + idx;
      ws.getRow(r).height = 16;
      ws.getRow(r).getCell(1).value = code;
      styleCell(ws.getRow(r).getCell(1), { bold: true, size: 11, align: 'center' });

      for (let w = 2; w <= 8; w++) {
        ws.getRow(r).getCell(w).value = 0;
        styleCell(ws.getRow(r).getCell(w), { size: 11, align: 'center' });
      }

      for (let d = 1; d <= daysInMonth; d++) {
        const c = DATE_START_COL + d - 1;
        const cl = colLetter(c);
        ws.getRow(r).getCell(c).value = {
          formula: `${cl}${sumShiftRow}-INDEX($B${r}:$H${r},1,WEEKDAY(${cl}$7,2))`,
          result: 0,
        };
        styleCell(ws.getRow(r).getCell(c), { size: 11, align: 'center' });
      }
    });

    const totalRow = bodyEnd + 1;
    const diffRow = totalRow + 1;
    ws.getRow(totalRow).height = 24;
    ws.getRow(diffRow).height = 17;
    ws.getRow(totalRow).getCell(1).value = 'TOTAL/ SURPLUS';
    styleCell(ws.getRow(totalRow).getCell(1), {
      bold: true,
      size: 10,
      align: 'center',
      wrapText: true,
    });

    for (let w = 2; w <= 8; w++) {
      const wl = colLetter(w);
      ws.getRow(totalRow).getCell(w).value = {
        formula: `SUM(${wl}${bodyStart}:${wl}${bodyEnd})`,
        result: 0,
      };
      styleCell(ws.getRow(totalRow).getCell(w), { bold: true, size: 11, align: 'center' });

      ws.getRow(diffRow).getCell(w).value = {
        formula: `$A$${DATA_END_ROW}-${wl}${totalRow}`,
        result: safeNakers.length,
      };
      styleCell(ws.getRow(diffRow).getCell(w), { size: 11, align: 'center' });
    }

    for (let d = 1; d <= daysInMonth; d++) {
      const c = DATE_START_COL + d - 1;
      const cl = colLetter(c);
      const addRef = isFdb && extraRefRow ? `${cl}${extraRefRow}` : `${cl}${cutiRow}`;
      ws.getRow(totalRow).getCell(c).value = {
        formula: `SUM(${cl}${bodyStart}:${cl}${bodyEnd})+${addRef}`,
        result: isFdb ? (dailyCuti[d] || 0) : (dailyCuti[d] || 0),
      };
      styleCell(ws.getRow(totalRow).getCell(c), { bold: true, size: 11, align: 'center' });
    }

    return { bodyStart, bodyEnd, totalRow, diffRow };
  };

  const fssStart = allRow + 3;
  const fssMeta = buildTargetBlock(fssStart, 'TARGET FSS', false, null);
  const fdbStart = fssMeta.diffRow + 2;
  const fdbMeta = buildTargetBlock(fdbStart, 'TARGET FSS FDB', true, fssMeta.diffRow);

  // ── CONDITIONAL FORMATTING RULES (Excel native feedback) ──
  ws.addConditionalFormatting({
    ref: `${COL_CUTI_LETTER}${DATA_START_ROW}:${COL_CUTI_LETTER}${DATA_END_ROW}`,
    rules: [
      {
        type: 'cellIs',
        operator: 'greaterThan',
        formulae: [2],
        style: {
          fill: { type: 'pattern', pattern: 'solid', bgColor: { argb: 'FFFFC7CE' } },
          font: { color: { argb: 'FF9C0006' }, bold: true },
        },
      },
    ],
  });

  ws.addConditionalFormatting({
    ref: `${COL_KESESUAIAN_LETTER}${DATA_START_ROW}:${COL_KESESUAIAN_LETTER}${DATA_END_ROW}`,
    rules: [
      {
        type: 'containsText',
        operator: 'containsText',
        text: 'PERLU PENGECEKAN',
        style: {
          fill: { type: 'pattern', pattern: 'solid', bgColor: { argb: 'FFFFC7CE' } },
          font: { color: { argb: 'FF9C0006' }, bold: true },
        },
      },
      {
        type: 'containsText',
        operator: 'containsText',
        text: 'Sesuai',
        style: {
          fill: { type: 'pattern', pattern: 'solid', bgColor: { argb: 'FFC6EFCE' } },
          font: { color: { argb: 'FF006100' }, bold: true },
        },
      },
    ],
  });

  ws.addConditionalFormatting({
    ref: `I${fssMeta.bodyStart}:${LAST_VISIBLE_DATE_LETTER}${fssMeta.totalRow}`,
    rules: [
      {
        type: 'cellIs',
        operator: 'lessThan',
        formulae: [0],
        style: {
          fill: { type: 'pattern', pattern: 'solid', bgColor: { argb: 'FFFFC7CE' } },
          font: { color: { argb: 'FF9C0006' } },
        },
      },
      {
        type: 'cellIs',
        operator: 'greaterThan',
        formulae: [0],
        style: {
          fill: { type: 'pattern', pattern: 'solid', bgColor: { argb: 'FFC6EFCE' } },
          font: { color: { argb: 'FF006100' } },
        },
      },
    ],
  });

  ws.addConditionalFormatting({
    ref: `I${fdbMeta.bodyStart}:${LAST_VISIBLE_DATE_LETTER}${fdbMeta.totalRow}`,
    rules: [
      {
        type: 'cellIs',
        operator: 'lessThan',
        formulae: [0],
        style: {
          fill: { type: 'pattern', pattern: 'solid', bgColor: { argb: 'FFFFC7CE' } },
          font: { color: { argb: 'FF9C0006' } },
        },
      },
      {
        type: 'cellIs',
        operator: 'greaterThan',
        formulae: [0],
        style: {
          fill: { type: 'pattern', pattern: 'solid', bgColor: { argb: 'FFC6EFCE' } },
          font: { color: { argb: 'FF006100' } },
        },
      },
    ],
  });

  return ws;
}

function triggerDownload(buffer, filename) {
  const blob = new Blob([buffer], {
    type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
  });
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = filename;
  document.body.appendChild(a);
  a.click();
  document.body.removeChild(a);
  setTimeout(() => URL.revokeObjectURL(url), 1000);
}

/**
 * Export matriks jadwal cuti & OFF ke format Excel persis seperti
 * OUTPUT DARI PENGINPUTAN REQ CUTI & OFF.xlsx.
 */
export async function exportDigiDcMatrixExcel({
  matrixData,
  selectedLayanan = '',
  statusFilter = 'PENDING',
  splitByLayanan = true,
}) {
  if (!matrixData || !Array.isArray(matrixData.nakers)) return;

  const workbook = new ExcelJS.Workbook();
  workbook.creator = 'Digi DC - PLN Icon Plus CC ICONNET SMG';
  workbook.created = new Date();

  const usedSheetNames = new Set();
  const nakers = matrixData.nakers || [];

  if (selectedLayanan) {
    const sName = sanitizeSheetName(selectedLayanan, usedSheetNames);
    buildMatrixWorksheet(workbook, sName, selectedLayanan, matrixData, nakers, statusFilter);
  } else {
    // Sheet 1: Gabungan semua layanan yang tampil
    const allSheetName = sanitizeSheetName('ALL LAYANAN', usedSheetNames);
    buildMatrixWorksheet(workbook, allSheetName, 'ALL LAYANAN OPERASIONAL', matrixData, nakers, statusFilter);

    // Sheet per Layanan agar langsung siap dipakai per kanal oleh DC
    if (splitByLayanan && nakers.length > 0) {
      const grouped = new Map();
      nakers.forEach(nk => {
        const lay = (nk.layanan || 'LAINNYA').trim();
        if (!grouped.has(lay)) grouped.set(lay, []);
        grouped.get(lay).push(nk);
      });

      if (grouped.size > 1) {
        Array.from(grouped.keys())
          .sort((a, b) => a.localeCompare(b))
          .forEach(lay => {
            const sName = sanitizeSheetName(lay, usedSheetNames);
            buildMatrixWorksheet(workbook, sName, lay, matrixData, grouped.get(lay), statusFilter);
          });
      }
    }
  }

  const buffer = await workbook.xlsx.writeBuffer();
  const monthSlug = (matrixData.month_name || 'Jadwal').replace(/\s+/g, '_');
  const laySlug = selectedLayanan ? `_${selectedLayanan.replace(/[^a-zA-Z0-9]+/g, '_')}` : '';
  const statusSlug = statusFilter || 'ALL';
  const filename = `OUTPUT_REQ_CUTI_OFF${laySlug}_${monthSlug}_${statusSlug}.xlsx`;

  triggerDownload(buffer, filename);
}

/**
 * Export Rekap Saldo & Pemakaian Bulanan Cuti 2026 ke Excel (.xlsx) bergaya rapi.
 */
export async function exportRekapCutiExcel({ nakers = [], monthKeys = [], title = 'REKAP SISA CUTI & PEMAKAIAN BULANAN 2026' }) {
  const workbook = new ExcelJS.Workbook();
  workbook.creator = 'Digi DC - PLN Icon Plus CC ICONNET SMG';
  workbook.created = new Date();

  const ws = workbook.addWorksheet('REKAP CUTI 2026', {
    properties: { tabColor: { argb: 'FF009999' } },
    views: [{ state: 'frozen', xSplit: 2, ySplit: 4, topLeftCell: 'C5', showGridLines: true }],
    pageSetup: { orientation: 'landscape', paperSize: 9, fitToPage: true, fitToWidth: 1, fitToHeight: 0 },
  });

  const headers = [
    'NO',
    'NAMA TENAGA KERJA',
    'USERNAME SIP',
    'NO AKUN FINGER',
    'JENIS KELAMIN',
    'LEVEL',
    'LAYANAN',
    'TEAM LEADER',
    'TMT',
    'HAK CUTI',
    'DIAMBIL',
    'SISA CUTI',
    'CTD',
    ...monthKeys,
    'STATUS CUTI',
  ];

  const maxCol = headers.length;
  const lastLetter = colLetter(maxCol);

  ws.getRow(1).height = 28;
  ws.mergeCells(`A1:${lastLetter}1`);
  ws.getCell('A1').value = title;
  styleRange(ws, 1, 1, 1, maxCol, {
    bg: 'FFFF00',
    fg: '000000',
    bold: true,
    size: 14,
    align: 'center',
    border: false,
  });

  ws.getRow(2).height = 16;
  ws.mergeCells(`A2:${lastLetter}2`);
  ws.getCell('A2').value = `Diekspor dari Digi DC pada ${new Date().toLocaleString('id-ID')}`;
  styleRange(ws, 2, 1, 2, maxCol, { italic: true, size: 9.5, fg: '475569', align: 'left', border: false });

  ws.getRow(4).height = 24;
  headers.forEach((h, idx) => {
    const c = idx + 1;
    const cell = ws.getRow(4).getCell(c);
    cell.value = h;
    styleCell(cell, {
      bg: '009999',
      fg: 'FFFFFF',
      bold: true,
      size: 10.5,
      align: 'center',
      wrapText: true,
    });
  });

  ws.getColumn(1).width = 6;
  ws.getColumn(2).width = 34;
  ws.getColumn(3).width = 20;
  ws.getColumn(4).width = 14;
  ws.getColumn(5).width = 12;
  ws.getColumn(6).width = 10;
  ws.getColumn(7).width = 28;
  ws.getColumn(8).width = 25;
  ws.getColumn(9).width = 13;
  ws.getColumn(10).width = 10;
  ws.getColumn(11).width = 10;
  ws.getColumn(12).width = 11;
  ws.getColumn(13).width = 8;
  monthKeys.forEach((_, idx) => {
    ws.getColumn(14 + idx).width = 6.5;
  });
  ws.getColumn(maxCol).width = 24;

  nakers.forEach((item, idx) => {
    const r = 5 + idx;
    const row = ws.getRow(r);
    row.height = 18;
    const jk = normalizeGenderValue(item.gender);
    const rawFinger = String(item.finger_id ?? '').trim();

    const vals = [
      idx + 1,
      item.nama || '',
      item.username_sip || '',
      /^\d+$/.test(rawFinger) ? Number(rawFinger) : rawFinger,
      jk,
      item.level || '',
      item.layanan || '',
      item.team_leader || '',
      item.join_date || '-',
      Number(item.hak_cuti ?? 0),
      Number(item.cuti_diambil ?? 0),
      Number(item.sisa_cuti ?? 0),
      Number(item.total_ctd ?? 0),
      ...monthKeys.map(m => Number(item.monthly_usage?.[m] || 0)),
      item.eligible_cuti === false ? 'BELUM 1 TAHUN (HAK 0)' : (item.sisa_cuti <= 2 ? 'CUTI HAMPIR HABIS' : 'SISA CUTI AMAN'),
    ];

    vals.forEach((v, cIdx) => {
      const c = cIdx + 1;
      const cell = row.getCell(c);
      cell.value = v;

      let bg = null;
      let fg = '000000';
      let bold = false;
      let align = 'center';

      if (c === 2 || c === 7 || c === 8) align = 'left';
      if (c === 2) bold = true;
      if (c === 5) {
        bg = jk === 'WANITA' ? 'F4B083' : (jk === 'PRIA' ? 'A5A5A5' : null);
        bold = true;
      }
      if (c === 12) {
        bold = true;
        if (item.eligible_cuti === false || Number(item.sisa_cuti) <= 2) {
          bg = 'FFC7CE';
          fg = '9C0006';
        } else {
          bg = 'C6EFCE';
          fg = '006100';
        }
      }
      if (c === maxCol) {
        bold = true;
        if (item.eligible_cuti === false || Number(item.sisa_cuti) <= 2) {
          bg = 'FFC7CE';
          fg = '9C0006';
        } else {
          bg = 'C6EFCE';
          fg = '006100';
        }
      }

      styleCell(cell, { bg, fg, bold, size: 10, align });
    });
  });

  const buffer = await workbook.xlsx.writeBuffer();
  const dateTag = new Date().toISOString().slice(0, 10);
  triggerDownload(buffer, `Rekap_Cuti_Naker_2026_${dateTag}.xlsx`);
}
