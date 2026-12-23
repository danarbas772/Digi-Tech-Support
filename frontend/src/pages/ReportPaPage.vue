<script setup>
import { ref, computed } from 'vue';
import { useAuthStore } from '../stores/auth';

const auth = useAuthStore();

const now = new Date();
const selectedMonth = ref(now.getMonth() + 1);
const selectedYear = ref(now.getFullYear());
const searchQuery = ref('');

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
</script>

<template>
  <section class="report-pa-page">
    <!-- Header -->
    <div class="report-pa-header">
      <div class="report-pa-header-left">
        <div class="report-pa-badges">
          <span class="badge-pill badge-primary">REPORTING</span>
          <span class="badge-pill badge-neutral">Periode: {{ selectedPeriodLabel }}</span>
          <span class="badge-pill badge-role">{{ auth.displayRoleLabel }}</span>
        </div>
        <h2 class="page-title">Report PA</h2>
        <p class="page-desc">
          Ringkasan dan pelaporan PA sesuai periode operasional.
        </p>
      </div>

      <div class="report-pa-filters">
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

    <!-- Summary Cards -->
    <div class="kpi-grid">
      <div class="kpi-card">
        <span class="kpi-label">TOTAL DATA</span>
        <strong class="kpi-value">-</strong>
        <span class="kpi-sub">Periode {{ selectedPeriodLabel }}</span>
      </div>
      <div class="kpi-card">
        <span class="kpi-label">SELESAI / FINAL</span>
        <strong class="kpi-value kpi-success">-</strong>
        <span class="kpi-sub">Status laporan terverifikasi</span>
      </div>
      <div class="kpi-card">
        <span class="kpi-label">MENUNGGU</span>
        <strong class="kpi-value kpi-warning">-</strong>
        <span class="kpi-sub">Dalam proses review</span>
      </div>
      <div class="kpi-card">
        <span class="kpi-label">SKOR / RATA-RATA</span>
        <strong class="kpi-value kpi-primary">-</strong>
        <span class="kpi-sub">Akumulasi periode berjalan</span>
      </div>
    </div>

    <!-- Content Card -->
    <div class="content-card">
      <div class="content-card-head">
        <div>
          <h3 class="card-title">Daftar Report PA</h3>
          <p class="card-sub">Data laporan untuk periode {{ selectedPeriodLabel }}</p>
        </div>

        <input
          v-model="searchQuery"
          type="search"
          class="search-input"
          placeholder="Cari nama, layanan, atau catatan..."
        />
      </div>

      <div class="empty-state">
        <div class="empty-icon">
          <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
            <line x1="18" y1="20" x2="18" y2="10"></line>
            <line x1="12" y1="20" x2="12" y2="4"></line>
            <line x1="6" y1="20" x2="6" y2="14"></line>
          </svg>
        </div>
        <h4 class="empty-title">Belum ada data Report PA untuk {{ selectedPeriodLabel }}</h4>
        <p class="empty-desc">
          Halaman <strong>Report PA</strong> sudah aktif dan dapat diakses oleh semua role.
          Data dan fitur export/input dapat dihubungkan ke backend sesuai kebutuhan pelaporan Anda.
        </p>
      </div>
    </div>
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

.report-pa-filters {
  display: flex;
  align-items: center;
  gap: 8px;
}

.filter-select,
.search-input {
  height: 38px;
  padding: 0 12px;
  border: 1px solid #cbd5e1;
  border-radius: 8px;
  background: #ffffff;
  color: #0f172a;
  font-size: 0.85rem;
  outline: none;
  transition: border-color 0.15s ease, box-shadow 0.15s ease;
}

.filter-select:focus,
.search-input:focus {
  border-color: #2563eb;
  box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.12);
}

.kpi-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 14px;
}

.kpi-card {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 12px;
  padding: 16px 18px;
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.kpi-label {
  font-size: 0.72rem;
  font-weight: 700;
  letter-spacing: 0.05em;
  color: #64748b;
}

.kpi-value {
  font-size: 1.55rem;
  font-weight: 800;
  color: #0f172a;
  line-height: 1.1;
}

.kpi-primary { color: #2563eb; }
.kpi-success { color: #059669; }
.kpi-warning { color: #d97706; }

.kpi-sub {
  font-size: 0.78rem;
  color: #94a3b8;
}

.content-card {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 14px;
  padding: 20px;
  display: flex;
  flex-direction: column;
  gap: 18px;
}

.content-card-head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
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

.search-input {
  min-width: 260px;
}

.empty-state {
  border: 1px dashed #cbd5e1;
  border-radius: 12px;
  background: #f8fafc;
  padding: 40px 20px;
  text-align: center;
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 10px;
}

.empty-icon {
  width: 52px;
  height: 52px;
  border-radius: 14px;
  background: #eff6ff;
  color: #2563eb;
  display: flex;
  align-items: center;
  justify-content: center;
}

.empty-title {
  margin: 0;
  font-size: 0.98rem;
  font-weight: 700;
  color: #1e293b;
}

.empty-desc {
  margin: 0;
  max-width: 520px;
  font-size: 0.85rem;
  line-height: 1.5;
  color: #64748b;
}

@media (max-width: 1024px) {
  .kpi-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@media (max-width: 640px) {
  .kpi-grid {
    grid-template-columns: 1fr;
  }
  .search-input {
    width: 100%;
    min-width: 0;
  }
}
</style>
