<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import api from '../services/api';
import ActionDialogModal from './ActionDialogModal.vue';
import LabulWorkbookPreview from './LabulWorkbookPreview.vue';

const props = defineProps({
  layanans: {
    type: Array,
    default: () => [],
  },
  refreshKey: {
    type: Number,
    default: 0,
  },
});

const emit = defineEmits(['updated']);

const monthNamesFullId = [
  'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
  'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember',
];
const monthOptions = monthNamesFullId.map((label, idx) => ({ value: idx + 1, label }));

function getDefaultPreviousMonth() {
  const now = new Date();
  const prev = new Date(now.getFullYear(), now.getMonth() - 1, 1);
  return {
    bulan: prev.getMonth() + 1,
    tahun: prev.getFullYear(),
  };
}

const prevPeriod = getDefaultPreviousMonth();

const activeSubTab = ref('upload'); // 'upload' | 'preview' | 'manual' | 'history'
const loading = ref(false);
const latestLabul = ref(null);
const labuls = ref([]);
const historySourceFilter = ref('all'); // 'all' | 'FILE' | 'MANUAL'
const historySearch = ref('');
const manualNakers = ref([]);
const errorMsg = ref('');
const successMsg = ref('');

// Upload File Labul State
const fileForm = ref({
  bulan: prevPeriod.bulan,
  tahun: prevPeriod.tahun,
  layanan: '',
  title: '',
  notes: '',
});
const selectedFile = ref(null);
const fileInputRef = ref(null);
const previewLoading = ref(false);
const previewError = ref('');
const previewData = ref(null);
const uploading = ref(false);
const downloadingTpl = ref(false);

// Dedicated Preview Labul Sub-Tab State
const selectedPreviewLabulId = ref(null);
const activePreviewLoading = ref(false);
const activePreviewError = ref('');
const activePreviewData = ref(null);
const downloadingArchiveId = ref(null);

// Manual Edit & Archive Filter State
const manualBulan = ref(prevPeriod.bulan);
const manualTahun = ref(prevPeriod.tahun);
const manualTitle = ref('');
const manualSearch = ref('');
const manualLayanan = ref('');
const manualOnlyBelow100 = ref(false);
const savingManual = ref(false);

// Detail Viewer Modal State
const detailOpen = ref(false);
const detailLoading = ref(false);
const detailData = ref(null);

// Confirm Delete Dialog
const deleteDialog = ref({
  open: false,
  target: null,
  loading: false,
});

const filteredManualNakers = computed(() => {
  let list = manualNakers.value || [];
  if (manualLayanan.value) {
    const layTarget = manualLayanan.value.trim().toLowerCase();
    list = list.filter(n => (n.layanan || '').trim().toLowerCase() === layTarget);
  }
  if (manualOnlyBelow100.value) {
    list = list.filter(n => Number(n.kehadiran_pct) < 100 || Number(n.ketepatan_hadir_pct) < 100);
  }
  const q = manualSearch.value.trim().toLowerCase();
  if (q) {
    list = list.filter(n =>
      (n.nama || '').toLowerCase().includes(q)
      || (n.layanan || '').toLowerCase().includes(q)
    );
  }
  return list;
});

const manualBelowHundredCount = computed(() => {
  return manualNakers.value.filter(n => Number(n.kehadiran_pct) < 100 || Number(n.ketepatan_hadir_pct) < 100).length;
});

function isRowEligibleCuti(row) {
  return Number(row.kehadiran_pct ?? 100) >= 100 && Number(row.ketepatan_hadir_pct ?? 100) >= 100;
}

const filteredHistoryLabuls = computed(() => {
  let list = labuls.value || [];
  if (historySourceFilter.value !== 'all') {
    list = list.filter(lb => lb.source_type === historySourceFilter.value);
  }
  const q = historySearch.value.trim().toLowerCase();
  if (q) {
    list = list.filter(lb =>
      (lb.title || '').toLowerCase().includes(q)
      || (lb.original_filename || '').toLowerCase().includes(q)
      || (lb.month_name || '').toLowerCase().includes(q)
      || (lb.uploader_name || '').toLowerCase().includes(q)
      || (lb.site || '').toLowerCase().includes(q)
    );
  }
  return list;
});

function getExtBadge(filename) {
  const ext = String(filename || '').split('.').pop()?.toUpperCase();
  return ext && ext.length <= 6 ? ext : 'FILE';
}

function formatFileSize(bytes) {
  const b = Number(bytes || 0);
  if (!b) return '-';
  if (b < 1024) return `${b} B`;
  if (b < 1024 * 1024) return `${(b / 1024).toFixed(1)} KB`;
  return `${(b / (1024 * 1024)).toFixed(2)} MB`;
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

async function fetchLabulIndex() {
  loading.value = true;
  errorMsg.value = '';
  try {
    const { data } = await api.get('/cuti/labul', {
      params: { tahun: manualTahun.value },
    });
    if (data) {
      latestLabul.value = data.latest_labul || null;
      labuls.value = data.labuls || [];
      manualNakers.value = (data.nakers || []).map(n => ({
        ...n,
        kehadiran_pct: Number(n.kehadiran_pct ?? 100),
        ketepatan_hadir_pct: Number(n.ketepatan_hadir_pct ?? 100),
        total_late_minutes: Number(n.total_late_minutes ?? 0),
        catatan: n.catatan || '',
        dirty: false,
      }));

      if (labuls.value.length > 0) {
        const currentExists = labuls.value.some(l => l.id === selectedPreviewLabulId.value);
        if (!currentExists) {
          selectedPreviewLabulId.value = latestLabul.value?.id || labuls.value[0].id;
        }
        if (activeSubTab.value === 'preview') {
          await loadPreviewLabulById(selectedPreviewLabulId.value);
        }
      } else {
        selectedPreviewLabulId.value = null;
        activePreviewData.value = null;
      }
    }
  } catch (err) {
    errorMsg.value = err.response?.data?.message || 'Gagal memuat data Upload Labul.';
  } finally {
    loading.value = false;
  }
}

async function loadPreviewLabulById(labulId) {
  if (!labulId) {
    activePreviewData.value = null;
    return;
  }
  activePreviewLoading.value = true;
  activePreviewError.value = '';
  try {
    const { data } = await api.get(`/cuti/labul/${labulId}`);
    activePreviewData.value = data;
  } catch (err) {
    activePreviewError.value = err.response?.data?.message || 'Gagal memuat Preview Labul.';
  } finally {
    activePreviewLoading.value = false;
  }
}

async function openPreviewTabForLabul(labulId = null) {
  activeSubTab.value = 'preview';
  if (labulId) {
    selectedPreviewLabulId.value = labulId;
  } else if (!selectedPreviewLabulId.value && labuls.value.length > 0) {
    selectedPreviewLabulId.value = latestLabul.value?.id || labuls.value[0].id;
  }
  if (selectedPreviewLabulId.value) {
    await loadPreviewLabulById(selectedPreviewLabulId.value);
  }
}

async function downloadOriginalLabulFile(labulObj) {
  const id = labulObj?.id;
  if (!id) return;
  downloadingArchiveId.value = id;
  errorMsg.value = '';
  try {
    const res = await api.get(`/cuti/labul/${id}/file`, { responseType: 'blob' });
    const contentType = res.headers['content-type'] || labulObj.mime_type || 'application/octet-stream';
    const url = window.URL.createObjectURL(new Blob([res.data], { type: contentType }));
    const link = document.createElement('a');
    link.href = url;
    link.setAttribute('download', labulObj.original_filename || `LABUL_${labulObj.tahun}_${labulObj.bulan}.xlsx`);
    document.body.appendChild(link);
    link.click();
    link.remove();
    setTimeout(() => window.URL.revokeObjectURL(url), 10000);
  } catch (err) {
    errorMsg.value = err.response?.data?.message || 'Gagal mengunduh file asli Labul.';
  } finally {
    downloadingArchiveId.value = null;
  }
}

async function downloadTemplateCsv() {
  downloadingTpl.value = true;
  errorMsg.value = '';
  try {
    const res = await api.get('/cuti/labul/template', {
      params: { tahun: fileForm.value.tahun },
      responseType: 'blob',
    });
    const url = window.URL.createObjectURL(new Blob([res.data]));
    const link = document.createElement('a');
    link.href = url;
    link.setAttribute('download', `TEMPLATE_LABUL_${fileForm.value.tahun}.csv`);
    document.body.appendChild(link);
    link.click();
    link.remove();
    window.URL.revokeObjectURL(url);
  } catch (err) {
    errorMsg.value = 'Gagal mengunduh template Labul CSV.';
  } finally {
    downloadingTpl.value = false;
  }
}

async function handleFileSelect(evt) {
  const file = evt?.target?.files?.[0] || null;
  selectedFile.value = file;
  previewData.value = null;
  previewError.value = '';
  errorMsg.value = '';
  successMsg.value = '';
  if (!file) return;

  previewLoading.value = true;
  try {
    const fd = new FormData();
    fd.append('file', file);
    if (fileForm.value.layanan) fd.append('layanan', fileForm.value.layanan);
    const { data } = await api.post('/cuti/labul/preview', fd, {
      headers: { 'Content-Type': 'multipart/form-data' },
    });
    const prev = data?.preview || null;
    previewData.value = prev;
    if (prev?.detected_bulan) {
      fileForm.value.bulan = Number(prev.detected_bulan);
    }
    if (prev?.detected_tahun) {
      fileForm.value.tahun = Number(prev.detected_tahun);
    }
    if (prev?.detected_bulan && prev?.detected_tahun && !fileForm.value.title) {
      const mLabel = monthNamesFullId[Number(prev.detected_bulan) - 1] || prev.detected_bulan;
      const siteTag = prev.detected_site ? ` Site ${prev.detected_site}` : '';
      fileForm.value.title = `Labul Iconnet ${mLabel} ${prev.detected_tahun}${siteTag}`;
    }
  } catch (err) {
    previewError.value = err.response?.data?.message || 'Gagal membaca format file Labul.';
  } finally {
    previewLoading.value = false;
  }
}

function clearSelectedFile() {
  selectedFile.value = null;
  previewData.value = null;
  previewError.value = '';
  if (fileInputRef.value) {
    fileInputRef.value.value = '';
  }
}

async function submitLabulFile() {
  if (!selectedFile.value) {
    errorMsg.value = 'Pilih file Excel/CSV Labul terlebih dahulu.';
    return;
  }
  uploading.value = true;
  errorMsg.value = '';
  successMsg.value = '';
  try {
    const fd = new FormData();
    fd.append('file', selectedFile.value);
    fd.append('tahun', String(fileForm.value.tahun));
    fd.append('bulan', String(fileForm.value.bulan));
    if (fileForm.value.layanan) fd.append('layanan', fileForm.value.layanan);
    if (fileForm.value.title) fd.append('title', fileForm.value.title);
    if (fileForm.value.notes) fd.append('notes', fileForm.value.notes);

    const { data } = await api.post('/cuti/labul', fd, {
      headers: { 'Content-Type': 'multipart/form-data' },
    });
    successMsg.value = data?.message || 'File Labul berhasil disimpan & disinkronkan.';
    const savedId = data?.data?.id || null;
    clearSelectedFile();
    fileForm.value.title = '';
    fileForm.value.notes = '';
    await fetchLabulIndex();
    if (savedId) {
      await openPreviewTabForLabul(savedId);
    }
    emit('updated');
  } catch (err) {
    errorMsg.value = err.response?.data?.message || 'Gagal mengunggah file Labul.';
  } finally {
    uploading.value = false;
  }
}

function clampMetricPct(row, field) {
  row.dirty = true;
  let val = Number(row[field]);
  if (Number.isNaN(val)) val = 100;
  row[field] = Math.max(0, Math.min(100, Math.round(val * 100) / 100));
}

async function saveManualLabul() {
  const dirtyRows = manualNakers.value.filter(n => n.dirty);
  const rowsToSave = dirtyRows.length > 0 ? dirtyRows : filteredManualNakers.value;
  if (rowsToSave.length === 0) {
    errorMsg.value = 'Tidak ada baris data naker untuk disimpan.';
    return;
  }

  savingManual.value = true;
  errorMsg.value = '';
  successMsg.value = '';
  try {
    const payload = {
      tahun: Number(manualTahun.value),
      bulan: Number(manualBulan.value),
      title: manualTitle.value.trim() || undefined,
      entries: rowsToSave.map(r => ({
        nama: r.nama,
        user_id: r.user_id || null,
        layanan: r.layanan || null,
        kehadiran_pct: Number(r.kehadiran_pct ?? 100),
        ketepatan_hadir_pct: Number(r.ketepatan_hadir_pct ?? 100),
        total_late_minutes: Math.max(0, Number(r.total_late_minutes ?? 0)),
        catatan: r.catatan || null,
      })),
    };
    const { data } = await api.post('/cuti/labul/manual', payload);
    successMsg.value = data?.message || 'Data kehadiran & ketepatan hadir berhasil disimpan.';
    await fetchLabulIndex();
    emit('updated');
  } catch (err) {
    errorMsg.value = err.response?.data?.message || 'Gagal menyimpan data kehadiran manual.';
  } finally {
    savingManual.value = false;
  }
}

async function openDetailModal(labulItem) {
  detailOpen.value = true;
  detailLoading.value = true;
  detailData.value = null;
  try {
    const { data } = await api.get(`/cuti/labul/${labulItem.id}`);
    detailData.value = data;
  } catch (err) {
    errorMsg.value = err.response?.data?.message || 'Gagal memuat detail Labul.';
    detailOpen.value = false;
  } finally {
    detailLoading.value = false;
  }
}

function promptDeleteLabul(labulItem) {
  deleteDialog.value = {
    open: true,
    target: labulItem,
    loading: false,
  };
}

async function confirmDeleteLabul() {
  const item = deleteDialog.value.target;
  if (!item) return;
  deleteDialog.value.loading = true;
  errorMsg.value = '';
  successMsg.value = '';
  try {
    const { data } = await api.delete(`/cuti/labul/${item.id}`);
    deleteDialog.value.open = false;
    successMsg.value = data?.message || 'Arsip Labul berhasil dihapus.';
    await fetchLabulIndex();
    emit('updated');
  } catch (err) {
    errorMsg.value = err.response?.data?.message || 'Gagal menghapus arsip Labul.';
  } finally {
    deleteDialog.value.loading = false;
  }
}

watch(() => props.refreshKey, () => {
  fetchLabulIndex();
});

onMounted(() => {
  fetchLabulIndex();
});
</script>

<template>
  <div class="ulp-wrap">
    <!-- Top Info & Status -->
    <div class="ulp-banner card">
      <div class="ulp-banner-left">
        <div class="ulp-eyebrow">
          <span class="ulp-badge">📈 LABUL &amp; PARAMETER CUTI</span>
          <span v-if="latestLabul" class="ulp-latest-chip">
            Labul Aktif: <strong>{{ latestLabul.label }}</strong> ({{ latestLabul.imported_nakers_count }} Naker &bull; {{ latestLabul.below_hundred_count }} &lt; 100%)
          </span>
        </div>
        <h3 class="ulp-title">Laporan Bulanan Kehadiran &amp; Ketepatan Hadir (Labul DC)</h3>
      </div>

      <div class="ulp-subtab-bar">
        <button
          type="button"
          class="ulp-subtab-btn"
          :class="{ active: activeSubTab === 'upload' }"
          @click="activeSubTab = 'upload'"
        >
          📤 Upload File Labul
        </button>
        <button
          type="button"
          class="ulp-subtab-btn"
          :class="{ active: activeSubTab === 'preview' }"
          @click="openPreviewTabForLabul()"
        >
          📊 Preview Labul
        </button>
        <button
          type="button"
          class="ulp-subtab-btn"
          :class="{ active: activeSubTab === 'manual' }"
          @click="activeSubTab = 'manual'"
        >
          ✏️ Input Manual
        </button>
        <button
          type="button"
          class="ulp-subtab-btn"
          :class="{ active: activeSubTab === 'history' }"
          @click="activeSubTab = 'history'; fetchLabulIndex();"
        >
          🕘 Riwayat &amp; Log Upload
          <span v-if="labuls.length > 0" class="ulp-subtab-count">{{ labuls.length }}</span>
        </button>
      </div>
    </div>

    <div v-if="successMsg" class="ulp-alert is-ok">
      <span>✓ {{ successMsg }}</span>
      <button type="button" class="ulp-alert-close" @click="successMsg = ''">&times;</button>
    </div>
    <div v-if="errorMsg" class="ulp-alert is-err">
      <span>⚠️ {{ errorMsg }}</span>
      <button type="button" class="ulp-alert-close" @click="errorMsg = ''">&times;</button>
    </div>

    <!-- SUB-TAB 1: UPLOAD FILE LABUL + PRE-UPLOAD MULTI-SHEET PREVIEW -->
    <div v-if="activeSubTab === 'upload'" class="ulp-card card">
      <div class="ulp-card-head">
        <div>
          <h4>Import File Labul (.xlsx / .csv)</h4>
        </div>
        <button
          type="button"
          class="ulp-btn-outline"
          :disabled="downloadingTpl"
          @click="downloadTemplateCsv"
        >
          {{ downloadingTpl ? 'Mengunduh...' : '⬇ Unduh Template .csv' }}
        </button>
      </div>

      <div class="ulp-form-grid">
        <div class="ulp-field">
          <label>Bulan Labul <span class="text-red">*</span></label>
          <select v-model.number="fileForm.bulan" class="ulp-input">
            <option v-for="m in monthOptions" :key="'lbm-' + m.value" :value="m.value">{{ m.label }}</option>
          </select>
        </div>

        <div class="ulp-field">
          <label>Tahun <span class="text-red">*</span></label>
          <input v-model.number="fileForm.tahun" type="number" min="2020" max="2050" class="ulp-input" />
        </div>

        <div class="ulp-field">
          <label>Filter Layanan (Opsional)</label>
          <select v-model="fileForm.layanan" class="ulp-input">
            <option value="">Semua Layanan (Gabungan)</option>
            <option v-for="lay in layanans" :key="'lbl-' + lay" :value="lay">{{ lay }}</option>
          </select>
        </div>

        <div class="ulp-field">
          <label>Judul Arsip (Opsional)</label>
          <input
            v-model="fileForm.title"
            type="text"
            placeholder="Contoh: Labul Iconnet November 2026"
            class="ulp-input"
          />
        </div>
      </div>

      <div class="ulp-dropzone">
        <input
          ref="fileInputRef"
          type="file"
          accept=".xlsx,.xls,.csv,.txt"
          class="ulp-file-input"
          @change="handleFileSelect"
        />
        <div v-if="!selectedFile" class="ulp-drop-placeholder">
          <strong>Pilih File Labul Excel / CSV</strong>
          <span>Format .xlsx / .xls / .csv</span>
        </div>
        <div v-else class="ulp-file-selected">
          <div>
            <strong>{{ selectedFile.name }}</strong>
            <small>({{ (selectedFile.size / 1024).toFixed(1) }} KB)</small>
          </div>
          <button type="button" class="ulp-btn-clear" @click.stop="clearSelectedFile">Hapus File</button>
        </div>
      </div>

      <div v-if="previewLoading" class="ulp-loading">Membaca raw sheet, mengevaluasi formula, dan melakukan research Labul...</div>
      <div v-else-if="previewError" class="ulp-alert is-err">⚠️ {{ previewError }}</div>

      <div v-else-if="previewData" class="ulp-preview-box">
        <LabulWorkbookPreview
          :sheets="previewData.sheets || []"
          :entries="previewData.entries || []"
          :research-summary="previewData.research_summary || null"
          :source-sheet="previewData.source_sheet || ''"
          :title="fileForm.title || selectedFile?.name || 'Preview File Labul'"
          :period-label="`${monthNamesFullId[fileForm.bulan - 1] || fileForm.bulan} ${fileForm.tahun}`"
          :has-file="false"
        />

        <div class="ulp-actions-end">
          <button
            type="button"
            class="ulp-btn-primary"
            :disabled="uploading"
            @click="submitLabulFile"
          >
            {{ uploading ? 'Menyimpan & Menyinkronkan...' : '💾 Simpan & Terapkan Parameter Cuti 100%' }}
          </button>
        </div>
      </div>
    </div>

    <!-- SUB-TAB 2: PREVIEW LABUL LENGKAP (PER SHEET & RESEARCH ARSIP AKTIF) -->
    <div v-else-if="activeSubTab === 'preview'" class="ulp-card card">
      <div class="ulp-card-head">
        <div>
          <h4>Preview Labul Lengkap (Raw Hingga Per Sheet)</h4>
        </div>

        <div v-if="labuls.length > 0" class="ulp-preview-selector">
          <label class="ulp-sel-lbl">Pilih Arsip Labul:</label>
          <select
            v-model="selectedPreviewLabulId"
            class="ulp-input-sm"
            @change="loadPreviewLabulById(selectedPreviewLabulId)"
          >
            <option v-for="lb in labuls" :key="'prev-opt-' + lb.id" :value="lb.id">
              {{ lb.month_name }} — {{ lb.title }} ({{ lb.imported_nakers_count }} Naker)
            </option>
          </select>
        </div>
      </div>

      <div v-if="labuls.length === 0" class="ulp-empty">
        Belum ada arsip Labul yang tersimpan. Silakan unggah file Labul di tab <strong>Upload File Labul</strong> terlebih dahulu.
      </div>
      <div v-else-if="activePreviewLoading" class="ulp-loading">
        Memuat data sheet &amp; hasil research Labul...
      </div>
      <div v-else-if="activePreviewError" class="ulp-alert is-err">
        ⚠️ {{ activePreviewError }}
      </div>
      <LabulWorkbookPreview
        v-else-if="activePreviewData"
        :sheets="activePreviewData.sheets || []"
        :entries="activePreviewData.entries || []"
        :research-summary="activePreviewData.research_summary || null"
        :source-sheet="activePreviewData.labul?.source_sheet || ''"
        :title="activePreviewData.labul?.title || ''"
        :period-label="activePreviewData.labul?.month_name || ''"
        :has-file="Boolean(activePreviewData.labul?.has_file)"
        :downloading-file="downloadingArchiveId === activePreviewData.labul?.id"
        initial-view-mode="sheets"
        @download-file="downloadOriginalLabulFile(activePreviewData.labul)"
      />
    </div>

    <!-- SUB-TAB 3: INPUT MANUAL PER NAKER -->
    <div v-else-if="activeSubTab === 'manual'" class="ulp-card card">
      <div class="ulp-card-head">
        <div>
          <h4>Input / Koreksi Manual Kehadiran &amp; Ketepatan Hadir</h4>
          <p v-if="manualNakers.length > 0">
            <strong>{{ manualBelowHundredCount }}</strong> / {{ manualNakers.length }} naker &lt; 100% (hanya Request OFF)
          </p>
        </div>
        <div class="ulp-manual-period">
          <select v-model.number="manualBulan" class="ulp-input-sm">
            <option v-for="m in monthOptions" :key="'mm-' + m.value" :value="m.value">{{ m.label }}</option>
          </select>
          <input
            v-model.number="manualTahun"
            type="number"
            min="2020"
            max="2050"
            class="ulp-input-sm ulp-year-sm"
            @change="fetchLabulIndex"
          />
          <button
            type="button"
            class="ulp-btn-primary"
            :disabled="savingManual"
            @click="saveManualLabul"
          >
            {{ savingManual ? 'Menyimpan...' : '💾 Simpan Perubahan' }}
          </button>
        </div>
      </div>

      <div class="ulp-filter-bar">
        <input v-model="manualSearch" type="text" placeholder="Cari nama naker atau layanan..." class="ulp-search-sm" />
        <select v-model="manualLayanan" class="ulp-input-sm">
          <option value="">Semua Layanan</option>
          <option v-for="lay in layanans" :key="'ml-' + lay" :value="lay">{{ lay }}</option>
        </select>
        <label class="ulp-chk-inline">
          <input v-model="manualOnlyBelow100" type="checkbox" />
          <span>Hanya &lt; 100%</span>
        </label>
      </div>

      <div v-if="loading" class="ulp-loading">Memuat daftar kehadiran naker...</div>
      <div v-else class="ulp-table-scroll">
        <table class="ulp-table">
          <thead>
            <tr>
              <th>No</th>
              <th>Nama Naker</th>
              <th>Layanan</th>
              <th>Kehadiran (%)</th>
              <th>Ketepatan (%)</th>
              <th>Telat (Mnt/Kali)</th>
              <th>Ketentuan Cuti</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="(row, idx) in filteredManualNakers"
              :key="'man-' + (row.kuota_id || row.nama)"
              :class="{ 'is-blocked-row': !isRowEligibleCuti(row), 'is-dirty-row': row.dirty }"
            >
              <td>{{ idx + 1 }}</td>
              <td class="td-left"><strong>{{ row.nama }}</strong></td>
              <td class="td-left">{{ row.layanan || '-' }}</td>
              <td>
                <input
                  v-model.number="row.kehadiran_pct"
                  type="number"
                  step="0.01"
                  min="0"
                  max="100"
                  class="ulp-num-input"
                  :class="{ 'is-low': Number(row.kehadiran_pct) < 100 }"
                  @change="clampMetricPct(row, 'kehadiran_pct')"
                />
              </td>
              <td>
                <input
                  v-model.number="row.ketepatan_hadir_pct"
                  type="number"
                  step="0.01"
                  min="0"
                  max="100"
                  class="ulp-num-input"
                  :class="{ 'is-low': Number(row.ketepatan_hadir_pct) < 100 }"
                  @change="clampMetricPct(row, 'ketepatan_hadir_pct')"
                />
              </td>
              <td>
                <input
                  v-model.number="row.total_late_minutes"
                  type="number"
                  min="0"
                  class="ulp-num-input"
                  @change="row.dirty = true"
                />
              </td>
              <td>
                <span v-if="isRowEligibleCuti(row)" class="status-pill is-ok">✓ Boleh Cuti + REQ OFF</span>
                <span v-else class="status-pill is-blocked">⛔ Hanya Request OFF</span>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- SUB-TAB 4: RIWAYAT & LOG UPLOAD LABUL -->
    <div v-else class="ulp-card card">
      <div class="ulp-card-head">
        <div>
          <h4>🕘 Riwayat &amp; Log Upload Labul ({{ filteredHistoryLabuls.length }})</h4>
        </div>
        <div class="ulp-filter-bar" style="margin-bottom: 0;">
          <input v-model="historySearch" type="text" placeholder="Cari judul, nama file, periode..." class="ulp-search-sm" />
          <select v-model="historySourceFilter" class="ulp-input-sm">
            <option value="all">Semua Sumber</option>
            <option value="FILE">Upload File (.xlsx / .csv)</option>
            <option value="MANUAL">Input Manual</option>
          </select>
          <button type="button" class="ulp-btn-sm" @click="fetchLabulIndex" :disabled="loading">
            ↻ Refresh
          </button>
        </div>
      </div>

      <div v-if="loading && labuls.length === 0" class="ulp-loading">Memuat riwayat upload Labul...</div>
      <div v-else-if="filteredHistoryLabuls.length === 0" class="ulp-empty">
        Belum ada riwayat upload Labul pada filter ini.
      </div>
      <div v-else class="ulp-table-scroll">
        <table class="ulp-table">
          <thead>
            <tr>
              <th style="text-align: left;">Waktu Upload</th>
              <th>Periode</th>
              <th style="text-align: left;">Dokumen &amp; File Asli</th>
              <th>Hasil &amp; &lt;100%</th>
              <th style="text-align: left;">Pengunggah</th>
              <th style="text-align: right;">Aksi</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="lb in filteredHistoryLabuls" :key="'lb-' + lb.id">
              <td class="td-left">
                <div class="ua-time">{{ formatDateTimeId(lb.created_at) }}</div>
              </td>
              <td>
                <span class="ua-period-badge">{{ lb.month_name }}</span>
                <div v-if="lb.site" class="ua-sub-site">{{ lb.site }}</div>
              </td>
              <td class="td-left">
                <div class="ua-top">
                  <span class="ua-type-badge" :class="lb.source_type === 'FILE' ? 'is-file' : 'is-manual'">
                    {{ lb.source_type === 'FILE' ? getExtBadge(lb.original_filename) : 'MANUAL' }}
                  </span>
                  <span v-if="lb.sheets_count > 1" class="ua-sheet-badge">{{ lb.sheets_count }} Sheet</span>
                  <strong>{{ lb.title }}</strong>
                </div>
                <div v-if="lb.original_filename" class="ua-meta">
                  {{ lb.original_filename }} &bull; {{ formatFileSize(lb.file_size) }}
                </div>
              </td>
              <td>
                <strong>{{ lb.imported_nakers_count }} Naker</strong>
                <div class="ua-meta" :class="lb.below_hundred_count > 0 ? 'text-fail' : 'text-ok'">
                  {{ lb.below_hundred_count }} naker &lt; 100%
                </div>
              </td>
              <td class="td-left">{{ lb.uploader_name }}</td>
              <td>
                <div class="ua-actions" style="justify-content: flex-end;">
                  <button type="button" class="ulp-btn-sm is-primary" @click="openPreviewTabForLabul(lb.id)">📊 Preview</button>
                  <button type="button" class="ulp-btn-sm" @click="openDetailModal(lb)">👁️ Detail</button>
                  <button
                    v-if="lb.has_file"
                    type="button"
                    class="ulp-btn-sm is-dl"
                    :disabled="downloadingArchiveId === lb.id"
                    @click="downloadOriginalLabulFile(lb)"
                    :title="`Unduh ulang file asli (${lb.original_filename}) tanpa mengubah format`"
                  >
                    {{ downloadingArchiveId === lb.id ? '...' : '⬇ Unduh Asli' }}
                  </button>
                  <button type="button" class="ulp-btn-sm is-danger" @click="promptDeleteLabul(lb)">🗑️ Hapus</button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Modal Detail Entri Labul (Multi-Sheet & Research) -->
    <Teleport to="body">
      <div v-if="detailOpen" class="ulp-modal-backdrop" @click.self="detailOpen = false">
        <div class="ulp-modal-card ulp-modal-wide">
          <div class="ulp-modal-head">
            <div>
              <h4 v-if="detailData?.labul">{{ detailData.labul.title }}</h4>
              <h4 v-else>Memuat Detail Labul...</h4>
              <p v-if="detailData?.labul">
                {{ detailData.labul.month_name }} &bull; {{ detailData.labul.imported_nakers_count }} Naker
                ({{ detailData.labul.below_hundred_count }} &lt; 100%)
              </p>
            </div>
            <button type="button" class="ulp-modal-close" @click="detailOpen = false">&times;</button>
          </div>
          <div class="ulp-modal-body">
            <div v-if="detailLoading" class="ulp-loading">Memuat rincian &amp; sheet Labul...</div>
            <LabulWorkbookPreview
              v-else-if="detailData"
              :sheets="detailData.sheets || []"
              :entries="detailData.entries || []"
              :research-summary="detailData.research_summary || null"
              :source-sheet="detailData.labul?.source_sheet || ''"
              :title="''"
              :period-label="detailData.labul?.month_name || ''"
              :has-file="Boolean(detailData.labul?.has_file)"
              :downloading-file="downloadingArchiveId === detailData.labul?.id"
              @download-file="downloadOriginalLabulFile(detailData.labul)"
            />
          </div>
        </div>
      </div>
    </Teleport>

    <ActionDialogModal
      v-model:open="deleteDialog.open"
      mode="confirm"
      variant="danger"
      title="Hapus Arsip Labul"
      message="Menghapus arsip Labul akan menyinkronkan ulang nilai Kehadiran & Ketepatan Hadir naker dari Labul sebelumnya (atau kembali ke 100% jika tidak ada arsip lain)."
      :details="deleteDialog.target ? [
        { label: 'Judul', value: deleteDialog.target.title },
        { label: 'Periode', value: deleteDialog.target.month_name },
        { label: 'Jumlah Naker', value: `${deleteDialog.target.imported_nakers_count} Naker` },
      ] : []"
      confirm-text="Ya, Hapus Labul"
      cancel-text="Batal"
      :loading="deleteDialog.loading"
      @confirm="confirmDeleteLabul"
    />
  </div>
</template>

<style scoped>
.ulp-wrap {
  display: flex;
  flex-direction: column;
  gap: 14px;
}
.ulp-banner,
.ulp-card {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 14px;
  padding: 16px 18px;
}
.ulp-banner {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: 12px;
}
.ulp-eyebrow {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  margin-bottom: 6px;
}
.ulp-badge {
  font-size: 0.72rem;
  font-weight: 800;
  padding: 3px 9px;
  border-radius: 999px;
  background: #eff6ff;
  color: #1d4ed8;
  border: 1px solid #bfdbfe;
}
.ulp-latest-chip {
  font-size: 0.74rem;
  color: #065f46;
  background: #ecfdf5;
  border: 1px solid #a7f3d0;
  padding: 3px 10px;
  border-radius: 999px;
}
.ulp-title {
  margin: 0;
  font-size: 1.05rem;
  font-weight: 800;
  color: #0f172a;
}
.ulp-subtitle {
  margin: 4px 0 0;
  font-size: 0.8rem;
  color: #64748b;
  max-width: 720px;
}
.ulp-subtab-bar {
  display: inline-flex;
  flex-wrap: wrap;
  background: #f1f5f9;
  padding: 4px;
  border-radius: 10px;
  gap: 4px;
}
.ulp-subtab-btn {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 7px 14px;
  border-radius: 8px;
  border: none;
  background: transparent;
  color: #475569;
  font-size: 0.78rem;
  font-weight: 700;
  cursor: pointer;
}
.ulp-subtab-btn.active {
  background: #ffffff;
  color: #1d4ed8;
  box-shadow: 0 1px 3px rgba(15, 23, 42, 0.12);
}
.ulp-subtab-count {
  padding: 1px 6px;
  border-radius: 999px;
  font-size: 0.68rem;
  background: #dbeafe;
  color: #1e40af;
}

.ulp-alert {
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: 10px 14px;
  border-radius: 10px;
  font-size: 0.82rem;
  font-weight: 600;
}
.ulp-alert.is-ok {
  background: #ecfdf5;
  border: 1px solid #a7f3d0;
  color: #065f46;
}
.ulp-alert.is-err {
  background: #fef2f2;
  border: 1px solid #fecaca;
  color: #b91c1c;
}
.ulp-alert-close {
  padding: 0 6px;
  background: transparent;
  color: inherit;
  font-size: 1.15rem;
  cursor: pointer;
}

.ulp-card-head {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  flex-wrap: wrap;
  gap: 12px;
  margin-bottom: 14px;
}
.ulp-card-head h4 {
  margin: 0;
  font-size: 0.96rem;
  font-weight: 800;
  color: #0f172a;
}
.ulp-card-head p {
  margin: 3px 0 0;
  font-size: 0.78rem;
  color: #64748b;
}

.ulp-preview-selector {
  display: flex;
  align-items: center;
  gap: 8px;
}
.ulp-sel-lbl {
  font-size: 0.76rem;
  font-weight: 700;
  color: #475569;
}

.ulp-form-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(190px, 1fr));
  gap: 12px;
  margin-bottom: 14px;
}
.ulp-field label {
  display: block;
  font-size: 0.76rem;
  font-weight: 700;
  color: #334155;
  margin-bottom: 5px;
}
.ulp-input,
.ulp-input-sm,
.ulp-search-sm {
  width: 100%;
  height: 36px;
  padding: 0 10px;
  border: 1px solid #cbd5e1;
  border-radius: 9px;
  font-size: 0.82rem;
  color: #0f172a;
  background: #ffffff;
}
.ulp-input-sm,
.ulp-search-sm {
  width: auto;
  height: 33px;
  font-size: 0.78rem;
}
.ulp-search-sm {
  min-width: 220px;
}
.ulp-year-sm {
  width: 74px;
  text-align: center;
}

.ulp-dropzone {
  position: relative;
  border: 2px dashed #93c5fd;
  background: #f8fbff;
  border-radius: 12px;
  padding: 18px;
  text-align: center;
  margin-bottom: 14px;
}
.ulp-file-input {
  position: absolute;
  inset: 0;
  width: 100%;
  height: 100%;
  opacity: 0;
  cursor: pointer;
}
.ulp-drop-placeholder {
  display: flex;
  flex-direction: column;
  gap: 4px;
  font-size: 0.84rem;
  color: #1e3a8a;
}
.ulp-drop-placeholder span {
  font-size: 0.74rem;
  color: #64748b;
}
.ulp-file-selected {
  position: relative;
  z-index: 2;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  flex-wrap: wrap;
}
.ulp-btn-clear {
  padding: 5px 10px;
  border-radius: 7px;
  background: #fee2e2;
  color: #b91c1c;
  font-size: 0.75rem;
  font-weight: 700;
}

.ulp-filter-bar,
.ulp-manual-period {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
}
.ulp-filter-bar {
  margin-bottom: 10px;
}
.ulp-chk-inline {
  display: inline-flex !important;
  align-items: center;
  gap: 6px;
  font-size: 0.76rem;
  font-weight: 700;
  color: #334155;
  margin: 0;
  cursor: pointer;
}
.ulp-chk-inline input {
  width: auto !important;
  margin: 0 !important;
}

.ulp-table-scroll {
  max-height: 440px;
  overflow: auto;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
}
.ulp-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 0.78rem;
}
.ulp-table th,
.ulp-table td {
  padding: 7px 9px;
  border-bottom: 1px solid #e2e8f0;
  text-align: center;
  white-space: nowrap;
}
.ulp-table thead th {
  position: sticky;
  top: 0;
  z-index: 2;
  background: #0f766e;
  color: #ffffff;
  font-weight: 800;
}
.ulp-table td.td-left {
  text-align: left;
  white-space: normal;
}
.ulp-table tr.is-blocked-row {
  background: #fff5f5;
}
.ulp-table tr.is-dirty-row {
  background: #eff6ff;
}
.ulp-num-input {
  width: 78px;
  height: 30px;
  padding: 0 6px;
  text-align: center;
  border: 1px solid #cbd5e1;
  border-radius: 7px;
  font-size: 0.78rem;
  font-weight: 700;
}
.ulp-num-input.is-low {
  border-color: #f87171;
  background: #fef2f2;
  color: #b91c1c;
}
.text-ok { color: #047857; }
.text-fail { color: #dc2626; }
.status-pill {
  display: inline-block;
  padding: 2px 8px;
  border-radius: 999px;
  font-size: 0.7rem;
  font-weight: 800;
}
.status-pill.is-ok {
  background: #ecfdf5;
  color: #047857;
  border: 1px solid #a7f3d0;
}
.status-pill.is-blocked {
  background: #fef2f2;
  color: #b91c1c;
  border: 1px solid #fecaca;
}

.ulp-actions-end {
  margin-top: 12px;
  display: flex;
  justify-content: flex-end;
}
.ulp-btn-primary {
  padding: 9px 16px;
  border-radius: 9px;
  background: #2563eb;
  color: #ffffff;
  font-size: 0.82rem;
  font-weight: 700;
}
.ulp-btn-primary:hover:not(:disabled) { background: #1d4ed8; }
.ulp-btn-outline {
  padding: 7px 12px;
  border-radius: 9px;
  border: 1px solid #cbd5e1;
  background: #f8fafc;
  color: #1e293b;
  font-size: 0.78rem;
  font-weight: 700;
}

.ulp-archive-list {
  display: flex;
  flex-direction: column;
  gap: 8px;
}
.ulp-archive-item {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 10px;
  padding: 11px 14px;
  border-radius: 10px;
  border: 1px solid #e2e8f0;
  background: #f8fafc;
}
.ua-top {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px;
  font-size: 0.86rem;
  color: #0f172a;
}
.ua-period-badge {
  padding: 2px 8px;
  border-radius: 999px;
  background: #1d4ed8;
  color: #ffffff;
  font-size: 0.68rem;
  font-weight: 800;
}
.ua-type-badge {
  padding: 2px 7px;
  border-radius: 6px;
  font-size: 0.66rem;
  font-weight: 800;
}
.ua-type-badge.is-file { background: #dbeafe; color: #1e40af; }
.ua-type-badge.is-manual { background: #ede9fe; color: #5b21b6; }
.ua-sheet-badge {
  padding: 2px 7px;
  border-radius: 6px;
  font-size: 0.66rem;
  font-weight: 800;
  background: #ecfdf5;
  color: #047857;
}
.ua-meta {
  font-size: 0.74rem;
  color: #64748b;
  margin-top: 3px;
}
.ua-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}
.ulp-btn-sm {
  padding: 6px 10px;
  border-radius: 8px;
  border: 1px solid #cbd5e1;
  background: #ffffff;
  color: #1e293b;
  font-size: 0.74rem;
  font-weight: 700;
}
.ulp-btn-sm.is-primary {
  border-color: #bfdbfe;
  background: #eff6ff;
  color: #1d4ed8;
}
.ulp-btn-sm.is-dl {
  border-color: #a7f3d0;
  background: #ecfdf5;
  color: #047857;
}
.ulp-btn-sm.is-danger {
  border-color: #fecaca;
  background: #fef2f2;
  color: #b91c1c;
}
.ua-time {
  font-size: 0.76rem;
  font-weight: 700;
  color: #334155;
  white-space: nowrap;
}
.ua-sub-site {
  font-size: 0.68rem;
  font-weight: 700;
  color: #6366f1;
  margin-top: 3px;
}

.ulp-loading,
.ulp-empty {
  padding: 16px;
  text-align: center;
  font-size: 0.82rem;
  color: #64748b;
  background: #f8fafc;
  border-radius: 10px;
  border: 1px dashed #cbd5e1;
}

.ulp-modal-backdrop {
  position: fixed;
  inset: 0;
  z-index: 9999;
  background: rgba(15, 23, 42, 0.55);
  backdrop-filter: blur(2px);
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 16px;
}
.ulp-modal-card {
  width: 100%;
  max-width: 1120px;
  max-height: 90vh;
  background: #ffffff;
  border-radius: 16px;
  border: 1px solid #e2e8f0;
  display: flex;
  flex-direction: column;
  overflow: hidden;
}
.ulp-modal-head {
  padding: 14px 18px;
  background: #f8fafc;
  border-bottom: 1px solid #e2e8f0;
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  gap: 10px;
}
.ulp-modal-head h4 {
  margin: 0;
  font-size: 0.96rem;
  font-weight: 800;
}
.ulp-modal-head p {
  margin: 2px 0 0;
  font-size: 0.76rem;
  color: #64748b;
}
.ulp-modal-close {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 32px;
  height: 32px;
  padding: 0;
  border: 1px solid #cbd5e1;
  border-radius: 8px;
  background: #ffffff;
  color: #475569;
  font-size: 1.2rem;
}
.ulp-modal-body {
  padding: 14px 16px;
  overflow-y: auto;
}
</style>
