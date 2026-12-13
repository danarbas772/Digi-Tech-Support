const OFF_CODES = new Set(['L', 'OFF']);
const INACTIVE_CODES = new Set(['RESIGN']);

export function classifyFinalShiftCode(rawCode) {
  const code = String(rawCode || '').trim().toUpperCase();
  if (!code) return 'EMPTY';
  if (OFF_CODES.has(code)) return 'OFF';
  if (code === 'CTD') return 'CTD';
  if (code === 'CTSK') return 'CTSK';
  if (code === 'CUTI') return 'CUTI';
  if (INACTIVE_CODES.has(code)) return 'RESIGN';
  if (code.startsWith('TR')) return 'TRAINING';
  return 'SHIFT';
}

const ORANGE_SHIFT_CODES = new Set(['P', 'O']);
const YELLOW_SHIFT_CODES = new Set(['F', 'G']);
const WHITE_SHIFT_CODES = new Set(['A', 'I']);

export function getFinalShiftBadgeClass(rawCode) {
  const code = String(rawCode || '').trim().toUpperCase();
  const cat = classifyFinalShiftCode(code);
  switch (cat) {
    case 'OFF': return 'fs-badge-off';
    case 'CUTI': return 'fs-badge-cuti';
    case 'CTD': return 'fs-badge-ctd';
    case 'CTSK': return 'fs-badge-ctsk';
    case 'TRAINING': return 'fs-badge-tr';
    case 'RESIGN': return 'fs-badge-resign';
    case 'SHIFT':
      if (ORANGE_SHIFT_CODES.has(code)) return 'fs-badge-po';
      if (YELLOW_SHIFT_CODES.has(code)) return 'fs-badge-fg';
      if (WHITE_SHIFT_CODES.has(code)) return 'fs-badge-ai';
      return 'fs-badge-shift';
    default: return 'fs-badge-empty';
  }
}

export function getFinalShiftLabel(rawCode) {
  const code = String(rawCode || '').trim().toUpperCase();
  const cat = classifyFinalShiftCode(code);
  switch (cat) {
    case 'OFF': return 'Libur / OFF (L)';
    case 'CUTI': return 'Cuti Tahunan (CUTI)';
    case 'CTD': return 'Cuti Mendadak (CTD)';
    case 'CTSK': return 'Cuti Khusus (CTSK)';
    case 'TRAINING': return `Training (${code})`;
    case 'RESIGN': return 'Resign / Non-Aktif';
    case 'SHIFT': return `Shift ${code} (On Duty)`;
    default: return 'Belum terjadwal';
  }
}

export function computeWeeklyRowCounts(daysMap = {}, weekDays = []) {
  let shift = 0;
  let off = 0;
  let cuti = 0;

  for (const dayNum of weekDays) {
    const code = daysMap?.[dayNum] ?? daysMap?.[String(dayNum)] ?? '';
    const cat = classifyFinalShiftCode(code);
    if (cat === 'SHIFT' || cat === 'TRAINING') {
      shift++;
    } else if (cat === 'OFF') {
      off++;
    } else if (cat === 'CUTI' || cat === 'CTD' || cat === 'CTSK') {
      cuti++;
    }
  }

  return { shift, off, cuti };
}

export function computeWeeklyDailySummary(nakers = [], weekDates = []) {
  const summary = {};
  for (const d of weekDates) {
    const dayNum = d.day;
    let onDuty = 0;
    let off = 0;
    let leave = 0;

    for (const nk of nakers) {
      const code = nk.days?.[dayNum] ?? nk.days?.[String(dayNum)] ?? '';
      const cat = classifyFinalShiftCode(code);
      if (cat === 'SHIFT' || cat === 'TRAINING') {
        onDuty++;
      } else if (cat === 'OFF') {
        off++;
      } else if (cat === 'CUTI' || cat === 'CTD' || cat === 'CTSK') {
        leave++;
      }
    }

    summary[dayNum] = { onDuty, off, leave };
  }
  return summary;
}

export function buildMonthWeeksFallback(year, month) {
  const daysInMonth = new Date(year, month, 0).getDate();
  const shortMonths = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
  const dayNamesId = ['Min', 'Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab'];
  const shortMonth = shortMonths[month - 1] || String(month);
  const now = new Date();
  const isCurrentMonth = now.getFullYear() === year && (now.getMonth() + 1) === month;
  const todayDay = now.getDate();

  const dates = [];
  const weeks = [];
  let weekIdx = 1;
  let currentDays = [];
  let defaultWeekIndex = 1;

  for (let d = 1; d <= daysInMonth; d++) {
    const dt = new Date(year, month - 1, d);
    const dow = dt.getDay();
    if (d > 1 && dow === 1) {
      weeks.push({
        week_index: weekIdx,
        label: `Minggu ${weekIdx}`,
        range_label: `${currentDays[0]}–${currentDays[currentDays.length - 1]} ${shortMonth}`,
        start_day: currentDays[0],
        end_day: currentDays[currentDays.length - 1],
        days: [...currentDays],
        is_current_week: isCurrentMonth && currentDays.includes(todayDay),
      });
      if (isCurrentMonth && currentDays.includes(todayDay)) {
        defaultWeekIndex = weekIdx;
      }
      weekIdx++;
      currentDays = [];
    }
    currentDays.push(d);
    dates.push({
      day: d,
      date: `${year}-${String(month).padStart(2, '0')}-${String(d).padStart(2, '0')}`,
      day_name: dayNamesId[dow],
      is_weekend: dow === 0 || dow === 6,
      is_today: isCurrentMonth && d === todayDay,
      week_index: weekIdx,
    });
  }

  if (currentDays.length) {
    weeks.push({
      week_index: weekIdx,
      label: `Minggu ${weekIdx}`,
      range_label: `${currentDays[0]}–${currentDays[currentDays.length - 1]} ${shortMonth}`,
      start_day: currentDays[0],
      end_day: currentDays[currentDays.length - 1],
      days: [...currentDays],
      is_current_week: isCurrentMonth && currentDays.includes(todayDay),
    });
    if (isCurrentMonth && currentDays.includes(todayDay)) {
      defaultWeekIndex = weekIdx;
    }
  }

  return { dates, weeks, defaultWeekIndex };
}
