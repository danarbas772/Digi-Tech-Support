<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import api from '../services/api';
import ActionDialogModal from './ActionDialogModal.vue';
import {
  computeWeeklyDailySummary,
  computeWeeklyRowCounts,
  getFinalShiftBadgeClass,
  getFinalShiftLabel,
} from '../utils/finalScheduleHelper';

const props = defineProps({
  layanans: {
    type: Array,
    default: () => [],
  },
  submissionPeriod: {
    type: Object,
    default: () => ({ year: new Date().getFullYear(), month: new Date().getMonth() + 1 }),
  },
  refreshKey: {
    type: Number,
    default: 0,
  },
});

const emit = defineEmits(['uploaded']);

const monthNamesFullId = [
  'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
  'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember',
];
const monthOptions = monthNamesFullId.map((label, idx) => ({ value: idx + 1, label }));

const nowYear = new Date().getFullYear();

const form = ref({
  bulan: Number(props.submissionPeriod?.month) || (new Date().getMonth() + 1),
  tahun: Number(props.submissionPeriod?.year) || nowYear,
  layanan: '',
  title: '',
  notes: '',
  mark_company_approved: true,
});

const selectedFile = ref(null);
const fileInputRef = ref(null);
const uploading = ref(false);
const loadingList = ref(false);
const deletingId = ref(null);
const downloadingId = ref(null);

const previewLoading = ref(false);
const previewError = ref('');
const previewData = ref(null);
const previewLayananFilter = ref('');
const previewSearch = ref('');
const previewWeekIndex = ref(1);
const previewViewMode = ref('weekly');
const showCodeBreakdown = ref(false);

const successMsg = ref('');
const errorMsg = ref('');
const schedules = ref([]);

const filterTahun = ref('');
const filterBulan = ref('');
const filterLayanan = ref('');
const filterSearch = ref('');

// Sub-kategori di menu Jadwal Final: 'upload' | 'monthly' | 'history'
const activeSubTab = ref('upload');

// State untuk sub-tab Jadwal Bulanan All Layanan
const monthlyLoading = ref(false);
const monthlyError = ref('');
const monthlyData = ref(null);
const monthlyMonth = ref(Number(props.submissionPeriod?.month) || (new Date().getMonth() + 1));
const monthlyYear = ref(Number(props.submissionPeriod?.year) || nowYear);
const monthlyLayananFilter = ref('');
const monthlyTlFilter = ref('');
const monthlySearch = ref('');
const monthlyViewMode = ref('full');
const monthlyWeekIndex = ref(1);
const monthlyPeriodKey = ref('');

// Modal Lihat Jadwal Terimpor dari Arsip
const viewerOpen = ref(false);
const viewerLoading = ref(false);
const viewerError = ref('');
const viewerData = ref(null);
const viewerScheduleItem = ref(null);
const viewerLayanan = ref('');
const viewerSearch = ref('');
const viewerWeekIndex = ref(1);

function filterNakerScheduleRows(list, layananVal, searchVal, tlVal = '') {
  let out = Array.isArray(list) ? list : [];
  if (layananVal) {
    const targetLay = layananVal.trim().toLowerCase();
    out = out.filter(n => (n.layanan || '').trim().toLowerCase() === targetLay);
  }
  if (tlVal) {
    const targetTl = tlVal.trim().toLowerCase();
    out = out.filter(n => (n.team_leader || '').trim().toLowerCase() === targetTl);
  }
  const q = String(searchVal || '').trim().toLowerCase();
  if (q) {
    out = out.filter(n =>
      (n.nama || '').toLowerCase().includes(q)
      || (n.layanan || '').toLowerCase().includes(q)
      || (n.team_leader || '').toLowerCase().includes(q)
      || (n.username_sip || '').toLowerCase().includes(q)
    );
  }
  return out;
}

const yearOptions = computed(() => {
  return Array.from(new Set([
    nowYear - 1,
    nowYear,
    Number(props.submissionPeriod?.year) || nowYear,
    Number(form.value.tahun) || nowYear,
    nowYear + 1,
  ])).sort((a, b) => a - b);
});

const availableLayananOptions = computed(() => {
  const merged = new Set(props.layanans || []);
  for (const l of (previewData.value?.layanans || [])) {
    if (l) merged.add(l);
  }
  return Array.from(merged).sort();
});

const previewActiveWeek = computed(() => {
  const weeks = previewData.value?.weeks || [];
  return weeks.find(w => w.week_index === previewWeekIndex.value) || weeks[0] || null;
});

const previewWeekDates = computed(() => {
  const dates = previewData.value?.dates || [];
  const days = previewActiveWeek.value?.days || [];
  if (!days.length) return dates.slice(0, 7);
  const set = new Set(days);
  return dates.filter(d => set.has(d.day));
});

const previewDisplayedDates = computed(() => {
  const allDates = previewData.value?.dates || [];
  return previewViewMode.value === 'full' ? allDates : previewWeekDates.value;
});

const previewDisplayedDayNumbers = computed(() => {
  return previewDisplayedDates.value.map(d => d.day);
});

const previewFilteredNakers = computed(() =>
  filterNakerScheduleRows(
    previewData.value?.preview_nakers,
    previewLayananFilter.value,
    previewSearch.value
  )
);

const previewShiftTags = computed(() => {
  const sum = previewData.value?.shift_summary || {};
  return Object.entries(sum).map(([code, count]) => ({ code, count }));
});

const previewDailySummary = computed(() => {
  return computeWeeklyDailySummary(previewFilteredNakers.value, previewDisplayedDates.value);
});

const viewerActiveWeek = computed(() => {
  const weeks = viewerData.value?.weeks || [];
  return weeks.find(w => w.week_index === viewerWeekIndex.value) || weeks[0] || null;
});

const viewerWeekDates = computed(() => {
  const dates = viewerData.value?.dates || [];
  const days = viewerActiveWeek.value?.days || [];
  if (!days.length) return dates.slice(0, 7);
  const set = new Set(days);
  return dates.filter(d => set.has(d.day));
});

const viewerFilteredNakers = computed(() =>
  filterNakerScheduleRows(viewerData.value?.nakers, viewerLayanan.value, viewerSearch.value)
);

const viewerDailySummary = computed(() => {
  return computeWeeklyDailySummary(viewerFilteredNakers.value, viewerWeekDates.value);
});

const monthlyLayananCounts = computed(() => {
  const counts = {};
  for (const nk of (monthlyData.value?.nakers || [])) {
    const lay = String(nk.layanan || '').trim();
    if (!lay) continue;
    counts[lay] = (counts[lay] || 0) + 1;
  }
  return Object.entries(counts)
    .sort(([a], [b]) => a.localeCompare(b))
    .map(([layanan, count]) => ({ layanan, count }));
});

const monthlyTeamLeaders = computed(() => {
  const src = filterNakerScheduleRows(monthlyData.value?.nakers, monthlyLayananFilter.value, '');
  const seen = new Set();
  for (const nk of src) {
    const tl = String(nk.team_leader || '').trim();
    if (tl && tl !== '0') seen.add(tl);
  }
  return Array.from(seen).sort();
});

const monthlyFilteredNakers = computed(() =>
  filterNakerScheduleRows(
    monthlyData.value?.nakers,
    monthlyLayananFilter.value,
    monthlySearch.value,
    monthlyTlFilter.value
  )
);

const monthlyActiveWeek = computed(() => {
  const weeks = monthlyData.value?.weeks || [];
  return weeks.find(w => w.week_index === monthlyWeekIndex.value) || weeks[0] || null;
});

const monthlyDisplayedDates = computed(() => {
  const allDates = monthlyData.value?.dates || [];
  if (monthlyViewMode.value !== 'weekly') return allDates;
  const days = monthlyActiveWeek.value?.days || [];
  if (!days.length) return allDates.slice(0, 7);
  const set = new Set(days);
  return allDates.filter(d => set.has(d.day));
});

const monthlyDisplayedDayNumbers = computed(() => monthlyDisplayedDates.value.map(d => d.day));

const monthlyDailySummary = computed(() => {
  return computeWeeklyDailySummary(monthlyFilteredNakers.value, monthlyDisplayedDates.value);
});

function formatFileSize(bytes) {
  const num = Number(bytes) || 0;
  if (num < 1024) return `${num} B`;
  if (num < 1024 * 1024) return `${(num / 1024).toFixed(1)} KB`;
  return `${(num / (1024 * 1024)).toFixed(2)} MB`;
}

function getFileExtBadge(filename) {
  return (filename || '').split('.').pop()?.toUpperCase() || 'FILE';
}

function isSpreadsheetFile(filename) {
  const ext = (filename || '').split('.').pop()?.toLowerCase() || '';
  return ['xlsx', 'xls', 'csv', 'txt'].includes(ext);
}

function formatDateTimeId(iso) {
  if (!iso) return '-';
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return iso;
  return d.toLocaleString('id-ID', {
    day: '2-digit',
    month: 'short',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  });
}

function resetPreviewFilters() {
  previewLayananFilter.value = '';
  previewSearch.value = '';
}

function resetMonthlyFilters() {
  monthlyLayananFilter.value = '';
  monthlyTlFilter.value = '';
  monthlySearch.value = '';
}

async function fetchMonthlyMatrix(autoFallback = false) {
  monthlyLoading.value = true;
  monthlyError.value = '';
  try {
    const params = {
      month: monthlyMonth.value,
      year: monthlyYear.value,
      auto: autoFallback ? 1 : 0,
    };
    const { data } = await api.get('/cuti/final-schedules/matrix', { params });
    if (data) {
      monthlyData.value = data;
      if (data.month) monthlyMonth.value = Number(data.month);
      if (data.year) monthlyYear.value = Number(data.year);
      monthlyPeriodKey.value = `${monthlyYear.value}-${monthlyMonth.value}`;
      if (data.default_week_index) {
        monthlyWeekIndex.value = Number(data.default_week_index);
      }
      if (monthlyLayananFilter.value) {
        const exists = (data.nakers || []).some(
          n => (n.layanan || '').trim().toLowerCase() === monthlyLayananFilter.value.trim().toLowerCase()
        );
        if (!exists) monthlyLayananFilter.value = '';
      }
    }
  } catch (err) {
    console.error('Failed to load Jadwal Bulanan All Layanan:', err);
    monthlyError.value = err.response?.data?.message || 'Gagal memuat Jadwal Bulanan All Layanan.';
  } finally {
    monthlyLoading.value = false;
  }
}

function onMonthlyPeriodSelect() {
  const [yStr, mStr] = String(monthlyPeriodKey.value || '').split('-');
  const yr = Number(yStr);
  const mo = Number(mStr);
  if (yr && mo) {
    monthlyYear.value = yr;
    monthlyMonth.value = mo;
    fetchMonthlyMatrix(false);
  }
}

function switchSubTab(tab) {
  activeSubTab.value = tab;
  if (tab === 'monthly' && !monthlyData.value && !monthlyLoading.value) {
    fetchMonthlyMatrix(true);
  } else if (tab === 'history') {
    fetchSchedules();
  }
}

function onMonthlyLayananChange() {
  monthlyTlFilter.value = '';
}

async function detectAndPreviewFile(file) {
  previewData.value = null;
  previewError.value = '';
  previewLayananFilter.value = '';
  previewSearch.value = '';
  showCodeBreakdown.value = false;

  if (!file || !isSpreadsheetFile(file.name)) {
    return;
  }

  previewLoading.value = true;
  try {
    const fd = new FormData();
    fd.append('file', file);
    const { data } = await api.post('/cuti/final-schedules/preview', fd, {
      headers: { 'Content-Type': 'multipart/form-data' },
    });

    if (data?.is_spreadsheet) {
      previewData.value = data;
      if (data.detected_month) {
        form.value.bulan = Number(data.detected_month);
      }
      if (data.detected_year) {
        form.value.tahun = Number(data.detected_year);
      }
      form.value.layanan = data.is_combined ? '' : (data.detected_layanan || '');
      previewWeekIndex.value = Number(data.default_week_index) || 1;
    }
  } catch (err) {
    console.error('Preview final schedule failed:', err);
    previewError.value = err.response?.data?.message || 'Gagal mendeteksi format jadwal Excel/CSV.';
  } finally {
    previewLoading.value = false;
  }
}

function onFileChange(e) {
  const f = e.target.files?.[0] || null;
  selectedFile.value = f;
  errorMsg.value = '';
  successMsg.value = '';
  if (f) {
    detectAndPreviewFile(f);
  } else {
    previewData.value = null;
    previewError.value = '';
  }
}

function clearFile() {
  selectedFile.value = null;
  previewData.value = null;
  previewError.value = '';
  previewLayananFilter.value = '';
  previewSearch.value = '';
  showCodeBreakdown.value = false;
  if (fileInputRef.value) {
    fileInputRef.value.value = '';
  }
}

async function fetchSchedules() {
  loadingList.value = true;
  try {
    const params = {};
    if (filterTahun.value) params.tahun = filterTahun.value;
    if (filterBulan.value) params.bulan = filterBulan.value;
    if (filterLayanan.value) params.layanan = filterLayanan.value;
    if (filterSearch.value.trim()) params.search = filterSearch.value.trim();

    const { data } = await api.get('/cuti/final-schedules', { params });
    schedules.value = data?.data || [];
  } catch (err) {
    console.error('Failed to fetch final schedules:', err);
    errorMsg.value = err.response?.data?.message || 'Gagal memuat daftar jadwal final.';
  } finally {
    loadingList.value = false;
  }
}

async function submitUpload() {
  errorMsg.value = '';
  successMsg.value = '';

  if (!selectedFile.value) {
    errorMsg.value = 'Silakan pilih file Jadwal Final (.xlsx, .xls, .csv, .pdf, atau gambar) terlebih dahulu.';
    return;
  }

  uploading.value = true;
  try {
    const fd = new FormData();
    fd.append('file', selectedFile.value);
    fd.append('bulan', String(form.value.bulan));
    fd.append('tahun', String(form.value.tahun));
    fd.append('layanan', form.value.layanan || '');
    fd.append('title', form.value.title || '');
    fd.append('notes', form.value.notes || '');
    fd.append('mark_company_approved', form.value.mark_company_approved ? '1' : '0');
    fd.append('auto_detect_period', previewData.value ? '0' : '1');

    const { data } = await api.post('/cuti/final-schedules', fd, {
      headers: { 'Content-Type': 'multipart/form-data' },
    });

    successMsg.value = data?.message || 'Jadwal Final berhasil diunggah.';
    const importedCount = Number(data?.data?.imported_nakers_count || 0);
    if (data?.data?.bulan) monthlyMonth.value = Number(data.data.bulan);
    if (data?.data?.tahun) monthlyYear.value = Number(data.data.tahun);
    form.value.title = '';
    form.value.notes = '';
    clearFile();
    await fetchSchedules();
    if (importedCount > 0) {
      await fetchMonthlyMatrix(false);
    } else {
      await fetchMonthlyMatrix(true);
    }
    emit('uploaded', data?.data || null);
  } catch (err) {
    console.error('Upload final schedule failed:', err);
    errorMsg.value = err.response?.data?.message || 'Gagal mengunggah Jadwal Final.';
  } finally {
    uploading.value = false;
  }
}

async function openScheduleViewer(item) {
  viewerOpen.value = true;
  viewerLoading.value = true;
  viewerError.value = '';
  viewerData.value = null;
  viewerScheduleItem.value = item;
  viewerLayanan.value = '';
  viewerSearch.value = '';
  viewerWeekIndex.value = 1;

  try {
    const { data } = await api.get('/cuti/final-schedules/matrix', {
      params: { final_schedule_id: item.id },
    });
    viewerData.value = data;
    viewerWeekIndex.value = Number(data?.default_week_index) || 1;
  } catch (err) {
    console.error('Failed to load imported final schedule:', err);
    viewerError.value = err.response?.data?.message || 'Gagal memuat isi jadwal final terimpor.';
  } finally {
    viewerLoading.value = false;
  }
}

function isInlinePreviewable(item) {
  const name = String(item?.original_filename || '').toLowerCase();
  const mime = String(item?.mime_type || '').toLowerCase();
  return name.endsWith('.pdf') || mime.includes('pdf') || mime.startsWith('image/') || /\.(jpg|jpeg|png)$/.test(name);
}

async function previewUploadedFile(item) {
  if (!item?.id) return;
  errorMsg.value = '';
  try {
    const response = await api.get(`/cuti/final-schedules/${item.id}/file`, {
      params: { inline: 1 },
      responseType: 'blob',
    });
    const contentType = response.headers['content-type'] || item.mime_type || 'application/octet-stream';
    const blob = new Blob([response.data], { type: contentType });
    const url = window.URL.createObjectURL(blob);
    window.open(url, '_blank', 'noopener');
    setTimeout(() => window.URL.revokeObjectURL(url), 60000);
  } catch (err) {
    errorMsg.value = err.response?.data?.message || 'Gagal membuka preview file Jadwal Final.';
  }
}

async function downloadFile(item) {
  if (!item?.id) return;
  downloadingId.value = item.id;
  errorMsg.value = '';
  try {
    const response = await api.get(`/cuti/final-schedules/${item.id}/file`, {
      params: { download: 1 },
      responseType: 'blob',
    });
    const contentType = response.headers['content-type'] || item.mime_type || 'application/octet-stream';
    const blob = new Blob([response.data], { type: contentType });
    const url = window.URL.createObjectURL(blob);
    const filename = item.original_filename || `jadwal-final-${item.tahun}-${item.bulan}.xlsx`;
    const a = document.createElement('a');
    a.href = url;
    a.download = filename;
    document.body.appendChild(a);
    a.click();
    a.remove();
    setTimeout(() => window.URL.revokeObjectURL(url), 10000);
  } catch (err) {
    console.error('Download final schedule failed:', err);
    errorMsg.value = err.response?.data?.message || 'Gagal mengunduh file Jadwal Final.';
  } finally {
    downloadingId.value = null;
  }
}

const deleteDialog = ref({
  open: false,
  target: null,
  loading: false,
});

function deleteSchedule(item) {
  deleteDialog.value = {
    open: true,
    target: item,
    loading: false,
  };
}

async function confirmDeleteSchedule() {
  const item = deleteDialog.value.target;
  if (!item) return;
  deleteDialog.value.loading = true;
  deletingId.value = item.id;
  errorMsg.value = '';
  successMsg.value = '';
  try {
    const { data } = await api.delete(`/cuti/final-schedules/${item.id}`);
    successMsg.value = data?.message || 'Dokumen Jadwal Final berhasil dihapus.';
    deleteDialog.value.open = false;
    await fetchSchedules();
    await fetchMonthlyMatrix(true);
  } catch (err) {
    console.error('Delete final schedule failed:', err);
    errorMsg.value = err.response?.data?.message || 'Gagal menghapus dokumen Jadwal Final.';
    deleteDialog.value.open = false;
  } finally {
    deleteDialog.value.loading = false;
    deletingId.value = null;
  }
}

onMounted(() => {
  fetchSchedules();
  fetchMonthlyMatrix(true);
});

watch(
  () => props.refreshKey,
  (val, oldVal) => {
    if (val && val !== oldVal) {
      fetchSchedules();
      fetchMonthlyMatrix(false);
    }
  }
);
</script>

<template>
  <div class="uf-wrap">
    <!-- Sub-Menu Kategori: Upload Jadwal, Jadwal Bulanan All Layanan & Riwayat/Log Upload -->
    <div class="uf-subnav-bar">
      <div class="uf-subnav-tabs" role="tablist">
        <button
          type="button"
          class="uf-subtab-btn"
          :class="{ active: activeSubTab === 'upload' }"
          @click="switchSubTab('upload')"
        >
          <span>📤 Upload Jadwal</span>
        </button>
        <button
          type="button"
          class="uf-subtab-btn"
          :class="{ active: activeSubTab === 'monthly' }"
          @click="switchSubTab('monthly')"
        >
          <span>📅 Jadwal Bulanan All Layanan</span>
          <span v-if="monthlyData?.has_schedule" class="uf-subtab-pill is-ok">
            {{ monthlyData.month_name }} ({{ monthlyData.nakers?.length || 0 }} Org)
          </span>
        </button>
        <button
          type="button"
          class="uf-subtab-btn"
          :class="{ active: activeSubTab === 'history' }"
          @click="switchSubTab('history')"
        >
          <span>🕘 Riwayat &amp; Log Upload</span>
          <span v-if="schedules.length > 0" class="uf-subtab-pill">{{ schedules.length }} File</span>
        </button>
      </div>
    </div>

    <!-- Alerts -->
    <div v-if="successMsg" class="uf-alert uf-alert-success">
      <div class="uf-alert-left">
        <span>✓ {{ successMsg }}</span>
        <button
          v-if="activeSubTab === 'upload' && monthlyData?.has_schedule"
          type="button"
          class="uf-goto-monthly-btn"
          @click="switchSubTab('monthly')"
        >
          📅 Lihat Jadwal Bulanan →
        </button>
        <button
          v-if="activeSubTab === 'upload' && schedules.length > 0"
          type="button"
          class="uf-goto-monthly-btn"
          @click="switchSubTab('history')"
        >
          🕘 Lihat Log Upload →
        </button>
      </div>
      <button type="button" class="uf-alert-x" @click="successMsg = ''">&times;</button>
    </div>
    <div v-if="errorMsg" class="uf-alert uf-alert-error">
      <span>⚠ {{ errorMsg }}</span>
      <button type="button" class="uf-alert-x" @click="errorMsg = ''">&times;</button>
    </div>

    <!-- KATEGORI 1: UPLOAD JADWAL FINAL + ARSIP -->
    <template v-if="activeSubTab === 'upload'">
    <!-- Card 1: Form Upload & Import Jadwal Final -->
    <div class="uf-card">
      <div class="uf-card-head">
        <div>
          <h3 class="uf-title">📤 Upload &amp; Import Jadwal Final</h3>
        </div>
      </div>

      <form @submit.prevent="submitUpload" class="uf-form-grid">
        <div class="uf-field uf-span-2">
          <label class="uf-label">FILE JADWAL FINAL * <span class="uf-hint-inline">(Maks 20 MB: XLSX, XLS, CSV, PDF, JPG, PNG)</span></label>
          <div class="uf-dropzone">
            <input
              ref="fileInputRef"
              type="file"
              accept=".xlsx,.xls,.csv,.pdf,.jpg,.jpeg,.png"
              @change="onFileChange"
              class="uf-file-input"
            />
            <div v-if="selectedFile" class="uf-file-chosen">
              <span class="uf-ext-badge">{{ getFileExtBadge(selectedFile.name) }}</span>
              <span class="uf-file-name">{{ selectedFile.name }}</span>
              <span class="uf-file-size">({{ formatFileSize(selectedFile.size) }})</span>
              <button type="button" class="uf-btn-clear-file" @click="clearFile">Hapus</button>
            </div>
            <div v-else class="uf-file-placeholder">
              Pilih atau letakkan file jadwal final gabungan / layanan di sini untuk deteksi otomatis...
            </div>
          </div>
        </div>

        <!-- Panel Deteksi & Preview Otomatis File Jadwal -->
        <div v-if="previewLoading" class="uf-span-2 uf-detect-loading">
          ⏳ Mendeteksi struktur sheet, periode, layanan, dan seluruh jadwal shift naker...
        </div>
        <div v-else-if="previewError" class="uf-span-2 uf-alert uf-alert-error">
          <span>⚠ {{ previewError }}</span>
        </div>
        <div v-else-if="previewData" class="uf-span-2 uf-preview-box">
          <!-- Header Ringkasan File Terdeteksi -->
          <div class="uf-preview-head">
            <div class="uf-preview-badges">
              <span class="uf-det-pill is-ok">✓ Jadwal Terdeteksi</span>
              <span class="uf-det-pill">📅 {{ previewData.detected_month_name }}</span>
              <span class="uf-det-pill">📄 Sheet: {{ previewData.source_sheet }}</span>
            </div>

            <div class="uf-preview-metrics">
              <div class="uf-kpi-mini">
                <strong>{{ previewData.nakers_count }}</strong>
                <span>Naker</span>
              </div>
              <div class="uf-kpi-mini">
                <strong>{{ previewData.layanans_count }}</strong>
                <span>Layanan</span>
              </div>
              <div class="uf-kpi-mini">
                <strong>{{ previewData.entries_count?.toLocaleString('id-ID') }}</strong>
                <span>Sel Jadwal</span>
              </div>
              <button
                v-if="previewShiftTags.length"
                type="button"
                class="uf-code-toggle-btn"
                :class="{ active: showCodeBreakdown }"
                @click="showCodeBreakdown = !showCodeBreakdown"
              >
                {{ showCodeBreakdown ? '▲ Tutup Detail Kode' : `📊 Detail Kode (${previewShiftTags.length})` }}
              </button>
            </div>
          </div>

          <!-- Panel Deteksi Perubahan & Eliminasi Naker (Acuan Data Naker) -->
          <div
            v-if="previewData.change_summary && (
              previewData.change_summary.layanan_changed_count > 0
              || previewData.change_summary.eliminated_resign_count > 0
              || previewData.change_summary.resign_count > 0
              || previewData.change_summary.baru_count > 0
              || previewData.change_summary.acuan_mismatch_count > 0
            )"
            class="uf-change-detect-box"
          >
            <div class="uf-change-detect-head">
              <strong>Deteksi Plotting &amp; Acuan Data Naker:</strong>
              <span v-if="previewData.change_summary.layanan_changed_count > 0" class="uf-chg-chip is-layanan">
                {{ previewData.change_summary.layanan_changed_count }} Pindah Layanan
              </span>
              <span v-if="previewData.change_summary.baru_count > 0" class="uf-chg-chip is-baru">
                +{{ previewData.change_summary.baru_count }} Baru
              </span>
              <span v-if="previewData.change_summary.resign_count > 0" class="uf-chg-chip is-resign">
                {{ previewData.change_summary.resign_count }} Bertanda RESIGN (Eliminasi bln depan)
              </span>
              <span v-if="previewData.change_summary.eliminated_resign_count > 0" class="uf-chg-chip is-elim">
                {{ previewData.change_summary.eliminated_resign_count }} Resign Lama Tereliminasi Otomatis
              </span>
              <span v-if="previewData.change_summary.acuan_mismatch_count > 0" class="uf-chg-chip is-warn">
                {{ previewData.change_summary.acuan_mismatch_count }} Selisih dg Acuan Data Naker
              </span>
            </div>

            <div v-if="previewData.change_summary.eliminated_resign_nakers?.length" class="uf-chg-detail-line is-elim">
              <strong>Tereliminasi otomatis (sudah resign bulan sebelumnya):</strong>
              {{ previewData.change_summary.eliminated_resign_nakers.map(x => `${x.nama} (${x.resigned_period})`).join(', ') }}
            </div>
            <div v-if="previewData.change_summary.mutated_nakers?.length" class="uf-chg-detail-line">
              <strong>Mutasi / Perubahan Terdeteksi:</strong>
              {{ previewData.change_summary.mutated_nakers.slice(0, 8).map(m => m.prev_layanan ? `${m.nama}: ${m.prev_layanan} -> ${m.to_layanan}` : `${m.nama} (${m.to_layanan})`).join(' | ') }}
              <span v-if="previewData.change_summary.mutated_nakers.length > 8"> (+{{ previewData.change_summary.mutated_nakers.length - 8 }} lainnya)</span>
            </div>
          </div>

          <!-- Drawer Rincian Kode Shift Terdeteksi (Opsional / Collapsible) -->
          <div v-if="showCodeBreakdown && previewShiftTags.length" class="uf-shift-strip">
            <span class="uf-strip-lbl">Rincian Kode di File:</span>
            <span
              v-for="st in previewShiftTags"
              :key="'ps-' + st.code"
              class="uf-shift-chip"
            >
              <span class="fs-mini-badge" :class="getFinalShiftBadgeClass(st.code)">{{ st.code }}</span>
              <strong>{{ st.count.toLocaleString('id-ID') }}</strong>
            </span>
          </div>

          <!-- Bar Kontrol Utama: Filter Layanan + Search + Mode Tampilan -->
          <div class="uf-preview-controls">
            <div class="uf-ctrl-group uf-ctrl-layanan">
              <label class="uf-ctrl-lbl">Layanan:</label>
              <select v-model="previewLayananFilter" class="uf-filter-inp uf-select-layanan">
                <option value="">Semua Layanan ({{ previewData.nakers_count }} Naker)</option>
                <option
                  v-for="lb in previewData.layanans_breakdown"
                  :key="'pl-' + lb.layanan"
                  :value="lb.layanan"
                >
                  {{ lb.layanan }} ({{ lb.count }})
                </option>
              </select>
            </div>

            <div class="uf-ctrl-group uf-ctrl-search">
              <input
                v-model="previewSearch"
                type="text"
                placeholder="Cari nama naker, TL, atau SIP..."
                class="uf-filter-inp uf-search-inp"
              />
            </div>

            <div class="uf-view-mode-switch" role="group" aria-label="Mode tampilan preview">
              <button
                type="button"
                class="uf-view-btn"
                :class="{ active: previewViewMode === 'weekly' }"
                @click="previewViewMode = 'weekly'"
              >
                Per Minggu
              </button>
              <button
                type="button"
                class="uf-view-btn"
                :class="{ active: previewViewMode === 'full' }"
                @click="previewViewMode = 'full'"
              >
                Full Bulan ({{ previewData.dates?.length || 0 }} Hari)
              </button>
            </div>
          </div>

          <!-- Sub-toolbar: Selector Minggu + Info Baris & Legenda Warna -->
          <div class="uf-preview-toolbar">
            <div v-if="previewViewMode === 'weekly'" class="uf-week-pills">
              <button
                v-for="wk in previewData.weeks"
                :key="'pw-' + wk.week_index"
                type="button"
                class="uf-week-btn"
                :class="{ active: previewWeekIndex === wk.week_index }"
                @click="previewWeekIndex = wk.week_index"
              >
                {{ wk.label }} <small>({{ wk.range_label }})</small>
              </button>
            </div>
            <div v-else class="uf-full-mode-note">
              Menampilkan seluruh tanggal 1–{{ previewData.dates?.length || 31 }} ({{ previewData.detected_month_name }}) &bull; Geser ke kanan untuk melihat tanggal lainnya.
            </div>

            <div class="uf-preview-right-meta">
              <div class="uf-mini-legend">
                <span class="uf-leg-item"><span class="fs-mini-badge fs-badge-shift">Shift</span> Kerja</span>
                <span class="uf-leg-item"><span class="fs-mini-badge fs-badge-po">P/O</span> Shift P/O</span>
                <span class="uf-leg-item"><span class="fs-mini-badge fs-badge-fg">F/G</span> Shift F/G</span>
                <span class="uf-leg-item"><span class="fs-mini-badge fs-badge-ai">A/I</span> Shift A/I</span>
                <span class="uf-leg-item"><span class="fs-mini-badge fs-badge-off">L</span> Libur</span>
                <span class="uf-leg-item"><span class="fs-mini-badge fs-badge-cuti">CUTI</span> Cuti</span>
                <span class="uf-leg-item"><span class="fs-mini-badge fs-badge-ctsk">CTSK</span> Khusus</span>
              </div>
              <span class="uf-showing-count">
                Menampilkan <strong>{{ previewFilteredNakers.length }}</strong> / {{ previewData.nakers_count }} naker
              </span>
              <button
                v-if="previewLayananFilter || previewSearch"
                type="button"
                class="uf-reset-filter-btn"
                @click="resetPreviewFilters"
              >
                Reset
              </button>
            </div>
          </div>

          <!-- Tabel Preview Jadwal (Sticky Header, Sticky Nama, Sticky Footer) -->
          <div class="uf-preview-scroll" :class="{ 'is-full-month': previewViewMode === 'full' }">
            <table class="uf-preview-table">
              <thead>
                <tr>
                  <th class="uf-p-no uf-sticky-col uf-col-no">NO</th>
                  <th class="uf-p-nama uf-sticky-col uf-col-nama">NAMA &amp; LAYANAN</th>
                  <th
                    v-for="d in previewDisplayedDates"
                    :key="'pd-' + d.day"
                    class="uf-p-day-th"
                    :class="{ 'is-wknd': d.is_weekend }"
                  >
                    <div>{{ d.day }}</div>
                    <small>{{ d.day_name }}</small>
                  </th>
                  <th class="uf-p-sum-th">SHIFT</th>
                  <th class="uf-p-sum-th uf-th-l">L</th>
                  <th class="uf-p-sum-th uf-th-cuti">CUTI</th>
                </tr>
              </thead>
              <tbody>
                <tr v-if="previewFilteredNakers.length === 0">
                  <td :colspan="previewDisplayedDates.length + 5" class="uf-p-empty">
                    Tidak ada data naker cocok dengan filter preview.
                  </td>
                </tr>
                <tr v-else v-for="(nk, idx) in previewFilteredNakers" :key="'pnk-' + nk.norm_nama + idx" class="uf-p-row">
                  <td class="uf-p-no uf-sticky-col uf-col-no">{{ idx + 1 }}</td>
                  <td class="uf-p-nama uf-sticky-col uf-col-nama">
                    <div class="uf-p-name" :title="nk.nama">{{ nk.nama }}</div>
                    <div class="uf-p-meta">
                      <span class="uf-lay-tag" :title="nk.layanan">{{ nk.layanan }}</span>
                      <span v-if="nk.team_leader" class="uf-tl-txt">&bull; TL: {{ nk.team_leader }}</span>
                    </div>
                    <div v-if="nk.change_status === 'resign'" class="uf-row-chg-tag is-resign">
                      RESIGN (Tereliminasi bln depan)
                    </div>
                    <div v-else-if="nk.change_status === 'pindah_layanan'" class="uf-row-chg-tag is-layanan" :title="nk.change_notes || ''">
                      Pindah dari: {{ nk.prev_layanan }}
                    </div>
                    <div v-else-if="nk.change_status === 'baru'" class="uf-row-chg-tag is-baru">
                      Baru di jadwal
                    </div>
                  </td>
                  <td
                    v-for="d in previewDisplayedDates"
                    :key="'pcell-' + nk.norm_nama + '-' + d.day"
                    class="uf-p-day-td"
                    :class="{ 'is-wknd': d.is_weekend }"
                    :title="getFinalShiftLabel(nk.days?.[d.day] || nk.days?.[String(d.day)])"
                  >
                    <span
                      v-if="nk.days?.[d.day] || nk.days?.[String(d.day)]"
                      class="fs-badge"
                      :class="getFinalShiftBadgeClass(nk.days?.[d.day] || nk.days?.[String(d.day)])"
                    >
                      {{ nk.days?.[d.day] || nk.days?.[String(d.day)] }}
                    </span>
                    <span v-else class="uf-p-dash">-</span>
                  </td>
                  <td class="uf-p-sum text-emerald">{{ computeWeeklyRowCounts(nk.days, previewDisplayedDayNumbers).shift }}</td>
                  <td class="uf-p-sum text-off-dark">{{ computeWeeklyRowCounts(nk.days, previewDisplayedDayNumbers).off }}</td>
                  <td class="uf-p-sum text-purple">{{ computeWeeklyRowCounts(nk.days, previewDisplayedDayNumbers).cuti }}</td>
                </tr>
              </tbody>
              <tfoot v-if="previewFilteredNakers.length > 0">
                <tr class="uf-p-foot">
                  <td class="uf-p-no uf-sticky-col uf-col-no"></td>
                  <td class="uf-p-nama uf-sticky-col uf-col-nama"><strong>ON DUTY / OFF (L) / CUTI</strong></td>
                  <td
                    v-for="d in previewDisplayedDates"
                    :key="'pf-' + d.day"
                    class="uf-p-foot-cell"
                    :class="{ 'is-wknd': d.is_weekend }"
                  >
                    <span class="text-emerald">{{ previewDailySummary[d.day]?.onDuty || 0 }}</span> /
                    <span class="text-off-dark">{{ previewDailySummary[d.day]?.off || 0 }}</span> /
                    <span class="text-purple">{{ previewDailySummary[d.day]?.leave || 0 }}</span>
                  </td>
                  <td colspan="3" class="uf-p-foot-total">{{ previewFilteredNakers.length }} Org</td>
                </tr>
              </tfoot>
            </table>
          </div>
        </div>

        <div class="uf-field">
          <label class="uf-label">BULAN JADWAL *</label>
          <select v-model.number="form.bulan" class="uf-input" required>
            <option v-for="m in monthOptions" :key="'ub-' + m.value" :value="m.value">{{ m.label }}</option>
          </select>
        </div>

        <div class="uf-field">
          <label class="uf-label">TAHUN *</label>
          <input v-model.number="form.tahun" type="number" min="2020" max="2050" class="uf-input" required />
        </div>

        <div class="uf-field">
          <label class="uf-label">LAYANAN / CAKUPAN</label>
          <select v-model="form.layanan" class="uf-input">
            <option value="">Semua Layanan (ALL LAYANAN / Gabungan)</option>
            <option v-for="lay in availableLayananOptions" :key="'ul-' + lay" :value="lay">{{ lay }}</option>
          </select>
        </div>

        <div class="uf-field">
          <label class="uf-label">JUDUL DOKUMEN (OPSIONAL)</label>
          <input
            v-model="form.title"
            type="text"
            class="uf-input"
            :placeholder="`Contoh: Jadwal Final ${monthNamesFullId[form.bulan - 1] || ''} ${form.tahun}`"
          />
        </div>

        <div class="uf-field uf-span-2">
          <label class="uf-label">CATATAN / KETERANGAN (OPSIONAL)</label>
          <textarea
            v-model="form.notes"
            rows="2"
            class="uf-input uf-textarea"
            placeholder="Catatan revisi, pengesahan manajemen, atau keterangan shift..."
          ></textarea>
        </div>

        <div class="uf-span-2 uf-chk-box">
          <label class="uf-chk-label">
            <input type="checkbox" v-model="form.mark_company_approved" />
            <span>
              <strong>Sekaligus tandai pengajuan ACC DC pada periode ini sebagai Jadwal Final Resmi</strong>
              <small>Menyetel status pengesahan final perusahaan pada pengajuan yang sudah di-ACC DC di bulan &amp; layanan terkait.</small>
            </span>
          </label>
        </div>

        <div class="uf-span-2 uf-actions">
          <button type="submit" class="uf-btn-primary" :disabled="uploading || previewLoading">
            {{ uploading ? 'Mengunggah & Mengimpor...' : (previewData ? `⬆️ Upload & Import (${previewData.nakers_count} Naker)` : '⬆️ Upload & Simpan Jadwal Final') }}
          </button>
        </div>
      </form>
    </div>
    </template>

    <!-- KATEGORI 3: RIWAYAT & LOG UPLOAD JADWAL FINAL -->
    <div v-else-if="activeSubTab === 'history'" class="uf-card">
      <div class="uf-card-head uf-head-wrap">
        <div>
          <h3 class="uf-title">🕘 Riwayat &amp; Log Upload Jadwal Final ({{ schedules.length }})</h3>
        </div>

        <div class="uf-filters">
          <select v-model="filterTahun" @change="fetchSchedules" class="uf-filter-inp">
            <option value="">Semua Tahun</option>
            <option v-for="yr in yearOptions" :key="'fy-' + yr" :value="yr">{{ yr }}</option>
          </select>
          <select v-model="filterBulan" @change="fetchSchedules" class="uf-filter-inp">
            <option value="">Semua Bulan</option>
            <option v-for="m in monthOptions" :key="'fm-' + m.value" :value="m.value">{{ m.label }}</option>
          </select>
          <select v-model="filterLayanan" @change="fetchSchedules" class="uf-filter-inp">
            <option value="">Semua Layanan</option>
            <option value="ALL LAYANAN">ALL LAYANAN</option>
            <option v-for="lay in availableLayananOptions" :key="'fl-' + lay" :value="lay">{{ lay }}</option>
          </select>
          <input
            v-model="filterSearch"
            @keyup.enter="fetchSchedules"
            type="text"
            placeholder="Cari judul / nama file..."
            class="uf-filter-inp uf-search-inp"
          />
          <button type="button" class="uf-btn-sec" @click="fetchSchedules" :disabled="loadingList">
            ↻ Refresh
          </button>
        </div>
      </div>

      <div v-if="loadingList" class="uf-empty">Memuat log upload jadwal final...</div>
      <div v-else-if="schedules.length === 0" class="uf-empty">
        Belum ada log upload Jadwal Final pada filter ini.
      </div>
      <div v-else class="uf-table-scroll">
        <table class="uf-table">
          <thead>
            <tr>
              <th>WAKTU UPLOAD</th>
              <th>PERIODE</th>
              <th>FILE ASLI &amp; FORMAT</th>
              <th>LAYANAN &amp; HASIL IMPOR</th>
              <th>PENGUNGGAH</th>
              <th>CATATAN</th>
              <th class="text-right">AKSI</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="item in schedules" :key="'fs-' + item.id">
              <td>
                <div class="uf-uploader">{{ formatDateTimeId(item.created_at) }}</div>
              </td>
              <td>
                <span class="uf-period-badge">{{ item.periode_label || `${item.bulan}/${item.tahun}` }}</span>
              </td>
              <td>
                <div class="uf-doc-title">{{ item.title }}</div>
                <div class="uf-doc-meta">
                  <span class="uf-ext-sm">{{ getFileExtBadge(item.original_filename) }}</span>
                  <span>{{ item.original_filename }}</span>
                  <span>&bull; {{ formatFileSize(item.file_size) }}</span>
                </div>
              </td>
              <td>
                <span class="uf-lay-pill">{{ item.layanan || 'ALL LAYANAN' }}</span>
                <div v-if="item.imported_nakers_count > 0" class="uf-import-meta">
                  ✓ {{ item.imported_nakers_count }} naker diimpor
                  <span v-if="item.imported_layanans?.length">({{ item.imported_layanans.length }} layanan)</span>
                  <span v-if="item.source_sheet"> &bull; {{ item.source_sheet }}</span>
                </div>
                <div v-if="item.approved_requests_count > 0" class="uf-sync-meta">
                  ✓ {{ item.approved_requests_count }} jadwal ACC disahkan
                </div>
              </td>
              <td>
                <div class="uf-uploader">{{ item.uploader?.name || 'Desk Control' }}</div>
              </td>
              <td class="uf-notes-cell">{{ item.notes || '-' }}</td>
              <td class="text-right">
                <div class="uf-row-actions">
                  <button
                    v-if="item.imported_nakers_count > 0"
                    type="button"
                    class="uf-btn-view"
                    @click="openScheduleViewer(item)"
                    title="Lihat isi jadwal terimpor"
                  >
                    👁️ Lihat
                  </button>
                  <button
                    v-else-if="item.has_file && isInlinePreviewable(item)"
                    type="button"
                    class="uf-btn-view"
                    @click="previewUploadedFile(item)"
                    title="Buka preview dokumen asli"
                  >
                    👁️ Lihat
                  </button>
                  <button
                    v-if="item.has_file !== false"
                    type="button"
                    class="uf-btn-dl"
                    @click="downloadFile(item)"
                    :disabled="downloadingId === item.id"
                    :title="`Unduh ulang file asli (${item.original_filename || getFileExtBadge(item.original_filename)}) tanpa mengubah format`"
                  >
                    {{ downloadingId === item.id ? '...' : '⬇ Unduh Asli' }}
                  </button>
                  <button
                    type="button"
                    class="uf-btn-del"
                    @click="deleteSchedule(item)"
                    :disabled="deletingId === item.id"
                  >
                    {{ deletingId === item.id ? '...' : 'Hapus' }}
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- KATEGORI 2: JADWAL BULANAN ALL LAYANAN (HASIL UPLOAD JADWAL FINAL) -->
    <div v-else class="uf-card">
      <div class="uf-card-head uf-head-wrap">
        <div>
          <h3 class="uf-title">📅 Jadwal Bulanan All Layanan</h3>
        </div>

        <div class="uf-filters">
          <select
            v-if="monthlyData?.available_periods?.length"
            v-model="monthlyPeriodKey"
            @change="onMonthlyPeriodSelect"
            class="uf-filter-inp"
            title="Pilih periode yang memiliki Jadwal Final terimpor"
          >
            <option
              v-for="per in monthlyData.available_periods"
              :key="'mper-' + per.tahun + '-' + per.bulan"
              :value="`${per.tahun}-${per.bulan}`"
            >
              📅 {{ per.label }}
            </option>
          </select>

          <select v-model.number="monthlyMonth" @change="fetchMonthlyMatrix(false)" class="uf-filter-inp">
            <option v-for="m in monthOptions" :key="'mm-' + m.value" :value="m.value">{{ m.label }}</option>
          </select>

          <input
            v-model.number="monthlyYear"
            @change="fetchMonthlyMatrix(false)"
            type="number"
            min="2020"
            max="2050"
            class="uf-filter-inp uf-year-inp"
          />

          <button type="button" class="uf-btn-sec" @click="fetchMonthlyMatrix(false)" :disabled="monthlyLoading">
            {{ monthlyLoading ? 'Memuat...' : '🔄 Refresh' }}
          </button>

          <button type="button" class="uf-btn-sec uf-btn-upload-jump" @click="switchSubTab('upload')">
            + Upload Jadwal
          </button>
        </div>
      </div>

      <div v-if="monthlyLoading && !monthlyData" class="uf-empty">
        Memuat Jadwal Bulanan All Layanan...
      </div>
      <div v-else-if="monthlyError" class="uf-alert uf-alert-error">
        <span>⚠ {{ monthlyError }}</span>
      </div>
      <div v-else-if="!monthlyData?.has_schedule" class="uf-empty-monthly">
        <div class="uf-empty-icon">🗓️</div>
        <div class="uf-empty-title">Belum ada Jadwal Final terimpor untuk periode {{ monthlyData?.month_name || `${monthlyMonth}/${monthlyYear}` }}</div>
        <p class="uf-empty-sub">
          Unggah file Excel jadwal gabungan / per layanan melalui tab <strong>Upload Jadwal</strong> agar seluruh naker tampil di sini.
        </p>
        <button type="button" class="uf-btn-primary" @click="switchSubTab('upload')">
          📤 Buka Upload Jadwal Final
        </button>
      </div>
      <template v-else>
        <!-- Strip Informasi Jadwal Aktif -->
        <div class="uf-monthly-meta-strip">
          <div class="uf-preview-badges">
            <span class="uf-det-pill is-ok">✓ {{ monthlyData.schedule?.title || 'Jadwal Final Aktif' }}</span>
            <span class="uf-det-pill">📅 {{ monthlyData.month_name }}</span>
            <span v-if="monthlyData.schedule?.source_sheet" class="uf-det-pill">📄 Sheet: {{ monthlyData.schedule.source_sheet }}</span>
            <span v-if="monthlyData.schedule?.uploader_name" class="uf-det-pill">👤 {{ monthlyData.schedule.uploader_name }}</span>
            <span v-if="monthlyData.schedule?.change_summary?.eliminated_resign_count > 0" class="uf-det-pill is-elim-pill">
              {{ monthlyData.schedule.change_summary.eliminated_resign_count }} Resign Tereliminasi
            </span>
            <span v-if="monthlyData.schedule?.change_summary?.layanan_changed_count > 0" class="uf-det-pill is-chg-pill">
              {{ monthlyData.schedule.change_summary.layanan_changed_count }} Pindah Layanan
            </span>
          </div>
          <div class="uf-preview-metrics">
            <div class="uf-kpi-mini">
              <strong>{{ monthlyData.nakers?.length || 0 }}</strong>
              <span>Total Naker</span>
            </div>
            <div class="uf-kpi-mini">
              <strong>{{ monthlyLayananCounts.length }}</strong>
              <span>Layanan</span>
            </div>
            <button
              v-if="monthlyData.schedule?.has_file"
              type="button"
              class="uf-btn-dl"
              :disabled="downloadingId === monthlyData.schedule?.id"
              @click="downloadFile(monthlyData.schedule)"
              :title="`Unduh file asli (${monthlyData.schedule?.original_filename || 'file'})`"
            >
              {{ downloadingId === monthlyData.schedule?.id ? '...' : '⬇ Unduh File Asli' }}
            </button>
          </div>
        </div>

        <!-- Bar Kontrol Filter Layanan, TL, Search & View Mode -->
        <div class="uf-preview-controls">
          <div class="uf-ctrl-group uf-ctrl-layanan">
            <label class="uf-ctrl-lbl">Layanan:</label>
            <select v-model="monthlyLayananFilter" @change="onMonthlyLayananChange" class="uf-filter-inp uf-select-layanan">
              <option value="">Semua Layanan ({{ monthlyData.nakers?.length || 0 }} Naker)</option>
              <option
                v-for="lb in monthlyLayananCounts"
                :key="'mlay-' + lb.layanan"
                :value="lb.layanan"
              >
                {{ lb.layanan }} ({{ lb.count }})
              </option>
            </select>
          </div>

          <div class="uf-ctrl-group">
            <label class="uf-ctrl-lbl">TL:</label>
            <select v-model="monthlyTlFilter" class="uf-filter-inp">
              <option value="">Semua TL</option>
              <option v-for="tl in monthlyTeamLeaders" :key="'mtl-' + tl" :value="tl">{{ tl }}</option>
            </select>
          </div>

          <div class="uf-ctrl-group uf-ctrl-search">
            <input
              v-model="monthlySearch"
              type="text"
              placeholder="Cari nama naker, SIP, atau TL..."
              class="uf-filter-inp uf-search-inp"
            />
          </div>

          <div class="uf-view-mode-switch" role="group" aria-label="Mode tampilan jadwal bulanan">
            <button
              type="button"
              class="uf-view-btn"
              :class="{ active: monthlyViewMode === 'full' }"
              @click="monthlyViewMode = 'full'"
            >
              Full Bulan ({{ monthlyData.dates?.length || 0 }} Hari)
            </button>
            <button
              type="button"
              class="uf-view-btn"
              :class="{ active: monthlyViewMode === 'weekly' }"
              @click="monthlyViewMode = 'weekly'"
            >
              Per Minggu
            </button>
          </div>
        </div>

        <!-- Sub-toolbar: Minggu (jika mode mingguan) + Legenda & Counter -->
        <div class="uf-preview-toolbar">
          <div v-if="monthlyViewMode === 'weekly'" class="uf-week-pills">
            <button
              v-for="wk in monthlyData.weeks"
              :key="'mw-' + wk.week_index"
              type="button"
              class="uf-week-btn"
              :class="{ active: monthlyWeekIndex === wk.week_index }"
              @click="monthlyWeekIndex = wk.week_index"
            >
              {{ wk.label }} <small>({{ wk.range_label }})</small>
            </button>
          </div>
          <div v-else class="uf-full-mode-note">
            Menampilkan seluruh tanggal 1–{{ monthlyData.dates?.length || 31 }} ({{ monthlyData.month_name }}) &bull; Geser tabel ke kanan untuk melihat seluruh tanggal.
          </div>

          <div class="uf-preview-right-meta">
            <div class="uf-mini-legend">
              <span class="uf-leg-item"><span class="fs-mini-badge fs-badge-shift">Shift</span> Kerja</span>
              <span class="uf-leg-item"><span class="fs-mini-badge fs-badge-po">P/O</span> Shift P/O</span>
              <span class="uf-leg-item"><span class="fs-mini-badge fs-badge-fg">F/G</span> Shift F/G</span>
              <span class="uf-leg-item"><span class="fs-mini-badge fs-badge-ai">A/I</span> Shift A/I</span>
              <span class="uf-leg-item"><span class="fs-mini-badge fs-badge-off">L</span> Libur</span>
              <span class="uf-leg-item"><span class="fs-mini-badge fs-badge-cuti">CUTI</span> Cuti</span>
              <span class="uf-leg-item"><span class="fs-mini-badge fs-badge-ctsk">CTSK</span> Khusus</span>
            </div>
            <span class="uf-showing-count">
              Menampilkan <strong>{{ monthlyFilteredNakers.length }}</strong> / {{ monthlyData.nakers?.length || 0 }} naker
            </span>
            <button
              v-if="monthlyLayananFilter || monthlyTlFilter || monthlySearch"
              type="button"
              class="uf-reset-filter-btn"
              @click="resetMonthlyFilters"
            >
              Reset
            </button>
          </div>
        </div>

        <!-- Matriks Tabel Jadwal Bulanan All Layanan -->
        <div class="uf-preview-scroll is-monthly-full">
          <table class="uf-preview-table">
            <thead>
              <tr>
                <th class="uf-p-no uf-sticky-col uf-col-no">NO</th>
                <th class="uf-p-nama uf-sticky-col uf-col-nama">NAMA &amp; LAYANAN</th>
                <th
                  v-for="d in monthlyDisplayedDates"
                  :key="'md-' + d.day"
                  class="uf-p-day-th"
                  :class="{ 'is-wknd': d.is_weekend, 'is-today-hdr': d.is_today }"
                >
                  <div>{{ d.day }}</div>
                  <small>{{ d.day_name }}</small>
                </th>
                <th class="uf-p-sum-th">SHIFT</th>
                <th class="uf-p-sum-th uf-th-l">L</th>
                <th class="uf-p-sum-th uf-th-cuti">CUTI</th>
              </tr>
            </thead>
            <tbody>
              <tr v-if="monthlyFilteredNakers.length === 0">
                <td :colspan="monthlyDisplayedDates.length + 5" class="uf-p-empty">
                  Tidak ada naker cocok dengan filter yang dipilih.
                </td>
              </tr>
              <tr
                v-else
                v-for="(nk, idx) in monthlyFilteredNakers"
                :key="'mnk-' + (nk.id || nk.nama) + idx"
                class="uf-p-row"
              >
                <td class="uf-p-no uf-sticky-col uf-col-no">{{ idx + 1 }}</td>
                <td class="uf-p-nama uf-sticky-col uf-col-nama">
                  <div class="uf-p-name" :title="nk.nama">{{ nk.nama }}</div>
                  <div class="uf-p-meta">
                    <span class="uf-lay-tag" :title="nk.layanan">{{ nk.layanan }}</span>
                    <span v-if="nk.team_leader" class="uf-tl-txt">&bull; TL: {{ nk.team_leader }}</span>
                  </div>
                  <div v-if="nk.change_status === 'pindah_layanan' && nk.prev_layanan" class="uf-row-chg-tag is-layanan" :title="nk.change_notes || ''">
                    Mutasi dari: {{ nk.prev_layanan }}
                  </div>
                  <div v-else-if="nk.is_resigned" class="uf-row-chg-tag is-resign">
                    RESIGN (Tereliminasi bln depan)
                  </div>
                </td>
                <td
                  v-for="d in monthlyDisplayedDates"
                  :key="'mcell-' + (nk.id || idx) + '-' + d.day"
                  class="uf-p-day-td"
                  :class="{ 'is-wknd': d.is_weekend }"
                  :title="getFinalShiftLabel(nk.days?.[d.day] || nk.days?.[String(d.day)])"
                >
                  <span
                    v-if="nk.days?.[d.day] || nk.days?.[String(d.day)]"
                    class="fs-badge"
                    :class="getFinalShiftBadgeClass(nk.days?.[d.day] || nk.days?.[String(d.day)])"
                  >
                    {{ nk.days?.[d.day] || nk.days?.[String(d.day)] }}
                  </span>
                  <span v-else class="uf-p-dash">-</span>
                </td>
                <td class="uf-p-sum text-emerald">{{ computeWeeklyRowCounts(nk.days, monthlyDisplayedDayNumbers).shift }}</td>
                <td class="uf-p-sum text-off-dark">{{ computeWeeklyRowCounts(nk.days, monthlyDisplayedDayNumbers).off }}</td>
                <td class="uf-p-sum text-purple">{{ computeWeeklyRowCounts(nk.days, monthlyDisplayedDayNumbers).cuti }}</td>
              </tr>
            </tbody>
            <tfoot v-if="monthlyFilteredNakers.length > 0">
              <tr class="uf-p-foot">
                <td class="uf-p-no uf-sticky-col uf-col-no"></td>
                <td class="uf-p-nama uf-sticky-col uf-col-nama"><strong>ON DUTY / OFF (L) / CUTI</strong></td>
                <td
                  v-for="d in monthlyDisplayedDates"
                  :key="'mf-' + d.day"
                  class="uf-p-foot-cell"
                  :class="{ 'is-wknd': d.is_weekend }"
                >
                  <span class="text-emerald">{{ monthlyDailySummary[d.day]?.onDuty || 0 }}</span> /
                  <span class="text-off-dark">{{ monthlyDailySummary[d.day]?.off || 0 }}</span> /
                  <span class="text-purple">{{ monthlyDailySummary[d.day]?.leave || 0 }}</span>
                </td>
                <td colspan="3" class="uf-p-foot-total">{{ monthlyFilteredNakers.length }} Org</td>
              </tr>
            </tfoot>
          </table>
        </div>
      </template>
    </div>

    <!-- Modal Viewer Jadwal Final Terimpor (Per Mingguan) -->
    <div v-if="viewerOpen" class="uf-modal-backdrop" @click.self="viewerOpen = false">
      <div class="uf-modal-card">
        <div class="uf-modal-head">
          <div>
            <h3 class="uf-modal-title">📅 Detail Jadwal Final Terimpor</h3>
            <p v-if="viewerData?.schedule" class="uf-modal-sub">
              {{ viewerData.schedule.title }} &bull; {{ viewerData.month_name }} &bull; {{ viewerData.nakers?.length || 0 }} Naker
              <template v-if="viewerData.schedule.original_filename"> &bull; {{ viewerData.schedule.original_filename }}</template>
            </p>
          </div>
          <div style="display: flex; align-items: center; gap: 8px;">
            <button
              v-if="viewerScheduleItem && viewerScheduleItem.has_file !== false"
              type="button"
              class="uf-btn-dl"
              :disabled="downloadingId === viewerScheduleItem.id"
              @click="downloadFile(viewerScheduleItem)"
            >
              {{ downloadingId === viewerScheduleItem.id ? '...' : '⬇ Unduh File Asli' }}
            </button>
            <button type="button" class="uf-modal-close" @click="viewerOpen = false">&times;</button>
          </div>
        </div>

        <div class="uf-modal-body">
          <div v-if="viewerLoading" class="uf-empty">Memuat jadwal final...</div>
          <div v-else-if="viewerError" class="uf-alert uf-alert-error">{{ viewerError }}</div>
          <template v-else-if="viewerData">
            <div class="uf-preview-toolbar">
              <div class="uf-week-pills">
                <button
                  v-for="wk in viewerData.weeks"
                  :key="'vw-' + wk.week_index"
                  type="button"
                  class="uf-week-btn"
                  :class="{ active: viewerWeekIndex === wk.week_index }"
                  @click="viewerWeekIndex = wk.week_index"
                >
                  {{ wk.label }} <small>({{ wk.range_label }})</small>
                </button>
              </div>
              <div class="uf-filters">
                <select v-model="viewerLayanan" class="uf-filter-inp">
                  <option value="">Semua Layanan ({{ viewerData.nakers?.length || 0 }})</option>
                  <option v-for="lay in viewerData.layanans" :key="'vl-' + lay" :value="lay">{{ lay }}</option>
                </select>
                <input
                  v-model="viewerSearch"
                  type="text"
                  placeholder="Cari nama naker / TL..."
                  class="uf-filter-inp uf-search-inp"
                />
              </div>
            </div>

            <div class="uf-preview-scroll is-modal">
              <table class="uf-preview-table">
                <thead>
                  <tr>
                    <th class="uf-p-no uf-sticky-col uf-col-no">NO</th>
                    <th class="uf-p-nama uf-sticky-col uf-col-nama">NAMA &amp; LAYANAN</th>
                    <th
                      v-for="d in viewerWeekDates"
                      :key="'vd-' + d.day"
                      class="uf-p-day-th"
                      :class="{ 'is-wknd': d.is_weekend }"
                    >
                      <div>{{ d.day }}</div>
                      <small>{{ d.day_name }}</small>
                    </th>
                    <th class="uf-p-sum-th">SHIFT</th>
                    <th class="uf-p-sum-th uf-th-l">L</th>
                    <th class="uf-p-sum-th uf-th-cuti">CUTI</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-if="viewerFilteredNakers.length === 0">
                    <td :colspan="viewerWeekDates.length + 5" class="uf-p-empty">Tidak ada data pada filter ini.</td>
                  </tr>
                  <tr v-else v-for="(nk, idx) in viewerFilteredNakers" :key="'vnk-' + nk.id">
                    <td class="uf-p-no uf-sticky-col uf-col-no">{{ idx + 1 }}</td>
                    <td class="uf-p-nama uf-sticky-col uf-col-nama">
                      <div class="uf-p-name" :title="nk.nama">{{ nk.nama }}</div>
                      <div class="uf-p-meta">
                        <span class="uf-lay-tag" :title="nk.layanan">{{ nk.layanan }}</span>
                        <span v-if="nk.team_leader" class="uf-tl-txt">&bull; TL: {{ nk.team_leader }}</span>
                      </div>
                    </td>
                    <td
                      v-for="d in viewerWeekDates"
                      :key="'vcell-' + nk.id + '-' + d.day"
                      class="uf-p-day-td"
                      :class="{ 'is-wknd': d.is_weekend }"
                      :title="getFinalShiftLabel(nk.days?.[d.day] || nk.days?.[String(d.day)])"
                    >
                      <span
                        v-if="nk.days?.[d.day] || nk.days?.[String(d.day)]"
                        class="fs-badge"
                        :class="getFinalShiftBadgeClass(nk.days?.[d.day] || nk.days?.[String(d.day)])"
                      >
                        {{ nk.days?.[d.day] || nk.days?.[String(d.day)] }}
                      </span>
                      <span v-else class="uf-p-dash">-</span>
                    </td>
                    <td class="uf-p-sum text-emerald">{{ computeWeeklyRowCounts(nk.days, viewerActiveWeek?.days || []).shift }}</td>
                    <td class="uf-p-sum text-off-dark">{{ computeWeeklyRowCounts(nk.days, viewerActiveWeek?.days || []).off }}</td>
                    <td class="uf-p-sum text-purple">{{ computeWeeklyRowCounts(nk.days, viewerActiveWeek?.days || []).cuti }}</td>
                  </tr>
                </tbody>
                <tfoot v-if="viewerFilteredNakers.length > 0">
                  <tr class="uf-p-foot">
                    <td class="uf-p-no uf-sticky-col uf-col-no"></td>
                    <td class="uf-p-nama uf-sticky-col uf-col-nama"><strong>ON DUTY / OFF (L) / CUTI</strong></td>
                    <td
                      v-for="d in viewerWeekDates"
                      :key="'vf-' + d.day"
                      class="uf-p-foot-cell"
                      :class="{ 'is-wknd': d.is_weekend }"
                    >
                      <span class="text-emerald">{{ viewerDailySummary[d.day]?.onDuty || 0 }}</span> /
                      <span class="text-off-dark">{{ viewerDailySummary[d.day]?.off || 0 }}</span> /
                      <span class="text-purple">{{ viewerDailySummary[d.day]?.leave || 0 }}</span>
                    </td>
                    <td colspan="3" class="uf-p-foot-total">{{ viewerFilteredNakers.length }} Org</td>
                  </tr>
                </tfoot>
              </table>
            </div>
          </template>
        </div>
      </div>
    </div>

    <ActionDialogModal
      v-model:open="deleteDialog.open"
      mode="confirm"
      variant="danger"
      title="Hapus Dokumen Jadwal Final"
      message="File, arsip dokumen, serta data jadwal naker terimpor dari dokumen berikut akan dihapus permanen."
      :details="deleteDialog.target ? [
        { label: 'Judul', value: deleteDialog.target.title },
        { label: 'Periode', value: `${monthNamesFullId[(deleteDialog.target.bulan || 1) - 1] || ''} ${deleteDialog.target.tahun || ''}` }
      ] : []"
      confirm-text="Hapus Dokumen"
      cancel-text="Batal"
      :loading="deleteDialog.loading"
      @confirm="confirmDeleteSchedule"
    />
  </div>
</template>

<style scoped>
.uf-wrap {
  display: flex;
  flex-direction: column;
  gap: 16px;
}

.uf-alert {
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: 10px 14px;
  border-radius: 10px;
  font-size: 0.84rem;
  font-weight: 700;
}
.uf-alert-success {
  background: #ecfdf5;
  border: 1px solid #a7f3d0;
  color: #065f46;
}
.uf-alert-error {
  background: #fef2f2;
  border: 1px solid #fecaca;
  color: #b91c1c;
}
.uf-alert-x {
  background: none;
  border: none;
  font-size: 1.1rem;
  font-weight: 800;
  cursor: pointer;
  color: inherit;
}

.uf-card {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 16px;
  padding: 20px;
  box-shadow: 0 2px 10px rgba(15, 23, 42, 0.04);
  display: flex;
  flex-direction: column;
  gap: 16px;
}

.uf-card-head {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  gap: 12px;
}
.uf-head-wrap {
  flex-wrap: wrap;
}
.uf-title {
  margin: 0;
  font-size: 1.02rem;
  font-weight: 800;
  color: #0f172a;
}
.uf-desc {
  margin: 4px 0 0;
  font-size: 0.82rem;
  color: #64748b;
}

.uf-form-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 14px;
}
.uf-span-2 {
  grid-column: span 2;
}
.uf-field {
  display: flex;
  flex-direction: column;
  gap: 6px;
}
.uf-label {
  font-size: 0.72rem;
  font-weight: 800;
  color: #475569;
  letter-spacing: 0.03em;
  margin: 0;
}
.uf-hint-inline {
  font-weight: 600;
  color: #94a3b8;
  text-transform: none;
}

.uf-input {
  width: 100%;
  padding: 9px 12px;
  border: 1px solid #cbd5e1;
  border-radius: 10px;
  font-size: 0.85rem;
  color: #0f172a;
  background: #ffffff;
  margin: 0;
}
.uf-textarea {
  resize: vertical;
}

.uf-dropzone {
  position: relative;
  border: 2px dashed #93c5fd;
  background: #eff6ff;
  border-radius: 12px;
  padding: 14px 16px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
}
.uf-file-input {
  position: absolute;
  inset: 0;
  opacity: 0;
  cursor: pointer;
  width: 100%;
  height: 100%;
}
.uf-file-placeholder {
  font-size: 0.84rem;
  font-weight: 600;
  color: #1d4ed8;
}
.uf-file-chosen {
  position: relative;
  z-index: 2;
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
}
.uf-ext-badge {
  background: #2563eb;
  color: #ffffff;
  font-size: 0.68rem;
  font-weight: 800;
  padding: 2px 7px;
  border-radius: 6px;
}
.uf-file-name {
  font-size: 0.84rem;
  font-weight: 700;
  color: #0f172a;
}
.uf-file-size {
  font-size: 0.78rem;
  color: #64748b;
}
.uf-btn-clear-file {
  padding: 3px 9px;
  border: 1px solid #fecaca;
  background: #fff1f2;
  color: #be123c;
  border-radius: 6px;
  font-size: 0.74rem;
  font-weight: 700;
  cursor: pointer;
}

.uf-detect-loading {
  padding: 12px 14px;
  border-radius: 10px;
  background: #eff6ff;
  border: 1px solid #bfdbfe;
  color: #1d4ed8;
  font-size: 0.82rem;
  font-weight: 700;
}

.uf-preview-box {
  border: 1px solid #cbd5e1;
  background: #ffffff;
  border-radius: 14px;
  padding: 16px;
  display: flex;
  flex-direction: column;
  gap: 12px;
  box-shadow: 0 2px 10px rgba(15, 23, 42, 0.04);
}
.uf-preview-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 10px;
  padding-bottom: 10px;
  border-bottom: 1px solid #e2e8f0;
}
.uf-preview-badges {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
}
.uf-det-pill {
  font-size: 0.74rem;
  font-weight: 700;
  padding: 4px 10px;
  border-radius: 999px;
  background: #f8fafc;
  border: 1px solid #cbd5e1;
  color: #334155;
}
.uf-det-pill.is-ok {
  background: #ecfdf5;
  border-color: #a7f3d0;
  color: #047857;
  font-weight: 800;
}
.uf-preview-metrics {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
}
.uf-kpi-mini {
  display: inline-flex;
  align-items: baseline;
  gap: 4px;
  padding: 4px 10px;
  border-radius: 8px;
  background: #f1f5f9;
  border: 1px solid #e2e8f0;
  font-size: 0.72rem;
  color: #475569;
}
.uf-kpi-mini strong {
  color: #0f172a;
  font-size: 0.82rem;
  font-weight: 800;
}
.uf-code-toggle-btn {
  border: 1px solid #bfdbfe;
  background: #eff6ff;
  color: #1d4ed8;
  font-size: 0.72rem;
  font-weight: 700;
  padding: 5px 10px;
  border-radius: 8px;
  cursor: pointer;
}
.uf-code-toggle-btn.active {
  background: #1d4ed8;
  border-color: #1d4ed8;
  color: #ffffff;
}

.uf-shift-strip {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px;
  padding: 10px 12px;
  border-radius: 10px;
  background: #f8fafc;
  border: 1px dashed #cbd5e1;
  font-size: 0.72rem;
}
.uf-strip-lbl {
  font-weight: 800;
  color: #475569;
}
.uf-shift-chip {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 999px;
  padding: 2px 8px 2px 4px;
  font-size: 0.7rem;
  color: #334155;
}
.fs-mini-badge {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  text-align: center;
  padding: 1px 6px;
  border-radius: 999px;
  font-size: 0.65rem;
  font-weight: 800;
}

.uf-preview-controls {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px;
}
.uf-ctrl-group {
  display: flex;
  align-items: center;
  gap: 6px;
}
.uf-ctrl-layanan {
  flex: 1 1 250px;
  min-width: 220px;
}
.uf-ctrl-search {
  flex: 1 1 220px;
  min-width: 190px;
}
.uf-ctrl-lbl {
  font-size: 0.72rem;
  font-weight: 800;
  color: #475569;
  white-space: nowrap;
}
.uf-select-layanan {
  width: 100%;
  min-width: 0;
}
.uf-preview-controls .uf-search-inp {
  width: 100%;
}
.uf-view-mode-switch {
  display: inline-flex;
  background: #f1f5f9;
  border: 1px solid #cbd5e1;
  border-radius: 9px;
  padding: 2px;
  gap: 2px;
}
.uf-view-btn {
  border: none;
  background: transparent;
  color: #475569;
  font-size: 0.72rem;
  font-weight: 700;
  padding: 5px 10px;
  border-radius: 7px;
  cursor: pointer;
  white-space: nowrap;
}
.uf-view-btn.active {
  background: #0f766e;
  color: #ffffff;
  box-shadow: 0 1px 2px rgba(15, 23, 42, 0.12);
}

.uf-preview-toolbar {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px 12px;
}
.uf-week-pills {
  display: flex;
  flex-wrap: wrap;
  gap: 5px;
}
.uf-week-btn {
  border: 1px solid #cbd5e1;
  background: #ffffff;
  color: #334155;
  padding: 5px 10px;
  border-radius: 8px;
  font-size: 0.73rem;
  font-weight: 700;
  cursor: pointer;
}
.uf-week-btn small {
  font-weight: 600;
  opacity: 0.85;
}
.uf-week-btn.active {
  background: #0f766e;
  border-color: #0f766e;
  color: #ffffff;
}
.uf-full-mode-note {
  font-size: 0.74rem;
  font-weight: 600;
  color: #0f766e;
}
.uf-preview-right-meta {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px;
  margin-left: auto;
}
.uf-mini-legend {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  font-size: 0.7rem;
  color: #475569;
}
.uf-leg-item {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  font-weight: 600;
}
.uf-showing-count {
  font-size: 0.73rem;
  color: #475569;
}
.uf-showing-count strong {
  color: #0f172a;
}
.uf-reset-filter-btn {
  border: 1px solid #fecaca;
  background: #fff1f2;
  color: #be123c;
  font-size: 0.7rem;
  font-weight: 700;
  padding: 3px 8px;
  border-radius: 6px;
  cursor: pointer;
}

.uf-preview-scroll {
  overflow: auto;
  max-height: 360px;
  border: 1px solid #cbd5e1;
  border-radius: 10px;
  background: #ffffff;
  position: relative;
}
.uf-preview-scroll.is-full-month {
  max-height: 410px;
}
.uf-preview-scroll.is-modal {
  max-height: 60vh;
}
.uf-preview-table {
  width: 100%;
  border-collapse: separate;
  border-spacing: 0;
  font-size: 0.74rem;
}
.uf-preview-table th,
.uf-preview-table td {
  border-right: 1px solid #e2e8f0;
  border-bottom: 1px solid #e2e8f0;
  padding: 6px 8px;
  text-align: center;
  white-space: nowrap;
  vertical-align: middle;
}
.uf-preview-table thead th {
  position: sticky;
  top: 0;
  z-index: 4;
  background: #0f766e;
  color: #ffffff;
  font-weight: 800;
  border-bottom: 2px solid #0d5e58;
}
.uf-preview-table thead th.is-wknd {
  background: #be123c;
}
.uf-preview-table thead th.uf-th-l {
  background: #000000;
}
.uf-preview-table thead th.uf-th-cuti {
  background: #7030a0;
}
.uf-preview-table tbody tr:nth-child(even) td {
  background: #f8fafc;
}
.uf-preview-table tbody tr:hover td {
  background: #eff6ff;
}
.uf-preview-table tbody tr td.is-wknd {
  background: #fff5f5;
}
.uf-preview-table tbody tr:hover td.is-wknd {
  background: #ffe4e6;
}
.uf-sticky-col {
  position: sticky;
  z-index: 2;
  background: #ffffff;
}
.uf-preview-table tbody tr:nth-child(even) .uf-sticky-col {
  background: #f8fafc;
}
.uf-preview-table tbody tr:hover .uf-sticky-col {
  background: #eff6ff;
}
.uf-preview-table thead .uf-sticky-col {
  z-index: 6 !important;
  background: #0f766e;
}
.uf-col-no {
  left: 0;
  width: 42px;
  min-width: 42px;
  max-width: 42px;
}
.uf-col-nama {
  left: 42px;
  min-width: 245px;
  max-width: 280px;
  box-shadow: 2px 0 4px -2px rgba(15, 23, 42, 0.12);
}
.uf-p-day-th,
.uf-p-day-td {
  min-width: 44px;
}
.uf-p-sum-th {
  min-width: 50px;
}
.uf-p-no {
  width: 42px;
  font-weight: 700;
  color: #64748b;
}
.uf-p-nama {
  text-align: left !important;
}
.uf-p-name {
  font-weight: 800;
  color: #0f172a;
  overflow: hidden;
  text-overflow: ellipsis;
}
.uf-p-meta {
  display: flex;
  align-items: center;
  gap: 5px;
  margin-top: 2px;
  font-size: 0.67rem;
  color: #64748b;
  overflow: hidden;
  text-overflow: ellipsis;
}
.uf-lay-tag {
  display: inline-block;
  padding: 1px 6px;
  border-radius: 5px;
  background: #e2e8f0;
  color: #334155;
  font-weight: 700;
  font-size: 0.64rem;
  max-width: 165px;
  overflow: hidden;
  text-overflow: ellipsis;
}
.uf-tl-txt {
  overflow: hidden;
  text-overflow: ellipsis;
}
.uf-p-empty {
  padding: 24px;
  color: #64748b;
  font-weight: 600;
}
.uf-p-dash {
  color: #cbd5e1;
}
.uf-p-sum {
  font-weight: 800;
  background: #f8fafc;
}
.uf-p-foot td {
  position: sticky;
  bottom: 0;
  z-index: 3;
  background: #f1f5f9 !important;
  font-size: 0.7rem;
  font-weight: 800;
  border-top: 2px solid #cbd5e1;
}
.uf-preview-table tfoot .uf-sticky-col {
  z-index: 5 !important;
  background: #f1f5f9 !important;
}
.uf-p-foot-total {
  color: #0f172a;
  font-weight: 800;
}
.text-emerald { color: #047857; }
.text-sky { color: #0284c7; }
.text-off-dark { color: #0f172a; }
.text-purple { color: #7030a0; }

.fs-badge {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  text-align: center;
  min-width: 26px;
  padding: 2px 6px;
  border-radius: 5px;
  font-size: 0.67rem;
  font-weight: 800;
  line-height: 1.2;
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

.uf-chk-box {
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
  padding: 10px 14px;
}
.uf-chk-label {
  display: flex;
  align-items: flex-start;
  gap: 10px;
  margin: 0;
  text-transform: none;
  cursor: pointer;
}
.uf-chk-label input {
  width: auto;
  margin: 3px 0 0;
}
.uf-chk-label span {
  display: flex;
  flex-direction: column;
  gap: 2px;
  font-size: 0.82rem;
  color: #0f172a;
}
.uf-chk-label small {
  font-size: 0.75rem;
  color: #64748b;
  font-weight: 500;
}

.uf-actions {
  display: flex;
  justify-content: flex-end;
}
.uf-btn-primary {
  padding: 10px 18px;
  border: none;
  border-radius: 10px;
  background: #2563eb;
  color: #ffffff;
  font-size: 0.86rem;
  font-weight: 800;
  cursor: pointer;
}
.uf-btn-primary:hover:not(:disabled) {
  background: #1d4ed8;
}
.uf-btn-primary:disabled {
  opacity: 0.6;
  cursor: not-allowed;
}

.uf-filters {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
}
.uf-filter-inp {
  height: 34px;
  padding: 0 10px;
  border: 1px solid #cbd5e1;
  border-radius: 8px;
  font-size: 0.8rem;
  background: #ffffff;
  margin: 0;
}
.uf-search-inp {
  min-width: 170px;
}
.uf-btn-sec {
  height: 34px;
  padding: 0 12px;
  border: 1px solid #cbd5e1;
  border-radius: 8px;
  background: #ffffff;
  font-size: 0.78rem;
  font-weight: 700;
  color: #334155;
  cursor: pointer;
}

.uf-table-scroll {
  overflow-x: auto;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
}
.uf-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 0.8rem;
}
.uf-table th,
.uf-table td {
  padding: 10px 12px;
  border-bottom: 1px solid #f1f5f9;
  text-align: left;
  vertical-align: middle;
}
.uf-table thead th {
  background: #f8fafc;
  color: #475569;
  font-size: 0.7rem;
  font-weight: 800;
  border-bottom: 1px solid #e2e8f0;
}
.text-right { text-align: right !important; }

.uf-period-badge {
  display: inline-block;
  padding: 3px 9px;
  border-radius: 999px;
  background: #eff6ff;
  color: #1d4ed8;
  font-weight: 800;
  font-size: 0.74rem;
  white-space: nowrap;
}
.uf-doc-title {
  font-weight: 800;
  color: #0f172a;
}
.uf-doc-meta {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px;
  margin-top: 3px;
  font-size: 0.72rem;
  color: #64748b;
}
.uf-ext-sm {
  background: #e2e8f0;
  color: #334155;
  padding: 1px 5px;
  border-radius: 4px;
  font-weight: 800;
  font-size: 0.65rem;
}
.uf-lay-pill {
  display: inline-block;
  padding: 2px 8px;
  border-radius: 6px;
  background: #f1f5f9;
  color: #334155;
  font-size: 0.73rem;
  font-weight: 700;
}
.uf-import-meta {
  margin-top: 3px;
  font-size: 0.7rem;
  font-weight: 700;
  color: #0284c7;
}
.uf-sync-meta {
  margin-top: 2px;
  font-size: 0.7rem;
  font-weight: 700;
  color: #059669;
}
.uf-uploader {
  font-weight: 700;
  color: #0f172a;
}
.uf-date {
  font-size: 0.72rem;
  color: #64748b;
}
.uf-notes-cell {
  max-width: 220px;
  color: #475569;
  white-space: pre-wrap;
}
.uf-row-actions {
  display: inline-flex;
  gap: 6px;
  flex-wrap: wrap;
  justify-content: flex-end;
}
.uf-btn-view {
  padding: 5px 10px;
  border: 1px solid #99f6e4;
  background: #f0fdfa;
  color: #0f766e;
  border-radius: 7px;
  font-size: 0.75rem;
  font-weight: 700;
  cursor: pointer;
}
.uf-btn-dl {
  padding: 5px 10px;
  border: 1px solid #bfdbfe;
  background: #eff6ff;
  color: #1d4ed8;
  border-radius: 7px;
  font-size: 0.75rem;
  font-weight: 700;
  cursor: pointer;
}
.uf-btn-del {
  padding: 5px 10px;
  border: 1px solid #fecaca;
  background: #fff1f2;
  color: #be123c;
  border-radius: 7px;
  font-size: 0.75rem;
  font-weight: 700;
  cursor: pointer;
}
.uf-empty {
  text-align: center;
  padding: 36px 16px;
  color: #94a3b8;
  font-size: 0.85rem;
}

/* Modal Viewer */
.uf-modal-backdrop {
  position: fixed;
  inset: 0;
  background: rgba(15, 23, 42, 0.55);
  z-index: 90;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 16px;
}
.uf-modal-card {
  width: min(1060px, 100%);
  max-height: 90vh;
  background: #ffffff;
  border-radius: 16px;
  box-shadow: 0 20px 50px rgba(15, 23, 42, 0.25);
  display: flex;
  flex-direction: column;
  overflow: hidden;
}
.uf-modal-head {
  padding: 16px 20px;
  border-bottom: 1px solid #e2e8f0;
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  gap: 12px;
}
.uf-modal-title {
  margin: 0;
  font-size: 1rem;
  font-weight: 800;
  color: #0f172a;
}
.uf-modal-sub {
  margin: 3px 0 0;
  font-size: 0.78rem;
  color: #64748b;
}
.uf-modal-close {
  background: none;
  border: none;
  font-size: 1.5rem;
  line-height: 1;
  color: #64748b;
  cursor: pointer;
}
.uf-modal-body {
  padding: 16px 20px;
  display: flex;
  flex-direction: column;
  gap: 12px;
  overflow: auto;
}

.uf-subnav-bar {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 10px;
}
.uf-subnav-tabs {
  display: inline-flex;
  flex-wrap: wrap;
  gap: 6px;
  padding: 5px;
  border-radius: 13px;
  background: #f1f5f9;
  border: 1px solid #cbd5e1;
}
.uf-subtab-btn {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  border: none;
  background: transparent;
  color: #475569;
  font-size: 0.84rem;
  font-weight: 800;
  padding: 8px 15px;
  border-radius: 9px;
  cursor: pointer;
  transition: all 0.15s ease;
}
.uf-subtab-btn:hover {
  color: #0f172a;
  background: rgba(255, 255, 255, 0.7);
}
.uf-subtab-btn.active {
  background: #0f766e;
  color: #ffffff;
  box-shadow: 0 2px 6px rgba(15, 118, 110, 0.25);
}
.uf-subtab-pill {
  padding: 2px 8px;
  border-radius: 999px;
  font-size: 0.7rem;
  font-weight: 800;
  background: rgba(15, 23, 42, 0.08);
  color: inherit;
}
.uf-subtab-btn.active .uf-subtab-pill {
  background: rgba(255, 255, 255, 0.22);
  color: #ffffff;
}
.uf-alert-left {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px;
}
.uf-goto-monthly-btn {
  border: 1px solid #047857;
  background: #ffffff;
  color: #047857;
  font-size: 0.76rem;
  font-weight: 800;
  padding: 4px 10px;
  border-radius: 7px;
  cursor: pointer;
}
.uf-goto-monthly-btn:hover {
  background: #ecfdf5;
}
.uf-year-inp {
  width: 82px;
}
.uf-btn-upload-jump {
  background: #eff6ff;
  border-color: #bfdbfe;
  color: #1d4ed8;
}
.uf-monthly-meta-strip {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 10px;
  padding: 10px 12px;
  border-radius: 10px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
}
.uf-preview-scroll.is-monthly-full {
  max-height: 62vh;
}
.uf-preview-table thead th.is-today-hdr {
  box-shadow: inset 0 -3px 0 #fde047;
}
.uf-empty-monthly {
  border: 1px dashed #cbd5e1;
  border-radius: 12px;
  background: #f8fafc;
  padding: 36px 20px;
  text-align: center;
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 8px;
}
.uf-empty-icon {
  font-size: 2rem;
}
.uf-empty-title {
  font-size: 0.95rem;
  font-weight: 800;
  color: #0f172a;
}
.uf-empty-sub {
  margin: 0 0 8px;
  max-width: 480px;
  font-size: 0.8rem;
  color: #64748b;
}

.uf-change-detect-box {
  margin: 10px 0 6px;
  padding: 10px 12px;
  border-radius: 10px;
  background: #f8fafc;
  border: 1px solid #cbd5e1;
  display: flex;
  flex-direction: column;
  gap: 6px;
  font-size: 0.78rem;
  color: #1e293b;
}
.uf-change-detect-head {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px;
}
.uf-chg-chip {
  padding: 2px 8px;
  border-radius: 99px;
  font-size: 0.72rem;
  font-weight: 700;
}
.uf-chg-chip.is-layanan { background: #e0f2fe; color: #0369a1; }
.uf-chg-chip.is-baru { background: #dcfce7; color: #166534; }
.uf-chg-chip.is-resign { background: #fef2f2; color: #b91c1c; }
.uf-chg-chip.is-elim { background: #f1f5f9; color: #334155; border: 1px solid #cbd5e1; }
.uf-chg-chip.is-warn { background: #fef3c7; color: #92400e; }
.uf-chg-detail-line {
  font-size: 0.74rem;
  color: #475569;
  line-height: 1.4;
}
.uf-chg-detail-line.is-elim {
  color: #b91c1c;
}
.uf-row-chg-tag {
  display: inline-block;
  margin-top: 3px;
  padding: 1px 6px;
  border-radius: 5px;
  font-size: 0.67rem;
  font-weight: 700;
}
.uf-row-chg-tag.is-layanan { background: #e0f2fe; color: #0369a1; }
.uf-row-chg-tag.is-resign { background: #fef2f2; color: #b91c1c; }
.uf-row-chg-tag.is-baru { background: #dcfce7; color: #166534; }
.uf-det-pill.is-elim-pill { background: #fef2f2; color: #b91c1c; border-color: #fecaca; }
.uf-det-pill.is-chg-pill { background: #e0f2fe; color: #0369a1; border-color: #bae6fd; }

@media (max-width: 768px) {
  .uf-form-grid {
    grid-template-columns: 1fr;
  }
  .uf-span-2 {
    grid-column: span 1;
  }
}
</style>
