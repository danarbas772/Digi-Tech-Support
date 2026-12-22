<script setup>
import { ref, computed, inject, onMounted, onUnmounted, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import api, { API_BASE_URL } from '../services/api';
import { useAuthStore } from '../stores/auth';
import { useBmkgTime } from '../composables/useBmkgTime';
import CutiSettingsRulesPanel from '../components/CutiSettingsRulesPanel.vue';
import UploadJadwalFinalPanel from '../components/UploadJadwalFinalPanel.vue';
import UploadLabulPanel from '../components/UploadLabulPanel.vue';
import SearchableCombobox from '../components/SearchableCombobox.vue';
import ActionDialogModal from '../components/ActionDialogModal.vue';
import NakerHistoryTimeline from '../components/NakerHistoryTimeline.vue';
import { exportDigiDcMatrixExcel, exportRekapCutiExcel } from '../utils/digiDcExcelExport';
import { isWanitaGender, normalizeGenderValue } from '../utils/genderHelper';

const route = useRoute();
const router = useRouter();
const auth = useAuthStore();
const { timeDisplay, isServerSynced } = useBmkgTime();
const sidebarCollapsed = inject('sidebarCollapsed', ref(false));
const hasSidebarShell = inject('hasSidebarShell', ref(false));

// ─── HAK AKSES PERAN ──────────────────────────────────────────────
const isDcOrAdmin = computed(() => {
  return auth.hasRole('DC') || auth.hasRole('SPV') || auth.hasRole('Admin');
});

// ─── ACTIVE MAIN MENU & SUB TAB ──────────────────────────────────
// 3 Menu Navigasi Digi DC:
// a. Monitoring Cuti: sisa_cuti | rekap_bulan | input_request | pengajuan_ctd | cuti_settings
// b. Approval & Validasi DC: approval_dc | jadwal_matriks | input_ctd | upload_final | upload_labul
// c. History Naker: history_mutasi | history_resign | history_jadwal
const MONITORING_TABS = ['sisa_cuti', 'rekap_bulan', 'input_request', 'pengajuan_ctd', 'cuti_settings'];
const APPROVAL_TABS = ['approval_dc', 'jadwal_matriks', 'input_ctd', 'upload_final', 'upload_labul'];
const HISTORY_TABS = ['history_mutasi', 'history_resign', 'history_jadwal'];
const NAKER_TABS = ['input_request', 'input_ctd'];
const ALL_DC_TABS = [...MONITORING_TABS, ...APPROVAL_TABS, ...HISTORY_TABS];

function resolveInitialTab() {
  const qTab = String(route.query.tab || '').trim();
  if (!isDcOrAdmin.value) {
    return NAKER_TABS.includes(qTab) ? qTab : 'input_request';
  }
  return ALL_DC_TABS.includes(qTab) ? qTab : 'approval_dc';
}

const activeTab = ref(resolveInitialTab());
const activeMainMenu = computed(() => {
  if (MONITORING_TABS.includes(activeTab.value)) return 'monitoring';
  if (HISTORY_TABS.includes(activeTab.value)) return 'history';
  return 'approval';
});

watch(
  () => route.query.tab,
  (newTab) => {
    const tabStr = String(newTab || '').trim();
    if (!isDcOrAdmin.value) {
      const target = NAKER_TABS.includes(tabStr) ? tabStr : 'input_request';
      if (target !== activeTab.value) {
        handleTabChange(target, false);
      }
      return;
    }
    if (ALL_DC_TABS.includes(tabStr) && tabStr !== activeTab.value) {
      handleTabChange(tabStr, false);
    }
  }
);

// ─── STATE UMUM & ALERTS ──────────────────────────────────────────
const loading = ref(false);
const errorMsg = ref('');
const successMsg = ref('');
const myKuota = ref(null);
const mySubmissionKuota = ref(null);
const latestLabulInfo = ref(null);
const referenceLabulInfo = ref(null);
const myRequestsList = ref([]);
const loadingMyRequests = ref(false);
const cutiRules = ref({
  annual_quota: 12,
  min_tenure_enabled: true,
  min_tenure_months: 12,
  null_join_date_eligible: true,
  allow_req_off_below_tenure: true,
  submission_window_start_day: 5,
  submission_window_end_day: 10,
  submission_window_mode: 'SCHEDULED',
});

const monthNamesFullId = [
  'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
  'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember',
];

function pad2(n) {
  return String(n).padStart(2, '0');
}

function formatYmdLocal(d) {
  return `${d.getFullYear()}-${pad2(d.getMonth() + 1)}-${pad2(d.getDate())}`;
}

function getLocalTodayIso() {
  return formatYmdLocal(new Date());
}

function getLocalNextMonthPeriod() {
  const now = new Date();
  const curStart = new Date(now.getFullYear(), now.getMonth(), 1);
  const curEnd = new Date(now.getFullYear(), now.getMonth() + 1, 0);
  const start = new Date(now.getFullYear(), now.getMonth() + 1, 1);
  const end = new Date(start.getFullYear(), start.getMonth() + 1, 0);
  return {
    year: start.getFullYear(),
    month: start.getMonth() + 1,
    start_date: formatYmdLocal(start),
    end_date: formatYmdLocal(end),
    label: `${monthNamesFullId[start.getMonth()]} ${start.getFullYear()}`,
    current_year: now.getFullYear(),
    current_month: now.getMonth() + 1,
    current_month_label: `${monthNamesFullId[now.getMonth()]} ${now.getFullYear()}`,
    current_month_start: formatYmdLocal(curStart),
    current_month_end: formatYmdLocal(curEnd),
    today_wib: formatYmdLocal(now),
    current_day_wib: now.getDate(),
    window_start_day: 5,
    window_end_day: 10,
    window_mode: 'SCHEDULED',
    window_is_open: true,
    window_status_text: '',
  };
}

const submissionPeriod = ref(getLocalNextMonthPeriod());

// ─── TAB 1: SISA CUTI PER TAHUN ──────────────────────────────────
const nowDate = new Date();
const currentYearDefault = nowDate.getFullYear();
const currentMonthDefault = nowDate.getMonth() + 1;
const rekapTahun = ref(currentYearDefault);
const rekapYearOptions = computed(() => {
  return Array.from(new Set([currentYearDefault - 1, currentYearDefault, submissionPeriod.value.year])).sort((a, b) => a - b);
});
const summary = ref({
  total_naker: 0,
  total_hak_cuti: 0,
  total_cuti_diambil: 0,
  total_sisa_cuti: 0,
  hampir_habis_count: 0,
  aman_count: 0,
  total_ctd: 0,
});
const nakerList = ref([]);
const layanansList = ref([]);
const teamLeadersList = ref([]);
const loadingAllNakers = ref(false);
let inFlightAllNakersPromise = null;
const currentPage = ref(1);
const totalPages = ref(1);
const totalRecords = ref(0);
const perPage = ref(15);
const filterNama = ref('');
const filterLayanan = ref('');
const filterStatus = ref('');
const filterEligibility = ref('');
const exportingExcel = ref(false);

// Panel Monitoring & History Naker DC (pindah layanan, role, baru, resign, riwayat jadwal)
const monitoringChanges = ref([]);
const monitoringChangesSummary = ref({
  total_changes: 0,
  pindah_layanan_count: 0,
  resign_count: 0,
  baru_count: 0,
  role_changed_count: 0,
});
const loadingMonitoringChanges = ref(false);
const clearingMonitoringLogs = ref(false);
const deletingMonitoringLogId = ref('');
const monitoringChangeType = ref('all');
const monitoringChangeSearch = ref('');
const resignedNakersList = ref([]);
const historyResignSearch = ref('');
const historyResignLayanan = ref('');
const historyExplorerSearch = ref('');
const selectedHistoryNakerKey = ref('');
const loadingHistoryExplorer = ref(false);
const historyExplorerData = ref({
  profile: null,
  layanan_history: [],
  schedule_history: [],
});
const reactivatingNakerKey = ref('');

// Sub-menu di Perubahan & Mutasi: 'log' (Log Perubahan) | 'resign_selector' (Pemilihan Naker Resign / Pemutusan)
const mutasiSubTab = ref('log');
const mutasiDirectorySearch = ref('');
const mutasiDirectoryLayanan = ref('');
const mutasiDirectoryStatus = ref('all');
const selectedMutasiNakerKeys = ref([]);
const savingMutasiResignStatus = ref(false);
const mutasiResignForm = ref({
  resign_type: 'sudah_resign',
  effective_year: new Date().getFullYear(),
  effective_month: new Date().getMonth() + 1,
  effective_date: '',
  reason: '',
});

// Modal Edit Profil Operasional & History Layanan/Jadwal Naker
const showProfileModal = ref(false);
const profileModalTab = ref('profil');
const savingProfile = ref(false);
const loadingProfileHistory = ref(false);
const profileHistoryData = ref({
  profile: null,
  layanan_history: [],
  schedule_history: [],
});
const profileForm = ref({
  kuota_id: null,
  user_id: null,
  nama: '',
  username_sip: '',
  finger_id: '',
  team_leader: '',
  gender: 'PRIA',
  layanan: '',
});

// Modal Bulk Set Team Leader per Layanan
const showBulkTlModal = ref(false);
const savingBulkTl = ref(false);
const bulkTlForm = ref({
  layanan: '',
  team_leader: '',
});

// ─── TAB 2: REKAP BULANAN ─────────────────────────────────────────
const monthKeys = ['JAN', 'FEB', 'MAR', 'APR', 'MEI', 'JUN', 'JUL', 'AGU', 'SEP', 'OKT', 'NOV', 'DES'];

// ─── TAB 3: FORM PENGAJUAN CUTI & REQ OFF ─────────────────────────
const allNakersForSelect = ref([]);
const nakersForSubmission = ref([]);
const CTSK_REQUEST_TYPES = ['CTSK_MELAHIRKAN', 'CTSK_MENIKAH'];
const QUOTA_CUTI_REQUEST_TYPES = ['CUTI_TAHUNAN', 'CTD', ...CTSK_REQUEST_TYPES];

const REQUEST_TYPE_OPTIONS = [
  { value: 'REQ_OFF', label: 'Request OFF (Libur)', requiresTenure: false },
  { value: 'CUTI_TAHUNAN', label: 'Cuti Tahunan', requiresTenure: true },
  { value: 'CTSK_MENIKAH', label: 'CTSK Menikah (Maks. 5 Hari)', requiresTenure: true },
  { value: 'CTSK_MELAHIRKAN', label: 'CTSK Melahirkan (Maks. 90 Hari)', requiresTenure: true },
];

function createRequestItem(defaultType = 'REQ_OFF') {
  const defaultPeriodStart = submissionPeriod.value.start_date;
  const useRange = CTSK_REQUEST_TYPES.includes(defaultType);
  return {
    id: `req-item-${Date.now()}-${Math.random().toString(36).slice(2, 7)}`,
    request_type: defaultType,
    date_mode: useRange ? 'range' : 'specific',
    start_date: useRange ? defaultPeriodStart : '',
    end_date: useRange ? defaultPeriodStart : '',
    date_slots: ['', ''],
    total_days: useRange ? 1 : 0,
    evidence_file: null,
    evidence_preview_url: '',
    evidence_name: '',
    evidence_size: 0,
    evidence_kind: '',
  };
}

const reqForm = ref({
  nama: auth.user?.name || '',
  layanan: auth.user?.jabatan || '',
  items: [createRequestItem('REQ_OFF')],
  alasan: '',
});
const submittingReq = ref(false);

function isCtskType(type) {
  return CTSK_REQUEST_TYPES.includes(type);
}

function getMaxDaysForType(type) {
  if (type === 'CTSK_MENIKAH') return 5;
  if (type === 'CTSK_MELAHIRKAN') return 90;
  return 2;
}

function getDateSlotTitle(type, idx) {
  const num = idx + 1;
  return type === 'CUTI_TAHUNAN' ? `TGL CUTI ${num}` : `TGL REQ OFF ${num}`;
}

function isQuotaCutiType(type) {
  return QUOTA_CUTI_REQUEST_TYPES.includes(type);
}

function requiresEvidenceForType(type) {
  return ['CUTI_TAHUNAN', 'CTSK_MENIKAH', 'CTSK_MELAHIRKAN'].includes(type);
}

function getEvidenceFieldLabel(type) {
  if (type === 'CTSK_MENIKAH') return 'Evidence Surat / Buku Nikah (PDF / Gambar)';
  if (type === 'CTSK_MELAHIRKAN') return 'Evidence Surat Dokter / Kelahiran (PDF / Gambar)';
  if (type === 'CTD') return 'Evidence Pendukung CTD (PDF / Gambar)';
  return 'Evidence Pendukung Cuti (PDF / Gambar)';
}

function formatFileBytes(bytes) {
  const n = Number(bytes || 0);
  if (!Number.isFinite(n) || n <= 0) return '0 B';
  if (n < 1024) return `${n} B`;
  if (n < 1024 * 1024) return `${(n / 1024).toFixed(1)} KB`;
  return `${(n / (1024 * 1024)).toFixed(2)} MB`;
}

function clearItemEvidence(item) {
  if (!item) return;
  if (item.evidence_preview_url && String(item.evidence_preview_url).startsWith('blob:')) {
    URL.revokeObjectURL(item.evidence_preview_url);
  }
  item.evidence_file = null;
  item.evidence_preview_url = '';
  item.evidence_name = '';
  item.evidence_size = 0;
  item.evidence_kind = '';
}

function parseSelectedEvidenceFile(file) {
  if (!file) return null;
  const maxBytes = 15 * 1024 * 1024;
  const nameLower = String(file.name || '').toLowerCase();
  const mimeLower = String(file.type || '').toLowerCase();
  const isPdf = mimeLower === 'application/pdf' || nameLower.endsWith('.pdf');
  const isImage = ['image/jpeg', 'image/jpg', 'image/png', 'image/webp'].includes(mimeLower)
    || /\.(jpe?g|png|webp)$/i.test(nameLower);

  if (!isPdf && !isImage) {
    showPopupAlert(
      'Format Evidence Tidak Didukung',
      'Harap unggah file PDF atau gambar (JPG, JPEG, PNG, atau WEBP).',
      'warning'
    );
    return null;
  }
  if (file.size > maxBytes) {
    showPopupAlert(
      'Ukuran File Terlalu Besar',
      `Ukuran file maksimal 15 MB (file terpilih: ${formatFileBytes(file.size)}).`,
      'warning'
    );
    return null;
  }
  return {
    file,
    name: file.name || (isPdf ? 'evidence.pdf' : 'evidence.jpg'),
    size: file.size || 0,
    kind: isPdf ? 'pdf' : 'image',
    previewUrl: isImage ? URL.createObjectURL(file) : '',
  };
}

function onItemEvidenceSelected(item, event) {
  const inputEl = event?.target;
  const file = inputEl?.files?.[0];
  if (inputEl) inputEl.value = '';
  const parsed = parseSelectedEvidenceFile(file);
  if (!parsed) return;
  clearItemEvidence(item);
  item.evidence_file = parsed.file;
  item.evidence_name = parsed.name;
  item.evidence_size = parsed.size;
  item.evidence_kind = parsed.kind;
  item.evidence_preview_url = parsed.previewUrl;
}

function getRequestEvidenceUrl(reqId, download = false) {
  if (!reqId) return '';
  const params = new URLSearchParams();
  if (auth.token) {
    params.set('token', auth.token);
  }
  params.set(download ? 'download' : 'inline', '1');
  return `${API_BASE_URL}/cuti/requests/${reqId}/evidence?${params.toString()}`;
}

function getCompressionBadgeText(req) {
  if (!req || !req.has_evidence) return '';
  if (req.evidence_kind === 'pdf') return 'PDF';
  const savings = Number(req.evidence_savings_pct || 0);
  return savings > 0 ? `-${savings}%` : '';
}

function getRequestTypeLabel(type, short = false) {
  switch (type) {
    case 'REQ_OFF': return short ? 'Request OFF' : 'Request OFF (L)';
    case 'CUTI_TAHUNAN': return 'Cuti Tahunan';
    case 'CTD': return short ? 'CTD' : 'CTD (Cuti Mendadak)';
    case 'CTSK_MELAHIRKAN': return 'CTSK Melahirkan';
    case 'CTSK_MENIKAH': return 'CTSK Menikah';
    default: return type || '-';
  }
}

function getRequestTypePillClass(type, matrixType = '') {
  if (matrixType === 'CTD' || type === 'CTD') return 'pill-ctd';
  if (matrixType === 'CTSK' || isCtskType(type)) return 'pill-ctsk';
  if (matrixType === 'L' || type === 'REQ_OFF') return 'pill-l';
  return 'pill-cuti';
}

function getRequestTypeMatrixSymbol(cell) {
  if (!cell) return '';
  if (cell.request_type === 'CTD' || cell.type === 'CTD') return 'CTD';
  if (cell.type === 'CTSK' || isCtskType(cell.request_type)) return 'CTSK';
  if (cell.type === 'L' || cell.request_type === 'REQ_OFF') return 'L';
  return 'CUTI';
}

const hasAnyCtskSelected = computed(() => reqForm.value.items.some(it => isCtskType(it.request_type)));

const reqTotalDurationDays = computed(() => {
  return reqForm.value.items.reduce((sum, it) => sum + (Number(it.total_days) || 0), 0);
});

const hasBlockedTypeInForm = computed(() => {
  return reqForm.value.items.some(it => (
    (it.request_type === 'REQ_OFF' && !isReqNakerEligibleForReqOff.value)
    || (it.request_type === 'CUTI_TAHUNAN' && !isReqNakerEligibleForCutiTahunan.value)
    || (isCtskType(it.request_type) && !isReqNakerEligibleForCuti.value)
  ));
});

function getFilledSlots(item) {
  return (item.date_slots || [])
    .map(d => String(d || '').trim())
    .filter(d => /^\d{4}-\d{2}-\d{2}$/.test(d));
}

function getUniqueSlotDates(item) {
  return Array.from(new Set(getFilledSlots(item))).sort();
}

function hasDuplicateSlots(item) {
  return getFilledSlots(item).length > getUniqueSlotDates(item).length;
}

function recomputeItemDays(item) {
  if (!item) return;
  if (item.date_mode === 'specific') {
    item.total_days = getUniqueSlotDates(item).length;
    return;
  }
  if (item.start_date && item.end_date) {
    if (item.end_date < item.start_date) {
      item.end_date = item.start_date;
    }
    const [sy, sm, sd] = item.start_date.split('-').map(Number);
    const [ey, em, ed] = item.end_date.split('-').map(Number);
    const s = new Date(sy, sm - 1, sd);
    const e = new Date(ey, em - 1, ed);
    const diff = Math.round((e - s) / (1000 * 60 * 60 * 24)) + 1;
    item.total_days = diff > 0 ? diff : 1;
  }
}

const dailyQuotaState = ref({
  layanan: '',
  total_naker: 0,
  max_daily_cuti: 1,
  mode: 'AUTO_RATIO',
  is_unlimited: false,
  rule_label: '',
  year: submissionPeriod.value.year,
  month: submissionPeriod.value.month,
  dates: {},
});
const loadingDailyQuota = ref(false);

const fullDatesInPeriod = computed(() => {
  if (dailyQuotaState.value?.is_unlimited) return [];
  const entries = Object.entries(dailyQuotaState.value?.dates || {});
  return entries
    .filter(([, info]) => Boolean(info?.is_full))
    .sort(([a], [b]) => a.localeCompare(b))
    .map(([dateStr, info]) => ({
      date: dateStr,
      day: Number(dateStr.slice(8, 10)),
      used: info.used,
      max: info.max,
    }));
});

async function fetchDailyQuota(yearOverride = null, monthOverride = null) {
  const yr = Number(yearOverride || submissionPeriod.value.year);
  const mo = Number(monthOverride || submissionPeriod.value.month);
  const namaTarget = (reqForm.value.nama || auth.user?.name || '').trim();
  const layTarget = (activeReqNakerStats.value?.layanan || reqForm.value.layanan || '').trim();
  loadingDailyQuota.value = true;
  try {
    const params = { year: yr, month: mo };
    if (isDcOrAdmin.value) {
      if (layTarget) params.layanan = layTarget;
      if (namaTarget) params.nama = namaTarget;
    }
    const { data } = await api.get('/cuti/daily-quota', { params });
    if (data) {
      dailyQuotaState.value = data;
    }
  } catch (err) {
    console.error('Failed to fetch daily quota:', err);
  } finally {
    loadingDailyQuota.value = false;
  }
}

function getDateQuotaInfo(dateStr) {
  const d = String(dateStr || '').trim();
  if (!/^\d{4}-\d{2}-\d{2}$/.test(d)) return null;
  return dailyQuotaState.value?.dates?.[d] || null;
}

function showDailyQuotaFullPopup(dateStr, qInfo) {
  const layananTxt = dailyQuotaState.value?.layanan || activeReqNakerStats.value?.layanan || reqForm.value.layanan || '-';
  const ruleTxt = dailyQuotaState.value?.rule_label || '';
  const statTxt = qInfo
    ? `${qInfo.used} / ${qInfo.max} Naker (Batas Maksimal Terlampaui)`
    : 'Batas Maksimal Terlampaui';
  openActionDialog({
    mode: 'alert',
    variant: 'danger',
    title: 'Batas Cuti Tanggal Penuh',
    message: `Tanggal ${dateStr} (${layananTxt}) sudah penuh (${qInfo ? `${qInfo.used}/${qInfo.max} org` : 'penuh'}). Silakan pilih tanggal lain.`,
    details: [
      { label: 'Layanan', value: layananTxt },
      { label: 'Tanggal', value: dateStr },
      { label: 'Kuota Terpakai', value: statTxt, highlight: 'red' },
      ...(ruleTxt ? [{ label: 'Aturan', value: ruleTxt }] : []),
    ],
    confirmText: 'Pilih Tanggal Lain',
  });
}

function getQuotaChipText(qInfo) {
  if (!qInfo) return '';
  if (qInfo.is_unlimited) return 'Tersedia (Tanpa Batas Harian)';
  if (qInfo.is_full) return `Penuh (${qInfo.used}/${qInfo.max}) — Batas terlampaui`;
  return `Tersedia (${qInfo.used}/${qInfo.max} terisi)`;
}

function checkSlotQuotaOnChange(item, slotIdx) {
  recomputeItemDays(item);
  if (!item || item.request_type !== 'CUTI_TAHUNAN') return;
  const picked = String(item.date_slots?.[slotIdx] || '').trim();
  if (!/^\d{4}-\d{2}-\d{2}$/.test(picked)) return;
  const qInfo = getDateQuotaInfo(picked);
  if (qInfo?.is_full) {
    item.date_slots[slotIdx] = '';
    recomputeItemDays(item);
    showDailyQuotaFullPopup(picked, qInfo);
  }
}

function enumerateRangeDates(startStr, endStr) {
  if (!startStr || !endStr || endStr < startStr) return [];
  const [sy, sm, sd] = startStr.split('-').map(Number);
  const [ey, em, ed] = endStr.split('-').map(Number);
  const cur = new Date(sy, sm - 1, sd);
  const endDt = new Date(ey, em - 1, ed);
  const res = [];
  let guard = 0;
  while (cur <= endDt && guard < 120) {
    res.push(`${cur.getFullYear()}-${pad2(cur.getMonth() + 1)}-${pad2(cur.getDate())}`);
    cur.setDate(cur.getDate() + 1);
    guard++;
  }
  return res;
}

function addDaysToIsoDate(isoStr, offsetDays) {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(String(isoStr || ''))) return '';
  const [y, m, d] = isoStr.split('-').map(Number);
  const dt = new Date(y, m - 1, d);
  dt.setDate(dt.getDate() + offsetDays);
  return `${dt.getFullYear()}-${pad2(dt.getMonth() + 1)}-${pad2(dt.getDate())}`;
}

function getCtskMaxEndDate(item) {
  if (!isCtskType(item?.request_type) || !item?.start_date) return null;
  const maxSpan = getMaxDaysForType(item.request_type);
  return addDaysToIsoDate(item.start_date, maxSpan - 1);
}

function checkRangeQuotaOnChange(item) {
  if (!item) return;
  if (isCtskType(item.request_type) && item.start_date && item.end_date) {
    if (item.end_date < item.start_date) {
      item.end_date = item.start_date;
    }
    const maxSpan = getMaxDaysForType(item.request_type);
    const maxAllowedEnd = getCtskMaxEndDate(item);
    if (maxAllowedEnd && item.end_date > maxAllowedEnd) {
      item.end_date = maxAllowedEnd;
      const typeLbl = getRequestTypeLabel(item.request_type, true);
      showPopupAlert(
        `Batas Maksimal ${typeLbl}`,
        `${typeLbl} maksimal ${maxSpan} hari kalender. Tanggal selesai otomatis disesuaikan ke ${maxAllowedEnd}.`,
        'warning'
      );
    }
  }
  recomputeItemDays(item);
  if (item.request_type !== 'CUTI_TAHUNAN') return;

  const startQ = getDateQuotaInfo(item.start_date);
  if (startQ?.is_full) {
    const fullDt = item.start_date;
    item.start_date = '';
    recomputeItemDays(item);
    showDailyQuotaFullPopup(fullDt, startQ);
    return;
  }

  const endQ = getDateQuotaInfo(item.end_date);
  if (endQ?.is_full) {
    const fullDt = item.end_date;
    item.end_date = '';
    recomputeItemDays(item);
    showDailyQuotaFullPopup(fullDt, endQ);
    return;
  }

  const dates = enumerateRangeDates(item.start_date, item.end_date);
  for (const d of dates) {
    const qInfo = getDateQuotaInfo(d);
    if (qInfo?.is_full) {
      item.start_date = '';
      item.end_date = '';
      item.total_days = 0;
      showDailyQuotaFullPopup(d, qInfo);
      return;
    }
  }
}

function validateItemExistingDatesAgainstQuota(item) {
  if (!item || item.request_type !== 'CUTI_TAHUNAN') return;
  if (item.date_mode === 'specific') {
    let firstFullDate = '';
    let firstFullInfo = null;
    item.date_slots = item.date_slots.map((val) => {
      const d = String(val || '').trim();
      const qInfo = getDateQuotaInfo(d);
      if (qInfo?.is_full) {
        if (!firstFullDate) {
          firstFullDate = d;
          firstFullInfo = qInfo;
        }
        return '';
      }
      return val;
    });
    recomputeItemDays(item);
    if (firstFullDate) {
      showDailyQuotaFullPopup(firstFullDate, firstFullInfo);
    }
    return;
  }
  checkRangeQuotaOnChange(item);
}

const hasFullDailyQuotaInForm = computed(() => {
  return reqForm.value.items.some((it) => {
    if (it.request_type !== 'CUTI_TAHUNAN') return false;
    const dates = it.date_mode === 'specific'
      ? getUniqueSlotDates(it)
      : enumerateRangeDates(it.start_date, it.end_date);
    return dates.some(d => getDateQuotaInfo(d)?.is_full);
  });
});

function clearOrRemoveDateSlot(item, idx) {
  item.date_slots[idx] = '';
  recomputeItemDays(item);
  validateItemExistingDatesAgainstQuota(item);
}

function resetItemDateSlots(item) {
  item.date_slots = ['', ''];
  recomputeItemDays(item);
  validateItemExistingDatesAgainstQuota(item);
}

function isTypeUsedElsewhere(type, currentItem) {
  return reqForm.value.items.some(other => other.id !== currentItem.id && other.request_type === type);
}

function isTypeOptionDisabled(type, currentItem) {
  const opt = REQUEST_TYPE_OPTIONS.find(o => o.value === type);
  if (!opt) return true;
  if (type === 'REQ_OFF' && !isReqNakerEligibleForReqOff.value) {
    return true;
  }
  if (type === 'CUTI_TAHUNAN' && !isReqNakerEligibleForCutiTahunan.value) {
    return true;
  }
  if (opt.requiresTenure && !isReqNakerEligibleForCuti.value) {
    return true;
  }
  return isTypeUsedElsewhere(type, currentItem);
}

function getEligibleRequestTypes() {
  return REQUEST_TYPE_OPTIONS
    .filter((opt) => {
      if (opt.value === 'REQ_OFF') return isReqNakerEligibleForReqOff.value;
      if (opt.value === 'CUTI_TAHUNAN') return isReqNakerEligibleForCutiTahunan.value;
      return isReqNakerEligibleForCuti.value;
    })
    .map(opt => opt.value);
}

const canAddMoreRequestTypes = computed(() => {
  const used = new Set(reqForm.value.items.map(it => it.request_type));
  return getEligibleRequestTypes().some(t => !used.has(t));
});

function onItemTypeChange(item) {
  const useRange = isCtskType(item.request_type);
  item.date_mode = useRange ? 'range' : 'specific';

  if (!useRange) {
    if (!requiresEvidenceForType(item.request_type)) {
      clearItemEvidence(item);
    }
    const pStart = submissionPeriod.value.start_date;
    const pEnd = submissionPeriod.value.end_date;
    item.date_slots = [0, 1].map((idx) => {
      const val = item.date_slots?.[idx] || '';
      return val && val >= pStart && val <= pEnd ? val : '';
    });
  } else {
    const pStart = submissionPeriod.value.start_date;
    if (!item.start_date) item.start_date = pStart;
    if (!item.end_date || item.end_date < item.start_date) {
      item.end_date = item.start_date;
    }
    const maxAllowedEnd = getCtskMaxEndDate(item);
    if (maxAllowedEnd && item.end_date > maxAllowedEnd) {
      item.end_date = maxAllowedEnd;
    }
  }
  recomputeItemDays(item);
  validateItemExistingDatesAgainstQuota(item);
}

function addRequestTypeItem() {
  const usedTypes = new Set(reqForm.value.items.map(it => it.request_type));
  const nextType = getEligibleRequestTypes().find(t => !usedTypes.has(t));
  if (!nextType) {
    return;
  }
  reqForm.value.items.push(createRequestItem(nextType));
}

function removeRequestTypeItem(idx) {
  if (reqForm.value.items.length <= 1) return;
  clearItemEvidence(reqForm.value.items[idx]);
  reqForm.value.items.splice(idx, 1);
}

const submissionNakerOptions = computed(() => {
  return nakersForSubmission.value.length > 0 ? nakersForSubmission.value : allNakersForSelect.value;
});

const selectedNakerStats = computed(() => {
  if (!reqForm.value.nama) return null;
  const norm = reqForm.value.nama.trim().toLowerCase();
  return submissionNakerOptions.value.find(n => (n.nama || '').trim().toLowerCase() === norm) || null;
});

const activeReqNakerStats = computed(() => {
  return selectedNakerStats.value || (!isDcOrAdmin.value ? (mySubmissionKuota.value || myKuota.value) : null);
});

const isReqNakerEligibleForCuti = computed(() => {
  const s = activeReqNakerStats.value;
  return !s || s.eligible_cuti !== false;
});

const activeKehadiranPct = computed(() => {
  const v = activeReqNakerStats.value?.kehadiran_pct;
  return v !== undefined && v !== null ? Number(v) : 100;
});

const activeKetepatanPct = computed(() => {
  const v = activeReqNakerStats.value?.ketepatan_hadir_pct;
  return v !== undefined && v !== null ? Number(v) : 100;
});

function formatNakerLabulLabel(stats) {
  if (stats?.labul_period_label) {
    return `Labul ${stats.labul_period_label}`;
  }
  if (referenceLabulInfo.value?.label) {
    return stats?.labul_has_entry === false
      ? `Default (belum di Labul ${referenceLabulInfo.value.label})`
      : `Labul ${referenceLabulInfo.value.label}`;
  }
  return 'Default 100% (belum ada Labul)';
}

const activeLabulPeriodLabel = computed(() => formatNakerLabulLabel(activeReqNakerStats.value));

const isReqNakerAttendanceFull = computed(() => {
  return activeKehadiranPct.value >= 100 && activeKetepatanPct.value >= 100;
});

const isReqNakerEligibleForCutiTahunan = computed(() => {
  return isReqNakerEligibleForCuti.value;
});

const isReqNakerEligibleForReqOff = computed(() => {
  return (isReqNakerEligibleForCuti.value || Boolean(cutiRules.value.allow_req_off_below_tenure))
    && isReqNakerAttendanceFull.value;
});

const selectedCtdNakerStats = computed(() => {
  if (!isDcOrAdmin.value) {
    return myKuota.value || activeReqNakerStats.value || null;
  }
  if (!ctdForm.value.nama) return null;
  const norm = ctdForm.value.nama.trim().toLowerCase();
  const found = allNakersForSelect.value.find(n => (n.nama || '').trim().toLowerCase() === norm);
  if (found) return found;
  if (myKuota.value && (myKuota.value.nama || '').trim().toLowerCase() === norm) {
    return myKuota.value;
  }
  return null;
});

const selectedCtdLabulPeriodLabel = computed(() => formatNakerLabulLabel(selectedCtdNakerStats.value));

const currentMonthStartDate = computed(() => {
  return submissionPeriod.value.current_month_start
    || formatYmdLocal(new Date(nowDate.getFullYear(), nowDate.getMonth(), 1));
});
const currentMonthEndDate = computed(() => {
  return submissionPeriod.value.current_month_end
    || formatYmdLocal(new Date(nowDate.getFullYear(), nowDate.getMonth() + 1, 0));
});

// ─── TAB 4: JADWAL & MATRIKS REQUEST (TABEL & KALENDER HARIAN) ────
const currentMonthKey = monthKeys[nowDate.getMonth()];

const matrixLoading = ref(false);
const matrixData = ref({
  month: submissionPeriod.value.month,
  year: submissionPeriod.value.year,
  month_name: '',
  days_in_month: 31,
  status_filter: 'PENDING',
  dates: [],
  nakers: [],
  daily_summary: {},
  summary: {
    total_naker_requesting: 0,
    total_pending: 0,
    total_approved: 0,
    total_rejected: 0,
    total_days_l: 0,
    total_days_cuti: 0,
    total_days_off: 0,
  },
  layanans: [],
});

const matrixMonth = ref(submissionPeriod.value.month);
const matrixYear = ref(submissionPeriod.value.year);
const isMatrixCurrentMonth = computed(() => Number(matrixMonth.value) === currentMonthDefault && Number(matrixYear.value) === currentYearDefault);
const isMatrixNextMonth = computed(() => Number(matrixMonth.value) === Number(submissionPeriod.value.month) && Number(matrixYear.value) === Number(submissionPeriod.value.year));
const specificDatesPlaceholder = computed(() => {
  const ym = submissionPeriod.value.start_date.slice(0, 7);
  return `Contoh: ${ym}-04, ${ym}-05, ${ym}-11`;
});
// 'PENDING' = Pengajuan Naker | 'FORECAST' = Forecast DC (ACC DC) | 'ACTUAL' = Jadwal Actual (ACC Perusahaan) | '' = Semua Status
const matrixStatus = ref('PENDING');
// 'excel' = Kalender Matriks Harian | 'table' = Daftar Baris Permohonan
const matrixViewMode = ref('excel');
const matrixLayanan = ref('');
const matrixSearch = ref('');
const matrixOnlyRequested = ref(true);
const showExcelMetadataCols = ref(false);

// ─── MODAL EDIT & CUSTOM JADWAL PER KOLOM / SEL (EASY-USE) ────────
const showCellEditorModal = ref(false);
const showAdvancedCellCustom = ref(false);
const cellEditorForm = ref({
  naker_nama: '',
  naker_layanan: '',
  naker_sisa_cuti: 12,
  dayNum: 1,
  date: '',
  end_date: '',
  action: 'SET', // 'SET' | 'CLEAR'
  request_type: 'REQ_OFF', // 'REQ_OFF' | 'CUTI_TAHUNAN' | 'CTD'
  schedule_status: 'FORECAST', // 'PENDING' | 'FORECAST' | 'ACTUAL'
  notes: '',
  has_existing: false,
  existing_req_id: null,
  existing_status: '',
  existing_company_approved: false,
  existing_type: '',
});
const savingCell = ref(false);

// ─── TAB 5: VALIDASI & APPROVAL DESK CONTROL (DC) ─────────────────
const requestsList = ref([]);
const filterReqStatus = ref('PENDING');
const filterReqLayanan = ref('');
const filterReqType = ref('');
const filterReqSearch = ref('');
const reqViewMode = ref('list'); // Default ke 'list' (Tabel) sesuai permintaan user
const reqPage = ref(1);
const reqPerPage = ref(15);
const reqTotalPages = ref(1);
const reqTotalRecords = ref(0);
const reqStatusCounts = ref({
  pending: 0,
  approved_sesuai: 0,
  approved_switch: 0,
  approved_total: 0,
  rejected: 0,
  cancelled: 0,
  all: 0,
});
const loadingRequests = ref(false);
const submittingApproval = ref(false);

// Modal Switch Tanggal oleh DC
const showSwitchModal = ref(false);
const switchTarget = ref(null);
const switchDatesText = ref('');
const switchNotes = ref('');

// ─── TAB 6: FORM PENGAJUAN CTD (AGENT) & VALIDASI CTD (DC) ──────
const ctdForm = ref({
  nama: auth.user?.name || '',
  layanan: auth.user?.jabatan || '',
  tanggal: getLocalTodayIso(),
  alasan: '',
  evidence_file: null,
  evidence_preview_url: '',
  evidence_name: '',
  evidence_size: 0,
  evidence_kind: '',
});

// ─── SUB-MENU REKAP BULANAN: MONITORING PENGAJUAN & EVIDENCE ─────
const rekapSubMenu = ref(String(route.query.sub || '') === 'monitoring' ? 'monitoring' : 'bulanan');
const rekapMonitoringList = ref([]);
const loadingRekapMonitoring = ref(false);
const rekapMonTahun = ref(currentYearDefault);
const rekapMonBulan = ref('');
const rekapMonStatus = ref('');
const rekapMonType = ref('');
const rekapMonEvidence = ref('');
const rekapMonLayanan = ref('');
const rekapMonSearch = ref('');
const rekapMonPage = ref(1);
const rekapMonPerPage = ref(15);
const rekapMonTotalPages = ref(1);
const rekapMonTotalRecords = ref(0);
const rekapMonCounts = ref({
  pending: 0,
  approved_sesuai: 0,
  approved_switch: 0,
  approved_total: 0,
  rejected: 0,
  cancelled: 0,
  with_evidence: 0,
  without_evidence: 0,
  all: 0,
});

// Modal Preview Evidence (Gambar Tajam / PDF Viewer / Local Preview)
const showEvidenceModal = ref(false);
const evidenceModalData = ref(null);
const evidenceZoomFull = ref(false);

// Modal Detail Pengajuan Lengkap (Alasan, Catatan DC, Evidence tanpa terpotong)
const showRequestDetailModal = ref(false);
const requestDetailData = ref(null);

function openRequestDetail(reqItem, fallbackNaker = null) {
  if (!reqItem) return;
  requestDetailData.value = {
    ...reqItem,
    nama: reqItem.nama || fallbackNaker?.nama || '-',
    layanan: reqItem.layanan || fallbackNaker?.layanan || '-',
  };
  showRequestDetailModal.value = true;
}

function clearCtdEvidence() {
  if (ctdForm.value.evidence_preview_url && String(ctdForm.value.evidence_preview_url).startsWith('blob:')) {
    URL.revokeObjectURL(ctdForm.value.evidence_preview_url);
  }
  ctdForm.value.evidence_file = null;
  ctdForm.value.evidence_preview_url = '';
  ctdForm.value.evidence_name = '';
  ctdForm.value.evidence_size = 0;
  ctdForm.value.evidence_kind = '';
}

function onCtdEvidenceSelected(event) {
  const inputEl = event?.target;
  const file = inputEl?.files?.[0];
  if (inputEl) inputEl.value = '';
  const parsed = parseSelectedEvidenceFile(file);
  if (!parsed) return;
  clearCtdEvidence();
  ctdForm.value.evidence_file = parsed.file;
  ctdForm.value.evidence_name = parsed.name;
  ctdForm.value.evidence_size = parsed.size;
  ctdForm.value.evidence_kind = parsed.kind;
  ctdForm.value.evidence_preview_url = parsed.previewUrl;
}

function openEvidencePreview(reqItem) {
  if (!reqItem || !reqItem.has_evidence) return;
  evidenceZoomFull.value = false;
  evidenceModalData.value = reqItem;
  showEvidenceModal.value = true;
}

function openLocalImagePreview(name, url, sizeBytes) {
  if (!url) return;
  evidenceZoomFull.value = false;
  evidenceModalData.value = {
    id: null,
    local_url: url,
    nama: reqForm.value.nama || ctdForm.value.nama || 'Preview Lokal',
    request_type: '',
    evidence_original_name: name || 'evidence-preview',
    evidence_kind: 'image',
    evidence_size: sizeBytes || 0,
    evidence_original_size: sizeBytes || 0,
    evidence_savings_pct: 0,
    evidence_compression_engine: 'pending_tinyimg',
  };
  showEvidenceModal.value = true;
}
const ctdFormYear = computed(() => {
  const t = (ctdForm.value.tanggal || '').trim();
  return /^\d{4}/.test(t) ? t.slice(0, 4) : String(currentYearDefault);
});
const submittingCtd = ref(false);
const loadingCtdList = ref(false);
const ctdHistoryList = ref([]);
const loadingMyCtdList = ref(false);
const myCtdHistoryList = ref([]);
const ctdStatusFilter = ref('PENDING');
const ctdLayananFilter = ref('');
const ctdSearchFilter = ref('');
const ctdStatusCounts = ref({
  pending: 0,
  approved_sesuai: 0,
  approved_switch: 0,
  approved_total: 0,
  rejected: 0,
  cancelled: 0,
  all: 0,
});
const ctdPendingCount = computed(() => Number(ctdStatusCounts.value.pending || 0));
const ctdQuotaByNormName = computed(() => {
  const map = {};
  (allNakersForSelect.value || []).forEach((n) => {
    const k = (n.nama || '').trim().toLowerCase();
    if (k) map[k] = n;
  });
  return map;
});
const finalScheduleRefreshKey = ref(0);

// ─── MONTH OPTIONS ────────────────────────────────────────────────
const monthOptions = [
  { value: 1, label: 'Januari' },
  { value: 2, label: 'Februari' },
  { value: 3, label: 'Maret' },
  { value: 4, label: 'April' },
  { value: 5, label: 'Mei' },
  { value: 6, label: 'Juni' },
  { value: 7, label: 'Juli' },
  { value: 8, label: 'Agustus' },
  { value: 9, label: 'September' },
  { value: 10, label: 'Oktober' },
  { value: 11, label: 'November' },
  { value: 12, label: 'Desember' },
];

// ─── METHODS: FETCH DATA ──────────────────────────────────────────

async function fetchRekap() {
  loading.value = true;
  errorMsg.value = '';
  try {
    const params = {
      tahun: rekapTahun.value,
      page: currentPage.value,
      per_page: perPage.value,
    };
    if (filterNama.value) params.search = filterNama.value;
    if (filterLayanan.value) params.layanan = filterLayanan.value;
    if (filterStatus.value) params.status = filterStatus.value;
    if (filterEligibility.value) params.eligibility = filterEligibility.value;

    const { data } = await api.get('/cuti/rekap', { params });
    if (data.submission_period) {
      submissionPeriod.value = data.submission_period;
      if (!isDcOrAdmin.value) {
        const curStart = data.submission_period.current_month_start || currentMonthStartDate.value;
        const curEnd = data.submission_period.current_month_end || currentMonthEndDate.value;
        if (!ctdForm.value.tanggal || ctdForm.value.tanggal < curStart || ctdForm.value.tanggal > curEnd) {
          ctdForm.value.tanggal = data.submission_period.today_wib || curStart;
        }
      }
      reqForm.value.items.forEach((item) => {
        if (!isCtskType(item.request_type)) {
          item.date_slots = item.date_slots.map(d => (
            d && d >= data.submission_period.start_date && d <= data.submission_period.end_date ? d : ''
          ));
          if (!item.start_date || item.start_date < data.submission_period.start_date || item.start_date > data.submission_period.end_date) {
            item.start_date = data.submission_period.start_date;
          }
          if (!item.end_date || item.end_date < data.submission_period.start_date || item.end_date > data.submission_period.end_date || item.end_date < item.start_date) {
            item.end_date = item.start_date;
          }
          recomputeItemDays(item);
        }
      });
    }

    summary.value      = data.summary;
    nakerList.value    = data.data;
    resignedNakersList.value = Array.isArray(data.resigned_nakers) ? data.resigned_nakers : [];
    myKuota.value      = data.my_kuota || null;
    latestLabulInfo.value = data.latest_labul || null;
    referenceLabulInfo.value = data.reference_labul || data.latest_labul || null;
    if (!isDcOrAdmin.value) {
      if (Number(rekapTahun.value) === Number(submissionPeriod.value.year)) {
        mySubmissionKuota.value = myKuota.value;
      } else {
        api.get('/cuti/rekap', { params: { tahun: submissionPeriod.value.year, per_page: 1 } })
          .then((res) => {
            mySubmissionKuota.value = res.data?.my_kuota || null;
            if (res.data?.reference_labul || res.data?.latest_labul) {
              referenceLabulInfo.value = res.data.reference_labul || res.data.latest_labul;
            }
          })
          .catch(() => {});
      }
    }
    if (data.rules) {
      cutiRules.value = { ...cutiRules.value, ...data.rules };
    }
    layanansList.value = data.layanans || [];
    if (Array.isArray(data.team_leaders)) {
      teamLeadersList.value = data.team_leaders;
    }
    currentPage.value  = data.current_page;
    totalPages.value   = data.last_page;
    totalRecords.value = data.total;

    if (myKuota.value) {
      if (!isDcOrAdmin.value) {
        reqForm.value.nama = myKuota.value.nama;
        reqForm.value.layanan = myKuota.value.layanan || reqForm.value.layanan;
        ctdForm.value.nama = myKuota.value.nama;
        ctdForm.value.layanan = myKuota.value.layanan || ctdForm.value.layanan;
      } else if (!ctdForm.value.nama || ctdForm.value.nama.trim().toLowerCase() === (myKuota.value.nama || '').trim().toLowerCase()) {
        ctdForm.value.nama = myKuota.value.nama;
        ctdForm.value.layanan = myKuota.value.layanan || ctdForm.value.layanan;
      }
    }
    fetchDailyQuota();

    // Simpan semua naker untuk dropdown form pengelola & explorer history (DC/SPV/Admin)
    if (isDcOrAdmin.value && allNakersForSelect.value.length === 0) {
      fetchAllNakersList();
    }
    if (isDcOrAdmin.value && activeTab.value === 'history_mutasi') {
      fetchMonitoringChanges();
    }
  } catch (err) {
    console.error('Failed to fetch rekap cuti:', err);
    errorMsg.value = err.response?.data?.message || 'Gagal memuat data rekap cuti.';
  } finally {
    loading.value = false;
  }
}

async function fetchAllNakersList(force = false) {
  if (inFlightAllNakersPromise && !force) {
    return inFlightAllNakersPromise;
  }
  loadingAllNakers.value = true;
  inFlightAllNakersPromise = (async () => {
    try {
      const subYear = Number(submissionPeriod.value.year);
      const reqs = [
        api.get('/cuti/rekap', { params: { tahun: currentYearDefault, per_page: 1000 } }),
      ];
      if (subYear !== currentYearDefault) {
        reqs.push(api.get('/cuti/rekap', { params: { tahun: subYear, per_page: 1000 } }));
      }
      const responses = await Promise.all(reqs);
      allNakersForSelect.value = responses[0]?.data?.data || [];
      nakersForSubmission.value = subYear !== currentYearDefault
        ? (responses[1]?.data?.data || [])
        : allNakersForSelect.value;

      // Samakan reqForm.nama & ctdForm.nama secara case-insensitive agar akun DC/naker langsung terpilih
      if (submissionNakerOptions.value.length && reqForm.value.nama) {
        const targetNorm = reqForm.value.nama.trim().toLowerCase();
        const matched = submissionNakerOptions.value.find(n => (n.nama || '').trim().toLowerCase() === targetNorm);
        if (matched) {
          reqForm.value.nama = matched.nama;
          reqForm.value.layanan = matched.layanan || reqForm.value.layanan;
        }
      }
      if (allNakersForSelect.value.length && ctdForm.value.nama) {
        const ctdNorm = ctdForm.value.nama.trim().toLowerCase();
        const matchedCtd = allNakersForSelect.value.find(n => (n.nama || '').trim().toLowerCase() === ctdNorm);
        if (matchedCtd) {
          ctdForm.value.nama = matchedCtd.nama;
          ctdForm.value.layanan = matchedCtd.layanan || ctdForm.value.layanan;
        }
      }
    } catch (err) {
      console.error('Failed to load all nakers list:', err);
    } finally {
      loadingAllNakers.value = false;
      inFlightAllNakersPromise = null;
    }
  })();
  return inFlightAllNakersPromise;
}

async function fetchMyRequests() {
  loadingMyRequests.value = true;
  try {
    const { data } = await api.get('/cuti/requests', { params: { mine: 1, per_page: 30 } });
    myRequestsList.value = data?.data || [];
  } catch (err) {
    console.error('Failed to fetch my requests:', err);
  } finally {
    loadingMyRequests.value = false;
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
    matrixData.value = data;
    if (Array.isArray(data.team_leaders) && data.team_leaders.length > 0) {
      teamLeadersList.value = data.team_leaders;
    }
  } catch (err) {
    console.error('Failed to fetch schedule matrix:', err);
    errorMsg.value = err.response?.data?.message || 'Gagal memuat jadwal & matriks cuti/OFF.';
  } finally {
    matrixLoading.value = false;
  }
}

let matrixSearchTimer = null;
function onMatrixSearchInput() {
  clearTimeout(matrixSearchTimer);
  matrixSearchTimer = setTimeout(() => {
    fetchScheduleMatrix();
  }, 200);
}

function clearMatrixSearch() {
  matrixSearch.value = '';
  clearTimeout(matrixSearchTimer);
  fetchScheduleMatrix();
}

function onLayananChange() {
  // Bila user memilih layanan spesifik, tampilkan seluruh naker di tim/layanan tersebut agar tabel matriks tetap utuh
  if (matrixLayanan.value) {
    matrixOnlyRequested.value = false;
  }
  fetchScheduleMatrix();
}

async function fetchRequests() {
  if (!isDcOrAdmin.value) {
    return fetchMyRequests();
  }
  loadingRequests.value = true;
  try {
    const params = {
      page: reqPage.value,
      per_page: reqPerPage.value,
    };
    if (filterReqStatus.value) params.status = filterReqStatus.value;
    if (filterReqLayanan.value) params.layanan = filterReqLayanan.value;
    if (filterReqType.value) {
      params.request_type = filterReqType.value;
    } else {
      params.exclude_ctd = 1;
    }
    if (filterReqSearch.value) params.search = filterReqSearch.value;

    const { data } = await api.get('/cuti/requests', { params });
    if (data && data.data) {
      requestsList.value = data.data;
      reqPage.value = data.current_page || 1;
      reqTotalPages.value = data.last_page || 1;
      reqTotalRecords.value = data.total || 0;
      if (data.counts) {
        reqStatusCounts.value = data.counts;
      }
      if (data.ctd_pending_count !== undefined && data.ctd_pending_count !== null) {
        ctdStatusCounts.value = {
          ...ctdStatusCounts.value,
          pending: Number(data.ctd_pending_count),
        };
      }
    } else {
      const list = Array.isArray(data) ? data : [];
      requestsList.value = list;
      reqTotalRecords.value = list.length;
    }
  } catch (err) {
    console.error('Failed to fetch requests:', err);
  } finally {
    loadingRequests.value = false;
  }
}

async function fetchMyCtdHistory() {
  loadingMyCtdList.value = true;
  try {
    const { data } = await api.get('/cuti/requests', {
      params: { request_type: 'CTD', mine: 1, per_page: 30 },
    });
    myCtdHistoryList.value = Array.isArray(data?.data) ? data.data : [];
  } catch (err) {
    console.error('Failed to fetch personal CTD history:', err);
  } finally {
    loadingMyCtdList.value = false;
  }
}

async function fetchCtdHistory() {
  loadingCtdList.value = true;
  try {
    const params = isDcOrAdmin.value
      ? {
          request_type: 'CTD',
          per_page: 50,
          ...(ctdStatusFilter.value ? { status: ctdStatusFilter.value } : {}),
          ...(ctdLayananFilter.value ? { layanan: ctdLayananFilter.value } : {}),
          ...(ctdSearchFilter.value ? { search: ctdSearchFilter.value } : {}),
        }
      : {
          request_type: 'CTD',
          mine: 1,
          per_page: 30,
        };
    const { data } = await api.get('/cuti/requests', { params });
    ctdHistoryList.value = Array.isArray(data?.data) ? data.data : [];
    if (!isDcOrAdmin.value) {
      myCtdHistoryList.value = ctdHistoryList.value;
    }
    if (data?.counts) {
      ctdStatusCounts.value = data.counts;
    } else if (data?.ctd_pending_count !== undefined) {
      ctdStatusCounts.value = {
        ...ctdStatusCounts.value,
        pending: Number(data.ctd_pending_count),
      };
    }
  } catch (err) {
    console.error('Failed to fetch CTD history:', err);
  } finally {
    loadingCtdList.value = false;
  }
}

async function fetchRekapMonitoringRequests() {
  if (!isDcOrAdmin.value) return;
  loadingRekapMonitoring.value = true;
  try {
    const params = {
      page: rekapMonPage.value,
      per_page: rekapMonPerPage.value,
    };
    if (rekapMonTahun.value) params.tahun = rekapMonTahun.value;
    if (rekapMonBulan.value) params.bulan = rekapMonBulan.value;
    if (rekapMonStatus.value) params.status = rekapMonStatus.value;
    if (rekapMonType.value) params.request_type = rekapMonType.value;
    if (rekapMonEvidence.value) params.has_evidence = rekapMonEvidence.value;
    if (rekapMonLayanan.value) params.layanan = rekapMonLayanan.value;
    if (rekapMonSearch.value) params.search = rekapMonSearch.value;

    const { data } = await api.get('/cuti/requests', { params });
    rekapMonitoringList.value = Array.isArray(data?.data) ? data.data : [];
    rekapMonPage.value = data?.current_page || 1;
    rekapMonTotalPages.value = data?.last_page || 1;
    rekapMonTotalRecords.value = data?.total || rekapMonitoringList.value.length;
    if (data?.counts) {
      rekapMonCounts.value = data.counts;
    }
  } catch (err) {
    console.error('Failed to fetch monitoring pengajuan & evidence:', err);
  } finally {
    loadingRekapMonitoring.value = false;
  }
}

function setRekapSubMenu(sub) {
  rekapSubMenu.value = sub === 'monitoring' ? 'monitoring' : 'bulanan';
  if (route.path === '/digi-dc') {
    const nextQuery = { ...route.query, tab: 'rekap_bulan' };
    if (rekapSubMenu.value === 'monitoring') {
      nextQuery.sub = 'monitoring';
    } else {
      delete nextQuery.sub;
    }
    router.replace({ path: '/digi-dc', query: nextQuery });
  }
  if (rekapSubMenu.value === 'monitoring') {
    fetchRekapMonitoringRequests();
  } else {
    fetchRekap();
  }
}

function refreshAfterMutation() {
  fetchRekap();
  fetchMyRequests();
  fetchDailyQuota();
  fetchCtdHistory();
  fetchMyCtdHistory();
  if (isDcOrAdmin.value) {
    fetchScheduleMatrix();
    fetchRequests();
    fetchRekapMonitoringRequests();
    fetchAllNakersList();
    finalScheduleRefreshKey.value++;
  }
}

function selectMainMenu(group) {
  if (!isDcOrAdmin.value) {
    handleTabChange(activeTab.value === 'input_ctd' ? 'input_ctd' : 'input_request');
    return;
  }
  if (group === 'monitoring') {
    if (!MONITORING_TABS.includes(activeTab.value)) {
      handleTabChange('sisa_cuti');
    }
  } else if (group === 'history') {
    if (!HISTORY_TABS.includes(activeTab.value)) {
      handleTabChange('history_mutasi');
    }
  } else if (!APPROVAL_TABS.includes(activeTab.value)) {
    handleTabChange('approval_dc');
  }
}

function onFinalScheduleUploaded() {
  fetchScheduleMatrix();
  fetchRequests();
}

function handleTabChange(tab, syncRoute = true) {
  const targetTab = !isDcOrAdmin.value
    ? (NAKER_TABS.includes(tab) ? tab : 'input_request')
    : tab;
  activeTab.value = targetTab;
  if (syncRoute && route.path === '/digi-dc' && String(route.query.tab || '') !== targetTab) {
    router.replace({ path: '/digi-dc', query: { ...route.query, tab: targetTab } });
  }
  errorMsg.value = '';
  successMsg.value = '';
  if (targetTab === 'sisa_cuti' || targetTab === 'rekap_bulan') {
    fetchRekap();
    if (targetTab === 'rekap_bulan' && isDcOrAdmin.value) {
      fetchRekapMonitoringRequests();
    }
  } else if (targetTab === 'jadwal_matriks') {
    fetchScheduleMatrix();
  } else if (targetTab === 'input_request') {
    fetchMyRequests();
    fetchRekap();
    fetchDailyQuota();
    if (isDcOrAdmin.value) {
      fetchAllNakersList();
    }
  } else if (targetTab === 'approval_dc') {
    fetchRequests();
  } else if (targetTab === 'pengajuan_ctd') {
    fetchMyCtdHistory();
    fetchRekap();
    if (isDcOrAdmin.value) {
      fetchAllNakersList();
    }
  } else if (targetTab === 'input_ctd') {
    fetchCtdHistory();
    fetchMyCtdHistory();
    if (isDcOrAdmin.value) {
      fetchAllNakersList();
    }
  } else if (targetTab === 'history_mutasi') {
    fetchMonitoringChanges();
    if (allNakersForSelect.value.length === 0) {
      fetchAllNakersList();
    }
  } else if (targetTab === 'history_resign') {
    fetchRekap();
    fetchMonitoringChanges();
    if (allNakersForSelect.value.length === 0) {
      fetchAllNakersList();
    }
  } else if (targetTab === 'history_jadwal') {
    initHistoryJadwalTab();
  }
}

function onCutiSettingsUpdated() {
  fetchRekap();
  fetchDailyQuota();
  if (isDcOrAdmin.value) {
    fetchAllNakersList();
    fetchRequests();
    fetchCtdHistory();
  }
  fetchScheduleMatrix();
  fetchMyRequests();
}

watch(
  [isReqNakerEligibleForCuti, isReqNakerEligibleForCutiTahunan, isReqNakerEligibleForReqOff, () => cutiRules.value.allow_req_off_below_tenure],
  ([eligibleCuti, eligibleCutiTahunan, eligibleReqOff, allowReqOff]) => {
    if ((!eligibleCutiTahunan || (!eligibleCuti && allowReqOff)) && eligibleReqOff) {
      reqForm.value.items.forEach((item) => {
        const mustSwitch = (!eligibleCuti && isQuotaCutiType(item.request_type))
          || (!eligibleCutiTahunan && item.request_type === 'CUTI_TAHUNAN');
        if (mustSwitch && !reqForm.value.items.some(o => o.id !== item.id && o.request_type === 'REQ_OFF')) {
          item.request_type = 'REQ_OFF';
          onItemTypeChange(item);
        }
      });
    } else if (!eligibleReqOff && eligibleCutiTahunan) {
      reqForm.value.items.forEach((item) => {
        if (item.request_type === 'REQ_OFF' && !reqForm.value.items.some(o => o.id !== item.id && o.request_type === 'CUTI_TAHUNAN')) {
          item.request_type = 'CUTI_TAHUNAN';
          onItemTypeChange(item);
        }
      });
    }
  },
  { immediate: true }
);

// ─── METHODS: FORM PENGAJUAN CUTI & REQ OFF ───────────────────────

async function onNakerSelectForReq() {
  const selected = submissionNakerOptions.value.find(n => n.nama === reqForm.value.nama);
  reqForm.value.layanan = selected ? (selected.layanan || '') : '';
  await fetchDailyQuota();
  reqForm.value.items.forEach(it => validateItemExistingDatesAgainstQuota(it));
}

function onNakerSelectForCtd() {
  const selected = allNakersForSelect.value.find(n => n.nama === ctdForm.value.nama);
  ctdForm.value.layanan = selected ? (selected.layanan || '') : '';
}

const togglingSubmissionWindow = ref(false);

async function quickSetWindowMode(mode) {
  if (!isDcOrAdmin.value || togglingSubmissionWindow.value) return;
  togglingSubmissionWindow.value = true;
  errorMsg.value = '';
  successMsg.value = '';
  try {
    const { data } = await api.post('/cuti/settings', { submission_window_mode: mode });
    if (data?.submission_period) {
      submissionPeriod.value = data.submission_period;
    }
    if (data?.rules) {
      cutiRules.value = { ...cutiRules.value, ...data.rules };
    }
    successMsg.value = data?.submission_period?.status_text || 'Status buka-tutup pengajuan berhasil diperbarui.';
  } catch (err) {
    errorMsg.value = err.response?.data?.message || 'Gagal mengubah status buka-tutup pengajuan.';
  } finally {
    togglingSubmissionWindow.value = false;
  }
}

async function submitCutiRequest() {
  if (submissionPeriod.value?.window_is_open === false) {
    errorMsg.value = submissionPeriod.value.window_status_text ||
      `Pengajuan sedang ditutup. Hanya dapat diisi tanggal ${submissionPeriod.value.window_start_day || 5} s/d ${submissionPeriod.value.window_end_day || 10} WIB.`;
    return;
  }
  if (!isDcOrAdmin.value && !reqForm.value.nama) {
    reqForm.value.nama = auth.user?.name || '';
    reqForm.value.layanan = myKuota.value?.layanan || reqForm.value.layanan || '';
  }
  if (!reqForm.value.nama) {
    showPopupAlert('Data Belum Lengkap', 'Harap pilih nama tenaga kerja (naker) terlebih dahulu.', 'warning');
    return;
  }
  if (!reqForm.value.alasan) {
    showPopupAlert('Data Belum Lengkap', 'Harap isi alasan permohonan terlebih dahulu.', 'warning');
    return;
  }

  const preparedItems = [];
  const seenDatesAcrossItems = new Set();
  const seenTypesAcrossItems = new Set();
  let firstSubmittedDate = '';

  for (let i = 0; i < reqForm.value.items.length; i++) {
    const item = reqForm.value.items[i];
    const allowFlexibleCtsk = isCtskType(item.request_type);
    const maxAllowedDays = getMaxDaysForType(item.request_type);
    const labelNo = `Permohonan #${i + 1} (${getRequestTypeLabel(item.request_type, true)})`;

    if (seenTypesAcrossItems.has(item.request_type)) {
      errorMsg.value = `Jenis permohonan ${getRequestTypeLabel(item.request_type, true)} tidak boleh dipilih lebih dari 1 kali. Gunakan jenis permohonan lain pada ${labelNo}.`;
      return;
    }
    seenTypesAcrossItems.add(item.request_type);

    let datesArr = [];
    let pStart = item.start_date;
    let pEnd = item.end_date;
    let pTotalDays = item.total_days;

    if (!allowFlexibleCtsk) {
      datesArr = [...getUniqueSlotDates(item)];
      if (datesArr.length === 0) {
        errorMsg.value = `Harap isi minimal 1 tanggal pada ${labelNo}.`;
        return;
      }
      if (datesArr.length > maxAllowedDays) {
        errorMsg.value = `${labelNo}: maksimal ${maxAllowedDays} tanggal yang dapat dipilih.`;
        return;
      }
      const outOfRange = datesArr.find(d => d < submissionPeriod.value.start_date || d > submissionPeriod.value.end_date);
      if (outOfRange) {
        errorMsg.value = `${labelNo}: tanggal ${outOfRange} di luar periode aktif (${submissionPeriod.value.label}: ${submissionPeriod.value.start_date} s/d ${submissionPeriod.value.end_date}).`;
        return;
      }
      pStart = datesArr[0];
      pEnd = datesArr[datesArr.length - 1];
      pTotalDays = datesArr.length;
    } else {
      if (!item.start_date || !item.end_date) {
        errorMsg.value = `Harap tentukan tanggal mulai dan selesai pada ${labelNo}.`;
        return;
      }
      const [sy, sm, sd] = item.start_date.split('-').map(Number);
      const [ey, em, ed] = item.end_date.split('-').map(Number);
      const cur = new Date(sy, sm - 1, sd);
      const endDt = new Date(ey, em - 1, ed);
      const spanDays = Math.round((endDt - cur) / 86400000) + 1;
      if (spanDays < 1) {
        errorMsg.value = `${labelNo}: tanggal selesai tidak boleh lebih awal dari tanggal mulai.`;
        return;
      }
      if (spanDays > maxAllowedDays) {
        errorMsg.value = `${labelNo}: maksimal ${maxAllowedDays} hari kalender.`;
        return;
      }
      while (cur <= endDt) {
        datesArr.push(`${cur.getFullYear()}-${pad2(cur.getMonth() + 1)}-${pad2(cur.getDate())}`);
        cur.setDate(cur.getDate() + 1);
      }
      pTotalDays = datesArr.length;
    }

    for (const d of datesArr) {
      if (seenDatesAcrossItems.has(d)) {
        errorMsg.value = `Tanggal ${d} terpilih di lebih dari satu jenis permohonan. Gunakan tanggal berbeda untuk tiap jenis.`;
        return;
      }
      seenDatesAcrossItems.add(d);
    }

    if (item.request_type === 'CUTI_TAHUNAN') {
      const fullDate = datesArr.find(d => getDateQuotaInfo(d)?.is_full);
      if (fullDate) {
        const qInfo = getDateQuotaInfo(fullDate);
        errorMsg.value = `Batas maksimal cuti harian untuk tanggal ${fullDate} sudah terlampaui (${qInfo.used}/${qInfo.max} orang).`;
        showDailyQuotaFullPopup(fullDate, qInfo);
        return;
      }
    }

    if (requiresEvidenceForType(item.request_type) && !item.evidence_file) {
      showPopupAlert(
        'Evidence Wajib Diunggah',
        `${labelNo}: harap unggah file evidence berupa PDF atau gambar (JPG/PNG/WEBP) terlebih dahulu.`,
        'warning'
      );
      return;
    }

    if (!firstSubmittedDate && (datesArr[0] || pStart)) {
      firstSubmittedDate = datesArr[0] || pStart;
    }

    preparedItems.push({
      request_type: item.request_type,
      start_date: pStart,
      end_date: pEnd,
      dates_requested: datesArr,
      total_days: pTotalDays,
      evidence_file: item.evidence_file || null,
    });
  }

  submittingReq.value = true;
  errorMsg.value = '';
  successMsg.value = '';

  try {
    const hasEvidenceFiles = preparedItems.some(it => Boolean(it.evidence_file));
    let requestBody;
    if (hasEvidenceFiles) {
      const fd = new FormData();
      fd.append('nama', reqForm.value.nama);
      fd.append('layanan', reqForm.value.layanan || '');
      fd.append('alasan', reqForm.value.alasan);
      preparedItems.forEach((it, idx) => {
        fd.append(`items[${idx}][request_type]`, it.request_type);
        fd.append(`items[${idx}][start_date]`, it.start_date);
        fd.append(`items[${idx}][end_date]`, it.end_date);
        fd.append(`items[${idx}][total_days]`, String(it.total_days));
        it.dates_requested.forEach((d, dIdx) => {
          fd.append(`items[${idx}][dates_requested][${dIdx}]`, d);
        });
        if (it.evidence_file) {
          fd.append(`items[${idx}][evidence]`, it.evidence_file);
        }
      });
      requestBody = fd;
    } else {
      requestBody = {
        nama: reqForm.value.nama,
        layanan: reqForm.value.layanan,
        alasan: reqForm.value.alasan,
        items: preparedItems.map(({ evidence_file, ...rest }) => rest),
      };
    }

    const { data } = await api.post('/cuti/requests', requestBody);
    successMsg.value = data.message || 'Permohonan berhasil dikirim ke antrean validasi Desk Control.';
    reqForm.value.alasan = '';
    reqForm.value.items.forEach(clearItemEvidence);
    const defaultNextType = isReqNakerEligibleForReqOff.value
      ? 'REQ_OFF'
      : (isReqNakerEligibleForCutiTahunan.value ? 'CUTI_TAHUNAN' : 'REQ_OFF');
    reqForm.value.items = [createRequestItem(defaultNextType)];

    // Arahkan filter matriks ke bulan pengajuan agar pengajuan langsung terlihat
    const refDateStr = firstSubmittedDate.trim();
    if (/^\d{4}-\d{2}-\d{2}$/.test(refDateStr)) {
      matrixYear.value = Number(refDateStr.slice(0, 4));
      matrixMonth.value = Number(refDateStr.slice(5, 7));
    }

    refreshAfterMutation();
    if (isDcOrAdmin.value) {
      // Auto pindah ke tab Jadwal & Matriks agar DC langsung melihat permohonan barunya
      activeTab.value = 'jadwal_matriks';
    }
  } catch (err) {
    const msg = err.response?.data?.message || 'Gagal mengajukan permohonan.';
    errorMsg.value = msg;
    if (msg.includes('Kuota CUTI') || err.response?.status === 422) {
      fetchDailyQuota();
      showPopupAlert(
        msg.includes('Kuota CUTI') ? 'Kuota CUTI tgl tsb Penuh' : 'Pengajuan Tidak Dapat Diproses',
        msg,
        'danger'
      );
    }
  } finally {
    submittingReq.value = false;
  }
}

// ─── CUSTOM ACTION DIALOG MODAL ───────────────────────────────────
const actionDialog = ref({
  open: false,
  mode: 'confirm',
  variant: 'primary',
  title: '',
  message: '',
  details: [],
  inputLabel: '',
  inputPlaceholder: '',
  inputRequired: false,
  initialInput: '',
  confirmText: 'Konfirmasi',
  cancelText: 'Batal',
  loading: false,
  handler: null,
});

function openActionDialog(opts) {
  actionDialog.value = {
    open: true,
    mode: opts.mode || 'confirm',
    variant: opts.variant || 'primary',
    title: opts.title || 'Konfirmasi',
    message: opts.message || '',
    details: opts.details || [],
    inputLabel: opts.inputLabel || '',
    inputPlaceholder: opts.inputPlaceholder || '',
    inputRequired: Boolean(opts.inputRequired),
    initialInput: opts.initialInput || '',
    confirmText: opts.confirmText || 'Konfirmasi',
    cancelText: opts.cancelText || 'Batal',
    loading: false,
    handler: opts.onConfirm || null,
  };
}

function showPopupAlert(title, message, variant = 'warning') {
  openActionDialog({
    mode: 'alert',
    variant,
    title,
    message,
    confirmText: 'OK',
  });
}

function showPopupErrorInDialog(err, fallbackMsg) {
  const msg = err?.response?.data?.message || fallbackMsg;
  errorMsg.value = msg;
  actionDialog.value.mode = 'alert';
  actionDialog.value.variant = 'danger';
  actionDialog.value.title = 'Gagal Memproses';
  actionDialog.value.message = msg;
  actionDialog.value.details = [];
  actionDialog.value.confirmText = 'Tutup';
  actionDialog.value.handler = null;
}

async function handleActionDialogConfirm(inputVal) {
  const fn = actionDialog.value.handler;
  if (!fn) {
    actionDialog.value.open = false;
    return;
  }
  actionDialog.value.loading = true;
  try {
    const keepOpen = await fn(inputVal);
    if (!keepOpen) {
      actionDialog.value.open = false;
    }
  } finally {
    actionDialog.value.loading = false;
  }
}

// ─── METHODS: PENGAJUAN & VALIDASI CTD (CUTI MENDADAK) ───────────

function submitCtd() {
  const targetName = isDcOrAdmin.value ? (ctdForm.value.nama || '').trim() : (ctdForm.value.nama || auth.user?.name || '').trim();
  if (!targetName) {
    showPopupAlert('Naker Belum Dipilih', 'Harap pilih nama tenaga kerja (naker) terlebih dahulu.', 'warning');
    return;
  }
  const tgl = (ctdForm.value.tanggal || '').trim();
  if (!tgl) {
    showPopupAlert('Tanggal Belum Diisi', 'Harap pilih tanggal CTD.', 'warning');
    return;
  }
  if (!isDcOrAdmin.value && (tgl < currentMonthStartDate.value || tgl > currentMonthEndDate.value)) {
    showPopupAlert(
      'Tanggal CTD Khusus Bulan Berjalan',
      `CTD hanya dapat diajukan untuk tanggal di bulan berjalan (${submissionPeriod.value.current_month_label}: ${currentMonthStartDate.value} s/d ${currentMonthEndDate.value}).`,
      'warning'
    );
    return;
  }
  if (!(ctdForm.value.alasan || '').trim()) {
    showPopupAlert('Alasan Belum Diisi', 'Harap tuliskan alasan pengajuan CTD.', 'warning');
    return;
  }

  openActionDialog({
    mode: 'confirm',
    variant: 'danger',
    title: isDcOrAdmin.value ? 'Konfirmasi Pencatatan CTD' : 'Konfirmasi Pengajuan CTD',
    message: '',
    details: [
      { label: 'Nama Naker', value: targetName },
      { label: 'Tanggal CTD', value: tgl },
      { label: 'Status', value: isDcOrAdmin.value ? 'ACC' : 'Menunggu Validasi DC', highlight: 'blue' },
      { label: 'Kuota Cuti', value: '-1 Hari', highlight: 'red' },
    ],
    confirmText: isDcOrAdmin.value ? 'Catat CTD' : 'Ajukan CTD ke DC',
    cancelText: 'Batal',
    onConfirm: async () => {
      submittingCtd.value = true;
      errorMsg.value = '';
      successMsg.value = '';
      try {
        let body;
        if (ctdForm.value.evidence_file) {
          const fd = new FormData();
          fd.append('nama', targetName);
          fd.append('layanan', ctdForm.value.layanan || '');
          fd.append('tanggal', tgl);
          fd.append('alasan', ctdForm.value.alasan.trim());
          fd.append('evidence', ctdForm.value.evidence_file);
          body = fd;
        } else {
          body = {
            nama: targetName,
            layanan: ctdForm.value.layanan,
            tanggal: tgl,
            alasan: ctdForm.value.alasan.trim(),
          };
        }
        const { data } = await api.post('/cuti/ctd', body);
        successMsg.value = data.message || 'Pengajuan CTD berhasil dikirim ke Desk Control untuk divalidasi.';
        ctdForm.value.alasan = '';
        clearCtdEvidence();
        refreshAfterMutation();
        return false;
      } catch (err) {
        showPopupErrorInDialog(err, 'Gagal mengajukan CTD.');
        return true;
      } finally {
        submittingCtd.value = false;
      }
    },
  });
}

// ─── METHODS: APPROVAL & SWITCH JADWAL OLEH DESK CONTROL (DC) ────

function approveSesuai(reqItem) {
  const isCtd = reqItem.request_type === 'CTD';
  const isQuota = isQuotaCutiType(reqItem.request_type);
  const datesStr = (reqItem.dates_requested?.length ? reqItem.dates_requested : [reqItem.start_date]).join(', ');
  const details = [
    { label: 'Nama Naker', value: reqItem.nama },
    { label: 'Jenis', value: getRequestTypeLabel(reqItem.request_type, true) },
    { label: 'Tanggal', value: `${datesStr} (${reqItem.total_days} hari)` },
    {
      label: 'Kuota Cuti',
      value: isQuota ? `-${reqItem.total_days} hari` : 'Tidak potong kuota',
      highlight: isCtd ? 'red' : (isQuota ? 'blue' : 'green'),
    },
  ];
  openActionDialog({
    mode: 'confirm',
    variant: isCtd ? 'danger' : 'success',
    title: isCtd ? 'Setujui Pengajuan CTD' : 'Setujui Permohonan',
    message: '',
    details,
    confirmText: 'Ya, Setujui',
    cancelText: 'Batal',
    onConfirm: async () => {
      submittingApproval.value = true;
      errorMsg.value = '';
      successMsg.value = '';
      try {
        const { data } = await api.post(`/cuti/requests/${reqItem.id}/approve`, {
          action: 'APPROVE_SESUAI',
        });
        successMsg.value = data.message || 'Permohonan berhasil disetujui.';
        refreshAfterMutation();
        return false;
      } catch (err) {
        showPopupErrorInDialog(err, 'Gagal memproses approval.');
        return true;
      } finally {
        submittingApproval.value = false;
      }
    },
  });
}

function openSwitchModal(reqItem) {
  switchTarget.value = reqItem;
  const activeDates = (reqItem.status === 'APPROVED_SWITCH' && reqItem.dates_approved?.length)
    ? reqItem.dates_approved
    : (reqItem.dates_requested?.length ? reqItem.dates_requested : [reqItem.start_date]);
  switchDatesText.value = activeDates.join(', ');
  switchNotes.value = reqItem.switch_notes || 'Jadwal cuti/OFF dialihkan/digeser oleh Desk Control untuk memenuhi kuota shift lantai operasional.';
  showSwitchModal.value = true;
}

async function confirmSwitchApproval() {
  if (!switchTarget.value) return;
  const datesArr = switchDatesText.value
    .split(',')
    .map(s => s.trim())
    .filter(s => s.length > 0);
  if (datesArr.length === 0) {
    showPopupAlert('Tanggal Belum Diisi', 'Harap masukkan minimal 1 tanggal dengan format YYYY-MM-DD.', 'warning');
    return;
  }

  submittingApproval.value = true;
  errorMsg.value = '';
  successMsg.value = '';
  try {
    const { data } = await api.post(`/cuti/requests/${switchTarget.value.id}/approve`, {
      action: 'APPROVE_SWITCH',
      dates_approved: datesArr,
      switch_notes: switchNotes.value,
    });
    successMsg.value = data.message || 'Jadwal switch berhasil ditetapkan.';
    showSwitchModal.value = false;
    refreshAfterMutation();
  } catch (err) {
    showPopupAlert('Gagal Menetapkan Switch', err.response?.data?.message || 'Gagal menetapkan jadwal switch.', 'danger');
  } finally {
    submittingApproval.value = false;
  }
}

function getReqStatusLabel(status) {
  switch (status) {
    case 'PENDING': return 'MENUNGGU DC';
    case 'APPROVED_SESUAI': return 'DISETUJUI SESUAI';
    case 'APPROVED_SWITCH': return 'JADWAL DI-SWITCH';
    case 'REJECTED': return 'DITOLAK';
    case 'CANCELLED': return 'DIBATALKAN';
    default: return status || 'MENUNGGU DC';
  }
}

function rejectRequest(reqItem) {
  const datesStr = (reqItem.dates_requested?.length ? reqItem.dates_requested : [reqItem.start_date]).join(', ');
  openActionDialog({
    mode: 'prompt',
    variant: 'danger',
    title: 'Tolak Permohonan',
    message: '',
    details: [
      { label: 'Nama Naker', value: reqItem.nama },
      { label: 'Jenis', value: getRequestTypeLabel(reqItem.request_type, true) },
      { label: 'Tanggal', value: `${datesStr} (${reqItem.total_days} hari)` },
    ],
    inputLabel: 'Alasan Penolakan (Opsional)',
    inputPlaceholder: 'Misal: Kuota libur layanan sudah penuh...',
    confirmText: 'Tolak Permohonan',
    cancelText: 'Batal',
    onConfirm: async (reason) => {
      submittingApproval.value = true;
      errorMsg.value = '';
      successMsg.value = '';
      try {
        const { data } = await api.post(`/cuti/requests/${reqItem.id}/approve`, {
          action: 'REJECT',
          switch_notes: reason || 'Tidak disetujui oleh Desk Control.',
        });
        successMsg.value = data.message || 'Permohonan ditolak.';
        refreshAfterMutation();
        return false;
      } catch (err) {
        showPopupErrorInDialog(err, 'Gagal menolak permohonan.');
        return true;
      } finally {
        submittingApproval.value = false;
      }
    },
  });
}

function cancelCutiRequest(reqItem) {
  const isApproved = reqItem.status === 'APPROVED_SESUAI' || reqItem.status === 'APPROVED_SWITCH';
  const isQuota = isQuotaCutiType(reqItem.request_type);
  const datesStr = (reqItem.dates_approved?.length ? reqItem.dates_approved : (reqItem.dates_requested?.length ? reqItem.dates_requested : [reqItem.start_date])).join(', ');

  let impactText = 'Kuota tetap';
  let impactHighlight = '';
  if (isApproved && isQuota) {
    impactText = `+${reqItem.total_days} hari kembali ke kuota`;
    impactHighlight = 'green';
  } else if (!isApproved && isQuota) {
    impactText = 'Kuota tetap';
    impactHighlight = 'blue';
  }

  openActionDialog({
    mode: 'prompt',
    variant: 'danger',
    title: isApproved ? 'Batalkan Jadwal Cuti / OFF' : 'Batalkan Permohonan',
    message: '',
    details: [
      { label: 'Nama Naker', value: reqItem.nama },
      { label: 'Jenis', value: getRequestTypeLabel(reqItem.request_type, true) },
      { label: 'Tanggal', value: `${datesStr} (${reqItem.total_days} hari)` },
      { label: 'Dampak Kuota', value: impactText, highlight: impactHighlight },
    ],
    inputLabel: 'Catatan Pembatalan (Opsional)',
    inputPlaceholder: 'Tulis alasan pembatalan singkat...',
    confirmText: 'Ya, Batalkan',
    cancelText: 'Kembali',
    onConfirm: async (reason) => {
      submittingApproval.value = true;
      errorMsg.value = '';
      successMsg.value = '';
      try {
        const { data } = await api.post(`/cuti/requests/${reqItem.id}/cancel`, {
          reason: reason || undefined,
        });
        successMsg.value = data.message || 'Permohonan berhasil dibatalkan.';
        refreshAfterMutation();
        return false;
      } catch (err) {
        showPopupErrorInDialog(err, 'Gagal membatalkan permohonan.');
        return true;
      } finally {
        submittingApproval.value = false;
      }
    },
  });
}

// ─── METHODS: EDIT & CUSTOM JADWAL PER SEL / KOLOM (EASY-USE) ─────

function openCellEditor(naker, dayNum, dateStr) {
  if (!isDcOrAdmin.value) return;
  const cell = naker.days?.[dayNum];
  const targetDate = dateStr || `${matrixYear.value}-${String(matrixMonth.value).padStart(2, '0')}-${String(dayNum).padStart(2, '0')}`;

  const currentViewStatus = matrixStatus.value === 'PENDING' ? 'PENDING' : 'FORECAST';

  if (cell) {
    cellEditorForm.value = {
      naker_nama: naker.nama,
      naker_layanan: naker.layanan,
      naker_sisa_cuti: naker.sisa_cuti,
      dayNum,
      date: targetDate,
      end_date: targetDate,
      original_date: targetDate,
      original_end_date: targetDate,
      action: 'SET',
      request_type: cell.request_type || (cell.type === 'L' ? 'REQ_OFF' : 'CUTI_TAHUNAN'),
      schedule_status: cell.company_approved ? 'ACTUAL' : (cell.status === 'PENDING' ? 'PENDING' : 'FORECAST'),
      notes: cell.company_notes || cell.switch_notes || cell.alasan || '',
      has_existing: true,
      existing_req_id: cell.request_id,
      existing_status: cell.status,
      existing_company_approved: cell.company_approved,
      existing_type: cell.type || '',
    };
  } else {
    // Empty cell: default ke status filter aktif saat ini
    cellEditorForm.value = {
      naker_nama: naker.nama,
      naker_layanan: naker.layanan,
      naker_sisa_cuti: naker.sisa_cuti,
      dayNum,
      date: targetDate,
      end_date: targetDate,
      original_date: targetDate,
      original_end_date: targetDate,
      action: 'SET',
      request_type: 'REQ_OFF',
      schedule_status: currentViewStatus,
      notes: '',
      has_existing: false,
      existing_req_id: null,
      existing_status: '',
      existing_company_approved: false,
      existing_type: '',
    };
  }
  showAdvancedCellCustom.value = false;
  showCellEditorModal.value = true;
}

function onStartDateChange() {
  if (!cellEditorForm.value.date) return;
  // Pertahankan durasi hari yang telah dipilih sebelumnya (default 1 hari)
  const duration = cellDurationCount.value > 0 ? cellDurationCount.value : 1;
  const d = new Date(cellEditorForm.value.date);
  d.setDate(d.getDate() + (duration - 1));
  const yyyy = d.getFullYear();
  const mm = String(d.getMonth() + 1).padStart(2, '0');
  const dd = String(d.getDate()).padStart(2, '0');
  cellEditorForm.value.end_date = `${yyyy}-${mm}-${dd}`;
}

function onEndDateChange() {
  if (!cellEditorForm.value.date || !cellEditorForm.value.end_date) return;
  if (cellEditorForm.value.end_date < cellEditorForm.value.date) {
    cellEditorForm.value.end_date = cellEditorForm.value.date;
  }
}

function setCellDuration(days) {
  if (!cellEditorForm.value.date) return;
  const d = new Date(cellEditorForm.value.date);
  d.setDate(d.getDate() + (days - 1));
  const yyyy = d.getFullYear();
  const mm = String(d.getMonth() + 1).padStart(2, '0');
  const dd = String(d.getDate()).padStart(2, '0');
  cellEditorForm.value.end_date = `${yyyy}-${mm}-${dd}`;
}

const cellDurationCount = computed(() => {
  if (!cellEditorForm.value.date || !cellEditorForm.value.end_date) return 1;
  const d1 = new Date(cellEditorForm.value.date);
  const d2 = new Date(cellEditorForm.value.end_date);
  const diffTime = d2.getTime() - d1.getTime();
  const diffDays = Math.round(diffTime / (1000 * 3600 * 24)) + 1;
  return diffDays > 0 ? diffDays : 1;
});

const isDateShifted = computed(() => {
  if (!cellEditorForm.value.original_date || !cellEditorForm.value.date) return false;
  return cellEditorForm.value.date !== cellEditorForm.value.original_date ||
    (cellEditorForm.value.end_date && cellEditorForm.value.original_end_date && cellEditorForm.value.end_date !== cellEditorForm.value.original_end_date);
});

async function quickApplyCell(type, statusOverride = null, action = 'SET') {
  cellEditorForm.value.action = action;
  if (action === 'SET') {
    cellEditorForm.value.request_type = type;
    if (statusOverride) {
      cellEditorForm.value.schedule_status = statusOverride;
    } else if (!cellEditorForm.value.schedule_status) {
      cellEditorForm.value.schedule_status = matrixStatus.value === 'PENDING' ? 'PENDING' : 'FORECAST';
    }
  }
  await submitCellEditor();
}

async function quickClearCell() {
  cellEditorForm.value.action = 'CLEAR';
  await submitCellEditor();
}

// Kompatibilitas untuk pemanggilan lama jika ada
function onCellClick(naker, dayNum) {
  openCellEditor(naker, dayNum);
}

async function submitCellEditor() {
  savingCell.value = true;
  try {
    const targetStatus = cellEditorForm.value.schedule_status || (matrixStatus.value === 'PENDING' ? 'PENDING' : 'FORECAST');
    const isShifted = isDateShifted.value;
    const payload = {
      nama: cellEditorForm.value.naker_nama,
      date: cellEditorForm.value.date,
      end_date: cellEditorForm.value.end_date || cellEditorForm.value.date,
      original_date: cellEditorForm.value.has_existing ? cellEditorForm.value.original_date : null,
      original_end_date: cellEditorForm.value.has_existing ? cellEditorForm.value.original_end_date : null,
      action: cellEditorForm.value.action,
      request_type: cellEditorForm.value.request_type,
      schedule_status: targetStatus,
      notes: cellEditorForm.value.notes,
      layanan: cellEditorForm.value.naker_layanan,
      existing_req_id: cellEditorForm.value.existing_req_id,
      is_shifted: isShifted,
    };
    const { data } = await api.post('/cuti/update-schedule-cell', payload);
    showCellEditorModal.value = false;

    // Pastikan matrixStatus langsung mengarah ke pengajuan (PENDING) atau jadwal ACC DC (FORECAST)
    const nextFilterStatus = targetStatus === 'PENDING' ? 'PENDING' : 'FORECAST';
    if (payload.action === 'SET' && matrixStatus.value !== nextFilterStatus) {
      matrixStatus.value = nextFilterStatus;
    }

    await fetchScheduleMatrix();
    fetchMyRequests();
    fetchRekap();
    if (isDcOrAdmin.value) {
      fetchRequests();
      fetchCtdHistory();
      fetchAllNakersList();
    }
  } catch (err) {
    console.error('Failed to update schedule cell:', err);
    showPopupAlert('Gagal Memperbarui Jadwal', err.response?.data?.message || 'Gagal memperbarui jadwal.', 'danger');
  } finally {
    savingCell.value = false;
  }
}

async function clearCellSchedule() {
  await quickClearCell();
}

async function setCellToActual() {
  cellEditorForm.value.schedule_status = 'ACTUAL';
  cellEditorForm.value.action = 'SET';
  await submitCellEditor();
}

function onModalKeyDown(e) {
  if (showEvidenceModal.value && e.key === 'Escape') {
    e.preventDefault();
    showEvidenceModal.value = false;
    return;
  }
  if (showRequestDetailModal.value && e.key === 'Escape') {
    e.preventDefault();
    showRequestDetailModal.value = false;
    return;
  }
  if (showProfileModal.value && e.key === 'Escape') {
    e.preventDefault();
    showProfileModal.value = false;
    return;
  }
  if (showBulkTlModal.value && e.key === 'Escape') {
    e.preventDefault();
    showBulkTlModal.value = false;
    return;
  }
  if (showSwitchModal.value && e.key === 'Escape') {
    e.preventDefault();
    showSwitchModal.value = false;
    return;
  }
  if (!showCellEditorModal.value) return;
  if (['TEXTAREA', 'INPUT', 'SELECT', 'BUTTON'].includes(e.target?.tagName)) {
    if (e.key === 'Escape') {
      showCellEditorModal.value = false;
    }
    return;
  }

  if (e.key === '1' || e.key === 'l' || e.key === 'L') {
    e.preventDefault();
    quickApplyCell('REQ_OFF');
  } else if (e.key === '2' || e.key === 'c' || e.key === 'C') {
    e.preventDefault();
    quickApplyCell('CUTI_TAHUNAN');
  } else if (e.key === '3' || e.key === 'm' || e.key === 'M') {
    e.preventDefault();
    quickApplyCell('CTD');
  } else if (e.key === '4' || e.key === 'a' || e.key === 'A') {
    e.preventDefault();
    quickApplyCell(cellEditorForm.value.request_type || 'REQ_OFF', 'ACTUAL');
  } else if (e.key === 'Delete' || e.key === 'Backspace' || e.key === '0') {
    e.preventDefault();
    quickClearCell();
  } else if (e.key === 'Enter') {
    e.preventDefault();
    submitCellEditor();
  } else if (e.key === 'Escape') {
    e.preventDefault();
    showCellEditorModal.value = false;
  }
}

function confirmBatchApproveCompany() {
  openActionDialog({
    mode: 'confirm',
    variant: 'primary',
    title: 'Sahkan Jadwal Actual Perusahaan',
    message: matrixData.value.month_name ? `Periode: ${matrixData.value.month_name}` : '',
    confirmText: 'Sahkan Sekarang',
    cancelText: 'Batal',
    onConfirm: async () => {
      try {
        const { data } = await api.post('/cuti/batch-approve-company', {
          month: matrixMonth.value,
          year: matrixYear.value,
          notes: 'Disetujui Resmi oleh Manajemen Perusahaan',
        });
        successMsg.value = data.message || 'Jadwal Forecast berhasil disahkan ke Actual.';
        await fetchScheduleMatrix();
        fetchMyRequests();
        if (isDcOrAdmin.value) {
          fetchRequests();
          fetchCtdHistory();
        }
        return false;
      } catch (err) {
        showPopupErrorInDialog(err, 'Gagal mengesahkan jadwal ke Actual.');
        return true;
      }
    },
  });
}

async function approveCompanySingle(reqItem) {
  errorMsg.value = '';
  successMsg.value = '';
  try {
    const { data } = await api.post('/cuti/batch-approve-company', {
      request_ids: [reqItem.id],
      notes: 'Disetujui Resmi oleh Perusahaan',
    });
    successMsg.value = data.message || 'Jadwal berhasil disahkan menjadi Actual.';
    if (showCellEditorModal.value) showCellEditorModal.value = false;
    await fetchScheduleMatrix();
    fetchMyRequests();
    if (isDcOrAdmin.value) {
      fetchRequests();
      fetchCtdHistory();
    }
  } catch (err) {
    showPopupAlert('Gagal Mengesahkan Jadwal', err.response?.data?.message || 'Gagal mengesahkan jadwal.', 'danger');
  }
}

// ─── METHODS: NAVIGASI BULAN ──────────────────────────────────────

function prevMonth() {
  if (matrixMonth.value === 1) {
    matrixMonth.value = 12;
    matrixYear.value -= 1;
  } else {
    matrixMonth.value -= 1;
  }
  fetchScheduleMatrix();
}

function nextMonth() {
  if (matrixMonth.value === 12) {
    matrixMonth.value = 1;
    matrixYear.value += 1;
  } else {
    matrixMonth.value += 1;
  }
  fetchScheduleMatrix();
}

function jumpToCurrentMonth() {
  matrixMonth.value = currentMonthDefault;
  matrixYear.value = currentYearDefault;
  fetchScheduleMatrix();
}

function jumpToNextMonth() {
  matrixMonth.value = Number(submissionPeriod.value.month);
  matrixYear.value = Number(submissionPeriod.value.year);
  fetchScheduleMatrix();
}

// ─── METHODS: PROFIL OPERASIONAL & HISTORY LAYANAN NAKER ─────────

async function fetchMonitoringChanges() {
  if (!isDcOrAdmin.value) return;
  loadingMonitoringChanges.value = true;
  try {
    const params = {};
    if (monitoringChangeType.value && monitoringChangeType.value !== 'all') {
      params.change_type = monitoringChangeType.value;
    }
    if (monitoringChangeSearch.value.trim()) {
      params.search = monitoringChangeSearch.value.trim();
    }
    const { data } = await api.get('/cuti/monitoring-changes', { params });
    monitoringChanges.value = Array.isArray(data?.data) ? data.data : [];
    if (data?.summary) {
      monitoringChangesSummary.value = data.summary;
    }
  } catch (err) {
    console.error('Failed to load monitoring changes:', err);
  } finally {
    loadingMonitoringChanges.value = false;
  }
}

async function deleteMonitoringChangeItem(chg) {
  if (!chg?.user_id) return;
  if (!confirm(`Hapus log "${chg.nama}" (${getChangeTypeMeta(chg).label})?\n\nCatatan: ini hanya menghapus log histori testing dan tidak mengubah data akun/layanan user aktif.`)) {
    return;
  }
  deletingMonitoringLogId.value = chg.id;
  errorMsg.value = '';
  successMsg.value = '';
  try {
    const { data } = await api.delete('/cuti/monitoring-changes/item', {
      data: {
        user_id: chg.user_id,
        hist_index: chg.hist_index ?? null,
        event_type: chg.event_type,
        resign_category: chg.resign_category ?? null,
        from_layanan: chg.from_layanan ?? null,
        to_layanan: chg.to_layanan ?? null,
        period_label: chg.period_label ?? null,
        effective_from: chg.effective_from ?? null,
        changed_at: chg.changed_at ?? null,
      },
    });
    successMsg.value = data?.message || 'Log perubahan berhasil dihapus.';
    await fetchMonitoringChanges();
  } catch (err) {
    errorMsg.value = err.response?.data?.message || 'Gagal menghapus log perubahan.';
  } finally {
    deletingMonitoringLogId.value = '';
  }
}

async function clearMonitoringChanges() {
  const isFiltered = (monitoringChangeType.value && monitoringChangeType.value !== 'all') || monitoringChangeSearch.value.trim() !== '';
  const targetCount = isFiltered ? monitoringChanges.value.length : (monitoringChangesSummary.value.total_changes || monitoringChanges.value.length);
  const label = isFiltered ? `${targetCount} log terfilter` : `SEMUA ${targetCount} log perubahan & mutasi`;
  if (!confirm(`Hapus ${label}?\n\nCatatan: hanya membersihkan catatan log histori testing (data akun, layanan, jadwal, dan kuota user aktif tetap utuh).`)) {
    return;
  }
  clearingMonitoringLogs.value = true;
  errorMsg.value = '';
  successMsg.value = '';
  try {
    const { data } = await api.post('/cuti/monitoring-changes/clear', {
      change_type: monitoringChangeType.value || 'all',
      search: monitoringChangeSearch.value.trim(),
    });
    successMsg.value = data?.message || 'Log perubahan berhasil dibersihkan.';
    await fetchMonitoringChanges();
  } catch (err) {
    errorMsg.value = err.response?.data?.message || 'Gagal membersihkan log perubahan.';
  } finally {
    clearingMonitoringLogs.value = false;
  }
}

async function fetchNakerHistoryPayload(item) {
  const params = {};
  if (item.kuota_id || item.id) params.kuota_id = item.kuota_id || item.id;
  if (item.user_id) params.user_id = item.user_id;
  if (item.nama) params.nama = item.nama;
  const { data } = await api.get('/cuti/naker-history', { params });
  return {
    profile: data?.profile || null,
    layanan_history: Array.isArray(data?.layanan_history) ? data.layanan_history : [],
    schedule_history: Array.isArray(data?.schedule_history) ? data.schedule_history : [],
  };
}

async function loadProfileHistory(item) {
  loadingProfileHistory.value = true;
  profileHistoryData.value = { profile: null, layanan_history: [], schedule_history: [] };
  try {
    profileHistoryData.value = await fetchNakerHistoryPayload(item);
  } catch (err) {
    console.error('Failed to load naker history:', err);
  } finally {
    loadingProfileHistory.value = false;
  }
}

const combinedResignedNakers = computed(() => {
  const byName = new Map();
  const nakerLookup = new Map();
  for (const n of allNakersForSelect.value) {
    const key = String(n?.nama || '').trim().toLowerCase();
    if (key) nakerLookup.set(key, n);
  }

  for (const r of resignedNakersList.value) {
    const key = String(r?.nama || '').trim().toLowerCase();
    if (!key) continue;
    byName.set(key, r);
  }

  for (const chg of monitoringChanges.value) {
    if (!chg?.is_resigned) continue;
    const key = String(chg.nama || '').trim().toLowerCase();
    if (!key || byName.has(key)) continue;
    const kuotaMatch = nakerLookup.get(key);
    const lastLayanan = (chg.from_layanan && chg.from_layanan !== 'RESIGN')
      ? chg.from_layanan
      : (kuotaMatch?.layanan || '-');
    byName.set(key, {
      id: kuotaMatch?.id || null,
      kuota_id: kuotaMatch?.id || null,
      user_id: chg.user_id || kuotaMatch?.user_id || null,
      nama: chg.nama,
      layanan: lastLayanan,
      username_sip: kuotaMatch?.username_sip || '',
      team_leader: kuotaMatch?.team_leader || '',
      hak_cuti: kuotaMatch?.hak_cuti ?? 0,
      cuti_diambil: kuotaMatch?.cuti_diambil ?? 0,
      sisa_cuti: kuotaMatch?.sisa_cuti ?? 0,
      is_resigned: true,
      resign_effective_label: chg.resign_effective_label || chg.effective_from || '-',
      mutation_count: kuotaMatch?.mutation_count ?? 1,
    });
  }

  return Array.from(byName.values()).sort((a, b) => String(a.nama || '').localeCompare(String(b.nama || ''), 'id'));
});

const historyResignLayananOptions = computed(() => {
  const set = new Set();
  for (const r of combinedResignedNakers.value) {
    if (r?.layanan) set.add(r.layanan);
  }
  return Array.from(set).sort((a, b) => a.localeCompare(b));
});

const filteredResignedNakers = computed(() => {
  const q = historyResignSearch.value.trim().toLowerCase();
  const lay = historyResignLayanan.value;
  return combinedResignedNakers.value.filter((item) => {
    if (lay && item.layanan !== lay) return false;
    if (!q) return true;
    return (
      String(item.nama || '').toLowerCase().includes(q)
      || String(item.layanan || '').toLowerCase().includes(q)
      || String(item.username_sip || '').toLowerCase().includes(q)
      || String(item.team_leader || '').toLowerCase().includes(q)
    );
  });
});

const historyExplorerAllCandidates = computed(() => {
  const map = new Map();
  const upsert = (item, isResignedFallback) => {
    const nama = String(item?.nama || '').trim();
    if (!nama) return;
    const key = nama.toLowerCase();
    const existing = map.get(key);
    const merged = {
      key,
      id: item.id || existing?.id || null,
      kuota_id: item.kuota_id || item.id || existing?.kuota_id || null,
      user_id: item.user_id || existing?.user_id || null,
      nama,
      layanan: item.layanan || existing?.layanan || '-',
      team_leader: item.team_leader || existing?.team_leader || '',
      username_sip: item.username_sip || existing?.username_sip || '',
      gender: item.gender || existing?.gender || 'PRIA',
      finger_id: item.finger_id || existing?.finger_id || '',
      is_resigned: Boolean(item.is_resigned || isResignedFallback || existing?.is_resigned),
      resign_effective_label: item.resign_effective_label || existing?.resign_effective_label || '',
      mutation_count: Number(item.mutation_count ?? existing?.mutation_count ?? 0),
    };
    map.set(key, merged);
  };
  for (const n of allNakersForSelect.value) upsert(n, false);
  for (const r of combinedResignedNakers.value) upsert(r, true);
  return Array.from(map.values()).sort((a, b) => a.nama.localeCompare(b.nama, 'id'));
});

const historyExplorerCandidates = computed(() => {
  const q = historyExplorerSearch.value.trim().toLowerCase();
  if (!q) return historyExplorerAllCandidates.value;
  return historyExplorerAllCandidates.value.filter((item) => (
    item.nama.toLowerCase().includes(q)
    || String(item.layanan || '').toLowerCase().includes(q)
    || String(item.username_sip || '').toLowerCase().includes(q)
  ));
});

const selectedHistoryCandidate = computed(() => {
  if (!selectedHistoryNakerKey.value) return null;
  return historyExplorerAllCandidates.value.find(c => c.key === selectedHistoryNakerKey.value) || null;
});

async function selectHistoryExplorerNaker(item) {
  if (!item) return;
  const key = String(item.key || item.nama || '').trim().toLowerCase();
  if (!key) return;
  selectedHistoryNakerKey.value = key;
  loadingHistoryExplorer.value = true;
  historyExplorerData.value = { profile: null, layanan_history: [], schedule_history: [] };
  try {
    historyExplorerData.value = await fetchNakerHistoryPayload(item);
  } catch (err) {
    console.error('Failed to load naker history explorer:', err);
  } finally {
    loadingHistoryExplorer.value = false;
  }
}

function autoSelectDefaultHistoryCandidate() {
  if (activeTab.value !== 'history_jadwal' || selectedHistoryNakerKey.value) return;
  if (historyExplorerAllCandidates.value.length === 0) return;
  const preferred = historyExplorerAllCandidates.value.find(c => c.mutation_count > 0 || c.is_resigned)
    || historyExplorerAllCandidates.value[0];
  if (preferred) {
    selectHistoryExplorerNaker(preferred);
  }
}

watch(historyExplorerAllCandidates, () => {
  autoSelectDefaultHistoryCandidate();
});

async function initHistoryJadwalTab() {
  if (!isDcOrAdmin.value) return;
  if (allNakersForSelect.value.length === 0) {
    await fetchAllNakersList();
  }
  autoSelectDefaultHistoryCandidate();
}

function openExplorerFromChange(chg) {
  if (!chg) return;
  const target = {
    key: String(chg.nama || '').trim().toLowerCase(),
    user_id: chg.user_id || null,
    nama: chg.nama || '',
    layanan: chg.to_layanan || '',
  };
  historyExplorerSearch.value = '';
  handleTabChange('history_jadwal');
  selectHistoryExplorerNaker(target);
}

const CHANGE_TYPE_META = {
  pemutusan_mendadak: { label: 'PEMUTUSAN MENDADAK', chipClass: 'chip-phk' },
  sudah_resign: { label: 'SUDAH RESIGN', chipClass: 'chip-resigned' },
  akan_resign: { label: 'AKAN RESIGN', chipClass: 'chip-hampir-habis' },
  resign: { label: 'RESIGN / ELIMINASI', chipClass: 'chip-resigned' },
  role_and_layanan_changed: { label: 'MUTASI & ASSESMENT', chipClass: 'chip-hampir-habis' },
  role_changed: { label: 'ASSESMENT ROLE', chipClass: 'chip-hampir-habis' },
  baru: { label: 'NAKER BARU', chipClass: 'chip-aman' },
  pindah_layanan: { label: 'PINDAH LAYANAN', chipClass: 'chip-hampir-habis' },
};

function getChangeTypeMeta(chgOrType) {
  if (chgOrType && typeof chgOrType === 'object') {
    if (chgOrType.event_type === 'pemutusan_mendadak' || chgOrType.resign_category === 'pemutusan_mendadak') {
      return CHANGE_TYPE_META.pemutusan_mendadak;
    }
    if (chgOrType.resign_category && CHANGE_TYPE_META[chgOrType.resign_category]) {
      return CHANGE_TYPE_META[chgOrType.resign_category];
    }
    return CHANGE_TYPE_META[chgOrType.event_type] || CHANGE_TYPE_META.pindah_layanan;
  }
  return CHANGE_TYPE_META[chgOrType] || CHANGE_TYPE_META.pindah_layanan;
}

const MUTASI_RESIGN_STATUS_META = {
  aktif: { label: 'AKTIF', chipClass: 'chip-aman' },
  sudah_resign: { label: 'SUDAH RESIGN', chipClass: 'chip-resigned' },
  akan_resign: { label: 'AKAN RESIGN', chipClass: 'chip-hampir-habis' },
  pemutusan_mendadak: { label: 'PEMUTUSAN MENDADAK', chipClass: 'chip-phk' },
};

function resolveMutasiDirectoryCategory(item) {
  if (!item?.is_resigned) return 'aktif';
  if (item.resign_category === 'pemutusan_mendadak') return 'pemutusan_mendadak';
  if (item.resign_category === 'akan_resign' && !item.eliminated_now) return 'akan_resign';
  return 'sudah_resign';
}

function getMutasiResignStatusMeta(statusKey) {
  return MUTASI_RESIGN_STATUS_META[statusKey] || MUTASI_RESIGN_STATUS_META.aktif;
}

const mutasiNakerDirectory = computed(() => {
  const byName = new Map();
  const selfNameNorm = String(auth.user?.name || '').trim().toLowerCase();
  const selfId = auth.user?.id || null;

  const mergeEntry = (src, isResFallback = false) => {
    const nama = String(src?.nama || '').trim();
    if (!nama) return;
    const key = nama.toLowerCase();
    const prev = byName.get(key) || {};
    const isResigned = Boolean(src.is_resigned ?? isResFallback ?? prev.is_resigned);
    const eliminatedNow = Boolean(src.eliminated_now ?? prev.eliminated_now);
    const rawCat = src.resign_category || prev.resign_category || null;
    const userId = src.user_id || prev.user_id || null;
    const nextItem = {
      key,
      id: src.id || prev.id || null,
      kuota_id: src.kuota_id || src.id || prev.kuota_id || null,
      user_id: userId,
      nama,
      layanan: (src.layanan && src.layanan !== 'RESIGN' && src.layanan !== 'PEMUTUSAN MENDADAK')
        ? src.layanan
        : (prev.layanan || '-'),
      username_sip: src.username_sip || prev.username_sip || '',
      team_leader: src.team_leader || prev.team_leader || '',
      is_resigned: isResigned,
      eliminated_now: eliminatedNow,
      resign_category: rawCat,
      resign_effective_label: src.resign_effective_label || prev.resign_effective_label || '',
      resign_reason: src.resign_reason || src.notes || prev.resign_reason || '',
      effective_date: src.effective_date || prev.effective_date || '',
      is_self: Boolean((selfId && userId && Number(selfId) === Number(userId)) || (selfNameNorm && key === selfNameNorm)),
    };
    nextItem.resign_status = resolveMutasiDirectoryCategory(nextItem);
    byName.set(key, nextItem);
  };

  for (const n of allNakersForSelect.value) mergeEntry(n, false);
  for (const r of combinedResignedNakers.value) mergeEntry(r, true);

  return Array.from(byName.values()).sort((a, b) => a.nama.localeCompare(b.nama, 'id'));
});

const mutasiNakerCounts = computed(() => {
  const counts = { total: mutasiNakerDirectory.value.length, aktif: 0, sudah_resign: 0, akan_resign: 0, pemutusan_mendadak: 0 };
  for (const item of mutasiNakerDirectory.value) {
    counts[item.resign_status] = (counts[item.resign_status] || 0) + 1;
  }
  return counts;
});

const mutasiDirectoryLayananOptions = computed(() => {
  const set = new Set();
  for (const item of mutasiNakerDirectory.value) {
    if (item.layanan && item.layanan !== '-') set.add(item.layanan);
  }
  return Array.from(set).sort((a, b) => a.localeCompare(b));
});

const filteredMutasiDirectory = computed(() => {
  const q = mutasiDirectorySearch.value.trim().toLowerCase();
  const lay = mutasiDirectoryLayanan.value;
  const st = mutasiDirectoryStatus.value;
  return mutasiNakerDirectory.value.filter((item) => {
    if (st !== 'all' && item.resign_status !== st) return false;
    if (lay && item.layanan !== lay) return false;
    if (!q) return true;
    return (
      item.nama.toLowerCase().includes(q)
      || String(item.layanan || '').toLowerCase().includes(q)
      || String(item.username_sip || '').toLowerCase().includes(q)
      || String(item.team_leader || '').toLowerCase().includes(q)
    );
  });
});

const selectedMutasiNakerItems = computed(() => {
  const set = new Set(selectedMutasiNakerKeys.value);
  return mutasiNakerDirectory.value.filter(item => set.has(item.key));
});

const selectableFilteredMutasiKeys = computed(() => {
  return filteredMutasiDirectory.value.filter(item => !item.is_self).map(item => item.key);
});

const allFilteredMutasiSelected = computed(() => {
  if (selectableFilteredMutasiKeys.value.length === 0) return false;
  const set = new Set(selectedMutasiNakerKeys.value);
  return selectableFilteredMutasiKeys.value.every(k => set.has(k));
});

function toggleMutasiSelectAll() {
  const currentSet = new Set(selectedMutasiNakerKeys.value);
  if (allFilteredMutasiSelected.value) {
    for (const k of selectableFilteredMutasiKeys.value) currentSet.delete(k);
  } else {
    for (const k of selectableFilteredMutasiKeys.value) currentSet.add(k);
  }
  selectedMutasiNakerKeys.value = Array.from(currentSet);
}

function toggleMutasiNakerSelection(item) {
  if (!item || item.is_self) return;
  const idx = selectedMutasiNakerKeys.value.indexOf(item.key);
  if (idx >= 0) {
    selectedMutasiNakerKeys.value = selectedMutasiNakerKeys.value.filter(k => k !== item.key);
  } else {
    selectedMutasiNakerKeys.value = [...selectedMutasiNakerKeys.value, item.key];
  }
}

function switchMutasiSubTab(subTab) {
  mutasiSubTab.value = subTab;
  if (subTab === 'resign_selector') {
    if (allNakersForSelect.value.length === 0) fetchAllNakersList();
    if (monitoringChanges.value.length === 0) fetchMonitoringChanges();
    syncDefaultResignFormDates(mutasiResignForm.value.resign_type);
  }
}

function syncDefaultResignFormDates(resignType) {
  const curY = Number(submissionPeriod.value?.current_year || new Date().getFullYear());
  const curM = Number(submissionPeriod.value?.current_month || (new Date().getMonth() + 1));
  const nextY = Number(submissionPeriod.value?.year || (curM === 12 ? curY + 1 : curY));
  const nextM = Number(submissionPeriod.value?.month || (curM === 12 ? 1 : curM + 1));
  const todayIso = submissionPeriod.value?.today_wib || getLocalTodayIso();

  if (resignType === 'akan_resign') {
    mutasiResignForm.value.effective_year = nextY;
    mutasiResignForm.value.effective_month = nextM;
    mutasiResignForm.value.effective_date = '';
  } else if (resignType === 'pemutusan_mendadak') {
    mutasiResignForm.value.effective_year = curY;
    mutasiResignForm.value.effective_month = curM;
    mutasiResignForm.value.effective_date = mutasiResignForm.value.effective_date || todayIso;
  } else {
    mutasiResignForm.value.effective_year = curY;
    mutasiResignForm.value.effective_month = curM;
    mutasiResignForm.value.effective_date = '';
  }
}

function onMutasiResignTypeChange(newType) {
  mutasiResignForm.value.resign_type = newType;
  syncDefaultResignFormDates(newType);
}

function pickSingleMutasiNaker(item) {
  if (!item || item.is_self) return;
  selectedMutasiNakerKeys.value = [item.key];
  if (item.resign_status !== 'aktif') {
    mutasiResignForm.value.resign_type = item.resign_status;
    mutasiResignForm.value.reason = item.resign_reason || '';
    mutasiResignForm.value.effective_date = item.effective_date || '';
  } else {
    syncDefaultResignFormDates(mutasiResignForm.value.resign_type);
  }
}

const mutasiEffectivePreviewLabel = computed(() => {
  const m = Number(mutasiResignForm.value.effective_month || 1);
  const y = Number(mutasiResignForm.value.effective_year || new Date().getFullYear());
  const monthName = monthNamesFullId[m - 1] || m;
  const prevM = m === 1 ? 12 : m - 1;
  const prevY = m === 1 ? y - 1 : y;
  const prevLabel = `${monthNamesFullId[prevM - 1] || prevM} ${prevY}`;
  if (mutasiResignForm.value.resign_type === 'akan_resign') {
    return `Masih aktif s/d ${prevLabel} • Tereliminasi otomatis mulai ${monthName} ${y}`;
  }
  if (mutasiResignForm.value.resign_type === 'pemutusan_mendadak') {
    return `Pemutusan mendadak efektif ${monthName} ${y} (akses login langsung dicabut & tereliminasi)`;
  }
  return `Non-aktif & tereliminasi mulai ${monthName} ${y}`;
});

async function applyMutasiResignStatus(action = 'set_resign', overrideNakers = null) {
  const targets = Array.isArray(overrideNakers) ? overrideNakers : selectedMutasiNakerItems.value;
  if (targets.length === 0 || savingMutasiResignStatus.value) return;

  const isReactivate = action === 'reactivate';
  const effM = Number(mutasiResignForm.value.effective_month || 1);
  const effY = Number(mutasiResignForm.value.effective_year || new Date().getFullYear());
  const effLabel = `${monthNamesFullId[effM - 1] || effM} ${effY}`;
  const typeLabel = mutasiResignForm.value.resign_type === 'pemutusan_mendadak'
    ? 'PEMUTUSAN MENDADAK oleh Perusahaan'
    : mutasiResignForm.value.resign_type === 'akan_resign'
      ? 'AKAN RESIGN'
      : 'SUDAH RESIGN';

  const namesPreview = targets.slice(0, 3).map(n => n.nama).join(', ')
    + (targets.length > 3 ? `, +${targets.length - 3} lainnya` : '');

  const confirmText = isReactivate
    ? `Aktifkan kembali ${targets.length} naker terpilih (${namesPreview}) ke status AKTIF?`
    : `Tetapkan ${targets.length} naker (${namesPreview}) sebagai ${typeLabel} efektif mulai ${effLabel}?`;

  if (!window.confirm(confirmText)) return;

  savingMutasiResignStatus.value = true;
  errorMsg.value = '';
  successMsg.value = '';
  try {
    const payload = {
      action,
      nakers: targets.map(n => ({
        user_id: n.user_id || null,
        kuota_id: n.kuota_id || n.id || null,
        nama: n.nama,
        layanan: n.layanan && n.layanan !== '-' ? n.layanan : null,
      })),
    };
    if (!isReactivate) {
      payload.resign_type = mutasiResignForm.value.resign_type;
      payload.effective_year = effY;
      payload.effective_month = effM;
      if (mutasiResignForm.value.effective_date) {
        payload.effective_date = mutasiResignForm.value.effective_date;
      }
      if (mutasiResignForm.value.reason.trim()) {
        payload.reason = mutasiResignForm.value.reason.trim();
      }
    }

    const { data } = await api.post('/cuti/naker-resign-status', payload);
    successMsg.value = data?.message || 'Status naker berhasil diperbarui.';
    selectedMutasiNakerKeys.value = [];
    mutasiResignForm.value.reason = '';

    await Promise.all([
      fetchRekap(),
      fetchAllNakersList(true),
      fetchMonitoringChanges(),
    ]);
    if (selectedHistoryNakerKey.value) {
      const refreshedMatch = historyExplorerAllCandidates.value.find(c => c.key === selectedHistoryNakerKey.value);
      if (refreshedMatch) {
        selectHistoryExplorerNaker(refreshedMatch);
      }
    }
  } catch (err) {
    errorMsg.value = err.response?.data?.message || 'Gagal memperbarui status resign / pemutusan naker.';
  } finally {
    savingMutasiResignStatus.value = false;
  }
}

function formatChangeSourceLabel(source) {
  if (source === 'import_naker') return 'Upload Data Naker';
  if (source === 'jadwal_final') return 'Upload Jadwal Final';
  return 'Update Manual DC';
}

function filterChangeTypeFromPill(type) {
  monitoringChangeType.value = monitoringChangeType.value === type ? 'all' : type;
  fetchMonitoringChanges();
}

function openProfileModal(item, initialTab = 'profil') {
  if (!isDcOrAdmin.value) return;
  const normalizedGender = isWanitaGender(item.gender) ? 'WANITA' : 'PRIA';
  profileModalTab.value = ['profil', 'layanan', 'jadwal'].includes(initialTab) ? initialTab : 'profil';
  profileForm.value = {
    kuota_id: item.id || item.kuota_id || null,
    user_id: item.user_id || null,
    nama: item.nama || '',
    username_sip: item.username_sip || '',
    finger_id: item.finger_id || '',
    team_leader: item.team_leader || '',
    gender: normalizedGender,
    layanan: item.layanan || '',
  };
  showProfileModal.value = true;
  loadProfileHistory(item);
}

async function reactivateNakerRecord(item, { reloadModal = false } = {}) {
  const nama = String(item?.nama || '').trim();
  if (!nama) return false;
  const lockKey = nama.toLowerCase();
  reactivatingNakerKey.value = lockKey;
  errorMsg.value = '';
  successMsg.value = '';
  try {
    const { data } = await api.post('/cuti/naker-profile', {
      kuota_id: item.kuota_id || item.id || null,
      user_id: item.user_id || null,
      nama,
      layanan: item.layanan || '',
      reactivate: true,
    });
    successMsg.value = data.message || `${nama} diaktifkan kembali.`;
    if (reloadModal) {
      await loadProfileHistory(profileForm.value);
    }
    if (selectedHistoryNakerKey.value === lockKey) {
      await selectHistoryExplorerNaker(item);
    }
    refreshAfterMutation();
    fetchMonitoringChanges();
    return true;
  } catch (err) {
    errorMsg.value = err.response?.data?.message || 'Gagal mengaktifkan kembali naker.';
    return false;
  } finally {
    reactivatingNakerKey.value = '';
  }
}

async function reactivateResignedNaker() {
  if (!profileForm.value.nama || savingProfile.value) return;
  savingProfile.value = true;
  try {
    await reactivateNakerRecord(profileForm.value, { reloadModal: true });
  } finally {
    savingProfile.value = false;
  }
}

async function saveNakerProfile() {
  savingProfile.value = true;
  errorMsg.value = '';
  successMsg.value = '';
  try {
    const { data } = await api.post('/cuti/naker-profile', {
      kuota_id: profileForm.value.kuota_id,
      user_id: profileForm.value.user_id,
      nama: profileForm.value.nama,
      finger_id: profileForm.value.finger_id,
      team_leader: profileForm.value.team_leader,
      gender: profileForm.value.gender,
      layanan: profileForm.value.layanan,
    });
    showProfileModal.value = false;
    successMsg.value = data.message || 'Data operasional naker berhasil disimpan.';
    refreshAfterMutation();
    fetchMonitoringChanges();
  } catch (err) {
    errorMsg.value = err.response?.data?.message || 'Gagal menyimpan data operasional naker.';
  } finally {
    savingProfile.value = false;
  }
}

function openBulkTlModal() {
  if (!isDcOrAdmin.value) return;
  bulkTlForm.value = {
    layanan: filterLayanan.value || layanansList.value[0] || '',
    team_leader: '',
  };
  showBulkTlModal.value = true;
}

async function saveBulkTeamLeader() {
  if (!bulkTlForm.value.layanan) return;
  savingBulkTl.value = true;
  errorMsg.value = '';
  successMsg.value = '';
  try {
    const { data } = await api.post('/cuti/naker-profile', {
      bulk_layanan: bulkTlForm.value.layanan,
      team_leader: bulkTlForm.value.team_leader,
    });
    showBulkTlModal.value = false;
    successMsg.value = data.message || 'Team Leader layanan berhasil diperbarui.';
    refreshAfterMutation();
  } catch (err) {
    errorMsg.value = err.response?.data?.message || 'Gagal menetapkan Team Leader massal.';
  } finally {
    savingBulkTl.value = false;
  }
}

// ─── METHODS: EXPORT EXCEL (.XLSX) ────────────────────────────────

async function exportMatrixToExcel() {
  if (!matrixData.value || !matrixData.value.nakers || exportingExcel.value) return;
  exportingExcel.value = true;
  errorMsg.value = '';
  try {
    await exportDigiDcMatrixExcel({
      matrixData: matrixData.value,
      selectedLayanan: matrixLayanan.value,
      statusFilter: matrixStatus.value,
      splitByLayanan: true,
    });
  } catch (err) {
    console.error('Export matrix Excel error:', err);
    errorMsg.value = 'Gagal mengekspor matriks ke Excel (.xlsx).';
  } finally {
    exportingExcel.value = false;
  }
}

async function exportRekapExcel() {
  if (exportingExcel.value) return;
  exportingExcel.value = true;
  errorMsg.value = '';
  try {
    const params = { tahun: rekapTahun.value, page: 1, per_page: 1000 };
    if (filterNama.value) params.search = filterNama.value;
    if (filterLayanan.value) params.layanan = filterLayanan.value;
    if (filterStatus.value) params.status = filterStatus.value;
    if (filterEligibility.value) params.eligibility = filterEligibility.value;
    const { data } = await api.get('/cuti/rekap', { params });
    await exportRekapCutiExcel({
      nakers: data.data || [],
      monthKeys,
      title: filterLayanan.value
        ? `REKAP CUTI ${rekapTahun.value} - ${filterLayanan.value.toUpperCase()}`
        : `REKAP SISA CUTI & PEMAKAIAN BULANAN ${rekapTahun.value}`,
    });
  } catch (err) {
    console.error('Export rekap Excel error:', err);
    errorMsg.value = 'Gagal mengekspor rekap cuti ke Excel (.xlsx).';
  } finally {
    exportingExcel.value = false;
  }
}

function formatRequestDates(req) {
  if (!req) return '-';
  const arr = Array.isArray(req.dates_requested) && req.dates_requested.length
    ? req.dates_requested
    : (req.start_date ? (req.end_date && req.end_date !== req.start_date ? [`${req.start_date} s/d ${req.end_date}`] : [req.start_date]) : []);
  return arr.length ? arr.join(', ') : `Req #${req.id}`;
}

function formatDate(d) {
  if (!d) return '-';
  return new Date(d).toLocaleDateString('id-ID', { day: '2-digit', month: 'short', year: 'numeric' });
}

// ─── LIFECYCLE ────────────────────────────────────────────────────
onMounted(() => {
  fetchRekap();
  fetchMyRequests();
  fetchCtdHistory();
  fetchMyCtdHistory();
  if (isDcOrAdmin.value) {
    fetchScheduleMatrix();
    fetchRequests();
    fetchRekapMonitoringRequests();
    fetchMonitoringChanges();
    if (activeTab.value === 'history_jadwal') {
      initHistoryJadwalTab();
    }
  }
  window.addEventListener('keydown', onModalKeyDown);
});

onUnmounted(() => {
  window.removeEventListener('keydown', onModalKeyDown);
  reqForm.value.items.forEach(clearItemEvidence);
  clearCtdEvidence();
});
</script>

<template>
  <div class="dc-cuti-page-wrap">

    <!-- ─── 1. Header Ringkas (Tampil di tab monitoring/Cuti atau saat sidebar tertutup) ─── -->
    <div
      v-if="isDcOrAdmin && (!hasSidebarShell || sidebarCollapsed || ['cuti_terpakai', 'rekap_bulan'].includes(activeTab))"
      class="dc-page-header-card is-compact"
    >
      <div class="dc-header-left">
        <h1 class="dc-main-title">
          Digi DC &mdash; Monitoring Cuti &amp; Request OFF
        </h1>
      </div>

      <div class="dc-header-right">
        <button class="btn-refresh-theme" @click="refreshAfterMutation()" :disabled="loading || matrixLoading" title="Refresh seluruh data">
          <svg :class="{ 'spin-anim': loading || matrixLoading }" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round">
            <polyline points="23 4 23 10 17 10"></polyline>
            <polyline points="1 20 1 14 7 14"></polyline>
            <path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"></path>
          </svg>
          <span>{{ loading || matrixLoading ? 'Memuat...' : 'Refresh' }}</span>
        </button>
      </div>
    </div>

    <!-- ─── 1B. Kartu Saldo Cuti Pribadi (Hanya di Tab Monitoring / Pengajuan) ─── -->
    <div
      v-if="isDcOrAdmin && myKuota && ['cuti_terpakai', 'rekap_bulan', 'input_request', 'pengajuan_ctd', 'input_ctd'].includes(activeTab)"
      class="my-quota-banner"
    >
      <div class="my-quota-identity">
        <div class="my-quota-eyebrow">
          <span class="role-chip-self" :class="isDcOrAdmin ? 'chip-dc' : 'chip-naker'">
            {{ isDcOrAdmin ? `${auth.user?.role || 'DC'} • Pengelola & Naker` : `${auth.user?.role || 'Naker'} • Jatah ${cutiRules.annual_quota} Hari/Thn` }}
          </span>
          <span v-if="myKuota.layanan" class="layanan-chip-self">{{ myKuota.layanan }}</span>
          <span v-if="myKuota.eligible_cuti === false" class="mqp-elig-chip is-blocked">
            ✕ Belum {{ cutiRules.min_tenure_months }} Bln ({{ myKuota.tenure_label || 'Masa kerja kurang' }})
          </span>
          <span v-else-if="myKuota.join_date" class="mqp-elig-chip is-ok">
            ✓ Masa Kerja {{ myKuota.tenure_label }}
          </span>
        </div>
        <div class="my-quota-name-row">
          <strong>Saldo Cuti Tahunan Saya:</strong>
          <span>{{ myKuota.nama }}</span>
        </div>
      </div>

      <div class="my-quota-stats">
        <div class="my-quota-pill pill-hak">
          <span class="mqp-label">Hak Tahunan</span>
          <strong class="mqp-val">{{ myKuota.hak_cuti ?? 12 }} Hari</strong>
        </div>
        <div class="my-quota-pill pill-used">
          <span class="mqp-label">Terpakai</span>
          <strong class="mqp-val">{{ myKuota.cuti_diambil ?? 0 }} Hari</strong>
        </div>
        <div
          class="my-quota-pill pill-rem"
          :class="{ 'is-empty': (myKuota.sisa_cuti ?? 0) <= 0, 'is-low': (myKuota.sisa_cuti ?? 0) > 0 && (myKuota.sisa_cuti ?? 0) <= 3 }"
        >
          <span class="mqp-label">Sisa Cuti</span>
          <strong class="mqp-val">{{ myKuota.sisa_cuti ?? 12 }} Hari</strong>
        </div>
      </div>
    </div>

    <!-- Tab Switcher Naker (Agent / TS): Cuti & Request OFF vs Pengajuan CTD -->
    <div v-if="!isDcOrAdmin" class="naker-cuti-tabs-bar">
      <button
        type="button"
        class="naker-cuti-tab-btn"
        :class="{ active: activeTab === 'input_request' }"
        @click="handleTabChange('input_request')"
      >
        <span>📅 Pengajuan Cuti &amp; Request OFF</span>
      </button>
      <button
        type="button"
        class="naker-cuti-tab-btn is-ctd-tab"
        :class="{ active: activeTab === 'input_ctd' }"
        @click="handleTabChange('input_ctd')"
      >
        <span>🚨 Pengajuan CTD (Mendadak)</span>
        <span v-if="ctdPendingCount > 0" class="seg-badge-count">{{ ctdPendingCount }}</span>
      </button>
    </div>

    <!-- ─── 2. Navigasi 2 Sub-Menu Utama & Child Tabs (Khusus DC / SPV / Admin) ─── -->
    <div
      v-if="isDcOrAdmin"
      class="dc-nav-tab-container"
      :class="{ 'hide-when-sidebar-open': hasSidebarShell && !sidebarCollapsed }"
    >
      <!-- Baris 1: 3 Menu Navigasi Utama -->
      <div class="dc-two-pillar-nav">
        <button
          type="button"
          class="pillar-btn"
          :class="{ active: activeMainMenu === 'monitoring' }"
          @click="selectMainMenu('monitoring')"
        >
          <span class="pillar-icon">📊</span>
          <span class="pillar-text">
            <strong>Monitoring Cuti</strong>
            <small>Sisa Cuti Naker &bull; Rekap Bulanan &bull; Pengajuan &bull; Setting Kuota</small>
          </span>
        </button>

        <button
          type="button"
          class="pillar-btn"
          :class="{ active: activeMainMenu === 'approval' }"
          @click="selectMainMenu('approval')"
        >
          <span class="pillar-icon">✅</span>
          <span class="pillar-text">
            <strong>Approval &amp; Validasi DC</strong>
            <small>Validasi DC &bull; Jadwal Matriks &bull; Validasi CTD &bull; Jadwal Final</small>
          </span>
          <span v-if="(reqStatusCounts.pending + ctdPendingCount) > 0" class="pillar-badge" title="Permohonan &amp; CTD menunggu ACC DC">
            {{ reqStatusCounts.pending + ctdPendingCount }}
          </span>
        </button>

        <button
          type="button"
          class="pillar-btn"
          :class="{ active: activeMainMenu === 'history' }"
          @click="selectMainMenu('history')"
        >
          <span class="pillar-icon">📜</span>
          <span class="pillar-text">
            <strong>History Naker</strong>
            <small>Perubahan &amp; Mutasi &bull; Resign &amp; Eliminasi &bull; Riwayat Jadwal</small>
          </span>
          <span v-if="monitoringChangesSummary.total_changes > 0" class="pillar-badge pillar-badge-neutral" title="Total log perubahan layanan &amp; status naker">
            {{ monitoringChangesSummary.total_changes }}
          </span>
        </button>
      </div>

      <!-- Baris 2: Child Menu sesuai Sub-Menu Aktif -->
      <div class="dc-segmented-nav">
        <template v-if="activeMainMenu === 'monitoring'">
          <!-- a1: Sisa Cuti Naker -->
          <button
            type="button"
            class="seg-tab-btn"
            :class="{ active: activeTab === 'sisa_cuti' }"
            @click="handleTabChange('sisa_cuti')"
          >
            <span>Sisa Cuti Naker ({{ rekapTahun }})</span>
          </button>

          <!-- a2: Rekap Bulanan -->
          <button
            type="button"
            class="seg-tab-btn"
            :class="{ active: activeTab === 'rekap_bulan' }"
            @click="handleTabChange('rekap_bulan')"
          >
            <span>Rekap Bulanan</span>
          </button>

          <!-- a3: Pengajuan req OFF/CUTI -->
          <button
            type="button"
            class="seg-tab-btn"
            :class="{ active: activeTab === 'input_request' }"
            @click="handleTabChange('input_request')"
          >
            <span>Pengajuan req OFF/CUTI</span>
          </button>

          <!-- a4: Pengajuan CTD -->
          <button
            type="button"
            class="seg-tab-btn"
            :class="{ active: activeTab === 'pengajuan_ctd' }"
            @click="handleTabChange('pengajuan_ctd')"
          >
            <span>Pengajuan CTD</span>
          </button>

          <!-- a4: Setting Kuota & Rules -->
          <button
            type="button"
            class="seg-tab-btn"
            :class="{ active: activeTab === 'cuti_settings' }"
            @click="handleTabChange('cuti_settings')"
          >
            <span>Setting Kuota &amp; Rules</span>
          </button>
        </template>

        <template v-else-if="activeMainMenu === 'history'">
          <!-- c1: Perubahan & Mutasi Layanan -->
          <button
            type="button"
            class="seg-tab-btn"
            :class="{ active: activeTab === 'history_mutasi' }"
            @click="handleTabChange('history_mutasi')"
          >
            <span>Perubahan &amp; Mutasi</span>
            <span v-if="monitoringChangesSummary.pindah_layanan_count > 0" class="seg-badge-count">
              {{ monitoringChangesSummary.pindah_layanan_count }}
            </span>
          </button>

          <!-- c2: Naker Resign & Eliminasi -->
          <button
            type="button"
            class="seg-tab-btn"
            :class="{ active: activeTab === 'history_resign' }"
            @click="handleTabChange('history_resign')"
          >
            <span>Naker Resign &amp; Eliminasi</span>
            <span v-if="combinedResignedNakers.length > 0" class="seg-badge-count">
              {{ combinedResignedNakers.length }}
            </span>
          </button>

          <!-- c3: Riwayat Layanan & Jadwal -->
          <button
            type="button"
            class="seg-tab-btn highlight-tab"
            :class="{ active: activeTab === 'history_jadwal' }"
            @click="handleTabChange('history_jadwal')"
          >
            <span>Riwayat Layanan &amp; Jadwal</span>
          </button>
        </template>

        <template v-else>
          <!-- b1: Validasi & Approval DC -->
          <button
            type="button"
            class="seg-tab-btn"
            :class="{ active: activeTab === 'approval_dc' }"
            @click="handleTabChange('approval_dc')"
          >
            <span>Validasi &amp; Approval DC</span>
            <span v-if="reqStatusCounts.pending > 0" class="seg-badge-count">
              {{ reqStatusCounts.pending }}
            </span>
          </button>

          <!-- b2: Jadwal Matriks & Request -->
          <button
            type="button"
            class="seg-tab-btn highlight-tab"
            :class="{ active: activeTab === 'jadwal_matriks' }"
            @click="handleTabChange('jadwal_matriks')"
          >
            <span>Jadwal Matriks &amp; Request</span>
            <span v-if="matrixData.summary?.total_pending > 0" class="seg-badge-count" title="Permohonan belum di-ACC">
              {{ matrixData.summary.total_pending }}
            </span>
          </button>

          <!-- b3: Validasi & Approval CTD -->
          <button
            type="button"
            class="seg-tab-btn"
            :class="{ active: activeTab === 'input_ctd' }"
            @click="handleTabChange('input_ctd')"
          >
            <span>Validasi &amp; Approval CTD</span>
            <span v-if="ctdPendingCount > 0" class="seg-badge-count" title="Pengajuan CTD menunggu validasi DC">
              {{ ctdPendingCount }}
            </span>
          </button>

          <!-- b4: Jadwal Final (Upload Jadwal & Jadwal Bulanan All Layanan) -->
          <button
            type="button"
            class="seg-tab-btn"
            :class="{ active: activeTab === 'upload_final' }"
            @click="handleTabChange('upload_final')"
          >
            <span>Jadwal Final</span>
          </button>

          <!-- b5: Upload & Preview Labul (Kehadiran & Ketepatan Hadir DC) -->
          <button
            type="button"
            class="seg-tab-btn"
            :class="{ active: activeTab === 'upload_labul' }"
            @click="handleTabChange('upload_labul')"
          >
            <span>Labul &amp; Preview</span>
          </button>
        </template>
      </div>
    </div>

    <!-- Feedback Alerts -->
    <div v-if="successMsg" class="theme-alert alert-success">
      <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6L9 17l-5-5"/></svg>
      <span>{{ successMsg }}</span>
      <RouterLink
        v-if="!isDcOrAdmin"
        :to="(auth.hasRole('Agent') || auth.hasRole('Management') || auth.hasRole('Non-CSO')) ? '/agent-dashboard' : '/dashboard'"
        class="alert-dash-link"
      >
        Lihat Saldo &amp; Jadwal di Dashboard &rarr;
      </RouterLink>
      <button @click="successMsg=''" class="alert-close-btn">&times;</button>
    </div>
    <div v-if="errorMsg" class="theme-alert alert-danger">
      <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
      <span>{{ errorMsg }}</span>
      <button @click="errorMsg=''" class="alert-close-btn">&times;</button>
    </div>

    <!-- ═══════════════════════════════════════════════════
         TAB 4: JADWAL & MATRIKS REQUEST (TABEL & KALENDER HARIAN)
         Visualisasi persis seperti OUTPUT REQ CUTI & OFF.xlsx
    ════════════════════════════════════════════════════ -->
    <section v-if="isDcOrAdmin && activeTab === 'jadwal_matriks'" class="dc-tab-body">
      <div class="section-card card matrix-container-card">
        <!-- Baris 1: Toggle Tunggal (Pengajuan Agent vs Jadwal ACC DC) + Mode Tampilan & Ekspor -->
        <div class="matrix-clean-top-row">
          <div class="matrix-seg-pills">
            <button
              type="button"
              class="seg-pill-btn seg-pending"
              :class="{ active: matrixStatus === 'PENDING' }"
              @click="matrixStatus = 'PENDING'; fetchScheduleMatrix();"
              title="Tampilkan pengajuan req OFF / cuti dari agent per layanan"
            >
              <span>⏳ Pengajuan Agent</span>
              <span class="seg-badge">{{ matrixData.summary?.total_pending || 0 }}</span>
            </button>
            <button
              type="button"
              class="seg-pill-btn seg-approved"
              :class="{ active: matrixStatus !== 'PENDING' }"
              @click="matrixStatus = 'FORECAST'; fetchScheduleMatrix();"
              title="Tampilkan jadwal yang sudah di-ACC oleh Desk Control"
            >
              <span>✅ Jadwal ACC DC</span>
              <span class="seg-badge">{{ matrixData.summary?.total_forecast || matrixData.summary?.total_approved || 0 }}</span>
            </button>
          </div>

          <div class="matrix-top-actions">
            <div class="matrix-viewmode-toggle">
              <button
                type="button"
                class="view-mode-btn"
                :class="{ active: matrixViewMode === 'excel' }"
                @click="matrixViewMode = 'excel'"
              >
                <span>Matriks</span>
              </button>
              <button
                type="button"
                class="view-mode-btn"
                :class="{ active: matrixViewMode === 'table' }"
                @click="matrixViewMode = 'table'"
              >
                <span>Tabel</span>
              </button>
            </div>

            <label
              v-if="matrixViewMode === 'excel'"
              class="checkbox-naker-toggle"
              title="Tampilkan kolom identitas Excel lengkap (SIP, Finger, JK, Level)"
            >
              <input type="checkbox" v-model="showExcelMetadataCols" />
              <span>Kolom Excel</span>
            </label>

            <button
              type="button"
              class="btn-export-excel"
              @click="exportMatrixToExcel"
              :disabled="exportingExcel"
              title="Unduh Matriks Jadwal ke Excel (.xlsx)"
            >
              <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
              <span>{{ exportingExcel ? 'Mengekspor...' : 'Ekspor .xlsx' }}</span>
            </button>
          </div>
        </div>

        <!-- Baris 2: Navigasi Bulan, Filter Layanan & Pencarian -->
        <div class="matrix-toolbar-header">
          <div class="month-nav-group">
            <button class="btn-month-nav" @click="prevMonth" title="Bulan Sebelumnya">&larr;</button>
            <div class="month-selector-wrap">
              <select v-model="matrixMonth" @change="fetchScheduleMatrix" class="matrix-select">
                <option v-for="m in monthOptions" :key="m.value" :value="m.value">{{ m.label }}</option>
              </select>
              <input
                v-model.number="matrixYear"
                @change="fetchScheduleMatrix"
                type="number"
                min="2020"
                max="2050"
                class="matrix-year-input"
              />
            </div>
            <button class="btn-month-nav" @click="nextMonth" title="Bulan Berikutnya">&rarr;</button>
            <button
              type="button"
              class="btn-month-quick"
              :class="{ active: isMatrixCurrentMonth }"
              @click="jumpToCurrentMonth"
            >
              Bulan Ini
            </button>
            <button
              type="button"
              class="btn-month-quick"
              :class="{ active: isMatrixNextMonth }"
              @click="jumpToNextMonth"
            >
              Bulan Depan
            </button>
          </div>

          <div class="matrix-filter-group">
            <div class="filter-layanan-wrap">
              <label class="filter-micro-label">Layanan:</label>
              <select v-model="matrixLayanan" @change="onLayananChange" class="matrix-select">
                <option value="">Semua Layanan</option>
                <option v-for="lay in matrixData.layanans" :key="lay" :value="lay">{{ lay }}</option>
              </select>
            </div>

            <div class="matrix-search-box">
              <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#64748b" stroke-width="2.2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
              <input
                v-model="matrixSearch"
                @input="onMatrixSearchInput"
                type="text"
                placeholder="Cari nama naker, akun SIP..."
                class="matrix-search-input"
              />
              <button v-if="matrixSearch" @click="clearMatrixSearch" class="btn-clear-search">&times;</button>
            </div>

            <label class="checkbox-naker-toggle" title="Sembunyikan naker yang tidak memiliki permohonan pada bulan ini">
              <input type="checkbox" v-model="matrixOnlyRequested" @change="fetchScheduleMatrix" />
              <span>Hanya yang bermohon</span>
            </label>
          </div>
        </div>

        <!-- Legend Singkat Simbol Jadwal -->
        <div class="matrix-legend-bar">
          <div class="legend-item">
            <span class="legend-badge badge-l">L</span>
            <span class="legend-text"><strong>Request OFF</strong></span>
          </div>
          <div class="legend-item">
            <span class="legend-badge badge-cuti">CUTI</span>
            <span class="legend-text"><strong>Cuti Tahunan</strong></span>
          </div>
          <div class="legend-item">
            <span class="legend-badge badge-ctd">CTD</span>
            <span class="legend-text"><strong>Cuti Mendadak</strong></span>
          </div>
          <div class="legend-item">
            <span class="legend-badge badge-ctsk">CTSK</span>
            <span class="legend-text"><strong>CTSK</strong></span>
          </div>
          <div class="legend-hint">
            💡 <em>Klik sel tanggal untuk edit / ACC jadwal langsung.</em>
          </div>
        </div>

        <!-- ─── 4A. TAMPILAN KALENDER MATRIKS HARIAN (EXCEL VIEW) ─── -->
        <div v-if="matrixViewMode === 'excel'" class="matrix-table-scroll-wrapper">
          <div v-if="matrixLoading" class="matrix-loading-overlay">
            <svg class="spin-anim" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="#2563eb" stroke-width="2.5"><polyline points="23 4 23 10 17 10"></polyline><polyline points="1 20 1 14 7 14"></polyline><path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"></path></svg>
            <span>Menyinkronkan Matriks Jadwal...</span>
          </div>

          <table class="matrix-grid-table" :class="{ 'mode-full-excel': showExcelMetadataCols }">
            <colgroup>
              <col class="col-width-no" />
              <col class="col-width-nama" />
              <template v-if="showExcelMetadataCols">
                <col class="col-width-sip" />
                <col class="col-width-finger" />
                <col class="col-width-jk" />
                <col class="col-width-level" />
              </template>
              <col class="col-width-layanan" />
              <col v-if="showExcelMetadataCols" class="col-width-tl" />
              <col class="col-width-sisa" />
              <col v-for="d in matrixData.dates" :key="'col-d-' + d.day" class="col-width-day" />
              <col class="col-width-sum" />
              <col class="col-width-sum" />
              <col class="col-width-sum" />
              <col class="col-width-sum" />
              <col class="col-width-cek" />
            </colgroup>

            <thead>
              <!-- Level 1: Month Name & Metadata Banner (Selaras Excel A1:BH1) -->
              <tr class="header-level-1">
                <th class="th-sticky-col col-no th-dark-banner">
                  <span class="banner-icon">📋</span>
                </th>
                <th
                  class="th-sticky-col col-nama th-dark-banner"
                  style="text-align: left;"
                >
                  <span class="banner-layanan-yellow">{{ matrixLayanan || 'ALL LAYANAN OPERASIONAL' }}</span>
                </th>
                <template v-if="showExcelMetadataCols">
                  <th class="th-dark-banner"></th>
                  <th class="th-dark-banner"></th>
                  <th class="th-dark-banner"></th>
                  <th class="th-dark-banner"></th>
                </template>
                <th :class="{ 'th-sticky-col col-layanan': !showExcelMetadataCols }" class="th-dark-banner"></th>
                <th v-if="showExcelMetadataCols" class="th-dark-banner"></th>
                <th :class="{ 'th-sticky-col col-sisa': !showExcelMetadataCols }" class="th-dark-banner"></th>

                <th :colspan="matrixData.days_in_month" class="th-banner-month">
                  <div class="th-banner-month-flex">
                    <span>JADWAL BULAN: {{ matrixData.month_name.toUpperCase() }}</span>
                    <span
                      class="th-active-status-badge"
                      :class="matrixStatus === 'PENDING' ? 'badge-amber' : 'badge-green'"
                    >
                      {{ matrixStatus === 'PENDING' ? '⏳ PENGAJUAN AGENT' : '✅ JADWAL ACC DC' }}
                    </span>
                  </div>
                </th>
                <th colspan="6" class="th-banner-summary">REKAP SHIFT &amp; KESESUAIAN</th>
              </tr>

              <!-- Level 2: Header Kolom Utama & Nama Hari -->
              <tr class="header-level-2">
                <th rowspan="2" class="th-sticky-col col-no th-head-col th-teal-head">NO</th>
                <th rowspan="2" class="th-sticky-col col-nama th-head-col th-teal-head">NAMA</th>
                <template v-if="showExcelMetadataCols">
                  <th rowspan="2" class="th-head-col th-teal-head">USERNAME SIP</th>
                  <th rowspan="2" class="th-head-col th-teal-head">NO AKUN FINGER</th>
                  <th rowspan="2" class="th-head-col th-teal-head">JENIS KELAMIN</th>
                  <th rowspan="2" class="th-head-col th-teal-head">LEVEL</th>
                </template>
                <th rowspan="2" :class="{ 'th-sticky-col col-layanan': !showExcelMetadataCols }" class="th-head-col th-teal-head">LAYANAN</th>
                <th v-if="showExcelMetadataCols" rowspan="2" class="th-head-col th-teal-head">TEAM LEADER</th>
                <th rowspan="2" :class="{ 'th-sticky-col col-sisa': !showExcelMetadataCols }" class="th-head-col th-teal-head">SISA</th>

                <!-- Kolom Nama Hari (Sen, Sel, Rab...) -->
                <th
                  v-for="d in matrixData.dates"
                  :key="'h-' + d.day"
                  class="th-day-name th-teal-head"
                  :class="{ 'is-weekend-head': d.is_weekend }"
                >
                  {{ d.day_name }}
                </th>

                <th rowspan="2" class="th-summary-col sum-head-l">L</th>
                <th rowspan="2" class="th-summary-col sum-head-cuti">CUTI</th>
                <th rowspan="2" class="th-summary-col sum-head-ctd">CTD</th>
                <th rowspan="2" class="th-summary-col sum-head-ctsk">CTSK</th>
                <th rowspan="2" class="th-summary-col th-teal-head">TOTAL</th>
                <th rowspan="2" class="th-summary-col th-teal-head">CEK</th>
              </tr>

              <!-- Level 3: Kolom Nomor Tanggal (1, 2, 3...) -->
              <tr class="header-level-3">
                <th
                  v-for="d in matrixData.dates"
                  :key="'d-' + d.day"
                  class="th-day-number th-teal-head"
                  :class="{ 'is-weekend-head': d.is_weekend }"
                >
                  {{ d.day }}
                </th>
              </tr>
            </thead>

            <tbody>
              <!-- Empty Row Notice (Stays inside table so layout and headers are 100% maintained) -->
              <tr v-if="matrixData.nakers.length === 0" class="matrix-row empty-data-row">
                <td :colspan="(showExcelMetadataCols ? 9 : 4) + (matrixData.dates?.length || 30) + 6" class="empty-matrix-row-td">
                  <div class="empty-matrix-inline-box">
                    <span class="empty-glyph-mini">🗓️</span>
                    <div class="empty-matrix-inline-text">
                      <div class="empty-title">
                        <template v-if="matrixSearch">
                          Tidak ditemukan tenaga kerja dengan nama atau kata kunci "<strong>{{ matrixSearch }}</strong>".
                        </template>
                        <template v-else>
                          Tidak ada tenaga kerja atau permohonan untuk filter <strong>{{ matrixLayanan || 'Semua Layanan' }}</strong> pada periode <strong>{{ matrixData.month_name }}</strong>.
                        </template>
                      </div>
                      <div class="empty-sub">
                        <template v-if="matrixSearch">
                          Pastikan ejaan nama naker atau akun SIP benar, atau klik tombol silang (&times;) pada kolom cari untuk melihat seluruh naker.
                        </template>
                        <template v-else>
                          Silakan sesuaikan filter layanan atau gunakan pencarian nama naker di atas untuk menginput jadwal langsung.
                        </template>
                      </div>
                    </div>
                  </div>
                </td>
              </tr>
              <tr
                v-else
                v-for="naker in matrixData.nakers"
                :key="naker.nama"
                class="matrix-row"
              >
                <!-- Sticky Profile Columns -->
                <td class="td-sticky-col col-no">{{ naker.no }}</td>
                <td class="td-sticky-col col-nama">
                  <div class="naker-nama-wrap">
                    <span class="naker-name-text" :title="naker.nama">{{ naker.nama }}</span>
                    <div v-if="!showExcelMetadataCols" class="naker-sub-meta">
                      <span>{{ naker.username_sip }}</span>
                      <span v-if="naker.finger_id"> &bull; #{{ naker.finger_id }}</span>
                      <span v-if="naker.team_leader"> &bull; TL: {{ naker.team_leader }}</span>
                    </div>
                  </div>
                </td>
                <template v-if="showExcelMetadataCols">
                  <td class="td-excel-meta"><code>{{ naker.username_sip || '-' }}</code></td>
                  <td class="td-excel-meta">{{ naker.finger_id || '-' }}</td>
                  <td class="td-excel-meta">
                    <span v-if="normalizeGenderValue(naker.gender)" class="badge-jk" :class="isWanitaGender(naker.gender) ? 'jk-w-excel' : 'jk-p-excel'">
                      {{ normalizeGenderValue(naker.gender) }}
                    </span>
                    <span v-else>-</span>
                  </td>
                  <td class="td-excel-meta">
                    <span class="badge-level" :class="naker.level === 'NON CSO' ? 'lvl-non' : 'lvl-cso'">{{ naker.level || 'CSO' }}</span>
                  </td>
                </template>
                <td :class="{ 'td-sticky-col col-layanan': !showExcelMetadataCols }" class="td-layanan-cell">
                  <span class="layanan-short" :title="naker.layanan">{{ naker.layanan }}</span>
                  <div v-if="!showExcelMetadataCols" class="layanan-badges-micro">
                    <span v-if="normalizeGenderValue(naker.gender)" class="badge-jk" :class="isWanitaGender(naker.gender) ? 'jk-w-excel' : 'jk-p-excel'">{{ normalizeGenderValue(naker.gender) }}</span>
                    <span class="badge-level" :class="naker.level === 'NON CSO' ? 'lvl-non' : 'lvl-cso'">{{ naker.level || 'CSO' }}</span>
                  </div>
                </td>
                <td v-if="showExcelMetadataCols" class="td-excel-meta tl-cell">
                  <span :title="naker.team_leader">{{ naker.team_leader || '-' }}</span>
                </td>
                <td :class="{ 'td-sticky-col col-sisa': !showExcelMetadataCols }" class="td-sisa-cell">
                  <span class="badge-sisa-cuti" :class="naker.sisa_cuti <= 2 ? 'sisa-tipis' : 'sisa-aman'">
                    {{ naker.sisa_cuti }}
                  </span>
                </td>

                <!-- Date Columns 1..30/31 (Editable Per Cell oleh DC) -->
                <td
                  v-for="d in matrixData.dates"
                  :key="'cell-' + naker.nama + '-' + d.day"
                  class="matrix-cell"
                  :class="{
                    clickable: isDcOrAdmin,
                    'has-l': naker.days[d.day]?.type === 'L',
                    'has-cuti': naker.days[d.day]?.type === 'CUTI',
                    'has-ctd': naker.days[d.day]?.type === 'CTD' || naker.days[d.day]?.request_type === 'CTD',
                    'has-ctsk': naker.days[d.day]?.type === 'CTSK' || isCtskType(naker.days[d.day]?.request_type),
                    'is-weekend-col': d.is_weekend,
                    'cell-has-data': !!naker.days[d.day]
                  }"
                  @click="isDcOrAdmin && openCellEditor(naker, d.day, d.date)"
                  :title="isDcOrAdmin ? `Klik untuk edit/custom jadwal ${naker.nama} pada ${d.date}` : `Jadwal ${naker.nama} pada ${d.date}`"
                >
                  <template v-if="naker.days[d.day]">
                    <span
                      class="cell-pill"
                      :class="[
                        getRequestTypePillClass(naker.days[d.day].request_type, naker.days[d.day].type),
                        naker.days[d.day].company_approved ? 'pill-actual' : (naker.days[d.day].status === 'PENDING' ? 'pill-pending' : 'pill-forecast')
                      ]"
                    >
                      <span class="pill-symbol">
                        {{ getRequestTypeMatrixSymbol(naker.days[d.day]) }}
                      </span>
                      <span v-if="naker.days[d.day].company_approved" class="pill-badge-check" title="ACC Perusahaan (Actual)">✓</span>
                      <span v-else-if="naker.days[d.day].is_switched" class="pill-badge-sw" title="Switch DC">🔄</span>
                    </span>
                  </template>
                  <span v-else-if="isDcOrAdmin" class="cell-empty-hover">
                    <span class="empty-dot">&middot;</span>
                    <span class="hover-add-icon">+</span>
                  </span>
                  <span v-else class="empty-dot">&middot;</span>
                </td>

                <!-- Row Summaries -->
                <td class="td-summary-val text-off-black"><strong>{{ naker.total_l || 0 }}</strong></td>
                <td
                  class="td-summary-val"
                  :class="(naker.total_cuti || 0) > 2 ? 'cell-over-limit' : 'text-purple'"
                  :title="(naker.total_cuti || 0) > 2 ? 'Peringatan: Cuti > 2 hari dalam 1 bulan' : ''"
                >
                  <strong>{{ naker.total_cuti || 0 }}</strong>
                </td>
                <td class="td-summary-val text-rose"><strong>{{ naker.total_ctd || 0 }}</strong></td>
                <td class="td-summary-val text-ctsk"><strong>{{ naker.total_ctsk || 0 }}</strong></td>
                <td class="td-summary-val font-bold">{{ naker.total_off || 0 }}</td>
                <td class="td-summary-val">
                  <span
                    class="cek-badge"
                    :class="(naker.total_cuti || 0) > 2 ? 'cek-warn' : ((naker.total_off || 0) > 0 ? 'cek-ok' : 'cek-idle')"
                  >
                    {{ (naker.total_cuti || 0) > 2 ? '>2 Cuti' : ((naker.total_off || 0) > 0 ? 'OK' : '-') }}
                  </span>
                </td>
              </tr>
            </tbody>

            <!-- Table Footer: Rekap Total Harian (selaras baris 33-37 Excel OUTPUT REQ CUTI & OFF) -->
            <tfoot>
              <!-- 1. L per Tanggal -->
              <tr class="footer-row footer-row-l">
                <td class="td-sticky-col col-no footer-col-base"></td>
                <td class="td-sticky-col col-nama footer-label-cell" style="text-align: left;">
                  <span>L (REQUEST OFF / LIBUR)</span>
                </td>
                <template v-if="showExcelMetadataCols">
                  <td class="footer-col-base"></td>
                  <td class="footer-col-base"></td>
                  <td class="footer-col-base"></td>
                  <td class="footer-col-base"></td>
                </template>
                <td :class="{ 'td-sticky-col col-layanan': !showExcelMetadataCols }" class="footer-col-base"></td>
                <td v-if="showExcelMetadataCols" class="footer-col-base"></td>
                <td :class="{ 'td-sticky-col col-sisa': !showExcelMetadataCols }" class="footer-col-base"></td>

                <td
                  v-for="d in matrixData.dates"
                  :key="'sum-l-' + d.day"
                  class="footer-sum-cell cell-sum-l"
                  :class="{ 'is-weekend-col': d.is_weekend }"
                >
                  <strong>{{ matrixData.daily_summary[d.day]?.total_l || 0 }}</strong>
                </td>
                <td class="footer-sum-total text-sky font-bold">{{ matrixData.summary?.total_days_l || 0 }}</td>
                <td class="footer-sum-total">&mdash;</td>
                <td class="footer-sum-total">&mdash;</td>
                <td class="footer-sum-total">&mdash;</td>
                <td class="footer-sum-total font-bold">{{ matrixData.summary?.total_days_l || 0 }}</td>
                <td class="footer-sum-total"></td>
              </tr>

              <!-- 2. CUTI per Tanggal -->
              <tr class="footer-row footer-row-cuti">
                <td class="td-sticky-col col-no footer-col-base"></td>
                <td class="td-sticky-col col-nama footer-label-cell" style="text-align: left;">
                  <span>CUTI TAHUNAN</span>
                </td>
                <template v-if="showExcelMetadataCols">
                  <td class="footer-col-base"></td>
                  <td class="footer-col-base"></td>
                  <td class="footer-col-base"></td>
                  <td class="footer-col-base"></td>
                </template>
                <td :class="{ 'td-sticky-col col-layanan': !showExcelMetadataCols }" class="footer-col-base"></td>
                <td v-if="showExcelMetadataCols" class="footer-col-base"></td>
                <td :class="{ 'td-sticky-col col-sisa': !showExcelMetadataCols }" class="footer-col-base"></td>

                <td
                  v-for="d in matrixData.dates"
                  :key="'sum-cuti-' + d.day"
                  class="footer-sum-cell cell-sum-cuti"
                  :class="{ 'is-weekend-col': d.is_weekend }"
                >
                  <strong>{{ matrixData.daily_summary[d.day]?.total_cuti || 0 }}</strong>
                </td>
                <td class="footer-sum-total">&mdash;</td>
                <td class="footer-sum-total text-purple font-bold">{{ matrixData.summary?.total_days_cuti || 0 }}</td>
                <td class="footer-sum-total">&mdash;</td>
                <td class="footer-sum-total">&mdash;</td>
                <td class="footer-sum-total font-bold">{{ matrixData.summary?.total_days_cuti || 0 }}</td>
                <td class="footer-sum-total"></td>
              </tr>

              <!-- 3. CTD per Tanggal -->
              <tr class="footer-row footer-row-ctd">
                <td class="td-sticky-col col-no footer-col-base"></td>
                <td class="td-sticky-col col-nama footer-label-cell" style="text-align: left;">
                  <span>CTD (CUTI MENDADAK)</span>
                </td>
                <template v-if="showExcelMetadataCols">
                  <td class="footer-col-base"></td>
                  <td class="footer-col-base"></td>
                  <td class="footer-col-base"></td>
                  <td class="footer-col-base"></td>
                </template>
                <td :class="{ 'td-sticky-col col-layanan': !showExcelMetadataCols }" class="footer-col-base"></td>
                <td v-if="showExcelMetadataCols" class="footer-col-base"></td>
                <td :class="{ 'td-sticky-col col-sisa': !showExcelMetadataCols }" class="footer-col-base"></td>

                <td
                  v-for="d in matrixData.dates"
                  :key="'sum-ctd-' + d.day"
                  class="footer-sum-cell cell-sum-ctd"
                  :class="{ 'is-weekend-col': d.is_weekend }"
                >
                  <strong>{{ matrixData.daily_summary[d.day]?.total_ctd || 0 }}</strong>
                </td>
                <td class="footer-sum-total">&mdash;</td>
                <td class="footer-sum-total">&mdash;</td>
                <td class="footer-sum-total text-rose font-bold">{{ matrixData.summary?.total_days_ctd || 0 }}</td>
                <td class="footer-sum-total">&mdash;</td>
                <td class="footer-sum-total font-bold">{{ matrixData.summary?.total_days_ctd || 0 }}</td>
                <td class="footer-sum-total"></td>
              </tr>

              <!-- 4. CTSK per Tanggal -->
              <tr class="footer-row footer-row-ctsk">
                <td class="td-sticky-col col-no footer-col-base"></td>
                <td class="td-sticky-col col-nama footer-label-cell" style="text-align: left;">
                  <span>CTSK (MELAHIRKAN / MENIKAH)</span>
                </td>
                <template v-if="showExcelMetadataCols">
                  <td class="footer-col-base"></td>
                  <td class="footer-col-base"></td>
                  <td class="footer-col-base"></td>
                  <td class="footer-col-base"></td>
                </template>
                <td :class="{ 'td-sticky-col col-layanan': !showExcelMetadataCols }" class="footer-col-base"></td>
                <td v-if="showExcelMetadataCols" class="footer-col-base"></td>
                <td :class="{ 'td-sticky-col col-sisa': !showExcelMetadataCols }" class="footer-col-base"></td>

                <td
                  v-for="d in matrixData.dates"
                  :key="'sum-ctsk-' + d.day"
                  class="footer-sum-cell cell-sum-ctsk"
                  :class="{ 'is-weekend-col': d.is_weekend }"
                >
                  <strong>{{ matrixData.daily_summary[d.day]?.total_ctsk || 0 }}</strong>
                </td>
                <td class="footer-sum-total">&mdash;</td>
                <td class="footer-sum-total">&mdash;</td>
                <td class="footer-sum-total">&mdash;</td>
                <td class="footer-sum-total text-ctsk font-bold">{{ matrixData.summary?.total_days_ctsk || 0 }}</td>
                <td class="footer-sum-total font-bold">{{ matrixData.summary?.total_days_ctsk || 0 }}</td>
                <td class="footer-sum-total"></td>
              </tr>

              <!-- 5. OFF DUTY (L + CUTI + CTD + CTSK) per Tanggal -->
              <tr class="footer-row footer-row-all">
                <td class="td-sticky-col col-no footer-col-base"></td>
                <td class="td-sticky-col col-nama footer-label-cell" style="text-align: left;">
                  <span>OFF DUTY (TOTAL TIDAK DINAS)</span>
                </td>
                <template v-if="showExcelMetadataCols">
                  <td class="footer-col-base"></td>
                  <td class="footer-col-base"></td>
                  <td class="footer-col-base"></td>
                  <td class="footer-col-base"></td>
                </template>
                <td :class="{ 'td-sticky-col col-layanan': !showExcelMetadataCols }" class="footer-col-base"></td>
                <td v-if="showExcelMetadataCols" class="footer-col-base"></td>
                <td :class="{ 'td-sticky-col col-sisa': !showExcelMetadataCols }" class="footer-col-base"></td>

                <td
                  v-for="d in matrixData.dates"
                  :key="'sum-all-' + d.day"
                  class="footer-sum-cell cell-sum-all"
                  :class="{ 'is-weekend-col': d.is_weekend }"
                >
                  <strong>{{ matrixData.daily_summary[d.day]?.total_all || 0 }}</strong>
                </td>
                <td class="footer-sum-total font-bold text-sky">{{ matrixData.summary?.total_days_l || 0 }}</td>
                <td class="footer-sum-total font-bold text-purple">{{ matrixData.summary?.total_days_cuti || 0 }}</td>
                <td class="footer-sum-total font-bold text-rose">{{ matrixData.summary?.total_days_ctd || 0 }}</td>
                <td class="footer-sum-total font-bold text-ctsk">{{ matrixData.summary?.total_days_ctsk || 0 }}</td>
                <td class="footer-sum-total font-bold text-red">{{ matrixData.summary?.total_days_off || 0 }}</td>
                <td class="footer-sum-total"></td>
              </tr>

              <!-- 6. ON DUTY (Est. Naker Bertugas = Total Naker - OFF DUTY) -->
              <tr class="footer-row footer-row-onduty">
                <td class="td-sticky-col col-no footer-col-base"></td>
                <td class="td-sticky-col col-nama footer-label-cell" style="text-align: left;">
                  <span>ON DUTY (EST. BERTUGAS)</span>
                </td>
                <template v-if="showExcelMetadataCols">
                  <td class="footer-col-base"></td>
                  <td class="footer-col-base"></td>
                  <td class="footer-col-base"></td>
                  <td class="footer-col-base"></td>
                </template>
                <td :class="{ 'td-sticky-col col-layanan': !showExcelMetadataCols }" class="footer-col-base"></td>
                <td v-if="showExcelMetadataCols" class="footer-col-base"></td>
                <td :class="{ 'td-sticky-col col-sisa': !showExcelMetadataCols }" class="footer-col-base"></td>

                <td
                  v-for="d in matrixData.dates"
                  :key="'sum-on-' + d.day"
                  class="footer-sum-cell cell-sum-onduty"
                >
                  <strong>{{ matrixData.daily_summary[d.day]?.on_duty ?? Math.max(0, (matrixData.nakers?.length || 0) - (matrixData.daily_summary[d.day]?.total_all || 0)) }}</strong>
                </td>
                <td colspan="6" class="footer-sum-total font-bold text-sky">
                  Total Naker: {{ matrixData.nakers?.length || 0 }}
                </td>
              </tr>
            </tfoot>
          </table>
        </div>

        <!-- ─── 4B. TAMPILAN DAFTAR TABEL PERMOHONAN ─── -->
        <div v-else class="matrix-list-table-wrap">
          <table class="saas-table">
            <thead>
              <tr>
                <th style="width: 45px;">NO</th>
                <th>NAMA NAKER</th>
                <th>LAYANAN &amp; TL</th>
                <th>TIPE</th>
                <th>TANGGAL PENGAJUAN</th>
                <th>DURASI</th>
                <th>ALASAN &amp; CATATAN DC</th>
                <th>STATUS</th>
                <th v-if="isDcOrAdmin" style="text-align: right;">AKSI DC</th>
              </tr>
            </thead>
            <tbody>
              <tr v-if="!matrixData.nakers || matrixData.nakers.every(n => !n.requests || n.requests.length === 0)">
                <td :colspan="isDcOrAdmin ? 9 : 8" class="text-center py-24 text-muted">
                  Tidak ada daftar permohonan pada periode dan filter ini.
                </td>
              </tr>
              <template v-else v-for="(naker, nIdx) in matrixData.nakers" :key="'list-' + naker.nama">
                <tr
                  v-for="req in naker.requests"
                  :key="'req-' + req.id"
                  class="clickable-req-row"
                  @click="openRequestDetail(req, naker)"
                >
                  <td>{{ nIdx + 1 }}</td>
                  <td>
                    <strong>{{ naker.nama }}</strong>
                    <div class="text-xs text-muted">
                      SIP: {{ naker.username_sip }}
                      <span v-if="naker.finger_id"> &bull; Finger: {{ naker.finger_id }}</span>
                    </div>
                  </td>
                  <td>
                    <div>{{ naker.layanan }}</div>
                    <div v-if="naker.team_leader" class="text-xs text-muted">TL: {{ naker.team_leader }}</div>
                  </td>
                  <td>
                    <span class="cell-pill" :class="getRequestTypePillClass(req.request_type)">
                      {{ getRequestTypeLabel(req.request_type) }}
                    </span>
                  </td>
                  <td>
                    <div class="font-bold text-sm">{{ formatRequestDates(req) }}</div>
                    <div v-if="req.status === 'APPROVED_SWITCH' && req.dates_approved?.length" class="text-xs text-blue font-bold">
                      🔄 Disetujui: {{ req.dates_approved.join(', ') }}
                    </div>
                    <div class="text-xs text-muted">Req #{{ req.id }}</div>
                  </td>
                  <td><strong>{{ req.total_days }} Hari</strong></td>
                  <td>
                    <div class="reason-preview">{{ req.alasan || '-' }}</div>
                    <div class="text-xs text-muted" v-if="req.switch_notes">DC: {{ req.switch_notes }}</div>
                  </td>
                  <td>
                    <div class="flex-col-gap-4">
                      <span class="theme-status-chip" :class="req.status.toLowerCase()">
                        {{ req.status === 'PENDING' ? '⏳ MENUNGGU DC' : req.status === 'APPROVED_SESUAI' ? '✓ DISETUJUI SESUAI' : req.status === 'APPROVED_SWITCH' ? '🔄 DI-SWITCH DC' : '✕ DITOLAK' }}
                      </span>
                      <span v-if="req.company_approved" class="theme-status-chip actual-chip">🏢 ACTUAL PERUSAHAAN</span>
                    </div>
                  </td>
                  <td v-if="isDcOrAdmin" style="text-align: right;">
                    <div v-if="req.status === 'PENDING'" class="dc-inline-actions">
                      <button class="btn-action-sm btn-approve" @click.stop="approveSesuai({ ...req, nama: req.nama || naker.nama })" title="Setujui Sesuai">✓</button>
                    </div>
                    <div v-else-if="!req.company_approved && (req.status === 'APPROVED_SESUAI' || req.status === 'APPROVED_SWITCH')" class="dc-inline-actions">
                      <button class="btn-action-sm btn-actual" @click.stop="approveCompanySingle(req)" title="Sahkan Actual Perusahaan">🏢</button>
                    </div>
                    <span v-else class="text-xs text-muted">Final</span>
                  </td>
                </tr>
              </template>
            </tbody>
          </table>
        </div>

      </div>
    </section>

    <!-- ═══════════════════════════════════════════════════
         TAB 1: SISA CUTI 2026 (Clean App Theme)
    ════════════════════════════════════════════════════ -->
    <section v-if="isDcOrAdmin && activeTab === 'sisa_cuti'" class="dc-tab-body">
      <!-- KPI Summary Cards (Sisa Cuti 2026) -->
      <div v-if="isDcOrAdmin" class="dc-kpi-grid">
        <div class="dc-kpi-card border-blue">
          <span class="kpi-label">TOTAL NAKER TERDATA</span>
          <div class="kpi-number">{{ summary.total_naker || 0 }} <span class="kpi-unit">Naker</span></div>
          <span class="kpi-meta">{{ summary.eligible_count ?? summary.total_naker ?? 0 }} layak cuti &bull; {{ summary.ineligible_count || 0 }} belum 1 thn</span>
        </div>

        <div class="dc-kpi-card border-purple">
          <span class="kpi-label">HAK &amp; TERPAKAI ({{ rekapTahun }})</span>
          <div class="kpi-number text-purple">{{ summary.total_cuti_diambil || 0 }} <span class="kpi-unit">/ {{ summary.total_hak_cuti || 0 }} Hr</span></div>
          <span class="kpi-meta">Total hari cuti tahunan terpakai</span>
        </div>

        <div class="dc-kpi-card border-green">
          <span class="kpi-label">SISA KUOTA TERSEDIA</span>
          <div class="kpi-number text-green">{{ summary.total_sisa_cuti || 0 }} <span class="kpi-unit">Hari</span></div>
          <span class="kpi-meta">{{ summary.aman_count || 0 }} aman &bull; {{ summary.hampir_habis_count || 0 }} hampir habis (&le;2 hr)</span>
        </div>

        <div class="dc-kpi-card border-red">
          <span class="kpi-label">CUTI MENDADAK (CTD)</span>
          <div class="kpi-number text-red">{{ summary.total_ctd || 0 }} <span class="kpi-unit">Hari</span></div>
          <span class="kpi-meta">Akumulasi CTD memotong kuota tahunan</span>
        </div>
      </div>

      <!-- Main Table Section Card -->
      <div class="section-card card">
        <div class="section-card-header flex-between flex-wrap gap-12">
          <div>
            <h3 class="section-heading">Daftar Sisa Kuota &amp; Identitas Naker</h3>
          </div>
          <div class="flex-align-center gap-8 flex-wrap">
            <span class="table-counter-text">Total: <strong>{{ totalRecords }}</strong> naker</span>
            <button
              v-if="isDcOrAdmin"
              type="button"
              class="btn-secondary"
              @click="openBulkTlModal"
              title="Tetapkan Team Leader secara massal untuk seluruh naker dalam suatu Layanan"
            >
              👥 Atur TL per Layanan
            </button>
            <button
              type="button"
              class="btn-export-excel"
              @click="exportRekapExcel"
              :disabled="exportingExcel"
              title="Unduh rekap kuota & pemakaian cuti bulanan ke Excel (.xlsx)"
            >
              <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
              <span>{{ exportingExcel ? 'Mengekspor...' : 'Ekspor Rekap .xlsx' }}</span>
            </button>
          </div>
        </div>

        <!-- Toolbar Sesuai Tema (38px Pill Filters) -->
        <div class="dc-toolbar-wrap">
          <div v-if="isDcOrAdmin" class="dc-search-box">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#64748b" stroke-width="2.2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
            <input
              v-model="filterNama"
              @input="currentPage = 1; fetchRekap();"
              type="text"
              placeholder="Cari nama, layanan..."
              class="dc-pill-input"
            />
            <button v-if="filterNama" @click="filterNama=''; currentPage=1; fetchRekap();" class="btn-clear-search">&times;</button>
          </div>

          <div class="dc-filter-select-group">
            <label class="filter-label">TAHUN:</label>
            <select
              v-model.number="rekapTahun"
              @change="currentPage = 1; fetchRekap();"
              class="dc-pill-select small-select"
            >
              <option v-for="yr in rekapYearOptions" :key="yr" :value="yr">{{ yr }}</option>
            </select>
          </div>

          <div v-if="isDcOrAdmin" class="dc-filter-select-group">
            <label class="filter-label">LAYANAN:</label>
            <select
              v-model="filterLayanan"
              @change="currentPage = 1; fetchRekap();"
              class="dc-pill-select"
            >
              <option value="">Semua Layanan ({{ summary.total_naker }})</option>
              <option v-for="lay in layanansList" :key="lay" :value="lay">{{ lay }}</option>
            </select>
          </div>

          <div v-if="isDcOrAdmin" class="dc-filter-select-group">
            <label class="filter-label">STATUS:</label>
            <select
              v-model="filterStatus"
              @change="currentPage = 1; fetchRekap();"
              class="dc-pill-select"
            >
              <option value="">Semua Status</option>
              <option value="hampir_habis">Cuti Hampir Habis ({{ summary.hampir_habis_count }})</option>
              <option value="aman">Sisa Cuti Aman ({{ summary.aman_count }})</option>
              <option value="belum_memenuhi">Belum 1 Tahun / Kuota 0 ({{ summary.ineligible_count || 0 }})</option>
            </select>
          </div>

          <div v-if="isDcOrAdmin" class="dc-filter-select-group">
            <label class="filter-label">TRACKING:</label>
            <select
              v-model="filterEligibility"
              @change="currentPage = 1; fetchRekap();"
              class="dc-pill-select"
            >
              <option value="">Naker Aktif ({{ summary.total_naker }})</option>
              <option value="mutated">Pernah Mutasi / Pindah Layanan ({{ summary.mutated_count || 0 }})</option>
              <option value="resigned">Resign / Tereliminasi ({{ summary.resigned_count || 0 }})</option>
            </select>
          </div>

          <div v-if="isDcOrAdmin" class="dc-per-page-group">
            <select
              v-model="perPage"
              @change="currentPage = 1; fetchRekap();"
              class="dc-pill-select small-select"
            >
              <option :value="10">10 / hal</option>
              <option :value="15">15 / hal</option>
              <option :value="25">25 / hal</option>
              <option :value="50">50 / hal</option>
              <option :value="500">Semua</option>
            </select>
          </div>
        </div>

        <!-- Table Data -->
        <div class="table-container">
          <table class="saas-table">
            <thead>
              <tr>
                <th style="width: 45px;">NO</th>
                <th>NAMA &amp; SIP / FINGER</th>
                <th>JK &amp; LEVEL</th>
                <th>LAYANAN &amp; TEAM LEADER</th>
                <th>HAK</th>
                <th>DIAMBIL</th>
                <th>SISA</th>
                <th>STATUS CUTI</th>
                <th v-if="isDcOrAdmin" style="text-align: right;">AKSI</th>
              </tr>
            </thead>
            <tbody>
              <tr v-if="loading">
                <td :colspan="isDcOrAdmin ? 9 : 8" class="text-center py-24 text-muted">
                  Memuat data kuota cuti...
                </td>
              </tr>
              <tr v-else-if="nakerList.length === 0">
                <td :colspan="isDcOrAdmin ? 9 : 8" class="text-center py-24 text-muted">
                  Tidak ada data yang sesuai dengan filter pencarian.
                </td>
              </tr>
              <tr v-else v-for="(item, idx) in nakerList" :key="item.id || item.nama">
                <td>{{ (currentPage - 1) * perPage + idx + 1 }}</td>
                <td>
                  <span class="font-bold text-slate">{{ item.nama }}</span>
                  <div class="text-xs text-muted">
                    <span>SIP: <code>{{ item.username_sip || '-' }}</code></span>
                    <span v-if="item.finger_id"> &bull; Finger: <strong>{{ item.finger_id }}</strong></span>
                    <span v-if="item.join_date"> &bull; TMT: {{ item.join_date }}</span>
                  </div>
                </td>
                <td>
                  <div class="flex-col-gap-4">
                    <span class="badge-jk" :class="isWanitaGender(item.gender) ? 'jk-w-excel' : 'jk-p-excel'">
                      {{ normalizeGenderValue(item.gender) || '-' }}
                    </span>
                    <span class="badge-level" :class="item.level === 'NON CSO' ? 'lvl-non' : 'lvl-cso'">
                      {{ item.level || 'CSO' }}
                    </span>
                  </div>
                </td>
                <td>
                  <div class="font-bold text-sm">{{ item.layanan || '-' }}</div>
                  <div class="text-xs text-muted">TL: {{ item.team_leader || 'Belum diatur' }}</div>
                  <div v-if="item.latest_mutation" class="mutasi-inline-pill" :title="item.latest_mutation.notes || ''">
                    Mutasi: {{ item.latest_mutation.from_jabatan || '-' }} &rarr; {{ item.latest_mutation.to_jabatan || '-' }}
                  </div>
                </td>
                <td><strong>{{ item.hak_cuti }}</strong> Hr</td>
                <td><span class="text-purple font-bold">{{ item.cuti_diambil }}</span> Hr</td>
                <td>
                  <span class="sisa-cuti-number" :class="item.eligible_cuti === false || item.sisa_cuti <= 2 ? 'text-red' : 'text-green'">
                    {{ item.sisa_cuti }}
                  </span> Hr
                </td>
                <td>
                  <div class="flex-col-gap-4">
                    <span
                      v-if="item.is_resigned"
                      class="status-chip chip-resigned"
                    >
                      RESIGN (Mulai {{ item.resign_effective_label || '-' }})
                    </span>
                    <span
                      v-else
                      class="status-chip"
                      :class="item.eligible_cuti === false ? 'chip-belum-layak' : (item.sisa_cuti <= 2 ? 'chip-hampir-habis' : 'chip-aman')"
                    >
                      {{ item.eligible_cuti === false ? '✕ BELUM 1 TAHUN (HAK 0)' : (item.sisa_cuti <= 2 ? '⚠️ CUTI HAMPIR HABIS' : '✓ SISA CUTI AMAN') }}
                    </span>
                  </div>
                </td>
                <td v-if="isDcOrAdmin" style="text-align: right;">
                  <button
                    type="button"
                    class="btn-table-action btn-act-re-switch"
                    @click="openProfileModal(item, 'profil')"
                    title="Lihat & Edit Profil Operasional, History Layanan, dan History Jadwal Naker"
                  >
                    Profil &amp; Riwayat
                  </button>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <!-- Pagination Controls -->
        <div v-if="totalPages > 1" class="pagination-footer">
          <span class="page-meta-text">Halaman <strong>{{ currentPage }}</strong> dari {{ totalPages }} ({{ totalRecords }} total naker)</span>
          <div class="page-btn-group">
            <button
              class="btn-page"
              :disabled="currentPage <= 1"
              @click="currentPage--; fetchRekap();"
            >
              &larr; Sebelumnya
            </button>
            <button
              class="btn-page"
              :disabled="currentPage >= totalPages"
              @click="currentPage++; fetchRekap();"
            >
              Selanjutnya &rarr;
            </button>
          </div>
        </div>
      </div>
    </section>

    <!-- ═══════════════════════════════════════════════════
         TAB 2: REKAP BULANAN (JAN - DES & MONITORING PENGAJUAN + EVIDENCE)
    ════════════════════════════════════════════════════ -->
    <section v-if="isDcOrAdmin && activeTab === 'rekap_bulan'" class="dc-tab-body">
      <div class="rekap-submenu-bar">
        <button
          type="button"
          class="rekap-submenu-btn"
          :class="{ active: rekapSubMenu === 'bulanan' }"
          @click="setRekapSubMenu('bulanan')"
        >
          <span>Rekap Per Bulan (JAN&ndash;DES)</span>
          <span class="subtab-count-pill">{{ totalRecords }}</span>
        </button>
        <button
          type="button"
          class="rekap-submenu-btn"
          :class="{ active: rekapSubMenu === 'monitoring' }"
          @click="setRekapSubMenu('monitoring')"
        >
          <span>Monitoring Pengajuan &amp; Evidence</span>
          <span class="subtab-count-pill">{{ rekapMonCounts.all }}</span>
          <span v-if="rekapMonCounts.with_evidence > 0" class="subtab-ev-pill">
            {{ rekapMonCounts.with_evidence }} Evidence
          </span>
        </button>
      </div>

      <div v-if="rekapSubMenu === 'bulanan'" class="section-card card">
        <div class="section-card-header flex-between flex-wrap gap-12">
          <div>
            <h3 class="section-heading">Rekap Pengambilan Cuti Per Bulan ({{ rekapTahun }})</h3>
          </div>
          <div class="flex-align-center gap-8 flex-wrap">
            <div class="table-counter-text">Total: <strong>{{ totalRecords }}</strong> naker</div>
            <button
              type="button"
              class="btn-export-excel"
              @click="exportRekapExcel"
              :disabled="exportingExcel"
              title="Unduh rekap bulanan JAN-DES ke Excel (.xlsx)"
            >
              <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
              <span>{{ exportingExcel ? 'Mengekspor...' : 'Ekspor Rekap .xlsx' }}</span>
            </button>
          </div>
        </div>

        <!-- Toolbar -->
        <div class="dc-toolbar-wrap">
          <div v-if="isDcOrAdmin" class="dc-search-box">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#64748b" stroke-width="2.2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
            <input
              v-model="filterNama"
              @input="currentPage = 1; fetchRekap();"
              type="text"
              placeholder="Cari nama naker..."
              class="dc-pill-input"
            />
            <button v-if="filterNama" @click="filterNama=''; currentPage=1; fetchRekap();" class="btn-clear-search">&times;</button>
          </div>

          <div class="dc-filter-select-group">
            <label class="filter-label">TAHUN:</label>
            <select
              v-model.number="rekapTahun"
              @change="currentPage = 1; fetchRekap();"
              class="dc-pill-select small-select"
            >
              <option v-for="yr in rekapYearOptions" :key="yr" :value="yr">{{ yr }}</option>
            </select>
          </div>

          <div v-if="isDcOrAdmin" class="dc-filter-select-group">
            <label class="filter-label">LAYANAN:</label>
            <select
              v-model="filterLayanan"
              @change="currentPage = 1; fetchRekap();"
              class="dc-pill-select"
            >
              <option value="">Semua Layanan</option>
              <option v-for="lay in layanansList" :key="lay" :value="lay">{{ lay }}</option>
            </select>
          </div>

          <div v-if="isDcOrAdmin" class="dc-per-page-group">
            <select
              v-model="perPage"
              @change="currentPage = 1; fetchRekap();"
              class="dc-pill-select small-select"
            >
              <option :value="10">10 / hal</option>
              <option :value="15">15 / hal</option>
              <option :value="25">25 / hal</option>
              <option :value="50">50 / hal</option>
              <option :value="500">Semua</option>
            </select>
          </div>
        </div>

        <div class="table-container">
          <table class="saas-table table-monthly">
            <thead>
              <tr>
                <th style="width: 45px;">NO</th>
                <th style="min-width: 210px;">NAMA NAKER &amp; LAYANAN</th>
                <th v-for="m in monthKeys" :key="m" class="th-month" :class="{ 'current-month': m === currentMonthKey && rekapTahun === currentYearDefault }">
                  {{ m }}
                </th>
                <th>HAK</th>
                <th>CTD</th>
                <th>TOTAL</th>
                <th>SISA</th>
              </tr>
            </thead>
            <tbody>
              <tr v-if="loading">
                <td :colspan="monthKeys.length + 6" class="text-center py-24 text-muted">Memuat rekap bulanan...</td>
              </tr>
              <tr v-else-if="nakerList.length === 0">
                <td :colspan="monthKeys.length + 6" class="text-center py-24 text-muted">Tidak ada data naker pada filter ini.</td>
              </tr>
              <tr v-else v-for="(naker, idx) in nakerList" :key="naker.id || naker.nama">
                <td>{{ (currentPage - 1) * perPage + idx + 1 }}</td>
                <td>
                  <strong>{{ naker.nama }}</strong>
                  <div class="text-xs text-muted">{{ naker.layanan || '-' }} <span v-if="naker.team_leader">&bull; TL: {{ naker.team_leader }}</span></div>
                </td>
                <td v-for="m in monthKeys" :key="m" class="td-month-val" :class="{ 'has-val': (naker.monthly_usage?.[m] || 0) > 0 }">
                  {{ naker.monthly_usage?.[m] || 0 }}
                </td>
                <td class="font-bold">{{ naker.hak_cuti }}</td>
                <td class="font-bold text-rose">{{ naker.total_ctd || 0 }}</td>
                <td class="font-bold text-purple">{{ naker.cuti_diambil }}</td>
                <td class="font-bold" :class="naker.sisa_cuti <= 2 ? 'text-red' : 'text-green'">{{ naker.sisa_cuti }}</td>
              </tr>
            </tbody>
          </table>
        </div>

        <div v-if="totalPages > 1" class="pagination-footer">
          <span class="page-meta-text">Halaman <strong>{{ currentPage }}</strong> dari {{ totalPages }} ({{ totalRecords }} total naker)</span>
          <div class="page-btn-group">
            <button class="btn-page" :disabled="currentPage <= 1" @click="currentPage--; fetchRekap();">
              &larr; Sebelumnya
            </button>
            <button class="btn-page" :disabled="currentPage >= totalPages" @click="currentPage++; fetchRekap();">
              Selanjutnya &rarr;
            </button>
          </div>
        </div>
      </div>

      <!-- SUB-MENU 2 REKAP BULANAN: MONITORING PENGAJUAN MASUK & EVIDENCE PDF / GAMBAR -->
      <div v-else class="section-card card">
        <div class="section-card-header flex-between flex-wrap gap-12">
          <div>
            <h3 class="section-heading">Monitoring Pengajuan Masuk &amp; Evidence</h3>
          </div>
          <div class="flex-align-center gap-8 flex-wrap">
            <div class="table-counter-text">Total: <strong>{{ rekapMonTotalRecords }}</strong> pengajuan</div>
            <button
              type="button"
              class="btn-outline-theme"
              :disabled="loadingRekapMonitoring"
              @click="fetchRekapMonitoringRequests()"
            >
              {{ loadingRekapMonitoring ? 'Memuat...' : 'Refresh Data' }}
            </button>
          </div>
        </div>

        <div class="approval-status-bar">
          <button
            type="button"
            class="approval-status-pill"
            :class="{ active: rekapMonStatus === '' }"
            @click="rekapMonStatus = ''; rekapMonPage = 1; fetchRekapMonitoringRequests();"
          >
            <span>Semua Status</span>
            <span class="status-pill-badge badge-all">{{ rekapMonCounts.all }}</span>
          </button>

          <button
            type="button"
            class="approval-status-pill"
            :class="{ active: rekapMonStatus === 'PENDING' }"
            @click="rekapMonStatus = 'PENDING'; rekapMonPage = 1; fetchRekapMonitoringRequests();"
          >
            <span class="status-indicator-dot dot-pending"></span>
            <span>Menunggu DC</span>
            <span class="status-pill-badge badge-pending">{{ rekapMonCounts.pending }}</span>
          </button>

          <button
            type="button"
            class="approval-status-pill"
            :class="{ active: rekapMonStatus === 'APPROVED_SESUAI' }"
            @click="rekapMonStatus = 'APPROVED_SESUAI'; rekapMonPage = 1; fetchRekapMonitoringRequests();"
          >
            <span class="status-indicator-dot dot-approved"></span>
            <span>Disetujui Sesuai</span>
            <span class="status-pill-badge badge-approved">{{ rekapMonCounts.approved_sesuai }}</span>
          </button>

          <button
            type="button"
            class="approval-status-pill"
            :class="{ active: rekapMonStatus === 'APPROVED_SWITCH' }"
            @click="rekapMonStatus = 'APPROVED_SWITCH'; rekapMonPage = 1; fetchRekapMonitoringRequests();"
          >
            <span class="status-indicator-dot dot-switch"></span>
            <span>Disetujui Switch</span>
            <span class="status-pill-badge badge-switch">{{ rekapMonCounts.approved_switch }}</span>
          </button>

          <button
            type="button"
            class="approval-status-pill"
            :class="{ active: rekapMonStatus === 'REJECTED' }"
            @click="rekapMonStatus = 'REJECTED'; rekapMonPage = 1; fetchRekapMonitoringRequests();"
          >
            <span class="status-indicator-dot dot-rejected"></span>
            <span>Ditolak</span>
            <span class="status-pill-badge badge-rejected">{{ rekapMonCounts.rejected }}</span>
          </button>

          <button
            type="button"
            class="approval-status-pill"
            :class="{ active: rekapMonStatus === 'CANCELLED' }"
            @click="rekapMonStatus = 'CANCELLED'; rekapMonPage = 1; fetchRekapMonitoringRequests();"
          >
            <span class="status-indicator-dot dot-cancelled"></span>
            <span>Dibatalkan</span>
            <span class="status-pill-badge badge-cancelled">{{ rekapMonCounts.cancelled || 0 }}</span>
          </button>

          <button
            type="button"
            class="approval-status-pill ml-auto"
            :class="{ active: rekapMonEvidence === '1' }"
            @click="rekapMonEvidence = rekapMonEvidence === '1' ? '' : '1'; rekapMonPage = 1; fetchRekapMonitoringRequests();"
          >
            <span>Ada Evidence</span>
            <span class="status-pill-badge badge-ev">{{ rekapMonCounts.with_evidence || 0 }}</span>
          </button>
        </div>

        <div class="dc-toolbar-wrap">
          <div class="dc-search-box">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#64748b" stroke-width="2.2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
            <input
              v-model="rekapMonSearch"
              @input="rekapMonPage = 1; fetchRekapMonitoringRequests();"
              type="text"
              placeholder="Cari nama naker, alasan, nama file evidence..."
              class="dc-pill-input"
            />
            <button v-if="rekapMonSearch" type="button" @click="rekapMonSearch=''; rekapMonPage=1; fetchRekapMonitoringRequests();" class="btn-clear-search">&times;</button>
          </div>

          <div class="dc-filter-select-group">
            <label class="filter-label">TAHUN:</label>
            <select
              v-model="rekapMonTahun"
              @change="rekapMonPage = 1; fetchRekapMonitoringRequests();"
              class="dc-pill-select small-select"
            >
              <option value="">Semua Tahun</option>
              <option v-for="yr in rekapYearOptions" :key="'mon-yr-' + yr" :value="yr">{{ yr }}</option>
            </select>
          </div>

          <div class="dc-filter-select-group">
            <label class="filter-label">BULAN:</label>
            <select
              v-model="rekapMonBulan"
              @change="rekapMonPage = 1; fetchRekapMonitoringRequests();"
              class="dc-pill-select small-select"
            >
              <option value="">Semua Bulan</option>
              <option :value="1">Januari</option>
              <option :value="2">Februari</option>
              <option :value="3">Maret</option>
              <option :value="4">April</option>
              <option :value="5">Mei</option>
              <option :value="6">Juni</option>
              <option :value="7">Juli</option>
              <option :value="8">Agustus</option>
              <option :value="9">September</option>
              <option :value="10">Oktober</option>
              <option :value="11">November</option>
              <option :value="12">Desember</option>
            </select>
          </div>

          <div class="dc-filter-select-group">
            <label class="filter-label">TIPE:</label>
            <select
              v-model="rekapMonType"
              @change="rekapMonPage = 1; fetchRekapMonitoringRequests();"
              class="dc-pill-select"
            >
              <option value="">Semua Pengajuan</option>
              <option value="CUTI_ALL">Semua Cuti &amp; CTSK + CTD</option>
              <option value="CUTI_TAHUNAN">Cuti Tahunan</option>
              <option value="CTSK">CTSK (Menikah &amp; Melahirkan)</option>
              <option value="CTSK_MENIKAH">CTSK Menikah</option>
              <option value="CTSK_MELAHIRKAN">CTSK Melahirkan</option>
              <option value="CTD">CTD (Mendadak)</option>
              <option value="REQ_OFF">Request OFF</option>
            </select>
          </div>

          <div class="dc-filter-select-group">
            <label class="filter-label">EVIDENCE:</label>
            <select
              v-model="rekapMonEvidence"
              @change="rekapMonPage = 1; fetchRekapMonitoringRequests();"
              class="dc-pill-select small-select"
            >
              <option value="">Semua</option>
              <option value="1">Ada Evidence</option>
              <option value="0">Tanpa Evidence</option>
            </select>
          </div>

          <div class="dc-filter-select-group">
            <label class="filter-label">LAYANAN:</label>
            <select
              v-model="rekapMonLayanan"
              @change="rekapMonPage = 1; fetchRekapMonitoringRequests();"
              class="dc-pill-select"
            >
              <option value="">Semua Layanan</option>
              <option v-for="lay in layanansList" :key="'mon-lay-' + lay" :value="lay">{{ lay }}</option>
            </select>
          </div>

          <div class="dc-per-page-group">
            <select
              v-model.number="rekapMonPerPage"
              @change="rekapMonPage = 1; fetchRekapMonitoringRequests();"
              class="dc-pill-select small-select"
            >
              <option :value="15">15 / hal</option>
              <option :value="30">30 / hal</option>
              <option :value="50">50 / hal</option>
              <option :value="100">100 / hal</option>
            </select>
          </div>
        </div>

        <div class="table-container">
          <table class="saas-table table-approval-list">
            <thead>
              <tr>
                <th style="width: 45px;">NO</th>
                <th style="min-width: 185px;">NAMA NAKER &amp; LAYANAN</th>
                <th style="min-width: 130px;">TIPE</th>
                <th style="min-width: 165px;">TANGGAL &amp; DURASI</th>
                <th style="min-width: 190px;">ALASAN &amp; VALIDATOR</th>
                <th style="min-width: 140px;">STATUS</th>
                <th style="min-width: 245px;">EVIDENCE (PDF / GAMBAR)</th>
              </tr>
            </thead>
            <tbody>
              <tr v-if="loadingRekapMonitoring">
                <td colspan="7" class="text-center py-24 text-muted">Memuat data monitoring pengajuan &amp; evidence...</td>
              </tr>
              <tr v-else-if="rekapMonitoringList.length === 0">
                <td colspan="7" class="text-center py-24 text-muted">Tidak ada pengajuan atau evidence yang sesuai dengan filter ini.</td>
              </tr>
              <tr
                v-else
                v-for="(req, idx) in rekapMonitoringList"
                :key="'mon-req-' + req.id"
                class="clickable-req-row"
                @click="openRequestDetail(req)"
              >
                <td>{{ (rekapMonPage - 1) * rekapMonPerPage + idx + 1 }}</td>
                <td>
                  <strong class="text-slate">{{ req.nama }}</strong>
                  <div class="text-xs text-muted">{{ req.layanan || '-' }}</div>
                  <div class="text-xs text-muted">Req #{{ req.id }} &bull; {{ formatDate(req.created_at) }}</div>
                </td>
                <td>
                  <span
                    class="cell-pill"
                    :class="getRequestTypePillClass(req.request_type)"
                    style="height: 24px; padding: 0 9px; width: auto;"
                  >
                    {{ getRequestTypeLabel(req.request_type, true) }}
                  </span>
                </td>
                <td>
                  <div class="text-xs font-bold text-slate">{{ formatRequestDates(req) }}</div>
                  <div v-if="req.status === 'APPROVED_SWITCH' && req.dates_approved?.length" class="text-xs text-blue font-bold mt-4">
                    Disetujui: {{ req.dates_approved.join(', ') }}
                  </div>
                  <div class="text-xs text-muted mt-4">Durasi: <strong>{{ req.total_days }} Hari</strong></div>
                </td>
                <td>
                  <div class="reason-cell-preview" :title="req.alasan">{{ req.alasan || '-' }}</div>
                  <div v-if="req.switch_notes" class="switch-note-preview" :title="req.switch_notes">
                    <em>DC:</em> {{ req.switch_notes }}
                  </div>
                  <div v-if="req.approver?.name" class="text-xs text-muted mt-4">Validator: {{ req.approver.name }}</div>
                </td>
                <td>
                  <div class="flex-col-gap-4">
                    <span class="theme-status-chip" :class="(req.status || 'PENDING').toLowerCase()">
                      {{ getReqStatusLabel(req.status) }}
                    </span>
                    <span v-if="req.company_approved" class="theme-status-chip actual-chip">ACTUAL PERUSAHAAN</span>
                  </div>
                </td>
                <td>
                  <div v-if="req.has_evidence" class="ev-repo-cell">
                    <img
                      v-if="req.evidence_kind === 'image'"
                      :src="getRequestEvidenceUrl(req.id)"
                      alt="Evidence"
                      class="ev-thumb-mini"
                      @click.stop="openEvidencePreview(req)"
                      title="Klik untuk memperbesar gambar evidence"
                    />
                    <div
                      v-else
                      class="ev-pdf-icon-box"
                      @click.stop="openEvidencePreview(req)"
                      title="Klik untuk melihat PDF evidence"
                    >
                      PDF
                    </div>
                    <div class="ev-repo-meta">
                      <div class="ev-repo-name" :title="req.evidence_original_name">{{ req.evidence_original_name || 'evidence' }}</div>
                      <div class="ev-repo-sub">
                        <span>{{ formatFileBytes(req.evidence_size) }}</span>
                        <span v-if="getCompressionBadgeText(req)" class="ev-comp-badge" :class="req.evidence_kind === 'pdf' ? 'is-pdf' : 'is-img'">
                          {{ getCompressionBadgeText(req) }}
                        </span>
                      </div>
                      <div class="ev-repo-actions">
                        <button type="button" class="btn-ev-mini is-view" @click.stop="openEvidencePreview(req)">
                          Lihat
                        </button>
                        <a
                          :href="getRequestEvidenceUrl(req.id, true)"
                          target="_blank"
                          rel="noopener"
                          class="btn-ev-mini is-dl"
                          @click.stop
                        >
                          Unduh
                        </a>
                      </div>
                    </div>
                  </div>
                  <span v-else class="ev-empty-tag">Tanpa Evidence</span>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <div v-if="rekapMonTotalPages > 1" class="pagination-footer">
          <span class="page-meta-text">Halaman <strong>{{ rekapMonPage }}</strong> dari {{ rekapMonTotalPages }} ({{ rekapMonTotalRecords }} total pengajuan)</span>
          <div class="page-btn-group">
            <button class="btn-page" :disabled="rekapMonPage <= 1" @click="rekapMonPage--; fetchRekapMonitoringRequests();">
              &larr; Sebelumnya
            </button>
            <button class="btn-page" :disabled="rekapMonPage >= rekapMonTotalPages" @click="rekapMonPage++; fetchRekapMonitoringRequests();">
              Selanjutnya &rarr;
            </button>
          </div>
        </div>
      </div>
    </section>

    <!-- ═══════════════════════════════════════════════════
         TAB 3: FORM PENGAJUAN CUTI & REQ OFF (Alur 1)
    ════════════════════════════════════════════════════ -->
    <section v-if="activeTab === 'input_request'" class="dc-tab-body">
      <div class="section-card card form-card-wrap">
        <div class="form-header-box compact">
          <div class="form-icon-circle clean-svg-badge">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect>
              <line x1="16" y1="2" x2="16" y2="6"></line>
              <line x1="8" y1="2" x2="8" y2="6"></line>
              <line x1="3" y1="10" x2="21" y2="10"></line>
            </svg>
          </div>
          <div class="form-head-meta">
            <h3 class="section-heading">Pengajuan Cuti &amp; Request OFF</h3>
            <p class="section-subheading">
              Periode target <strong>{{ submissionPeriod.label }}</strong> ({{ submissionPeriod.start_date }} s/d {{ submissionPeriod.end_date }})<template v-if="activeReqNakerStats"> &bull; Acuan: <strong>{{ activeLabulPeriodLabel }}</strong></template>
            </p>
          </div>
        </div>

        <form @submit.prevent="submitCutiRequest" class="dc-form-grid">
          <!-- Status Buka-Tutup Pengajuan (Ringkas) -->
          <div
            class="req-period-banner span-2"
            :class="submissionPeriod.window_is_open === false ? 'is-closed' : 'is-open'"
          >
            <div class="req-period-badge" :class="submissionPeriod.window_is_open === false ? 'is-closed' : 'is-open'">
              <span class="status-dot"></span>
              {{ submissionPeriod.window_is_open === false ? 'Ditutup' : 'Dibuka' }}
            </div>
            <div class="req-period-text">
              <template v-if="submissionPeriod.window_is_open === false">
                <strong>{{ submissionPeriod.window_mode === 'CLOSED' ? 'Ditutup sementara oleh Desk Control.' : `Dibuka setiap tanggal ${submissionPeriod.window_start_day || 5} s/d ${submissionPeriod.window_end_day || 10} WIB.` }}</strong>
                <span class="req-period-note"> Hari ini tanggal {{ submissionPeriod.current_day_wib }} WIB.</span>
              </template>
              <template v-else>
                <span>
                  {{ submissionPeriod.window_mode === 'OPEN'
                    ? `Dibuka manual oleh DC (standar Tgl ${submissionPeriod.window_start_day || 5}–${submissionPeriod.window_end_day || 10})`
                    : `Jadwal Tgl ${submissionPeriod.window_start_day || 5}–${submissionPeriod.window_end_day || 10} WIB` }}
                </span>
                <span v-if="hasAnyCtskSelected" class="ctsk-inline-tag">&bull; CTSK fleksibel lintas bulan</span>
              </template>
            </div>
            <div v-if="isDcOrAdmin" class="req-period-dc-actions">
              <button
                v-if="submissionPeriod.window_is_open === false"
                type="button"
                class="req-dc-win-btn btn-open-now"
                :disabled="togglingSubmissionWindow"
                @click="quickSetWindowMode('OPEN')"
              >
                {{ togglingSubmissionWindow ? '...' : 'Buka Pengajuan' }}
              </button>
              <button
                v-else-if="submissionPeriod.window_mode !== 'SCHEDULED'"
                type="button"
                class="req-dc-win-btn btn-sched-now"
                :disabled="togglingSubmissionWindow"
                @click="quickSetWindowMode('SCHEDULED')"
              >
                Ikut Tgl {{ submissionPeriod.window_start_day }}–{{ submissionPeriod.window_end_day }}
              </button>
              <button
                v-else
                type="button"
                class="req-dc-win-btn btn-close-now"
                :disabled="togglingSubmissionWindow"
                @click="quickSetWindowMode('CLOSED')"
              >
                Tutup
              </button>
              <button
                type="button"
                class="req-dc-win-btn btn-goto-setting"
                @click="handleTabChange('cuti_settings')"
              >
                Atur Jadwal
              </button>
            </div>
          </div>

          <fieldset :disabled="submissionPeriod.window_is_open === false" class="req-fieldset-contents">

          <!-- Pilih Naker -->
          <div class="form-group span-2">
            <label class="theme-form-label">Nama Naker <span class="text-red">*</span></label>
            <template v-if="isDcOrAdmin">
              <select
                v-model="reqForm.nama"
                @change="onNakerSelectForReq"
                class="theme-form-input"
                required
              >
                <option value="">-- Pilih Nama Naker --</option>
                <option v-for="u in submissionNakerOptions" :key="u.nama" :value="u.nama">
                  {{ u.nama }} ({{ u.layanan || 'CSO' }} &bull; Sisa: {{ u.sisa_cuti }} hr)
                </option>
              </select>
            </template>
            <template v-else>
              <div class="locked-naker-box">
                <strong>{{ reqForm.nama || auth.user?.name }}</strong>
                <span class="locked-naker-badge">{{ reqForm.layanan || activeReqNakerStats?.layanan || 'Akun Anda' }}</span>
              </div>
            </template>
          </div>

          <!-- Ringkasan Naker (Satu Sumber Tanpa Duplikasi) -->
          <div v-if="activeReqNakerStats" class="naker-stats-banner span-2">
            <div class="ns-col">
              <span class="ns-lbl">Layanan</span>
              <span class="ns-val">{{ activeReqNakerStats.layanan || reqForm.layanan || '-' }}</span>
            </div>
            <div class="ns-col">
              <span class="ns-lbl">Sisa Cuti {{ submissionPeriod.year }}</span>
              <span class="ns-val" :class="activeReqNakerStats.sisa_cuti <= 2 ? 'text-red' : 'text-green'">
                {{ activeReqNakerStats.sisa_cuti }} / {{ activeReqNakerStats.hak_cuti ?? 12 }} Hari
              </span>
            </div>
            <div class="ns-col" :title="`Acuan performa: ${activeLabulPeriodLabel}`">
              <span class="ns-lbl">Kehadiran</span>
              <span class="ns-val" :class="activeKehadiranPct >= 100 ? 'text-green' : 'text-red'">{{ activeKehadiranPct }}%</span>
            </div>
            <div class="ns-col" :title="`Acuan ketepatan hadir: ${activeLabulPeriodLabel}`">
              <span class="ns-lbl">Ketepatan</span>
              <span class="ns-val" :class="activeKetepatanPct >= 100 ? 'text-green' : 'text-red'">{{ activeKetepatanPct }}%</span>
            </div>
            <div
              class="ns-col"
              :title="dailyQuotaState.rule_label || `Batas maksimal cuti harian layanan ${dailyQuotaState.layanan || 'ini'}`"
            >
              <span class="ns-lbl">Batas Cuti Harian</span>
              <span class="ns-val text-blue">
                {{ dailyQuotaState.is_unlimited ? 'Tanpa Batas' : `${dailyQuotaState.max_daily_cuti || 1} Orang/Hari` }}
              </span>
            </div>
          </div>

          <div v-if="!isReqNakerAttendanceFull" class="rule-ineligible-alert span-2">
            <strong>Parameter Kehadiran / Ketepatan Hadir belum 100%</strong>
            <span>
              (Kehadiran {{ activeKehadiranPct }}% &bull; Ketepatan {{ activeKetepatanPct }}% &bull; {{ activeLabulPeriodLabel }}) &mdash;
              tidak dapat mengajukan <strong>Request OFF</strong>, hanya dapat mengambil <strong>Cuti Tahunan</strong><template v-if="!isReqNakerEligibleForCuti"> (syarat masa kerja {{ cutiRules.min_tenure_months }} bulan tetap berlaku)</template>.
            </span>
          </div>

          <div v-if="!isReqNakerEligibleForCuti" class="rule-ineligible-alert span-2">
            <strong>Belum memenuhi masa kerja {{ cutiRules.min_tenure_months }} bulan</strong> —
            <span>
              {{ (cutiRules.allow_req_off_below_tenure && isReqNakerAttendanceFull) ? 'hanya dapat mengajukan Request OFF.' : 'pengajuan dikunci oleh Desk Control.' }}
            </span>
          </div>

          <!-- Daftar Permohonan Multi-Tipe -->
          <div class="form-group span-2">
            <div class="req-items-stack">
              <div
                v-for="(item, itemIdx) in reqForm.items"
                :key="item.id"
                class="gform-req-item-card"
              >
                <div class="gform-req-item-head">
                  <div class="gform-req-item-title">
                    <span class="gform-req-num">Permohonan #{{ itemIdx + 1 }}</span>
                    <span class="gform-req-days-pill">{{ item.total_days || 0 }} Hari</span>
                  </div>
                  <button
                    v-if="reqForm.items.length > 1"
                    type="button"
                    class="gform-item-delete-btn"
                    @click="removeRequestTypeItem(itemIdx)"
                  >
                    Hapus
                  </button>
                </div>

                <div class="gform-req-item-controls">
                  <div class="form-group">
                    <label class="theme-form-label">Jenis Permohonan <span class="text-red">*</span></label>
                    <select
                      v-model="item.request_type"
                      @change="onItemTypeChange(item)"
                      class="theme-form-input"
                      required
                    >
                      <option
                        v-for="opt in REQUEST_TYPE_OPTIONS"
                        :key="item.id + '-opt-' + opt.value"
                        :value="opt.value"
                        :disabled="isTypeOptionDisabled(opt.value, item)"
                      >
                        {{ opt.label }}<template v-if="opt.value === 'REQ_OFF' && !isReqNakerAttendanceFull"> (Butuh 100% Hadir &amp; Tepat)</template><template v-else-if="opt.requiresTenure && !isReqNakerEligibleForCuti"> (Min. {{ cutiRules.min_tenure_months }} Bln)</template><template v-else-if="opt.value === 'REQ_OFF' && !isReqNakerEligibleForReqOff"> (Min. {{ cutiRules.min_tenure_months }} Bln)</template><template v-else-if="isTypeUsedElsewhere(opt.value, item)"> (Sudah dipilih)</template>
                      </option>
                    </select>
                  </div>
                </div>

                <div
                  v-if="item.request_type === 'CUTI_TAHUNAN' && fullDatesInPeriod.length > 0"
                  class="full-dates-quota-hint"
                >
                  <span class="full-dates-title">
                    ⛔ Tanggal Penuh di {{ dailyQuotaState.layanan || 'Layanan Ini' }} (Batas maksimal terlampaui — tidak dapat diambil):
                  </span>
                  <div class="full-dates-pills">
                    <span
                      v-for="fd in fullDatesInPeriod"
                      :key="item.id + '-full-' + fd.date"
                      class="full-date-pill"
                    >
                      Tgl {{ fd.day }} ({{ fd.used }}/{{ fd.max }})
                    </span>
                  </div>
                </div>

                <!-- REQ OFF & CUTI TAHUNAN: 2 Slot Tanggal ala GForm DC -->
                <div v-if="!isCtskType(item.request_type)" class="gform-item-dates-area">
                  <div class="gform-slots-grid">
                    <div
                      v-for="(slotVal, sIdx) in item.date_slots"
                      :key="item.id + '-slot-' + sIdx"
                      class="gform-slot-card"
                    >
                      <div class="gform-slot-head">
                        <label class="gform-slot-label">
                          {{ getDateSlotTitle(item.request_type, sIdx) }}
                          <span v-if="sIdx === 0" class="text-red">*</span>
                          <span v-else class="gform-opt-badge">(Opsional)</span>
                        </label>
                        <button
                          v-if="slotVal"
                          type="button"
                          class="gform-slot-remove"
                          @click="clearOrRemoveDateSlot(item, sIdx)"
                          title="Kosongkan tanggal"
                        >
                          &times;
                        </button>
                      </div>
                      <input
                        v-model="item.date_slots[sIdx]"
                        @change="checkSlotQuotaOnChange(item, sIdx)"
                        type="date"
                        :min="submissionPeriod.start_date"
                        :max="submissionPeriod.end_date"
                        class="theme-form-input"
                      />
                      <div
                        v-if="item.request_type === 'CUTI_TAHUNAN' && getDateQuotaInfo(item.date_slots[sIdx])"
                        class="slot-quota-chip"
                        :class="getDateQuotaInfo(item.date_slots[sIdx]).is_full ? 'is-full' : 'is-avail'"
                      >
                        {{ getQuotaChipText(getDateQuotaInfo(item.date_slots[sIdx])) }}
                      </div>
                    </div>
                  </div>

                  <div v-if="getFilledSlots(item).length > 0" class="gform-slots-footer">
                    <button
                      type="button"
                      class="gform-clear-btn"
                      @click="resetItemDateSlots(item)"
                    >
                      Reset Tanggal
                    </button>
                    <span v-if="hasDuplicateSlots(item)" class="gform-dup-warn">
                      Tanggal ganda dihitung 1 hari.
                    </span>
                  </div>
                </div>

                <!-- CTSK MENIKAH (Maks 5 Hari) & CTSK MELAHIRKAN (Maks 90 Hari): Rentang Tanggal -->
                <div v-else class="gform-range-grid">
                  <div class="form-group">
                    <label class="theme-form-label">Tanggal Mulai <span class="text-red">*</span></label>
                    <input
                      v-model="item.start_date"
                      @change="checkRangeQuotaOnChange(item)"
                      type="date"
                      class="theme-form-input"
                      required
                    />
                  </div>
                  <div class="form-group">
                    <label class="theme-form-label">
                      Tanggal Selesai <span class="text-red">*</span>
                      <small class="range-max-badge">(Maks. {{ getMaxDaysForType(item.request_type) }} Hari)</small>
                    </label>
                    <input
                      v-model="item.end_date"
                      @change="checkRangeQuotaOnChange(item)"
                      type="date"
                      :min="item.start_date || null"
                      :max="getCtskMaxEndDate(item)"
                      class="theme-form-input"
                      required
                    />
                  </div>
                </div>

                <!-- UPLOAD EVIDENCE WAJIB UNTUK CUTI TAHUNAN & CTSK (MENIKAH / MELAHIRKAN) -->
                <div v-if="requiresEvidenceForType(item.request_type)" class="ev-upload-box">
                  <div class="ev-upload-head">
                    <label class="theme-form-label" style="margin: 0;">
                      {{ getEvidenceFieldLabel(item.request_type) }} <span class="text-red">*</span>
                    </label>
                    <span class="ev-tiny-chip">PDF / JPG / PNG / WEBP</span>
                  </div>

                  <div v-if="!item.evidence_file" class="ev-picker-row">
                    <label class="ev-picker-btn">
                      <span>Pilih File Evidence (PDF / Gambar)</span>
                      <input
                        type="file"
                        accept=".pdf,application/pdf,image/jpeg,image/png,image/webp"
                        class="ev-hidden-input"
                        @change="onItemEvidenceSelected(item, $event)"
                      />
                    </label>
                  </div>

                  <div v-else class="ev-selected-card">
                    <img
                      v-if="item.evidence_kind === 'image' && item.evidence_preview_url"
                      :src="item.evidence_preview_url"
                      alt="Preview Evidence"
                      class="ev-thumb-mini"
                      @click="openLocalImagePreview(item.evidence_name, item.evidence_preview_url, item.evidence_size)"
                      title="Klik untuk cek gambar"
                    />
                    <div v-else class="ev-pdf-icon-box">PDF</div>

                    <div class="ev-selected-meta">
                      <div class="ev-repo-name" :title="item.evidence_name">{{ item.evidence_name }}</div>
                      <div class="ev-repo-sub">
                        <span>{{ formatFileBytes(item.evidence_size) }}</span>
                        <span class="ev-comp-badge" :class="item.evidence_kind === 'pdf' ? 'is-pdf' : 'is-img'">
                          {{ item.evidence_kind === 'pdf' ? 'PDF' : 'Gambar' }}
                        </span>
                      </div>
                    </div>

                    <div class="ev-selected-actions">
                      <label class="btn-ev-mini is-view" style="cursor: pointer;">
                        Ganti
                        <input
                          type="file"
                          accept=".pdf,application/pdf,image/jpeg,image/png,image/webp"
                          class="ev-hidden-input"
                          @change="onItemEvidenceSelected(item, $event)"
                        />
                      </label>
                      <button type="button" class="btn-ev-mini is-del" @click="clearItemEvidence(item)">Hapus</button>
                    </div>
                  </div>
                </div>
              </div>
            </div>

            <div class="add-req-type-row">
              <button
                v-if="canAddMoreRequestTypes"
                type="button"
                class="btn-add-req-type"
                @click="addRequestTypeItem"
              >
                + Tambah Jenis Lain
              </button>

              <div class="req-total-summary-chip">
                <span class="tot-lbl">Total:</span>
                <strong>{{ reqTotalDurationDays }} Hari</strong>
                <template v-if="reqForm.items.length > 1">
                  <span class="tot-sep">&bull;</span>
                  <span
                    v-for="(it, bIdx) in reqForm.items"
                    :key="'brk-' + it.id"
                    class="dur-brk-chip"
                  >
                    {{ getRequestTypeLabel(it.request_type, true) }}: {{ it.total_days || 0 }} hr
                  </span>
                </template>
              </div>
            </div>
          </div>

          <div class="form-group span-2">
            <label class="theme-form-label">Alasan <span class="text-red">*</span></label>
            <textarea
              v-model="reqForm.alasan"
              rows="2"
              class="theme-form-input textarea-input"
              placeholder="Tulis alasan singkat pengajuan..."
              required
            ></textarea>
          </div>

          <div class="form-action-row span-2">
            <button
              type="submit"
              class="btn-primary-theme btn-submit-req"
              :disabled="submittingReq || hasBlockedTypeInForm || hasFullDailyQuotaInForm || submissionPeriod.window_is_open === false"
            >
              <span v-if="submissionPeriod.window_is_open === false">
                Pengajuan Ditutup (Tgl {{ submissionPeriod.window_start_day || 5 }}–{{ submissionPeriod.window_end_day || 10 }})
              </span>
              <span v-else-if="submittingReq">Mengirim...</span>
              <span v-else class="btn-submit-inner">
                Kirim Pengajuan<template v-if="reqTotalDurationDays > 0"> ({{ reqTotalDurationDays }} Hari)</template>
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round">
                  <line x1="5" y1="12" x2="19" y2="12"></line>
                  <polyline points="12 5 19 12 12 19"></polyline>
                </svg>
              </span>
            </button>
          </div>
          </fieldset>
        </form>
      </div>

      <!-- Riwayat Pengajuan Cuti & Request OFF Saya (Di menu Dashboard untuk Agent/TS) -->
      <div v-if="isDcOrAdmin" class="section-card card my-requests-card">
        <div class="section-card-header flex-between flex-wrap gap-12">
          <div>
            <h3 class="section-heading">Riwayat Pengajuan Cuti &amp; Request OFF Saya</h3>
          </div>
          <span class="table-counter-text">Total: <strong>{{ myRequestsList.length }}</strong> pengajuan</span>
        </div>

        <div v-if="loadingMyRequests" class="loading-box-mini">Memuat riwayat pengajuan Anda...</div>
        <div v-else-if="myRequestsList.length === 0" class="empty-box-mini">Belum ada riwayat pengajuan cuti atau request OFF atas nama akun Anda.</div>
        <div v-else class="table-responsive-wrap">
          <table class="saas-table">
            <thead>
              <tr>
                <th>TANGGAL DIAJUKAN</th>
                <th>TIPE</th>
                <th>JADWAL / DISETUJUI DC</th>
                <th>DURASI</th>
                <th>ALASAN &amp; CATATAN DC</th>
                <th>STATUS</th>
                <th style="text-align: right;">AKSI</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="req in myRequestsList"
                :key="'my-req-' + req.id"
                class="clickable-req-row"
                @click="openRequestDetail(req)"
              >
                <td>
                  <div class="font-bold text-sm">
                    {{ req.start_date === req.end_date ? req.start_date : `${req.start_date} s/d ${req.end_date}` }}
                  </div>
                  <div class="text-xs text-muted">Req #{{ req.id }}</div>
                </td>
                <td>
                  <span class="cell-pill" :class="getRequestTypePillClass(req.request_type)">
                    {{ getRequestTypeLabel(req.request_type, true) }}
                  </span>
                </td>
                <td>
                  <div class="text-xs font-bold">
                    {{ (req.dates_approved && req.dates_approved.length ? req.dates_approved : req.dates_requested || []).join(', ') || '-' }}
                  </div>
                </td>
                <td><strong>{{ req.total_days }} Hari</strong></td>
                <td>
                  <div class="reason-preview">{{ req.alasan || '-' }}</div>
                  <div v-if="req.switch_notes" class="text-xs text-muted mt-4">Catatan DC: {{ req.switch_notes }}</div>
                  <div v-if="req.has_evidence" class="mt-4">
                    <button type="button" class="btn-ev-inline" @click.stop="openEvidencePreview(req)">
                      {{ req.evidence_kind === 'pdf' ? 'Lihat Evidence PDF' : 'Lihat Evidence Gambar' }}
                      <span v-if="getCompressionBadgeText(req)" class="ev-inline-tag">{{ getCompressionBadgeText(req) }}</span>
                    </button>
                  </div>
                </td>
                <td>
                  <div class="flex-col-gap-4">
                    <span class="theme-status-chip" :class="(req.status || 'PENDING').toLowerCase()">
                      {{ getReqStatusLabel(req.status) }}
                    </span>
                    <span v-if="req.company_approved" class="theme-status-chip actual-chip">ACTUAL PERUSAHAAN</span>
                  </div>
                </td>
                <td style="text-align: right;">
                  <button
                    v-if="req.status === 'PENDING' || (isDcOrAdmin && (req.status === 'APPROVED_SESUAI' || req.status === 'APPROVED_SWITCH'))"
                    type="button"
                    class="btn-table-action btn-act-reject"
                    :disabled="submittingApproval"
                    @click.stop="cancelCutiRequest(req)"
                  >
                    Batalkan
                  </button>
                  <span v-else class="text-xs text-muted">-</span>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </section>

    <!-- ═══════════════════════════════════════════════════
         TAB 5: VALIDASI & APPROVAL DC (Alur 2 & 3)
    ════════════════════════════════════════════════════ -->
    <section v-if="isDcOrAdmin && activeTab === 'approval_dc'" class="dc-tab-body">
      <div class="section-card card">
        <div class="section-card-header flex-between flex-wrap gap-12">
          <div>
            <h3 class="section-heading">Validasi &amp; Approval Desk Control (DC)</h3>
          </div>

          <!-- Mode Tampilan Switcher: List / Tabel vs Kartu / Grid -->
          <div class="matrix-viewmode-toggle">
            <button
              class="view-mode-btn"
              :class="{ active: reqViewMode === 'list' }"
              @click="reqViewMode = 'list'"
              title="Tampilan Daftar Tabel (Rekomendasi untuk efisiensi review DC)"
            >
              <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><line x1="8" y1="6" x2="21" y2="6"/><line x1="8" y1="12" x2="21" y2="12"/><line x1="8" y1="18" x2="21" y2="18"/><line x1="3" y1="6" x2="3.01" y2="6"/><line x1="3" y1="12" x2="3.01" y2="12"/><line x1="3" y1="18" x2="3.01" y2="18"/></svg>
              <span>Mode List / Tabel</span>
            </button>
            <button
              class="view-mode-btn"
              :class="{ active: reqViewMode === 'grid' }"
              @click="reqViewMode = 'grid'"
              title="Tampilan Kartu / Grid Metrik"
            >
              <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/></svg>
              <span>Mode Kartu</span>
            </button>
          </div>
        </div>

        <!-- ─── 5.1 Status Filter Pills Bar ─── -->
        <div v-if="ctdPendingCount > 0" class="ctd-pending-alert-banner">
          <span>🚨 Terdapat <strong>{{ ctdPendingCount }} pengajuan CTD (Cuti Mendadak)</strong> dari agent yang menunggu validasi &amp; ACC DC.</span>
          <button type="button" class="btn-goto-ctd-val" @click="handleTabChange('input_ctd')">
            Validasi CTD Sekarang &rarr;
          </button>
        </div>

        <div class="approval-status-bar">
          <button
            class="approval-status-pill"
            :class="{ active: filterReqStatus === 'PENDING' }"
            @click="filterReqStatus = 'PENDING'; reqPage = 1; fetchRequests();"
          >
            <span class="status-indicator-dot dot-pending"></span>
            <span>Menunggu Validasi</span>
            <span class="status-pill-badge badge-pending">{{ reqStatusCounts.pending }}</span>
          </button>

          <button
            class="approval-status-pill"
            :class="{ active: filterReqStatus === 'APPROVED_SESUAI' }"
            @click="filterReqStatus = 'APPROVED_SESUAI'; reqPage = 1; fetchRequests();"
          >
            <span class="status-indicator-dot dot-approved"></span>
            <span>Disetujui Sesuai</span>
            <span class="status-pill-badge badge-approved">{{ reqStatusCounts.approved_sesuai }}</span>
          </button>

          <button
            class="approval-status-pill"
            :class="{ active: filterReqStatus === 'CANCELLED' }"
            @click="filterReqStatus = 'CANCELLED'; reqPage = 1; fetchRequests();"
          >
            <span class="status-indicator-dot dot-cancelled"></span>
            <span>Dibatalkan</span>
            <span class="status-pill-badge badge-cancelled">{{ reqStatusCounts.cancelled || 0 }}</span>
          </button>

          <button
            class="approval-status-pill"
            :class="{ active: filterReqStatus === '' }"
            @click="filterReqStatus = ''; reqPage = 1; fetchRequests();"
          >
            <span>Semua Riwayat</span>
            <span class="status-pill-badge badge-all">{{ reqStatusCounts.all }}</span>
          </button>
        </div>

        <!-- ─── 5.2 Filtering Toolbar ─── -->
        <div class="dc-toolbar-wrap approval-toolbar">
          <!-- Search Bar -->
          <div class="dc-search-box">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#64748b" stroke-width="2.2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
            <input
              v-model="filterReqSearch"
              @input="reqPage = 1; fetchRequests();"
              type="text"
              placeholder="Cari nama naker, alasan..."
              class="dc-pill-input"
            />
            <button v-if="filterReqSearch" @click="filterReqSearch=''; reqPage=1; fetchRequests();" class="btn-clear-search">&times;</button>
          </div>

          <!-- Filter Layanan -->
          <div class="dc-filter-select-group">
            <label class="filter-label">LAYANAN:</label>
            <select
              v-model="filterReqLayanan"
              @change="reqPage = 1; fetchRequests();"
              class="dc-pill-select"
            >
              <option value="">Semua Layanan</option>
              <option v-for="lay in layanansList" :key="lay" :value="lay">{{ lay }}</option>
            </select>
          </div>

          <!-- Filter Tipe Permohonan -->
          <div class="dc-filter-select-group">
            <label class="filter-label">TIPE:</label>
            <select
              v-model="filterReqType"
              @change="reqPage = 1; fetchRequests();"
              class="dc-pill-select"
            >
              <option value="">Semua Tipe</option>
              <option value="REQ_OFF">🏖️ Request OFF</option>
              <option value="CUTI_TAHUNAN">🌴 Cuti Tahunan</option>
              <option value="CTSK">🌿 Semua CTSK</option>
              <option value="CTSK_MELAHIRKAN">🤱 CTSK Melahirkan</option>
              <option value="CTSK_MENIKAH">💍 CTSK Menikah</option>
              <option value="CTD">🚨 CTD (Cuti Mendadak)</option>
            </select>
          </div>

          <!-- Per Page Selector -->
          <div class="dc-per-page-group">
            <select
              v-model="reqPerPage"
              @change="reqPage = 1; fetchRequests();"
              class="dc-pill-select small-select"
            >
              <option :value="10">10 / hal</option>
              <option :value="15">15 / hal</option>
              <option :value="25">25 / hal</option>
              <option :value="50">50 / hal</option>
            </select>
          </div>

          <!-- Total Counter -->
          <div class="table-counter-text ml-auto">
            Ditemukan: <strong>{{ reqTotalRecords }}</strong> permohonan
          </div>
        </div>

        <!-- Loading State -->
        <div v-if="loadingRequests" class="text-center py-24 text-muted">
          <svg class="spin-anim inline-block mb-8" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#2563eb" stroke-width="2.5"><polyline points="23 4 23 10 17 10"></polyline><polyline points="1 20 1 14 7 14"></polyline><path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"></path></svg>
          <div>Memuat daftar permohonan...</div>
        </div>

        <!-- Empty State -->
        <div v-else-if="requestsList.length === 0" class="empty-state-box">
          <span class="empty-icon-glyph">✓</span>
          <h4>Tidak ada permohonan yang sesuai dengan filter yang dipilih</h4>
          <p>Semua jadwal telah tervalidasi atau tidak ada data permohonan untuk filter ini.</p>
        </div>

        <!-- ─── 5.3 VIEW MODE 1: TAMPILAN LIST / TABEL (DEFAULT) ─── -->
        <div v-else-if="reqViewMode === 'list'" class="table-container">
          <table class="saas-table table-approval-list">
            <thead>
              <tr>
                <th style="width: 45px;">NO</th>
                <th style="min-width: 170px;">NAMA TENAGA KERJA</th>
                <th style="min-width: 130px;">LAYANAN</th>
                <th style="min-width: 130px;">TIPE PERMOHONAN</th>
                <th style="min-width: 140px;">TANGGAL DIAJUKAN</th>
                <th style="width: 70px;">DURASI</th>
                <th style="min-width: 190px;">PARAMETER KELAYAKAN DC</th>
                <th style="min-width: 160px;">ALASAN / CATATAN DC</th>
                <th style="min-width: 130px;">STATUS</th>
                <th v-if="isDcOrAdmin" style="text-align: right; min-width: 180px;">AKSI DESK CONTROL</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="(req, idx) in requestsList"
                :key="req.id"
                class="clickable-req-row"
                @click="openRequestDetail(req)"
              >
                <td>{{ (reqPage - 1) * reqPerPage + idx + 1 }}</td>
                <td>
                  <div class="naker-name-cell">
                    <strong class="text-slate">{{ req.nama }}</strong>
                  </div>
                </td>
                <td>
                  <span class="layanan-cell-tag">{{ req.layanan || 'CSO Operasional' }}</span>
                </td>
                <td>
                  <span
                    class="cell-pill"
                    :class="getRequestTypePillClass(req.request_type)"
                    style="height: 24px; padding: 0 8px; width: auto;"
                  >
                    {{ getRequestTypeLabel(req.request_type, true) }}
                  </span>
                </td>
                <td>
                  <span class="font-bold text-slate text-sm">
                    {{ (req.dates_requested?.length ? req.dates_requested : [req.start_date]).join(', ') }}
                  </span>
                  <div v-if="req.status === 'APPROVED_SWITCH' && req.dates_approved" class="text-xs text-blue font-bold mt-1">
                    🔄 Disetujui: {{ req.dates_approved.join(', ') }}
                  </div>
                </td>
                <td>
                  <span class="font-bold">{{ req.total_days }} Hari</span>
                </td>
                <!-- Parameter Kelayakan DC -->
                <td>
                  <div class="metric-tags-container">
                    <span
                      class="metric-chip"
                      :class="(req.kehadiran_pct ?? 100) >= 99.5 ? 'metric-pass' : 'metric-fail'"
                      title="Persentase Kehadiran"
                    >
                      Khd: <strong>{{ req.kehadiran_pct ?? 100 }}%</strong>
                    </span>
                    <span
                      class="metric-chip"
                      :class="(req.ketepatan_hadir_pct ?? 100) >= 99.5 ? 'metric-pass' : 'metric-fail'"
                      title="Persentase Ketepatan Hadir"
                    >
                      Ktptn: <strong>{{ req.ketepatan_hadir_pct ?? 100 }}%</strong>
                    </span>
                    <span
                      class="metric-chip"
                      :class="(req.late_minutes ?? 0) === 0 ? 'metric-pass' : 'metric-fail'"
                      title="Total Keterlambatan (menit)"
                    >
                      Telat: <strong>{{ req.late_minutes ?? 0 }}m</strong>
                    </span>
                  </div>
                </td>
                <!-- Alasan & Catatan DC -->
                <td>
                  <div class="reason-cell-preview" :title="req.alasan">
                    {{ req.alasan }}
                  </div>
                  <div v-if="req.switch_notes" class="switch-note-preview" :title="req.switch_notes">
                    <em>DC:</em> {{ req.switch_notes }}
                  </div>
                  <div v-if="req.has_evidence" class="mt-4">
                    <button type="button" class="btn-ev-inline" @click.stop="openEvidencePreview(req)">
                      {{ req.evidence_kind === 'pdf' ? 'Lihat Evidence PDF' : 'Lihat Evidence Gambar' }}
                      <span v-if="getCompressionBadgeText(req)" class="ev-inline-tag">{{ getCompressionBadgeText(req) }}</span>
                    </button>
                  </div>
                </td>
                <!-- Status -->
                <td>
                  <div class="flex-col-gap-4">
                    <span class="theme-status-chip" :class="(req.status || 'PENDING').toLowerCase()">
                      {{ getReqStatusLabel(req.status) }}
                    </span>
                    <span v-if="req.company_approved" class="theme-status-chip actual-chip">🏢 ACTUAL PERUSAHAAN</span>
                  </div>
                </td>
                <!-- Aksi DC -->
                <td v-if="isDcOrAdmin" style="text-align: right;">
                  <div v-if="req.status === 'PENDING'" class="dc-table-action-btns">
                    <button
                      class="btn-table-action btn-act-approve"
                      @click.stop="approveSesuai(req)"
                      :disabled="submittingApproval"
                      title="Setujui Sesuai Tanggal Diajukan"
                    >
                      ✓ Sesuai
                    </button>
                  </div>
                  <div v-else-if="req.status === 'APPROVED_SESUAI' || req.status === 'APPROVED_SWITCH'" class="dc-table-action-done">
                    <button
                      v-if="!req.company_approved"
                      class="btn-table-action btn-act-actual"
                      @click.stop="approveCompanySingle(req)"
                      :disabled="submittingApproval"
                      title="Sahkan menjadi Jadwal Actual Perusahaan"
                    >
                      🏢 Actual
                    </button>
                    <button
                      class="btn-table-action btn-act-reject"
                      @click.stop="cancelCutiRequest(req)"
                      :disabled="submittingApproval"
                      title="Batalkan Jadwal Disetujui & Kembalikan Kuota"
                    >
                      ✕ Batalkan
                    </button>
                  </div>
                  <span v-else class="text-xs text-muted">-</span>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <!-- ─── 5.4 VIEW MODE 2: TAMPILAN KARTU / GRID ─── -->
        <div v-else class="requests-card-grid">
          <div
            v-for="req in requestsList"
            :key="req.id"
            class="approval-item-card clickable-req-card"
            :class="{
              'border-pending': req.status === 'PENDING',
              'border-approved': req.status === 'APPROVED_SESUAI',
              'border-switch': req.status === 'APPROVED_SWITCH',
              'border-rejected': req.status === 'REJECTED'
            }"
            @click="openRequestDetail(req)"
          >
            <!-- Card Head -->
            <div class="approval-card-header">
              <div>
                <h4 class="naker-req-name">{{ req.nama }}</h4>
                <span class="naker-req-layanan">{{ req.layanan || 'CSO Operasional' }}</span>
              </div>
              <span class="theme-status-chip" :class="(req.status || 'PENDING').toLowerCase()">
                {{ getReqStatusLabel(req.status) }}
              </span>
            </div>

            <!-- DC Validation Metrics Box -->
            <div class="dc-metrics-panel">
              <span class="panel-tag">PARAMETER KELAYAKAN DC:</span>
              <div class="metrics-row">
                <div class="metric-col">
                  <span class="m-label">Kehadiran:</span>
                  <span class="m-val" :class="(req.kehadiran_pct ?? 100) >= 99.5 ? 'text-green' : 'text-red'">
                    {{ req.kehadiran_pct ?? 100 }}% {{ (req.kehadiran_pct ?? 100) >= 99.5 ? '✓' : '⚠️' }}
                  </span>
                </div>
                <div class="metric-col">
                  <span class="m-label">Ketepatan Hadir:</span>
                  <span class="m-val" :class="(req.ketepatan_hadir_pct ?? 100) >= 99.5 ? 'text-green' : 'text-red'">
                    {{ req.ketepatan_hadir_pct ?? 100 }}% {{ (req.ketepatan_hadir_pct ?? 100) >= 99.5 ? '✓' : '⚠️' }}
                  </span>
                </div>
                <div class="metric-col">
                  <span class="m-label">Keterlambatan:</span>
                  <span class="m-val" :class="(req.late_minutes ?? 0) === 0 ? 'text-green' : 'text-red'">
                    {{ req.late_minutes ?? 0 }} mnt
                  </span>
                </div>
              </div>
            </div>

            <!-- Details -->
            <div class="req-details-grid">
              <div class="dt-item">
                <span class="dt-key">Tipe:</span>
                <span class="dt-val font-bold">
                  {{ getRequestTypeLabel(req.request_type, true) }}
                </span>
              </div>
              <div class="dt-item">
                <span class="dt-key">Tanggal Diajukan:</span>
                <span class="dt-val font-bold text-slate">
                  {{ (req.dates_requested?.length ? req.dates_requested : [req.start_date]).join(', ') }}
                </span>
              </div>
              <div class="dt-item">
                <span class="dt-key">Durasi:</span>
                <span class="dt-val">{{ req.total_days }} Hari</span>
              </div>
              <div class="dt-item span-2">
                <span class="dt-key">Alasan:</span>
                <span class="dt-val text-muted">{{ req.alasan }}</span>
              </div>
              <div v-if="req.has_evidence" class="dt-item span-2">
                <span class="dt-key">Evidence:</span>
                <div class="dt-val">
                  <button type="button" class="btn-ev-inline" @click.stop="openEvidencePreview(req)">
                    {{ req.evidence_kind === 'pdf' ? 'Lihat PDF Evidence' : 'Lihat Gambar Evidence' }}
                    ({{ formatFileBytes(req.evidence_size) }})
                  </button>
                </div>
              </div>
              <div v-if="req.dates_approved && req.status === 'APPROVED_SWITCH'" class="dt-item span-2 switch-box">
                <span class="dt-key text-blue">🔄 Tanggal Switch Ditetapkan DC:</span>
                <span class="dt-val text-blue font-bold">{{ req.dates_approved.join(', ') }}</span>
                <p class="text-xs text-muted mt-1">{{ req.switch_notes }}</p>
              </div>
            </div>

            <!-- Action Buttons for DC/Admin/SPV -->
            <div v-if="isDcOrAdmin && req.status === 'PENDING'" class="approval-action-bar">
              <button
                class="btn-dc-action btn-approve-sesuai"
                @click.stop="approveSesuai(req)"
                :disabled="submittingApproval"
              >
                ✓ Setujui Sesuai
              </button>
            </div>
            <div
              v-else-if="isDcOrAdmin && (req.status === 'APPROVED_SESUAI' || req.status === 'APPROVED_SWITCH')"
              class="approval-action-bar"
            >
              <button
                v-if="!req.company_approved"
                class="btn-dc-action btn-approve-sesuai"
                @click.stop="approveCompanySingle(req)"
                :disabled="submittingApproval"
              >
                🏢 Sahkan Actual
              </button>
              <button
                class="btn-dc-action btn-reject-req"
                @click.stop="cancelCutiRequest(req)"
                :disabled="submittingApproval"
              >
                ✕ Batalkan
              </button>
            </div>
          </div>
        </div>

        <!-- ─── 5.5 Pagination Controls ─── -->
        <div v-if="reqTotalPages > 1" class="pagination-footer">
          <span class="page-meta-text">Halaman <strong>{{ reqPage }}</strong> dari {{ reqTotalPages }} ({{ reqTotalRecords }} total permohonan)</span>
          <div class="page-btn-group">
            <button
              class="btn-page"
              :disabled="reqPage <= 1"
              @click="reqPage--; fetchRequests();"
            >
              &larr; Sebelumnya
            </button>
            <button
              class="btn-page"
              :disabled="reqPage >= reqTotalPages"
              @click="reqPage++; fetchRequests();"
            >
              Selanjutnya &rarr;
            </button>
          </div>
        </div>
      </div>
    </section>

    <!-- ═══════════════════════════════════════════════════
         TAB 6: PENGAJUAN CTD (NAKER & DC) + VALIDASI APPROVAL CTD (DC)
    ════════════════════════════════════════════════════ -->
    <section v-if="activeTab === 'input_ctd' || activeTab === 'pengajuan_ctd'" class="dc-tab-body">
      <!-- FORM PENGAJUAN / INPUT CTD (Untuk Agent/TS pada input_ctd, dan DC sebagai Naker/Pengelola pada pengajuan_ctd) -->
      <template v-if="activeTab === 'pengajuan_ctd' || !isDcOrAdmin">
        <div class="section-card card form-card-wrap">
          <div class="form-header-box ctd-header-box flex-between flex-wrap gap-12">
            <div style="display: flex; align-items: flex-start; gap: 14px;">
              <span class="form-icon-circle ctd-icon">🚨</span>
              <div>
                <h3 class="section-heading text-red">Pengajuan CTD (Cuti Mendadak)</h3>
                <p class="section-subheading">
                  Bulan berjalan: <strong>{{ submissionPeriod.current_month_label }}</strong><template v-if="selectedCtdNakerStats"> &bull; Acuan: <strong>{{ selectedCtdLabulPeriodLabel }}</strong></template>
                </p>
              </div>
            </div>
            <button
              v-if="isDcOrAdmin"
              type="button"
              class="btn-outline-theme"
              @click="handleTabChange('input_ctd')"
            >
              ✅ Validasi &amp; Approval CTD &rarr;
            </button>
          </div>

          <form @submit.prevent="submitCtd" class="dc-form-grid">
            <div class="form-group span-2">
              <label class="theme-form-label">Nama Tenaga Kerja (Naker) <span class="text-red">*</span></label>
              <template v-if="isDcOrAdmin">
                <select
                  v-model="ctdForm.nama"
                  @change="onNakerSelectForCtd"
                  class="theme-form-input"
                  required
                >
                  <option value="">-- Pilih Nama Naker --</option>
                  <option v-if="myKuota" :value="myKuota.nama">
                    {{ myKuota.nama }} ({{ myKuota.layanan || 'DC' }} &bull; Sisa: {{ myKuota.sisa_cuti }} hr — Akun Saya)
                  </option>
                  <option
                    v-for="u in allNakersForSelect.filter(n => !myKuota || n.nama.trim().toLowerCase() !== myKuota.nama.trim().toLowerCase())"
                    :key="'ctd-sel-' + u.nama"
                    :value="u.nama"
                  >
                    {{ u.nama }} ({{ u.layanan || 'CSO' }} &bull; Sisa: {{ u.sisa_cuti }} hr)
                  </option>
                </select>
              </template>
              <template v-else>
                <div class="locked-naker-box">
                  <strong>{{ ctdForm.nama || auth.user?.name }}</strong>
                  <span class="locked-naker-badge">{{ ctdForm.layanan || selectedCtdNakerStats?.layanan || auth.user?.jabatan || 'Akun Anda' }}</span>
                </div>
              </template>
            </div>

            <div v-if="selectedCtdNakerStats" class="naker-stats-banner span-2">
              <div class="ns-col">
                <span class="ns-lbl">Layanan</span>
                <span class="ns-val">{{ selectedCtdNakerStats.layanan || ctdForm.layanan || '-' }}</span>
              </div>
              <div class="ns-col">
                <span class="ns-lbl">Sisa Cuti {{ ctdFormYear }}</span>
                <span class="ns-val" :class="selectedCtdNakerStats.sisa_cuti <= 2 ? 'text-red' : 'text-green'">
                  {{ selectedCtdNakerStats.sisa_cuti }} / {{ selectedCtdNakerStats.hak_cuti ?? 12 }} Hari
                </span>
              </div>
              <div class="ns-col" :title="`Acuan performa: ${selectedCtdLabulPeriodLabel}`">
                <span class="ns-lbl">Kehadiran</span>
                <span class="ns-val" :class="Number(selectedCtdNakerStats.kehadiran_pct ?? 100) >= 100 ? 'text-green' : 'text-red'">
                  {{ selectedCtdNakerStats.kehadiran_pct ?? 100 }}%
                </span>
              </div>
              <div class="ns-col" :title="`Acuan ketepatan hadir: ${selectedCtdLabulPeriodLabel}`">
                <span class="ns-lbl">Ketepatan</span>
                <span class="ns-val" :class="Number(selectedCtdNakerStats.ketepatan_hadir_pct ?? 100) >= 100 ? 'text-green' : 'text-red'">
                  {{ selectedCtdNakerStats.ketepatan_hadir_pct ?? 100 }}%
                </span>
              </div>
            </div>

            <div class="form-group span-2">
              <label class="theme-form-label">
                {{ isDcOrAdmin ? 'Tanggal CTD' : `Tanggal CTD (Khusus Bulan Berjalan: ${submissionPeriod.current_month_label})` }} <span class="text-red">*</span>
              </label>
              <input
                v-model="ctdForm.tanggal"
                type="date"
                :min="!isDcOrAdmin ? currentMonthStartDate : undefined"
                :max="!isDcOrAdmin ? currentMonthEndDate : undefined"
                class="theme-form-input"
                required
              />
            </div>

            <div class="form-group span-2">
              <label class="theme-form-label">Alasan Cuti Mendadak (CTD) <span class="text-red">*</span></label>
              <textarea
                v-model="ctdForm.alasan"
                rows="3"
                class="theme-form-input textarea-input"
                placeholder="Contoh: Sakit mendadak / keperluan darurat keluarga..."
                required
              ></textarea>
            </div>

            <div class="ev-upload-box span-2">
              <div class="ev-upload-head">
                <label class="theme-form-label" style="margin: 0;">
                  Evidence Pendukung CTD <span class="gform-opt-badge">(Opsional)</span>
                </label>
                <span class="ev-tiny-chip">PDF / JPG / PNG / WEBP</span>
              </div>

              <div v-if="!ctdForm.evidence_file" class="ev-picker-row">
                <label class="ev-picker-btn">
                  <span>Pilih File Evidence (PDF / Gambar)</span>
                  <input
                    type="file"
                    accept=".pdf,application/pdf,image/jpeg,image/png,image/webp"
                    class="ev-hidden-input"
                    @change="onCtdEvidenceSelected($event)"
                  />
                </label>
              </div>

              <div v-else class="ev-selected-card">
                <img
                  v-if="ctdForm.evidence_kind === 'image' && ctdForm.evidence_preview_url"
                  :src="ctdForm.evidence_preview_url"
                  alt="Preview Evidence CTD"
                  class="ev-thumb-mini"
                  @click="openLocalImagePreview(ctdForm.evidence_name, ctdForm.evidence_preview_url, ctdForm.evidence_size)"
                  title="Klik untuk cek gambar"
                />
                <div v-else class="ev-pdf-icon-box">PDF</div>

                <div class="ev-selected-meta">
                  <div class="ev-repo-name" :title="ctdForm.evidence_name">{{ ctdForm.evidence_name }}</div>
                  <div class="ev-repo-sub">
                    <span>{{ formatFileBytes(ctdForm.evidence_size) }}</span>
                    <span class="ev-comp-badge" :class="ctdForm.evidence_kind === 'pdf' ? 'is-pdf' : 'is-img'">
                      {{ ctdForm.evidence_kind === 'pdf' ? 'PDF' : 'Gambar' }}
                    </span>
                  </div>
                </div>

                <div class="ev-selected-actions">
                  <label class="btn-ev-mini is-view" style="cursor: pointer;">
                    Ganti
                    <input
                      type="file"
                      accept=".pdf,application/pdf,image/jpeg,image/png,image/webp"
                      class="ev-hidden-input"
                      @change="onCtdEvidenceSelected($event)"
                    />
                  </label>
                  <button type="button" class="btn-ev-mini is-del" @click="clearCtdEvidence()">Hapus</button>
                </div>
              </div>
            </div>

            <div v-if="selectedCtdNakerStats && selectedCtdNakerStats.eligible_cuti === false" class="rule-ineligible-alert span-2">
              <strong>⚠️ Belum Memenuhi Rules Masa Kerja ({{ cutiRules.min_tenure_months }} Bulan):</strong>
              <span>{{ selectedCtdNakerStats.eligibility_reason || 'Naker belum berhak mendapatkan jatah kuota cuti tahunan.' }}</span>
            </div>

            <div class="form-action-row span-2">
              <button
                type="submit"
                class="btn-danger-theme btn-submit-ctd"
                :disabled="submittingCtd || (selectedCtdNakerStats && selectedCtdNakerStats.eligible_cuti === false)"
              >
                <span v-if="submittingCtd">{{ isDcOrAdmin ? 'Menyimpan CTD...' : 'Mengirim Pengajuan CTD...' }}</span>
                <span v-else class="btn-submit-inner">
                  <span>{{ isDcOrAdmin ? '🚨 Catat / Ajukan CTD' : '🚨 Ajukan CTD ke Desk Control' }}</span>
                  <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round">
                    <line x1="5" y1="12" x2="19" y2="12"></line>
                    <polyline points="12 5 19 12 12 19"></polyline>
                  </svg>
                </span>
              </button>
            </div>
          </form>
        </div>

        <!-- Riwayat Pengajuan CTD Saya -->
        <div class="section-card card my-requests-card form-card-wrap">
          <div class="section-card-header flex-between flex-wrap gap-12">
            <h3 class="section-heading">Riwayat Pengajuan CTD Saya</h3>
            <span class="table-counter-text">Total: <strong>{{ myCtdHistoryList.length }}</strong> pengajuan</span>
          </div>

          <div v-if="loadingMyCtdList" class="loading-box-mini">Memuat riwayat pengajuan CTD...</div>
          <div v-else-if="myCtdHistoryList.length === 0" class="empty-box-mini">
            Belum ada riwayat pengajuan CTD atas nama akun Anda.
          </div>
          <div v-else class="table-responsive-wrap">
            <table class="saas-table">
              <thead>
                <tr>
                  <th>TANGGAL CTD</th>
                  <th>ALASAN &amp; CATATAN DC</th>
                  <th>STATUS</th>
                  <th>VALIDATOR DC</th>
                  <th style="text-align: right;">AKSI</th>
                </tr>
              </thead>
              <tbody>
                <tr
                  v-for="c in myCtdHistoryList"
                  :key="'my-ctd-' + c.id"
                  class="clickable-req-row"
                  @click="openRequestDetail(c)"
                >
                  <td><strong>{{ formatDate(c.start_date) }}</strong></td>
                  <td>
                    <div class="reason-cell-preview" :title="c.alasan">{{ c.alasan }}</div>
                    <div v-if="c.switch_notes" class="text-xs text-muted mt-4">DC: {{ c.switch_notes }}</div>
                    <div v-if="c.has_evidence" class="mt-4">
                      <button type="button" class="btn-ev-inline" @click.stop="openEvidencePreview(c)">
                        {{ c.evidence_kind === 'pdf' ? 'Lihat Evidence PDF' : 'Lihat Evidence Gambar' }}
                      </button>
                    </div>
                  </td>
                  <td>
                    <span class="theme-status-chip" :class="(c.status || 'PENDING').toLowerCase()">
                      {{ getReqStatusLabel(c.status) }}
                    </span>
                  </td>
                  <td>{{ c.approver?.name || '-' }}</td>
                  <td style="text-align: right;">
                    <button
                      v-if="c.status === 'PENDING' || (isDcOrAdmin && (c.status === 'APPROVED_SESUAI' || c.status === 'APPROVED_SWITCH'))"
                      type="button"
                      class="btn-table-action btn-act-reject"
                      :disabled="submittingApproval"
                      @click.stop="cancelCutiRequest(c)"
                    >
                      Batalkan
                    </button>
                    <span v-else class="text-xs text-muted">-</span>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
      </template>

      <!-- TAMPILAN DESK CONTROL (DC / SPV / ADMIN): VALIDASI & APPROVAL CTD -->
      <template v-else>
        <div class="section-card card">
          <div class="form-header-box ctd-header-box flex-between flex-wrap gap-12">
            <div style="display: flex; align-items: flex-start; gap: 14px;">
              <span class="form-icon-circle ctd-icon">🚨</span>
              <div>
                <h3 class="section-heading text-red">Validasi &amp; Approval CTD (Cuti Mendadak)</h3>
                <p class="section-subheading">Bulan berjalan: <strong>{{ submissionPeriod.current_month_label }}</strong></p>
              </div>
            </div>
            <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
              <button
                type="button"
                class="btn-danger-theme"
                @click="handleTabChange('pengajuan_ctd')"
              >
                🚨 Ajukan / Input CTD
              </button>
              <button
                type="button"
                class="btn-outline-theme"
                @click="handleTabChange('upload_final')"
              >
                📅 Lihat Jadwal Bulanan &rarr;
              </button>
            </div>
          </div>

          <!-- Status Filter Pills Bar Khusus CTD -->
          <div class="approval-status-bar mt-16">
            <button
              type="button"
              class="approval-status-pill"
              :class="{ active: ctdStatusFilter === 'PENDING' }"
              @click="ctdStatusFilter = 'PENDING'; fetchCtdHistory();"
            >
              <span class="status-indicator-dot dot-pending"></span>
              <span>Menunggu Validasi CTD</span>
              <span class="status-pill-badge badge-pending">{{ ctdStatusCounts.pending }}</span>
            </button>

            <button
              type="button"
              class="approval-status-pill"
              :class="{ active: ctdStatusFilter === 'APPROVED_SESUAI' }"
              @click="ctdStatusFilter = 'APPROVED_SESUAI'; fetchCtdHistory();"
            >
              <span class="status-indicator-dot dot-approved"></span>
              <span>Disetujui (ACC)</span>
              <span class="status-pill-badge badge-approved">{{ ctdStatusCounts.approved_sesuai }}</span>
            </button>

            <button
              type="button"
              class="approval-status-pill"
              :class="{ active: ctdStatusFilter === 'REJECTED' }"
              @click="ctdStatusFilter = 'REJECTED'; fetchCtdHistory();"
            >
              <span class="status-indicator-dot dot-cancelled"></span>
              <span>Ditolak</span>
              <span class="status-pill-badge badge-cancelled">{{ ctdStatusCounts.rejected || 0 }}</span>
            </button>

            <button
              type="button"
              class="approval-status-pill"
              :class="{ active: ctdStatusFilter === 'CANCELLED' }"
              @click="ctdStatusFilter = 'CANCELLED'; fetchCtdHistory();"
            >
              <span class="status-indicator-dot dot-cancelled"></span>
              <span>Dibatalkan</span>
              <span class="status-pill-badge badge-cancelled">{{ ctdStatusCounts.cancelled || 0 }}</span>
            </button>

            <button
              type="button"
              class="approval-status-pill"
              :class="{ active: ctdStatusFilter === '' }"
              @click="ctdStatusFilter = ''; fetchCtdHistory();"
            >
              <span>Semua Riwayat CTD</span>
              <span class="status-pill-badge badge-all">{{ ctdStatusCounts.all }}</span>
            </button>
          </div>

          <!-- Filtering Toolbar CTD -->
          <div class="dc-toolbar-wrap approval-toolbar">
            <div class="dc-search-box">
              <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#64748b" stroke-width="2.2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
              <input
                v-model="ctdSearchFilter"
                @input="fetchCtdHistory();"
                type="text"
                placeholder="Cari nama naker, alasan CTD..."
                class="dc-pill-input"
              />
              <button v-if="ctdSearchFilter" @click="ctdSearchFilter=''; fetchCtdHistory();" class="btn-clear-search">&times;</button>
            </div>

            <div class="dc-filter-select-group">
              <label class="filter-label">LAYANAN:</label>
              <select
                v-model="ctdLayananFilter"
                @change="fetchCtdHistory();"
                class="dc-pill-select"
              >
                <option value="">Semua Layanan</option>
                <option v-for="lay in layanansList" :key="'ctd-lay-' + lay" :value="lay">{{ lay }}</option>
              </select>
            </div>

            <div class="table-counter-text ml-auto">
              Ditemukan: <strong>{{ ctdHistoryList.length }}</strong> pengajuan CTD
            </div>
          </div>

          <!-- Loading / Empty / List -->
          <div v-if="loadingCtdList" class="text-center py-24 text-muted">
            <svg class="spin-anim inline-block mb-8" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#2563eb" stroke-width="2.5"><polyline points="23 4 23 10 17 10"></polyline><polyline points="1 20 1 14 7 14"></polyline><path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"></path></svg>
            <div>Memuat daftar pengajuan CTD...</div>
          </div>

          <div v-else-if="ctdHistoryList.length === 0" class="empty-state-box">
            <span class="empty-icon-glyph">✓</span>
            <h4>Tidak ada pengajuan CTD untuk filter ini</h4>
            <p>Semua pengajuan CTD dari agent telah divalidasi atau belum ada ajuan baru pada status ini.</p>
          </div>

          <div v-else class="table-container">
            <table class="saas-table table-approval-list">
              <thead>
                <tr>
                  <th style="width: 45px;">NO</th>
                  <th style="min-width: 170px;">NAMA TENAGA KERJA</th>
                  <th style="min-width: 130px;">LAYANAN</th>
                  <th style="min-width: 120px;">TANGGAL CTD</th>
                  <th style="min-width: 110px;">SISA CUTI</th>
                  <th style="min-width: 180px;">ALASAN &amp; CATATAN DC</th>
                  <th style="min-width: 130px;">STATUS</th>
                  <th style="min-width: 120px;">VALIDATOR</th>
                  <th style="text-align: right; min-width: 190px;">AKSI DESK CONTROL</th>
                </tr>
              </thead>
              <tbody>
                <tr
                  v-for="(c, cIdx) in ctdHistoryList"
                  :key="c.id"
                  class="clickable-req-row"
                  @click="openRequestDetail(c)"
                >
                  <td>{{ cIdx + 1 }}</td>
                  <td><strong class="text-slate">{{ c.nama }}</strong></td>
                  <td><span class="layanan-cell-tag">{{ c.layanan || 'CSO Operasional' }}</span></td>
                  <td><strong>{{ formatDate(c.start_date) }}</strong></td>
                  <td>
                    <span
                      v-if="ctdQuotaByNormName[(c.nama || '').trim().toLowerCase()]"
                      class="font-bold"
                      :class="(ctdQuotaByNormName[(c.nama || '').trim().toLowerCase()].sisa_cuti ?? 0) <= 2 ? 'text-red' : 'text-green'"
                    >
                      {{ ctdQuotaByNormName[(c.nama || '').trim().toLowerCase()].sisa_cuti }} / {{ ctdQuotaByNormName[(c.nama || '').trim().toLowerCase()].hak_cuti ?? 12 }} hr
                    </span>
                    <span v-else class="text-xs text-muted">-</span>
                  </td>
                  <td>
                    <div class="reason-cell-preview" :title="c.alasan">{{ c.alasan }}</div>
                    <div v-if="c.switch_notes" class="switch-note-preview" :title="c.switch_notes">
                      <em>DC:</em> {{ c.switch_notes }}
                    </div>
                    <div v-if="c.has_evidence" class="mt-4">
                      <button type="button" class="btn-ev-inline" @click.stop="openEvidencePreview(c)">
                        {{ c.evidence_kind === 'pdf' ? 'Lihat Evidence PDF' : 'Lihat Evidence Gambar' }}
                      </button>
                    </div>
                  </td>
                  <td>
                    <span class="theme-status-chip" :class="(c.status || 'PENDING').toLowerCase()">
                      {{ getReqStatusLabel(c.status) }}
                    </span>
                  </td>
                  <td>{{ c.approver?.name || '-' }}</td>
                  <td style="text-align: right;">
                    <div v-if="c.status === 'PENDING'" class="dc-table-action-btns">
                      <button
                        type="button"
                        class="btn-table-action btn-act-approve"
                        :disabled="submittingApproval"
                        @click.stop="approveSesuai(c)"
                        title="Setujui CTD, Potong Kuota &amp; Update Jadwal Bulanan"
                      >
                        ✓ Setujui (ACC)
                      </button>
                      <button
                        type="button"
                        class="btn-table-action btn-act-reject"
                        :disabled="submittingApproval"
                        @click.stop="rejectRequest(c)"
                        title="Tolak Pengajuan CTD"
                      >
                        ✕ Tolak
                      </button>
                    </div>
                    <div v-else-if="c.status === 'APPROVED_SESUAI' || c.status === 'APPROVED_SWITCH'" class="dc-table-action-done">
                      <button
                        type="button"
                        class="btn-table-action btn-act-reject"
                        :disabled="submittingApproval"
                        @click.stop="cancelCutiRequest(c)"
                        title="Batalkan CTD, Kembalikan 1 Hari Kuota &amp; Pulihkan Jadwal Bulanan"
                      >
                        Batalkan CTD
                      </button>
                    </div>
                    <span v-else class="text-xs text-muted">-</span>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
      </template>
    </section>

    <!-- ═══════════════════════════════════════════════════
         TAB 7: SETTING KUOTA & RULES (KHUSUS DC / SPV / ADMIN)
    ════════════════════════════════════════════════════ -->
    <section v-if="isDcOrAdmin && activeTab === 'cuti_settings'" class="dc-tab-body">
      <CutiSettingsRulesPanel @updated="onCutiSettingsUpdated" />
    </section>

    <!-- ═══════════════════════════════════════════════════
         TAB 8: UPLOAD JADWAL FINAL (KHUSUS DC / SPV / ADMIN)
    ════════════════════════════════════════════════════ -->
    <section v-if="isDcOrAdmin && activeTab === 'upload_final'" class="dc-tab-body">
      <UploadJadwalFinalPanel
        :layanans="layanansList"
        :submission-period="submissionPeriod"
        :refresh-key="finalScheduleRefreshKey"
        @uploaded="onFinalScheduleUploaded"
      />
    </section>

    <!-- ═══════════════════════════════════════════════════
         TAB 9: UPLOAD LABUL KEHADIRAN & KETEPATAN HADIR (KHUSUS DC)
    ════════════════════════════════════════════════════ -->
    <section v-if="isDcOrAdmin && activeTab === 'upload_labul'" class="dc-tab-body">
      <UploadLabulPanel
        :layanans="layanansList"
        :refresh-key="finalScheduleRefreshKey"
        @updated="refreshAfterMutation"
      />
    </section>

    <!-- ═══════════════════════════════════════════════════
         TAB 10: HISTORY NAKER - PERUBAHAN & MUTASI LAYANAN
    ════════════════════════════════════════════════════ -->
    <section v-if="isDcOrAdmin && activeTab === 'history_mutasi'" class="dc-tab-body">
      <div class="section-card card">
        <!-- Menu Switcher di dalam Perubahan & Mutasi -->
        <div class="mutasi-subnav-bar">
          <div class="dc-segmented-nav">
            <button
              type="button"
              class="seg-tab-btn"
              :class="{ active: mutasiSubTab === 'log' }"
              @click="switchMutasiSubTab('log')"
            >
              <span>Log Perubahan &amp; Mutasi</span>
              <span v-if="monitoringChangesSummary.total_changes > 0" class="seg-badge-count">
                {{ monitoringChangesSummary.total_changes }}
              </span>
            </button>
            <button
              type="button"
              class="seg-tab-btn highlight-tab"
              :class="{ active: mutasiSubTab === 'resign_selector' }"
              @click="switchMutasiSubTab('resign_selector')"
            >
              <span>Pemilihan Naker (Resign / Pemutusan)</span>
              <span
                v-if="(mutasiNakerCounts.sudah_resign + mutasiNakerCounts.akan_resign + mutasiNakerCounts.pemutusan_mendadak) > 0"
                class="seg-badge-count"
              >
                {{ mutasiNakerCounts.sudah_resign + mutasiNakerCounts.akan_resign + mutasiNakerCounts.pemutusan_mendadak }}
              </span>
            </button>
          </div>
        </div>

        <!-- VIEW A: LOG PERUBAHAN & MUTASI -->
        <template v-if="mutasiSubTab === 'log'">
          <div class="section-card-header flex-between flex-wrap gap-12">
            <div>
              <h3 class="section-heading">Monitoring Perubahan Layanan &amp; Mutasi Naker</h3>
            </div>
            <div class="dc-changes-kpi-pills">
              <button
                type="button"
                class="chg-kpi-pill is-layanan is-clickable"
                :class="{ 'is-selected': monitoringChangeType === 'pindah_layanan' }"
                @click="filterChangeTypeFromPill('pindah_layanan')"
              >
                {{ monitoringChangesSummary.pindah_layanan_count || 0 }} Pindah Layanan
              </button>
              <button
                type="button"
                class="chg-kpi-pill is-resign is-clickable"
                :class="{ 'is-selected': monitoringChangeType === 'resign' }"
                @click="filterChangeTypeFromPill('resign')"
              >
                {{ monitoringChangesSummary.resign_count || 0 }} Resign / Pemutusan
              </button>
              <button
                type="button"
                class="chg-kpi-pill is-role is-clickable"
                :class="{ 'is-selected': monitoringChangeType === 'role_changed' }"
                @click="filterChangeTypeFromPill('role_changed')"
              >
                {{ monitoringChangesSummary.role_changed_count || 0 }} Assesment Role
              </button>
              <button
                type="button"
                class="chg-kpi-pill is-baru is-clickable"
                :class="{ 'is-selected': monitoringChangeType === 'baru' }"
                @click="filterChangeTypeFromPill('baru')"
              >
                {{ monitoringChangesSummary.baru_count || 0 }} Naker Baru
              </button>
            </div>
          </div>

          <div class="dc-toolbar-wrap" style="margin-bottom: 12px;">
            <div class="dc-search-box">
              <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#64748b" stroke-width="2.2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
              <input
                v-model="monitoringChangeSearch"
                @input="fetchMonitoringChanges"
                type="text"
                placeholder="Cari nama naker atau layanan..."
                class="dc-pill-input"
              />
            </div>

            <div class="dc-filter-select-group">
              <label class="filter-label">JENIS:</label>
              <select v-model="monitoringChangeType" @change="fetchMonitoringChanges" class="dc-pill-select">
                <option value="all">Semua Perubahan ({{ monitoringChangesSummary.total_changes || 0 }})</option>
                <option value="pindah_layanan">Pindah Layanan ({{ monitoringChangesSummary.pindah_layanan_count || 0 }})</option>
                <option value="resign">Resign / Pemutusan ({{ monitoringChangesSummary.resign_count || 0 }})</option>
                <option value="role_changed">Assesment Role ({{ monitoringChangesSummary.role_changed_count || 0 }})</option>
                <option value="baru">Naker Baru ({{ monitoringChangesSummary.baru_count || 0 }})</option>
              </select>
            </div>

            <button type="button" class="btn-secondary" @click="fetchMonitoringChanges" :disabled="loadingMonitoringChanges || clearingMonitoringLogs">
              {{ loadingMonitoringChanges ? 'Memuat...' : 'Refresh Log' }}
            </button>
            <button
              v-if="monitoringChanges.length > 0"
              type="button"
              class="btn-danger-sm"
              @click="clearMonitoringChanges"
              :disabled="clearingMonitoringLogs || loadingMonitoringChanges"
              title="Hapus log testing pada tampilan/filter saat ini"
            >
              {{ clearingMonitoringLogs
                ? 'Menghapus...'
                : ((monitoringChangeType !== 'all' || monitoringChangeSearch.trim())
                  ? `Hapus Terfilter (${monitoringChanges.length})`
                  : `Hapus Semua Log (${monitoringChangesSummary.total_changes || monitoringChanges.length})`) }}
            </button>
          </div>

          <div v-if="loadingMonitoringChanges && monitoringChanges.length === 0" class="text-center py-24 text-muted">
            Memuat riwayat perubahan naker...
          </div>
          <div v-else-if="monitoringChanges.length === 0" class="text-center py-24 text-muted">
            Belum ada catatan perubahan layanan atau status naker yang sesuai filter.
          </div>
          <div v-else class="table-container">
            <table class="saas-table">
              <thead>
                <tr>
                  <th>NAMA NAKER</th>
                  <th>JENIS PERUBAHAN</th>
                  <th>DARI LAYANAN</th>
                  <th>KE LAYANAN / STATUS</th>
                  <th>PERIODE / SUMBER</th>
                  <th style="text-align: right;">AKSI</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="chg in monitoringChanges.slice(0, 100)" :key="chg.id">
                  <td>
                    <span class="font-bold text-slate">{{ chg.nama }}</span>
                    <div class="text-xs text-muted">{{ chg.role }}</div>
                  </td>
                  <td>
                    <span class="status-chip" :class="getChangeTypeMeta(chg).chipClass">
                      {{ getChangeTypeMeta(chg).label }}
                    </span>
                  </td>
                  <td class="text-sm text-muted">{{ chg.from_layanan || '-' }}</td>
                  <td>
                    <strong class="text-sm" :class="{ 'text-red': chg.to_layanan === 'RESIGN' || chg.to_layanan === 'PEMUTUSAN MENDADAK' }">
                      {{ chg.to_layanan || '-' }}
                    </strong>
                    <div v-if="chg.effective_from" class="text-xs text-red">
                      Tereliminasi mulai {{ chg.effective_from }}
                    </div>
                  </td>
                  <td>
                    <div class="text-xs font-bold">{{ chg.period_label || '-' }}</div>
                    <div class="text-xs text-muted">{{ formatChangeSourceLabel(chg.source) }}</div>
                  </td>
                  <td style="text-align: right;">
                    <div class="flex-align-center gap-6" style="justify-content: flex-end;">
                      <button
                        type="button"
                        class="btn-table-action btn-act-re-switch"
                        @click="openExplorerFromChange(chg)"
                        title="Buka di explorer Riwayat Layanan & Jadwal"
                      >
                        Timeline
                      </button>
                      <button
                        type="button"
                        class="btn-table-action btn-act-ghost"
                        @click="openProfileModal({ user_id: chg.user_id, nama: chg.nama, layanan: chg.to_layanan }, 'layanan')"
                      >
                        Modal Profil
                      </button>
                      <button
                        type="button"
                        class="btn-table-action btn-act-reject"
                        :disabled="deletingMonitoringLogId === chg.id || clearingMonitoringLogs"
                        @click="deleteMonitoringChangeItem(chg)"
                        title="Hapus log ini"
                      >
                        {{ deletingMonitoringLogId === chg.id ? '...' : 'Hapus' }}
                      </button>
                    </div>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </template>

        <!-- VIEW B: LIST NAKER PEMILIHAN RESIGN / AKAN RESIGN / PEMUTUSAN MENDADAK -->
        <template v-else>
          <div class="section-card-header flex-between flex-wrap gap-12">
            <div>
              <h3 class="section-heading">Pemilihan Naker — Resign, Akan Resign &amp; Pemutusan Perusahaan</h3>
            </div>
            <div class="dc-changes-kpi-pills">
              <button
                type="button"
                class="chg-kpi-pill is-layanan is-clickable"
                :class="{ 'is-selected': mutasiDirectoryStatus === 'all' }"
                @click="mutasiDirectoryStatus = 'all'"
              >
                {{ mutasiNakerCounts.total }} Semua
              </button>
              <button
                type="button"
                class="chg-kpi-pill is-baru is-clickable"
                :class="{ 'is-selected': mutasiDirectoryStatus === 'aktif' }"
                @click="mutasiDirectoryStatus = mutasiDirectoryStatus === 'aktif' ? 'all' : 'aktif'"
              >
                {{ mutasiNakerCounts.aktif }} Aktif
              </button>
              <button
                type="button"
                class="chg-kpi-pill is-resign is-clickable"
                :class="{ 'is-selected': mutasiDirectoryStatus === 'sudah_resign' }"
                @click="mutasiDirectoryStatus = mutasiDirectoryStatus === 'sudah_resign' ? 'all' : 'sudah_resign'"
              >
                {{ mutasiNakerCounts.sudah_resign }} Sudah Resign
              </button>
              <button
                type="button"
                class="chg-kpi-pill is-role is-clickable"
                :class="{ 'is-selected': mutasiDirectoryStatus === 'akan_resign' }"
                @click="mutasiDirectoryStatus = mutasiDirectoryStatus === 'akan_resign' ? 'all' : 'akan_resign'"
              >
                {{ mutasiNakerCounts.akan_resign }} Akan Resign
              </button>
              <button
                type="button"
                class="chg-kpi-pill is-phk is-clickable"
                :class="{ 'is-selected': mutasiDirectoryStatus === 'pemutusan_mendadak' }"
                @click="mutasiDirectoryStatus = mutasiDirectoryStatus === 'pemutusan_mendadak' ? 'all' : 'pemutusan_mendadak'"
              >
                {{ mutasiNakerCounts.pemutusan_mendadak }} Pemutusan Mendadak
              </button>
            </div>
          </div>

          <!-- Panel Penetapan Status untuk Naker yang Dipilih -->
          <div v-if="selectedMutasiNakerItems.length > 0" class="mutasi-action-panel">
            <div class="mutasi-action-head">
              <div class="flex-align-center gap-8 flex-wrap">
                <span class="font-bold text-slate" style="font-size: 0.9rem;">
                  {{ selectedMutasiNakerItems.length }} Naker Dipilih:
                </span>
                <div class="mutasi-selected-chips">
                  <span v-for="sel in selectedMutasiNakerItems.slice(0, 6)" :key="sel.key" class="mutasi-sel-chip">
                    <span>{{ sel.nama }}</span>
                    <button type="button" @click="toggleMutasiNakerSelection(sel)" title="Hapus dari pilihan">&times;</button>
                  </span>
                  <span v-if="selectedMutasiNakerItems.length > 6" class="mutasi-sel-chip is-more">
                    +{{ selectedMutasiNakerItems.length - 6 }} lainnya
                  </span>
                </div>
              </div>
              <button type="button" class="btn-secondary" @click="selectedMutasiNakerKeys = []">
                Bersihkan Pilihan
              </button>
            </div>

            <div class="mutasi-type-grid">
              <button
                type="button"
                class="mutasi-type-card"
                :class="{ 'is-active is-sudah': mutasiResignForm.resign_type === 'sudah_resign' }"
                @click="onMutasiResignTypeChange('sudah_resign')"
              >
                <strong>Sudah Resign</strong>
                <small>Sudah keluar; langsung non-aktif &amp; tereliminasi mulai bulan efektif.</small>
              </button>
              <button
                type="button"
                class="mutasi-type-card"
                :class="{ 'is-active is-akan': mutasiResignForm.resign_type === 'akan_resign' }"
                @click="onMutasiResignTypeChange('akan_resign')"
              >
                <strong>Akan Resign</strong>
                <small>Terjadwal keluar di bulan target; masih aktif hingga akhir bulan sebelumnya.</small>
              </button>
              <button
                type="button"
                class="mutasi-type-card"
                :class="{ 'is-active is-phk': mutasiResignForm.resign_type === 'pemutusan_mendadak' }"
                @click="onMutasiResignTypeChange('pemutusan_mendadak')"
              >
                <strong>Pemutusan Mendadak (Perusahaan)</strong>
                <small>PHK / terminasi mendadak oleh perusahaan; akses &amp; jadwal langsung diputus.</small>
              </button>
            </div>

            <div class="mutasi-form-row">
              <div class="mutasi-field">
                <label class="filter-label">EFEKTIF MULAI BULAN:</label>
                <div class="flex-align-center gap-6">
                  <select v-model.number="mutasiResignForm.effective_month" class="dc-pill-select">
                    <option v-for="(mLabel, mIdx) in monthNamesFullId" :key="mLabel" :value="mIdx + 1">
                      {{ mLabel }}
                    </option>
                  </select>
                  <input
                    v-model.number="mutasiResignForm.effective_year"
                    type="number"
                    min="2020"
                    max="2040"
                    class="theme-form-input"
                    style="width: 92px; height: 38px;"
                  />
                </div>
              </div>

              <div v-if="mutasiResignForm.resign_type !== 'akan_resign'" class="mutasi-field">
                <label class="filter-label">TANGGAL EFEKTIF (OPSIONAL):</label>
                <input
                  v-model="mutasiResignForm.effective_date"
                  type="date"
                  class="theme-form-input"
                  style="height: 38px;"
                />
              </div>

              <div class="mutasi-field mutasi-field-reason">
                <label class="filter-label">ALASAN / CATATAN (OPSIONAL):</label>
                <input
                  v-model="mutasiResignForm.reason"
                  type="text"
                  placeholder="Misal: Mengundurkan diri, selesai kontrak, atau pemutusan perusahaan..."
                  class="theme-form-input"
                  style="height: 38px;"
                />
              </div>
            </div>

            <div class="mutasi-action-footer">
              <span class="text-xs font-bold text-slate">{{ mutasiEffectivePreviewLabel }}</span>
              <div class="flex-align-center gap-8 flex-wrap">
                <button
                  v-if="selectedMutasiNakerItems.some(i => i.resign_status !== 'aktif')"
                  type="button"
                  class="btn-secondary"
                  :disabled="savingMutasiResignStatus"
                  @click="applyMutasiResignStatus('reactivate')"
                >
                  Aktifkan Kembali ({{ selectedMutasiNakerItems.length }})
                </button>
                <button
                  type="button"
                  class="btn-primary-theme"
                  :disabled="savingMutasiResignStatus"
                  @click="applyMutasiResignStatus('set_resign')"
                >
                  {{ savingMutasiResignStatus ? 'Menyimpan...' : `Terapkan ke ${selectedMutasiNakerItems.length} Naker Terpilih` }}
                </button>
              </div>
            </div>
          </div>

          <!-- Toolbar Search & Filter List Naker -->
          <div class="dc-toolbar-wrap" style="margin-bottom: 12px;">
            <div class="dc-search-box">
              <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#64748b" stroke-width="2.2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
              <input
                v-model="mutasiDirectorySearch"
                type="text"
                placeholder="Cari nama naker atau SIP..."
                class="dc-pill-input"
              />
            </div>

            <div class="dc-filter-select-group">
              <label class="filter-label">LAYANAN:</label>
              <select v-model="mutasiDirectoryLayanan" class="dc-pill-select">
                <option value="">Semua Layanan</option>
                <option v-for="lay in mutasiDirectoryLayananOptions" :key="lay" :value="lay">{{ lay }}</option>
              </select>
            </div>

            <div class="dc-filter-select-group">
              <label class="filter-label">STATUS:</label>
              <select v-model="mutasiDirectoryStatus" class="dc-pill-select">
                <option value="all">Semua Status ({{ mutasiNakerCounts.total }})</option>
                <option value="aktif">Aktif ({{ mutasiNakerCounts.aktif }})</option>
                <option value="sudah_resign">Sudah Resign ({{ mutasiNakerCounts.sudah_resign }})</option>
                <option value="akan_resign">Akan Resign ({{ mutasiNakerCounts.akan_resign }})</option>
                <option value="pemutusan_mendadak">Pemutusan Mendadak ({{ mutasiNakerCounts.pemutusan_mendadak }})</option>
              </select>
            </div>

            <button type="button" class="btn-secondary" @click="fetchRekap(); fetchAllNakersList(true); fetchMonitoringChanges();" :disabled="loading || loadingAllNakers">
              {{ (loading || loadingAllNakers) ? 'Memuat...' : 'Refresh List' }}
            </button>
          </div>

          <div v-if="(loading || loadingAllNakers) && allNakersForSelect.length === 0" class="text-center py-24 text-muted">
            Memuat daftar seluruh naker...
          </div>
          <div v-else-if="filteredMutasiDirectory.length === 0" class="text-center py-24 text-muted">
            Tidak ada naker yang sesuai dengan filter pencarian.
          </div>
          <div v-else class="table-container">
            <table class="saas-table">
              <thead>
                <tr>
                  <th style="width: 38px; text-align: center;">
                    <input
                      type="checkbox"
                      class="mutasi-checkbox"
                      :checked="allFilteredMutasiSelected"
                      @change="toggleMutasiSelectAll"
                      title="Pilih semua naker pada daftar"
                    />
                  </th>
                  <th>NAMA NAKER</th>
                  <th>LAYANAN &amp; TL</th>
                  <th>STATUS SAAT INI</th>
                  <th>EFEKTIF / KETERANGAN</th>
                  <th style="text-align: right;">AKSI</th>
                </tr>
              </thead>
              <tbody>
                <tr
                  v-for="naker in filteredMutasiDirectory"
                  :key="naker.key"
                  :class="{ 'is-row-selected': selectedMutasiNakerKeys.includes(naker.key) }"
                >
                  <td style="text-align: center;">
                    <input
                      type="checkbox"
                      class="mutasi-checkbox"
                      :checked="selectedMutasiNakerKeys.includes(naker.key)"
                      :disabled="naker.is_self"
                      @change="toggleMutasiNakerSelection(naker)"
                      :title="naker.is_self ? 'Akun sendiri tidak dapat ditandai resign' : 'Pilih naker'"
                    />
                  </td>
                  <td>
                    <div class="font-bold text-slate">
                      {{ naker.nama }}
                      <span v-if="naker.is_self" class="text-xs text-muted">(Anda)</span>
                    </div>
                    <div class="text-xs text-muted">SIP: {{ naker.username_sip || '-' }}</div>
                  </td>
                  <td>
                    <div class="text-sm font-bold text-slate">{{ naker.layanan }}</div>
                    <div class="text-xs text-muted">TL: {{ naker.team_leader || '-' }}</div>
                  </td>
                  <td>
                    <span class="status-chip" :class="getMutasiResignStatusMeta(naker.resign_status).chipClass">
                      {{ getMutasiResignStatusMeta(naker.resign_status).label }}
                    </span>
                  </td>
                  <td>
                    <template v-if="naker.resign_status !== 'aktif'">
                      <div class="text-xs font-bold text-red">
                        Efektif: {{ naker.resign_effective_label || '-' }}
                        <span v-if="naker.effective_date">({{ naker.effective_date }})</span>
                      </div>
                      <div v-if="naker.resign_reason" class="text-xs text-muted" style="max-width: 260px;">
                        {{ naker.resign_reason }}
                      </div>
                    </template>
                    <span v-else class="text-xs text-muted">Bekerja normal / terjadwal aktif</span>
                  </td>
                  <td style="text-align: right;">
                    <div class="flex-align-center gap-6" style="justify-content: flex-end;">
                      <button
                        v-if="!naker.is_self"
                        type="button"
                        class="btn-table-action btn-act-switch"
                        @click="pickSingleMutasiNaker(naker)"
                      >
                        Pilih / Atur
                      </button>
                      <button
                        v-if="naker.resign_status !== 'aktif'"
                        type="button"
                        class="btn-table-action btn-act-approve"
                        :disabled="savingMutasiResignStatus"
                        @click="applyMutasiResignStatus('reactivate', [naker])"
                      >
                        Aktifkan
                      </button>
                      <button
                        type="button"
                        class="btn-table-action btn-act-ghost"
                        @click="openExplorerFromChange({ user_id: naker.user_id, nama: naker.nama, to_layanan: naker.layanan })"
                      >
                        Timeline
                      </button>
                    </div>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </template>
      </div>
    </section>

    <!-- ═══════════════════════════════════════════════════
         TAB 11: HISTORY NAKER - NAKER RESIGN & TERELIMINASI
    ════════════════════════════════════════════════════ -->
    <section v-if="isDcOrAdmin && activeTab === 'history_resign'" class="dc-tab-body">
      <div class="section-card card">
        <div class="section-card-header flex-between flex-wrap gap-12">
          <div>
            <h3 class="section-heading">Daftar Naker RESIGN &amp; Tereliminasi Otomatis</h3>
          </div>
          <div class="dc-changes-kpi-pills">
            <span class="chg-kpi-pill is-resign">Total Tereliminasi: {{ combinedResignedNakers.length }} Naker</span>
          </div>
        </div>

        <div class="dc-toolbar-wrap" style="margin-bottom: 12px;">
          <div class="dc-search-box">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#64748b" stroke-width="2.2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
            <input
              v-model="historyResignSearch"
              type="text"
              placeholder="Cari nama, SIP, atau Team Leader..."
              class="dc-pill-input"
            />
          </div>

          <div class="dc-filter-select-group">
            <label class="filter-label">LAYANAN TERAKHIR:</label>
            <select v-model="historyResignLayanan" class="dc-pill-select">
              <option value="">Semua Layanan ({{ combinedResignedNakers.length }})</option>
              <option v-for="lay in historyResignLayananOptions" :key="lay" :value="lay">{{ lay }}</option>
            </select>
          </div>

          <button type="button" class="btn-secondary" @click="fetchRekap(); fetchMonitoringChanges();" :disabled="loading || loadingMonitoringChanges">
            {{ (loading || loadingMonitoringChanges) ? 'Memuat...' : 'Refresh' }}
          </button>
        </div>

        <div v-if="(loading || loadingMonitoringChanges) && combinedResignedNakers.length === 0" class="text-center py-24 text-muted">
          Memuat daftar naker resign...
        </div>
        <div v-else-if="filteredResignedNakers.length === 0" class="text-center py-24 text-muted">
          Belum ada data naker resign / tereliminasi yang sesuai filter.
        </div>
        <div v-else class="table-container">
          <table class="saas-table">
            <thead>
              <tr>
                <th>NAMA NAKER</th>
                <th>LAYANAN TERAKHIR</th>
                <th>EFEKTIF TERELIMINASI</th>
                <th>SISA / PAKAI CUTI ({{ rekapTahun }})</th>
                <th>RIWAYAT MUTASI</th>
                <th style="text-align: right;">AKSI</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="res in filteredResignedNakers" :key="res.nama + '-' + (res.user_id || res.id)">
                <td>
                  <div class="font-bold text-slate">{{ res.nama }}</div>
                  <div class="text-xs text-muted">SIP: {{ res.username_sip || '-' }} &bull; TL: {{ res.team_leader || '-' }}</div>
                </td>
                <td>
                  <span class="layanan-pill">{{ res.layanan || '-' }}</span>
                </td>
                <td>
                  <span class="status-chip chip-resigned">
                    Mulai {{ res.resign_effective_label || '-' }}
                  </span>
                </td>
                <td class="text-sm">
                  <span class="text-muted">Hak {{ res.hak_cuti ?? 0 }} &bull; Pakai {{ res.cuti_diambil ?? 0 }} &bull; Sisa {{ res.sisa_cuti ?? 0 }}</span>
                </td>
                <td class="text-sm text-muted">
                  {{ res.mutation_count || 0 }} perubahan tercatat
                </td>
                <td style="text-align: right;">
                  <div class="flex-align-center gap-6" style="justify-content: flex-end;">
                    <button
                      type="button"
                      class="btn-table-action btn-act-re-switch"
                      @click="openExplorerFromChange({ user_id: res.user_id, nama: res.nama, to_layanan: res.layanan })"
                    >
                      History
                    </button>
                    <button
                      type="button"
                      class="btn-table-action btn-act-approve"
                      :disabled="reactivatingNakerKey === res.nama.toLowerCase()"
                      @click="reactivateNakerRecord(res)"
                      title="Aktifkan kembali jika naker batal resign / dipekerjakan kembali"
                    >
                      {{ reactivatingNakerKey === res.nama.toLowerCase() ? 'Memproses...' : 'Aktifkan Kembali' }}
                    </button>
                  </div>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </section>

    <!-- ═══════════════════════════════════════════════════
         TAB 12: HISTORY NAKER - EXPLORER RIWAYAT LAYANAN & JADWAL UPLOAD
    ════════════════════════════════════════════════════ -->
    <section v-if="isDcOrAdmin && activeTab === 'history_jadwal'" class="dc-tab-body">
      <div class="section-card card">
        <div class="section-card-header flex-between flex-wrap gap-12">
          <div>
            <h3 class="section-heading">Riwayat Layanan &amp; Jadwal Upload per Naker</h3>
          </div>
          <div class="dc-changes-kpi-pills">
            <span class="chg-kpi-pill is-layanan">{{ historyExplorerAllCandidates.length }} Total Naker Terindeks</span>
          </div>
        </div>

        <div class="history-explorer-grid">
          <!-- Panel Kiri: Pencarian & Pilihan Naker -->
          <div class="history-sidebar-panel">
            <div class="dc-search-box" style="width: 100%; margin-bottom: 10px;">
              <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#64748b" stroke-width="2.2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
              <input
                v-model="historyExplorerSearch"
                type="text"
                placeholder="Cari nama, layanan, atau SIP..."
                class="dc-pill-input"
              />
            </div>

            <div class="history-candidate-list">
              <div v-if="historyExplorerCandidates.length === 0" class="text-center py-24 text-muted text-sm">
                Naker tidak ditemukan.
              </div>
              <button
                v-for="cand in historyExplorerCandidates"
                :key="cand.key"
                type="button"
                class="history-candidate-btn"
                :class="{ 'is-active': selectedHistoryNakerKey === cand.key }"
                @click="selectHistoryExplorerNaker(cand)"
              >
                <div class="history-cand-top">
                  <span class="history-cand-name">{{ cand.nama }}</span>
                  <span v-if="cand.is_resigned" class="status-chip chip-resigned">RESIGN</span>
                  <span v-else-if="cand.mutation_count > 0" class="chg-kpi-pill is-layanan" style="padding: 1px 6px; font-size: 0.65rem;">
                    {{ cand.mutation_count }}x mutasi
                  </span>
                </div>
                <div class="history-cand-sub">{{ cand.layanan }}</div>
              </button>
            </div>
          </div>

          <!-- Panel Kanan: Detail Profil & Timeline -->
          <div class="history-detail-panel">
            <div v-if="!selectedHistoryNakerKey" class="text-center py-24 text-muted">
              Pilih salah satu naker di daftar sebelah kiri untuk melihat riwayat layanan dan jadwal upload.
            </div>
            <template v-else>
              <div class="history-profile-banner">
                <div>
                  <div class="flex-align-center gap-8 flex-wrap">
                    <h4 style="margin: 0; font-size: 1.05rem; font-weight: 800; color: #0f172a;">
                      {{ historyExplorerData.profile?.nama || selectedHistoryCandidate?.nama }}
                    </h4>
                    <span
                      v-if="historyExplorerData.profile?.is_resigned"
                      class="status-chip chip-resigned"
                    >
                      RESIGN &bull; Eliminasi Mulai {{ historyExplorerData.profile?.resign_effective_label || '-' }}
                    </span>
                    <span v-else class="status-chip chip-aman">AKTIF</span>
                  </div>
                  <div class="text-xs text-muted" style="margin-top: 4px;">
                    Layanan saat ini: <strong>{{ historyExplorerData.profile?.layanan || selectedHistoryCandidate?.layanan || '-' }}</strong>
                    &bull; SIP: {{ historyExplorerData.profile?.username_sip || selectedHistoryCandidate?.username_sip || '-' }}
                    &bull; TL: {{ historyExplorerData.profile?.team_leader || selectedHistoryCandidate?.team_leader || '-' }}
                  </div>
                </div>

                <div class="flex-align-center gap-8 flex-wrap">
                  <button
                    v-if="historyExplorerData.profile?.is_resigned"
                    type="button"
                    class="btn-table-action btn-act-approve"
                    :disabled="reactivatingNakerKey === (historyExplorerData.profile?.nama || '').toLowerCase()"
                    @click="reactivateNakerRecord({ ...selectedHistoryCandidate, ...historyExplorerData.profile })"
                  >
                    {{ reactivatingNakerKey === (historyExplorerData.profile?.nama || '').toLowerCase() ? 'Memproses...' : 'Aktifkan Kembali' }}
                  </button>
                  <button
                    type="button"
                    class="btn-secondary"
                    @click="openProfileModal({ ...(selectedHistoryCandidate || {}), ...(historyExplorerData.profile || {}) }, 'profil')"
                  >
                    Edit Profil
                  </button>
                </div>
              </div>

              <NakerHistoryTimeline
                :key="'explorer-' + selectedHistoryNakerKey"
                :layanan-history="historyExplorerData.layanan_history"
                :schedule-history="historyExplorerData.schedule_history"
                :loading="loadingHistoryExplorer"
                :show-tabs="true"
                initial-tab="layanan"
              />
            </template>
          </div>
        </div>
      </div>
    </section>

    <!-- ─── MODAL SWITCH / GESER JADWAL OLEH DC ─── -->
    <div v-if="showSwitchModal && switchTarget" class="modal-backdrop" @click.self="showSwitchModal = false">
      <div class="modal-card">
        <div class="modal-head">
          <h3 class="modal-title">🔄 Switch / Geser Jadwal oleh Desk Control</h3>
          <button class="modal-close-btn" @click="showSwitchModal = false">&times;</button>
        </div>

        <div class="modal-body">
          <div class="form-group mb-16">
            <label class="theme-form-label">Tanggal yang Diajukan Awal ({{ switchTarget.nama }}):</label>
            <div class="font-bold text-slate">{{ (switchTarget.dates_requested || [switchTarget.start_date]).join(', ') }}</div>
          </div>

          <div class="form-group mb-16">
            <label class="theme-form-label">TANGGAL FINAL SETELAH DI-SWITCH <span class="text-red">*</span></label>
            <input
              v-model="switchDatesText"
              type="text"
              class="theme-form-input"
              :placeholder="specificDatesPlaceholder"
            />
          </div>

          <div class="form-group">
            <label class="theme-form-label">CATATAN PENJADWALAN DESK CONTROL</label>
            <textarea
              v-model="switchNotes"
              rows="3"
              class="theme-form-input textarea-input"
            ></textarea>
          </div>
        </div>

        <div class="modal-footer">
          <button class="btn-secondary" @click="showSwitchModal = false">Batal</button>
          <button
            class="btn-primary-theme"
            @click="confirmSwitchApproval"
            :disabled="submittingApproval"
          >
            {{ submittingApproval ? 'Menyimpan...' : 'Tetapkan Jadwal Switch' }}
          </button>
        </div>
      </div>
    </div>

    <!-- ─── MODAL EDIT & CUSTOM JADWAL PER SEL (EASY-USE INTERACTIVE CELL EDITOR) ─── -->
    <div v-if="showCellEditorModal" class="modal-backdrop" @click.self="showCellEditorModal = false">
      <div class="modal-card modal-card-editor">
        <!-- Header Modal -->
        <div class="modal-head">
          <div class="flex-align-center gap-8">
            <span class="editor-header-icon">✏️</span>
            <div>
              <h3 class="modal-title">Atur Jadwal: {{ cellEditorForm.naker_nama }}</h3>
              <span class="modal-sub-info">{{ cellEditorForm.naker_layanan }} &bull; Sisa Cuti: <strong :class="cellEditorForm.naker_sisa_cuti <= 2 ? 'text-red' : 'text-green'">{{ cellEditorForm.naker_sisa_cuti }} Hari</strong></span>
            </div>
          </div>
          <button class="modal-close-btn" @click="showCellEditorModal = false" title="Tutup (Esc)">&times;</button>
        </div>

        <div class="modal-body">
          <!-- 1. Banner Tanggal & Rentang Durasi Multi-Hari -->
          <div class="easy-date-range-bar">
            <div class="edr-dates">
              <div class="edr-field">
                <label class="edr-lbl">TANGGAL MULAI:</label>
                <input
                  type="date"
                  v-model="cellEditorForm.date"
                  @change="onStartDateChange"
                  class="edr-date-input"
                />
              </div>
              <span class="edr-sep">s/d</span>
              <div class="edr-field">
                <label class="edr-lbl">TANGGAL SELESAI:</label>
                <input
                  type="date"
                  v-model="cellEditorForm.end_date"
                  :min="cellEditorForm.date"
                  @change="onEndDateChange"
                  class="edr-date-input"
                />
              </div>
            </div>

            <div class="edr-duration-chips">
              <span class="edr-dur-badge">{{ cellDurationCount }} Hari</span>
              <div class="edr-quick-btns">
                <button type="button" class="btn-dur-chip" :class="{ active: cellDurationCount === 1 }" @click="setCellDuration(1)">1 Hari</button>
                <button type="button" class="btn-dur-chip" :class="{ active: cellDurationCount === 2 }" @click="setCellDuration(2)">2 Hari</button>
                <button type="button" class="btn-dur-chip" :class="{ active: cellDurationCount === 3 }" @click="setCellDuration(3)">3 Hari</button>
                <button type="button" class="btn-dur-chip" :class="{ active: cellDurationCount === 5 }" @click="setCellDuration(5)">5 Hari</button>
              </div>
            </div>
          </div>

          <!-- Indikator Otomatis Geser Tanggal (State Awal Mengikuti Geser) -->
          <div v-if="cellEditorForm.has_existing && isDateShifted" class="edr-shift-alert">
            <span class="shift-alert-icon">🔄</span>
            <div class="shift-alert-content">
              <div class="shift-alert-title">
                Jadwal Digeser dari Tanggal <strong>{{ cellEditorForm.original_date }}</strong> &rarr; <strong>{{ cellEditorForm.date }}</strong>
              </div>
            </div>
          </div>

          <!-- Tingkat Status Target (Pengajuan Naker / Forecast DC / Actual Perusahaan) -->
          <div class="edr-target-status-box">
            <div class="edr-ts-header">
              <span class="edr-ts-title">TINGKAT STATUS PENJADWALAN TARGET:</span>
            </div>
            <div class="edr-ts-pills">
              <button
                type="button"
                class="btn-ts-pill pill-target-pending"
                :class="{ active: cellEditorForm.schedule_status === 'PENDING' }"
                @click="cellEditorForm.schedule_status = 'PENDING'"
                title="Tandai sebagai Pengajuan Naker mentah"
              >
                <span class="dot dot-pending"></span>
                <span>⏳ Pengajuan Naker</span>
              </button>
              <button
                type="button"
                class="btn-ts-pill pill-target-forecast"
                :class="{ active: cellEditorForm.schedule_status === 'FORECAST' }"
                @click="cellEditorForm.schedule_status = 'FORECAST'"
                title="Tandai sebagai Jadwal Forecast yang disetujui DC"
              >
                <span class="dot dot-approved"></span>
                <span>📊 Forecast DC</span>
              </button>
              <button
                type="button"
                class="btn-ts-pill pill-target-actual"
                :class="{ active: cellEditorForm.schedule_status === 'ACTUAL' }"
                @click="cellEditorForm.schedule_status = 'ACTUAL'"
                title="Tandai sebagai Jadwal Actual yang disetujui Perusahaan"
              >
                <span class="dot dot-actual"></span>
                <span>🏢 Actual Perusahaan</span>
              </button>
            </div>
          </div>

          <!-- 2. ⚡ AKSI CEPAT 1-KLIK (INSTANT ONE-CLICK ACTIONS) -->
          <div class="quick-actions-card">
            <div class="qac-title-wrap">
              <span class="qac-title">⚡ AKSI CEPAT (1-KLIK LANGSUNG SIMPAN):</span>
            </div>

            <div class="quick-btn-grid">
              <!-- Preset 1: Request OFF (L) -->
              <button
                type="button"
                class="btn-quick-preset btn-preset-off"
                @click="quickApplyCell('REQ_OFF')"
                :disabled="savingCell"
                title="Tetapkan langsung sebagai Request OFF (Libur Mingguan / Shifting)"
              >
                <div class="preset-icon-box bg-black-off">L</div>
                <div class="preset-text-wrap">
                  <div class="preset-name">Request OFF (Libur)</div>
                  <div class="preset-sub">
                    <strong class="preset-highlight-status">{{ cellEditorForm.schedule_status === 'PENDING' ? 'Pengajuan Naker' : (cellEditorForm.schedule_status === 'ACTUAL' ? 'Actual Perusahaan' : 'Forecast DC') }}</strong> &bull; Bebas kuota cuti
                  </div>
                </div>
                <span class="kbd-badge" title="Shortcut Keyboard: Tekan 1">1</span>
              </button>

              <!-- Preset 2: Cuti Tahunan -->
              <button
                type="button"
                class="btn-quick-preset btn-preset-cuti"
                @click="quickApplyCell('CUTI_TAHUNAN')"
                :disabled="savingCell"
                title="Tetapkan langsung sebagai Cuti Tahunan (Memotong saldo cuti)"
              >
                <div class="preset-icon-box bg-amber">CUTI</div>
                <div class="preset-text-wrap">
                  <div class="preset-name">Cuti Tahunan</div>
                  <div class="preset-sub">
                    <strong class="preset-highlight-status">{{ cellEditorForm.schedule_status === 'PENDING' ? 'Pengajuan Naker' : (cellEditorForm.schedule_status === 'ACTUAL' ? 'Actual Perusahaan' : 'Forecast DC') }}</strong> &bull; Potong {{ cellDurationCount }} hari
                  </div>
                </div>
                <span class="kbd-badge" title="Shortcut Keyboard: Tekan 2">2</span>
              </button>

              <!-- Preset 3: Cuti Mendadak (CTD) -->
              <button
                type="button"
                class="btn-quick-preset btn-preset-ctd"
                @click="quickApplyCell('CTD')"
                :disabled="savingCell"
                title="Tetapkan langsung sebagai Cuti Mendadak / CTD"
              >
                <div class="preset-icon-box bg-rose">CTD</div>
                <div class="preset-text-wrap">
                  <div class="preset-name">Cuti Mendadak (CTD)</div>
                  <div class="preset-sub">
                    <strong class="preset-highlight-status">{{ cellEditorForm.schedule_status === 'PENDING' ? 'Pengajuan Naker' : (cellEditorForm.schedule_status === 'ACTUAL' ? 'Actual Perusahaan' : 'Forecast DC') }}</strong> &bull; Potong {{ cellDurationCount }} hari
                  </div>
                </div>
                <span class="kbd-badge" title="Shortcut Keyboard: Tekan 3">3</span>
              </button>

              <!-- Preset 4: Actual Perusahaan -->
              <button
                type="button"
                class="btn-quick-preset btn-preset-actual"
                @click="quickApplyCell(cellEditorForm.request_type || 'REQ_OFF', 'ACTUAL')"
                :disabled="savingCell"
                title="Sahkan langsung sebagai Jadwal Actual Resmi Perusahaan"
              >
                <div class="preset-icon-box bg-emerald">🏢✓</div>
                <div class="preset-text-wrap">
                  <div class="preset-name">Sahkan Actual Perusahaan</div>
                  <div class="preset-sub">Status resmi disetujui perusahaan &bull; Tampil di Jadwal Actual</div>
                </div>
                <span class="kbd-badge" title="Shortcut Keyboard: Tekan 4">4</span>
              </button>

              <!-- Preset 5: Kosongkan Sel / Reset Jadwal -->
              <button
                type="button"
                class="btn-quick-preset btn-preset-clear"
                @click="quickClearCell"
                :disabled="savingCell"
                title="Kosongkan atau hapus jadwal pada tanggal yang dipilih"
              >
                <div class="preset-icon-box bg-slate">🗑️</div>
                <div class="preset-text-wrap">
                  <div class="preset-name text-red">Kosongkan / Reset Sel</div>
                  <div class="preset-sub">Hapus jadwal pada rentang tanggal ini</div>
                </div>
                <span class="kbd-badge" title="Shortcut Keyboard: Tekan Del">Del</span>
              </button>
            </div>
          </div>

          <!-- 3. Toggle Kustomisasi Lanjutan (Status Tertentu / Catatan Khusus) -->
          <div class="custom-details-toggle-wrap">
            <button
              type="button"
              class="btn-toggle-custom"
              @click="showAdvancedCellCustom = !showAdvancedCellCustom"
            >
              <span>{{ showAdvancedCellCustom ? '▼ Sembunyikan Kustomisasi Detail' : '▶ Butuh Tingkat Status Khusus atau Tambah Catatan? (Klik di sini)' }}</span>
            </button>
          </div>

          <!-- Section Kustomisasi Lanjutan (Expandable) -->
          <div v-show="showAdvancedCellCustom" class="advanced-custom-section">
            <!-- Pilihan Tipe -->
            <div class="custom-row">
              <label class="custom-row-label">TIPE PERMOHONAN:</label>
              <div class="segmented-pill-group">
                <button
                  type="button"
                  class="btn-seg-pill"
                  :class="{ active: cellEditorForm.request_type === 'REQ_OFF' }"
                  @click="cellEditorForm.request_type = 'REQ_OFF'"
                >
                  <span class="pill-dot bg-black-off"></span>
                  Request OFF (L)
                </button>
                <button
                  type="button"
                  class="btn-seg-pill"
                  :class="{ active: cellEditorForm.request_type === 'CUTI_TAHUNAN' }"
                  @click="cellEditorForm.request_type = 'CUTI_TAHUNAN'"
                >
                  <span class="pill-dot bg-amber"></span>
                  Cuti Tahunan
                </button>
                <button
                  type="button"
                  class="btn-seg-pill"
                  :class="{ active: cellEditorForm.request_type === 'CTD' }"
                  @click="cellEditorForm.request_type = 'CTD'"
                >
                  <span class="pill-dot bg-rose"></span>
                  CTD (Mendadak)
                </button>
                <button
                  type="button"
                  class="btn-seg-pill"
                  :class="{ active: cellEditorForm.request_type === 'CTSK_MELAHIRKAN' }"
                  @click="cellEditorForm.request_type = 'CTSK_MELAHIRKAN'"
                >
                  <span class="pill-dot bg-lime"></span>
                  CTSK Melahirkan
                </button>
                <button
                  type="button"
                  class="btn-seg-pill"
                  :class="{ active: cellEditorForm.request_type === 'CTSK_MENIKAH' }"
                  @click="cellEditorForm.request_type = 'CTSK_MENIKAH'"
                >
                  <span class="pill-dot bg-lime"></span>
                  CTSK Menikah
                </button>
              </div>
            </div>

            <!-- Pilihan Tingkat Status -->
            <div class="custom-row">
              <label class="custom-row-label">TINGKAT STATUS PENJADWALAN:</label>
              <div class="segmented-pill-group">
                <button
                  type="button"
                  class="btn-seg-pill"
                  :class="{ active: cellEditorForm.schedule_status === 'PENDING' }"
                  @click="cellEditorForm.schedule_status = 'PENDING'"
                >
                  ⏳ Pengajuan Naker
                </button>
                <button
                  type="button"
                  class="btn-seg-pill"
                  :class="{ active: cellEditorForm.schedule_status === 'FORECAST' }"
                  @click="cellEditorForm.schedule_status = 'FORECAST'"
                >
                  📊 Forecast DC
                </button>
                <button
                  type="button"
                  class="btn-seg-pill"
                  :class="{ active: cellEditorForm.schedule_status === 'ACTUAL' }"
                  @click="cellEditorForm.schedule_status = 'ACTUAL'"
                >
                  🏢✓ Jadwal Actual
                </button>
              </div>
            </div>

            <!-- Catatan / Alasan -->
            <div class="custom-row">
              <label class="custom-row-label">CATATAN / KETERANGAN PENJADWALAN:</label>
              <input
                type="text"
                v-model="cellEditorForm.notes"
                placeholder="Tulis alasan, catatan rolling shift, atau keterangan perusahaan..."
                class="dc-pill-input full-width"
              />
              <div class="quick-tags-row">
                <span class="quick-tags-hint">Saran:</span>
                <button type="button" class="btn-tag-chip" @click="cellEditorForm.notes = 'Rolling shift operasional lantai'">Rolling Shift</button>
                <button type="button" class="btn-tag-chip" @click="cellEditorForm.notes = 'Keperluan keluarga / izin pribadi'">Izin Pribadi</button>
                <button type="button" class="btn-tag-chip" @click="cellEditorForm.notes = 'Penjadwalan switch oleh Desk Control'">Switch DC</button>
                <button type="button" class="btn-tag-chip" @click="cellEditorForm.notes = 'Disetujui manajemen perusahaan'">ACC Perusahaan</button>
              </div>
            </div>

            <!-- Tombol Simpan Manual Kustomisasi -->
            <div class="custom-save-action">
              <button
                type="button"
                class="btn-primary-theme btn-save-custom"
                @click="submitCellEditor"
                :disabled="savingCell"
              >
                <span v-if="savingCell">Menyimpan...</span>
                <span v-else>✓ Terapkan Kustomisasi Manual (Enter)</span>
              </button>
            </div>
          </div>
        </div>

        <!-- Modal Footer -->
        <div class="modal-footer flex-between">
          <div class="footer-kbd-hints">
            <span class="hint-kbd-item"><kbd>1</kbd> OFF</span>
            <span class="hint-kbd-item"><kbd>2</kbd> Cuti</span>
            <span class="hint-kbd-item"><kbd>3</kbd> CTD</span>
            <span class="hint-kbd-item"><kbd>4</kbd> Actual</span>
            <span class="hint-kbd-item"><kbd>Del</kbd> Kosongkan</span>
            <span class="hint-kbd-item"><kbd>Esc</kbd> Tutup</span>
          </div>

          <div class="flex-align-center gap-8">
            <button type="button" class="btn-secondary" @click="showCellEditorModal = false">Tutup (Esc)</button>
          </div>
        </div>
      </div>
    </div>

    <!-- ─── MODAL EDIT PROFIL OPERASIONAL & HISTORY LAYANAN NAKER ─── -->
    <div v-if="showProfileModal" class="modal-backdrop" @click.self="showProfileModal = false">
      <div class="modal-card modal-card-wide">
        <div class="modal-head">
          <div>
            <h3 class="modal-title">Profil Operasional &amp; History Naker</h3>
            <span class="modal-sub-info">
              {{ profileForm.nama }} &bull; SIP: {{ profileForm.username_sip || profileHistoryData.profile?.username_sip || '-' }}
            </span>
          </div>
          <button class="modal-close-btn" @click="showProfileModal = false">&times;</button>
        </div>

        <div class="modal-subtabs-bar">
          <button
            type="button"
            class="modal-subtab-btn"
            :class="{ active: profileModalTab === 'profil' }"
            @click="profileModalTab = 'profil'"
          >
            Data Profil
          </button>
          <button
            type="button"
            class="modal-subtab-btn"
            :class="{ active: profileModalTab === 'layanan' }"
            @click="profileModalTab = 'layanan'"
          >
            History Layanan ({{ profileHistoryData.layanan_history.length }})
          </button>
          <button
            type="button"
            class="modal-subtab-btn"
            :class="{ active: profileModalTab === 'jadwal' }"
            @click="profileModalTab = 'jadwal'"
          >
            History Jadwal ({{ profileHistoryData.schedule_history.length }})
          </button>
        </div>

        <form v-if="profileModalTab === 'profil'" @submit.prevent="saveNakerProfile">
          <div class="modal-body" style="display: flex; flex-direction: column; gap: 14px;">
            <div v-if="profileHistoryData.profile?.is_resigned" class="resign-status-alert">
              <div>
                <strong>Status: RESIGN / Non-Aktif</strong>
                <span> — Tereliminasi otomatis mulai {{ profileHistoryData.profile.resign_effective_label || '-' }}.</span>
              </div>
              <button
                type="button"
                class="btn-secondary"
                :disabled="savingProfile"
                @click="reactivateResignedNaker"
              >
                Aktifkan Kembali
              </button>
            </div>

            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px;">
              <div class="form-group">
                <label class="theme-form-label">NO AKUN FINGER</label>
                <input
                  v-model="profileForm.finger_id"
                  type="text"
                  class="theme-form-input"
                  placeholder="Contoh: 1234"
                />
              </div>
              <div class="form-group">
                <label class="theme-form-label">JENIS KELAMIN</label>
                <select v-model="profileForm.gender" class="theme-form-input">
                  <option value="PRIA">PRIA</option>
                  <option value="WANITA">WANITA</option>
                </select>
              </div>
            </div>

            <div class="form-group">
              <label class="theme-form-label">LAYANAN</label>
              <SearchableCombobox
                v-model="profileForm.layanan"
                :options="layanansList"
                placeholder="Contoh: CSO DIGILIVE CHAT - DM"
              />
            </div>

            <div class="form-group">
              <label class="theme-form-label">TEAM LEADER</label>
              <SearchableCombobox
                v-model="profileForm.team_leader"
                :options="teamLeadersList"
                placeholder="Pilih atau ketik nama Team Leader"
              />
            </div>
          </div>

          <div class="modal-footer">
            <button type="button" class="btn-secondary" @click="showProfileModal = false">Batal</button>
            <button type="submit" class="btn-primary-theme" :disabled="savingProfile">
              {{ savingProfile ? 'Menyimpan...' : 'Simpan Profil' }}
            </button>
          </div>
        </form>

        <div v-else class="modal-body" style="max-height: 62vh; overflow-y: auto;">
          <NakerHistoryTimeline
            :key="profileModalTab + '-' + profileForm.nama"
            :layanan-history="profileHistoryData.layanan_history"
            :schedule-history="profileHistoryData.schedule_history"
            :loading="loadingProfileHistory"
            :initial-tab="profileModalTab === 'jadwal' ? 'jadwal' : 'layanan'"
            :show-tabs="false"
          />
          <div class="modal-footer" style="padding: 12px 0 0; border-top: 1px solid #e2e8f0; margin-top: 14px;">
            <button type="button" class="btn-secondary" @click="showProfileModal = false">Tutup</button>
          </div>
        </div>
      </div>
    </div>

    <!-- ─── MODAL BULK ATUR TEAM LEADER PER LAYANAN ─── -->
    <div v-if="showBulkTlModal" class="modal-backdrop" @click.self="showBulkTlModal = false">
      <div class="modal-card">
        <div class="modal-head">
          <div>
            <h3 class="modal-title">👥 Atur Team Leader per Layanan</h3>
          </div>
          <button class="modal-close-btn" @click="showBulkTlModal = false">&times;</button>
        </div>

        <form @submit.prevent="saveBulkTeamLeader">
          <div class="modal-body" style="display: flex; flex-direction: column; gap: 14px;">
            <div class="form-group">
              <label class="theme-form-label">PILIH LAYANAN <span class="text-red">*</span></label>
              <select v-model="bulkTlForm.layanan" class="theme-form-input" required>
                <option value="">-- Pilih Layanan --</option>
                <option v-for="lay in layanansList" :key="lay" :value="lay">{{ lay }}</option>
              </select>
            </div>

            <div class="form-group">
              <label class="theme-form-label">NAMA TEAM LEADER</label>
              <SearchableCombobox
                v-model="bulkTlForm.team_leader"
                :options="teamLeadersList"
                placeholder="Pilih atau ketik nama Team Leader..."
              />
            </div>
          </div>

          <div class="modal-footer">
            <button type="button" class="btn-secondary" @click="showBulkTlModal = false">Batal</button>
            <button type="submit" class="btn-primary-theme" :disabled="savingBulkTl || !bulkTlForm.layanan">
              {{ savingBulkTl ? 'Menerapkan...' : 'Terapkan ke Layanan' }}
            </button>
          </div>
        </form>
      </div>
    </div>

    <!-- ─── MODAL DETAIL PENGAJUAN LENGKAP (ALASAN & CATATAN TANPA TERPOTONG) ─── -->
    <div v-if="showRequestDetailModal && requestDetailData" class="modal-backdrop" @click.self="showRequestDetailModal = false">
      <div class="modal-card req-detail-modal-card">
        <div class="modal-head">
          <div style="min-width: 0; flex: 1;">
            <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
              <h3 class="modal-title" style="white-space: normal; word-break: break-word; overflow-wrap: anywhere;">
                {{ requestDetailData.nama }}
              </h3>
              <span
                class="cell-pill"
                :class="getRequestTypePillClass(requestDetailData.request_type)"
                style="height: 22px; padding: 0 9px; width: auto;"
              >
                {{ getRequestTypeLabel(requestDetailData.request_type, true) }}
              </span>
              <span class="theme-status-chip" :class="(requestDetailData.status || 'PENDING').toLowerCase()">
                {{ getReqStatusLabel(requestDetailData.status) }}
              </span>
            </div>
            <span class="modal-sub-info" style="white-space: normal; word-break: break-word; overflow-wrap: anywhere;">
              {{ requestDetailData.layanan || '-' }}
              <template v-if="requestDetailData.id"> &bull; Req #{{ requestDetailData.id }}</template>
            </span>
          </div>
          <button type="button" class="modal-close-btn" @click="showRequestDetailModal = false">&times;</button>
        </div>

        <div class="modal-body req-detail-body">
          <div class="req-detail-info-grid">
            <div class="req-detail-cell">
              <span class="req-detail-lbl">TANGGAL DIAJUKAN</span>
              <div class="req-detail-val">{{ formatRequestDates(requestDetailData) }}</div>
            </div>
            <div class="req-detail-cell">
              <span class="req-detail-lbl">DURASI</span>
              <div class="req-detail-val">{{ requestDetailData.total_days || 1 }} Hari</div>
            </div>
            <div v-if="requestDetailData.status === 'APPROVED_SWITCH' && requestDetailData.dates_approved?.length" class="req-detail-cell span-2">
              <span class="req-detail-lbl text-blue">TANGGAL DISETUJUI (SWITCH)</span>
              <div class="req-detail-val text-blue">{{ requestDetailData.dates_approved.join(', ') }}</div>
            </div>
            <div v-if="requestDetailData.approver?.name" class="req-detail-cell">
              <span class="req-detail-lbl">VALIDATOR DC</span>
              <div class="req-detail-val">{{ requestDetailData.approver.name }}</div>
            </div>
            <div v-if="requestDetailData.kehadiran_pct !== undefined && requestDetailData.kehadiran_pct !== null" class="req-detail-cell">
              <span class="req-detail-lbl">KEHADIRAN / KETEPATAN</span>
              <div class="req-detail-val">{{ requestDetailData.kehadiran_pct }}% / {{ requestDetailData.ketepatan_hadir_pct ?? 100 }}%</div>
            </div>
          </div>

          <div class="req-detail-text-section">
            <span class="req-detail-lbl">ALASAN LENGKAP</span>
            <div class="req-detail-text-box">{{ requestDetailData.alasan || '-' }}</div>
          </div>

          <div v-if="requestDetailData.switch_notes" class="req-detail-text-section">
            <span class="req-detail-lbl text-blue">CATATAN DESK CONTROL (DC)</span>
            <div class="req-detail-text-box is-dc-note">{{ requestDetailData.switch_notes }}</div>
          </div>

          <div v-if="requestDetailData.has_evidence" class="req-detail-text-section">
            <span class="req-detail-lbl">EVIDENCE</span>
            <div class="ev-selected-card">
              <img
                v-if="requestDetailData.evidence_kind === 'image'"
                :src="getRequestEvidenceUrl(requestDetailData.id)"
                alt="Evidence"
                class="ev-thumb-mini"
                @click="openEvidencePreview(requestDetailData)"
              />
              <div v-else class="ev-pdf-icon-box" @click="openEvidencePreview(requestDetailData)">PDF</div>
              <div class="ev-repo-meta">
                <div class="req-detail-val" style="font-size: 0.82rem;">{{ requestDetailData.evidence_original_name || 'evidence' }}</div>
                <div class="ev-repo-sub">
                  <span>{{ formatFileBytes(requestDetailData.evidence_size) }}</span>
                  <span v-if="getCompressionBadgeText(requestDetailData)" class="ev-comp-badge" :class="requestDetailData.evidence_kind === 'pdf' ? 'is-pdf' : 'is-img'">
                    {{ getCompressionBadgeText(requestDetailData) }}
                  </span>
                </div>
              </div>
              <div class="ev-repo-actions">
                <button type="button" class="btn-ev-mini is-view" @click="openEvidencePreview(requestDetailData)">Lihat</button>
                <a :href="getRequestEvidenceUrl(requestDetailData.id, true)" target="_blank" rel="noopener" class="btn-ev-mini is-dl">Unduh</a>
              </div>
            </div>
          </div>
        </div>

        <div class="modal-footer">
          <template v-if="isDcOrAdmin && requestDetailData.status === 'PENDING'">
            <button
              type="button"
              class="btn-table-action btn-act-approve"
              :disabled="submittingApproval"
              @click="showRequestDetailModal = false; approveSesuai(requestDetailData);"
            >
              ✓ Setujui (ACC)
            </button>
            <button
              type="button"
              class="btn-table-action btn-act-reject"
              :disabled="submittingApproval"
              @click="showRequestDetailModal = false; rejectRequest(requestDetailData);"
            >
              ✕ Tolak
            </button>
          </template>
          <template v-else-if="isDcOrAdmin && (requestDetailData.status === 'APPROVED_SESUAI' || requestDetailData.status === 'APPROVED_SWITCH')">
            <button
              type="button"
              class="btn-table-action btn-act-reject"
              :disabled="submittingApproval"
              @click="showRequestDetailModal = false; cancelCutiRequest(requestDetailData);"
            >
              Batalkan
            </button>
          </template>
          <button type="button" class="btn-secondary" @click="showRequestDetailModal = false">Tutup</button>
        </div>
      </div>
    </div>

    <!-- ─── MODAL PREVIEW EVIDENCE CUTI / CTSK / CTD ─── -->
    <div v-if="showEvidenceModal && evidenceModalData" class="modal-backdrop" @click.self="showEvidenceModal = false">
      <div class="modal-card ev-preview-modal-card">
        <div class="modal-head">
          <div>
            <h3 class="modal-title">
              {{ evidenceModalData.evidence_kind === 'pdf' ? 'Preview Dokumen PDF Evidence' : 'Preview Gambar Evidence' }}
            </h3>
            <span class="modal-sub-info">
              {{ evidenceModalData.nama }}
              <template v-if="evidenceModalData.request_type"> &bull; {{ getRequestTypeLabel(evidenceModalData.request_type, true) }}</template>
              <template v-if="evidenceModalData.evidence_original_name"> &bull; {{ evidenceModalData.evidence_original_name }}</template>
            </span>
          </div>
          <button type="button" class="modal-close-btn" @click="showEvidenceModal = false">&times;</button>
        </div>

        <div class="modal-body ev-modal-body">
          <div class="ev-modal-meta-strip">
            <span class="ev-meta-chip">
              Ukuran: <strong>{{ formatFileBytes(evidenceModalData.evidence_size) }}</strong>
            </span>
            <span
              v-if="evidenceModalData.evidence_original_size && evidenceModalData.evidence_savings_pct > 0"
              class="ev-meta-chip is-savings"
            >
              Hemat {{ evidenceModalData.evidence_savings_pct }}%
            </span>

            <button
              v-if="evidenceModalData.evidence_kind === 'image'"
              type="button"
              class="btn-ev-mini is-view ml-auto"
              @click="evidenceZoomFull = !evidenceZoomFull"
            >
              {{ evidenceZoomFull ? 'Fit Layar' : 'Perbesar 100%' }}
            </button>
          </div>

          <div v-if="evidenceModalData.evidence_kind === 'image'" class="ev-image-stage" :class="{ 'is-zoom': evidenceZoomFull }">
            <img
              :src="evidenceModalData.local_url || getRequestEvidenceUrl(evidenceModalData.id)"
              :alt="evidenceModalData.evidence_original_name || 'Evidence'"
              class="ev-stage-img"
              :class="{ 'is-zoom': evidenceZoomFull }"
            />
          </div>
          <div v-else class="ev-pdf-stage">
            <iframe
              :src="getRequestEvidenceUrl(evidenceModalData.id, false)"
              title="Preview PDF Evidence"
              class="ev-pdf-iframe"
            ></iframe>
          </div>
        </div>

        <div class="modal-footer">
          <a
            v-if="evidenceModalData.id"
            :href="getRequestEvidenceUrl(evidenceModalData.id, false)"
            target="_blank"
            rel="noopener"
            class="btn-secondary"
            style="text-decoration: none;"
          >
            Buka Tab Baru
          </a>
          <a
            v-if="evidenceModalData.id"
            :href="getRequestEvidenceUrl(evidenceModalData.id, true)"
            target="_blank"
            rel="noopener"
            class="btn-primary-theme"
            style="text-decoration: none;"
          >
            Unduh Evidence
          </a>
          <button type="button" class="btn-secondary" @click="showEvidenceModal = false">Tutup</button>
        </div>
      </div>
    </div>

    <ActionDialogModal
      v-model:open="actionDialog.open"
      :mode="actionDialog.mode"
      :variant="actionDialog.variant"
      :title="actionDialog.title"
      :message="actionDialog.message"
      :details="actionDialog.details"
      :input-label="actionDialog.inputLabel"
      :input-placeholder="actionDialog.inputPlaceholder"
      :input-required="actionDialog.inputRequired"
      :initial-input="actionDialog.initialInput"
      :confirm-text="actionDialog.confirmText"
      :cancel-text="actionDialog.cancelText"
      :loading="actionDialog.loading"
      @confirm="handleActionDialogConfirm"
    />

  </div>
</template>

<style scoped>
/* ─── BASE PAGE WRAPPER ─────────────────────────────────────────── */
.dc-cuti-page-wrap {
  display: flex;
  flex-direction: column;
  gap: 20px;
  width: 100%;
  max-width: 100%;
  box-sizing: border-box;
}

/* ─── 1. HEADER CARD SESUAI TEMA ────────────────────────────────── */
.dc-page-header-card {
  display: flex;
  justify-content: space-between;
  align-items: center;
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 16px;
  padding: 18px 24px;
  box-shadow: 0 2px 10px rgba(15, 23, 42, 0.04);
  flex-wrap: wrap;
  gap: 16px;
}
.dc-page-header-card.is-compact {
  padding: 10px 16px;
  border-radius: 12px;
  gap: 10px;
}
.dc-page-header-card.is-compact .dc-main-title {
  font-size: 1.08rem;
}
.dc-header-left {
  display: flex;
  flex-direction: column;
  gap: 6px;
}
.dc-brand-badges {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}
.brand-chip {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 3px 10px;
  border-radius: 99px;
  font-size: 0.74rem;
  font-weight: 700;
  letter-spacing: 0.02em;
  border: 1px solid transparent;
}
.chip-danantara {
  background: #f8fafc;
  border-color: #e2e8f0;
  color: #0f172a;
}
.danantara-dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  background: linear-gradient(180deg, #dc2626 50%, #0f172a 50%);
}
.chip-pln {
  background: #eff6ff;
  border-color: #bfdbfe;
  color: #1d4ed8;
}
.chip-iconnet {
  background: #f0fdf4;
  border-color: #bbf7d0;
  color: #15803d;
}
.dc-main-title {
  margin: 0;
  font-size: 1.4rem;
  font-weight: 800;
  color: #0f172a;
  letter-spacing: -0.02em;
}
.dc-main-subtitle {
  margin: 0;
  color: #64748b;
  font-size: 0.86rem;
  line-height: 1.4;
}
.dc-header-right {
  display: flex;
  align-items: center;
  gap: 10px;
}
.bmkg-telemetry-badge {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  background: #f8fafc;
  border: 1.5px solid #e2e8f0;
  border-radius: 8px;
  padding: 7px 12px;
  font-size: 0.82rem;
  font-weight: 700;
  color: #1e293b;
  height: 38px;
}
.sync-indicator {
  width: 7px;
  height: 7px;
  border-radius: 50%;
  background: #94a3b8;
}
.sync-indicator.synced {
  background: #10b981;
  box-shadow: 0 0 0 2px rgba(16, 185, 129, 0.25);
}
.btn-refresh-theme {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  height: 38px;
  padding: 0 14px;
  background: #2563eb;
  color: #ffffff;
  border: none;
  border-radius: 8px;
  font-size: 0.84rem;
  font-weight: 700;
  cursor: pointer;
  transition: all 0.15s ease;
  box-shadow: 0 2px 4px rgba(37, 99, 235, 0.2);
}
.btn-refresh-theme:hover {
  background: #1d4ed8;
}
.spin-anim {
  animation: spin 1s linear infinite;
}
@keyframes spin {
  from { transform: rotate(0deg); }
  to { transform: rotate(360deg); }
}

/* ─── 2. SEGMENTED NAVIGATION TABS ──────────────────────────────── */
.dc-nav-tab-container {
  max-width: 100%;
  padding-bottom: 6px;
  border-bottom: 1.5px solid #e2e8f0;
}
.dc-segmented-nav {
  display: flex;
  flex-wrap: wrap;
  gap: 5px;
  background: #f1f5f9;
  padding: 5px;
  border-radius: 12px;
  border: 1px solid #cbd5e1;
  width: fit-content;
  max-width: 100%;
}
.seg-tab-btn {
  display: inline-flex;
  align-items: center;
  gap: 7px;
  padding: 8px 14px;
  border: none;
  background: transparent;
  color: #64748b;
  font-weight: 600;
  font-size: 0.84rem;
  border-radius: 9px;
  cursor: pointer;
  white-space: nowrap;
  transition: all 0.18s ease;
  user-select: none;
}
.seg-tab-btn:hover {
  color: #1e293b;
  background: rgba(255, 255, 255, 0.6);
}
.seg-tab-btn.active {
  color: #2563eb;
  background: #ffffff;
  font-weight: 700;
  box-shadow: 0 2px 8px rgba(15, 23, 42, 0.08);
}
.seg-badge-count {
  background: #ef4444;
  color: #ffffff;
  font-size: 0.7rem;
  font-weight: 800;
  padding: 2px 7px;
  border-radius: 99px;
  margin-left: 2px;
}

/* ─── ALERTS ────────────────────────────────────────────────────── */
.theme-alert {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 12px 18px;
  border-radius: 10px;
  font-size: 0.88rem;
  font-weight: 600;
}
.alert-success {
  background: #ecfdf5;
  border: 1px solid #a7f3d0;
  color: #065f46;
}
.alert-danger {
  background: #fef2f2;
  border: 1px solid #fecaca;
  color: #991b1b;
}
.alert-close-btn {
  margin-left: auto;
  background: none;
  border: none;
  font-size: 1.2rem;
  cursor: pointer;
  color: inherit;
}

/* ─── KPI GRID CARDS ────────────────────────────────────────────── */
.dc-kpi-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
  gap: 14px;
}
.dc-kpi-card {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 12px;
  padding: 14px 18px;
  display: flex;
  flex-direction: column;
  gap: 3px;
  box-shadow: 0 1px 3px rgba(15, 23, 42, 0.04);
}
.border-blue { border-top: 4px solid #2563eb; }
.border-sky { border-top: 4px solid #0284c7; }
.border-amber { border-top: 4px solid #f59e0b; }
.border-purple { border-top: 4px solid #7030a0; }
.border-green { border-top: 4px solid #10b981; }
.border-red { border-top: 4px solid #ef4444; }

.kpi-label {
  font-size: 0.72rem;
  font-weight: 800;
  color: #64748b;
  letter-spacing: 0.04em;
}
.kpi-number {
  font-size: 1.45rem;
  font-weight: 900;
  color: #0f172a;
}
.kpi-unit {
  font-size: 0.8rem;
  font-weight: 600;
  color: #94a3b8;
}
.kpi-meta {
  font-size: 0.74rem;
  color: #94a3b8;
}
.text-red { color: #dc2626 !important; }
.text-green { color: #16a34a !important; }
.text-sky { color: #0284c7 !important; }
.text-amber { color: #d97706 !important; }
.text-purple { color: #7030a0 !important; }
.text-rose { color: #e11d48 !important; }

/* ─── SECTION CARD & TOOLBAR ────────────────────────────────────── */
.section-card {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 16px;
  padding: 20px;
  box-shadow: 0 2px 10px rgba(15, 23, 42, 0.04);
}
.section-card-header {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  margin-bottom: 14px;
}
.section-heading {
  margin: 0;
  font-size: 1.15rem;
  font-weight: 800;
  color: #0f172a;
}
.section-subheading {
  margin: 4px 0 0;
  font-size: 0.84rem;
  color: #64748b;
}

/* ─── MATRIKS STATUS SELECTOR BAR ───────────────────────────────── */
.matrix-status-header-card {
  display: flex;
  justify-content: space-between;
  align-items: center;
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 14px;
  padding: 12px 18px;
  box-shadow: 0 1px 3px rgba(15, 23, 42, 0.04);
  flex-wrap: wrap;
  gap: 12px;
}
.matrix-status-selector {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}
.matrix-status-pill {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  height: 40px;
  padding: 0 16px;
  border-radius: 99px;
  border: 1.5px solid #e2e8f0;
  background: #f8fafc;
  color: #475569;
  font-weight: 700;
  font-size: 0.86rem;
  cursor: pointer;
  transition: all 0.15s ease;
}
.matrix-status-pill:hover {
  background: #ffffff;
  border-color: #cbd5e1;
}
.matrix-status-pill.active {
  background: #2563eb;
  border-color: #2563eb;
  color: #ffffff;
  box-shadow: 0 2px 6px rgba(37, 99, 235, 0.25);
}
.status-indicator-dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;
}
.dot-pending { background: #f59e0b; }
.dot-approved { background: #10b981; }

.status-pill-badge {
  font-size: 0.72rem;
  font-weight: 800;
  padding: 2px 8px;
  border-radius: 99px;
}
.badge-pending {
  background: #fef3c7;
  color: #b45309;
}
.matrix-status-pill.active .badge-pending {
  background: rgba(255, 255, 255, 0.25);
  color: #ffffff;
}
.badge-approved {
  background: #d1fae5;
  color: #065f46;
}
.matrix-status-pill.active .badge-approved {
  background: rgba(255, 255, 255, 0.25);
  color: #ffffff;
}

.matrix-viewmode-toggle {
  display: flex;
  background: #f1f5f9;
  padding: 4px;
  border-radius: 10px;
  gap: 4px;
}
.view-mode-btn {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 6px 12px;
  border: none;
  background: transparent;
  color: #64748b;
  font-size: 0.8rem;
  font-weight: 600;
  border-radius: 7px;
  cursor: pointer;
}
.view-mode-btn.active {
  background: #ffffff;
  color: #0f172a;
  font-weight: 700;
  box-shadow: 0 1px 4px rgba(15, 23, 42, 0.08);
}

/* ─── MATRIX TOOLBAR HEADER ─────────────────────────────────────── */
.matrix-toolbar-header {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 14px;
  padding-bottom: 14px;
  border-bottom: 1px solid #f1f5f9;
}
.month-nav-group {
  display: flex;
  align-items: center;
  gap: 6px;
}
.btn-month-nav {
  height: 38px;
  width: 38px;
  padding: 0;
  line-height: 1;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  border: 1.5px solid #e2e8f0;
  background: #ffffff;
  border-radius: 8px;
  font-weight: 800;
  cursor: pointer;
  color: #475569;
}
.btn-month-nav:hover {
  background: #f8fafc;
  border-color: #cbd5e1;
}
.btn-month-quick {
  height: 38px;
  padding: 0 10px;
  border: 1.5px solid #e2e8f0;
  background: #ffffff;
  border-radius: 8px;
  font-size: 0.78rem;
  font-weight: 700;
  color: #475569;
  cursor: pointer;
  white-space: nowrap;
}
.btn-month-quick:hover {
  background: #f8fafc;
  border-color: #94a3b8;
}
.btn-month-quick.active {
  background: #eff6ff;
  border-color: #3b82f6;
  color: #1d4ed8;
}
.month-selector-wrap {
  display: flex;
  align-items: center;
  gap: 6px;
}
.matrix-select {
  width: auto;
  max-width: 240px;
  height: 38px;
  margin-top: 0;
  padding: 0 12px;
  border: 1.5px solid #e2e8f0;
  border-radius: 8px;
  background: #ffffff;
  font-size: 0.85rem;
  font-weight: 700;
  color: #0f172a;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  cursor: pointer;
}
.matrix-year-input {
  height: 38px;
  width: 76px;
  margin-top: 0;
  padding: 0 8px;
  border: 1.5px solid #e2e8f0;
  border-radius: 8px;
  text-align: center;
  font-size: 0.85rem;
  font-weight: 700;
  color: #0f172a;
}

.matrix-filter-group {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
}
.filter-layanan-wrap {
  display: flex;
  align-items: center;
  gap: 6px;
}
.filter-micro-label {
  font-size: 0.74rem;
  font-weight: 800;
  color: #64748b;
}

.matrix-search-box {
  display: flex;
  align-items: center;
  gap: 6px;
  height: 38px;
  padding: 0 12px;
  background: #f8fafc;
  border: 1.5px solid #e2e8f0;
  border-radius: 8px;
}
.matrix-search-input {
  border: none;
  background: transparent;
  font-size: 0.84rem;
  color: #0f172a;
  outline: none;
  width: 170px;
  height: 100%;
  margin-top: 0;
  padding: 0;
  box-shadow: none;
}
.matrix-search-input:focus {
  outline: none;
  box-shadow: none;
}
.btn-clear-search {
  background: none;
  border: none;
  font-size: 1.1rem;
  color: #94a3b8;
  cursor: pointer;
}

.checkbox-naker-toggle {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font-size: 0.82rem;
  font-weight: 600;
  color: #475569;
  text-transform: none;
  letter-spacing: normal;
  margin-bottom: 0;
  cursor: pointer;
}
.checkbox-naker-toggle input {
  width: 16px;
  height: 16px;
  margin: 0;
  padding: 0;
  accent-color: #2563eb;
  cursor: pointer;
  flex-shrink: 0;
}

.btn-export-excel {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  height: 38px;
  padding: 0 14px;
  background: #10b981;
  color: #ffffff;
  border: none;
  border-radius: 8px;
  font-weight: 700;
  font-size: 0.82rem;
  cursor: pointer;
  transition: all 0.15s ease;
}
.btn-export-excel:hover {
  background: #059669;
}

/* ─── LEGEND BAR ────────────────────────────────────────────────── */
.matrix-legend-bar {
  display: flex;
  align-items: center;
  gap: 16px;
  padding: 10px 0;
  border-bottom: 1px solid #f1f5f9;
  flex-wrap: wrap;
  font-size: 0.78rem;
}
.legend-item {
  display: flex;
  align-items: center;
  gap: 6px;
}
.legend-badge {
  display: inline-block;
  padding: 2px 8px;
  border-radius: 5px;
  font-weight: 800;
  font-size: 0.74rem;
}
.legend-hint {
  margin-left: auto;
  color: #64748b;
  font-size: 0.76rem;
}

/* ─── TABLE KALENDER MATRIKS (EXCEL VIEW) ───────────────────────── */
.matrix-table-scroll-wrapper {
  position: relative;
  overflow-x: auto;
  overflow-y: auto;
  max-height: 720px;
  margin-top: 10px;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
}
.matrix-grid-table {
  width: max-content;
  min-width: 100%;
  table-layout: fixed;
  border-collapse: separate;
  border-spacing: 0;
  font-size: 0.76rem;
  text-align: center;
}

/* Colgroup column widths */
.col-width-no { width: 40px; }
.col-width-nama { width: 235px; }
.col-width-sip { width: 150px; }
.col-width-finger { width: 92px; }
.col-width-jk { width: 82px; }
.col-width-level { width: 78px; }
.col-width-layanan { width: 175px; }
.col-width-tl { width: 185px; }
.col-width-sisa { width: 54px; }
.col-width-day { width: 38px; }
.col-width-sum { width: 46px; }
.col-width-cek { width: 64px; }

/* Sticky Headers Top */
.matrix-grid-table thead th {
  position: sticky;
  top: 0;
  z-index: 10;
  background: #0d9488;
  color: #ffffff;
  border-bottom: 1px solid #0f766e;
  border-right: 1px solid rgba(255, 255, 255, 0.22);
  font-weight: 700;
  padding: 4px 2px;
  text-align: center;
  vertical-align: middle;
  letter-spacing: 0.02em;
}
.matrix-grid-table tbody td {
  text-align: center;
  vertical-align: middle;
}
.header-level-1 th {
  top: 0;
  height: 32px;
  background: #0f172a !important;
  color: #f8fafc !important;
  font-size: 0.78rem;
  letter-spacing: 0.04em;
  z-index: 20;
  border-right: 1px solid #1e293b !important;
}
.header-level-2 th {
  top: 32px;
  height: 25px;
  background: #009999 !important;
  color: #ffffff !important;
  font-size: 0.7rem;
  z-index: 18;
}
.header-level-3 th {
  top: 57px;
  height: 24px;
  background: #008b8b !important;
  color: #ffffff !important;
  font-weight: 800;
  font-size: 0.74rem;
  z-index: 16;
}
.header-level-2 th.is-weekend-head,
.header-level-3 th.is-weekend-head {
  background: #dc2626 !important;
  color: #ffffff !important;
  font-weight: 800 !important;
}
.banner-layanan-yellow {
  display: inline-block;
  background: #fef08a;
  color: #0f172a;
  font-weight: 900;
  font-size: 0.72rem;
  padding: 2px 8px;
  border-radius: 5px;
  max-width: 215px;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

/* Sticky Left Profile Columns (Headers Intersection: Top + Left) */
.th-sticky-col {
  position: sticky;
  border-right: 1px solid rgba(255, 255, 255, 0.25) !important;
}
.header-level-1 th.th-sticky-col {
  z-index: 30 !important;
  background: #0f172a !important;
  color: #f8fafc !important;
  border-right: 1px solid #1e293b !important;
}
.header-level-2 th.th-sticky-col {
  z-index: 28 !important;
  background: #009999 !important;
  color: #ffffff !important;
}
.header-level-3 th.th-sticky-col {
  z-index: 26 !important;
  background: #008b8b !important;
  color: #ffffff !important;
}

/* Sticky Body & Footer Left Columns */
.td-sticky-col {
  position: sticky;
  z-index: 8 !important;
  background: #ffffff !important;
  border-right: 1px solid #e2e8f0 !important;
  border-bottom: 1px solid #e2e8f0;
}
.footer-row .td-sticky-col {
  z-index: 16 !important;
}

/* Exact Coordinates for Sticky Columns */
.col-no {
  left: 0px !important;
  width: 40px !important;
  min-width: 40px !important;
  max-width: 40px !important;
  text-align: center !important;
}
.col-nama {
  left: 40px !important;
  width: 235px !important;
  min-width: 235px !important;
  max-width: 235px !important;
  text-align: left !important;
  padding: 4px 8px !important;
}
.mode-full-excel .col-nama {
  border-right: 2px solid #cbd5e1 !important;
  box-shadow: 4px 0 8px -2px rgba(15, 23, 42, 0.12);
}
.col-layanan {
  left: 275px !important;
  width: 175px !important;
  min-width: 175px !important;
  max-width: 175px !important;
  text-align: left !important;
  padding: 4px 8px !important;
}
.col-sisa {
  left: 450px !important;
  width: 54px !important;
  min-width: 54px !important;
  max-width: 54px !important;
  text-align: center !important;
  padding: 4px 2px !important;
  border-right: 2px solid #cbd5e1 !important;
  box-shadow: 4px 0 8px -2px rgba(15, 23, 42, 0.12);
}
.header-level-1 th.col-sisa {
  border-right: 2px solid #334155 !important;
}

.naker-sub-meta {
  font-size: 0.65rem;
  color: #64748b;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  margin-top: 1px;
}
.layanan-badges-micro {
  display: flex;
  align-items: center;
  gap: 4px;
  margin-top: 2px;
}
.td-excel-meta, .td-layanan-cell, .td-sisa-cell {
  border-right: 1px solid #e2e8f0;
  border-bottom: 1px solid #e2e8f0;
  padding: 4px 6px;
  background: #ffffff;
  font-size: 0.72rem;
}
.td-layanan-cell {
  text-align: left !important;
}
.tl-cell {
  text-align: left !important;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}
.badge-level {
  display: inline-block;
  padding: 1px 5px;
  border-radius: 4px;
  font-size: 0.64rem;
  font-weight: 800;
}
.lvl-cso { background: #ecfeff; color: #0e7490; border: 1px solid #a5f3fc; }
.lvl-non { background: #f3e8ff; color: #6b21a8; border: 1px solid #d8b4fe; }
.jk-w-excel { background: #f4b083 !important; color: #0f172a !important; }
.jk-p-excel { background: #cbd5e1 !important; color: #0f172a !important; }

/* Footer Label Cell */
.footer-label-cell {
  font-size: 0.71rem;
  font-weight: 800;
  color: #1e293b;
  white-space: nowrap;
}
.footer-col-base {
  background: #f8fafc !important;
  border-right: 1px solid #e2e8f0;
  border-bottom: 1px solid #cbd5e1;
}

.naker-name-text {
  font-weight: 700;
  color: #0f172a;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  display: block;
}
.layanan-short, .tl-short {
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  display: block;
  font-size: 0.72rem;
  color: #475569;
  font-weight: 600;
}

/* Weekend highlighting */
.is-weekend-col {
  background-color: #fff5f5 !important;
}
.is-weekend-text {
  color: #ef4444 !important;
  font-weight: 800;
}
.is-weekend-head {
  background: #dc2626 !important;
  color: #ffffff !important;
  font-weight: 800 !important;
}
.th-day-name {
  font-size: 0.67rem;
  font-weight: 700;
  text-transform: uppercase;
  padding: 4px 2px !important;
  text-align: center !important;
}
.th-day-number {
  font-size: 0.74rem;
  font-weight: 800;
  padding: 4px 2px !important;
  text-align: center !important;
}

/* Cells */
.matrix-cell {
  width: 38px;
  min-width: 38px;
  max-width: 38px;
  height: 32px;
  padding: 3px 2px;
  border-right: 1px solid #e2e8f0;
  border-bottom: 1px solid #e2e8f0;
  background: #ffffff;
  position: relative;
}
.matrix-row:hover td {
  background-color: #f8fafc;
}
.matrix-cell.clickable {
  cursor: pointer;
  transition: background-color 0.12s ease;
}
.matrix-cell.clickable:hover {
  background-color: #e0f2fe !important;
}
.cell-empty-hover {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 100%;
  height: 100%;
  color: #cbd5e1;
}
.hover-add-icon {
  display: none;
  font-size: 0.95rem;
  font-weight: 800;
  color: #2563eb;
}
.matrix-cell.clickable:hover .empty-dot {
  display: none;
}
.matrix-cell.clickable:hover .hover-add-icon {
  display: inline-block;
}

/* Cell Pills: L, CUTI, CTD, ACTUAL, FORECAST */
.cell-pill {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 100%;
  height: 24px;
  border-radius: 6px;
  font-weight: 800;
  font-size: 0.72rem;
  letter-spacing: 0.02em;
  box-shadow: 0 1px 2px rgba(15, 23, 42, 0.12);
  position: relative;
  user-select: none;
}
.pill-l, .badge-l {
  background: #000000;
  color: #ffffff;
}
.pill-cuti, .badge-cuti {
  background: #7030a0;
  color: #ffffff;
}
.pill-ctd, .badge-ctd {
  background: #e11d48;
  color: #ffffff;
}
.pill-ctsk, .badge-ctsk {
  background: #65a30d;
  color: #ffffff;
}
.pill-pending {
  box-shadow: 0 0 0 1.5px rgba(245, 158, 11, 0.4), 0 1px 2px rgba(0, 0, 0, 0.08);
}
.pill-forecast {
  box-shadow: 0 1px 3px rgba(37, 99, 235, 0.25);
}
.pill-actual {
  background: #059669 !important;
  color: #ffffff !important;
  box-shadow: 0 1px 3px rgba(5, 150, 105, 0.35);
  border: 1px solid #10b981;
}
.pill-badge-check {
  font-size: 0.65rem;
  margin-left: 2px;
  font-weight: 900;
}
.pill-badge-sw {
  font-size: 0.65rem;
  margin-left: 2px;
}
.cell-sum-l, .text-off-black {
  color: #0f172a !important;
  font-weight: 800;
}
.cell-sum-cuti {
  color: #7030a0 !important;
  font-weight: 800;
}
.cell-sum-ctd {
  color: #e11d48 !important;
  font-weight: 800;
}
.cell-sum-ctsk, .text-ctsk {
  color: #4d7c0f !important;
  font-weight: 800;
}
.cell-sum-all {
  color: #0f172a !important;
  font-weight: 900;
}
.cell-sum-onduty {
  color: #0369a1 !important;
  font-weight: 900;
}
.footer-sum-cell {
  text-align: center;
  padding: 3px 2px;
  border-right: 1px solid #e2e8f0;
}
.footer-sum-total {
  text-align: center;
  padding: 3px 6px;
  border-right: 1px solid #cbd5e1;
  font-size: 0.76rem;
  background: #f8fafc;
}
.badge-switch {
  background: #eff6ff;
  border: 1px solid #bfdbfe;
  color: #1d4ed8;
}
.badge-pending-demo {
  background: #fef3c7;
  border: 1px dashed #d97706;
  color: #b45309;
}
.badge-forecast-demo {
  background: #dbeafe;
  border: 1px solid #93c5fd;
  color: #1d4ed8;
}
.badge-actual-demo {
  background: #d1fae5;
  border: 1px solid #6ee7b7;
  color: #047857;
}
.dot-actual { background: #059669; }
.badge-actual { background: #d1fae5; color: #047857; }
.btn-act-company-batch {
  height: 38px;
  padding: 0 14px;
  background: #059669;
  color: #ffffff;
  border: none;
  border-radius: 8px;
  font-weight: 700;
  font-size: 0.82rem;
  cursor: pointer;
  display: inline-flex;
  align-items: center;
  gap: 6px;
  transition: all 0.15s ease;
  white-space: nowrap;
}
.btn-act-company-batch:hover {
  background: #047857;
}

/* ─── MODAL CELL EDITOR STYLES (EASY-USE) ────────────────────────── */
.modal-card-editor {
  max-width: 560px;
  width: 100%;
  border-radius: 14px;
  box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.12), 0 10px 10px -5px rgba(0, 0, 0, 0.04);
}
.editor-header-icon {
  font-size: 1.35rem;
}
.modal-sub-info {
  font-size: 0.8rem;
  color: #64748b;
  font-weight: 600;
  display: block;
  margin-top: 2px;
}

/* 1. Date Range & Duration Bar */
.easy-date-range-bar {
  display: flex;
  flex-direction: column;
  gap: 10px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
  padding: 12px 14px;
  margin-bottom: 14px;
}
.edr-dates {
  display: flex;
  align-items: center;
  gap: 10px;
}
.edr-field {
  flex: 1;
  display: flex;
  flex-direction: column;
  gap: 3px;
}
.edr-lbl {
  font-size: 0.68rem;
  font-weight: 800;
  color: #64748b;
  letter-spacing: 0.03em;
}
.edr-date-input {
  height: 36px;
  padding: 0 10px;
  border: 1px solid #cbd5e1;
  border-radius: 7px;
  background: #ffffff;
  font-size: 0.84rem;
  font-weight: 600;
  color: #1e293b;
  width: 100%;
}
.edr-date-input:focus {
  outline: none;
  border-color: #2563eb;
  box-shadow: 0 0 0 2px rgba(37, 99, 235, 0.15);
}
.edr-sep {
  font-size: 0.78rem;
  font-weight: 700;
  color: #94a3b8;
  margin-top: 14px;
}
.edr-duration-chips {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  padding-top: 8px;
  border-top: 1px dashed #e2e8f0;
}
.edr-dur-badge {
  font-size: 0.76rem;
  font-weight: 800;
  color: #2563eb;
  background: #eff6ff;
  border: 1px solid #bfdbfe;
  padding: 3px 8px;
  border-radius: 6px;
}
.edr-quick-btns {
  display: flex;
  align-items: center;
  gap: 6px;
}
.btn-dur-chip {
  height: 26px;
  padding: 0 9px;
  font-size: 0.72rem;
  font-weight: 700;
  border: 1px solid #cbd5e1;
  background: #ffffff;
  color: #475569;
  border-radius: 5px;
  cursor: pointer;
  transition: all 0.12s ease;
}
.btn-dur-chip:hover {
  background: #f1f5f9;
  border-color: #94a3b8;
}
.btn-dur-chip.active {
  background: #2563eb;
  border-color: #2563eb;
  color: #ffffff;
}

/* Alert Indikator Geser Tanggal */
.edr-shift-alert {
  display: flex;
  align-items: flex-start;
  gap: 10px;
  background: #f0fdf4;
  border: 1px solid #bbf7d0;
  border-radius: 9px;
  padding: 10px 12px;
  margin-bottom: 12px;
  animation: shiftFadeIn 0.2s ease-out;
}
@keyframes shiftFadeIn {
  from { opacity: 0; transform: translateY(-3px); }
  to { opacity: 1; transform: translateY(0); }
}
.shift-alert-icon {
  font-size: 1.2rem;
  line-height: 1.2;
}
.shift-alert-content {
  flex: 1;
}
.shift-alert-title {
  font-size: 0.78rem;
  font-weight: 800;
  color: #166534;
  margin-bottom: 2px;
}
.shift-alert-desc {
  font-size: 0.71rem;
  color: #15803d;
  line-height: 1.35;
}

/* 2. Quick Actions Card */
.quick-actions-card {
  background: #ffffff;
  border: 1.5px solid #dbeafe;
  border-radius: 12px;
  padding: 12px;
  margin-bottom: 12px;
  box-shadow: 0 2px 4px rgba(37, 99, 235, 0.04);
}
.qac-title-wrap {
  display: flex;
  flex-direction: column;
  gap: 2px;
  margin-bottom: 10px;
}
.qac-title {
  font-size: 0.76rem;
  font-weight: 900;
  color: #1e3a8a;
  letter-spacing: 0.02em;
}
.qac-hint {
  font-size: 0.69rem;
  color: #64748b;
}
.quick-btn-grid {
  display: flex;
  flex-direction: column;
  gap: 7px;
}
.btn-quick-preset {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 8px 12px;
  border: 1.5px solid #e2e8f0;
  border-radius: 9px;
  background: #ffffff;
  cursor: pointer;
  transition: all 0.15s ease;
  text-align: left;
  width: 100%;
}
.btn-quick-preset:hover {
  transform: translateY(-1px);
  box-shadow: 0 3px 6px rgba(0, 0, 0, 0.06);
}
.btn-preset-off:hover {
  border-color: #0f172a;
  background: #f1f5f9;
}
.btn-preset-cuti:hover {
  border-color: #d97706;
  background: #fffbeb;
}
.btn-preset-ctd:hover {
  border-color: #e11d48;
  background: #fff1f2;
}
.btn-preset-actual:hover {
  border-color: #059669;
  background: #ecfdf5;
}
.btn-preset-clear:hover {
  border-color: #f87171;
  background: #fef2f2;
}
.preset-icon-box {
  width: 44px;
  height: 32px;
  border-radius: 6px;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 0.76rem;
  font-weight: 900;
  color: #ffffff;
  flex-shrink: 0;
}
.preset-icon-box.bg-black-off { background: #000000; }
.preset-icon-box.bg-sky { background: #0284c7; }
.preset-icon-box.bg-amber { background: #d97706; }
.preset-icon-box.bg-rose { background: #e11d48; }
.preset-icon-box.bg-emerald { background: #059669; }
.preset-icon-box.bg-slate { background: #64748b; }
.preset-text-wrap {
  flex: 1;
}
.preset-name {
  font-size: 0.84rem;
  font-weight: 700;
  color: #0f172a;
}
.preset-sub {
  font-size: 0.68rem;
  color: #64748b;
  margin-top: 1px;
}
.kbd-badge {
  font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
  font-size: 0.65rem;
  font-weight: 700;
  color: #64748b;
  background: #f1f5f9;
  border: 1px solid #cbd5e1;
  padding: 2px 6px;
  border-radius: 4px;
  flex-shrink: 0;
}

/* 3. Advanced Custom Collapsible */
.custom-details-toggle-wrap {
  text-align: center;
  margin-bottom: 10px;
}
.btn-toggle-custom {
  background: none;
  border: none;
  font-size: 0.74rem;
  font-weight: 700;
  color: #2563eb;
  cursor: pointer;
  padding: 4px 8px;
  border-radius: 6px;
}
.btn-toggle-custom:hover {
  background: #eff6ff;
  text-decoration: underline;
}
.advanced-custom-section {
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
  padding: 12px;
  display: flex;
  flex-direction: column;
  gap: 12px;
  margin-bottom: 12px;
}
.custom-row {
  display: flex;
  flex-direction: column;
  gap: 5px;
}
.custom-row-label {
  font-size: 0.69rem;
  font-weight: 800;
  color: #475569;
  letter-spacing: 0.02em;
}
.segmented-pill-group {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}
.btn-seg-pill {
  flex: 1 1 120px;
  height: 34px;
  padding: 0 10px;
  border: 1.5px solid #cbd5e1;
  background: #ffffff;
  border-radius: 7px;
  font-size: 0.76rem;
  font-weight: 700;
  color: #334155;
  cursor: pointer;
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 6px;
  transition: all 0.12s ease;
}
.btn-seg-pill:hover {
  background: #f1f5f9;
  border-color: #94a3b8;
}
.btn-seg-pill.active {
  background: #eff6ff;
  border-color: #2563eb;
  color: #1d4ed8;
  box-shadow: 0 0 0 1px #2563eb;
}
.pill-dot {
  width: 7px;
  height: 7px;
  border-radius: 50%;
}
.pill-dot.bg-black-off { background: #000000; }
.pill-dot.bg-sky { background: #0284c7; }
.pill-dot.bg-amber { background: #d97706; }
.pill-dot.bg-rose { background: #e11d48; }
.pill-dot.bg-lime { background: #65a30d; }

.quick-tags-row {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 5px;
  margin-top: 4px;
}
.quick-tags-hint {
  font-size: 0.68rem;
  color: #64748b;
  font-weight: 600;
}
.btn-tag-chip {
  font-size: 0.68rem;
  font-weight: 600;
  color: #3b82f6;
  background: #eff6ff;
  border: 1px solid #bfdbfe;
  padding: 2px 7px;
  border-radius: 4px;
  cursor: pointer;
  transition: all 0.1s ease;
}
.btn-tag-chip:hover {
  background: #dbeafe;
}
.custom-save-action {
  padding-top: 6px;
}
.btn-save-custom {
  width: 100%;
  height: 38px;
  font-size: 0.82rem;
  font-weight: 700;
  border-radius: 8px;
}

/* Footer Keyboard Hints */
.footer-kbd-hints {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
}
.hint-kbd-item {
  font-size: 0.68rem;
  color: #64748b;
  display: inline-flex;
  align-items: center;
  gap: 3px;
}
.hint-kbd-item kbd {
  font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
  font-size: 0.64rem;
  font-weight: 700;
  background: #f1f5f9;
  border: 1px solid #cbd5e1;
  padding: 1px 4px;
  border-radius: 3px;
  color: #334155;
}
.cell-empty {
  color: #cbd5e1;
  font-size: 0.9rem;
}

/* Badges JK & Sisa Cuti */
.badge-jk {
  display: inline-block;
  padding: 1px 4px;
  border-radius: 3px;
  font-weight: 700;
  font-size: 0.68rem;
}
.jk-w { background: #fdf2f8; color: #db2777; }
.jk-p { background: #eff6ff; color: #2563eb; }

.badge-sisa-cuti {
  display: inline-block;
  padding: 1px 5px;
  border-radius: 99px;
  font-weight: 800;
  font-size: 0.7rem;
}
.sisa-aman { background: #d1fae5; color: #065f46; }
.sisa-tipis { background: #fee2e2; color: #991b1b; }

/* Summary Columns */
.th-summary-col {
  width: 46px;
  min-width: 46px;
  font-weight: 800;
}
.sum-head-l {
  background: #000000 !important;
  color: #ffffff !important;
}
.sum-head-cuti {
  background: #7030a0 !important;
  color: #ffffff !important;
}
.sum-head-ctd {
  background: #e11d48 !important;
  color: #ffffff !important;
}
.sum-head-ctsk {
  background: #65a30d !important;
  color: #ffffff !important;
}
.td-summary-val {
  background: #f8fafc;
  border-right: 1px solid #e2e8f0;
  border-bottom: 1px solid #e2e8f0;
  font-size: 0.75rem;
}
.cell-over-limit {
  background: #ffc7ce !important;
  color: #9c0006 !important;
}
.cek-badge {
  display: inline-block;
  padding: 1px 6px;
  border-radius: 5px;
  font-size: 0.65rem;
  font-weight: 800;
}
.cek-ok { background: #dcfce7; color: #166534; }
.cek-warn { background: #fee2e2; color: #991b1b; }
.cek-idle { color: #94a3b8; }

/* Sticky Footer Rows (6 stacked 26px rows = 156px) */
.footer-row td {
  position: sticky;
  z-index: 9;
  height: 26px;
  padding: 2px 4px;
  border-top: 1px solid #cbd5e1;
  border-right: 1px solid #cbd5e1;
  font-size: 0.72rem;
}
.footer-row-l td { bottom: 130px; background: #f8fafc !important; }
.footer-row-cuti td { bottom: 104px; background: #f5f3ff !important; }
.footer-row-ctd td { bottom: 78px; background: #fff1f2 !important; }
.footer-row-ctsk td { bottom: 52px; background: #f7fee7 !important; }
.footer-row-all td { bottom: 26px; background: #f1f5f9 !important; border-top: 1.5px solid #94a3b8; }
.footer-row-onduty td { bottom: 0; background: #e0f2fe !important; border-top: 1.5px solid #0284c7; border-bottom: 2px solid #0284c7; }

.footer-row-l .footer-label-cell,
.footer-row-l .td-sticky-col { background: #f1f5f9 !important; color: #0f172a; }
.footer-row-cuti .footer-label-cell,
.footer-row-cuti .td-sticky-col { background: #f3e8ff !important; color: #7030a0; }
.footer-row-ctd .footer-label-cell,
.footer-row-ctd .td-sticky-col { background: #ffe4e6 !important; color: #be123c; }
.footer-row-ctsk .footer-label-cell,
.footer-row-ctsk .td-sticky-col { background: #ecfccb !important; color: #3f6212; }
.footer-row-all .footer-label-cell,
.footer-row-all .td-sticky-col { background: #e2e8f0 !important; color: #0f172a; }
.footer-row-onduty .footer-label-cell,
.footer-row-onduty .td-sticky-col { background: #00b0f0 !important; color: #ffffff; }

.flex-between {
  display: flex;
  justify-content: space-between;
  align-items: center;
}
.flex-align-center {
  display: flex;
  align-items: center;
}
.flex-wrap {
  flex-wrap: wrap;
}
.gap-8 {
  gap: 8px;
}
.gap-12 {
  gap: 12px;
}

.flex-col-gap-4 {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 3px;
}
.actual-chip {
  background: #d1fae5 !important;
  color: #065f46 !important;
  border: 1px solid #6ee7b7;
}
.btn-actual {
  background: #059669;
  color: #ffffff;
}
.btn-act-actual {
  background: #d1fae5;
  color: #065f46;
  border: 1px solid #6ee7b7;
}
.btn-act-actual:hover:not(:disabled) {
  background: #a7f3d0;
}

/* ─── EMPTY & LOADING OVERLAYS ───────────────────────────────────── */
.matrix-loading-overlay {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 12px;
  padding: 60px 20px;
  color: #475569;
  font-weight: 700;
}
.empty-matrix-box {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  padding: 60px 20px;
  text-align: center;
}
.empty-glyph {
  font-size: 2.2rem;
  margin-bottom: 8px;
}
.empty-matrix-row-td {
  padding: 44px 24px !important;
  text-align: center;
  background: #f8fafc;
  border-bottom: 1px solid #e2e8f0;
}
.empty-matrix-inline-box {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 16px;
  padding: 12px 24px;
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.05);
}
.empty-glyph-mini {
  font-size: 2rem;
}
.empty-matrix-inline-text {
  text-align: left;
}
.empty-title {
  font-size: 0.92rem;
  font-weight: 600;
  color: #1e293b;
  margin-bottom: 2px;
}
.empty-sub {
  font-size: 0.78rem;
  color: #64748b;
}

/* ─── GENERAL FORM & INPUTS ──────────────────────────────────────── */
.form-card-wrap {
  max-width: 780px;
  margin: 0 auto;
}
.form-header-box {
  display: flex;
  align-items: center;
  gap: 12px;
  margin-bottom: 16px;
  padding-bottom: 14px;
  border-bottom: 1px solid #f1f5f9;
}
.form-header-box.compact .section-heading {
  font-size: 1.05rem;
}
.form-icon-circle {
  width: 40px;
  height: 40px;
  border-radius: 11px;
  background: #eff6ff;
  color: #1d4ed8;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 1.3rem;
  flex-shrink: 0;
}
.form-head-meta {
  min-width: 0;
}
.ctd-icon { background: #fef2f2; color: #dc2626; }

.dc-form-grid {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 14px;
}
.span-2 { grid-column: span 2; }

.theme-form-label {
  display: block;
  font-size: 0.78rem;
  font-weight: 700;
  color: #334155;
  text-transform: none;
  letter-spacing: normal;
  margin-bottom: 6px;
}
.theme-form-input {
  width: 100%;
  height: 40px;
  margin-top: 0;
  padding: 0 12px;
  border: 1.5px solid #cbd5e1;
  border-radius: 10px;
  font-size: 0.88rem;
  color: #0f172a;
  background: #ffffff;
  outline: none;
  box-sizing: border-box;
}
select.theme-form-input {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  cursor: pointer;
}
.theme-form-input:focus {
  border-color: #2563eb;
  box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.15);
}
.textarea-input {
  height: auto !important;
  padding: 10px 12px;
}
.form-tip-text {
  display: block;
  font-size: 0.74rem;
  color: #64748b;
  margin-top: 4px;
}

.naker-stats-banner {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(120px, 1fr));
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
  padding: 9px 14px;
  gap: 12px;
}
.ns-col {
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}
.ns-lbl {
  font-size: 0.68rem;
  font-weight: 700;
  color: #64748b;
}
.ns-val {
  font-size: 0.86rem;
  font-weight: 800;
  color: #0f172a;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.btn-primary-theme {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 8px;
  height: 42px;
  padding: 0 20px;
  background: #2563eb;
  color: #ffffff;
  border: none;
  border-radius: 9px;
  font-weight: 700;
  font-size: 0.9rem;
  cursor: pointer;
  transition: all 0.15s ease;
}
.btn-primary-theme:hover:not(:disabled) {
  background: #1d4ed8;
  transform: translateY(-1px);
  box-shadow: 0 4px 12px rgba(37, 99, 235, 0.24);
}
.btn-primary-theme:disabled {
  opacity: 0.55;
  cursor: not-allowed;
  box-shadow: none;
}

.btn-danger-theme {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 8px;
  height: 42px;
  padding: 0 20px;
  background: #dc2626;
  color: #ffffff;
  border: none;
  border-radius: 9px;
  font-weight: 700;
  font-size: 0.9rem;
  cursor: pointer;
  transition: all 0.15s ease;
}
.btn-danger-theme:hover:not(:disabled) {
  background: #b91c1c;
  transform: translateY(-1px);
  box-shadow: 0 4px 12px rgba(220, 38, 38, 0.24);
}
.btn-danger-theme:disabled {
  opacity: 0.55;
  cursor: not-allowed;
  box-shadow: none;
}

.form-action-row {
  display: flex;
  align-items: center;
  justify-content: flex-end;
  gap: 12px;
  margin-top: 6px;
  padding-top: 16px;
  border-top: 1px solid #f1f5f9;
}
.btn-submit-req,
.btn-submit-ctd {
  min-width: 220px;
  height: 44px;
  padding: 0 24px;
  border-radius: 10px;
  font-size: 0.92rem;
}

/* ─── DC APPROVAL STATUS BAR & FILTER TOOLBAR ──────────────────── */
.approval-status-bar {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin-bottom: 12px;
}
.approval-status-pill {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  padding: 6px 14px;
  border-radius: 99px;
  font-size: 0.8rem;
  font-weight: 700;
  border: 1.5px solid #e2e8f0;
  background: #ffffff;
  color: #475569;
  cursor: pointer;
  transition: all 0.15s ease;
}
.approval-status-pill:hover {
  background: #f8fafc;
  border-color: #cbd5e1;
}
.approval-status-pill.active {
  border-color: #2563eb;
  background: #eff6ff;
  color: #1d4ed8;
  box-shadow: 0 1px 2px rgba(37, 99, 235, 0.08);
}
.status-indicator-dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  flex-shrink: 0;
}
.dot-pending { background: #f59e0b; }
.dot-approved { background: #10b981; }
.dot-switch { background: #2563eb; }
.dot-rejected { background: #ef4444; }

.status-pill-badge {
  font-size: 0.72rem;
  padding: 1px 7px;
  border-radius: 99px;
  font-weight: 800;
}
.badge-pending { background: #fef3c7; color: #92400e; }
.badge-approved { background: #d1fae5; color: #065f46; }
.badge-switch-count { background: #dbeafe; color: #1e40af; }
.badge-rejected { background: #fee2e2; color: #991b1b; }
.badge-all { background: #f1f5f9; color: #475569; }

.approval-toolbar {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
  padding: 10px 14px;
  margin-bottom: 14px;
}
.btn-clear-search {
  background: none;
  border: none;
  color: #94a3b8;
  cursor: pointer;
  font-size: 1.15rem;
  line-height: 1;
  padding: 0 4px;
}
.btn-clear-search:hover {
  color: #475569;
}
.table-counter-text {
  font-size: 0.8rem;
  color: #64748b;
}

/* ─── DC APPROVAL TABLE LIST VIEW ───────────────────────────────── */
.table-approval-list th {
  padding: 11px 14px;
  white-space: nowrap;
}
.table-approval-list td {
  padding: 12px 14px;
  vertical-align: middle;
}
.naker-name-cell strong {
  font-size: 0.88rem;
  font-weight: 800;
}
.layanan-cell-tag {
  font-size: 0.73rem;
  font-weight: 700;
  color: #475569;
  background: #f1f5f9;
  border: 1px solid #e2e8f0;
  padding: 3px 8px;
  border-radius: 6px;
  display: inline-block;
  white-space: nowrap;
}
.metric-tags-container {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
}
.metric-chip {
  display: inline-flex;
  align-items: center;
  gap: 3px;
  font-size: 0.72rem;
  padding: 2px 7px;
  border-radius: 6px;
  font-weight: 600;
  white-space: nowrap;
}
.metric-pass {
  background: #ecfdf5;
  color: #065f46;
  border: 1px solid #a7f3d0;
}
.metric-fail {
  background: #fef2f2;
  color: #991b1b;
  border: 1px solid #fecaca;
}
.reason-cell-preview {
  font-size: 0.8rem;
  color: #334155;
  max-width: 220px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.switch-note-preview {
  font-size: 0.72rem;
  color: #2563eb;
  font-weight: 600;
  max-width: 220px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  margin-top: 3px;
}
.dc-table-action-btns {
  display: inline-flex;
  gap: 5px;
  align-items: center;
}
.btn-table-action {
  height: 30px;
  padding: 0 10px;
  border-radius: 6px;
  border: none;
  font-size: 0.75rem;
  font-weight: 700;
  cursor: pointer;
  transition: all 0.15s ease;
  white-space: nowrap;
  display: inline-flex;
  align-items: center;
  justify-content: center;
}
.btn-act-approve {
  background: #10b981;
  color: #ffffff;
}
.btn-act-approve:hover:not(:disabled) {
  background: #059669;
}
.btn-act-switch {
  background: #2563eb;
  color: #ffffff;
}
.btn-act-switch:hover:not(:disabled) {
  background: #1d4ed8;
}
.btn-act-reject {
  background: #fee2e2;
  color: #991b1b;
}
.btn-act-reject:hover:not(:disabled) {
  background: #fecaca;
}
.btn-act-re-switch {
  background: #f1f5f9;
  color: #1e40af;
  border: 1px solid #cbd5e1;
}
.btn-act-re-switch:hover:not(:disabled) {
  background: #e2e8f0;
}
.btn-act-ghost {
  background: #ffffff;
  color: #475569;
  border: 1px solid #cbd5e1;
}
.btn-act-ghost:hover:not(:disabled) {
  background: #f8fafc;
  color: #0f172a;
}
.btn-table-action:disabled {
  opacity: 0.6;
  cursor: not-allowed;
}

/* ─── DC APPROVAL CARDS ─────────────────────────────────────────── */
.requests-card-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(320px, 1fr));
  gap: 16px;
  margin-top: 14px;
}
.approval-item-card {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-left: 5px solid #cbd5e1;
  border-radius: 12px;
  padding: 16px;
  display: flex;
  flex-direction: column;
  gap: 12px;
  box-shadow: 0 1px 3px rgba(15, 23, 42, 0.04);
}
.border-pending { border-left-color: #f59e0b; }
.border-approved { border-left-color: #10b981; }
.border-switch { border-left-color: #2563eb; }
.border-rejected { border-left-color: #ef4444; }

.approval-card-header {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
}
.naker-req-name {
  margin: 0;
  font-size: 1rem;
  font-weight: 800;
  color: #0f172a;
}
.naker-req-layanan {
  font-size: 0.78rem;
  color: #64748b;
}

.dc-metrics-panel {
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  padding: 8px 12px;
}
.panel-tag {
  font-size: 0.65rem;
  font-weight: 800;
  color: #64748b;
  display: block;
  margin-bottom: 4px;
}
.metrics-row {
  display: flex;
  justify-content: space-between;
  font-size: 0.78rem;
}
.m-val { font-weight: 800; }

.req-details-grid {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 8px;
  font-size: 0.8rem;
}
.dt-key { color: #64748b; font-size: 0.72rem; }
.dt-val {
  color: #0f172a;
  white-space: pre-wrap;
  word-break: break-word;
  overflow-wrap: anywhere;
}

.switch-box {
  background: #eff6ff;
  border: 1px dashed #3b82f6;
  border-radius: 6px;
  padding: 8px;
}

.approval-action-bar {
  display: flex;
  gap: 8px;
  margin-top: 4px;
  padding-top: 10px;
  border-top: 1px solid #f1f5f9;
}
.btn-dc-action {
  flex: 1;
  height: 34px;
  border: none;
  border-radius: 6px;
  font-size: 0.78rem;
  font-weight: 700;
  cursor: pointer;
}
.btn-approve-sesuai { background: #10b981; color: #ffffff; }
.btn-switch-date { background: #2563eb; color: #ffffff; }
.btn-reject-req { background: #fee2e2; color: #991b1b; }

.dc-inline-actions {
  display: inline-flex;
  gap: 4px;
}
.btn-action-sm {
  width: 28px;
  height: 28px;
  border-radius: 6px;
  border: none;
  font-size: 0.8rem;
  cursor: pointer;
  display: inline-flex;
  align-items: center;
  justify-content: center;
}
.btn-approve { background: #10b981; color: #fff; }
.btn-switch { background: #2563eb; color: #fff; }
.btn-reject { background: #ef4444; color: #fff; }

/* ─── MODAL STYLES ──────────────────────────────────────────────── */
.modal-backdrop {
  position: fixed;
  inset: 0;
  background: rgba(15, 23, 42, 0.55);
  display: flex;
  align-items: center;
  justify-content: center;
  z-index: 1000;
  padding: 16px;
}
.modal-card {
  background: #ffffff;
  border-radius: 14px;
  width: 100%;
  max-width: 520px;
  box-shadow: 0 10px 25px rgba(0, 0, 0, 0.15);
  overflow: hidden;
}
.modal-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: 16px 20px;
  border-bottom: 1px solid #e2e8f0;
}
.modal-title {
  margin: 0;
  font-size: 1.1rem;
  font-weight: 800;
  color: #0f172a;
}
.modal-close-btn {
  background: none;
  border: none;
  font-size: 1.4rem;
  cursor: pointer;
  color: #64748b;
}
.modal-body {
  padding: 20px;
}
.modal-footer {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
  padding: 14px 20px;
  border-top: 1px solid #e2e8f0;
  background: #f8fafc;
}
.btn-secondary {
  height: 38px;
  padding: 0 16px;
  border: 1px solid #cbd5e1;
  background: #ffffff;
  border-radius: 8px;
  font-weight: 700;
  font-size: 0.84rem;
  cursor: pointer;
}
.btn-danger-sm {
  height: 38px;
  padding: 0 14px;
  border: none;
  background: #ef4444;
  color: #fff;
  border-radius: 8px;
  font-weight: 700;
  font-size: 0.84rem;
  cursor: pointer;
}
.btn-switch-sm {
  height: 38px;
  padding: 0 14px;
  border: none;
  background: #2563eb;
  color: #fff;
  border-radius: 8px;
  font-weight: 700;
  font-size: 0.84rem;
  cursor: pointer;
}

.quick-naker-box {
  padding-bottom: 12px;
  border-bottom: 1px solid #f1f5f9;
  margin-bottom: 14px;
}
.quick-naker-box h4 {
  margin: 0 0 2px;
  font-size: 1.1rem;
  font-weight: 800;
}
.quick-details-grid {
  display: flex;
  flex-direction: column;
  gap: 8px;
  font-size: 0.85rem;
}
.qd-row {
  display: flex;
  justify-content: space-between;
  align-items: center;
}
.qd-label { color: #64748b; }

/* ─── GENERAL SAAS TABLE ────────────────────────────────────────── */
.table-container {
  overflow-x: auto;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
}
.saas-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 0.84rem;
  text-align: left;
}
.saas-table th {
  background: #f8fafc;
  color: #475569;
  font-weight: 800;
  padding: 10px 14px;
  border-bottom: 1.5px solid #e2e8f0;
  font-size: 0.74rem;
  letter-spacing: 0.03em;
}
.saas-table td {
  padding: 10px 14px;
  border-bottom: 1px solid #f1f5f9;
  color: #1e293b;
}
.saas-table tr:hover td {
  background: #f8fafc;
}

.pagination-footer {
  display: flex;
  justify-content: space-between;
  align-items: center;
  margin-top: 14px;
  font-size: 0.82rem;
  color: #64748b;
}
.btn-page {
  height: 32px;
  padding: 0 12px;
  border: 1px solid #cbd5e1;
  background: #ffffff;
  border-radius: 6px;
  font-weight: 700;
  font-size: 0.8rem;
  cursor: pointer;
}
.btn-page:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}

.status-chip {
  display: inline-block;
  padding: 3px 10px;
  border-radius: 99px;
  font-size: 0.74rem;
  font-weight: 800;
}
.chip-aman {
  background: #ecfdf5;
  color: #065f46;
  border: 1px solid #a7f3d0;
}
.chip-hampir-habis {
  background: #fef2f2;
  color: #991b1b;
  border: 1px solid #fecaca;
}

.theme-status-chip {
  display: inline-block;
  padding: 3px 8px;
  border-radius: 99px;
  font-size: 0.7rem;
  font-weight: 800;
}
.theme-status-chip.pending { background: #fef3c7; color: #92400e; }
.theme-status-chip.approved_sesuai { background: #d1fae5; color: #065f46; }
.theme-status-chip.approved_switch { background: #eff6ff; color: #1e40af; }
.theme-status-chip.rejected { background: #fee2e2; color: #991b1b; }
.theme-status-chip.cancelled { background: #f1f5f9; color: #475569; }
.dot-cancelled { background: #64748b; }
.badge-cancelled { background: #f1f5f9; color: #475569; }

.dc-toolbar-wrap {
  display: flex;
  gap: 12px;
  align-items: center;
  flex-wrap: wrap;
  margin-bottom: 14px;
}
.dc-search-box {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  height: 38px;
  min-width: 235px;
  max-width: 100%;
  padding: 0 12px;
  background: #f8fafc;
  border: 1.5px solid #e2e8f0;
  border-radius: 10px;
}
.dc-pill-input {
  border: none;
  background: transparent;
  outline: none;
  font-size: 0.84rem;
  color: #0f172a;
  flex: 1;
  min-width: 160px;
  width: 100%;
  height: 100%;
  margin-top: 0;
  padding: 0;
  box-shadow: none;
}
.dc-pill-input:focus {
  outline: none;
  box-shadow: none;
}
.dc-filter-select-group {
  display: inline-flex;
  align-items: center;
  gap: 8px;
}
.filter-label {
  display: inline-flex;
  align-items: center;
  font-size: 0.74rem;
  font-weight: 800;
  color: #64748b;
  margin-bottom: 0;
  white-space: nowrap;
}
.dc-pill-select {
  width: auto;
  max-width: 240px;
  height: 38px;
  margin-top: 0;
  padding: 0 12px;
  border: 1.5px solid #e2e8f0;
  border-radius: 10px;
  background: #ffffff;
  font-size: 0.84rem;
  font-weight: 600;
  color: #0f172a;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  cursor: pointer;
}
.small-select {
  width: 105px;
  max-width: 105px;
}

/* ─── STICKY STATUS BAR & TARGET STATUS STYLES ───────────────── */
.matrix-sticky-status-bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 12px;
  padding: 10px 16px;
  background: #f8fafc;
  border-top: 1px solid #e2e8f0;
  border-bottom: 1px solid #e2e8f0;
  margin: 0 -16px 14px -16px;
}
.mst-left {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
}
.mst-label {
  font-size: 0.7rem;
  font-weight: 800;
  color: #64748b;
  letter-spacing: 0.03em;
}
.mst-pill-group {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
}
.mst-pill-btn {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  height: 32px;
  padding: 0 12px;
  border-radius: 7px;
  border: 1px solid #cbd5e1;
  background: #ffffff;
  color: #334155;
  font-weight: 700;
  font-size: 0.78rem;
  cursor: pointer;
  transition: all 0.15s ease;
}
.mst-pill-btn:hover {
  background: #f1f5f9;
  border-color: #94a3b8;
}
.mst-pill-btn.active {
  background: #2563eb;
  border-color: #2563eb;
  color: #ffffff;
  box-shadow: 0 2px 4px rgba(37, 99, 235, 0.2);
}
.mst-badge {
  font-size: 0.68rem;
  font-weight: 800;
  padding: 1px 6px;
  border-radius: 999px;
  background: #e2e8f0;
  color: #475569;
}
.mst-pill-btn.active .mst-badge {
  background: rgba(255, 255, 255, 0.25);
  color: #ffffff;
}
.mst-active-hint {
  font-size: 0.76rem;
  display: flex;
  align-items: center;
  gap: 5px;
}
.hint-prefix {
  color: #64748b;
}
.th-banner-month-flex {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 12px;
}
.th-active-status-badge {
  font-size: 0.72rem;
  font-weight: 800;
  padding: 2px 8px;
  border-radius: 5px;
  text-transform: uppercase;
  letter-spacing: 0.03em;
}
.th-active-status-badge.badge-amber {
  background: #fef3c7;
  color: #92400e;
  border: 1px solid #fde68a;
}
.th-active-status-badge.badge-blue {
  background: #dbeafe;
  color: #1e40af;
  border: 1px solid #bfdbfe;
}
.th-active-status-badge.badge-green {
  background: #d1fae5;
  color: #065f46;
  border: 1px solid #a7f3d0;
}
.th-active-status-badge.badge-slate {
  background: #f1f5f9;
  color: #334155;
  border: 1px solid #cbd5e1;
}

/* Modal Target Status Selector */
.edr-target-status-box {
  background: #f1f5f9;
  border: 1px solid #e2e8f0;
  border-radius: 9px;
  padding: 10px 12px;
  margin-bottom: 12px;
}
.edr-ts-header {
  display: flex;
  flex-direction: column;
  gap: 2px;
  margin-bottom: 8px;
}
.edr-ts-title {
  font-size: 0.72rem;
  font-weight: 800;
  color: #334155;
  letter-spacing: 0.02em;
}
.edr-ts-hint {
  font-size: 0.68rem;
  color: #64748b;
}
.edr-ts-pills {
  display: flex;
  gap: 8px;
  align-items: center;
}
.btn-ts-pill {
  flex: 1;
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 6px;
  height: 32px;
  padding: 0 10px;
  font-size: 0.74rem;
  font-weight: 700;
  border: 1.5px solid #cbd5e1;
  background: #ffffff;
  color: #475569;
  border-radius: 7px;
  cursor: pointer;
  transition: all 0.15s ease;
}
.btn-ts-pill:hover {
  background: #f8fafc;
  border-color: #94a3b8;
}
.btn-ts-pill.pill-target-pending.active {
  background: #fef3c7;
  border-color: #f59e0b;
  color: #b45309;
}
.btn-ts-pill.pill-target-forecast.active {
  background: #eff6ff;
  border-color: #3b82f6;
  color: #1d4ed8;
}
.btn-ts-pill.pill-target-actual.active {
  background: #ecfdf5;
  border-color: #10b981;
  color: #047857;
}
.preset-highlight-status {
  color: #1e40af;
  font-weight: 800;
}

/* ─── Personal Quota Banner (DC & Seluruh Naker) ─── */
.my-quota-banner {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 14px 20px;
  background: linear-gradient(135deg, #ffffff 0%, #f8fafc 100%);
  border: 1px solid #cbd5e1;
  border-left: 4px solid #2563eb;
  border-radius: 14px;
  padding: 14px 18px;
  margin-bottom: 16px;
  box-shadow: 0 2px 8px rgba(15, 23, 42, 0.04);
}
.my-quota-identity {
  display: flex;
  flex-direction: column;
  gap: 6px;
}
.my-quota-eyebrow {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}
.role-chip-self {
  font-size: 11px;
  font-weight: 700;
  padding: 3px 9px;
  border-radius: 999px;
  letter-spacing: 0.02em;
}
.role-chip-self.chip-dc {
  background: #ede9fe;
  color: #6d28d9;
}
.role-chip-self.chip-naker {
  background: #dbeafe;
  color: #1d4ed8;
}
.layanan-chip-self {
  font-size: 11px;
  font-weight: 600;
  padding: 3px 9px;
  border-radius: 999px;
  background: #f1f5f9;
  color: #475569;
  border: 1px solid #e2e8f0;
}
.my-quota-name-row {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  gap: 6px;
  font-size: 14px;
  color: #0f172a;
}
.my-quota-name-row strong {
  color: #475569;
  font-weight: 600;
  font-size: 13px;
}
.my-quota-name-row span {
  font-weight: 700;
  font-size: 15px;
  color: #0f172a;
}
.my-quota-stats {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px;
}
.my-quota-pill {
  display: flex;
  flex-direction: column;
  align-items: center;
  min-width: 92px;
  padding: 7px 12px;
  border-radius: 10px;
  border: 1px solid #e2e8f0;
  background: #ffffff;
}
.my-quota-pill .mqp-label {
  font-size: 10px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.04em;
  color: #64748b;
}
.my-quota-pill .mqp-val {
  font-size: 14px;
  font-weight: 800;
  color: #0f172a;
}
.my-quota-pill.pill-hak {
  background: #eff6ff;
  border-color: #bfdbfe;
}
.my-quota-pill.pill-hak .mqp-val {
  color: #1d4ed8;
}
.my-quota-pill.pill-used {
  background: #f8fafc;
}
.my-quota-pill.pill-rem {
  background: #ecfdf5;
  border-color: #a7f3d0;
}
.my-quota-pill.pill-rem .mqp-val {
  color: #047857;
}
.my-quota-pill.pill-rem.is-low {
  background: #fffbeb;
  border-color: #fde68a;
}
.my-quota-pill.pill-rem.is-low .mqp-val {
  color: #b45309;
}
.my-quota-pill.pill-rem.is-empty {
  background: #fef2f2;
  border-color: #fecaca;
}
.my-quota-pill.pill-rem.is-empty .mqp-val {
  color: #b91c1c;
}
.btn-submit-my-req {
  border: none;
  border-radius: 10px;
  background: #2563eb;
  color: #ffffff;
  font-size: 13px;
  font-weight: 700;
  padding: 10px 15px;
  cursor: pointer;
  transition: background 0.15s ease, transform 0.15s ease;
  white-space: nowrap;
}
.btn-submit-my-req:hover {
  background: #1d4ed8;
  transform: translateY(-1px);
}
.locked-naker-box {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  padding: 10px 14px;
  border-radius: 10px;
  background: #f8fafc;
  border: 1px solid #cbd5e1;
  color: #0f172a;
  font-size: 14px;
}
.locked-naker-badge {
  font-size: 11px;
  font-weight: 700;
  padding: 2px 8px;
  border-radius: 999px;
  background: #dbeafe;
  color: #1d4ed8;
}
.my-requests-card {
  margin-top: 20px;
}
.loading-box-mini,
.empty-box-mini {
  padding: 18px 14px;
  text-align: center;
  color: #64748b;
  font-size: 13px;
  background: #f8fafc;
  border-radius: 10px;
  border: 1px dashed #cbd5e1;
}
.table-responsive-wrap {
  width: 100%;
  overflow-x: auto;
}
.mt-4 {
  margin-top: 4px;
}
@media (max-width: 768px) {
  .dc-cuti-page-wrap {
    gap: 14px;
  }
  .dc-page-header-card {
    padding: 14px;
  }
  .dc-main-title {
    font-size: 1.15rem;
  }
  .dc-header-right {
    width: 100%;
    justify-content: space-between;
  }
  .dc-nav-tab-container {
    overflow-x: auto;
    -webkit-overflow-scrolling: touch;
    scrollbar-width: none;
  }
  .dc-nav-tab-container::-webkit-scrollbar {
    display: none;
  }
  .dc-segmented-nav {
    flex-wrap: wrap;
    width: 100%;
  }
  .my-quota-banner {
    padding: 12px 14px;
    border-radius: 16px;
  }
  .my-quota-stats {
    width: 100%;
  }
  .my-quota-pill {
    flex: 1 1 calc(33.33% - 8px);
    min-width: 0;
  }
  .btn-submit-my-req {
    width: 100%;
    text-align: center;
  }
  .dc-kpi-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 10px;
  }
  .section-card {
    padding: 14px;
  }
  .dc-form-grid {
    grid-template-columns: 1fr;
  }
  .span-2 {
    grid-column: span 1;
  }
  .dc-toolbar-wrap,
  .matrix-toolbar-header {
    flex-direction: column;
    align-items: stretch;
  }
  .dc-search-box,
  .matrix-search-box,
  .dc-filter-select-group,
  .filter-layanan-wrap {
    width: 100%;
  }
  .dc-pill-select,
  .matrix-select,
  .small-select,
  .btn-export-excel,
  .btn-act-company-batch {
    width: 100%;
    max-width: 100%;
    justify-content: center;
  }
  .matrix-sticky-status-bar {
    margin: 0 0 12px 0;
    padding: 10px 12px;
    border: 1px solid #e2e8f0;
    border-radius: 10px;
  }
  .requests-card-grid {
    grid-template-columns: 1fr;
  }
  .approval-action-bar {
    flex-direction: column;
  }
  .form-action-row {
    justify-content: stretch;
  }
  .btn-submit-req,
  .btn-submit-ctd {
    width: 100%;
    min-width: 0;
  }
}
.mqp-elig-chip {
  font-size: 11px;
  font-weight: 700;
  padding: 3px 9px;
  border-radius: 999px;
}
.mqp-elig-chip.is-ok {
  background: #ecfdf5;
  color: #047857;
}
.mqp-elig-chip.is-blocked {
  background: #fef2f2;
  color: #b91c1c;
}
.status-chip.chip-belum-layak {
  background: #fef2f2;
  color: #b91c1c;
  border: 1px solid #fecaca;
}
.rule-ineligible-alert {
  display: flex;
  flex-direction: column;
  gap: 4px;
  padding: 12px 14px;
  border-radius: 10px;
  background: #fef2f2;
  border: 1px solid #fecaca;
  color: #991b1b;
  font-size: 13px;
}
.req-period-banner {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 10px 14px;
  padding: 12px 14px;
  border-radius: 10px;
  background: #eff6ff;
  border: 1px solid #bfdbfe;
  color: #1e3a8a;
  font-size: 13px;
}
.req-period-banner.is-open {
  background: #f0fdf4;
  border-color: #bbf7d0;
  color: #14532d;
}
.req-period-banner.is-closed {
  background: #fef2f2;
  border-color: #fecaca;
  color: #991b1b;
}
.req-period-badge {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 4px 10px;
  border-radius: 999px;
  background: #1d4ed8;
  color: #ffffff;
  font-size: 11px;
  font-weight: 800;
  letter-spacing: 0.02em;
  white-space: nowrap;
}
.req-period-badge .status-dot {
  width: 7px;
  height: 7px;
  border-radius: 50%;
  background: currentColor;
  opacity: 0.92;
}
.req-period-note {
  color: inherit;
  opacity: 0.86;
}
.ctsk-inline-tag {
  color: #047857;
  font-weight: 700;
  margin-left: 6px;
}
.req-period-badge.is-open {
  background: #059669;
}
.req-period-badge.is-closed {
  background: #dc2626;
}
.req-period-text {
  flex: 1;
  min-width: 240px;
  line-height: 1.45;
}
.req-period-dc-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin-left: auto;
}
.req-dc-win-btn {
  display: inline-flex;
  align-items: center;
  height: 32px;
  padding: 0 11px;
  border-radius: 8px;
  font-size: 0.76rem;
  font-weight: 700;
  cursor: pointer;
  white-space: nowrap;
}
.req-dc-win-btn.btn-open-now {
  background: #059669;
  border: 1px solid #059669;
  color: #ffffff;
}
.req-dc-win-btn.btn-close-now {
  background: #ffffff;
  border: 1px solid #fca5a5;
  color: #b91c1c;
}
.req-dc-win-btn.btn-sched-now,
.req-dc-win-btn.btn-goto-setting {
  background: #ffffff;
  border: 1px solid #cbd5e1;
  color: #334155;
}
.req-dc-win-btn:hover:not(:disabled) {
  filter: brightness(0.96);
}
.req-fieldset-contents {
  display: contents;
  border: none;
  padding: 0;
  margin: 0;
}
.req-fieldset-contents:disabled {
  opacity: 0.58;
}
.date-mode-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 8px;
}
.date-mode-tabs {
  display: inline-flex;
  background: #f1f5f9;
  padding: 3px;
  border-radius: 10px;
  gap: 4px;
}
.date-mode-btn {
  border: none;
  background: transparent;
  padding: 6px 12px;
  border-radius: 8px;
  font-size: 0.78rem;
  font-weight: 700;
  color: #475569;
  cursor: pointer;
  transition: all 0.15s;
}
.date-mode-btn.active {
  background: #ffffff;
  color: #1d4ed8;
  box-shadow: 0 1px 3px rgba(15, 23, 42, 0.12);
}
.gform-slots-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 10px;
}
.gform-slot-card {
  border: 1px solid #cbd5e1;
  border-radius: 10px;
  background: #ffffff;
  padding: 9px 11px;
  display: flex;
  flex-direction: column;
  gap: 6px;
}
.gform-slot-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}
.gform-slot-label {
  font-size: 0.74rem;
  font-weight: 700;
  color: #334155;
  text-transform: none;
  letter-spacing: normal;
  margin-bottom: 0;
}
.gform-opt-badge {
  font-weight: 600;
  color: #64748b;
  text-transform: none;
  margin-left: 4px;
}
.gform-slot-remove {
  width: 22px;
  height: 22px;
  padding: 0;
  border: none;
  border-radius: 6px;
  background: #f1f5f9;
  color: #64748b;
  font-size: 0.95rem;
  font-weight: 800;
  line-height: 1;
  cursor: pointer;
  display: inline-flex;
  align-items: center;
  justify-content: center;
}
.gform-slot-remove:hover {
  background: #fee2e2;
  color: #b91c1c;
}
.gform-slots-footer {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  margin-top: 10px;
}
.gform-add-slot-btn {
  border: 1.5px dashed #3b82f6;
  background: #eff6ff;
  color: #1d4ed8;
  border-radius: 9px;
  padding: 7px 14px;
  font-size: 0.8rem;
  font-weight: 700;
  cursor: pointer;
  transition: background 0.12s;
}
.gform-add-slot-btn:hover {
  background: #dbeafe;
}
.gform-clear-btn {
  border: 1px solid #fecaca;
  background: #fef2f2;
  color: #b91c1c;
  border-radius: 9px;
  padding: 7px 12px;
  font-size: 0.78rem;
  font-weight: 700;
  cursor: pointer;
}
.gform-clear-btn:hover {
  background: #fee2e2;
}
.gform-dup-warn {
  font-size: 0.76rem;
  font-weight: 700;
  color: #b45309;
}
.slot-quota-chip {
  font-size: 0.71rem;
  font-weight: 700;
  padding: 2px 7px;
  border-radius: 6px;
  width: fit-content;
}
.slot-quota-chip.is-avail {
  background: #ecfdf5;
  color: #047857;
}
.slot-quota-chip.is-full {
  background: #fef2f2;
  color: #b91c1c;
}
.full-dates-quota-hint {
  display: flex;
  flex-direction: column;
  gap: 6px;
  padding: 9px 12px;
  border-radius: 10px;
  background: #fef2f2;
  border: 1px solid #fecaca;
}
.full-dates-title {
  font-size: 0.76rem;
  font-weight: 700;
  color: #991b1b;
}
.full-dates-pills {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}
.full-date-pill {
  display: inline-flex;
  align-items: center;
  padding: 2px 8px;
  border-radius: 999px;
  background: #ffffff;
  border: 1px solid #fca5a5;
  color: #b91c1c;
  font-size: 0.72rem;
  font-weight: 800;
}
.req-items-stack {
  display: flex;
  flex-direction: column;
  gap: 14px;
}
.gform-req-item-card {
  border: 1.5px solid #cbd5e1;
  border-radius: 14px;
  background: #f8fafc;
  padding: 14px 16px;
  display: flex;
  flex-direction: column;
  gap: 12px;
}
.gform-req-item-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  padding-bottom: 10px;
  border-bottom: 1px solid #e2e8f0;
}
.gform-req-item-title {
  display: flex;
  align-items: center;
  gap: 8px;
}
.gform-req-num {
  font-size: 0.74rem;
  font-weight: 800;
  color: #1e40af;
  background: #dbeafe;
  padding: 3px 9px;
  border-radius: 999px;
  letter-spacing: 0.03em;
}
.gform-req-days-pill {
  font-size: 0.74rem;
  font-weight: 800;
  color: #065f46;
  background: #d1fae5;
  padding: 3px 9px;
  border-radius: 999px;
}
.gform-item-delete-btn {
  border: 1px solid #fecaca;
  background: #fef2f2;
  color: #b91c1c;
  border-radius: 8px;
  padding: 4px 10px;
  font-size: 0.74rem;
  font-weight: 700;
  cursor: pointer;
}
.gform-item-delete-btn:hover {
  background: #fee2e2;
}
.gform-req-item-controls {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 10px;
  align-items: start;
}
.range-max-badge {
  font-weight: 700;
  color: #64748b;
  margin-left: 4px;
}
.req-max-types-hint {
  font-size: 0.74rem;
  font-weight: 600;
  color: #64748b;
}
.gform-range-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 12px;
}
.add-req-type-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 10px;
  margin-top: 10px;
}
.btn-add-req-type {
  border: 1.5px dashed #16a34a;
  background: #f0fdf4;
  color: #15803d;
  border-radius: 9px;
  padding: 7px 13px;
  font-size: 0.8rem;
  font-weight: 700;
  cursor: pointer;
  transition: background 0.12s;
}
.btn-add-req-type:hover {
  background: #dcfce7;
}
.req-total-summary-chip {
  display: inline-flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px;
  padding: 6px 12px;
  border-radius: 9px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  font-size: 0.8rem;
  color: #334155;
}
.tot-lbl {
  color: #64748b;
  font-weight: 600;
}
.tot-sep {
  color: #cbd5e1;
}
.btn-submit-inner {
  display: inline-flex;
  align-items: center;
  gap: 6px;
}
.dur-brk-chip {
  font-size: 0.74rem;
  color: #475569;
  background: #ffffff;
  border: 1px solid #e2e8f0;
  padding: 2px 8px;
  border-radius: 999px;
}
.alert-dash-link {
  margin-left: auto;
  font-size: 0.78rem;
  font-weight: 800;
  color: #166534;
  text-decoration: underline;
  white-space: nowrap;
}
.matrix-clean-top-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 12px;
  padding-bottom: 12px;
  margin-bottom: 12px;
  border-bottom: 1px solid #e2e8f0;
}
.matrix-seg-pills {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  background: #f1f5f9;
  padding: 4px;
  border-radius: 10px;
}
.seg-pill-btn {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  padding: 7px 14px;
  border: none;
  border-radius: 7px;
  background: transparent;
  color: #475569;
  font-size: 0.82rem;
  font-weight: 700;
  cursor: pointer;
  transition: all 0.15s ease;
}
.seg-pill-btn:hover {
  color: #0f172a;
}
.seg-pill-btn.seg-pending.active {
  background: #ffffff;
  color: #b45309;
  box-shadow: 0 1px 4px rgba(15, 23, 42, 0.08);
}
.seg-pill-btn.seg-approved.active {
  background: #ffffff;
  color: #047857;
  box-shadow: 0 1px 4px rgba(15, 23, 42, 0.08);
}
.seg-badge {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 22px;
  height: 20px;
  padding: 0 6px;
  border-radius: 999px;
  background: #e2e8f0;
  color: #334155;
  font-size: 0.72rem;
  font-weight: 800;
}
.seg-pill-btn.seg-pending.active .seg-badge {
  background: #fef3c7;
  color: #b45309;
}
.seg-pill-btn.seg-approved.active .seg-badge {
  background: #d1fae5;
  color: #047857;
}
.dc-two-pillar-nav {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 10px;
  margin-bottom: 10px;
}
.pillar-btn {
  display: flex;
  align-items: center;
  gap: 12px;
  min-width: 0;
  max-width: 100%;
  padding: 12px 16px;
  border-radius: 14px;
  border: 1.5px solid #e2e8f0;
  background: #ffffff;
  color: #475569;
  text-align: left;
  cursor: pointer;
  transition: all 0.16s ease;
}
.pillar-btn:hover {
  border-color: #93c5fd;
  background: #f8fafc;
}
.pillar-btn.active {
  border-color: #2563eb;
  background: linear-gradient(135deg, #eff6ff 0%, #ffffff 100%);
  color: #0f172a;
  box-shadow: 0 3px 10px rgba(37, 99, 235, 0.1);
}
.pillar-icon {
  font-size: 1.3rem;
  flex-shrink: 0;
}
.pillar-text {
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
  flex: 1;
}
.pillar-text strong {
  font-size: 0.92rem;
  font-weight: 800;
}
.pillar-text small {
  font-size: 0.72rem;
  color: #64748b;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}
.pillar-badge {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 24px;
  height: 24px;
  padding: 0 8px;
  border-radius: 999px;
  background: #fef3c7;
  color: #b45309;
  font-size: 0.75rem;
  font-weight: 800;
  flex-shrink: 0;
}
.matrix-top-actions {
  display: inline-flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 10px;
}
@media (min-width: 961px) {
  .dc-nav-tab-container.hide-when-sidebar-open {
    display: none;
  }
}
@media (max-width: 900px) {
  .dc-two-pillar-nav {
    grid-template-columns: minmax(0, 1fr);
  }
  .history-explorer-grid {
    grid-template-columns: 1fr !important;
  }
  .history-candidate-list {
    max-height: 240px !important;
  }
}
@media (max-width: 768px) {
  .matrix-clean-top-row {
    flex-direction: column;
    align-items: stretch;
  }
  .matrix-seg-pills {
    width: 100%;
  }
  .seg-pill-btn {
    flex: 1;
    justify-content: center;
  }
  .matrix-top-actions {
    justify-content: space-between;
  }
  .gform-req-item-controls,
  .gform-range-grid,
  .gform-slots-grid {
    grid-template-columns: 1fr;
  }
  .date-mode-tabs {
    width: 100%;
  }
  .date-mode-btn {
    flex: 1;
    text-align: center;
  }
}
.naker-cuti-tabs-bar {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin-bottom: 14px;
}
.naker-cuti-tab-btn {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  padding: 9px 16px;
  border-radius: 12px;
  border: 1.5px solid #e2e8f0;
  background: #ffffff;
  color: #475569;
  font-size: 0.84rem;
  font-weight: 700;
  cursor: pointer;
  transition: all 0.15s ease;
}
.naker-cuti-tab-btn:hover {
  border-color: #93c5fd;
  background: #f8fafc;
}
.naker-cuti-tab-btn.active {
  border-color: #2563eb;
  background: #2563eb;
  color: #ffffff;
  box-shadow: 0 2px 8px rgba(37, 99, 235, 0.22);
}
.naker-cuti-tab-btn.is-ctd-tab.active {
  border-color: #e11d48;
  background: #e11d48;
  box-shadow: 0 2px 8px rgba(225, 29, 72, 0.22);
}
.ctd-pending-alert-banner {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 10px;
  padding: 10px 14px;
  margin-bottom: 12px;
  border-radius: 11px;
  background: #fff1f2;
  border: 1px solid #fecdd3;
  color: #9f1239;
  font-size: 0.82rem;
}
.btn-goto-ctd-val {
  padding: 6px 12px;
  border-radius: 8px;
  border: 1px solid #e11d48;
  background: #e11d48;
  color: #ffffff;
  font-size: 0.78rem;
  font-weight: 700;
  cursor: pointer;
}
.btn-goto-ctd-val:hover {
  background: #be123c;
}
.mt-16 {
  margin-top: 16px;
}
.mt-24 {
  margin-top: 24px;
}
.mb-12 {
  margin-bottom: 12px;
}
.mutasi-inline-pill {
  display: inline-block;
  margin-top: 4px;
  padding: 2px 7px;
  border-radius: 6px;
  background: #e0f2fe;
  color: #0369a1;
  font-size: 0.7rem;
  font-weight: 700;
}
.status-chip.chip-resigned {
  background: #fef2f2;
  color: #b91c1c;
  border: 1px solid #fecaca;
}
.dc-changes-kpi-pills {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}
.chg-kpi-pill {
  padding: 4px 10px;
  border-radius: 99px;
  font-size: 0.75rem;
  font-weight: 700;
}
.chg-kpi-pill.is-layanan { background: #e0f2fe; color: #0369a1; border: 1px solid #bae6fd; }
.chg-kpi-pill.is-resign { background: #fef2f2; color: #b91c1c; border: 1px solid #fecaca; }
.chg-kpi-pill.is-role { background: #fef3c7; color: #b45309; border: 1px solid #fde68a; }
.chg-kpi-pill.is-baru { background: #dcfce7; color: #166534; border: 1px solid #bbf7d0; }
.chg-kpi-pill.is-clickable {
  cursor: pointer;
  transition: transform 0.12s ease, box-shadow 0.12s ease;
}
.chg-kpi-pill.is-clickable:hover {
  transform: translateY(-1px);
  box-shadow: 0 2px 6px rgba(15, 23, 42, 0.08);
}
.chg-kpi-pill.is-clickable.is-selected {
  outline: 2px solid #2563eb;
  outline-offset: 1px;
}
.pillar-badge-neutral {
  background: #e2e8f0;
  color: #334155;
}
.history-explorer-grid {
  display: grid;
  grid-template-columns: 290px minmax(0, 1fr);
  gap: 16px;
  align-items: start;
}
.history-sidebar-panel {
  border: 1px solid #e2e8f0;
  border-radius: 12px;
  padding: 10px;
  background: #f8fafc;
}
.history-sidebar-panel .dc-search-box {
  min-width: 0;
  width: 100%;
}
.history-sidebar-panel .dc-pill-input {
  min-width: 0;
}
.history-candidate-list {
  display: flex;
  flex-direction: column;
  gap: 4px;
  max-height: 540px;
  overflow-y: auto;
  padding-right: 2px;
}
.history-candidate-btn {
  width: 100%;
  text-align: left;
  padding: 8px 10px;
  border-radius: 8px;
  border: 1px solid transparent;
  background: #ffffff;
  cursor: pointer;
  transition: all 0.14s ease;
}
.history-candidate-btn:hover {
  border-color: #93c5fd;
  background: #eff6ff;
}
.history-candidate-btn.is-active {
  border-color: #2563eb;
  background: #eff6ff;
  box-shadow: 0 2px 6px rgba(37, 99, 235, 0.12);
}
.history-cand-top {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 6px;
}
.history-cand-name {
  font-size: 0.8rem;
  font-weight: 700;
  color: #0f172a;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.history-cand-sub {
  font-size: 0.71rem;
  color: #64748b;
  margin-top: 2px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.history-detail-panel {
  min-width: 0;
  border: 1px solid #e2e8f0;
  border-radius: 12px;
  padding: 14px;
  background: #ffffff;
}
.history-profile-banner {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 12px;
  padding-bottom: 12px;
  margin-bottom: 14px;
  border-bottom: 1px solid #e2e8f0;
}
.modal-card-wide {
  max-width: 780px;
  width: 94vw;
}
.modal-subtabs-bar {
  display: flex;
  gap: 6px;
  padding: 10px 20px 0;
  border-bottom: 1px solid #e2e8f0;
  background: #f8fafc;
}
.modal-subtab-btn {
  padding: 8px 14px;
  border: none;
  border-bottom: 2px solid transparent;
  background: transparent;
  font-size: 0.82rem;
  font-weight: 700;
  color: #64748b;
  cursor: pointer;
}
.modal-subtab-btn.active {
  color: #1d4ed8;
  border-bottom-color: #2563eb;
}
.resign-status-alert {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  flex-wrap: wrap;
  padding: 10px 12px;
  border-radius: 9px;
  background: #fef2f2;
  border: 1px solid #fecaca;
  color: #991b1b;
  font-size: 0.8rem;
}
.status-chip.chip-phk {
  background: #991b1b;
  color: #ffffff;
  border: 1px solid #7f1d1d;
}
.chg-kpi-pill.is-phk {
  background: #fee2e2;
  color: #7f1d1d;
  border: 1px solid #fca5a5;
}
.mutasi-subnav-bar {
  margin-bottom: 14px;
  padding-bottom: 12px;
  border-bottom: 1px solid #e2e8f0;
}
.mutasi-hint-strip {
  padding: 10px 14px;
  border-radius: 10px;
  background: #f8fafc;
  border: 1px dashed #cbd5e1;
  color: #475569;
  font-size: 0.82rem;
  margin-bottom: 12px;
}
.mutasi-action-panel {
  border: 1.5px solid #93c5fd;
  background: linear-gradient(135deg, #eff6ff 0%, #ffffff 100%);
  border-radius: 12px;
  padding: 14px;
  margin-bottom: 14px;
  display: flex;
  flex-direction: column;
  gap: 12px;
}
.mutasi-action-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 10px;
}
.mutasi-selected-chips {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}
.mutasi-sel-chip {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 3px 9px;
  border-radius: 999px;
  background: #dbeafe;
  color: #1e40af;
  font-size: 0.75rem;
  font-weight: 700;
}
.mutasi-sel-chip button {
  border: none;
  background: transparent;
  color: #1e3a8a;
  font-weight: 800;
  cursor: pointer;
  padding: 0;
  line-height: 1;
}
.mutasi-sel-chip.is-more {
  background: #e2e8f0;
  color: #334155;
}
.mutasi-type-grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 10px;
}
.mutasi-type-card {
  display: flex;
  flex-direction: column;
  gap: 3px;
  text-align: left;
  padding: 10px 12px;
  border-radius: 10px;
  border: 1.5px solid #cbd5e1;
  background: #ffffff;
  color: #334155;
  cursor: pointer;
  transition: all 0.14s ease;
}
.mutasi-type-card strong {
  font-size: 0.84rem;
}
.mutasi-type-card small {
  font-size: 0.72rem;
  color: #64748b;
  line-height: 1.35;
}
.mutasi-type-card.is-active.is-sudah {
  border-color: #ef4444;
  background: #fef2f2;
  color: #991b1b;
}
.mutasi-type-card.is-active.is-akan {
  border-color: #f59e0b;
  background: #fffbeb;
  color: #92400e;
}
.mutasi-type-card.is-active.is-phk {
  border-color: #991b1b;
  background: #fef2f2;
  color: #7f1d1d;
}
.mutasi-form-row {
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
  align-items: flex-end;
}
.mutasi-field {
  display: flex;
  flex-direction: column;
  gap: 4px;
}
.mutasi-field-reason {
  flex: 1;
  min-width: 220px;
}
.mutasi-action-footer {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 10px;
  padding-top: 8px;
  border-top: 1px solid #dbeafe;
}
.mutasi-checkbox {
  width: 16px;
  height: 16px;
  accent-color: #2563eb;
  cursor: pointer;
}
tr.is-row-selected td {
  background: #eff6ff !important;
}
@media (max-width: 768px) {
  .mutasi-type-grid {
    grid-template-columns: 1fr;
  }
}

/* ─── REKAP BULANAN SUB-MENU & EVIDENCE UPLOAD/PREVIEW ──────────── */
.rekap-submenu-bar {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  padding: 6px;
  background: #f1f5f9;
  border: 1px solid #cbd5e1;
  border-radius: 12px;
}
.rekap-submenu-btn {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  padding: 9px 15px;
  border-radius: 9px;
  border: 1px solid transparent;
  background: transparent;
  color: #475569;
  font-size: 0.85rem;
  font-weight: 700;
  cursor: pointer;
  transition: all 0.15s ease;
}
.rekap-submenu-btn:hover {
  color: #0f172a;
  background: rgba(255, 255, 255, 0.7);
}
.rekap-submenu-btn.active {
  background: #ffffff;
  color: #1d4ed8;
  border-color: #bfdbfe;
  box-shadow: 0 2px 6px rgba(37, 99, 235, 0.1);
}
.subtab-count-pill {
  padding: 2px 7px;
  border-radius: 99px;
  background: #e2e8f0;
  color: #334155;
  font-size: 0.74rem;
  font-weight: 800;
}
.rekap-submenu-btn.active .subtab-count-pill {
  background: #dbeafe;
  color: #1e40af;
}
.subtab-ev-pill {
  padding: 2px 8px;
  border-radius: 99px;
  background: #dcfce7;
  color: #166534;
  font-size: 0.72rem;
  font-weight: 800;
}
.badge-ev {
  background: #dcfce7 !important;
  color: #166534 !important;
}
.ev-upload-box {
  margin-top: 12px;
  padding: 12px 14px;
  border-radius: 10px;
  border: 1px dashed #93c5fd;
  background: #f8fafc;
  display: flex;
  flex-direction: column;
  gap: 8px;
}
.ev-upload-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 6px;
}
.ev-tiny-chip {
  font-size: 0.72rem;
  font-weight: 700;
  color: #0369a1;
  background: #e0f2fe;
  padding: 2px 8px;
  border-radius: 99px;
}
.ev-picker-row {
  display: flex;
  align-items: center;
  gap: 10px;
}
.ev-picker-btn {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  padding: 8px 14px;
  border-radius: 8px;
  background: #ffffff;
  border: 1.5px solid #2563eb;
  color: #1d4ed8;
  font-size: 0.82rem;
  font-weight: 700;
  cursor: pointer;
  transition: all 0.14s ease;
}
.ev-picker-btn:hover {
  background: #eff6ff;
}
.ev-hidden-input {
  display: none;
}
.ev-selected-card,
.ev-repo-cell {
  display: flex;
  align-items: center;
  gap: 10px;
}
.ev-selected-card {
  padding: 8px 10px;
  background: #ffffff;
  border: 1px solid #cbd5e1;
  border-radius: 8px;
}
.ev-thumb-mini {
  width: 44px;
  height: 44px;
  object-fit: cover;
  border-radius: 6px;
  border: 1px solid #cbd5e1;
  background: #f1f5f9;
  cursor: pointer;
  flex-shrink: 0;
}
.ev-pdf-icon-box {
  width: 44px;
  height: 44px;
  border-radius: 6px;
  background: #fef2f2;
  border: 1px solid #fecaca;
  color: #b91c1c;
  font-size: 0.72rem;
  font-weight: 900;
  display: flex;
  align-items: center;
  justify-content: center;
  cursor: pointer;
  flex-shrink: 0;
}
.ev-selected-meta,
.ev-repo-meta {
  min-width: 0;
  flex: 1;
  display: flex;
  flex-direction: column;
  gap: 3px;
}
.ev-repo-name {
  font-size: 0.78rem;
  font-weight: 700;
  color: #0f172a;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  max-width: 175px;
}
.ev-repo-sub {
  display: flex;
  align-items: center;
  gap: 6px;
  font-size: 0.72rem;
  color: #64748b;
}
.ev-comp-badge {
  padding: 1px 6px;
  border-radius: 99px;
  font-size: 0.68rem;
  font-weight: 700;
}
.ev-comp-badge.is-img {
  background: #dcfce7;
  color: #166534;
}
.ev-comp-badge.is-pdf {
  background: #fee2e2;
  color: #991b1b;
}
.ev-selected-actions,
.ev-repo-actions {
  display: flex;
  align-items: center;
  gap: 6px;
}
.btn-ev-mini {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  padding: 3px 9px;
  border-radius: 6px;
  font-size: 0.73rem;
  font-weight: 700;
  border: 1px solid #cbd5e1;
  background: #ffffff;
  color: #334155;
  text-decoration: none;
  cursor: pointer;
}
.btn-ev-mini.is-view {
  border-color: #93c5fd;
  background: #eff6ff;
  color: #1d4ed8;
}
.btn-ev-mini.is-dl {
  border-color: #bbf7d0;
  background: #f0fdf4;
  color: #15803d;
}
.btn-ev-mini.is-del {
  border-color: #fecaca;
  background: #fef2f2;
  color: #b91c1c;
}
.ev-empty-tag {
  font-size: 0.74rem;
  color: #94a3b8;
  font-style: italic;
}
.btn-ev-inline {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 3px 8px;
  border-radius: 6px;
  border: 1px solid #bfdbfe;
  background: #eff6ff;
  color: #1d4ed8;
  font-size: 0.72rem;
  font-weight: 700;
  cursor: pointer;
}
.btn-ev-inline:hover {
  background: #dbeafe;
}
.ev-inline-tag {
  padding: 1px 5px;
  border-radius: 99px;
  background: #dcfce7;
  color: #166534;
  font-size: 0.66rem;
  font-weight: 800;
}
.ev-preview-modal-card {
  width: min(920px, 95vw) !important;
  max-width: 95vw !important;
}
.ev-modal-body {
  display: flex;
  flex-direction: column;
  gap: 12px;
}
.ev-modal-meta-strip {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  padding: 8px 12px;
  border-radius: 8px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
}
.ev-meta-chip {
  font-size: 0.76rem;
  color: #475569;
  padding: 2px 8px;
  border-radius: 6px;
  background: #ffffff;
  border: 1px solid #e2e8f0;
}
.ev-meta-chip.is-savings {
  background: #f0fdf4;
  border-color: #bbf7d0;
  color: #166534;
}
.ev-image-stage {
  background: #0f172a;
  border-radius: 10px;
  padding: 12px;
  max-height: 66vh;
  overflow: auto;
  display: flex;
  justify-content: center;
  align-items: flex-start;
}
.ev-image-stage.is-zoom {
  justify-content: flex-start;
}
.ev-stage-img {
  max-width: 100%;
  max-height: 62vh;
  width: auto;
  height: auto;
  object-fit: contain;
  border-radius: 6px;
  background: #ffffff;
}
.ev-stage-img.is-zoom {
  max-width: none;
  max-height: none;
}
.ev-pdf-stage {
  width: 100%;
  height: 66vh;
  border-radius: 10px;
  overflow: hidden;
  border: 1px solid #cbd5e1;
  background: #f8fafc;
}
.ev-pdf-iframe {
  width: 100%;
  height: 100%;
  border: none;
}
.clickable-req-row {
  cursor: pointer;
  transition: background-color 0.14s ease;
}
.clickable-req-row:hover td {
  background-color: #f8fafc;
}
.clickable-req-card {
  cursor: pointer;
  transition: box-shadow 0.15s ease, transform 0.15s ease;
}
.clickable-req-card:hover {
  box-shadow: 0 6px 16px rgba(15, 23, 42, 0.08);
  transform: translateY(-1px);
}
.req-detail-modal-card {
  width: min(640px, 95vw) !important;
  max-width: 95vw !important;
  max-height: 90vh;
  display: flex;
  flex-direction: column;
}
.req-detail-modal-card > .modal-head,
.req-detail-modal-card > .modal-footer {
  flex-shrink: 0;
}
.req-detail-body {
  display: flex;
  flex-direction: column;
  gap: 14px;
  overflow-y: auto;
  flex: 1;
}
.req-detail-info-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 10px 14px;
  padding: 12px 14px;
  border-radius: 10px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
}
.req-detail-cell {
  min-width: 0;
}
.req-detail-cell.span-2 {
  grid-column: span 2;
}
.req-detail-lbl {
  display: block;
  font-size: 0.69rem;
  font-weight: 800;
  color: #64748b;
  letter-spacing: 0.03em;
  margin-bottom: 3px;
}
.req-detail-val {
  font-size: 0.85rem;
  font-weight: 700;
  color: #0f172a;
  white-space: pre-wrap;
  word-break: break-word;
  overflow-wrap: anywhere;
}
.req-detail-text-section {
  display: flex;
  flex-direction: column;
  gap: 4px;
}
.req-detail-text-box {
  padding: 12px 14px;
  border-radius: 10px;
  border: 1px solid #e2e8f0;
  background: #ffffff;
  color: #0f172a;
  font-size: 0.88rem;
  line-height: 1.55;
  white-space: pre-wrap;
  word-break: break-word;
  overflow-wrap: anywhere;
}
.req-detail-text-box.is-dc-note {
  background: #eff6ff;
  border-color: #bfdbfe;
  color: #1e3a8a;
}
@media (max-width: 600px) {
  .req-detail-info-grid {
    grid-template-columns: 1fr;
  }
  .req-detail-cell.span-2 {
    grid-column: span 1;
  }
}
</style>
