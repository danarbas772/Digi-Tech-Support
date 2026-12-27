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
const searchQuery = ref('');
const selectedTl = ref('');
const selectedLayanan = ref('');

const availablePeriods = ref([]);
const teamLeaders = ref([]);
const layanans = ref([]);
const summary = ref({
  total_naker: 0,
  with_labul: 0,
  avg_kehadiran_pct: null,
  avg_ketepatan_hadir_pct: null,
  service_summaries: [
    { key: 'digilive', label: 'Digilive', total_naker: 0, scored_naker: 0, avg_pa_pct: null },
    { key: 'back_office', label: 'Back Office', total_naker: 0, scored_naker: 0, avg_pa_pct: null },
    { key: 'outbound', label: 'Outbound', total_naker: 0, scored_naker: 0, avg_pa_pct: null },
    { key: 'inbound', label: 'Inbound', total_naker: 0, scored_naker: 0, avg_pa_pct: null },
    { key: 'email', label: 'Email', total_naker: 0, scored_naker: 0, avg_pa_pct: null },
  ],
});
const rows = ref([]);
const loading = ref(false);
const errorMsg = ref('');

// Detail Profile PA Modal
const detailOpen = ref(false);
const detailLoading = ref(false);
const detailError = ref('');
const detailProfile = ref(null);
const detailSaving = ref(false);
const detailNotice = ref('');

let searchTimer = null;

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

const serviceCards = computed(() => {
  const list = summary.value?.service_summaries;
  if (Array.isArray(list) && list.length > 0) return list;
  return [
    { key: 'digilive', label: 'Digilive', total_naker: 0, scored_naker: 0, avg_pa_pct: null },
    { key: 'back_office', label: 'Back Office', total_naker: 0, scored_naker: 0, avg_pa_pct: null },
    { key: 'outbound', label: 'Outbound', total_naker: 0, scored_naker: 0, avg_pa_pct: null },
    { key: 'inbound', label: 'Inbound', total_naker: 0, scored_naker: 0, avg_pa_pct: null },
    { key: 'email', label: 'Email', total_naker: 0, scored_naker: 0, avg_pa_pct: null },
  ];
});

function formatPct(value) {
  if (value === null || value === undefined || Number.isNaN(Number(value))) return '-';
  return `${Number(value).toFixed(2)}%`;
}

function paComponentClass(value) {
  if (value === null || value === undefined || Number.isNaN(Number(value))) return 'score-neutral';
  return 'score-pa';
}

function scoreClass(value) {
  if (value === null || value === undefined || Number.isNaN(Number(value))) return 'score-neutral';
  const n = Number(value);
  if (n >= 95) return 'score-good';
  if (n >= 85) return 'score-warn';
  return 'score-bad';
}

async function fetchAllPa(useExplicitPeriod = false) {
  loading.value = true;
  errorMsg.value = '';
  try {
    const params = {};
    if (useExplicitPeriod && selectedYear.value && selectedMonth.value) {
      params.tahun = selectedYear.value;
      params.bulan = selectedMonth.value;
    }
    if (searchQuery.value.trim()) params.search = searchQuery.value.trim();
    if (selectedTl.value) params.team_leader = selectedTl.value;
    if (selectedLayanan.value) params.layanan = selectedLayanan.value;

    const { data } = await api.get('/report-pa/all', { params });
    availablePeriods.value = Array.isArray(data?.available_periods) ? data.available_periods : [];
    teamLeaders.value = Array.isArray(data?.filters?.team_leaders) ? data.filters.team_leaders : [];
    layanans.value = Array.isArray(data?.filters?.layanans) ? data.filters.layanans : [];
    summary.value = data?.summary || summary.value;
    rows.value = Array.isArray(data?.data) ? data.data : [];

    if (!useExplicitPeriod && data?.period) {
      selectedYear.value = Number(data.period.tahun);
      selectedMonth.value = Number(data.period.bulan);
    }
  } catch (err) {
    errorMsg.value = err?.response?.data?.message || 'Gagal memuat daftar Report All PA.';
  } finally {
    loading.value = false;
  }
}

async function openUserProfile(row) {
  detailOpen.value = true;
  detailLoading.value = true;
  detailError.value = '';
  detailNotice.value = '';
  detailProfile.value = null;
  try {
    const params = {};
    if (selectedYear.value && selectedMonth.value) {
      params.tahun = selectedYear.value;
      params.bulan = selectedMonth.value;
    }
    const { data } = await api.get(`/report-pa/users/${row.id}`, { params });
    detailProfile.value = data;
  } catch (err) {
    detailError.value = err?.response?.data?.message || 'Gagal memuat detail profil PA user.';
  } finally {
    detailLoading.value = false;
  }
}

async function saveDetailRealisasi(changedValues) {
  const userId = detailProfile.value?.user?.id;
  if (!userId) return;
  detailSaving.value = true;
  detailError.value = '';
  detailNotice.value = '';
  try {
    const payload = {
      tahun: Number(selectedYear.value || detailProfile.value?.period?.tahun),
      bulan: Number(selectedMonth.value || detailProfile.value?.period?.bulan),
      values: changedValues,
    };
    const { data } = await api.put(`/report-pa/users/${userId}`, payload);
    if (data?.profile) {
      detailProfile.value = data.profile;
    }
    detailNotice.value = data?.message || 'Realisasi PA berhasil disimpan.';
    await fetchAllPa(true);
  } catch (err) {
    detailError.value = err?.response?.data?.message || 'Gagal menyimpan realisasi PA.';
  } finally {
    detailSaving.value = false;
  }
}

function closeDetail() {
  detailOpen.value = false;
  detailProfile.value = null;
  detailError.value = '';
  detailNotice.value = '';
}

function resetFilters() {
  searchQuery.value = '';
  selectedTl.value = '';
  selectedLayanan.value = '';
  fetchAllPa(true);
}

watch([selectedMonth, selectedYear], ([newM, newY], [oldM, oldY]) => {
  if (oldM === null || oldY === null) return;
  if (newM && newY && (newM !== oldM || newY !== oldY)) {
    fetchAllPa(true);
  }
});

watch([selectedTl, selectedLayanan], () => {
  if (selectedYear.value && selectedMonth.value) {
    fetchAllPa(true);
  }
});

watch(searchQuery, () => {
  if (searchTimer) clearTimeout(searchTimer);
  searchTimer = setTimeout(() => {
    if (selectedYear.value && selectedMonth.value) {
      fetchAllPa(true);
    }
  }, 250);
});

onMounted(() => {
  fetchAllPa(true);
});
</script>

<template>
  <section class="report-all-pa-page">
    <!-- Header -->
    <div class="report-all-pa-header">
      <div class="report-all-pa-header-left">
        <div class="report-all-pa-badges">
          <span class="badge-pill badge-primary">REPORTING</span>
          <span class="badge-pill badge-neutral">Periode: {{ selectedPeriodLabel }}</span>
          <span class="badge-pill badge-role">{{ auth.displayRoleLabel }}</span>
        </div>
        <h2 class="page-title">Report All PA</h2>
        <p class="page-desc">
          Cari dan pantau profil PA seluruh akun naker per kategori <strong>Kedisiplinan</strong>, <strong>Produktivitas</strong>, dan <strong>Kinerja Layanan</strong>.
        </p>
      </div>

      <div class="report-all-pa-filters">
        <select v-model="selectedMonth" class="filter-select filter-month" aria-label="Pilih Bulan">
          <option v-for="m in months" :key="m.value" :value="m.value">
            {{ m.label }}
          </option>
        </select>

        <select v-model="selectedYear" class="filter-select filter-year" aria-label="Pilih Tahun">
          <option v-for="y in years" :key="y" :value="y">
            {{ y }}
          </option>
        </select>

        <button type="button" class="btn-search" :disabled="loading" @click="fetchAllPa(true)">
          <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round">
            <circle cx="11" cy="11" r="8"></circle>
            <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
          </svg>
          <span>{{ loading ? 'Searching...' : 'Search' }}</span>
        </button>
      </div>
    </div>

    <!-- Summary Cards: Total PA per Layanan -->
    <div class="kpi-grid kpi-grid-5">
      <div
        v-for="svc in serviceCards"
        :key="svc.key"
        class="kpi-card"
        :class="`kpi-svc-${svc.key}`"
      >
        <span class="kpi-label">PA {{ svc.label.toUpperCase() }}</span>
        <strong class="kpi-value" :class="svc.avg_pa_pct !== null ? scoreClass(svc.avg_pa_pct) : 'kpi-muted'">
          {{ formatPct(svc.avg_pa_pct) }}
        </strong>
        <span class="kpi-sub">
          {{ svc.scored_naker }}/{{ svc.total_naker }} agent terisi
        </span>
      </div>
    </div>

    <!-- Search & Filter Bar -->
    <div class="content-card">
      <div class="toolbar-row">
        <input
          v-model="searchQuery"
          type="search"
          class="search-input"
          placeholder="Cari nama, email/SIP, Finger ID, TL, atau layanan..."
        />

        <select v-model="selectedTl" class="filter-select toolbar-select" aria-label="Filter Under TL">
          <option value="">Semua Under TL</option>
          <option v-for="tl in teamLeaders" :key="tl" :value="tl">{{ tl }}</option>
        </select>

        <select v-model="selectedLayanan" class="filter-select toolbar-select" aria-label="Filter Layanan">
          <option value="">Semua Layanan</option>
          <option v-for="lay in layanans" :key="lay" :value="lay">{{ lay }}</option>
        </select>

        <button
          v-if="searchQuery || selectedTl || selectedLayanan"
          type="button"
          class="btn-reset"
          @click="resetFilters"
        >
          Reset
        </button>
      </div>

      <div v-if="errorMsg" class="error-banner">
        {{ errorMsg }}
      </div>

      <div v-else-if="loading && !rows.length" class="empty-state">
        Memuat data seluruh naker...
      </div>

      <div v-else-if="!rows.length" class="empty-state">
        Tidak ada akun naker yang cocok dengan filter pencarian.
      </div>

      <div v-else class="table-wrap">
        <table class="pa-table">
          <thead>
            <tr>
              <th>Nama / Akun</th>
              <th>Under TL</th>
              <th>Layanan</th>
              <th>Site</th>
              <th class="num">Kehadiran</th>
              <th class="num">Ketepatan</th>
              <th class="num">PA Produktivitas</th>
              <th class="num">PA Kinerja Layanan</th>
              <th class="center">Aksi</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="row in rows" :key="row.id ?? `labul-${row.labul_entry_id}`">
              <td>
                <div class="user-cell">
                  <div class="u-name-row">
                    <strong class="u-name">{{ row.name }}</strong>
                    <span
                      v-if="row.is_resigned_this_month"
                      class="status-tag tag-resign"
                      :title="row.resign_effective_label ? `Ditiadakan mulai ${row.resign_effective_label}` : 'Resign bulan ini'"
                    >
                      Resign Bln Ini
                    </span>
                    <span
                      v-else-if="row.is_deleted_user"
                      class="status-tag tag-archive"
                      title="Akun sudah dihapus dari data naker, tetap tampil di bulan ini dari arsip Labul"
                    >
                      Arsip Labul
                    </span>
                  </div>
                  <span class="u-sub">{{ row.email }}<template v-if="row.finger_id"> • ID {{ row.finger_id }}</template></span>
                </div>
              </td>
              <td>{{ row.team_leader || '-' }}</td>
              <td>{{ row.layanan || '-' }}</td>
              <td>{{ row.site || '-' }}</td>
              <td class="num">
                <span v-if="row.has_labul" class="score-pill" :class="scoreClass(row.kedisiplinan?.kehadiran_pct)">
                  {{ formatPct(row.kedisiplinan?.kehadiran_pct) }}
                </span>
                <span v-else class="muted">-</span>
              </td>
              <td class="num">
                <span v-if="row.has_labul" class="score-pill" :class="scoreClass(row.kedisiplinan?.ketepatan_hadir_pct)">
                  {{ formatPct(row.kedisiplinan?.ketepatan_hadir_pct) }}
                </span>
                <span v-else class="muted">-</span>
              </td>
              <td class="num">
                <span
                  v-if="row.pa_produktivitas_pct !== null && row.pa_produktivitas_pct !== undefined"
                  class="score-pill"
                  :class="paComponentClass(row.pa_produktivitas_pct)"
                >
                  {{ formatPct(row.pa_produktivitas_pct) }}
                </span>
                <span v-else class="muted">-</span>
              </td>
              <td class="num">
                <span
                  v-if="row.pa_kinerja_layanan_pct !== null && row.pa_kinerja_layanan_pct !== undefined"
                  class="score-pill"
                  :class="paComponentClass(row.pa_kinerja_layanan_pct)"
                >
                  {{ formatPct(row.pa_kinerja_layanan_pct) }}
                </span>
                <span v-else class="muted">-</span>
              </td>
              <td class="center">
                <button
                  v-if="row.id"
                  type="button"
                  class="btn-view"
                  @click="openUserProfile(row)"
                >
                  Lihat Profile PA
                </button>
                <span v-else class="muted" title="Akun naker sudah dihapus">Arsip</span>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Modal Detail Profile PA User -->
    <div v-if="detailOpen" class="pa-modal-backdrop" @click.self="closeDetail">
      <div class="pa-modal-dialog" role="dialog" aria-modal="true" aria-label="Detail Profile PA">
        <div class="pa-modal-head">
          <div>
            <h3 class="pa-modal-title">Detail Profile PA</h3>
            <p class="pa-modal-sub">Periode {{ selectedPeriodLabel }}</p>
          </div>
          <button type="button" class="pa-modal-close" @click="closeDetail" aria-label="Tutup">
            &times;
          </button>
        </div>

        <div class="pa-modal-body">
          <div v-if="detailLoading" class="loading-box">Memuat profil PA user...</div>
          <template v-else-if="detailProfile">
            <PaProfileCards
              :profile="detailProfile"
              :period-label="selectedPeriodLabel"
              compact
            />
          </template>
          <div v-else-if="detailError" class="error-banner">{{ detailError }}</div>
        </div>
      </div>
    </div>
  </section>
</template>

<style scoped>
.kpi-grid-5 {
  grid-template-columns: repeat(5, minmax(0, 1fr)) !important;
}

.kpi-svc-digilive { border-left: 4px solid #0891b2; }
.kpi-svc-back_office { border-left: 4px solid #2563eb; }
.kpi-svc-outbound { border-left: 4px solid #d97706; }
.kpi-svc-inbound { border-left: 4px solid #059669; }
.kpi-svc-email { border-left: 4px solid #7c3aed; }

.kpi-muted { color: #94a3b8; }
.kpi-value.score-good { color: #059669; }
.kpi-value.score-warn { color: #d97706; }
.kpi-value.score-bad { color: #dc2626; }

.score-pill.score-pa {
  background: #eff6ff;
  color: #1d4ed8;
}

@media (max-width: 1120px) {
  .kpi-grid-5 {
    grid-template-columns: repeat(2, minmax(0, 1fr)) !important;
  }
}

.report-all-pa-page {
  display: flex;
  flex-direction: column;
  gap: 18px;
  width: 100%;
  max-width: 100%;
  box-sizing: border-box;
}

.report-all-pa-header {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-end;
  justify-content: space-between;
  gap: 14px;
}

.report-all-pa-header-left {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.report-all-pa-badges {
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

.report-all-pa-filters {
  display: inline-flex;
  flex-wrap: nowrap;
  align-items: center;
  gap: 8px;
  padding: 6px;
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 12px;
  box-shadow: 0 1px 2px rgba(15, 23, 42, 0.04);
  flex-shrink: 0;
}

.filter-select,
.search-input,
.btn-reset {
  height: 36px;
  padding: 0 12px;
  border: 1px solid #cbd5e1;
  border-radius: 8px;
  background: #f8fafc;
  color: #0f172a;
  font-size: 0.84rem;
  font-weight: 600;
  outline: none;
}

.filter-select {
  width: auto !important;
  flex-shrink: 0;
}

.filter-month {
  min-width: 138px;
}

.filter-year {
  min-width: 88px;
}

.filter-select:focus,
.search-input:focus {
  border-color: #2563eb;
  background: #ffffff;
  box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.12);
}

.btn-search {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 6px;
  height: 36px;
  width: auto !important;
  padding: 0 16px;
  border: none;
  border-radius: 8px;
  background: #2563eb;
  color: #ffffff;
  font-size: 0.84rem;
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

.btn-reset {
  width: auto !important;
  font-weight: 700;
  cursor: pointer;
  background: #f8fafc;
  white-space: nowrap;
  flex-shrink: 0;
}

.btn-reset:hover {
  background: #e2e8f0;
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
  padding: 18px;
  display: flex;
  flex-direction: column;
  gap: 16px;
}

.toolbar-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px;
}

.search-input {
  flex: 1 1 260px;
  width: auto !important;
  min-width: 220px;
  background: #ffffff;
  font-weight: 500;
}

.toolbar-select {
  flex: 0 1 220px;
  width: 220px !important;
  min-width: 170px;
  background: #ffffff;
}

.table-wrap {
  width: 100%;
  overflow-x: auto;
}

.pa-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 0.84rem;
}

.pa-table th {
  text-align: left;
  padding: 10px 12px;
  background: #f8fafc;
  color: #475569;
  font-size: 0.74rem;
  font-weight: 800;
  text-transform: uppercase;
  letter-spacing: 0.04em;
  border-bottom: 1px solid #e2e8f0;
  white-space: nowrap;
}

.pa-table td {
  padding: 11px 12px;
  border-bottom: 1px solid #f1f5f9;
  color: #1e293b;
  vertical-align: middle;
}

.pa-table tbody tr:hover {
  background: #f8fafc;
}

.pa-table .num { text-align: right; white-space: nowrap; }
.pa-table .center { text-align: center; white-space: nowrap; }

.user-cell {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.u-name-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
}

.status-tag {
  display: inline-flex;
  align-items: center;
  padding: 1px 7px;
  border-radius: 999px;
  font-size: 0.67rem;
  font-weight: 700;
  white-space: nowrap;
}

.tag-resign {
  background: #fef2f2;
  color: #b91c1c;
  border: 1px solid #fecaca;
}

.tag-archive {
  background: #f1f5f9;
  color: #475569;
  border: 1px solid #cbd5e1;
}

.u-name {
  font-weight: 700;
  color: #0f172a;
}

.u-sub {
  font-size: 0.75rem;
  color: #64748b;
}

.muted {
  color: #94a3b8;
  font-size: 0.78rem;
}

.score-pill {
  display: inline-block;
  padding: 3px 8px;
  border-radius: 999px;
  font-size: 0.76rem;
  font-weight: 800;
}

.score-good { background: #ecfdf5; color: #047857; }
.score-warn { background: #fffbeb; color: #b45309; }
.score-bad { background: #fef2f2; color: #b91c1c; }
.score-neutral { background: #f1f5f9; color: #64748b; }

.btn-view {
  height: 32px;
  padding: 0 12px;
  border-radius: 8px;
  border: 1px solid #bfdbfe;
  background: #eff6ff;
  color: #1d4ed8;
  font-size: 0.78rem;
  font-weight: 700;
  cursor: pointer;
}

.btn-view:hover {
  background: #2563eb;
  border-color: #2563eb;
  color: #ffffff;
}

.empty-state,
.loading-box {
  padding: 36px 20px;
  text-align: center;
  border: 1px dashed #cbd5e1;
  border-radius: 12px;
  background: #f8fafc;
  color: #64748b;
  font-size: 0.88rem;
}

.success-banner {
  margin-bottom: 12px;
  padding: 11px 14px;
  border-radius: 10px;
  background: #ecfdf5;
  border: 1px solid #a7f3d0;
  color: #065f46;
  font-size: 0.85rem;
  font-weight: 700;
}

.error-banner {
  padding: 12px 14px;
  border-radius: 10px;
  background: #fef2f2;
  border: 1px solid #fecaca;
  color: #b91c1c;
  font-size: 0.85rem;
  font-weight: 600;
}

/* Modal */
.pa-modal-backdrop {
  position: fixed;
  inset: 0;
  background: rgba(15, 23, 42, 0.55);
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 20px;
  z-index: 120;
}

.pa-modal-dialog {
  width: 100%;
  max-width: 1220px;
  max-height: 90vh;
  background: #f8fafc;
  border-radius: 16px;
  display: flex;
  flex-direction: column;
  overflow: hidden;
  box-shadow: 0 24px 60px rgba(15, 23, 42, 0.35);
}

.pa-modal-head {
  padding: 16px 20px;
  background: #ffffff;
  border-bottom: 1px solid #e2e8f0;
  display: flex;
  align-items: center;
  justify-content: space-between;
}

.pa-modal-title {
  margin: 0;
  font-size: 1.1rem;
  font-weight: 800;
  color: #0f172a;
}

.pa-modal-sub {
  margin: 2px 0 0;
  font-size: 0.8rem;
  color: #64748b;
}

.pa-modal-close {
  width: 34px;
  height: 34px;
  border-radius: 8px;
  border: 1px solid #cbd5e1;
  background: #ffffff;
  color: #334155;
  font-size: 1.35rem;
  line-height: 1;
  cursor: pointer;
}

.pa-modal-close:hover {
  background: #f1f5f9;
}

.pa-modal-body {
  padding: 18px 20px;
  overflow-y: auto;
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
