<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import api from '../services/api';
import ActionDialogModal from './ActionDialogModal.vue';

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

const activeSubTab = ref('upload'); // 'upload' | 'manual'
const loading = ref(false);
const latestLabul = ref(null);
const labuls = ref([]);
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
const previewSearch = ref('');
const previewOnlyBelow100 = ref(false);
const uploading = ref(false);
const downloadingTpl = ref(false);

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

const filteredPreviewEntries = computed(() => {
  let list = previewData.value?.entries || [];
  if (previewOnlyBelow100.value) {
    list = list.filter(r => !r.eligible_req_off);
  }
  const q = previewSearch.value.trim().toLowerCase();
  if (q) {
    list = list.filter(r =>
      (r.nama || '').toLowerCase().includes(q)
      || (r.layanan || '').toLowerCase().includes(q)
    );
  }
  return list;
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

function isRowEligibleReqOff(row) {
  return Number(row.kehadiran_pct ?? 100) >= 100 && Number(row.ketepatan_hadir_pct ?? 100) >= 100;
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
    }
  } catch (err) {
    errorMsg.value = err.response?.data?.message || 'Gagal memuat data Upload Labul.';
  } finally {
    loading.value = false;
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
    previewData.value = data?.preview || null;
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
    clearSelectedFile();
    fileForm.value.title = '';
    fileForm.value.notes = '';
    await fetchLabulIndex();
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
          <span class="ulp-badge">📈 UPLOAD LABUL &amp; KEHADIRAN</span>
          <span v-if="latestLabul" class="ulp-latest-chip">
            Labul Aktif: <strong>{{ latestLabul.label }}</strong> ({{ latestLabul.imported_nakers_count }} Naker • {{ latestLabul.below_hundred_count }} &lt; 100%)
          </span>
        </div>
        <h3 class="ulp-title">Laporan Bulanan Kehadiran &amp; Ketepatan Hadir (Labul DC)</h3>
        <p class="ulp-subtitle">
          Data Labul bulan sebelumnya menjadi ketentuan pengajuan <strong>Request OFF</strong> agent. Agent dengan
          <strong>Kehadiran &lt; 100%</strong> atau <strong>Ketepatan Hadir &lt; 100%</strong> tidak dapat mengajukan Request OFF dan hanya dapat mengajukan <strong>Cuti</strong>.
        </p>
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
          :class="{ active: activeSubTab === 'manual' }"
          @click="activeSubTab = 'manual'"
        >
          ✏️ Input Manual &amp; Riwayat ({{ labuls.length }})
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

    <!-- SUB-TAB 1: UPLOAD FILE LABUL -->
    <div v-if="activeSubTab === 'upload'" class="ulp-card card">
      <div class="ulp-card-head">
        <div>
          <h4>Import File Labul (.xlsx / .csv)</h4>
          <p>Unggah laporan bulanan kehadiran &amp; ketepatan hadir periode bulan sebelumnya untuk diterapkan otomatis ke aturan pengajuan naker.</p>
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
            placeholder="Contoh: Labul Kehadiran Desember 2026"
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
          <span>Format kolom yang didukung: Nama, Layanan (opsional), Kehadiran (%), Ketepatan Hadir (%), Telat (menit).</span>
        </div>
        <div v-else class="ulp-file-selected">
          <div>
            <strong>{{ selectedFile.name }}</strong>
            <small>({{ (selectedFile.size / 1024).toFixed(1) }} KB)</small>
          </div>
          <button type="button" class="ulp-btn-clear" @click.stop="clearSelectedFile">Hapus File</button>
        </div>
      </div>

      <div v-if="previewLoading" class="ulp-loading">Mendeteksi dan memparsing file Labul...</div>
      <div v-else-if="previewError" class="ulp-alert is-err">⚠️ {{ previewError }}</div>

      <div v-else-if="previewData" class="ulp-preview-box">
        <div class="ulp-preview-head">
          <div class="ulp-preview-stats">
            <span class="stat-chip">Sheet: <strong>{{ previewData.source_sheet }}</strong></span>
            <span class="stat-chip is-blue">Total Terdeteksi: <strong>{{ previewData.nakers_count }} Naker</strong></span>
            <span class="stat-chip is-green">Memenuhi REQ OFF (100%): <strong>{{ previewData.full_hundred }}</strong></span>
            <span class="stat-chip is-red">Hanya Bisa Cuti (&lt; 100%): <strong>{{ previewData.below_hundred }}</strong></span>
          </div>

          <div class="ulp-preview-filters">
            <input v-model="previewSearch" type="text" placeholder="Cari nama / layanan..." class="ulp-search-sm" />
            <label class="ulp-chk-inline">
              <input v-model="previewOnlyBelow100" type="checkbox" />
              <span>Tampilkan &lt; 100% saja</span>
            </label>
          </div>
        </div>

        <div class="ulp-table-scroll">
          <table class="ulp-table">
            <thead>
              <tr>
                <th>No</th>
                <th>Nama Naker</th>
                <th>Layanan</th>
                <th>Kehadiran</th>
                <th>Ketepatan Hadir</th>
                <th>Telat (Mnt)</th>
                <th>Ketentuan Pengajuan</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="(row, idx) in filteredPreviewEntries"
                :key="'prev-' + idx + '-' + row.norm_nama"
                :class="{ 'is-blocked-row': !row.eligible_req_off }"
              >
                <td>{{ idx + 1 }}</td>
                <td class="td-left">
                  <strong>{{ row.nama }}</strong>
                  <span v-if="!row.matched_user" class="ulp-unmatched-badge" title="Nama belum terhubung dengan akun User">Baru</span>
                </td>
                <td class="td-left">{{ row.layanan || '-' }}</td>
                <td :class="row.kehadiran_pct >= 100 ? 'text-ok' : 'text-fail'">
                  <strong>{{ row.kehadiran_pct }}%</strong>
                </td>
                <td :class="row.ketepatan_hadir_pct >= 100 ? 'text-ok' : 'text-fail'">
                  <strong>{{ row.ketepatan_hadir_pct }}%</strong>
                </td>
                <td>{{ row.total_late_minutes }} mnt</td>
                <td>
                  <span v-if="row.eligible_req_off" class="status-pill is-ok">✓ REQ OFF + Cuti</span>
                  <span v-else class="status-pill is-blocked">⛔ Hanya Bisa Cuti</span>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <div class="ulp-actions-end">
          <button
            type="button"
            class="ulp-btn-primary"
            :disabled="uploading"
            @click="submitLabulFile"
          >
            {{ uploading ? 'Menyimpan...' : '💾 Simpan & Terapkan Parameter Labul' }}
          </button>
        </div>
      </div>
    </div>

    <!-- SUB-TAB 2: INPUT MANUAL & ARSIP LABUL -->
    <template v-else>
      <div class="ulp-card card">
        <div class="ulp-card-head">
          <div>
            <h4>Input / Koreksi Manual Kehadiran &amp; Ketepatan Hadir</h4>
            <p>
              Digunakan untuk memperbarui persentase kehadiran &amp; ketepatan hadir bulan sebelumnya secara langsung per naker.
              Naker yang bernilai &lt; 100%: <strong>{{ manualBelowHundredCount }}</strong> dari <strong>{{ manualNakers.length }}</strong> naker.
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
                <th>Telat (Mnt)</th>
                <th>Hak Pengajuan</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="(row, idx) in filteredManualNakers"
                :key="'man-' + (row.kuota_id || row.nama)"
                :class="{ 'is-blocked-row': !isRowEligibleReqOff(row), 'is-dirty-row': row.dirty }"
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
                  <span v-if="isRowEligibleReqOff(row)" class="status-pill is-ok">✓ REQ OFF + Cuti</span>
                  <span v-else class="status-pill is-blocked">⛔ Hanya Bisa Cuti</span>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>

      <!-- Riwayat Arsip Labul -->
      <div class="ulp-card card">
        <div class="ulp-card-head">
          <div>
            <h4>Arsip Upload Labul DC</h4>
            <p>Daftar dokumen &amp; inputan Labul bulanan yang tersimpan di sistem.</p>
          </div>
        </div>

        <div v-if="labuls.length === 0" class="ulp-empty">
          Belum ada arsip Labul yang diunggah. Default seluruh naker saat ini adalah Kehadiran 100% &amp; Ketepatan 100%.
        </div>
        <div v-else class="ulp-archive-list">
          <div v-for="lb in labuls" :key="'lb-' + lb.id" class="ulp-archive-item">
            <div class="ua-main">
              <div class="ua-top">
                <span class="ua-period-badge">{{ lb.month_name }}</span>
                <span class="ua-type-badge" :class="lb.source_type === 'FILE' ? 'is-file' : 'is-manual'">
                  {{ lb.source_type === 'FILE' ? 'Excel/CSV' : 'Manual' }}
                </span>
                <strong>{{ lb.title }}</strong>
              </div>
              <div class="ua-meta">
                <span>{{ lb.imported_nakers_count }} Naker</span>
                &bull;
                <span :class="lb.below_hundred_count > 0 ? 'text-fail' : 'text-ok'">
                  {{ lb.below_hundred_count }} naker &lt; 100%
                </span>
                &bull;
                <span>Oleh: {{ lb.uploader_name }}</span>
                <template v-if="lb.original_filename"> &bull; {{ lb.original_filename }}</template>
              </div>
            </div>
            <div class="ua-actions">
              <button type="button" class="ulp-btn-sm" @click="openDetailModal(lb)">👁️ Detail</button>
              <button type="button" class="ulp-btn-sm is-danger" @click="promptDeleteLabul(lb)">🗑️ Hapus</button>
            </div>
          </div>
        </div>
      </div>
    </template>

    <!-- Modal Detail Entri Labul -->
    <Teleport to="body">
      <div v-if="detailOpen" class="ulp-modal-backdrop" @click.self="detailOpen = false">
        <div class="ulp-modal-card">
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
            <div v-if="detailLoading" class="ulp-loading">Memuat rincian naker...</div>
            <div v-else-if="detailData?.entries" class="ulp-table-scroll">
              <table class="ulp-table">
                <thead>
                  <tr>
                    <th>No</th>
                    <th>Nama</th>
                    <th>Layanan</th>
                    <th>Kehadiran</th>
                    <th>Ketepatan</th>
                    <th>Status REQ OFF</th>
                  </tr>
                </thead>
                <tbody>
                  <tr
                    v-for="(en, idx) in detailData.entries"
                    :key="'det-' + en.id"
                    :class="{ 'is-blocked-row': !en.eligible_req_off }"
                  >
                    <td>{{ idx + 1 }}</td>
                    <td class="td-left"><strong>{{ en.nama }}</strong></td>
                    <td class="td-left">{{ en.layanan || '-' }}</td>
                    <td :class="en.kehadiran_pct >= 100 ? 'text-ok' : 'text-fail'"><strong>{{ en.kehadiran_pct }}%</strong></td>
                    <td :class="en.ketepatan_hadir_pct >= 100 ? 'text-ok' : 'text-fail'"><strong>{{ en.ketepatan_hadir_pct }}%</strong></td>
                    <td>
                      <span v-if="en.eligible_req_off" class="status-pill is-ok">✓ Bisa REQ OFF</span>
                      <span v-else class="status-pill is-blocked">⛔ Hanya Cuti</span>
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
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
  background: #f1f5f9;
  padding: 4px;
  border-radius: 10px;
  gap: 4px;
}
.ulp-subtab-btn {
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

.ulp-preview-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 10px;
  margin-bottom: 10px;
}
.ulp-preview-stats {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}
.stat-chip {
  font-size: 0.73rem;
  padding: 3px 9px;
  border-radius: 999px;
  background: #f1f5f9;
  color: #334155;
}
.stat-chip.is-blue { background: #eff6ff; color: #1d4ed8; }
.stat-chip.is-green { background: #ecfdf5; color: #047857; }
.stat-chip.is-red { background: #fef2f2; color: #b91c1c; }

.ulp-preview-filters,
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
.ulp-unmatched-badge {
  margin-left: 6px;
  padding: 1px 6px;
  border-radius: 999px;
  font-size: 0.62rem;
  font-weight: 800;
  background: #fef3c7;
  color: #92400e;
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
.ua-meta {
  font-size: 0.74rem;
  color: #64748b;
  margin-top: 3px;
}
.ua-actions {
  display: flex;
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
.ulp-btn-sm.is-danger {
  border-color: #fecaca;
  background: #fef2f2;
  color: #b91c1c;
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
  max-width: 820px;
  max-height: 85vh;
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
