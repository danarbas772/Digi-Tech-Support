<script setup>
import { computed, onMounted, ref } from 'vue';
import api from '../services/api';
import ActionDialogModal from './ActionDialogModal.vue';

const props = defineProps({
  layanans: {
    type: Array,
    default: () => [],
  },
  submissionPeriod: {
    type: Object,
    default: () => ({ year: new Date().getFullYear(), month: new Date().getMonth() + 1 }),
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

const successMsg = ref('');
const errorMsg = ref('');
const schedules = ref([]);

const filterTahun = ref('');
const filterBulan = ref('');
const filterLayanan = ref('');
const filterSearch = ref('');

const yearOptions = computed(() => {
  return Array.from(new Set([nowYear - 1, nowYear, Number(props.submissionPeriod?.year) || nowYear, nowYear + 1])).sort((a, b) => a - b);
});

function formatFileSize(bytes) {
  const num = Number(bytes) || 0;
  if (num < 1024) return `${num} B`;
  if (num < 1024 * 1024) return `${(num / 1024).toFixed(1)} KB`;
  return `${(num / (1024 * 1024)).toFixed(2)} MB`;
}

function getFileExtBadge(filename) {
  const ext = (filename || '').split('.').pop()?.toUpperCase() || 'FILE';
  return ext;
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

function onFileChange(e) {
  const f = e.target.files?.[0] || null;
  selectedFile.value = f;
  errorMsg.value = '';
}

function clearFile() {
  selectedFile.value = null;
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

    const { data } = await api.post('/cuti/final-schedules', fd, {
      headers: { 'Content-Type': 'multipart/form-data' },
    });

    successMsg.value = data?.message || 'Jadwal Final berhasil diunggah.';
    form.value.title = '';
    form.value.notes = '';
    clearFile();
    await fetchSchedules();
    emit('uploaded', data?.data || null);
  } catch (err) {
    console.error('Upload final schedule failed:', err);
    errorMsg.value = err.response?.data?.message || 'Gagal mengunggah Jadwal Final.';
  } finally {
    uploading.value = false;
  }
}

async function downloadFile(item) {
  downloadingId.value = item.id;
  errorMsg.value = '';
  try {
    const response = await api.get(`/cuti/final-schedules/${item.id}/file`, {
      responseType: 'blob',
    });
    const contentType = response.headers['content-type'] || item.mime_type || 'application/octet-stream';
    const blob = new Blob([response.data], { type: contentType });
    const url = window.URL.createObjectURL(blob);

    const filename = item.original_filename || `jadwal-final-${item.tahun}-${item.bulan}.xlsx`;
    const isPreviewable = contentType.includes('pdf') || contentType.startsWith('image/');

    if (isPreviewable) {
      window.open(url, '_blank', 'noopener');
      setTimeout(() => window.URL.revokeObjectURL(url), 60000);
    } else {
      const a = document.createElement('a');
      a.href = url;
      a.download = filename;
      document.body.appendChild(a);
      a.click();
      a.remove();
      window.URL.revokeObjectURL(url);
    }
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
});
</script>

<template>
  <div class="uf-wrap">
    <!-- Alerts -->
    <div v-if="successMsg" class="uf-alert uf-alert-success">
      <span>✓ {{ successMsg }}</span>
      <button type="button" class="uf-alert-x" @click="successMsg = ''">&times;</button>
    </div>
    <div v-if="errorMsg" class="uf-alert uf-alert-error">
      <span>⚠ {{ errorMsg }}</span>
      <button type="button" class="uf-alert-x" @click="errorMsg = ''">&times;</button>
    </div>

    <!-- Card 1: Form Upload Jadwal Final -->
    <div class="uf-card">
      <div class="uf-card-head">
        <div>
          <h3 class="uf-title">📤 Upload Jadwal Final</h3>
          <p class="uf-desc">
            Unggah file jadwal final resmi (.xlsx, .xls, .csv, .pdf, atau gambar) yang telah disahkan Desk Control / Manajemen.
          </p>
        </div>
      </div>

      <form @submit.prevent="submitUpload" class="uf-form-grid">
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
            <option value="">Semua Layanan (ALL LAYANAN)</option>
            <option v-for="lay in layanans" :key="'ul-' + lay" :value="lay">{{ lay }}</option>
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
              Pilih atau letakkan file jadwal final di sini...
            </div>
          </div>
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
          <button type="submit" class="uf-btn-primary" :disabled="uploading">
            {{ uploading ? 'Mengunggah...' : '⬆️ Upload & Simpan Jadwal Final' }}
          </button>
        </div>
      </form>
    </div>

    <!-- Card 2: Daftar Jadwal Final Terunggah -->
    <div class="uf-card">
      <div class="uf-card-head uf-head-wrap">
        <div>
          <h3 class="uf-title">📁 Arsip Jadwal Final ({{ schedules.length }})</h3>
          <p class="uf-desc">Daftar file jadwal final resmi yang sudah diunggah oleh Desk Control.</p>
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
            <option v-for="lay in layanans" :key="'fl-' + lay" :value="lay">{{ lay }}</option>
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

      <div v-if="loadingList" class="uf-empty">Memuat daftar jadwal final...</div>
      <div v-else-if="schedules.length === 0" class="uf-empty">
        Belum ada file Jadwal Final yang diunggah pada filter ini.
      </div>
      <div v-else class="uf-table-scroll">
        <table class="uf-table">
          <thead>
            <tr>
              <th>PERIODE</th>
              <th>DOKUMEN &amp; FILE</th>
              <th>LAYANAN</th>
              <th>PENGUNGGAH</th>
              <th>CATATAN</th>
              <th class="text-right">AKSI</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="item in schedules" :key="'fs-' + item.id">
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
                <div v-if="item.approved_requests_count > 0" class="uf-sync-meta">
                  ✓ {{ item.approved_requests_count }} jadwal disahkan
                </div>
              </td>
              <td>
                <div class="uf-uploader">{{ item.uploader?.name || 'Desk Control' }}</div>
                <div class="uf-date">{{ formatDateTimeId(item.created_at) }}</div>
              </td>
              <td class="uf-notes-cell">{{ item.notes || '-' }}</td>
              <td class="text-right">
                <div class="uf-row-actions">
                  <button
                    type="button"
                    class="uf-btn-dl"
                    @click="downloadFile(item)"
                    :disabled="downloadingId === item.id"
                  >
                    {{ downloadingId === item.id ? '...' : '⬇ Unduh' }}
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
    <ActionDialogModal
      v-model:open="deleteDialog.open"
      mode="confirm"
      variant="danger"
      title="Hapus Dokumen Jadwal Final"
      message="File dan arsip dokumen jadwal final berikut akan dihapus permanen."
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
.uf-sync-meta {
  margin-top: 3px;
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

@media (max-width: 768px) {
  .uf-form-grid {
    grid-template-columns: 1fr;
  }
  .uf-span-2 {
    grid-column: span 1;
  }
}
</style>
