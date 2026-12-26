<script setup>
import { ref, computed } from 'vue';
import { useAuthStore } from '../stores/auth';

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

const draggingKey = ref('');
const noticeMap = ref({});
const inputRefs = {};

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
}

function handleDrop(key, event) {
  draggingKey.value = '';
  const file = event.dataTransfer?.files?.[0];
  if (!file) return;
  slotFiles.value = { ...slotFiles.value, [key]: file };
  noticeMap.value = { ...noticeMap.value, [key]: '' };
}

function clearFile(key) {
  slotFiles.value = { ...slotFiles.value, [key]: null };
  noticeMap.value = { ...noticeMap.value, [key]: '' };
  if (inputRefs[key]) inputRefs[key].value = '';
}

function submitSlot(slot) {
  const file = slotFiles.value[slot.key];
  if (!file) return;
  noticeMap.value = {
    ...noticeMap.value,
    [slot.key]: `File "${file.name}" (${slot.label}) periode ${selectedPeriodLabel.value} siap diproses. Parser upload backend belum dihubungkan.`,
  };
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

    <!-- Container 6 Slot Upload per Layanan -->
    <div class="upload-slots-card">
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
              :disabled="!slotFiles[slot.key]"
              @click="submitSlot(slot)"
            >
              Upload
            </button>
          </div>

          <div v-if="noticeMap[slot.key]" class="slot-notice">
            {{ noticeMap[slot.key] }}
          </div>
        </article>
      </div>
    </div>

    <!-- Riwayat Upload Card -->
    <div class="upload-slots-card">
      <div class="slots-card-head">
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
  padding: 9px 12px;
  border-radius: 8px;
  background: #eff6ff;
  border: 1px solid #bfdbfe;
  color: #1e40af;
  font-size: 0.8rem;
  font-weight: 600;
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
