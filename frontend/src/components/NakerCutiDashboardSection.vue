<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import api from '../services/api';
import { useAuthStore } from '../stores/auth';
import ActionDialogModal from './ActionDialogModal.vue';
import AgentWeeklySchedulePanel from './AgentWeeklySchedulePanel.vue';

const props = defineProps({
  hideTeamMatrixTab: {
    type: Boolean,
    default: false,
  },
  hideApplyButton: {
    type: Boolean,
    default: false,
  },
});

const emit = defineEmits(['refreshed']);

const auth = useAuthStore();

const monthNamesFullId = [
  'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
  'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember',
];
const monthKeys = ['JAN', 'FEB', 'MAR', 'APR', 'MEI', 'JUN', 'JUL', 'AGU', 'SEP', 'OKT', 'NOV', 'DES'];
const weekdayHeadersId = ['Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab', 'Min'];

const nowDate = new Date();
const currentYearDefault = nowDate.getFullYear();
const currentMonthDefault = nowDate.getMonth() + 1;
const currentMonthKey = monthKeys[nowDate.getMonth()];

function getLocalNextMonth() {
  const start = new Date(nowDate.getFullYear(), nowDate.getMonth() + 1, 1);
  return {
    year: start.getFullYear(),
    month: start.getMonth() + 1,
    label: `${monthNamesFullId[start.getMonth()]} ${start.getFullYear()}`,
    window_is_open: true,
    window_start_day: 5,
    window_end_day: 10,
    window_mode: 'SCHEDULED',
  };
}

const submissionPeriod = ref(getLocalNextMonth());
const rekapTahun = ref(currentYearDefault);
const rekapYearOptions = computed(() => {
  return Array.from(new Set([currentYearDefault - 1, currentYearDefault, submissionPeriod.value.year])).sort((a, b) => a - b);
});

const cutiRules = ref({
  annual_quota: 12,
  min_tenure_months: 12,
});

const myKuota = ref(null);
const loadingRekap = ref(false);

const scheduleViewTab = ref('calendar'); // 'calendar' | 'matrix' | 'requests'
const matrixMonth = ref(submissionPeriod.value.month);
const matrixYear = ref(submissionPeriod.value.year);
const matrixStatus = ref('PENDING'); // 'PENDING' | 'FORECAST'
const matrixLayanan = ref('');
const matrixSearch = ref('');
const matrixOnlyRequested = ref(true);
const matrixLoading = ref(false);
const matrixData = ref({
  month: submissionPeriod.value.month,
  year: submissionPeriod.value.year,
  month_name: '',
  days_in_month: 31,
  dates: [],
  nakers: [],
  daily_summary: {},
  summary: {
    total_pending: 0,
    total_forecast: 0,
    total_actual: 0,
    total_all: 0,
    total_days_l: 0,
    total_days_cuti: 0,
    total_days_ctd: 0,
    total_days_ctsk: 0,
    total_days_off: 0,
  },
  layanans: [],
});

const myRequestsList = ref([]);
const loadingRequests = ref(false);
const cancellingReqId = ref(null);

const dialogState = ref({
  open: false,
  mode: 'confirm',
  variant: 'danger',
  title: '',
  message: '',
  details: [],
  confirmText: 'Ya, Batalkan',
  cancelText: 'Kembali',
  loading: false,
  targetReq: null,
});

function cancelPendingRequest(reqItem) {
  if (!reqItem || reqItem.status !== 'PENDING') return;
  const datesStr = (reqItem.dates_requested?.length ? reqItem.dates_requested : [reqItem.start_date]).join(', ');
  const isQuota = reqItem.request_type !== 'REQ_OFF';
  dialogState.value = {
    open: true,
    mode: 'confirm',
    variant: 'danger',
    title: 'Batalkan Pengajuan',
    message: 'Permohonan yang belum divalidasi Desk Control akan dibatalkan.',
    details: [
      { label: 'Jenis', value: getRequestTypeLabel(reqItem.request_type) },
      { label: 'Tanggal', value: `${datesStr} (${reqItem.total_days} hari)` },
      {
        label: 'Keterangan',
        value: isQuota ? 'Slot pengajuan cuti pending akan dilepas' : 'Request OFF (tidak memotong kuota)',
        highlight: isQuota ? 'blue' : '',
      },
    ],
    confirmText: 'Ya, Batalkan',
    cancelText: 'Kembali',
    loading: false,
    targetReq: reqItem,
  };
}

async function confirmDialogCancelRequest() {
  const reqItem = dialogState.value.targetReq;
  if (!reqItem) {
    dialogState.value.open = false;
    return;
  }
  dialogState.value.loading = true;
  cancellingReqId.value = reqItem.id;
  try {
    await api.post(`/cuti/requests/${reqItem.id}/cancel`);
    dialogState.value.open = false;
    refreshAll();
  } catch (err) {
    dialogState.value.mode = 'alert';
    dialogState.value.variant = 'danger';
    dialogState.value.title = 'Gagal Membatalkan';
    dialogState.value.message = err.response?.data?.message || 'Gagal membatalkan permohonan.';
    dialogState.value.details = [];
    dialogState.value.confirmText = 'Tutup';
    dialogState.value.targetReq = null;
  } finally {
    dialogState.value.loading = false;
    cancellingReqId.value = null;
  }
}

const monthOptions = monthNamesFullId.map((label, idx) => ({ value: idx + 1, label }));

const isMatrixCurrentMonth = computed(() => Number(matrixMonth.value) === currentMonthDefault && Number(matrixYear.value) === currentYearDefault);
const isMatrixNextMonth = computed(() => Number(matrixMonth.value) === Number(submissionPeriod.value.month) && Number(matrixYear.value) === Number(submissionPeriod.value.year));

const myMatrixRow = computed(() => {
  const nakers = matrixData.value?.nakers || [];
  const targetName = (myKuota.value?.nama || auth.user?.name || '').trim().toLowerCase();
  if (!targetName) return null;
  return nakers.find(n => (n.nama || '').trim().toLowerCase() === targetName) || null;
});

function normalizeLayananMatch(raw) {
  return String(raw || '')
    .trim()
    .toUpperCase()
    .replace(/^AGENT\s+/i, '')
    .replace(/\s*\([^)]*\)\s*/g, ' ')
    .replace(/[^A-Z0-9]/g, '');
}

const myNormalizedName = computed(() => (myKuota.value?.nama || auth.user?.name || '').trim().toLowerCase());

const myLayananResolved = computed(() => {
  return myMatrixRow.value?.layanan || myKuota.value?.layanan || auth.userLayanan || '';
});

const sameLayananNakers = computed(() => {
  const nakers = matrixData.value?.nakers || [];
  const myNameKey = myNormalizedName.value;
  const myLayKey = normalizeLayananMatch(myLayananResolved.value);

  const mapped = nakers
    .filter((nk) => {
      const isMe = myNameKey !== '' && (nk.nama || '').trim().toLowerCase() === myNameKey;
      if (isMe) return true;
      if (!myLayKey) return false;
      return normalizeLayananMatch(nk.layanan) === myLayKey;
    })
    .map((nk) => ({
      ...nk,
      isMe: myNameKey !== '' && (nk.nama || '').trim().toLowerCase() === myNameKey,
    }));

  if (mapped.length === 0 && myMatrixRow.value) {
    return [{ ...myMatrixRow.value, isMe: true }];
  }
  return mapped;
});

const selectedCalDay = ref(null);
const mobileCalPopupOpen = ref(false);
const agendaScopeFilter = ref('all'); // 'all' | 'mine'
const cachedPendingLayananCount = ref(null);

const activeCalendarNakers = computed(() => {
  if (matrixStatus.value === 'PENDING') {
    return sameLayananNakers.value;
  }
  return myMatrixRow.value ? [{ ...myMatrixRow.value, isMe: true }] : [];
});

const calendarDayEventsMap = computed(() => {
  const yr = Number(matrixYear.value) || currentYearDefault;
  const mo = Number(matrixMonth.value) || currentMonthDefault;
  const daysInMonth = Number(matrixData.value?.days_in_month) || new Date(yr, mo, 0).getDate();
  const monthShort = monthKeys[mo - 1] || '';
  const map = {};

  for (const nk of activeCalendarNakers.value) {
    const rowDays = nk.days || {};
    for (let day = 1; day <= daysInMonth; day++) {
      const cell = rowDays[day] || rowDays[String(day)] || null;
      if (!cell) continue;
      if (!map[day]) map[day] = [];
      const dow = new Date(yr, mo - 1, day).getDay();
      const weekday = weekdayHeadersId[(dow + 6) % 7];
      map[day].push({
        key: `${nk.id || nk.nama}-${day}-${cell.request_id || cell.request_type}`,
        day,
        weekday,
        dateLabel: `${day} ${monthShort} ${yr}`,
        nama: nk.nama,
        teamLeader: nk.team_leader || '',
        isMe: Boolean(nk.isMe),
        cell,
        symbol: getMatrixSymbol(cell),
        typeLabel: getRequestTypeLabel(cell.request_type),
        statusText: getCellStatusText(cell),
        pillClass: getPillClass(cell.request_type, cell.type),
      });
    }
  }

  for (const dayKey of Object.keys(map)) {
    map[dayKey].sort((a, b) => {
      if (a.isMe !== b.isMe) return a.isMe ? -1 : 1;
      return String(a.nama || '').localeCompare(String(b.nama || ''), 'id');
    });
  }
  return map;
});

const personalCalendarCells = computed(() => {
  const yr = Number(matrixYear.value) || currentYearDefault;
  const mo = Number(matrixMonth.value) || currentMonthDefault;
  const daysInMonth = Number(matrixData.value?.days_in_month) || new Date(yr, mo, 0).getDate();
  const prevMonthDays = new Date(yr, mo - 1, 0).getDate();
  const firstDow = new Date(yr, mo - 1, 1).getDay();
  const leadingBlanks = (firstDow + 6) % 7;
  const eventsMap = calendarDayEventsMap.value;
  const todayY = nowDate.getFullYear();
  const todayM = nowDate.getMonth() + 1;
  const todayD = nowDate.getDate();
  const cells = [];

  for (let i = 0; i < leadingBlanks; i++) {
    const prevDay = prevMonthDays - leadingBlanks + 1 + i;
    cells.push({
      outOfMonth: true,
      day: prevDay,
      key: `prev-${yr}-${mo}-${prevDay}`,
    });
  }

  for (let day = 1; day <= daysInMonth; day++) {
    const dow = new Date(yr, mo - 1, day).getDay();
    const events = eventsMap[day] || [];
    const primaryEvent = events[0] || null;
    const hasMyEvent = events.some(e => e.isMe);
    const categories = Array.from(new Set(events.map(e => e.symbol)));
    cells.push({
      outOfMonth: false,
      key: `${yr}-${mo}-${day}`,
      day,
      isToday: yr === todayY && mo === todayM && day === todayD,
      isWeekend: dow === 0 || dow === 6,
      cell: primaryEvent?.cell || null,
      events,
      hasMyEvent,
      categories,
    });
  }

  const trailingCount = (7 - (cells.length % 7)) % 7;
  for (let t = 1; t <= trailingCount; t++) {
    cells.push({
      outOfMonth: true,
      day: t,
      key: `next-${yr}-${mo}-${t}`,
    });
  }
  return cells;
});

const myMonthEvents = computed(() => {
  const eventsMap = calendarDayEventsMap.value;
  const all = [];
  const sortedDays = Object.keys(eventsMap).map(Number).sort((a, b) => a - b);
  for (const d of sortedDays) {
    all.push(...(eventsMap[d] || []));
  }
  return all;
});

const agendaVisibleEvents = computed(() => {
  let list = myMonthEvents.value;
  if (selectedCalCell.value) {
    list = list.filter(ev => ev.day === selectedCalCell.value.day);
  } else if (matrixStatus.value === 'PENDING' && agendaScopeFilter.value === 'mine') {
    list = list.filter(ev => ev.isMe);
  }
  return list;
});

const activeCalendarTotals = computed(() => {
  const counts = { l: 0, cuti: 0, ctd: 0, ctsk: 0 };
  for (const ev of myMonthEvents.value) {
    if (ev.symbol === 'L') counts.l++;
    else if (ev.symbol === 'CTD') counts.ctd++;
    else if (ev.symbol === 'CTSK') counts.ctsk++;
    else counts.cuti++;
  }
  return counts;
});

const activeScheduledDayCount = computed(() => Object.keys(calendarDayEventsMap.value).length);

function countSameLayananPendingRequests() {
  const reqIds = new Set();
  let dayFallback = 0;
  for (const nk of sameLayananNakers.value) {
    for (const req of (nk.requests || [])) {
      if (req.id) reqIds.add(req.id);
    }
    dayFallback += Object.values(nk.days || {}).filter(Boolean).length;
  }
  return reqIds.size > 0 ? reqIds.size : dayFallback;
}

watch(
  [sameLayananNakers, () => matrixStatus.value, () => matrixLoading.value],
  ([, status, loading]) => {
    if (status === 'PENDING' && !loading) {
      cachedPendingLayananCount.value = countSameLayananPendingRequests();
    }
  }
);

const sameLayananPendingBadgeCount = computed(() => {
  if (matrixStatus.value === 'PENDING') {
    return countSameLayananPendingRequests();
  }
  if (cachedPendingLayananCount.value !== null) {
    return cachedPendingLayananCount.value;
  }
  return matrixData.value.summary?.total_pending || 0;
});

const selectedPopupFullDateLabel = computed(() => {
  if (!selectedCalCell.value) return '';
  const yr = Number(matrixYear.value) || currentYearDefault;
  const mo = Number(matrixMonth.value) || currentMonthDefault;
  const d = new Date(yr, mo - 1, selectedCalCell.value.day);
  return d.toLocaleDateString('id-ID', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
});

function handleCalendarDayClick(item) {
  if (!item || item.outOfMonth) return;
  const isMobileViewport = typeof window !== 'undefined' && window.innerWidth <= 960;
  if (isMobileViewport) {
    selectedCalDay.value = item.day;
    mobileCalPopupOpen.value = true;
    return;
  }
  selectedCalDay.value = selectedCalDay.value === item.day ? null : item.day;
}

function formatCalendarCellTitle(item) {
  if (!item || item.outOfMonth || !item.events?.length) return '';
  return item.events
    .map(ev => `${ev.nama} (${ev.symbol}): ${ev.typeLabel} • ${ev.statusText}`)
    .join('\n');
}

const selectedCalCell = computed(() => {
  if (!selectedCalDay.value) return null;
  return personalCalendarCells.value.find(c => !c.outOfMonth && c.day === selectedCalDay.value) || null;
});

function isCtskType(type) {
  return type === 'CTSK_MELAHIRKAN' || type === 'CTSK_MENIKAH';
}

function getRequestTypeLabel(type) {
  switch (type) {
    case 'REQ_OFF': return '🏖️ Request OFF';
    case 'CUTI_TAHUNAN': return '🌴 Cuti Tahunan';
    case 'CTD': return '🚨 CTD';
    case 'CTSK_MELAHIRKAN': return '🤱 CTSK Melahirkan';
    case 'CTSK_MENIKAH': return '💍 CTSK Menikah';
    default: return type || '-';
  }
}

function getPillClass(type, matrixType = '') {
  if (matrixType === 'CTD' || type === 'CTD') return 'pill-ctd';
  if (matrixType === 'CTSK' || isCtskType(type)) return 'pill-ctsk';
  if (matrixType === 'L' || type === 'REQ_OFF') return 'pill-l';
  return 'pill-cuti';
}

function getMatrixSymbol(cell) {
  if (!cell) return '';
  if (cell.request_type === 'CTD' || cell.type === 'CTD') return 'CTD';
  if (cell.type === 'CTSK' || isCtskType(cell.request_type)) return 'CTSK';
  if (cell.type === 'L' || cell.request_type === 'REQ_OFF') return 'L';
  return 'CUTI';
}

function getCellStatusText(cell) {
  if (!cell) return '';
  if (cell.company_approved) return 'Actual Perusahaan';
  if (cell.status === 'PENDING') return 'Menunggu ACC DC';
  if (cell.is_switched) return 'Forecast DC (Switch)';
  return 'Forecast DC (ACC DC)';
}

async function fetchMyCutiRekap() {
  loadingRekap.value = true;
  try {
    const { data } = await api.get('/cuti/rekap', {
      params: { tahun: rekapTahun.value, per_page: 1 },
    });
    if (data?.submission_period) {
      submissionPeriod.value = data.submission_period;
    }
    if (data?.rules) {
      cutiRules.value = { ...cutiRules.value, ...data.rules };
    }
    myKuota.value = data?.my_kuota || null;
  } catch (err) {
    console.error('Failed to load dashboard cuti rekap:', err);
  } finally {
    loadingRekap.value = false;
  }
}

async function fetchScheduleMatrix() {
  matrixLoading.value = true;
  try {
    const params = {
      month: matrixMonth.value,
      year: matrixYear.value,
      status: matrixStatus.value,
      only_requested: matrixOnlyRequested.value,
    };
    if (matrixLayanan.value) params.layanan = matrixLayanan.value;
    if (matrixSearch.value) params.search = matrixSearch.value;

    const { data } = await api.get('/cuti/schedule-matrix', { params });
    if (data) {
      matrixData.value = data;
    }
  } catch (err) {
    console.error('Failed to load dashboard schedule matrix:', err);
  } finally {
    matrixLoading.value = false;
  }
}

async function fetchMyRequests() {
  loadingRequests.value = true;
  try {
    const { data } = await api.get('/cuti/requests', {
      params: { mine: 1, per_page: 20 },
    });
    myRequestsList.value = data?.data || [];
  } catch (err) {
    console.error('Failed to load dashboard my requests:', err);
  } finally {
    loadingRequests.value = false;
  }
}

let searchTimer = null;
function onMatrixSearchInput() {
  clearTimeout(searchTimer);
  searchTimer = setTimeout(() => {
    fetchScheduleMatrix();
  }, 220);
}

function onMatrixLayananChange() {
  if (matrixLayanan.value) {
    matrixOnlyRequested.value = false;
  }
  fetchScheduleMatrix();
}

function onPeriodChanged() {
  selectedCalDay.value = null;
  mobileCalPopupOpen.value = false;
  cachedPendingLayananCount.value = null;
  fetchScheduleMatrix();
}

function prevMonth() {
  selectedCalDay.value = null;
  mobileCalPopupOpen.value = false;
  cachedPendingLayananCount.value = null;
  if (matrixMonth.value <= 1) {
    matrixMonth.value = 12;
    matrixYear.value -= 1;
  } else {
    matrixMonth.value -= 1;
  }
  fetchScheduleMatrix();
}

function nextMonth() {
  selectedCalDay.value = null;
  mobileCalPopupOpen.value = false;
  cachedPendingLayananCount.value = null;
  if (matrixMonth.value >= 12) {
    matrixMonth.value = 1;
    matrixYear.value += 1;
  } else {
    matrixMonth.value += 1;
  }
  fetchScheduleMatrix();
}

function jumpToCurrentMonth() {
  selectedCalDay.value = null;
  mobileCalPopupOpen.value = false;
  cachedPendingLayananCount.value = null;
  matrixMonth.value = currentMonthDefault;
  matrixYear.value = currentYearDefault;
  fetchScheduleMatrix();
}

function jumpToNextMonth() {
  selectedCalDay.value = null;
  mobileCalPopupOpen.value = false;
  cachedPendingLayananCount.value = null;
  matrixMonth.value = Number(submissionPeriod.value.month);
  matrixYear.value = Number(submissionPeriod.value.year);
  fetchScheduleMatrix();
}

function refreshAll() {
  fetchMyCutiRekap();
  fetchScheduleMatrix();
  fetchMyRequests();
  emit('refreshed');
}

onMounted(() => {
  refreshAll();
});
</script>

<template>
  <section class="naker-cuti-dash-card card">
    <!-- Top Section Header -->
    <div class="ncd-header">
      <div class="ncd-title-wrap">
        <div class="ncd-eyebrow-row">
          <span class="ncd-badge">🏖️ CUTI &amp; JADWAL NAKER</span>
          <span class="ncd-period-chip">
            Periode Pengajuan: <strong>{{ submissionPeriod.label }}</strong>
          </span>
          <span
            class="ncd-elig-chip"
            :class="submissionPeriod.window_is_open === false ? 'is-blocked' : 'is-ok'"
            :title="submissionPeriod.window_status_text || ''"
          >
            {{
              submissionPeriod.window_is_open === false
                ? `🔒 Tutup (Buka Tgl ${submissionPeriod.window_start_day || 5}–${submissionPeriod.window_end_day || 10})`
                : `🟢 Buka Tgl ${submissionPeriod.window_start_day || 5}–${submissionPeriod.window_end_day || 10}`
            }}
          </span>
          <span v-if="myKuota?.eligible_cuti === false" class="ncd-elig-chip is-blocked">
            ✕ Belum {{ cutiRules.min_tenure_months }} Bln
          </span>
          <span v-else-if="myKuota?.join_date" class="ncd-elig-chip is-ok">
            ✓ Masa Kerja {{ myKuota.tenure_label }}
          </span>
        </div>
        <h3 class="ncd-title">Saldo Cuti, Rekap Bulanan &amp; Jadwal Saya</h3>
        <p class="ncd-subtitle">
          Ringkasan kuota tahun {{ rekapTahun }}, pemakaian bulanan JAN–DES, dan jadwal libur / cuti resmi dari Desk Control.
        </p>
      </div>

      <div class="ncd-header-actions">
        <div class="ncd-year-wrap">
          <label class="ncd-micro-lbl">Tahun:</label>
          <select v-model.number="rekapTahun" @change="fetchMyCutiRekap" class="ncd-year-select">
            <option v-for="yr in rekapYearOptions" :key="yr" :value="yr">{{ yr }}</option>
          </select>
        </div>

        <button
          type="button"
          class="ncd-btn-refresh"
          @click="refreshAll"
          :disabled="loadingRekap || matrixLoading"
          title="Refresh data cuti & jadwal"
        >
          ↻ {{ loadingRekap || matrixLoading ? 'Memuat...' : 'Refresh' }}
        </button>

        <RouterLink v-if="!hideApplyButton" to="/digi-dc" class="ncd-btn-apply">
          + Ajukan Cuti / OFF
        </RouterLink>
      </div>
    </div>

    <!-- 1. SALDO CUTI SAYA -->
    <div class="ncd-quota-strip">
      <div class="ncd-kpi-box kpi-hak">
        <span class="kpi-lbl">HAK TAHUN {{ rekapTahun }}</span>
        <strong class="kpi-val text-blue">{{ loadingRekap ? '...' : (myKuota?.hak_cuti ?? cutiRules.annual_quota) }} <small>Hari</small></strong>
      </div>
      <div class="ncd-kpi-box kpi-used">
        <span class="kpi-lbl">TERPAKAI</span>
        <strong class="kpi-val text-purple">{{ loadingRekap ? '...' : (myKuota?.cuti_diambil ?? 0) }} <small>Hari</small></strong>
      </div>
      <div
        class="ncd-kpi-box kpi-rem"
        :class="{
          'is-empty': (myKuota?.sisa_cuti ?? 0) <= 0,
          'is-low': (myKuota?.sisa_cuti ?? 0) > 0 && (myKuota?.sisa_cuti ?? 0) <= 2
        }"
      >
        <span class="kpi-lbl">SISA CUTI</span>
        <strong class="kpi-val">{{ loadingRekap ? '...' : (myKuota?.sisa_cuti ?? cutiRules.annual_quota) }} <small>Hari</small></strong>
      </div>
      <div class="ncd-kpi-box kpi-ctd">
        <span class="kpi-lbl">CTD (MENDADAK)</span>
        <strong class="kpi-val text-rose">{{ loadingRekap ? '...' : (myKuota?.total_ctd ?? 0) }} <small>Hari</small></strong>
      </div>
    </div>

    <!-- 2. REKAP BULANAN (JAN - DES) -->
    <div class="ncd-monthly-block">
      <div class="ncd-subblock-head">
        <span class="ncd-subblock-title">📅 Pemakaian Cuti Per Bulan ({{ rekapTahun }})</span>
        <span class="ncd-subblock-meta">Total terpakai: <strong>{{ myKuota?.cuti_diambil ?? 0 }}</strong> hari</span>
      </div>
      <div class="ncd-month-grid">
        <div
          v-for="m in monthKeys"
          :key="'ncd-mo-' + m"
          class="ncd-month-pill"
          :class="{
            'is-current': m === currentMonthKey && rekapTahun === currentYearDefault,
            'has-usage': (myKuota?.monthly_usage?.[m] || 0) > 0
          }"
        >
          <span class="mp-name">{{ m }}</span>
          <strong class="mp-val">{{ myKuota?.monthly_usage?.[m] || 0 }}</strong>
        </div>
      </div>
    </div>

    <!-- 3. JADWAL, MATRIKS REQUEST & RIWAYAT PENGAJUAN -->
    <div class="ncd-schedule-block">
      <div class="ncd-schedule-top">
        <div class="ncd-view-switcher">
          <button
            type="button"
            class="ncd-view-btn"
            :class="{ active: scheduleViewTab === 'calendar' }"
            @click="scheduleViewTab = 'calendar'"
          >
            🗓️ Jadwal Saya
          </button>
          <button
            v-if="!hideTeamMatrixTab"
            type="button"
            class="ncd-view-btn"
            :class="{ active: scheduleViewTab === 'matrix' }"
            @click="scheduleViewTab = 'matrix'"
          >
            📊 Matriks Tim
          </button>
          <button
            type="button"
            class="ncd-view-btn"
            :class="{ active: scheduleViewTab === 'requests' }"
            @click="scheduleViewTab = 'requests'"
          >
            📋 Riwayat Pengajuan ({{ myRequestsList.length }})
          </button>
        </div>

        <!-- Navigasi Bulan untuk Jadwal Saya (Pengajuan / ACC DC) -->
        <div v-if="scheduleViewTab === 'calendar'" class="ncd-month-controls">
          <button type="button" class="ncd-nav-btn" @click="prevMonth" title="Bulan Sebelumnya">&larr;</button>
          <select v-model="matrixMonth" @change="onPeriodChanged" class="ncd-select-sm">
            <option v-for="m in monthOptions" :key="m.value" :value="m.value">{{ m.label }}</option>
          </select>
          <input
            v-model.number="matrixYear"
            @change="onPeriodChanged"
            type="number"
            min="2020"
            max="2050"
            class="ncd-year-input"
          />
          <button type="button" class="ncd-nav-btn" @click="nextMonth" title="Bulan Berikutnya">&rarr;</button>
          <button
            type="button"
            class="ncd-quick-btn"
            :class="{ active: isMatrixCurrentMonth }"
            @click="jumpToCurrentMonth"
          >
            Bulan Ini
          </button>
          <button
            type="button"
            class="ncd-quick-btn"
            :class="{ active: isMatrixNextMonth }"
            @click="jumpToNextMonth"
          >
            Bulan Depan
          </button>
        </div>
      </div>

      <!-- Filter Status Jadwal (Khusus tab Jadwal Saya) -->
      <div v-if="scheduleViewTab === 'calendar'" class="ncd-status-bar">
        <div class="ncd-status-pills">
          <button
            type="button"
            class="ncd-st-btn"
            :class="{ active: matrixStatus === 'PENDING' }"
            @click="matrixStatus = 'PENDING'; selectedCalDay = null; mobileCalPopupOpen = false; fetchScheduleMatrix();"
          >
            ⏳ Pengajuan Agent ({{ sameLayananPendingBadgeCount }})
          </button>
          <button
            type="button"
            class="ncd-st-btn"
            :class="{ active: matrixStatus !== 'PENDING' }"
            @click="matrixStatus = 'FORECAST'; selectedCalDay = null; mobileCalPopupOpen = false; fetchScheduleMatrix();"
          >
            ✅ Jadwal ACC DC ({{ matrixData.summary?.total_forecast || 0 }})
          </button>
        </div>

        <div class="ncd-self-totals">
          <span class="st-pill st-l">OFF (L): <strong>{{ activeCalendarTotals.l }}</strong></span>
          <span class="st-pill st-cuti">CUTI: <strong>{{ activeCalendarTotals.cuti }}</strong></span>
          <span class="st-pill st-ctd">CTD: <strong>{{ activeCalendarTotals.ctd }}</strong></span>
          <span class="st-pill st-ctsk">CTSK: <strong>{{ activeCalendarTotals.ctsk }}</strong></span>
        </div>
      </div>

      <!-- TAB 3A: KALENDER JADWAL PRIBADI -->
      <div v-if="scheduleViewTab === 'calendar'" class="ncd-cal-wrap">
        <div v-if="matrixLoading" class="ncd-loading-box">Memuat jadwal bulan {{ monthNamesFullId[matrixMonth - 1] }}...</div>
        <div v-else class="ncd-cal-split">
          <!-- Kiri: Kalender Bulanan Kompak -->
          <div class="ncd-cal-panel">
            <div class="ncd-cal-panel-head">
              <span class="cal-panel-title">{{ monthNamesFullId[matrixMonth - 1] }} {{ matrixYear }}</span>
              <span class="cal-panel-count" :class="{ 'has-items': activeScheduledDayCount > 0 }">
                <template v-if="matrixStatus === 'PENDING'">
                  {{ activeScheduledDayCount > 0 ? `${activeScheduledDayCount} Tgl • ${myMonthEvents.length} Req` : '0 Pengajuan' }}
                </template>
                <template v-else>
                  {{ myMonthEvents.length > 0 ? `${myMonthEvents.length} Hari Terjadwal` : '0 Jadwal' }}
                </template>
              </span>
            </div>

            <div class="ncd-cal-grid">
              <div
                v-for="wd in weekdayHeadersId"
                :key="'wd-' + wd"
                class="ncd-cal-wd"
                :class="{ 'is-wknd': wd === 'Sab' || wd === 'Min' }"
              >
                {{ wd }}
              </div>

              <button
                v-for="item in personalCalendarCells"
                :key="item.key"
                type="button"
                class="ncd-cal-cell"
                :disabled="item.outOfMonth"
                :class="{
                  'is-out': item.outOfMonth,
                  'is-weekend': !item.outOfMonth && item.isWeekend,
                  'is-today': !item.outOfMonth && item.isToday,
                  'is-selected': !item.outOfMonth && selectedCalDay === item.day,
                  'has-event': !item.outOfMonth && item.events?.length > 0,
                  'has-my-event': !item.outOfMonth && item.hasMyEvent,
                  'has-team-only': !item.outOfMonth && item.events?.length > 0 && !item.hasMyEvent
                }"
                :title="formatCalendarCellTitle(item)"
                @click="handleCalendarDayClick(item)"
              >
                <span v-if="!item.outOfMonth && item.hasMyEvent" class="cal-me-corner" title="Termasuk pengajuan Anda"></span>
                <span class="cal-day-num">{{ item.day }}</span>

                <template v-if="!item.outOfMonth && item.events?.length === 1">
                  <span
                    class="cal-event-dot"
                    :class="[item.events[0].pillClass, item.events[0].cell.company_approved ? 'is-actual' : '']"
                  >
                    {{ item.events[0].symbol }}
                  </span>
                </template>

                <template v-else-if="!item.outOfMonth && item.events?.length > 1">
                  <span class="cal-multi-count">{{ item.events.length }} Org</span>
                  <span class="cal-multi-dots">
                    <i
                      v-for="cat in item.categories"
                      :key="'cat-' + item.day + '-' + cat"
                      :class="cat === 'L' ? 'dot-l' : cat === 'CTD' ? 'dot-ctd' : cat === 'CTSK' ? 'dot-ctsk' : 'dot-cuti'"
                    ></i>
                  </span>
                </template>
              </button>
            </div>

            <div class="ncd-cal-foot-legend">
              <span class="leg-dot-item"><i class="dot-l"></i>OFF (L)</span>
              <span class="leg-dot-item"><i class="dot-cuti"></i>CUTI</span>
              <span class="leg-dot-item"><i class="dot-ctd"></i>CTD</span>
              <span class="leg-dot-item"><i class="dot-ctsk"></i>CTSK</span>
              <span v-if="matrixStatus === 'PENDING'" class="leg-dot-item"><i class="dot-me"></i>Anda</span>
            </div>
            <p class="ncd-cal-mobile-hint">Tap tanggal di kalender untuk melihat detail pengajuan tim.</p>
          </div>

          <!-- Kanan: Agenda & Detail Tanggal -->
          <div class="ncd-agenda-panel">
            <div class="ncd-agenda-head">
              <div>
                <h4 class="agenda-title">
                  {{ matrixStatus === 'PENDING' ? 'Pengajuan Agent Satu Layanan' : 'Jadwal ACC Desk Control' }}
                </h4>
                <p class="agenda-sub">
                  Periode <strong>{{ monthNamesFullId[matrixMonth - 1] }} {{ matrixYear }}</strong>
                  <template v-if="matrixStatus === 'PENDING' && myLayananResolved">
                    • <span>{{ myLayananResolved }}</span>
                  </template>
                  <template v-if="selectedCalCell">
                    • Tanggal <strong>{{ selectedCalCell.day }}</strong>
                    <button type="button" class="agenda-clear-day" @click="selectedCalDay = null">Lihat Semua</button>
                  </template>
                </p>
              </div>
              <div class="agenda-head-right">
                <div v-if="matrixStatus === 'PENDING' && !selectedCalCell && myMonthEvents.length > 0" class="agenda-scope-toggle">
                  <button
                    type="button"
                    class="scope-mini-btn"
                    :class="{ active: agendaScopeFilter === 'all' }"
                    @click="agendaScopeFilter = 'all'"
                  >
                    Semua ({{ myMonthEvents.length }})
                  </button>
                  <button
                    type="button"
                    class="scope-mini-btn"
                    :class="{ active: agendaScopeFilter === 'mine' }"
                    @click="agendaScopeFilter = 'mine'"
                  >
                    Saya ({{ myMonthEvents.filter(e => e.isMe).length }})
                  </button>
                </div>
                <RouterLink to="/digi-dc" class="agenda-cta-mini">+ Ajukan</RouterLink>
              </div>
            </div>

            <!-- Jika klik tanggal yang belum ada jadwal -->
            <div v-if="selectedCalCell && !selectedCalCell.events?.length" class="ncd-agenda-empty">
              <span class="empty-ico">📅</span>
              <div class="empty-txt">
                <strong>{{ selectedCalCell.day }} {{ monthNamesFullId[matrixMonth - 1] }} {{ matrixYear }} — Kosong</strong>
                <span>Belum ada pengajuan pada tanggal ini untuk filter status aktif.</span>
              </div>
            </div>

            <!-- Daftar tanggal terjadwal -->
            <div v-else-if="agendaVisibleEvents.length > 0" class="ncd-agenda-list">
              <div
                v-for="ev in agendaVisibleEvents"
                :key="'ag-' + ev.key"
                class="ncd-agenda-row"
                :class="{ 'is-focused': selectedCalDay === ev.day, 'is-me-row': ev.isMe }"
                @click="selectedCalDay = selectedCalDay === ev.day ? null : ev.day"
              >
                <div class="ag-date-badge">
                  <span class="ag-wd">{{ ev.weekday }}</span>
                  <strong class="ag-num">{{ ev.day }}</strong>
                </div>
                <div class="ag-main">
                  <div class="ag-top">
                    <span class="m-pill" :class="[ev.pillClass, ev.cell.company_approved ? 'is-actual' : '']">{{ ev.symbol }}</span>
                    <strong class="ag-naker-name">{{ ev.nama }}</strong>
                    <span v-if="ev.isMe" class="ag-me-badge">Anda</span>
                  </div>
                  <div class="ag-status">
                    {{ ev.typeLabel }} &bull; {{ ev.statusText }}
                    <span v-if="ev.cell.company_approved"> &bull; ACC Perusahaan</span>
                  </div>
                </div>
              </div>
            </div>

            <!-- Empty state bulan -->
            <div v-else class="ncd-agenda-empty">
              <span class="empty-ico">{{ matrixStatus === 'PENDING' ? '🗓️' : '✅' }}</span>
              <div class="empty-txt">
                <strong>Belum ada data untuk {{ monthNamesFullId[matrixMonth - 1] }} {{ matrixYear }}</strong>
                <span>
                  {{ matrixStatus === 'PENDING'
                    ? 'Belum ada pengajuan Request OFF / Cuti dari layanan Anda pada bulan ini.'
                    : 'Belum ada jadwal Request OFF / Cuti yang sudah disetujui Desk Control pada bulan ini.' }}
                </span>
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- TAB 3B: MATRIKS JADWAL FINAL TIM (Untuk role non-Agent seperti TS) -->
      <div v-else-if="scheduleViewTab === 'matrix' && !hideTeamMatrixTab" class="ncd-matrix-wrap">
        <AgentWeeklySchedulePanel :embedded="true" :submission-period="submissionPeriod" />
      </div>

      <!-- TAB 3C: RIWAYAT PENGAJUAN SAYA -->
      <div v-else class="ncd-req-list-wrap">
        <div v-if="loadingRequests" class="ncd-loading-box">Memuat riwayat pengajuan...</div>
        <div v-else-if="myRequestsList.length === 0" class="ncd-empty-hint">
          Belum ada riwayat pengajuan cuti atau request OFF.
        </div>
        <div v-else class="ncd-req-cards">
          <div v-for="req in myRequestsList" :key="'dreq-' + req.id" class="ncd-req-item">
            <div class="req-item-top">
              <span class="m-pill pill-auto" :class="getPillClass(req.request_type)">
                {{ getRequestTypeLabel(req.request_type) }}
              </span>
              <span class="req-dur-badge">{{ req.total_days }} Hari</span>
              <span class="req-status-chip" :class="(req.status || 'PENDING').toLowerCase()">
                {{ req.status === 'PENDING' ? 'MENUNGGU DC' : req.status === 'APPROVED_SESUAI' ? 'DISETUJUI' : req.status === 'APPROVED_SWITCH' ? 'SWITCH DC' : req.status === 'CANCELLED' ? 'DIBATALKAN' : 'DITOLAK' }}
              </span>
              <span v-if="req.company_approved" class="req-actual-chip">ACTUAL</span>
              <button
                v-if="req.status === 'PENDING'"
                type="button"
                class="req-cancel-mini-btn"
                :disabled="cancellingReqId === req.id"
                @click="cancelPendingRequest(req)"
              >
                {{ cancellingReqId === req.id ? '...' : 'Batalkan' }}
              </button>
            </div>
            <div class="req-dates-line">
              <strong>Tanggal:</strong>
              {{ (req.dates_approved && req.dates_approved.length ? req.dates_approved : req.dates_requested || [req.start_date]).join(', ') }}
            </div>
            <div v-if="req.alasan" class="req-note-line">Alasan: {{ req.alasan }}</div>
            <div v-if="req.switch_notes" class="req-dc-note">Catatan DC: {{ req.switch_notes }}</div>
          </div>
        </div>
      </div>
    </div>

    <ActionDialogModal
      v-model:open="dialogState.open"
      :mode="dialogState.mode"
      :variant="dialogState.variant"
      :title="dialogState.title"
      :message="dialogState.message"
      :details="dialogState.details"
      :confirm-text="dialogState.confirmText"
      :cancel-text="dialogState.cancelText"
      :loading="dialogState.loading"
      @confirm="confirmDialogCancelRequest"
    />

    <!-- Popup Detail Tanggal Kalender untuk Tampilan Mobile -->
    <Teleport to="body">
      <div
        v-if="mobileCalPopupOpen && selectedCalCell"
        class="ncd-cal-modal-backdrop"
        @click.self="mobileCalPopupOpen = false"
      >
        <div class="ncd-cal-modal-card" role="dialog" aria-modal="true">
          <div class="ncd-cal-modal-head">
            <div>
              <div class="ncm-eyebrow">
                {{ matrixStatus === 'PENDING' ? 'Pengajuan Agent Satu Layanan' : 'Jadwal ACC Desk Control' }}
              </div>
              <h4 class="ncm-title">📅 {{ selectedPopupFullDateLabel }}</h4>
            </div>
            <button type="button" class="ncm-close" @click="mobileCalPopupOpen = false" aria-label="Tutup popup">&times;</button>
          </div>

          <div class="ncd-cal-modal-body">
            <div v-if="!selectedCalCell.events || selectedCalCell.events.length === 0" class="ncm-empty">
              <span>🗓️</span>
              <div>
                <strong>Tidak ada pengajuan</strong>
                <p>Belum ada pengajuan atau jadwal pada tanggal ini untuk filter status aktif.</p>
              </div>
            </div>

            <div v-else class="ncm-list">
              <div class="ncm-summary-bar">
                Total pada tanggal ini: <strong>{{ selectedCalCell.events.length }} pengajuan</strong>
              </div>
              <div
                v-for="ev in selectedCalCell.events"
                :key="'pop-' + ev.key"
                class="ncm-item"
                :class="{ 'is-me-row': ev.isMe }"
              >
                <span class="m-pill" :class="[ev.pillClass, ev.cell.company_approved ? 'is-actual' : '']">{{ ev.symbol }}</span>
                <div class="ncm-item-info">
                  <div class="ncm-item-top">
                    <strong>{{ ev.nama }}</strong>
                    <span v-if="ev.isMe" class="ag-me-badge">Anda</span>
                  </div>
                  <div class="ncm-item-sub">
                    {{ ev.typeLabel }} &bull; {{ ev.statusText }}
                  </div>
                </div>
              </div>
            </div>
          </div>

          <div class="ncd-cal-modal-foot">
            <button type="button" class="ncm-btn-close" @click="mobileCalPopupOpen = false">Tutup</button>
          </div>
        </div>
      </div>
    </Teleport>
  </section>
</template>

<style scoped>
.naker-cuti-dash-card {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 16px;
  padding: 20px;
  display: flex;
  flex-direction: column;
  gap: 16px;
  box-shadow: 0 2px 10px rgba(15, 23, 42, 0.04);
}

.ncd-header {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 14px;
  border-bottom: 1px solid #f1f5f9;
  padding-bottom: 14px;
}
.ncd-title-wrap {
  flex: 1;
  min-width: 260px;
}

.ncd-eyebrow-row {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  margin-bottom: 6px;
}

.ncd-badge {
  font-size: 0.72rem;
  font-weight: 800;
  padding: 3px 10px;
  border-radius: 999px;
  background: #eff6ff;
  color: #1d4ed8;
  border: 1px solid #bfdbfe;
}

.ncd-period-chip {
  font-size: 0.74rem;
  color: #334155;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  padding: 3px 10px;
  border-radius: 999px;
}

.ncd-elig-chip {
  font-size: 0.72rem;
  font-weight: 700;
  padding: 3px 9px;
  border-radius: 999px;
}
.ncd-elig-chip.is-ok { background: #ecfdf5; color: #047857; }
.ncd-elig-chip.is-blocked { background: #fef2f2; color: #b91c1c; }

.ncd-title {
  margin: 0;
  font-size: 1.15rem;
  font-weight: 800;
  color: #0f172a;
}

.ncd-subtitle {
  margin: 4px 0 0;
  font-size: 0.82rem;
  color: #64748b;
}

.ncd-header-actions {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  flex-shrink: 0;
}

.ncd-year-wrap {
  display: inline-flex;
  align-items: center;
  gap: 6px;
}

.ncd-micro-lbl {
  font-size: 0.75rem;
  font-weight: 700;
  color: #64748b;
  margin: 0;
}

.ncd-year-select {
  width: 84px;
  height: 36px;
  margin: 0;
  padding: 0 8px;
  border: 1.5px solid #cbd5e1;
  border-radius: 9px;
  font-size: 0.82rem;
  font-weight: 700;
  background: #ffffff;
}

.ncd-btn-refresh {
  height: 36px;
  padding: 0 12px;
  border: 1px solid #cbd5e1;
  background: #f8fafc;
  color: #334155;
  border-radius: 9px;
  font-size: 0.8rem;
  font-weight: 700;
  cursor: pointer;
}
.ncd-btn-refresh:hover { background: #f1f5f9; }

.ncd-btn-apply {
  height: 36px;
  padding: 0 14px;
  border-radius: 9px;
  background: #2563eb;
  color: #ffffff;
  font-size: 0.82rem;
  font-weight: 700;
  text-decoration: none;
  display: inline-flex;
  align-items: center;
  white-space: nowrap;
}
.ncd-btn-apply:hover { background: #1d4ed8; }

.ncd-quota-strip {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 10px;
}

.ncd-kpi-box {
  border: 1px solid #e2e8f0;
  border-radius: 12px;
  padding: 12px 14px;
  background: #f8fafc;
  display: flex;
  flex-direction: column;
  gap: 4px;
}
.ncd-kpi-box.kpi-rem {
  background: #ecfdf5;
  border-color: #a7f3d0;
  color: #047857;
}
.ncd-kpi-box.kpi-rem.is-low {
  background: #fffbeb;
  border-color: #fde68a;
  color: #b45309;
}
.ncd-kpi-box.kpi-rem.is-empty {
  background: #fef2f2;
  border-color: #fecaca;
  color: #b91c1c;
}
.kpi-lbl {
  font-size: 0.68rem;
  font-weight: 800;
  color: #64748b;
  letter-spacing: 0.03em;
}
.kpi-val {
  font-size: 1.35rem;
  font-weight: 800;
  line-height: 1.1;
}
.kpi-val small {
  font-size: 0.74rem;
  font-weight: 700;
}
.text-blue { color: #1d4ed8; }
.text-purple { color: #7030a0; }
.text-rose { color: #e11d48; }
.text-sky { color: #0284c7; }
.text-off-dark { color: #0f172a; }
.text-ctsk { color: #4d7c0f; }

.ncd-monthly-block {
  border: 1px solid #e2e8f0;
  border-radius: 12px;
  padding: 12px 14px;
  background: #fcfdff;
}
.ncd-subblock-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
  margin-bottom: 10px;
  flex-wrap: wrap;
  gap: 6px;
}
.ncd-subblock-title {
  font-size: 0.84rem;
  font-weight: 800;
  color: #1e293b;
}
.ncd-subblock-meta {
  font-size: 0.76rem;
  color: #64748b;
}
.ncd-month-grid {
  display: grid;
  grid-template-columns: repeat(12, minmax(0, 1fr));
  gap: 6px;
}
.ncd-month-pill {
  border: 1px solid #e2e8f0;
  border-radius: 9px;
  padding: 6px 4px;
  text-align: center;
  background: #ffffff;
  display: flex;
  flex-direction: column;
  gap: 2px;
}
.ncd-month-pill.is-current {
  border-color: #93c5fd;
  background: #eff6ff;
}
.ncd-month-pill.has-usage {
  border-color: #c4b5fd;
  background: #f5f3ff;
}
.mp-name {
  font-size: 0.66rem;
  font-weight: 800;
  color: #64748b;
}
.mp-val {
  font-size: 0.92rem;
  color: #0f172a;
}
.ncd-month-pill.has-usage .mp-val {
  color: #6d28d9;
}

.ncd-schedule-block {
  border: 1px solid #e2e8f0;
  border-radius: 12px;
  padding: 14px;
  background: #ffffff;
  display: flex;
  flex-direction: column;
  gap: 12px;
}
.ncd-schedule-top {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 10px;
}
.ncd-view-switcher {
  display: inline-flex;
  background: #f1f5f9;
  padding: 3px;
  border-radius: 10px;
  gap: 4px;
  flex-wrap: wrap;
}
.ncd-view-btn {
  border: none;
  background: transparent;
  padding: 6px 12px;
  border-radius: 8px;
  font-size: 0.78rem;
  font-weight: 700;
  color: #475569;
  cursor: pointer;
}
.ncd-view-btn.active {
  background: #ffffff;
  color: #1d4ed8;
  box-shadow: 0 1px 3px rgba(15, 23, 42, 0.12);
}
.ncd-month-controls {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px;
}
.ncd-nav-btn {
  width: 32px;
  height: 32px;
  padding: 0;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  line-height: 1;
  border: 1px solid #cbd5e1;
  border-radius: 8px;
  background: #f8fafc;
  color: #334155;
  cursor: pointer;
  font-weight: 800;
}
.ncd-nav-btn:hover {
  background: #eff6ff;
  border-color: #93c5fd;
  color: #1d4ed8;
}
.ncd-select-sm {
  width: auto;
  height: 32px;
  margin: 0;
  padding: 0 8px;
  border: 1px solid #cbd5e1;
  border-radius: 8px;
  font-size: 0.8rem;
  font-weight: 700;
}
.ncd-year-input {
  width: 68px;
  height: 32px;
  margin: 0;
  padding: 0 6px;
  border: 1px solid #cbd5e1;
  border-radius: 8px;
  font-size: 0.8rem;
  font-weight: 700;
  text-align: center;
}
.ncd-quick-btn {
  height: 32px;
  padding: 0 10px;
  border: 1px solid #cbd5e1;
  border-radius: 8px;
  background: #ffffff;
  color: #475569;
  font-size: 0.74rem;
  font-weight: 700;
  cursor: pointer;
}
.ncd-quick-btn.active {
  background: #eff6ff;
  border-color: #93c5fd;
  color: #1d4ed8;
}

.ncd-status-bar {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  padding: 8px 10px;
  border-radius: 10px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
}
.ncd-status-pills {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}
.ncd-st-btn {
  border: 1px solid #cbd5e1;
  background: #ffffff;
  color: #475569;
  padding: 4px 10px;
  border-radius: 999px;
  font-size: 0.74rem;
  font-weight: 700;
  cursor: pointer;
}
.ncd-st-btn.active {
  background: #1d4ed8;
  border-color: #1d4ed8;
  color: #ffffff;
}
.ncd-legend-mini {
  display: flex;
  flex-wrap: wrap;
  gap: 5px;
}
.leg-chip {
  font-size: 0.68rem;
  font-weight: 800;
  padding: 2px 7px;
  border-radius: 6px;
}
.leg-l { background: #000000; color: #ffffff; }
.leg-cuti { background: #f3e8ff; color: #7030a0; }
.leg-ctd { background: #ffe4e6; color: #be123c; }
.leg-ctsk { background: #ecfccb; color: #3f6212; }

.ncd-cal-summary-row {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  margin-bottom: 10px;
  font-size: 0.82rem;
}
.ncd-self-totals {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}
.st-pill {
  font-size: 0.74rem;
  padding: 2px 8px;
  border-radius: 999px;
  background: #f1f5f9;
  color: #334155;
}
.st-l { background: #0f172a; color: #ffffff; }
.st-cuti { background: #f3e8ff; color: #7030a0; }
.st-ctd { background: #ffe4e6; color: #be123c; }
.st-ctsk { background: #ecfccb; color: #3f6212; }

.ncd-cal-split {
  display: grid;
  grid-template-columns: 360px minmax(0, 1fr);
  gap: 16px;
  align-items: stretch;
}

.ncd-cal-panel {
  border: 1px solid #e2e8f0;
  border-radius: 12px;
  padding: 12px 14px;
  background: #ffffff;
}
.ncd-cal-panel-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 8px;
  margin-bottom: 10px;
}
.cal-panel-title {
  font-size: 0.86rem;
  font-weight: 800;
  color: #0f172a;
}
.cal-panel-count {
  font-size: 0.7rem;
  font-weight: 700;
  color: #64748b;
  background: #f1f5f9;
  padding: 2px 8px;
  border-radius: 999px;
}
.cal-panel-count.has-items {
  background: #eff6ff;
  color: #1d4ed8;
}

.ncd-cal-grid {
  display: grid;
  grid-template-columns: repeat(7, minmax(0, 1fr));
  gap: 4px;
}
.ncd-cal-wd {
  text-align: center;
  font-size: 0.68rem;
  font-weight: 800;
  color: #64748b;
  padding-bottom: 4px;
}
.ncd-cal-wd.is-wknd { color: #dc2626; }

.ncd-cal-cell {
  position: relative;
  width: 100%;
  min-height: 46px;
  padding: 4px 2px;
  margin: 0;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  background: #ffffff;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 2px;
  cursor: pointer;
  line-height: 1.1;
  transition: background-color 0.14s ease, border-color 0.14s ease;
}
.ncd-cal-cell:hover:not(:disabled) {
  background: #f8fafc;
  border-color: #93c5fd;
}
.ncd-cal-cell.is-out {
  background: #f8fafc;
  border-color: #f1f5f9;
  cursor: default;
  opacity: 0.48;
}
.ncd-cal-cell.is-weekend:not(.is-out) {
  background: #fff9f9;
}
.ncd-cal-cell.has-event {
  border-color: #93c5fd;
  background: #eff6ff;
}
.ncd-cal-cell.has-team-only {
  border-color: #cbd5e1;
  background: #f8fafc;
}
.ncd-cal-cell.has-my-event {
  border-color: #60a5fa;
  background: #eff6ff;
}
.ncd-cal-cell.is-today {
  border-color: #2563eb;
  box-shadow: inset 0 0 0 1px #2563eb;
}
.ncd-cal-cell.is-selected {
  background: #dbeafe !important;
  border-color: #1d4ed8 !important;
  box-shadow: 0 0 0 2px rgba(29, 78, 216, 0.18);
}
.cal-me-corner {
  position: absolute;
  top: 4px;
  right: 4px;
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: #2563eb;
}
.cal-multi-count {
  font-size: 0.56rem;
  font-weight: 800;
  color: #1e40af;
  background: #dbeafe;
  border-radius: 999px;
  padding: 1px 5px;
  line-height: 1.25;
}
.cal-multi-dots {
  display: inline-flex;
  align-items: center;
  gap: 2px;
}
.cal-multi-dots i {
  width: 5px;
  height: 5px;
  border-radius: 50%;
  display: inline-block;
}
.dot-me { background: #2563eb; }
.ncd-cal-mobile-hint {
  display: none;
  margin: 8px 0 0;
  text-align: center;
  font-size: 0.7rem;
  font-weight: 600;
  color: #2563eb;
}

.cal-day-num {
  font-size: 0.76rem;
  font-weight: 700;
  color: #334155;
}
.ncd-cal-cell.is-out .cal-day-num {
  color: #94a3b8;
  font-weight: 600;
}
.ncd-cal-cell.is-weekend:not(.is-out) .cal-day-num {
  color: #dc2626;
}
.ncd-cal-cell.is-today .cal-day-num {
  color: #1d4ed8;
  font-weight: 900;
}

.cal-event-dot {
  display: inline-block;
  padding: 1px 4px;
  border-radius: 4px;
  font-size: 0.56rem;
  font-weight: 800;
  line-height: 1.15;
  letter-spacing: 0.01em;
  color: #ffffff;
  max-width: 100%;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.ncd-cal-foot-legend {
  display: flex;
  flex-wrap: wrap;
  justify-content: center;
  gap: 10px;
  margin-top: 10px;
  padding-top: 8px;
  border-top: 1px dashed #e2e8f0;
  font-size: 0.68rem;
  font-weight: 700;
  color: #64748b;
}
.leg-dot-item {
  display: inline-flex;
  align-items: center;
  gap: 4px;
}
.leg-dot-item i {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  display: inline-block;
}
.dot-l { background: #000000; }
.dot-cuti { background: #7030a0; }
.dot-ctd { background: #e11d48; }
.dot-ctsk { background: #65a30d; }

.ncd-agenda-panel {
  border: 1px solid #e2e8f0;
  border-radius: 12px;
  padding: 14px 16px;
  background: #f8fafc;
  min-height: 100%;
  display: flex;
  flex-direction: column;
  gap: 12px;
}
.ncd-agenda-head {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  gap: 10px;
  flex-wrap: wrap;
}
.agenda-title {
  margin: 0;
  font-size: 0.9rem;
  font-weight: 800;
  color: #0f172a;
}
.agenda-sub {
  margin: 2px 0 0;
  font-size: 0.76rem;
  color: #64748b;
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px;
}
.agenda-clear-day {
  padding: 1px 7px;
  font-size: 0.7rem;
  font-weight: 700;
  border: 1px solid #cbd5e1;
  border-radius: 999px;
  background: #ffffff;
  color: #1d4ed8;
  cursor: pointer;
}
.agenda-head-right {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
}
.agenda-scope-toggle {
  display: inline-flex;
  border: 1px solid #cbd5e1;
  border-radius: 8px;
  overflow: hidden;
  background: #ffffff;
}
.scope-mini-btn {
  padding: 4px 9px;
  font-size: 0.72rem;
  font-weight: 700;
  border: none;
  background: transparent;
  color: #475569;
  cursor: pointer;
}
.scope-mini-btn.active {
  background: #2563eb;
  color: #ffffff;
}
.agenda-cta-mini {
  display: inline-flex;
  align-items: center;
  padding: 5px 11px;
  border-radius: 8px;
  background: #eff6ff;
  border: 1px solid #bfdbfe;
  color: #1d4ed8;
  font-size: 0.76rem;
  font-weight: 700;
  text-decoration: none;
  white-space: nowrap;
}
.agenda-cta-mini:hover {
  background: #dbeafe;
}

.ncd-agenda-list {
  display: flex;
  flex-direction: column;
  gap: 8px;
  max-height: 290px;
  overflow-y: auto;
}
.ncd-agenda-row {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 8px 10px;
  border-radius: 10px;
  background: #ffffff;
  border: 1px solid #e2e8f0;
  cursor: pointer;
}
.ncd-agenda-row.is-me-row {
  background: #f8fbff;
  border-color: #bfdbfe;
}
.ncd-agenda-row.is-focused,
.ncd-agenda-row:hover {
  border-color: #93c5fd;
  background: #eff6ff;
}
.ag-naker-name {
  font-size: 0.8rem;
  font-weight: 800;
  color: #0f172a;
}
.ag-me-badge {
  padding: 1px 6px;
  border-radius: 999px;
  background: #2563eb;
  color: #ffffff;
  font-size: 0.58rem;
  font-weight: 800;
}
.ag-date-badge {
  width: 40px;
  height: 40px;
  border-radius: 9px;
  background: #eff6ff;
  border: 1px solid #dbeafe;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
  line-height: 1.05;
}
.ag-wd {
  font-size: 0.6rem;
  font-weight: 800;
  color: #3b82f6;
  text-transform: uppercase;
}
.ag-num {
  font-size: 0.92rem;
  font-weight: 900;
  color: #1e3a8a;
}
.ag-main {
  min-width: 0;
  flex: 1;
}
.ag-top {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
}
.ag-type {
  font-size: 0.8rem;
  font-weight: 700;
  color: #0f172a;
}
.ag-status {
  font-size: 0.72rem;
  color: #64748b;
  margin-top: 2px;
}

.ncd-agenda-empty {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 18px 14px;
  border-radius: 10px;
  background: #ffffff;
  border: 1px dashed #cbd5e1;
}
.empty-ico {
  font-size: 1.5rem;
  line-height: 1;
  flex-shrink: 0;
}
.empty-txt {
  display: flex;
  flex-direction: column;
  gap: 3px;
}
.empty-txt strong {
  font-size: 0.84rem;
  color: #1e293b;
}
.empty-txt span {
  font-size: 0.76rem;
  color: #64748b;
  line-height: 1.45;
}

.m-pill { color: #ffffff; }
.pill-l { background: #000000; color: #ffffff; }
.pill-cuti { background: #7030a0; }
.pill-ctd { background: #e11d48; }
.pill-ctsk { background: #65a30d; }
.pill-l.is-actual,
.pill-cuti.is-actual,
.pill-ctd.is-actual,
.pill-ctsk.is-actual {
  background: #059669;
}

.ncd-matrix-filters {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  margin-bottom: 10px;
}
.ncd-select-layanan {
  max-width: 240px;
  text-overflow: ellipsis;
}
.ncd-search-input {
  width: 200px;
  height: 32px;
  margin: 0;
  padding: 0 10px;
  border: 1px solid #cbd5e1;
  border-radius: 8px;
  font-size: 0.8rem;
}
.ncd-only-req-chk {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font-size: 0.76rem;
  font-weight: 600;
  color: #475569;
  text-transform: none;
  margin: 0;
  cursor: pointer;
}
.ncd-only-req-chk input {
  width: auto;
  margin: 0;
}

.ncd-table-scroll {
  overflow: auto;
  max-height: 440px;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
}
.ncd-matrix-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 0.74rem;
}
.ncd-matrix-table th,
.ncd-matrix-table td {
  border: 1px solid #e2e8f0;
  padding: 4px 5px;
  text-align: center;
  white-space: nowrap;
}
.ncd-matrix-table thead th {
  position: sticky;
  top: 0;
  z-index: 4;
  background: #0f766e;
  color: #ffffff;
  font-weight: 800;
}
.ncd-matrix-table th.is-wknd { background: #be123c; }
.sticky-no {
  position: sticky;
  left: 0;
  background: #ffffff;
  z-index: 2;
  min-width: 34px;
}
.sticky-nama {
  position: sticky;
  left: 34px;
  background: #ffffff;
  z-index: 2;
  text-align: left !important;
  min-width: 170px;
  max-width: 210px;
}
.ncd-matrix-table thead th.sticky-no,
.ncd-matrix-table thead th.sticky-nama {
  z-index: 6;
  background: #0f766e;
}
.ncd-matrix-table tr.is-me .sticky-no,
.ncd-matrix-table tr.is-me .sticky-nama {
  background: #eff6ff;
}
.mn-name {
  font-weight: 800;
  color: #0f172a;
  overflow: hidden;
  text-overflow: ellipsis;
}
.mn-lay {
  font-size: 0.66rem;
  color: #64748b;
  overflow: hidden;
  text-overflow: ellipsis;
}
.td-day.is-wknd { background: #fff5f5; }
.m-pill {
  display: inline-block;
  padding: 2px 5px;
  border-radius: 5px;
  font-size: 0.65rem;
  font-weight: 800;
}
.pill-auto { padding: 3px 8px; font-size: 0.72rem; }
.th-sum.sum-shift { background: #047857; }
.th-sum.sum-l { background: #000000; }
.th-sum.sum-cuti { background: #7030a0; }
.th-sum.sum-ctd { background: #e11d48; }
.th-sum.sum-ctsk { background: #65a30d; }
.td-sum { font-weight: 800; background: #f8fafc; }
.text-emerald { color: #047857; }

.ncd-final-meta-group {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
}
.ncd-final-badge {
  display: inline-flex;
  align-items: center;
  padding: 3px 10px;
  border-radius: 999px;
  background: #0f766e;
  color: #ffffff;
  font-size: 0.72rem;
  font-weight: 800;
}
.ncd-layanan-chip {
  font-size: 0.76rem;
  color: #1e293b;
  background: #ffffff;
  border: 1px solid #cbd5e1;
  border-radius: 999px;
  padding: 3px 10px;
}
.ncd-final-doc-note {
  font-size: 0.72rem;
  color: #64748b;
  font-weight: 600;
}
.leg-shift { background: #ecfdf5; color: #065f46; border: 1px solid #a7f3d0; }
.leg-tr { background: #dbeafe; color: #1e40af; border: 1px solid #93c5fd; }

.ncd-empty-final {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 10px;
  padding: 20px 14px;
}
.ncd-empty-sub {
  margin: 4px 0 0;
  font-size: 0.75rem;
  color: #64748b;
  max-width: 560px;
}
.ncd-period-jump-row {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  justify-content: center;
  gap: 8px;
  font-size: 0.74rem;
}
.ncd-jump-period-btn {
  border: 1px solid #93c5fd;
  background: #eff6ff;
  color: #1d4ed8;
  padding: 5px 11px;
  border-radius: 8px;
  font-size: 0.74rem;
  font-weight: 800;
  cursor: pointer;
}
.ncd-jump-period-btn:hover { background: #dbeafe; }

.ncd-my-week-strip {
  border: 1px solid #bfdbfe;
  background: #f0f7ff;
  border-radius: 10px;
  padding: 10px 12px;
  margin-bottom: 10px;
  display: flex;
  flex-direction: column;
  gap: 8px;
}
.mws-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px;
  font-size: 0.76rem;
}
.mws-title {
  font-weight: 800;
  color: #1e3a8a;
}
.mws-stats {
  color: #334155;
  font-size: 0.73rem;
}
.mws-days {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(76px, 1fr));
  gap: 6px;
}
.mws-day-chip {
  background: #ffffff;
  border: 1px solid #dbeafe;
  border-radius: 8px;
  padding: 5px 6px;
  display: flex;
  flex-direction: column;
  align-items: center;
  text-align: center;
  gap: 3px;
}
.mws-day-chip.is-wknd {
  background: #fff8f8;
  border-color: #fecdd3;
}
.mws-day-chip.is-today {
  border-color: #2563eb;
  box-shadow: inset 0 0 0 1px #2563eb;
}
.mws-d-lbl {
  font-size: 0.66rem;
  font-weight: 700;
  color: #64748b;
}
.mws-dash {
  color: #94a3b8;
  font-size: 0.72rem;
}

.ncd-week-bar {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  margin-bottom: 10px;
}
.ncd-week-pills {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 5px;
}
.ncd-week-arrow {
  width: 30px;
  height: 30px;
  padding: 0;
  border: 1px solid #cbd5e1;
  background: #f8fafc;
  color: #334155;
  border-radius: 8px;
  font-weight: 800;
  cursor: pointer;
}
.ncd-week-arrow:hover {
  background: #eff6ff;
  border-color: #93c5fd;
  color: #1d4ed8;
}
.ncd-week-btn {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  border: 1px solid #cbd5e1;
  background: #ffffff;
  color: #334155;
  padding: 5px 10px;
  border-radius: 8px;
  font-size: 0.74rem;
  font-weight: 700;
  cursor: pointer;
}
.ncd-week-btn small {
  font-weight: 600;
  opacity: 0.8;
}
.ncd-week-btn.is-current:not(.active) {
  border-color: #6ee7b7;
  background: #ecfdf5;
  color: #065f46;
}
.ncd-week-btn.active {
  background: #1d4ed8;
  border-color: #1d4ed8;
  color: #ffffff;
}
.wk-now-dot {
  width: 7px;
  height: 7px;
  border-radius: 50%;
  background: #10b981;
  display: inline-block;
}
.ncd-week-btn.active .wk-now-dot {
  background: #a7f3d0;
}

.ncd-team-counter {
  margin-left: auto;
  font-size: 0.74rem;
  color: #64748b;
}

.ncd-weekly-table th.is-today-col {
  background: #1d4ed8 !important;
}
.ncd-weekly-table td.is-today-col {
  background: #eff6ff;
}
.th-week-day {
  min-width: 68px;
}
.th-today-tag {
  display: inline-block;
  margin-left: 3px;
  padding: 1px 4px;
  border-radius: 4px;
  background: #fef08a;
  color: #854d0e;
  font-size: 0.56rem;
  font-weight: 900;
  vertical-align: middle;
}
.mn-name-row {
  display: flex;
  align-items: center;
  gap: 6px;
}
.mn-me-badge {
  padding: 1px 6px;
  border-radius: 999px;
  background: #2563eb;
  color: #ffffff;
  font-size: 0.58rem;
  font-weight: 800;
  flex-shrink: 0;
}
.td-dash {
  color: #cbd5e1;
}
.ncd-wk-foot td {
  background: #f1f5f9 !important;
  font-size: 0.71rem;
  font-weight: 800;
}

.fs-badge {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  text-align: center;
  min-width: 28px;
  padding: 2px 7px;
  border-radius: 5px;
  font-size: 0.68rem;
  font-weight: 800;
  line-height: 1.25;
}
.fs-badge-shift {
  background: #ecfdf5;
  color: #065f46;
  border: 1px solid #a7f3d0;
}
.fs-badge-po {
  background: #f97316;
  color: #000000;
  border: 1px solid #ea580c;
}
.fs-badge-fg {
  background: #fde047;
  color: #000000;
  border: 1px solid #eab308;
}
.fs-badge-ai {
  background: #ffffff;
  color: #0f172a;
  border: 1px solid #94a3b8;
}
.fs-badge-tr {
  background: #dbeafe;
  color: #1e40af;
  border: 1px solid #93c5fd;
}
.fs-badge-off {
  background: #000000;
  color: #ffffff;
  border: 1px solid #000000;
}
.fs-badge-cuti {
  background: #7030a0;
  color: #ffffff;
}
.fs-badge-ctd {
  background: #e11d48;
  color: #ffffff;
}
.fs-badge-ctsk {
  background: #ecfccb;
  color: #3f6212;
  border: 1px solid #bef264;
}
.fs-badge-resign {
  background: #f1f5f9;
  color: #64748b;
  text-decoration: line-through;
}

.ncd-req-cards {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(260px, 1fr));
  gap: 10px;
}
.ncd-req-item {
  border: 1px solid #e2e8f0;
  border-radius: 10px;
  padding: 10px 12px;
  background: #f8fafc;
  display: flex;
  flex-direction: column;
  gap: 6px;
}
.req-item-top {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px;
}
.req-dur-badge {
  font-size: 0.72rem;
  font-weight: 800;
  color: #334155;
  background: #e2e8f0;
  padding: 2px 7px;
  border-radius: 999px;
}
.req-status-chip {
  margin-left: auto;
  font-size: 0.68rem;
  font-weight: 800;
  padding: 2px 8px;
  border-radius: 999px;
  background: #fef3c7;
  color: #92400e;
}
.req-status-chip.approved_sesuai { background: #dcfce7; color: #166534; }
.req-status-chip.approved_switch { background: #dbeafe; color: #1e40af; }
.req-status-chip.rejected { background: #fee2e2; color: #991b1b; }
.req-status-chip.cancelled { background: #f1f5f9; color: #475569; }
.req-cancel-mini-btn {
  padding: 3px 9px;
  border-radius: 7px;
  border: 1px solid #fca5a5;
  background: #fef2f2;
  color: #b91c1c;
  font-size: 0.7rem;
  font-weight: 700;
  cursor: pointer;
}
.req-cancel-mini-btn:hover:not(:disabled) {
  background: #fee2e2;
}
.req-actual-chip {
  font-size: 0.66rem;
  font-weight: 800;
  padding: 2px 7px;
  border-radius: 999px;
  background: #059669;
  color: #ffffff;
}
.req-dates-line { font-size: 0.78rem; color: #1e293b; }
.req-note-line { font-size: 0.74rem; color: #475569; }
.req-dc-note { font-size: 0.72rem; color: #1d4ed8; font-weight: 600; }

.ncd-loading-box,
.ncd-empty-hint {
  text-align: center;
  padding: 16px 12px;
  font-size: 0.8rem;
  color: #64748b;
  background: #f8fafc;
  border: 1px dashed #cbd5e1;
  border-radius: 10px;
}

@media (max-width: 960px) {
  .ncd-cal-split {
    grid-template-columns: 1fr;
  }
  .ncd-cal-mobile-hint {
    display: block;
  }
  .ncd-month-grid {
    grid-template-columns: repeat(6, minmax(0, 1fr));
  }
}

.ncd-cal-modal-backdrop {
  position: fixed;
  inset: 0;
  z-index: 9999;
  background: rgba(15, 23, 42, 0.55);
  backdrop-filter: blur(2px);
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 20px 16px;
}

.ncd-cal-modal-card {
  width: 100%;
  max-width: 440px;
  max-height: min(78dvh, 520px);
  background: #ffffff;
  border-radius: 16px;
  border: 1px solid #e2e8f0;
  box-shadow: 0 20px 45px rgba(15, 23, 42, 0.25);
  display: flex;
  flex-direction: column;
  overflow: hidden;
  animation: ncmSlideUp 0.16s ease-out;
}

@keyframes ncmSlideUp {
  from {
    opacity: 0;
    transform: translateY(12px) scale(0.98);
  }
  to {
    opacity: 1;
    transform: translateY(0) scale(1);
  }
}

.ncd-cal-modal-head {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  gap: 10px;
  padding: 14px 16px;
  background: #f8fafc;
  border-bottom: 1px solid #e2e8f0;
}

.ncm-eyebrow {
  font-size: 0.68rem;
  font-weight: 800;
  text-transform: uppercase;
  letter-spacing: 0.04em;
  color: #2563eb;
  margin-bottom: 2px;
}

.ncm-title {
  margin: 0;
  font-size: 0.94rem;
  font-weight: 800;
  color: #0f172a;
}

.ncm-close {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 32px;
  height: 32px;
  padding: 0;
  margin: 0;
  border-radius: 8px;
  border: 1px solid #cbd5e1;
  background: #ffffff;
  color: #475569;
  font-size: 1.2rem;
  line-height: 1;
  cursor: pointer;
  flex-shrink: 0;
}
.ncm-close:hover {
  background: #f1f5f9;
  color: #0f172a;
}

.ncd-cal-modal-body {
  padding: 14px 16px;
  overflow-y: auto;
  flex: 1;
}

.ncm-empty {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 14px;
  border-radius: 10px;
  background: #f8fafc;
  border: 1px dashed #cbd5e1;
  font-size: 0.8rem;
  color: #475569;
}

.ncm-empty p {
  margin: 2px 0 0;
  font-size: 0.74rem;
  color: #64748b;
}

.ncm-summary-bar {
  font-size: 0.76rem;
  color: #475569;
  margin-bottom: 10px;
}

.ncm-list {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.ncm-item {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 10px 12px;
  border-radius: 10px;
  border: 1px solid #e2e8f0;
  background: #ffffff;
}

.ncm-item.is-me-row {
  background: #eff6ff;
  border-color: #93c5fd;
}

.ncm-item-info {
  min-width: 0;
  flex: 1;
}

.ncm-item-top {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
  font-size: 0.82rem;
  color: #0f172a;
}

.ncm-item-sub {
  font-size: 0.72rem;
  color: #64748b;
  margin-top: 2px;
}

.ncd-cal-modal-foot {
  padding: 10px 16px;
  background: #f8fafc;
  border-top: 1px solid #e2e8f0;
  display: flex;
  justify-content: flex-end;
}

.ncm-btn-close {
  padding: 7px 16px;
  border-radius: 8px;
  border: 1px solid #cbd5e1;
  background: #ffffff;
  color: #0f172a;
  font-size: 0.8rem;
  font-weight: 700;
  cursor: pointer;
}

@media (max-width: 768px) {
  .naker-cuti-dash-card {
    padding: 14px;
  }
  .ncd-quota-strip {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
  .ncd-month-grid {
    grid-template-columns: repeat(4, minmax(0, 1fr));
  }
  .ncd-schedule-block {
    padding: 12px;
  }
  .ncd-view-switcher {
    width: 100%;
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(0, 1fr));
    gap: 4px;
  }
  .ncd-view-btn {
    width: 100%;
    text-align: center;
    padding: 7px 8px;
    font-size: 0.74rem;
  }
  .ncd-month-controls {
    width: 100%;
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
  }
  .ncd-select-sm {
    flex: 1 1 calc(100% - 150px);
    min-width: 0;
  }
  .ncd-quick-btn {
    flex: 1 1 calc(50% - 3px);
  }
  .ncd-status-bar {
    padding: 10px;
    gap: 8px;
  }
  .ncd-status-pills {
    width: 100%;
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 6px;
  }
  .ncd-st-btn {
    width: 100%;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    text-align: center;
    padding: 7px 6px;
    font-size: 0.71rem;
  }
  .ncd-self-totals {
    width: 100%;
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 5px;
  }
  .ncd-self-totals .st-pill {
    text-align: center;
    padding: 4px 2px;
    font-size: 0.68rem;
    white-space: nowrap;
  }
  .ncd-cal-cell {
    min-height: 42px;
    padding: 3px 2px;
  }
  .ncd-select-layanan,
  .ncd-search-input {
    width: 100%;
    max-width: 100%;
  }
}
</style>
