<script setup>
import { ref, computed } from 'vue';
import { useAuthStore } from '../stores/auth';

const auth = useAuthStore();

const now = new Date();
const selectedMonth = ref(now.getMonth() + 1);
const selectedYear = ref(now.getFullYear());
const selectedFile = ref(null);
const isDragging = ref(false);
const fileInputRef = ref(null);
const noticeMessage = ref('');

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
  const monthName = months.find(m => m.value === Number(selectedMonth.value))?.label || '';
  return `${monthName} ${selectedYear.value}`;
});

const formattedFileSize = computed(() => {
  if (!selectedFile.value) return '';
  const bytes = selectedFile.value.size;
  if (bytes < 1024) return `${bytes} B`;
  if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;
  return `${(bytes / (1024 * 1024)).toFixed(2)} MB`;
});

function pickFile() {
  fileInputRef.value?.click();
}

function handleFileChange(event) {
  const file = event.target.files?.[0];
  if (file) {
    selectedFile.value = file;
    noticeMessage.value = '';
  }
}

function handleDrop(event) {
  isDragging.value = false;
  const file = event.dataTransfer?.files?.[0];
  if (file) {
    selectedFile.value = file;
    noticeMessage.value = '';
  }
}

function clearFile() {
  selectedFile.value = null;
  noticeMessage.value = '';
  if (fileInputRef.value) {
    fileInputRef.value.value = '';
  }
}

function submitPlaceholder() {
  if (!selectedFile.value) return;
  noticeMessage.value = `File "${selectedFile.value.name}" untuk periode ${selectedPeriodLabel.value} sudah siap. Endpoint upload backend belum dihubungkan.`;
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
          Unggah file data tarikan (.xlsx, .xls, atau .csv) untuk kebutuhan Report PA.
        </p>
      </div>

      <div class="upload-pa-filters">
        <select v-model="selectedMonth" class="filter-select" aria-label="Pilih Bulan">
          <option v-for="m in months" :key="m.value" :value="m.value">
            {{ m.label }}
          </option>
        </select>

        <select v-model="selectedYear" class="filter-select" aria-label="Pilih Tahun">
          <option v-for="y in years" :key="y" :value="y">
            {{ y }}
          </option>
        </select>
      </div>
    </div>

    <!-- Upload Card -->
    <div class="content-card">
      <div class="content-card-head">
        <div>
          <h3 class="card-title">Pilih File Data Tarikan</h3>
          <p class="card-sub">Periode target: {{ selectedPeriodLabel }}</p>
        </div>
      </div>

      <div
        class="dropzone"
        :class="{ 'is-dragging': isDragging, 'has-file': !!selectedFile }"
        @dragover.prevent="isDragging = true"
        @dragleave.prevent="isDragging = false"
        @drop.prevent="handleDrop"
        @click="!selectedFile && pickFile()"
      >
        <input
          ref="fileInputRef"
          type="file"
          accept=".xlsx,.xls,.csv"
          class="hidden-input"
          @change="handleFileChange"
        />

        <template v-if="!selectedFile">
          <div class="dropzone-icon">
            <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
              <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path>
              <polyline points="17 8 12 3 7 8"></polyline>
              <line x1="12" y1="3" x2="12" y2="15"></line>
            </svg>
          </div>
          <p class="dropzone-title">Klik atau seret file ke sini</p>
          <p class="dropzone-sub">Format didukung: <strong>.xlsx</strong>, <strong>.xls</strong>, <strong>.csv</strong></p>
        </template>

        <template v-else>
          <div class="file-preview">
            <div class="file-icon">
              <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                <polyline points="14 2 14 8 20 8"></polyline>
                <line x1="16" y1="13" x2="8" y2="13"></line>
                <line x1="16" y1="17" x2="8" y2="17"></line>
              </svg>
            </div>
            <div class="file-meta">
              <strong class="file-name">{{ selectedFile.name }}</strong>
              <span class="file-size">{{ formattedFileSize }} • {{ selectedPeriodLabel }}</span>
            </div>
            <button type="button" class="btn-outline" @click.stop="clearFile">Ganti File</button>
          </div>
        </template>
      </div>

      <div v-if="noticeMessage" class="notice-banner">
        {{ noticeMessage }}
      </div>

      <div class="upload-actions">
        <button
          type="button"
          class="btn-primary"
          :disabled="!selectedFile"
          @click="submitPlaceholder"
        >
          Proses Upload Data Tarikan
        </button>
      </div>
    </div>

    <!-- Riwayat Upload Card -->
    <div class="content-card">
      <div class="content-card-head">
        <div>
          <h3 class="card-title">Riwayat Upload Data Tarikan</h3>
          <p class="card-sub">Daftar file yang pernah diunggah untuk periode {{ selectedPeriodLabel }}</p>
        </div>
      </div>

      <div class="empty-history">
        Belum ada riwayat upload data tarikan untuk periode {{ selectedPeriodLabel }}.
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

.badge-primary {
  background: #eff6ff;
  color: #1d4ed8;
  border: 1px solid #bfdbfe;
}

.badge-neutral {
  background: #f1f5f9;
  color: #334155;
  border: 1px solid #e2e8f0;
}

.badge-role {
  background: #ecfdf5;
  color: #047857;
  border: 1px solid #a7f3d0;
}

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

.upload-pa-filters {
  display: flex;
  align-items: center;
  gap: 8px;
}

.filter-select {
  height: 38px;
  padding: 0 12px;
  border: 1px solid #cbd5e1;
  border-radius: 8px;
  background: #ffffff;
  color: #0f172a;
  font-size: 0.85rem;
  outline: none;
}

.filter-select:focus {
  border-color: #2563eb;
  box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.12);
}

.content-card {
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
  font-weight: 700;
  color: #0f172a;
}

.card-sub {
  margin: 2px 0 0;
  font-size: 0.82rem;
  color: #64748b;
}

.hidden-input {
  display: none;
}

.dropzone {
  border: 2px dashed #cbd5e1;
  border-radius: 12px;
  background: #f8fafc;
  padding: 36px 20px;
  text-align: center;
  cursor: pointer;
  transition: border-color 0.15s ease, background 0.15s ease;
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 8px;
}

.dropzone:hover,
.dropzone.is-dragging {
  border-color: #2563eb;
  background: #eff6ff;
}

.dropzone.has-file {
  cursor: default;
  border-style: solid;
  border-color: #bfdbfe;
  background: #f8fafc;
  padding: 20px;
}

.dropzone-icon {
  width: 52px;
  height: 52px;
  border-radius: 14px;
  background: #eff6ff;
  color: #2563eb;
  display: flex;
  align-items: center;
  justify-content: center;
}

.dropzone-title {
  margin: 4px 0 0;
  font-size: 0.96rem;
  font-weight: 700;
  color: #1e293b;
}

.dropzone-sub {
  margin: 0;
  font-size: 0.83rem;
  color: #64748b;
}

.file-preview {
  width: 100%;
  display: flex;
  align-items: center;
  gap: 14px;
  text-align: left;
}

.file-icon {
  width: 44px;
  height: 44px;
  border-radius: 10px;
  background: #eff6ff;
  color: #2563eb;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}

.file-meta {
  display: flex;
  flex-direction: column;
  gap: 2px;
  flex: 1;
  min-width: 0;
}

.file-name {
  font-size: 0.92rem;
  color: #0f172a;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.file-size {
  font-size: 0.8rem;
  color: #64748b;
}

.notice-banner {
  padding: 12px 14px;
  border-radius: 10px;
  background: #eff6ff;
  border: 1px solid #bfdbfe;
  color: #1e40af;
  font-size: 0.85rem;
}

.upload-actions {
  display: flex;
  justify-content: flex-end;
}

.btn-primary {
  height: 40px;
  padding: 0 18px;
  border: none;
  border-radius: 9px;
  background: #2563eb;
  color: #ffffff;
  font-size: 0.88rem;
  font-weight: 700;
  cursor: pointer;
  transition: background 0.15s ease, opacity 0.15s ease;
}

.btn-primary:hover:not(:disabled) {
  background: #1d4ed8;
}

.btn-primary:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}

.btn-outline {
  height: 36px;
  padding: 0 14px;
  border: 1px solid #cbd5e1;
  border-radius: 8px;
  background: #ffffff;
  color: #334155;
  font-size: 0.82rem;
  font-weight: 600;
  cursor: pointer;
  flex-shrink: 0;
}

.btn-outline:hover {
  background: #f1f5f9;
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
</style>
