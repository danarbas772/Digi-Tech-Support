<script setup>
import { ref, computed, watch, onMounted } from 'vue';
import { useAuthStore } from '../stores/auth';
import api from '../services/api';

const auth = useAuthStore();

const now = new Date();
const selectedMonth = ref(now.getMonth() + 1);
const selectedYear = ref(now.getFullYear());

const months = [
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

const years = computed(() => {
  const current = now.getFullYear();
  return [current - 1, current, current + 1];
});

const selectedPeriodLabel = computed(() => {
  const monthName = months.find((m) => m.value === Number(selectedMonth.value))?.label || '';
  return `${monthName} ${selectedYear.value}`;
});

const UPLOAD_SLOTS = [
  { key: 'inbound', label: 'Inbound', colorClass: 'slot-inbound' },
  { key: 'outbound', label: 'Outbound', colorClass: 'slot-outbound' },
  { key: 'back_office', label: 'Back Office', colorClass: 'slot-back_office' },
  { key: 'email', label: 'Email', colorClass: 'slot-email' },
  { key: 'digilive', label: 'Digilive Chat', colorClass: 'slot-digilive' },
  { key: 'qa', label: 'QA', colorClass: 'slot-qa' },
  { key: 'kepatuhan', label: 'Kepatuhan', colorClass: 'slot-kepatuhan' },
];

const slotFiles = ref({
  inbound: null,
  outbound: null,
  back_office: null,
  email: null,
  digilive: null,
  qa: null,
  kepatuhan: null,
});

const activeTab = ref('upload'); // 'upload' | 'history'
const historySearch = ref('');
const historySlotFilter = ref('all');
const historyDetailModal = ref({ open: false, row: null });
const deleteModal = ref({ open: false, row: null, loading: false, error: '' });
const historyNotice = ref({ text: '', type: '' });
const draggingKey = ref('');
const noticeMap = ref({});
const statusMap = ref({});
const uploadingMap = ref({});
const confirmingUpload = ref(false);
const previewModal = ref({
  open: false,
  slot: null,
  file: null,
  data: null,
  error: '',
});
const historyRows = ref([]);
const loadingHistory = ref(false);
const inputRefs = {};

function slotLabelByKey(key) {
  return UPLOAD_SLOTS.find((s) => s.key === key)?.label || key;
}

function getExtBadge(filename) {
  const ext = String(filename || '').split('.').pop()?.toUpperCase();
  return ext && ext.length <= 6 ? ext : 'FILE';
}

const filteredHistoryRows = computed(() => {
  let list = historyRows.value || [];
  if (historySlotFilter.value !== 'all') {
    list = list.filter((row) => row.slot_key === historySlotFilter.value);
  }
  const q = historySearch.value.trim().toLowerCase();
  if (q) {
    list = list.filter((row) =>
      String(row.original_filename || '').toLowerCase().includes(q)
      || slotLabelByKey(row.slot_key).toLowerCase().includes(q)
      || String(row.uploaded_by || '').toLowerCase().includes(q)
    );
  }
  return list;
});

function openHistoryDetail(row) {
  historyDetailModal.value = { open: true, row };
}

function closeHistoryDetail() {
  historyDetailModal.value = { open: false, row: null };
}

function promptDeleteHistory(row) {
  if (!row?.can_delete) return;
  deleteModal.value = { open: true, row, loading: false, error: '' };
}

function closeDeleteModal() {
  if (deleteModal.value.loading) return;
  deleteModal.value = { open: false, row: null, loading: false, error: '' };
}

async function confirmDeleteHistory() {
  const row = deleteModal.value.row;
  if (!row?.id || deleteModal.value.loading) return;

  deleteModal.value = { ...deleteModal.value, loading: true, error: '' };
  try {
    const res = await api.delete(`/report-pa/uploads/${row.id}`);
    historyNotice.value = {
      text: res.data?.message || `Riwayat upload "${row.original_filename}" berhasil dihapus.`,
      type: 'success',
    };
    deleteModal.value = { open: false, row: null, loading: false, error: '' };
    await fetchHistory();
  } catch (err) {
    deleteModal.value = {
      ...deleteModal.value,
      loading: false,
      error: err?.response?.data?.message || 'Gagal menghapus riwayat upload.',
    };
  }
}

function formatDateTime(iso) {
  if (!iso) return '-';
  try {
    return new Date(iso).toLocaleString('id-ID', {
      day: '2-digit',
      month: 'short',
      year: 'numeric',
      hour: '2-digit',
      minute: '2-digit',
    });
  } catch {
    return iso;
  }
}

async function fetchHistory() {
  loadingHistory.value = true;
  try {
    const res = await api.get('/report-pa/uploads', {
      params: {
        tahun: selectedYear.value,
        bulan: selectedMonth.value,
      },
    });
    historyRows.value = Array.isArray(res.data?.data) ? res.data.data : [];
  } catch {
    historyRows.value = [];
  } finally {
    loadingHistory.value = false;
  }
}

watch([selectedMonth, selectedYear], () => {
  fetchHistory();
});

onMounted(() => {
  fetchHistory();
});

function setInputRef(key, el) {
  if (el) inputRefs[key] = el;
}

function formatFileSize(bytes) {
  if (!bytes && bytes !== 0) return '';
  if (bytes < 1024) return `${bytes} B`;
  if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;
  return `${(bytes / (1024 * 1024)).toFixed(2)} MB`;
}

function pickFile(key) {
  inputRefs[key]?.click();
}

function handleFileChange(key, event) {
  const file = event.target.files?.[0];
  if (!file) return;
  slotFiles.value = { ...slotFiles.value, [key]: file };
  noticeMap.value = { ...noticeMap.value, [key]: '' };
  statusMap.value = { ...statusMap.value, [key]: '' };
}

function handleDrop(key, event) {
  draggingKey.value = '';
  const file = event.dataTransfer?.files?.[0];
  if (!file) return;
  slotFiles.value = { ...slotFiles.value, [key]: file };
  noticeMap.value = { ...noticeMap.value, [key]: '' };
  statusMap.value = { ...statusMap.value, [key]: '' };
}

function clearFile(key) {
  slotFiles.value = { ...slotFiles.value, [key]: null };
  noticeMap.value = { ...noticeMap.value, [key]: '' };
  statusMap.value = { ...statusMap.value, [key]: '' };
  if (inputRefs[key]) inputRefs[key].value = '';
}

function closePreviewModal() {
  if (confirmingUpload.value) return;
  previewModal.value = { open: false, slot: null, file: null, data: null, error: '' };
}

async function submitSlot(slot) {
  const file = slotFiles.value[slot.key];
  if (!file || uploadingMap.value[slot.key]) return;

  uploadingMap.value = { ...uploadingMap.value, [slot.key]: true };
  noticeMap.value = { ...noticeMap.value, [slot.key]: '' };
  statusMap.value = { ...statusMap.value, [slot.key]: '' };

  const formData = new FormData();
  formData.append('slot_key', slot.key);
  formData.append('tahun', String(selectedYear.value));
  formData.append('bulan', String(selectedMonth.value));
  formData.append('file', file);

  try {
    const res = await api.post('/report-pa/uploads/preview', formData, {
      headers: { 'Content-Type': 'multipart/form-data' },
    });
    previewModal.value = {
      open: true,
      slot,
      file,
      data: res.data?.preview || null,
      error: '',
    };
  } catch (err) {
    const msg =
      err?.response?.data?.message ||
      `Gagal membaca file "${file.name}". Periksa format file dan coba lagi.`;
    noticeMap.value = { ...noticeMap.value, [slot.key]: msg };
    statusMap.value = { ...statusMap.value, [slot.key]: 'error' };
  } finally {
    uploadingMap.value = { ...uploadingMap.value, [slot.key]: false };
  }
}

async function confirmUpload() {
  const { slot, file } = previewModal.value;
  if (!slot || !file || confirmingUpload.value) return;

  confirmingUpload.value = true;
  previewModal.value = { ...previewModal.value, error: '' };

  const formData = new FormData();
  formData.append('slot_key', slot.key);
  formData.append('tahun', String(selectedYear.value));
  formData.append('bulan', String(selectedMonth.value));
  formData.append('file', file);

  try {
    const res = await api.post('/report-pa/uploads', formData, {
      headers: { 'Content-Type': 'multipart/form-data' },
    });
    noticeMap.value = {
      ...noticeMap.value,
      [slot.key]: res.data?.message || `File "${file.name}" berhasil diimpor.`,
    };
    statusMap.value = { ...statusMap.value, [slot.key]: 'success' };
    previewModal.value = { open: false, slot: null, file: null, data: null, error: '' };
    await fetchHistory();
  } catch (err) {
    const msg =
      err?.response?.data?.message ||
      `Gagal memproses file "${file.name}". Periksa format file dan coba lagi.`;
    previewModal.value = { ...previewModal.value, error: msg };
  } finally {
    confirmingUpload.value = false;
  }
}
</script>

<template>
  <section class="upload-pa-page">
    <!-- Header -->
    <div class="upload-pa-header">
      <div class="upload-pa-header-left">
        <div class="upload-pa-badges">
          <span class="badge-pill badge-primary">REPORTING</span>
          <span class="badge-pill badge-neutral">Periode: {{ selectedPeriodLabel }}</span>
          <span class="badge-pill badge-role">{{ auth.displayRoleLabel }}</span>
        </div>
        <h2 class="page-title">Upload Data Tarikan</h2>
        <p class="page-desc">
          Unggah file data tarikan (<strong>.xlsx</strong>, <strong>.xls</strong>, atau <strong>.csv</strong>) per layanan untuk kebutuhan Report PA.
        </p>
      </div>

      <div class="period-pill-bar">
        <select v-model="selectedMonth" class="filter-select filter-month" aria-label="Pilih Bulan">
          <option v-for="m in months" :key="m.value" :value="m.value">{{ m.label }}</option>
        </select>
        <select v-model="selectedYear" class="filter-select filter-year" aria-label="Pilih Tahun">
          <option v-for="y in years" :key="y" :value="y">{{ y }}</option>
        </select>
      </div>
    </div>

    <!-- Sub-tab Bar (Labul Style) -->
    <div class="ulp-subtab-bar">
      <button
        type="button"
        class="ulp-subtab-btn"
        :class="{ active: activeTab === 'upload' }"
        @click="activeTab = 'upload'"
      >
        📤 Upload Data Tarikan
        <span class="ulp-subtab-count">{{ UPLOAD_SLOTS.length }}</span>
      </button>
      <button
        type="button"
        class="ulp-subtab-btn"
        :class="{ active: activeTab === 'history' }"
        @click="activeTab = 'history'; fetchHistory();"
      >
        🕘 Riwayat Upload
        <span class="ulp-subtab-count">{{ historyRows.length }}</span>
      </button>
    </div>

    <!-- TAB 1: Slot Upload per Layanan -->
    <div v-if="activeTab === 'upload'" class="upload-slots-card">
      <div class="slots-card-head">
        <div>
          <h3 class="card-title">Pilih File Data Tarikan per Layanan</h3>
          <p class="card-sub">Periode target: <strong>{{ selectedPeriodLabel }}</strong> &bull; {{ UPLOAD_SLOTS.length }} slot layanan tersedia</p>
        </div>
      </div>

      <div class="slots-stack">
        <article
          v-for="(slot, idx) in UPLOAD_SLOTS"
          :key="slot.key"
          class="upload-slot-row"
          :class="[slot.colorClass, { 'is-dragging': draggingKey === slot.key, 'has-file': !!slotFiles[slot.key] }]"
          @dragover.prevent="draggingKey = slot.key"
          @dragleave.prevent="draggingKey = ''"
          @drop.prevent="handleDrop(slot.key, $event)"
        >
          <input
            :ref="(el) => setInputRef(slot.key, el)"
            type="file"
            accept=".xlsx,.xls,.csv"
            class="hidden-input"
            @change="handleFileChange(slot.key, $event)"
          />

          <div class="slot-left">
            <div class="slot-index">{{ idx + 1 }}</div>
            <div class="slot-meta">
              <h4 class="slot-title">{{ slot.label }}</h4>
            </div>
          </div>

          <div class="slot-center">
            <template v-if="!slotFiles[slot.key]">
              <button type="button" class="slot-drop-btn" @click="pickFile(slot.key)">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                  <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path>
                  <polyline points="17 8 12 3 7 8"></polyline>
                  <line x1="12" y1="3" x2="12" y2="15"></line>
                </svg>
                <span>Klik atau seret file .xlsx / .xls / .csv</span>
              </button>
            </template>
            <template v-else>
              <div class="slot-file-info">
                <svg class="file-svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                  <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                  <polyline points="14 2 14 8 20 8"></polyline>
                </svg>
                <div class="slot-file-text">
                  <strong class="slot-file-name" :title="slotFiles[slot.key].name">{{ slotFiles[slot.key].name }}</strong>
                  <span class="slot-file-size">{{ formatFileSize(slotFiles[slot.key].size) }}</span>
                </div>
              </div>
            </template>
          </div>

          <div class="slot-actions">
            <button
              v-if="slotFiles[slot.key]"
              type="button"
              class="btn-outline"
              @click="clearFile(slot.key)"
            >
              Hapus
            </button>
            <button
              v-else
              type="button"
              class="btn-outline"
              @click="pickFile(slot.key)"
            >
              Pilih File
            </button>
            <button
              type="button"
              class="btn-primary"
              :disabled="!slotFiles[slot.key] || uploadingMap[slot.key]"
              @click="submitSlot(slot)"
            >
              {{ uploadingMap[slot.key] ? 'Memproses...' : 'Upload' }}
            </button>
          </div>

          <div
            v-if="noticeMap[slot.key]"
            class="slot-notice"
            :class="statusMap[slot.key] === 'success' ? 'is-success' : statusMap[slot.key] === 'error' ? 'is-error' : ''"
          >
            {{ noticeMap[slot.key] }}
          </div>
        </article>
      </div>
    </div>

    <!-- TAB 2: Riwayat Upload Data Tarikan (Labul Style) -->
    <div v-else class="upload-slots-card">
      <div class="ulp-card-head">
        <div>
          <h4>🕘 Riwayat &amp; Log Upload Data Tarikan ({{ filteredHistoryRows.length }})</h4>
          <p>Periode <strong>{{ selectedPeriodLabel }}</strong></p>
        </div>
      </div>

      <div class="history-toolbar-grid">
        <div class="history-field">
          <label for="hist-search" class="history-field-label">CARI FILE / LAYANAN / PENGUNGGAH</label>
          <input
            id="hist-search"
            v-model="historySearch"
            type="search"
            placeholder="Ketik nama file, layanan, atau pengunggah..."
            class="history-field-control"
          />
        </div>

        <div class="history-field">
          <label for="hist-slot" class="history-field-label">LAYANAN</label>
          <select id="hist-slot" v-model="historySlotFilter" class="history-field-control">
            <option value="all">Semua Layanan</option>
            <option v-for="s in UPLOAD_SLOTS" :key="s.key" :value="s.key">{{ s.label }}</option>
          </select>
        </div>

        <div class="history-field">
          <button type="button" class="btn-hist-search" :disabled="loadingHistory" @click="fetchHistory">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round">
              <polyline points="23 4 23 10 17 10"></polyline>
              <path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"></path>
            </svg>
            <span>{{ loadingHistory ? 'Memuat...' : 'Refresh' }}</span>
          </button>
        </div>
      </div>

      <div
        v-if="historyNotice.text"
        class="slot-notice"
        :class="historyNotice.type === 'success' ? 'is-success' : 'is-error'"
      >
        {{ historyNotice.text }}
      </div>

      <div v-if="loadingHistory && historyRows.length === 0" class="ulp-loading">
        Memuat riwayat upload data tarikan...
      </div>
      <div v-else-if="filteredHistoryRows.length === 0" class="empty-history">
        Belum ada riwayat upload data tarikan untuk filter periode {{ selectedPeriodLabel }}.
      </div>
      <div v-else class="ulp-table-scroll">
        <table class="ulp-table">
          <thead>
            <tr>
              <th class="th-left">Waktu Upload</th>
              <th>Periode</th>
              <th class="th-left">Dokumen &amp; File Asli</th>
              <th>Hasil</th>
              <th class="th-left">Pengunggah</th>
              <th class="th-right">Aksi</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="row in filteredHistoryRows" :key="row.id">
              <td class="td-left">
                <div class="ua-time">{{ formatDateTime(row.created_at) }}</div>
              </td>
              <td>
                <span class="ua-period-badge">{{ selectedPeriodLabel }}</span>
                <div class="ua-sub-site">{{ slotLabelByKey(row.slot_key) }}</div>
              </td>
              <td class="td-left">
                <div class="ua-top">
                  <span class="ua-type-badge is-file">{{ getExtBadge(row.original_filename) }}</span>
                  <strong>{{ row.original_filename }}</strong>
                </div>
                <div class="ua-meta">Ukuran: {{ formatFileSize(row.file_size) }}</div>
              </td>
              <td>
                <strong class="text-ok">{{ row.matched_count }} Agent</strong>
                <div class="ua-meta" :class="row.unmatched_count > 0 ? 'text-warn' : ''">
                  {{ row.saved_values_count }} nilai &bull; {{ row.unmatched_count }} unmatched
                </div>
              </td>
              <td class="td-left">{{ row.uploaded_by }}</td>
              <td>
                <div class="ua-actions">
                  <button type="button" class="ulp-btn-sm is-primary" @click="openHistoryDetail(row)">
                    👁️ Detail
                  </button>
                  <button
                    v-if="row.can_delete"
                    type="button"
                    class="ulp-btn-sm is-danger"
                    @click="promptDeleteHistory(row)"
                  >
                    🗑️ Hapus
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Popup Detail Riwayat Upload -->
    <div v-if="historyDetailModal.open" class="pa-modal-backdrop" @click.self="closeHistoryDetail">
      <div class="pa-modal-card" role="dialog" aria-modal="true" aria-label="Detail Riwayat Upload PA">
        <div class="pa-modal-head">
          <div>
            <h4>{{ historyDetailModal.row?.original_filename }}</h4>
            <p>
              {{ slotLabelByKey(historyDetailModal.row?.slot_key) }} &bull;
              {{ selectedPeriodLabel }} &bull;
              {{ historyDetailModal.row?.matched_count }} agent ({{ historyDetailModal.row?.saved_values_count }} nilai)
            </p>
          </div>
          <button type="button" class="pa-modal-close" @click="closeHistoryDetail">&times;</button>
        </div>
        <div class="pa-modal-body">
          <div
            v-if="historyDetailModal.row?.summary?.matched_users?.length"
            class="preview-table-wrap"
          >
            <table class="preview-table">
              <thead>
                <tr>
                  <th class="col-no">No</th>
                  <th>Agent (Akun)</th>
                  <th>Sheet Sumber</th>
                  <template v-if="historyDetailModal.row?.slot_key === 'digilive'">
                    <th class="num">Ticket (Handling)</th>
                    <th class="num">ART (detik)</th>
                  </template>
                  <template v-else>
                    <th class="num">Auxiliary</th>
                    <th class="num">Target Handling</th>
                    <th class="num">Handling</th>
                    <th class="num">Read-Time</th>
                  </template>
                  <th class="num">Nilai Antara</th>
                  <th class="num">Batas Bawah</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="(u, idx) in historyDetailModal.row.summary.matched_users" :key="u.user_id">
                  <td class="col-no">{{ idx + 1 }}</td>
                  <td class="col-agent"><strong>{{ u.name }}</strong></td>
                  <td><span class="sheet-badge">{{ u.source_sheet || '-' }}</span></td>
                  <template v-if="historyDetailModal.row?.slot_key === 'digilive'">
                    <td class="num">{{ u.total_handling ?? '-' }}</td>
                    <td class="num">{{ u.art_chat ?? '-' }}</td>
                  </template>
                  <template v-else>
                    <td class="num">{{ u.auxiliary !== null && u.auxiliary !== undefined ? `${u.auxiliary}%` : '-' }}</td>
                    <td class="num">{{ u.target_handling ?? '-' }}</td>
                    <td class="num">{{ u.total_handling ?? '-' }}</td>
                    <td class="num">{{ u.read_time ?? '-' }}</td>
                  </template>
                  <td class="num">
                    <span v-if="u.nilai_antara !== null" class="score-pill score-antara">
                      {{ Number(u.nilai_antara).toFixed(2) }}%
                    </span>
                    <span v-else>-</span>
                  </td>
                  <td class="num">
                    <span
                      v-if="u.nilai_batas_bawah !== null"
                      class="score-pill"
                      :class="Number(u.nilai_batas_bawah) >= 85 ? 'score-pass' : 'score-warn'"
                    >
                      {{ Number(u.nilai_batas_bawah).toFixed(2) }}%
                    </span>
                    <span v-else>-</span>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
          <div v-else class="empty-history">
            Tidak ada rincian agent tersimpan pada log ini.
          </div>
          <div
            v-if="historyDetailModal.row?.summary?.unmatched_names?.length"
            class="unmatched-note"
          >
            <strong>Tidak ditemukan di master akun:</strong>
            {{ historyDetailModal.row.summary.unmatched_names.map((x) => x.name).join(', ') }}
          </div>
        </div>
        <div class="pa-modal-footer">
          <div class="pa-modal-count">
            Diupload oleh <strong>{{ historyDetailModal.row?.uploaded_by }}</strong>
            &bull; {{ formatDateTime(historyDetailModal.row?.created_at) }}
          </div>
          <div class="pa-modal-actions">
            <button type="button" class="btn-outline" @click="closeHistoryDetail">Tutup</button>
          </div>
        </div>
      </div>
    </div>

    <!-- Popup Konfirmasi Hapus Riwayat Upload -->
    <div v-if="deleteModal.open" class="pa-modal-backdrop" @click.self="closeDeleteModal">
      <div class="pa-modal-card pa-modal-confirm" role="dialog" aria-modal="true" aria-label="Konfirmasi Hapus Riwayat Upload">
        <div class="pa-modal-head">
          <div>
            <h4>Konfirmasi Hapus File Upload</h4>
            <p>Tindakan ini akan menghapus riwayat upload beserta data PA yang terkait di Report All PA.</p>
          </div>
          <button type="button" class="pa-modal-close" :disabled="deleteModal.loading" @click="closeDeleteModal">&times;</button>
        </div>
        <div class="pa-modal-body">
          <div class="confirm-text">
            Apakah Anda yakin ingin menghapus riwayat upload
            <strong>{{ deleteModal.row?.original_filename }}</strong>
            ({{ slotLabelByKey(deleteModal.row?.slot_key) }} &bull; {{ selectedPeriodLabel }})?
          </div>
          <div v-if="deleteModal.error" class="slot-notice is-error">
            {{ deleteModal.error }}
          </div>
        </div>
        <div class="pa-modal-footer">
          <div class="pa-modal-actions">
            <button type="button" class="btn-outline" :disabled="deleteModal.loading" @click="closeDeleteModal">
              Batal
            </button>
            <button type="button" class="btn-danger-solid" :disabled="deleteModal.loading" @click="confirmDeleteHistory">
              {{ deleteModal.loading ? 'Menghapus...' : 'Ya, Hapus' }}
            </button>
          </div>
        </div>
      </div>
    </div>

    <!-- Popup Konfirmasi Preview Tabel Upload -->
    <div v-if="previewModal.open" class="pa-modal-backdrop" @click.self="closePreviewModal">
      <div class="pa-modal-card" role="dialog" aria-modal="true" aria-label="Konfirmasi Data Upload PA">
        <div class="pa-modal-body">
          <div
            v-if="previewModal.data?.has_service_mismatch"
            class="slot-notice is-error"
          >
            terdapat data yang tidak sesuai dengan layanan upload
          </div>
          <div
            v-if="previewModal.data?.has_duplicates"
            class="slot-notice is-error"
          >
            terdapat nilai yang sama pada agent dibulan ini, hapus data sebelumnya
          </div>

          <div
            v-if="previewModal.data?.summary?.matched_users?.length"
            class="preview-table-wrap"
          >
            <table class="preview-table">
              <thead>
                <tr>
                  <th class="col-no">No</th>
                  <th>Agent (Akun)</th>
                  <th>Sheet Sumber</th>
                  <template v-if="previewModal.slot?.key === 'digilive'">
                    <th class="num">Ticket (Handling)</th>
                    <th class="num">ART (detik)</th>
                  </template>
                  <template v-else>
                    <th class="num">Auxiliary</th>
                    <th class="num">Target Handling</th>
                    <th class="num">Handling</th>
                    <th class="num">Read-Time</th>
                  </template>
                  <th class="num">Nilai Antara</th>
                  <th class="num">Batas Bawah</th>
                </tr>
              </thead>
              <tbody>
                <tr
                  v-for="(u, idx) in previewModal.data.summary.matched_users"
                  :key="u.user_id"
                  :class="{ 'is-duplicate-row': u.is_duplicate || u.is_service_mismatch }"
                >
                  <td class="col-no">{{ idx + 1 }}</td>
                  <td class="col-agent">
                    <strong>{{ u.name }}</strong>
                    <span
                      v-if="u.is_service_mismatch"
                      class="dup-badge"
                      :title="`Layanan di aplikasi: ${u.layanan || '-'}`"
                    >
                      Beda layanan ({{ u.layanan || '-' }})
                    </span>
                    <span v-else-if="u.is_duplicate" class="dup-badge">Nilai sama</span>
                  </td>
                  <td><span class="sheet-badge">{{ u.source_sheet || '-' }}</span></td>
                  <template v-if="previewModal.slot?.key === 'digilive'">
                    <td class="num">{{ u.total_handling ?? '-' }}</td>
                    <td class="num">{{ u.art_chat ?? '-' }}</td>
                  </template>
                  <template v-else>
                    <td class="num">{{ u.auxiliary !== null && u.auxiliary !== undefined ? `${u.auxiliary}%` : '-' }}</td>
                    <td class="num">{{ u.target_handling ?? '-' }}</td>
                    <td class="num">{{ u.total_handling ?? '-' }}</td>
                    <td class="num">{{ u.read_time ?? '-' }}</td>
                  </template>
                  <td class="num">
                    <span v-if="u.nilai_antara !== null" class="score-pill score-antara">
                      {{ Number(u.nilai_antara).toFixed(2) }}%
                    </span>
                    <span v-else>-</span>
                  </td>
                  <td class="num">
                    <span
                      v-if="u.nilai_batas_bawah !== null"
                      class="score-pill"
                      :class="Number(u.nilai_batas_bawah) >= 85 ? 'score-pass' : 'score-warn'"
                    >
                      {{ Number(u.nilai_batas_bawah).toFixed(2) }}%
                    </span>
                    <span v-else>-</span>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
          <div v-else class="empty-history">
            Tidak ada baris agent yang cocok dengan master akun untuk diunggah.
          </div>

          <div
            v-if="previewModal.data?.summary?.unmatched_names?.length"
            class="unmatched-note"
          >
            <strong>Tidak ditemukan di master akun:</strong>
            {{ previewModal.data.summary.unmatched_names.map((x) => x.name).join(', ') }}
          </div>

          <div v-if="previewModal.error" class="slot-notice is-error">
            {{ previewModal.error }}
          </div>
        </div>

        <div class="pa-modal-footer">
          <div class="pa-modal-count" v-if="previewModal.data?.summary?.matched_users?.length">
            Total <strong>{{ previewModal.data.summary.matched_users.length }}</strong> agent
            <span v-if="previewModal.data?.saved_values_count">
              &bull; <strong>{{ previewModal.data.saved_values_count }}</strong> nilai indikator
            </span>
          </div>
          <div class="pa-modal-actions">
            <button
              type="button"
              class="btn-outline"
              :disabled="confirmingUpload"
              @click="closePreviewModal"
            >
              Batal
            </button>
            <button
              type="button"
              class="btn-primary"
              :disabled="confirmingUpload || !previewModal.data?.summary?.matched_users?.length || previewModal.data?.has_duplicates || previewModal.data?.has_service_mismatch"
              @click="confirmUpload"
            >
              {{ confirmingUpload ? 'Mengunggah...' : 'Upload' }}
            </button>
          </div>
        </div>
      </div>
    </div>
  </section>
</template>

<style scoped>
.upload-pa-page {
  display: flex;
  flex-direction: column;
  gap: 18px;
  width: 100%;
  max-width: 100%;
  box-sizing: border-box;
}

.upload-pa-header {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-end;
  justify-content: space-between;
  gap: 14px;
}

.upload-pa-header-left {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.upload-pa-badges {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}

.badge-pill {
  display: inline-flex;
  align-items: center;
  padding: 4px 10px;
  border-radius: 999px;
  font-size: 0.72rem;
  font-weight: 700;
  letter-spacing: 0.03em;
}

.badge-primary { background: #eff6ff; color: #1d4ed8; border: 1px solid #bfdbfe; }
.badge-neutral { background: #f1f5f9; color: #334155; border: 1px solid #e2e8f0; }
.badge-role { background: #ecfdf5; color: #047857; border: 1px solid #a7f3d0; }

.page-title {
  margin: 0;
  font-size: 1.5rem;
  font-weight: 800;
  color: #0f172a;
}

.page-desc {
  margin: 0;
  color: #64748b;
  font-size: 0.9rem;
}

.period-pill-bar {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  padding: 6px;
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 12px;
  box-shadow: 0 1px 2px rgba(15, 23, 42, 0.04);
  flex-shrink: 0;
}

.filter-select {
  height: 36px;
  width: auto !important;
  padding: 0 12px;
  border: 1px solid #cbd5e1;
  border-radius: 8px;
  background: #f8fafc;
  color: #0f172a;
  font-size: 0.84rem;
  font-weight: 600;
  outline: none;
  flex-shrink: 0;
}

.filter-month { min-width: 138px; }
.filter-year { min-width: 88px; }

.filter-select:focus {
  border-color: #2563eb;
  background: #ffffff;
  box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.12);
}

.upload-slots-card {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 14px;
  padding: 20px;
  display: flex;
  flex-direction: column;
  gap: 16px;
}

.card-title {
  margin: 0;
  font-size: 1.05rem;
  font-weight: 800;
  color: #0f172a;
}

.card-sub {
  margin: 2px 0 0;
  font-size: 0.82rem;
  color: #64748b;
}

.hidden-input { display: none; }

.slots-stack {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.upload-slot-row {
  display: grid;
  grid-template-columns: minmax(220px, 1.15fr) minmax(240px, 1.35fr) auto;
  align-items: center;
  gap: 16px;
  padding: 16px 18px;
  border: 1px solid #e2e8f0;
  border-left: 4px solid #cbd5e1;
  border-radius: 12px;
  background: #f8fafc;
  transition: border-color 0.15s ease, background 0.15s ease, box-shadow 0.15s ease;
}

.upload-slot-row:hover {
  background: #ffffff;
  box-shadow: 0 4px 12px rgba(15, 23, 42, 0.05);
}

.upload-slot-row.is-dragging {
  background: #eff6ff;
  border-color: #2563eb;
}

.upload-slot-row.has-file {
  background: #ffffff;
}

.slot-inbound { border-left-color: #059669; }
.slot-outbound { border-left-color: #d97706; }
.slot-back_office { border-left-color: #2563eb; }
.slot-email { border-left-color: #7c3aed; }
.slot-digilive { border-left-color: #0891b2; }
.slot-qa { border-left-color: #e11d48; }
.slot-kepatuhan { border-left-color: #0f766e; }

.slot-left {
  display: flex;
  align-items: center;
  gap: 12px;
  min-width: 0;
}

.slot-index {
  width: 32px;
  height: 32px;
  border-radius: 9px;
  background: #e2e8f0;
  color: #1e293b;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 0.85rem;
  font-weight: 800;
  flex-shrink: 0;
}

.slot-inbound .slot-index { background: #d1fae5; color: #065f46; }
.slot-outbound .slot-index { background: #fef3c7; color: #92400e; }
.slot-back_office .slot-index { background: #dbeafe; color: #1e40af; }
.slot-email .slot-index { background: #ede9fe; color: #5b21b6; }
.slot-digilive .slot-index { background: #cffafe; color: #155e75; }
.slot-qa .slot-index { background: #ffe4e6; color: #9f1239; }
.slot-kepatuhan .slot-index { background: #ccfbf1; color: #115e59; }

.slot-meta {
  min-width: 0;
}

.slot-title {
  margin: 0;
  font-size: 0.96rem;
  font-weight: 800;
  color: #0f172a;
}

.slot-desc {
  margin: 2px 0 0;
  font-size: 0.76rem;
  color: #64748b;
  line-height: 1.35;
}

.slot-center {
  min-width: 0;
}

.slot-drop-btn {
  width: 100%;
  height: 44px;
  padding: 0 14px;
  border: 1.5px dashed #cbd5e1;
  border-radius: 9px;
  background: #ffffff;
  color: #475569;
  font-size: 0.8rem;
  font-weight: 600;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 8px;
  cursor: pointer;
  transition: border-color 0.15s ease, color 0.15s ease, background 0.15s ease;
}

.slot-drop-btn:hover {
  border-color: #2563eb;
  color: #1d4ed8;
  background: #eff6ff;
}

.slot-file-info {
  height: 44px;
  padding: 0 12px;
  border: 1px solid #bfdbfe;
  border-radius: 9px;
  background: #eff6ff;
  display: flex;
  align-items: center;
  gap: 10px;
  min-width: 0;
}

.file-svg {
  color: #2563eb;
  flex-shrink: 0;
}

.slot-file-text {
  display: flex;
  flex-direction: column;
  min-width: 0;
  flex: 1;
}

.slot-file-name {
  font-size: 0.82rem;
  color: #0f172a;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.slot-file-size {
  font-size: 0.71rem;
  color: #64748b;
}

.slot-actions {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  flex-shrink: 0;
}

.btn-primary,
.btn-outline {
  height: 38px;
  padding: 0 14px;
  border-radius: 8px;
  font-size: 0.82rem;
  font-weight: 700;
  cursor: pointer;
  white-space: nowrap;
  width: auto !important;
}

.btn-primary {
  border: none;
  background: #2563eb;
  color: #ffffff;
}

.btn-primary:hover:not(:disabled) { background: #1d4ed8; }
.btn-primary:disabled { background: #94a3b8; opacity: 0.7; cursor: not-allowed; }

.btn-outline {
  border: 1px solid #cbd5e1;
  background: #ffffff;
  color: #334155;
}

.btn-outline:hover { background: #f1f5f9; }

.slot-notice {
  grid-column: 1 / -1;
  padding: 10px 12px;
  border-radius: 8px;
  background: #eff6ff;
  border: 1px solid #bfdbfe;
  color: #1e40af;
  font-size: 0.8rem;
  font-weight: 600;
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.slot-notice.is-success {
  background: #ecfdf5;
  border-color: #a7f3d0;
  color: #065f46;
}

.slot-notice.is-error {
  background: #fef2f2;
  border-color: #fecaca;
  color: #991b1b;
}

.import-summary-wrap,
.history-table-wrap {
  overflow-x: auto;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  background: #ffffff;
}

.import-summary-table,
.history-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 0.78rem;
  color: #0f172a;
}

.import-summary-table th,
.import-summary-table td,
.history-table th,
.history-table td {
  padding: 8px 10px;
  border-bottom: 1px solid #e2e8f0;
  text-align: left;
  white-space: nowrap;
}

.import-summary-table th,
.history-table th {
  background: #f8fafc;
  color: #475569;
  font-weight: 700;
  font-size: 0.73rem;
}

.import-summary-table tr:last-child td,
.history-table tr:last-child td {
  border-bottom: none;
}

.num {
  text-align: right !important;
  font-variant-numeric: tabular-nums;
}

.unmatched-note {
  font-size: 0.76rem;
  font-weight: 500;
  color: #92400e;
  background: #fffbeb;
  border: 1px solid #fde68a;
  padding: 6px 10px;
  border-radius: 6px;
}

.history-slot-pill {
  display: inline-flex;
  align-items: center;
  padding: 2px 8px;
  border-radius: 999px;
  background: #eff6ff;
  color: #1d4ed8;
  font-weight: 700;
  font-size: 0.72rem;
}

.history-file {
  max-width: 280px;
  overflow: hidden;
  text-overflow: ellipsis;
}

.text-ok { color: #059669; }
.text-warn { color: #b45309; font-weight: 700; }

.pa-modal-backdrop {
  position: fixed;
  inset: 0;
  z-index: 1200;
  background: rgba(15, 23, 42, 0.48);
  backdrop-filter: blur(3px);
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 20px;
}

.pa-modal-card {
  width: min(1160px, 95vw);
  max-height: 86vh;
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 16px;
  box-shadow: 0 28px 60px rgba(15, 23, 42, 0.24);
  display: flex;
  flex-direction: column;
  overflow: hidden;
}

.pa-modal-body {
  padding: 20px 22px;
  display: flex;
  flex-direction: column;
  gap: 12px;
  min-height: 0;
  flex: 1;
}

.preview-table-wrap {
  max-height: min(56vh, 460px);
  overflow-y: auto;
  overflow-x: auto;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
  background: #ffffff;
}

.preview-table-wrap::-webkit-scrollbar {
  width: 8px;
  height: 8px;
}

.preview-table-wrap::-webkit-scrollbar-track {
  background: #f1f5f9;
  border-radius: 999px;
}

.preview-table-wrap::-webkit-scrollbar-thumb {
  background: #cbd5e1;
  border-radius: 999px;
}

.preview-table-wrap::-webkit-scrollbar-thumb:hover {
  background: #94a3b8;
}

.preview-table {
  width: 100%;
  border-collapse: separate;
  border-spacing: 0;
  font-size: 0.84rem;
  color: #0f172a;
}

.preview-table thead th {
  position: sticky;
  top: 0;
  z-index: 2;
  background: #f1f5f9;
  color: #334155;
  font-weight: 700;
  font-size: 0.74rem;
  text-transform: uppercase;
  letter-spacing: 0.03em;
  padding: 11px 14px;
  border-bottom: 1px solid #cbd5e1;
  text-align: left;
  white-space: nowrap;
}

.preview-table tbody td {
  padding: 11px 14px;
  border-bottom: 1px solid #f1f5f9;
  vertical-align: middle;
  white-space: nowrap;
}

.preview-table tbody tr:nth-child(even) td {
  background: #f8fafc;
}

.preview-table tbody tr:hover td {
  background: #eff6ff;
}

.preview-table tbody tr:last-child td {
  border-bottom: none;
}

.preview-table tbody tr.is-duplicate-row td {
  background: #fee2e2 !important;
  color: #991b1b;
  border-bottom-color: #fecaca;
}

.preview-table tbody tr.is-duplicate-row:hover td {
  background: #fecaca !important;
}

.dup-badge {
  display: inline-flex;
  align-items: center;
  margin-left: 8px;
  padding: 2px 7px;
  border-radius: 999px;
  background: #dc2626;
  color: #ffffff;
  font-size: 0.66rem;
  font-weight: 700;
  vertical-align: middle;
}

.col-no {
  width: 48px;
  text-align: center !important;
  color: #64748b;
  font-variant-numeric: tabular-nums;
}

.col-agent {
  white-space: normal !important;
  min-width: 210px;
}

.sheet-badge {
  display: inline-flex;
  align-items: center;
  padding: 3px 9px;
  border-radius: 6px;
  background: #f1f5f9;
  color: #334155;
  font-size: 0.74rem;
  font-weight: 600;
}

.score-pill {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 68px;
  padding: 3px 9px;
  border-radius: 999px;
  font-size: 0.78rem;
  font-weight: 700;
  font-variant-numeric: tabular-nums;
}

.score-antara {
  background: #eff6ff;
  color: #1d4ed8;
}

.score-pass {
  background: #ecfdf5;
  color: #047857;
}

.score-warn {
  background: #fffbeb;
  color: #b45309;
}

.pa-modal-footer {
  padding: 14px 22px;
  border-top: 1px solid #e2e8f0;
  background: #f8fafc;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
}

.pa-modal-count {
  font-size: 0.82rem;
  color: #475569;
}

.pa-modal-actions {
  display: inline-flex;
  align-items: center;
  gap: 10px;
  margin-left: auto;
}

.pa-modal-head {
  padding: 14px 20px;
  border-bottom: 1px solid #e2e8f0;
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 12px;
  background: #f8fafc;
}

.pa-modal-head h4 {
  margin: 0;
  font-size: 0.96rem;
  font-weight: 800;
  color: #0f172a;
}

.pa-modal-head p {
  margin: 3px 0 0;
  font-size: 0.78rem;
  color: #64748b;
}

.pa-modal-close {
  border: none;
  background: transparent;
  color: #64748b;
  font-size: 1.4rem;
  line-height: 1;
  cursor: pointer;
  padding: 0 4px;
}

.pa-modal-close:hover { color: #0f172a; }

/* Labul-style Sub-tabs & Riwayat Table */
.ulp-subtab-bar {
  display: inline-flex;
  flex-wrap: wrap;
  background: #f1f5f9;
  padding: 4px;
  border-radius: 10px;
  gap: 4px;
  width: fit-content;
}

.ulp-subtab-btn {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 8px 14px;
  border-radius: 8px;
  border: none;
  background: transparent;
  color: #475569;
  font-size: 0.8rem;
  font-weight: 700;
  cursor: pointer;
}

.ulp-subtab-btn.active {
  background: #ffffff;
  color: #1d4ed8;
  box-shadow: 0 1px 3px rgba(15, 23, 42, 0.12);
}

.ulp-subtab-count {
  padding: 1px 7px;
  border-radius: 999px;
  font-size: 0.68rem;
  background: #dbeafe;
  color: #1e40af;
}

.ulp-card-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 12px;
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

.ulp-filter-bar {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
}

.ulp-search-sm,
.ulp-input-sm {
  height: 34px;
  padding: 0 10px;
  border: 1px solid #cbd5e1;
  border-radius: 8px;
  background: #ffffff;
  color: #0f172a;
  font-size: 0.78rem;
  outline: none;
}

.ulp-search-sm { min-width: 220px; }

.ulp-search-sm:focus,
.ulp-input-sm:focus {
  border-color: #2563eb;
  box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.1);
}

.ulp-table-scroll {
  max-height: 460px;
  overflow: auto;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
  background: #ffffff;
}

.ulp-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 0.8rem;
  color: #0f172a;
}

.ulp-table th,
.ulp-table td {
  padding: 9px 11px;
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
  font-size: 0.75rem;
}

.ulp-table th.th-left,
.ulp-table td.td-left {
  text-align: left;
  white-space: normal;
}

.ulp-table th.th-right {
  text-align: right;
}

.ulp-table tbody tr:hover {
  background: #f8fafc;
}

.ua-time {
  font-size: 0.76rem;
  font-weight: 700;
  color: #334155;
  white-space: nowrap;
}

.ua-period-badge {
  display: inline-block;
  padding: 2px 8px;
  border-radius: 999px;
  background: #1d4ed8;
  color: #ffffff;
  font-size: 0.68rem;
  font-weight: 800;
}

.ua-sub-site {
  font-size: 0.68rem;
  font-weight: 700;
  color: #6366f1;
  margin-top: 3px;
}

.ua-top {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px;
  font-size: 0.82rem;
  color: #0f172a;
}

.ua-type-badge {
  padding: 2px 7px;
  border-radius: 6px;
  font-size: 0.66rem;
  font-weight: 800;
}

.ua-type-badge.is-file {
  background: #dbeafe;
  color: #1e40af;
}

.ua-meta {
  font-size: 0.73rem;
  color: #64748b;
  margin-top: 2px;
}

.ua-actions {
  display: flex;
  justify-content: flex-end;
  gap: 6px;
}

.ulp-btn-sm {
  height: 32px;
  padding: 0 10px;
  border-radius: 8px;
  border: 1px solid #cbd5e1;
  background: #ffffff;
  color: #1e293b;
  font-size: 0.74rem;
  font-weight: 700;
  cursor: pointer;
  white-space: nowrap;
}

.ulp-btn-sm.is-primary {
  border-color: #bfdbfe;
  background: #eff6ff;
  color: #1d4ed8;
}

.ulp-btn-sm.is-danger {
  border-color: #fecaca;
  background: #fef2f2;
  color: #b91c1c;
}

.ulp-btn-sm.is-danger:hover {
  background: #fee2e2;
}

/* Search Toolbar ala Setting PA */
.history-toolbar-grid {
  display: grid;
  grid-template-columns: minmax(220px, 1.8fr) minmax(180px, 1fr) auto;
  gap: 14px;
  align-items: end;
  padding: 14px 16px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 12px;
}

.history-field {
  display: flex;
  flex-direction: column;
  gap: 6px;
  min-width: 0;
}

.history-field-label {
  font-size: 0.72rem;
  font-weight: 800;
  letter-spacing: 0.04em;
  color: #475569;
}

.history-field-control {
  height: 40px;
  width: 100%;
  box-sizing: border-box;
  padding: 0 12px;
  border: 1px solid #cbd5e1;
  border-radius: 9px;
  background: #ffffff;
  color: #0f172a;
  font-size: 0.85rem;
  font-weight: 600;
  outline: none;
}

.history-field-control:focus {
  border-color: #2563eb;
  box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.12);
}

.btn-hist-search {
  height: 40px;
  padding: 0 18px;
  border: none;
  border-radius: 9px;
  background: #2563eb;
  color: #ffffff;
  font-size: 0.84rem;
  font-weight: 700;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 7px;
  cursor: pointer;
  white-space: nowrap;
  width: auto !important;
}

.btn-hist-search:hover:not(:disabled) {
  background: #1d4ed8;
}

.btn-hist-search:disabled {
  opacity: 0.7;
  cursor: not-allowed;
}

.pa-modal-confirm {
  max-width: 500px;
}

.confirm-text {
  font-size: 0.9rem;
  color: #334155;
  line-height: 1.5;
}

.btn-danger-solid {
  height: 38px;
  padding: 0 16px;
  border: none;
  border-radius: 8px;
  background: #dc2626;
  color: #ffffff;
  font-size: 0.82rem;
  font-weight: 700;
  cursor: pointer;
  white-space: nowrap;
  width: auto !important;
}

.btn-danger-solid:hover:not(:disabled) {
  background: #b91c1c;
}

.btn-danger-solid:disabled {
  opacity: 0.7;
  cursor: not-allowed;
}

@media (max-width: 780px) {
  .history-toolbar-grid {
    grid-template-columns: 1fr;
  }
}

.ulp-loading {
  padding: 24px 16px;
  text-align: center;
  font-size: 0.84rem;
  color: #64748b;
}

.empty-history {
  border: 1px dashed #cbd5e1;
  border-radius: 10px;
  background: #f8fafc;
  padding: 26px 16px;
  text-align: center;
  font-size: 0.86rem;
  color: #64748b;
}

@media (max-width: 960px) {
  .upload-slot-row {
    grid-template-columns: 1fr;
    gap: 12px;
  }
  .slot-actions {
    justify-content: flex-end;
  }
}
</style>
