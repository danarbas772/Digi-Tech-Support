<script setup>
import { ref, computed, onMounted, watch } from 'vue';
import api from '../services/api';
import { useAuthStore } from '../stores/auth';
import PaProfileCards from '../components/PaProfileCards.vue';

const auth = useAuthStore();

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

const now = new Date();
const selectedMonth = ref(now.getMonth() + 1);
const selectedYear = ref(now.getFullYear());
const availablePeriods = ref([]);
const profile = ref(null);
const loading = ref(false);
const errorMsg = ref('');

const years = computed(() => {
  const current = now.getFullYear();
  const list = new Set([current - 1, current, current + 1]);
  availablePeriods.value.forEach(p => {
    if (p?.tahun) list.add(Number(p.tahun));
  });
  return Array.from(list).sort((a, b) => b - a);
});

const selectedPeriodLabel = computed(() => {
  const m = Number(selectedMonth.value || now.getMonth() + 1);
  const y = Number(selectedYear.value || now.getFullYear());
  const monthName = months.find(item => item.value === m)?.label || '';
  return `${monthName} ${y}`;
});

function formatPeriodLabel(tahun, bulan) {
  const monthName = months.find(m => m.value === Number(bulan))?.label || bulan;
  return `${monthName} ${tahun}`;
}

async function fetchMyPa(useExplicitPeriod = false) {
  loading.value = true;
  errorMsg.value = '';
  try {
    const params = {};
    if (useExplicitPeriod && selectedYear.value && selectedMonth.value) {
      params.tahun = selectedYear.value;
      params.bulan = selectedMonth.value;
    }
    const { data } = await api.get('/report-pa/me', { params });
    profile.value = data;
    availablePeriods.value = Array.isArray(data?.available_periods) ? data.available_periods : [];
    if (!useExplicitPeriod && data?.period) {
      selectedYear.value = Number(data.period.tahun);
      selectedMonth.value = Number(data.period.bulan);
    }
  } catch (err) {
    errorMsg.value = err?.response?.data?.message || 'Gagal memuat profil PA Anda.';
  } finally {
    loading.value = false;
  }
}

function selectQuickPeriod(period) {
  selectedYear.value = Number(period.tahun);
  selectedMonth.value = Number(period.bulan);
  fetchMyPa(true);
}

watch([selectedMonth, selectedYear], ([newM, newY], [oldM, oldY]) => {
  if (oldM === null || oldY === null) return;
  if (newM && newY && (newM !== oldM || newY !== oldY)) {
    fetchMyPa(true);
  }
});

onMounted(() => {
  fetchMyPa(true);
});
</script>

<template>
  <section class="report-pa-page">
    <!-- Header -->
    <div class="report-pa-header">
      <div class="report-pa-header-left">
        <div class="report-pa-badges">
          <span class="badge-pill badge-primary">PROFILE PA SAYA</span>
          <span class="badge-pill badge-neutral">Periode: {{ selectedPeriodLabel }}</span>
          <span class="badge-pill badge-role">{{ auth.displayRoleLabel }}</span>
        </div>
        <h2 class="page-title">Report PA</h2>
        <p class="page-desc">
          Ringkasan penilaian PA pribadi Anda berdasarkan kategori <strong>Kedisiplinan</strong>, <strong>Produktivitas</strong>, dan <strong>Kinerja Layanan</strong>.
        </p>
      </div>
    </div>

    <!-- Period Filter Card (Style matching Import File Labul) -->
    <div class="period-filter-card">
      <div class="period-card-grid">
        <div class="period-field">
          <label for="pa-bulan-select" class="period-field-label">BULAN PA <span class="req-star">*</span></label>
          <select id="pa-bulan-select" v-model="selectedMonth" class="period-field-control">
            <option v-for="m in months" :key="m.value" :value="m.value">
              {{ m.label }}
            </option>
          </select>
        </div>

        <div class="period-field">
          <label for="pa-tahun-select" class="period-field-label">TAHUN <span class="req-star">*</span></label>
          <select id="pa-tahun-select" v-model="selectedYear" class="period-field-control">
            <option v-for="y in years" :key="y" :value="y">
              {{ y }}
            </option>
          </select>
        </div>

        <div class="period-field period-field-action">
          <button type="button" class="btn-search" :disabled="loading" @click="fetchMyPa(true)">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round">
              <circle cx="11" cy="11" r="8"></circle>
              <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
            </svg>
            <span>{{ loading ? 'Searching...' : 'Search' }}</span>
          </button>
        </div>
      </div>
    </div>

    <!-- Error State -->
    <div v-if="errorMsg" class="error-banner">
      {{ errorMsg }}
    </div>

    <!-- Loading State -->
    <div v-else-if="loading && !profile" class="loading-box">
      Memuat profil PA Anda...
    </div>

    <!-- Profile PA Cards (Kedisiplinan, Produktivitas, Kinerja Layanan) -->
    <PaProfileCards
      v-else-if="profile"
      :profile="profile"
      :period-label="selectedPeriodLabel"
    />
  </section>
</template>

<style scoped>
.report-pa-page {
  display: flex;
  flex-direction: column;
  gap: 18px;
  width: 100%;
  max-width: 100%;
  box-sizing: border-box;
}

.report-pa-header {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-end;
  justify-content: space-between;
  gap: 14px;
}

.report-pa-header-left {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.report-pa-badges {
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

.period-filter-card {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 14px;
  padding: 16px 18px;
}

.period-card-grid {
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(0, 1fr) auto;
  gap: 14px;
  align-items: end;
}

.period-field {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.period-field-label {
  font-size: 0.72rem;
  font-weight: 800;
  letter-spacing: 0.04em;
  text-transform: uppercase;
  color: #334155;
}

.req-star {
  color: #dc2626;
}

.period-field-control {
  width: 100%;
  height: 40px;
  padding: 0 12px;
  border: 1px solid #cbd5e1;
  border-radius: 9px;
  background: #ffffff;
  color: #0f172a;
  font-size: 0.88rem;
  font-weight: 500;
  outline: none;
  box-sizing: border-box;
}

.period-field-control:focus {
  border-color: #2563eb;
  box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.12);
}

.btn-search {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 6px;
  height: 40px;
  width: auto !important;
  padding: 0 20px;
  border: none;
  border-radius: 9px;
  background: #2563eb;
  color: #ffffff;
  font-size: 0.86rem;
  font-weight: 700;
  cursor: pointer;
  white-space: nowrap;
  flex-shrink: 0;
  transition: background 0.15s ease;
}

.btn-search:hover:not(:disabled) {
  background: #1d4ed8;
}

.btn-search:disabled {
  opacity: 0.65;
  cursor: not-allowed;
}

@media (max-width: 768px) {
  .period-card-grid {
    grid-template-columns: 1fr;
  }
  .btn-search {
    width: 100% !important;
  }
}

.quick-periods {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}

.quick-label {
  font-size: 0.8rem;
  font-weight: 700;
  color: #64748b;
}

.period-chip {
  padding: 5px 12px;
  border-radius: 999px;
  border: 1px solid #cbd5e1;
  background: #ffffff;
  color: #334155;
  font-size: 0.78rem;
  font-weight: 700;
  cursor: pointer;
}

.period-chip.is-active {
  background: #2563eb;
  border-color: #2563eb;
  color: #ffffff;
}

.error-banner {
  padding: 14px 16px;
  border-radius: 10px;
  background: #fef2f2;
  border: 1px solid #fecaca;
  color: #b91c1c;
  font-size: 0.88rem;
  font-weight: 600;
}

.loading-box {
  padding: 40px 20px;
  text-align: center;
  border-radius: 14px;
  background: #ffffff;
  border: 1px solid #e2e8f0;
  color: #64748b;
  font-size: 0.9rem;
}
</style>
