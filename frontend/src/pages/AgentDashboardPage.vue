<script setup>
import { computed, onMounted, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import api from '../services/api';
import { useAuthStore } from '../stores/auth';
import { useBmkgTime } from '../composables/useBmkgTime';
import NakerCutiDashboardSection from '../components/NakerCutiDashboardSection.vue';
import AgentWeeklySchedulePanel from '../components/AgentWeeklySchedulePanel.vue';
import NakerHistoryTimeline from '../components/NakerHistoryTimeline.vue';
import { classifyFinalShiftCode, getFinalShiftBadgeClass } from '../utils/finalScheduleHelper';

const route = useRoute();
const router = useRouter();
const auth = useAuthStore();
const bmkgTime = useBmkgTime();

const weeklyScheduleRef = ref(null);
const dashboard = ref(null);
const loading = ref(false);
const myHistoryLoading = ref(false);
const myHistoryData = ref({
  profile: null,
  layanan_history: [],
  schedule_history: [],
});
const showMyHistorySection = ref(false);
const weeklyState = ref({
  loading: true,
  loadedOnce: false,
  hasSchedule: false,
  monthName: '',
  activeWeek: null,
  activeWeekDates: [],
  myEntryDays: null,
  myWeekSummary: null,
});

function onWeeklyPanelState(state) {
  if (state) weeklyState.value = state;
}

function getMyDayCode(dayNum) {
  const days = weeklyState.value?.myEntryDays;
  if (!days) return '';
  return String(days[dayNum] ?? days[String(dayNum)] ?? '').trim().toUpperCase();
}

function getCompactShiftText(rawCode) {
  const code = String(rawCode || '').trim().toUpperCase();
  const cat = classifyFinalShiftCode(code);
  switch (cat) {
    case 'OFF': return 'Libur / OFF';
    case 'CUTI': return 'Cuti';
    case 'CTD': return 'CTD';
    case 'CTSK': return 'CTSK';
    case 'TRAINING': return code;
    case 'RESIGN': return 'Non-Aktif';
    case 'SHIFT': return `Shift ${code}`;
    default: return '-';
  }
}

function handleChildRefreshed() {
  weeklyScheduleRef.value?.refresh?.();
}

const successMessage = computed(() => {
  if (route.query.notice === 'report-submitted') {
    return 'Laporan gangguan berhasil dikirim.';
  }
  if (route.query.notice === 'joined-mass-incident') {
    return 'Berhasil mencatat Anda sebagai agent terdampak pada Gangguan Massal.';
  }

  return '';
});

function dismissNotice() {
  router.replace({ name: 'agent-dashboard' });
}

function formatDateTime(value) {
  if (!value) return '-';

  return new Date(value).toLocaleString('id-ID', {
    dateStyle: 'medium',
    timeStyle: 'short'
  });
}

const canReportGangguan = computed(() => auth.hasRole('Agent'));
const dutyBadgeLabel = computed(() => {
  if (auth.hasRole('Agent')) return 'Agent On Duty';
  if (auth.hasRole('Management')) return 'Management On Duty';
  return 'Non-CSO On Duty';
});

onMounted(async () => {
  loading.value = true;
  myHistoryLoading.value = true;

  try {
    const [dashRes, histRes] = await Promise.allSettled([
      canReportGangguan.value ? api.get('/agent/dashboard') : Promise.resolve({ data: { total_reports: 0, latest_status: null, latest_reports: [] } }),
      api.get('/cuti/naker-history'),
    ]);
    if (dashRes.status === 'fulfilled') {
      dashboard.value = dashRes.value.data;
    }
    if (histRes.status === 'fulfilled' && histRes.value.data) {
      myHistoryData.value = {
        profile: histRes.value.data.profile || null,
        layanan_history: Array.isArray(histRes.value.data.layanan_history) ? histRes.value.data.layanan_history : [],
        schedule_history: Array.isArray(histRes.value.data.schedule_history) ? histRes.value.data.schedule_history : [],
      };
    }
  } finally {
    loading.value = false;
    myHistoryLoading.value = false;
  }
});
</script>

<template>
  <section class="grid agent-dashboard-container">
    <!-- Header Title & Agent Greeting (Ringkas tanpa duplikasi Layanan Sidebar) -->
    <div class="agent-header-row" style="grid-column: 1 / -1;">
      <div class="agent-greeting-wrap">
        <div class="agent-meta-badges">
          <div class="agent-badge-pill">
            <span class="pulse-indicator"></span>
            <span>{{ dutyBadgeLabel }}</span>
          </div>
          <span v-if="auth.accountName" class="agent-account-badge">
            SIP: <code>{{ auth.accountName }}</code>
          </span>
        </div>
        <h2 class="agent-title">Halo, {{ auth.user?.name || 'Agent' }}</h2>
        <p class="agent-subtitle">
          Pantau waktu operasional, jadwal mingguan layanan Anda, saldo cuti, dan pengajuan Request OFF.
        </p>
      </div>
    </div>
    
    <!-- Success Banner -->
    <div v-if="successMessage" class="agent-notice-banner" style="grid-column: 1 / -1;">
      <div class="notice-text">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path>
          <polyline points="22 4 12 14.01 9 11.01"></polyline>
        </svg>
        <span>{{ successMessage }}</span>
      </div>
      <button type="button" class="btn-dismiss-notice" @click="dismissNotice">Tutup</button>
    </div>

    <!-- ── Panel Jam Operasional & Jadwal Pribadi (Baris Atas Seimbang Tanpa Duplikasi) ── -->
    <div class="agent-ops-grid" style="grid-column: 1 / -1;">
      <!-- KARTU KIRI: JAM OPERASIONAL WIB -->
      <section class="agent-clock-card">
        <div class="ops-card-head">
          <div class="ops-head-title">
            <span class="bmkg-pulse-dot"></span>
            <h3 class="ops-title-text">Jam Operasional WIB</h3>
          </div>
          <span class="ops-live-pill">Live</span>
        </div>

        <div class="ops-clock-body">
          <div class="ops-clock-hero">
            <div class="ops-time-row">
              <span class="ops-clock-digits">{{ bmkgTime.timeString.value }}</span>
              <span class="ops-tz-badge">{{ bmkgTime.timezone.value }}</span>
            </div>

            <div class="ops-date-row">
              <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                <rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect>
                <line x1="16" y1="2" x2="16" y2="6"></line>
                <line x1="8" y1="2" x2="8" y2="6"></line>
                <line x1="3" y1="10" x2="21" y2="10"></line>
              </svg>
              <span>{{ bmkgTime.dateString.value }}</span>
            </div>
          </div>

          <div class="ops-source-row">
            <span class="ops-source-text" :title="bmkgTime.sourceName.value">{{ bmkgTime.sourceName.value }}</span>
            <a :href="bmkgTime.bmkgUrl.value" target="_blank" rel="noopener noreferrer" class="ops-web-link">
              jam.bmkg.go.id ↗
            </a>
          </div>

          <div class="ops-clock-actions">
            <button
              type="button"
              class="btn-clock-action is-sync"
              @click="bmkgTime.syncWithBmkg()"
              :disabled="bmkgTime.isSyncing.value"
            >
              <svg
                width="13"
                height="13"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2.2"
                stroke-linecap="round"
                stroke-linejoin="round"
                :class="{ 'animate-spin': bmkgTime.isSyncing.value }"
              >
                <polyline points="23 4 23 10 17 10"></polyline>
                <polyline points="1 20 1 14 7 14"></polyline>
                <path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"></path>
              </svg>
              <span>{{ bmkgTime.isSyncing.value ? 'Sinkron...' : 'Sinkronkan Jam' }}</span>
            </button>

            <RouterLink
              to="/clock"
              class="btn-clock-action is-fullscreen"
              title="Buka tampilan jam fullscreen standar BMKG"
            >
              <svg
                width="13"
                height="13"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2.2"
                stroke-linecap="round"
                stroke-linejoin="round"
              >
                <path d="M8 3H5a2 2 0 0 0-2 2v3m18 0V5a2 2 0 0 0-2-2h-3m0 18h3a2 2 0 0 0 2-2v-3M3 16v3a2 2 0 0 0 2 2h3"></path>
              </svg>
              <span>Fullscreen Jam</span>
            </RouterLink>
          </div>
        </div>
      </section>

      <!-- KARTU KANAN: JADWAL PRIBADI MINGGU AKTIF (SATU SUMBER TUNGGAL) -->
      <section class="agent-my-week-card">
        <div class="ops-card-head">
          <div class="ops-head-title">
            <span class="ops-head-emoji" aria-hidden="true">👤</span>
            <h3 class="ops-title-text">Jadwal Anda</h3>
            <span v-if="weeklyState.activeWeek" class="ops-date-chip">
              {{ weeklyState.activeWeek.label }} ({{ weeklyState.activeWeek.range_label }})
            </span>
          </div>
          <div v-if="weeklyState.myWeekSummary" class="ops-week-counts">
            <span class="owc-pill is-shift">Shift: <strong>{{ weeklyState.myWeekSummary.shift }}</strong></span>
            <span class="owc-pill is-off">OFF (L): <strong>{{ weeklyState.myWeekSummary.off }}</strong></span>
            <span v-if="weeklyState.myWeekSummary.cuti > 0" class="owc-pill is-cuti">
              Cuti: <strong>{{ weeklyState.myWeekSummary.cuti }}</strong>
            </span>
          </div>
        </div>

        <div class="ops-my-week-body">
          <div v-if="weeklyState.loading && !weeklyState.loadedOnce" class="ops-week-placeholder">
            Memuat jadwal mingguan Anda...
          </div>

          <div
            v-else-if="weeklyState.hasSchedule && weeklyState.myEntryDays && weeklyState.activeWeekDates.length"
            class="my-week-days-grid"
          >
            <div
              v-for="d in weeklyState.activeWeekDates"
              :key="'myw-' + d.day"
              class="my-day-card"
              :class="{ 'is-today': d.is_today, 'is-wknd': d.is_weekend }"
            >
              <div class="mdc-top">
                <span class="mdc-day">{{ d.day_name }} {{ d.day }}</span>
                <span v-if="d.is_today" class="mdc-today-tag">HARI INI</span>
              </div>
              <span
                v-if="getMyDayCode(d.day)"
                :class="['mdc-badge', getFinalShiftBadgeClass(getMyDayCode(d.day))]"
              >
                {{ getMyDayCode(d.day) }}
              </span>
              <span v-else class="mdc-dash">-</span>
              <span class="mdc-sub">{{ getCompactShiftText(getMyDayCode(d.day)) }}</span>
            </div>
          </div>

          <div v-else class="ops-week-placeholder">
            Jadwal pribadi periode {{ weeklyState.monthName || 'ini' }} belum tersedia atau nama belum terpetakan di matriks.
          </div>
        </div>
      </section>
    </div>

    <!-- KARTU PENUH: LAYER JADWAL MINGGUAN TIM SATU LAYANAN -->
    <AgentWeeklySchedulePanel
      ref="weeklyScheduleRef"
      :show-personal-strip="false"
      @state-change="onWeeklyPanelState"
      style="grid-column: 1 / -1;"
    />

    <!-- Saldo Cuti, Rekap Bulanan & Jadwal Saya (Matriks Tim sudah tampil di Layer Utama atas) -->
    <NakerCutiDashboardSection
      :hide-team-matrix-tab="true"
      :hide-apply-button="true"
      @refreshed="handleChildRefreshed"
      style="grid-column: 1 / -1;"
    />

    <!-- Profil & Riwayat Layanan / Jadwal Saya -->
    <article class="card history-section-card" style="grid-column: 1 / -1;">
      <div class="history-header-row">
        <div>
          <h3 class="history-title">Profil Layanan &amp; Riwayat Jadwal Saya</h3>
          <p class="history-caption">
            Layanan aktif: <strong>{{ myHistoryData.profile?.layanan || auth.user?.jabatan || '-' }}</strong>
            <span v-if="myHistoryData.profile?.team_leader"> &bull; TL: {{ myHistoryData.profile.team_leader }}</span>
            &bull; {{ myHistoryData.layanan_history.length }} mutasi layanan &bull; {{ myHistoryData.schedule_history.length }} jadwal terupload
          </p>
        </div>
        <button type="button" class="btn-outline-action" @click="showMyHistorySection = !showMyHistorySection">
          {{ showMyHistorySection ? 'Tutup History' : 'Lihat History Layanan & Jadwal' }}
        </button>
      </div>

      <NakerHistoryTimeline
        v-if="showMyHistorySection"
        :layanan-history="myHistoryData.layanan_history"
        :schedule-history="myHistoryData.schedule_history"
        :loading="myHistoryLoading"
        style="margin-top: 12px;"
      />
    </article>

    <!-- Riwayat Laporan Terakhir (khusus Agent CSO) -->
    <article v-if="canReportGangguan" class="card history-section-card" style="grid-column: 1 / -1;">
      <div class="history-header-row">
        <div>
          <h3 class="history-title">Riwayat Laporan Terakhir</h3>
          <p class="history-caption">Daftar laporan gangguan terbaru yang Anda inputkan ke sistem.</p>
        </div>
        <RouterLink class="btn-outline-action" to="/gangguan/create">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
            <line x1="12" y1="5" x2="12" y2="19"></line>
            <line x1="5" y1="12" x2="19" y2="12"></line>
          </svg>
          <span>Laporan Baru</span>
        </RouterLink>
      </div>

      <div v-if="loading" class="history-loading-notice">
        Memuat riwayat laporan gangguan...
      </div>

      <div v-else-if="dashboard?.latest_reports?.length" class="history-list-grid">
        <RouterLink
          v-for="report in dashboard.latest_reports"
          :key="report.id"
          :to="{ name: 'agent-laporan-detail', params: { id: report.id } }"
          class="history-item-link"
        >
          <div class="history-card">
            <div class="history-main-info">
              <div class="history-title-row">
                <span class="history-item-id">
                  {{ (report.id_task_sip && report.id_task_sip !== '-') ? report.id_task_sip : (report.judul || report.kategori || 'Gangguan') }}
                </span>
                <span v-if="report.jenis_gangguan === 'Massal'" class="badge-massal">
                  MASSAL
                </span>
              </div>
              <p class="history-item-title">{{ report.judul || report.kategori || '-' }}</p>
              <p class="history-item-meta">Dibuat: {{ formatDateTime(report.created_at) }}</p>
            </div>

            <div class="history-side-actions">
              <span class="history-status-tag">
                {{ report.status ? report.status.replace(/_/g, ' ') : 'Open' }}
              </span>
              <span class="btn-history-view">
                <span>Detail</span>
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                  <polyline points="9 18 15 12 9 6"></polyline>
                </svg>
              </span>
            </div>
          </div>
        </RouterLink>
      </div>

      <div v-else class="history-empty-state">
        <p>Belum ada riwayat laporan gangguan.</p>
      </div>
    </article>
  </section>
</template>

<style scoped>
.agent-dashboard-container {
  gap: 16px;
}

.agent-header-row {
  display: flex;
  justify-content: space-between;
  align-items: flex-end;
  gap: 16px;
  flex-wrap: wrap;
}

.agent-meta-badges {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  margin-top: 4px;
}

.agent-layanan-badge {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 3px 10px;
  background: #eff6ff;
  color: #1d4ed8;
  border: 1px solid #bfdbfe;
  border-radius: 999px;
  font-size: 0.74rem;
  font-weight: 700;
  letter-spacing: 0.02em;
}

.layanan-pulse-dot {
  width: 7px;
  height: 7px;
  border-radius: 50%;
  background: #3b82f6;
  box-shadow: 0 0 0 2px rgba(59, 130, 246, 0.25);
}

.agent-account-badge {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  font-size: 0.74rem;
  color: #64748b;
  background: #f8fafc;
  padding: 3px 8px;
  border-radius: 999px;
  border: 1px solid #e2e8f0;
}
.agent-account-badge code {
  color: #0f172a;
  font-weight: 700;
}

.agent-greeting-wrap {
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.agent-badge-pill {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 3px 10px;
  background: #ecfdf5;
  color: #047857;
  border: 1px solid #a7f3d0;
  border-radius: 999px;
  font-size: 0.74rem;
  font-weight: 700;
  width: fit-content;
}

.pulse-indicator {
  width: 7px;
  height: 7px;
  border-radius: 50%;
  background: #10b981;
  box-shadow: 0 0 0 2px rgba(16, 185, 129, 0.25);
}

.agent-title {
  margin: 2px 0 0;
  font-size: 1.45rem;
  font-weight: 800;
  color: #0f172a;
  letter-spacing: -0.02em;
}

.agent-subtitle {
  margin: 0;
  font-size: 0.88rem;
  color: #64748b;
}

.agent-notice-banner {
  padding: 12px 16px;
  border-radius: 12px;
  background: #ecfdf5;
  border: 1px solid #bbf7d0;
  display: flex;
  justify-content: space-between;
  gap: 12px;
  align-items: center;
}

.notice-text {
  display: flex;
  align-items: center;
  gap: 8px;
  color: #047857;
  font-weight: 700;
  font-size: 0.88rem;
}

.btn-dismiss-notice {
  background: #ffffff;
  border: 1px solid #a7f3d0;
  color: #047857;
  padding: 6px 12px;
  font-size: 0.78rem;
  font-weight: 700;
  border-radius: 6px;
  cursor: pointer;
}

/* Stat Widgets */
.agent-stat-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));
  gap: 14px;
}

.stat-widget-card {
  display: flex;
  align-items: center;
  gap: 14px;
  padding: 18px 20px;
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 16px;
  box-shadow: 0 1px 4px rgba(0, 0, 0, 0.04);
  transition: transform 0.15s ease, box-shadow 0.15s ease;
}

.stat-widget-card:hover {
  transform: translateY(-2px);
  box-shadow: 0 6px 16px rgba(0, 0, 0, 0.06);
}

.widget-icon-wrap {
  width: 48px;
  height: 48px;
  border-radius: 14px;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}

.icon-emerald {
  background: #ecfdf5;
  color: #059669;
}

.icon-blue {
  background: #eff6ff;
  color: #2563eb;
}

.widget-content {
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}

.widget-label {
  font-size: 0.74rem;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.05em;
  color: #64748b;
}

.widget-value-row {
  display: flex;
  align-items: baseline;
  gap: 6px;
  flex-wrap: wrap;
}

.widget-number {
  font-size: 1.75rem;
  font-weight: 800;
  color: #0f172a;
  line-height: 1.1;
}

.widget-sub {
  font-size: 0.8rem;
  color: #94a3b8;
  font-weight: 500;
}

.widget-status-pill {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 4px 10px;
  border-radius: 999px;
  font-size: 0.84rem;
  font-weight: 700;
  text-transform: capitalize;
}

.pill-active {
  background: #eff6ff;
  color: #1d4ed8;
}

.status-pulse-dot {
  width: 7px;
  height: 7px;
  border-radius: 50%;
  background: #2563eb;
  box-shadow: 0 0 0 2px rgba(37, 99, 235, 0.25);
  display: inline-block;
}

.pill-empty {
  background: #f1f5f9;
  color: #64748b;
}

.pill-loading {
  background: #f8fafc;
  color: #94a3b8;
}

/* Riwayat Section */
.history-section-card {
  background: #ffffff;
  border-radius: 16px;
  border: 1px solid #e2e8f0;
  padding: 20px;
}

.history-header-row {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 12px;
  margin-bottom: 14px;
}

.history-title {
  margin: 0 0 2px;
  font-size: 1.05rem;
  font-weight: 700;
  color: #0f172a;
}

.history-caption {
  margin: 0;
  font-size: 0.82rem;
  color: #64748b;
}

.btn-outline-action {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 6px 12px;
  border-radius: 8px;
  background: #ffffff;
  border: 1.5px solid #cbd5e1;
  color: #334155;
  font-size: 0.78rem;
  font-weight: 700;
  text-decoration: none;
  transition: all 0.15s ease;
}

.btn-outline-action:hover {
  border-color: #2563eb;
  color: #2563eb;
  background: #eff6ff;
}

.history-list-grid {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.history-item-link {
  text-decoration: none;
  color: inherit;
  display: block;
}

.history-card {
  padding: 14px 16px;
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 12px;
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 12px;
  transition: transform 0.15s ease, box-shadow 0.15s ease, border-color 0.15s ease;
}

.history-card:hover {
  transform: translateY(-2px);
  border-color: #cbd5e1;
  box-shadow: 0 4px 14px rgba(0, 0, 0, 0.05);
}

.history-card:active {
  transform: scale(0.99);
}

.history-main-info {
  flex: 1;
  min-width: 0;
}

.history-title-row {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-bottom: 4px;
}

.history-item-id {
  font-weight: 700;
  font-size: 0.92rem;
  color: #0f172a;
}

.badge-massal {
  background: #fee2e2;
  color: #991b1b;
  font-size: 0.68rem;
  font-weight: 800;
  padding: 2px 6px;
  border-radius: 4px;
}

.history-item-title {
  margin: 0 0 4px;
  font-size: 0.86rem;
  color: #334155;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.history-item-meta {
  margin: 0;
  font-size: 0.76rem;
  color: #94a3b8;
}

.history-side-actions {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-shrink: 0;
}

.history-status-tag {
  padding: 4px 10px;
  border-radius: 999px;
  background: #f1f5f9;
  color: #475569;
  font-weight: 700;
  font-size: 0.78rem;
  text-transform: capitalize;
}

.btn-history-view {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  padding: 5px 10px;
  border-radius: 8px;
  background: #eff6ff;
  color: #2563eb;
  font-weight: 700;
  font-size: 0.78rem;
}

.history-loading-notice,
.history-empty-state {
  padding: 24px;
  text-align: center;
  color: #64748b;
  font-size: 0.88rem;
}

/* ─── Realtime BMKG Clock & Discrepancy Checker Card Styles ──────────────── */
/* ─── Top Bar & Mode Toolbar Jam BMKG ─── */
.bmkg-card-top-bar {
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: 12px 22px 10px;
  background: #f8fafc;
  border-bottom: 1px solid #e2e8f0;
  gap: 12px;
  flex-wrap: wrap;
}

.top-bar-left {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
}

.top-bar-title-tag {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font-size: 0.72rem;
  font-weight: 800;
  color: #334155;
  letter-spacing: 0.05em;
  text-transform: uppercase;
}

.top-bar-mode-badge {
  font-size: 0.7rem;
  font-weight: 600;
  color: #2563eb;
  background: #eff6ff;
  border: 1px solid #dbeafe;
  padding: 2px 8px;
  border-radius: 999px;
}

.clock-mode-toolbar {
  display: flex;
  align-items: center;
  gap: 6px;
}

.btn-clock-mode {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 5px 12px;
  border-radius: 8px;
  font-size: 0.76rem;
  font-weight: 700;
  border: 1px solid #cbd5e1;
  background: #ffffff;
  color: #475569;
  cursor: pointer;
  transition: all 0.15s ease;
  user-select: none;
}

.btn-clock-mode:hover {
  background: #f1f5f9;
  color: #0f172a;
  border-color: #94a3b8;
}

.btn-clock-mode.active {
  background: #2563eb;
  color: #ffffff;
  border-color: #2563eb;
  box-shadow: 0 2px 6px rgba(37, 99, 235, 0.25);
}

.btn-clock-mode.btn-mode-exclude {
  color: #64748b;
}

.btn-clock-mode.btn-mode-exclude:hover {
  color: #ef4444;
  background: #fef2f2;
  border-color: #fca5a5;
}

/* Banner Saat Widget Jam Diexclude */
.bmkg-hidden-strip {
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: 14px 22px;
  background: #f8fafc;
  border-bottom: 1px solid #e2e8f0;
  gap: 12px;
  flex-wrap: wrap;
}

.hidden-strip-info {
  display: flex;
  align-items: center;
  gap: 10px;
  font-size: 0.86rem;
  color: #475569;
}

.strip-pulse-dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  background: #3b82f6;
  box-shadow: 0 0 6px rgba(59, 130, 246, 0.6);
  flex-shrink: 0;
}

.hidden-strip-actions {
  display: flex;
  align-items: center;
  gap: 8px;
}

.btn-restore-pill {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 6px 14px;
  border-radius: 8px;
  font-size: 0.78rem;
  font-weight: 700;
  background: #ffffff;
  border: 1px solid #cbd5e1;
  color: #1e293b;
  cursor: pointer;
  transition: all 0.15s ease;
}

.btn-restore-pill:hover {
  background: #2563eb;
  color: #ffffff;
  border-color: #2563eb;
  box-shadow: 0 2px 6px rgba(37, 99, 235, 0.25);
}

/* Layout saat Jam Saja (Full Width Left Column) */
.bmkg-card-inner.is-clock-only {
  grid-template-columns: 1fr auto;
  align-items: center;
  padding: 22px 24px;
}

.bmkg-clock-only-actions {
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  gap: 12px;
  flex-shrink: 0;
}

.btn-sync-bmkg-compact {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 8px 14px;
  border-radius: 8px;
  font-size: 0.8rem;
  font-weight: 600;
  background: #f8fafc;
  border: 1px solid #cbd5e1;
  color: #1e293b;
  cursor: pointer;
  transition: all 0.15s ease;
}

.btn-sync-bmkg-compact:hover:not(:disabled) {
  background: #f1f5f9;
  color: #0f172a;
  border-color: #94a3b8;
}

.agent-bmkg-card {
  background: #ffffff;
  border-radius: 16px;
  border: 1px solid #e2e8f0;
  box-shadow: 0 4px 20px -2px rgba(15, 23, 42, 0.05);
  overflow: hidden;
  position: relative;
  transition: all 0.2s ease;
}

.agent-bmkg-card:hover {
  border-color: #cbd5e1;
  box-shadow: 0 8px 24px -4px rgba(15, 23, 42, 0.08);
}

.bmkg-card-inner {
  display: grid;
  grid-template-columns: 1.22fr 1fr;
  gap: 24px;
  padding: 22px 24px;
  align-items: center;
}

/* Kolom Kiri: Clock & Date */
.bmkg-clock-left {
  display: flex;
  flex-direction: column;
  justify-content: center;
  gap: 8px;
}

.bmkg-badge-row {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.bmkg-tag {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font-size: 0.68rem;
  font-weight: 800;
  text-transform: uppercase;
  letter-spacing: 0.05em;
  padding: 3px 8px;
  border-radius: 999px;
  background: #eff6ff;
  color: #1d4ed8;
  border: 1px solid #dbeafe;
}

.bmkg-pulse-dot {
  width: 7px;
  height: 7px;
  border-radius: 50%;
  background: #10b981;
  box-shadow: 0 0 0 0 rgba(16, 185, 129, 0.7);
  animation: bmkgPulse 1.8s infinite;
}

@keyframes bmkgPulse {
  0% {
    transform: scale(0.95);
    box-shadow: 0 0 0 0 rgba(16, 185, 129, 0.7);
  }
  70% {
    transform: scale(1);
    box-shadow: 0 0 0 6px rgba(16, 185, 129, 0);
  }
  100% {
    transform: scale(0.95);
    box-shadow: 0 0 0 0 rgba(16, 185, 129, 0);
  }
}

.bmkg-source-tag {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  font-size: 0.72rem;
  font-weight: 600;
  color: #64748b;
}

.bmkg-time-display {
  display: flex;
  align-items: baseline;
  gap: 10px;
  margin: 6px 0 6px;
}

.bmkg-digits {
  font-family: 'Inter', system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
  font-variant-numeric: tabular-nums;
  font-size: 4.15rem;
  font-weight: 900;
  letter-spacing: -0.04em;
  color: #0f172a;
  line-height: 1;
}

.bmkg-tz-badge {
  font-size: 1.1rem;
  font-weight: 800;
  color: #2563eb;
  letter-spacing: 0.03em;
  background: #eff6ff;
  border: 1px solid #dbeafe;
  padding: 3px 8px;
  border-radius: 6px;
  align-self: center;
}

.bmkg-date-meta {
  display: flex;
  align-items: center;
  gap: 10px;
  color: #475569;
  font-size: 0.92rem;
  flex-wrap: wrap;
}

.bmkg-date-item {
  display: flex;
  align-items: center;
  gap: 6px;
  font-weight: 600;
  color: #334155;
}

.bmkg-date-item svg {
  color: #2563eb;
}

.meta-separator {
  color: #cbd5e1;
}

.bmkg-web-link {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  color: #2563eb;
  font-size: 0.8rem;
  font-weight: 600;
  text-decoration: none;
  transition: all 0.15s ease;
}

.bmkg-web-link:hover {
  color: #1d4ed8;
  text-decoration: underline;
}

/* Kolom Kanan: Pengecekan Ketidaksesuaian Jam */
.bmkg-drift-right {
  display: flex;
  flex-direction: column;
  justify-content: space-between;
  gap: 12px;
}

.drift-status-box {
  padding: 14px 16px;
  border-radius: 12px;
  display: flex;
  flex-direction: column;
  gap: 6px;
  transition: all 0.2s ease;
}

.drift-box-success {
  background: #f0fdf4;
  border: 1px solid #bbf7d0;
}

.drift-box-warning {
  background: #fffbeb;
  border: 1px solid #fde68a;
}

.drift-box-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.drift-header-title {
  display: flex;
  align-items: center;
  gap: 7px;
}

.drift-title {
  margin: 0;
  font-size: 0.88rem;
  font-weight: 700;
  color: #0f172a;
}

.drift-status-pill {
  font-size: 0.68rem;
  font-weight: 800;
  padding: 2px 8px;
  border-radius: 999px;
  letter-spacing: 0.04em;
  text-transform: uppercase;
}

.badge-drift-ok {
  background: #dcfce7;
  color: #15803d;
  border: 1px solid #86efac;
}

.badge-drift-warning {
  background: #fef3c7;
  color: #b45309;
  border: 1px solid #fcd34d;
}

.drift-desc {
  margin: 0;
  font-size: 0.78rem;
  line-height: 1.45;
  color: #475569;
}

.drift-meta-row {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 0.72rem;
  color: #64748b;
  margin-top: 2px;
}

.drift-diff-number {
  color: #059669;
  font-weight: 700;
}

.drift-diff-warn {
  color: #d97706 !important;
  font-weight: 800;
}

/* Bottom Controls */
.bmkg-controls-bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  padding-top: 4px;
  flex-wrap: wrap;
}

.btn-sync-bmkg {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 6px 12px;
  border-radius: 8px;
  background: #f1f5f9;
  border: 1px solid #e2e8f0;
  color: #334155;
  font-size: 0.78rem;
  font-weight: 700;
  cursor: pointer;
  transition: all 0.15s ease;
}

.btn-sync-bmkg:hover:not(:disabled) {
  background: #e2e8f0;
  color: #0f172a;
  border-color: #cbd5e1;
}

.btn-sync-bmkg:disabled {
  opacity: 0.65;
  cursor: not-allowed;
}

.animate-spin {
  animation: spin 1s linear infinite;
}

@keyframes spin {
  from {
    transform: rotate(0deg);
  }
  to {
    transform: rotate(360deg);
  }
}

.bmkg-tab-toggle {
  display: inline-flex;
  align-items: center;
  gap: 7px;
  font-size: 0.78rem;
  color: #475569;
  cursor: pointer;
  user-select: none;
  text-transform: none;
  letter-spacing: normal;
  margin: 0;
  white-space: nowrap;
}

.bmkg-tab-toggle input[type="checkbox"] {
  width: auto !important;
  margin: 0 !important;
  flex-shrink: 0;
  cursor: pointer;
  accent-color: #2563eb;
}

.agent-ops-grid {
  display: grid;
  grid-template-columns: 318px minmax(0, 1fr);
  gap: 16px;
  align-items: stretch;
}

.agent-clock-card,
.agent-my-week-card,
.agent-break-card {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 16px;
  box-shadow: 0 2px 10px rgba(15, 23, 42, 0.04);
  display: flex;
  flex-direction: column;
  overflow: hidden;
  min-width: 0;
}

.ops-card-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 8px;
  min-height: 46px;
  padding: 10px 16px;
  background: #f8fafc;
  border-bottom: 1px solid #e2e8f0;
}

.ops-head-title {
  display: flex;
  align-items: center;
  gap: 8px;
}

.ops-head-emoji {
  font-size: 0.9rem;
  line-height: 1;
}

.ops-title-text {
  margin: 0;
  font-size: 0.88rem;
  font-weight: 800;
  color: #0f172a;
}

.ops-live-pill {
  font-size: 0.68rem;
  font-weight: 800;
  text-transform: uppercase;
  letter-spacing: 0.04em;
  color: #047857;
  background: #ecfdf5;
  border: 1px solid #a7f3d0;
  padding: 2px 8px;
  border-radius: 999px;
}

.ops-date-chip {
  font-size: 0.7rem;
  font-weight: 700;
  color: #1e40af;
  background: #eff6ff;
  border: 1px solid #bfdbfe;
  padding: 2px 8px;
  border-radius: 999px;
}

.ops-clock-body {
  padding: 14px 16px;
  display: flex;
  flex-direction: column;
  gap: 11px;
}

.ops-clock-hero {
  background: linear-gradient(135deg, #f8fafc 0%, #eff6ff 100%);
  border: 1px solid #dbeafe;
  border-radius: 12px;
  padding: 12px 14px;
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.ops-time-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.ops-clock-digits {
  font-family: 'Inter', system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
  font-variant-numeric: tabular-nums;
  font-size: 2.05rem;
  font-weight: 900;
  letter-spacing: -0.03em;
  color: #0f172a;
  line-height: 1;
}

.ops-tz-badge {
  font-size: 0.76rem;
  font-weight: 800;
  color: #1d4ed8;
  letter-spacing: 0.04em;
  background: #ffffff;
  border: 1px solid #bfdbfe;
  padding: 4px 8px;
  border-radius: 7px;
  box-shadow: 0 1px 2px rgba(37, 99, 235, 0.06);
  flex-shrink: 0;
}

.ops-date-row {
  display: flex;
  align-items: center;
  gap: 6px;
  font-size: 0.8rem;
  font-weight: 600;
  color: #334155;
}

.ops-date-row svg {
  color: #2563eb;
  flex-shrink: 0;
}

.ops-source-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  font-size: 0.72rem;
}

.ops-source-text {
  font-weight: 600;
  color: #64748b;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.ops-web-link {
  color: #2563eb;
  font-weight: 700;
  text-decoration: none;
  white-space: nowrap;
  flex-shrink: 0;
}

.ops-web-link:hover {
  color: #1d4ed8;
  text-decoration: underline;
}

.ops-clock-actions {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 8px;
}

.btn-clock-action {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 5px;
  padding: 8px 8px;
  border-radius: 9px;
  font-size: 0.74rem;
  font-weight: 700;
  text-decoration: none;
  white-space: nowrap;
  cursor: pointer;
  transition: all 0.15s ease;
}

.btn-clock-action svg {
  flex-shrink: 0;
}

.btn-clock-action.is-sync {
  background: #f8fafc;
  border: 1px solid #cbd5e1;
  color: #1e293b;
}

.btn-clock-action.is-sync:hover:not(:disabled) {
  background: #f1f5f9;
  color: #0f172a;
  border-color: #94a3b8;
}

.btn-clock-action.is-sync:disabled {
  opacity: 0.65;
  cursor: wait;
}

.btn-clock-action.is-fullscreen {
  background: #eff6ff;
  border: 1px solid #bfdbfe;
  color: #1d4ed8;
}

.btn-clock-action.is-fullscreen:hover {
  background: #2563eb;
  border-color: #2563eb;
  color: #ffffff;
}

.ops-week-counts {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px;
}

.owc-pill {
  font-size: 0.72rem;
  font-weight: 600;
  color: #475569;
  padding: 3px 9px;
  border-radius: 999px;
  border: 1px solid #e2e8f0;
  background: #ffffff;
}

.owc-pill.is-shift {
  background: #ecfdf5;
  border-color: #a7f3d0;
  color: #047857;
}

.owc-pill.is-off {
  background: #f1f5f9;
  border-color: #cbd5e1;
  color: #0f172a;
}

.owc-pill.is-cuti {
  background: #f5f3ff;
  border-color: #ddd6fe;
  color: #6d28d9;
}

.ops-my-week-body {
  padding: 14px 16px;
  display: flex;
  flex-direction: column;
  justify-content: center;
  flex: 1;
}

.my-week-days-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(74px, 1fr));
  gap: 8px;
}

.my-day-card {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 6px;
  padding: 11px 6px;
  border-radius: 12px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  min-width: 0;
  transition: border-color 0.15s ease, box-shadow 0.15s ease;
}

.my-day-card.is-wknd {
  background: #fff5f5;
  border-color: #fecdd3;
}

.my-day-card.is-today {
  background: #eff6ff;
  border: 2px solid #2563eb;
  box-shadow: 0 2px 8px rgba(37, 99, 235, 0.12);
}

.mdc-top {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 2px;
  min-height: 28px;
  justify-content: center;
}

.mdc-day {
  font-size: 0.72rem;
  font-weight: 800;
  color: #334155;
  white-space: nowrap;
}

.my-day-card.is-today .mdc-day {
  color: #1d4ed8;
}

.mdc-today-tag {
  font-size: 0.56rem;
  font-weight: 900;
  letter-spacing: 0.04em;
  color: #1d4ed8;
  background: #dbeafe;
  padding: 1px 6px;
  border-radius: 999px;
  line-height: 1.3;
}

.mdc-badge {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  text-align: center;
  min-width: 34px;
  height: 30px;
  padding: 0 8px;
  border-radius: 7px;
  font-size: 0.78rem;
  font-weight: 900;
  line-height: 1;
}

.mdc-badge.fs-badge-shift { background: #ecfdf5; color: #065f46; border: 1px solid #a7f3d0; }
.mdc-badge.fs-badge-po { background: #f97316; color: #000000; border: 1px solid #ea580c; }
.mdc-badge.fs-badge-fg { background: #fde047; color: #000000; border: 1px solid #eab308; }
.mdc-badge.fs-badge-ai { background: #ffffff; color: #0f172a; border: 1px solid #94a3b8; }
.mdc-badge.fs-badge-tr { background: #dbeafe; color: #1e40af; border: 1px solid #93c5fd; }
.mdc-badge.fs-badge-off { background: #000000; color: #ffffff; border: 1px solid #000000; }
.mdc-badge.fs-badge-cuti { background: #7030a0; color: #ffffff; border: 1px solid #5b21b6; }
.mdc-badge.fs-badge-ctd { background: #e11d48; color: #ffffff; border: 1px solid #be123c; }
.mdc-badge.fs-badge-ctsk { background: #ecfccb; color: #3f6212; border: 1px solid #bef264; }
.mdc-badge.fs-badge-resign { background: #f1f5f9; color: #64748b; text-decoration: line-through; border: 1px solid #cbd5e1; }
.mdc-badge.fs-badge-empty { background: #f1f5f9; color: #64748b; border: 1px dashed #cbd5e1; }

.mdc-dash {
  font-size: 0.85rem;
  font-weight: 700;
  color: #cbd5e1;
  height: 30px;
  display: inline-flex;
  align-items: center;
}

.mdc-sub {
  font-size: 0.66rem;
  font-weight: 700;
  color: #64748b;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  max-width: 100%;
}

.ops-week-placeholder {
  padding: 22px 14px;
  text-align: center;
  font-size: 0.8rem;
  color: #64748b;
  background: #f8fafc;
  border: 1px dashed #cbd5e1;
  border-radius: 10px;
}

.ops-break-body,
.ops-hidden-body {
  padding: 18px;
  display: flex;
  flex-direction: column;
  justify-content: space-between;
  gap: 14px;
  flex: 1;
}

.ops-hidden-msg {
  font-size: 0.86rem;
  color: #475569;
}

.break-presets-grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 10px;
}

.ops-preset-btn {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 2px;
  padding: 11px 12px;
  border-radius: 12px;
  border: 1px solid #e2e8f0;
  background: #f8fafc;
  color: #0f172a;
  text-align: left;
  cursor: pointer;
  transition: all 0.15s ease;
}

.ops-preset-btn strong {
  font-size: 0.85rem;
  font-weight: 800;
}

.ops-preset-btn small {
  font-size: 0.7rem;
  color: #64748b;
  font-weight: 600;
}

.ops-preset-btn:hover {
  border-color: #93c5fd;
  background: #eff6ff;
}

.ops-preset-btn.is-highlight {
  background: #eff6ff;
  border-color: #bfdbfe;
  color: #1e40af;
}

.ops-preset-btn.is-stopwatch {
  background: #ecfdf5;
  border-color: #a7f3d0;
  color: #065f46;
}

.ops-preset-btn.is-custom.active {
  border-color: #2563eb;
  background: #eff6ff;
}

@media (max-width: 1100px) {
  .agent-ops-grid {
    grid-template-columns: 1fr;
  }
}

@media (max-width: 640px) {
  .break-presets-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

.toggle-label-text {
  font-weight: 600;
}

@media (max-width: 1024px) {
  .bmkg-card-inner {
    grid-template-columns: 1.15fr 1fr;
    gap: 20px;
    padding: 20px;
  }
  .bmkg-digits {
    font-size: 3.4rem;
  }
}

@media (max-width: 860px) {
  .bmkg-card-inner {
    grid-template-columns: 1fr;
    gap: 16px;
    padding: 18px;
  }
  .bmkg-digits {
    font-size: 3rem;
  }
}

@media (max-width: 768px) {
  .bmkg-card-top-bar {
    flex-direction: column;
    align-items: flex-start;
    gap: 8px;
    padding: 10px 14px;
  }

  .clock-mode-toolbar {
    width: 100%;
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 6px;
  }

  .btn-clock-mode {
    justify-content: center;
    padding: 6px 4px;
    font-size: 0.72rem;
  }

  .bmkg-card-inner.is-clock-only {
    grid-template-columns: 1fr;
    gap: 16px;
    padding: 16px 14px;
  }

  .bmkg-clock-only-actions {
    width: 100%;
    flex-direction: row;
    justify-content: space-between;
    align-items: center;
  }

  .bmkg-hidden-strip {
    flex-direction: column;
    align-items: flex-start;
    gap: 10px;
    padding: 12px 14px;
  }

  .hidden-strip-actions {
    width: 100%;
    display: flex;
    gap: 8px;
  }

  .btn-restore-pill {
    flex: 1;
    justify-content: center;
  }
  .agent-dashboard-container {
    gap: 16px !important;
  }
  .agent-header-row {
    flex-direction: column;
    align-items: stretch;
  }
  .bmkg-digits {
    font-size: 2.35rem;
  }
  .bmkg-controls-bar {
    flex-direction: column;
    align-items: flex-start;
    gap: 8px;
  }
  .btn-sync-bmkg {
    width: 100%;
    justify-content: center;
  }
  .agent-stat-grid {
    grid-template-columns: 1fr 1fr;
    gap: 10px;
  }
  .stat-widget-card {
    padding: 12px 14px;
    gap: 10px;
  }
  .widget-icon-wrap {
    width: 38px;
    height: 38px;
    border-radius: 10px;
  }
  .widget-icon-wrap svg {
    width: 18px;
    height: 18px;
  }
  .widget-number {
    font-size: 1.35rem;
  }
  .widget-status-pill {
    font-size: 0.72rem;
    padding: 3px 8px;
  }
  .history-card {
    padding: 12px;
    flex-direction: column;
    align-items: flex-start;
    gap: 10px;
  }
  .history-side-actions {
    width: 100%;
    justify-content: space-between;
    border-top: 1px dashed #f1f5f9;
    padding-top: 8px;
  }
}

/* ─── Mode Title Tab Segmented Control ───────────────────────── */
.bmkg-title-mode-group {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font-size: 0.75rem;
}

.mode-group-label {
  color: #64748b;
  font-weight: 600;
}

.mode-segmented-pill {
  display: inline-flex;
  align-items: center;
  background: #f1f5f9;
  border: 1px solid #e2e8f0;
  border-radius: 999px;
  padding: 2px;
  gap: 2px;
}

.btn-mode-segment {
  padding: 3px 9px;
  border-radius: 999px;
  border: none;
  background: transparent;
  color: #64748b;
  font-size: 0.72rem;
  font-weight: 700;
  cursor: pointer;
  transition: all 0.15s ease;
  line-height: 1.2;
}

.btn-mode-segment:hover {
  color: #0f172a;
}

.btn-mode-segment.active {
  background: #2563eb;
  color: #ffffff;
  box-shadow: 0 1px 3px rgba(37, 99, 235, 0.3);
}

/* ─── Greeting Pill When On Break ────────────────────────────── */
.pill-on-break {
  background: #fff7ed !important;
  border-color: #ffedd5 !important;
  color: #c2410c !important;
}

.pulse-amber {
  background: #ea580c !important;
  box-shadow: 0 0 0 0 rgba(234, 88, 12, 0.7) !important;
  animation: amberPulse 1.6s infinite !important;
}

@keyframes amberPulse {
  0% { transform: scale(0.95); box-shadow: 0 0 0 0 rgba(234, 88, 12, 0.7); }
  70% { transform: scale(1); box-shadow: 0 0 0 6px rgba(234, 88, 12, 0); }
  100% { transform: scale(0.95); box-shadow: 0 0 0 0 rgba(234, 88, 12, 0); }
}

/* ─── Break Section (Stopwatch & Countdown) ───────────────────── */
.agent-break-section {
  border-top: 1px solid #f1f5f9;
  background: #fafbfc;
  padding: 18px 24px 22px;
  display: flex;
  flex-direction: column;
  gap: 14px;
}

.break-section-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
  flex-wrap: wrap;
}

.break-header-left {
  display: flex;
  align-items: center;
  gap: 12px;
}

.break-icon-bubble {
  width: 42px;
  height: 42px;
  border-radius: 12px;
  background: #eff6ff;
  border: 1px solid #dbeafe;
  color: #2563eb;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
  transition: all 0.2s ease;
}

.break-icon-bubble.pulse-active {
  background: #fff7ed;
  border-color: #fed7aa;
  color: #ea580c;
  animation: bubblePulse 2s infinite;
}

@keyframes bubblePulse {
  0%, 100% { transform: scale(1); }
  50% { transform: scale(1.05); }
}

.break-title-row {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.break-section-title {
  margin: 0;
  font-size: 0.98rem;
  font-weight: 800;
  color: #0f172a;
}

.break-section-desc {
  margin: 2px 0 0;
  font-size: 0.76rem;
  color: #64748b;
}

.break-status-badge {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  font-size: 0.68rem;
  font-weight: 800;
  padding: 2px 8px;
  border-radius: 999px;
  letter-spacing: 0.03em;
  text-transform: uppercase;
}

.pulse-dot-inner {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: currentColor;
  animation: dotBlink 1s infinite;
}

@keyframes dotBlink {
  0%, 100% { opacity: 1; }
  50% { opacity: 0.3; }
}

.badge-status-idle {
  background: #f1f5f9;
  color: #475569;
}

.badge-status-normal,
.badge-status-stopwatch {
  background: #dbeafe;
  color: #1d4ed8;
  border: 1px solid #bfdbfe;
}

.badge-status-warning {
  background: #fef3c7;
  color: #b45309;
  border: 1px solid #fde68a;
}

.badge-status-overtime {
  background: #fee2e2;
  color: #dc2626;
  border: 1px solid #fecaca;
  animation: overtimeBlink 1.5s infinite;
}

@keyframes overtimeBlink {
  0%, 100% { opacity: 1; }
  50% { opacity: 0.6; }
}

.btn-break-sound-toggle {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 6px 12px;
  border-radius: 8px;
  background: #ffffff;
  border: 1px solid #cbd5e1;
  color: #64748b;
  font-size: 0.75rem;
  font-weight: 700;
  cursor: pointer;
  transition: all 0.15s ease;
}

.btn-break-sound-toggle:hover {
  background: #f8fafc;
  color: #0f172a;
}

.btn-break-sound-toggle.sound-active {
  background: #eff6ff;
  border-color: #bfdbfe;
  color: #2563eb;
}

/* ─── Active Break Panel ─────────────────────────────────────── */
.break-active-panel {
  background: #ffffff;
  border-radius: 14px;
  border: 1.5px solid #bfdbfe;
  padding: 16px 20px;
  display: flex;
  flex-direction: column;
  gap: 14px;
  box-shadow: 0 4px 14px rgba(37, 99, 235, 0.06);
}

.panel-urgency-warning {
  border-color: #fcd34d;
  background: #fffdf5;
  box-shadow: 0 4px 14px rgba(217, 119, 6, 0.08);
}

.panel-urgency-overtime {
  border-color: #fca5a5;
  background: #fffafa;
  box-shadow: 0 4px 14px rgba(220, 38, 38, 0.1);
}

.active-break-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
  flex-wrap: wrap;
}

.active-break-time-block {
  display: flex;
  flex-direction: column;
  gap: 3px;
}

.active-break-label {
  font-size: 0.7rem;
  font-weight: 800;
  color: #64748b;
  letter-spacing: 0.05em;
  text-transform: uppercase;
}

.active-break-digits-wrap {
  display: flex;
  align-items: center;
  gap: 12px;
}

.active-break-digits {
  font-family: 'Inter', system-ui, -apple-system, sans-serif;
  font-variant-numeric: tabular-nums;
  font-size: 2.85rem;
  font-weight: 900;
  color: #1e3a8a;
  line-height: 1;
  letter-spacing: -0.03em;
}

.digits-overtime {
  color: #dc2626 !important;
}

.active-break-type-pill {
  font-size: 0.78rem;
  font-weight: 700;
  padding: 4px 10px;
  border-radius: 999px;
  background: #eff6ff;
  color: #1d4ed8;
  border: 1px solid #dbeafe;
}

.active-break-actions {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.btn-break-ctrl {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 8px 14px;
  border-radius: 9px;
  font-size: 0.8rem;
  font-weight: 700;
  cursor: pointer;
  transition: all 0.15s ease;
  border: none;
}

.btn-break-pause {
  background: #fef3c7;
  color: #b45309;
  border: 1px solid #fde68a;
}

.btn-break-pause:hover {
  background: #fde68a;
  color: #92400e;
}

.btn-break-resume {
  background: #eff6ff;
  color: #1d4ed8;
  border: 1px solid #bfdbfe;
}

.btn-break-resume:hover {
  background: #dbeafe;
}

.btn-break-finish {
  background: #10b981;
  color: #ffffff;
  box-shadow: 0 2px 6px rgba(16, 185, 129, 0.25);
}

.btn-break-finish:hover {
  background: #059669;
}

.btn-break-cancel {
  background: #f1f5f9;
  color: #64748b;
  border: 1px solid #e2e8f0;
}

.btn-break-cancel:hover {
  background: #fee2e2;
  color: #dc2626;
  border-color: #fecaca;
}

/* Progress bar */
.break-progress-wrap {
  display: flex;
  flex-direction: column;
  gap: 5px;
}

.break-progress-bar {
  width: 100%;
  height: 8px;
  border-radius: 999px;
  background: #e2e8f0;
  overflow: hidden;
}

.break-progress-fill {
  height: 100%;
  border-radius: 999px;
  transition: width 0.5s ease;
}

.fill-normal,
.fill-stopwatch {
  background: linear-gradient(90deg, #3b82f6, #2563eb);
}

.fill-warning {
  background: linear-gradient(90deg, #f59e0b, #d97706);
}

.fill-overtime {
  background: linear-gradient(90deg, #ef4444, #dc2626);
}

.break-progress-legend {
  display: flex;
  justify-content: space-between;
  align-items: center;
  font-size: 0.72rem;
  color: #64748b;
  font-weight: 600;
}

.legend-percent {
  font-weight: 800;
  color: #0f172a;
}

.break-tab-hint {
  display: flex;
  align-items: center;
  gap: 6px;
  font-size: 0.74rem;
  color: #475569;
  background: #f8fafc;
  padding: 6px 10px;
  border-radius: 8px;
  border: 1px solid #f1f5f9;
}

.break-tab-hint svg {
  color: #2563eb;
  flex-shrink: 0;
}

/* ─── Idle Presets Panel ─────────────────────────────────────── */
.break-presets-panel {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.break-presets-row {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.preset-group-label {
  font-size: 0.76rem;
  font-weight: 700;
  color: #475569;
  margin-right: 4px;
}

.btn-preset-pill {
  display: inline-flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 2px;
  padding: 8px 14px;
  border-radius: 10px;
  background: #ffffff;
  border: 1.5px solid #e2e8f0;
  cursor: pointer;
  transition: all 0.15s ease;
  text-align: left;
}

.btn-preset-pill:hover {
  border-color: #93c5fd;
  background: #f8fafc;
  transform: translateY(-1px);
  box-shadow: 0 2px 8px rgba(0, 0, 0, 0.04);
}

.btn-preset-highlight {
  border-color: #bfdbfe;
  background: #eff6ff;
}

.btn-preset-highlight:hover {
  border-color: #3b82f6;
  background: #dbeafe;
}

.btn-preset-stopwatch {
  border-color: #d1fae5;
  background: #ecfdf5;
}

.btn-preset-stopwatch:hover {
  border-color: #10b981;
  background: #d1fae5;
}

.btn-preset-custom-toggle.active {
  border-color: #2563eb;
  background: #eff6ff;
  box-shadow: 0 0 0 2px rgba(37, 99, 235, 0.15);
}

.preset-pill-icon {
  font-size: 1rem;
  line-height: 1;
}

.preset-pill-title {
  font-size: 0.82rem;
  font-weight: 800;
  color: #0f172a;
  line-height: 1.2;
}

.preset-pill-sub {
  font-size: 0.68rem;
  color: #64748b;
  font-weight: 600;
}

/* Custom Minutes Input Row */
.custom-break-row {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 10px 14px;
  border-radius: 10px;
  background: #ffffff;
  border: 1px solid #bfdbfe;
  animation: fadeIn 0.2s ease;
  flex-wrap: wrap;
}

@keyframes fadeIn {
  from { opacity: 0; transform: translateY(-4px); }
  to { opacity: 1; transform: translateY(0); }
}

.custom-break-label {
  font-size: 0.8rem;
  font-weight: 700;
  color: #334155;
}

.custom-minutes-input {
  width: 75px;
  padding: 6px 10px;
  border-radius: 8px;
  border: 1.5px solid #cbd5e1;
  font-size: 0.88rem;
  font-weight: 700;
  color: #0f172a;
  outline: none;
  box-sizing: border-box;
}

.custom-minutes-input:focus {
  border-color: #2563eb;
}

.custom-input-unit {
  font-size: 0.8rem;
  color: #64748b;
  font-weight: 600;
}

.btn-start-custom {
  padding: 7px 14px;
  border-radius: 8px;
  background: #2563eb;
  color: #ffffff;
  border: none;
  font-size: 0.8rem;
  font-weight: 700;
  cursor: pointer;
  transition: background 0.15s ease;
}

.btn-start-custom:hover {
  background: #1d4ed8;
}

.btn-cancel-custom {
  padding: 7px 12px;
  border-radius: 8px;
  background: #f1f5f9;
  color: #64748b;
  border: 1px solid #e2e8f0;
  font-size: 0.8rem;
  font-weight: 600;
  cursor: pointer;
}

.btn-cancel-custom:hover {
  background: #e2e8f0;
  color: #0f172a;
}

/* Last break history row */
.last-break-history-row {
  display: flex;
  align-items: center;
  gap: 6px;
  font-size: 0.74rem;
  color: #64748b;
  padding-top: 4px;
}

.last-break-icon {
  font-size: 0.85rem;
}

.tag-overtime-record {
  margin-left: 6px;
  font-size: 0.65rem;
  font-weight: 800;
  background: #fee2e2;
  color: #dc2626;
  padding: 1px 6px;
  border-radius: 4px;
  text-transform: uppercase;
}

@media (max-width: 768px) {
  .agent-break-section {
    padding: 14px 16px;
  }
  .active-break-digits {
    font-size: 2.2rem;
  }
  .active-break-actions {
    width: 100%;
    justify-content: stretch;
  }
  .active-break-actions .btn-break-ctrl {
    flex: 1;
    justify-content: center;
  }
  .top-bar-left {
    display: none !important;
  }
  .bmkg-card-top-bar {
    padding: 8px 10px !important;
  }
  .hide-on-mobile {
    display: none !important;
  }
  .bmkg-digits {
    font-size: clamp(2.4rem, 11vw, 3.2rem) !important;
  }
  .break-presets-row {
    display: grid !important;
    grid-template-columns: repeat(2, 1fr) !important;
    gap: 8px !important;
    width: 100% !important;
  }
  .preset-group-label {
    grid-column: 1 / -1;
    font-size: 0.75rem !important;
    font-weight: 700;
    color: #64748b;
    margin-bottom: 2px;
  }
  .btn-preset-pill {
    width: 100% !important;
    padding: 10px 8px !important;
    border-radius: 12px !important;
    display: flex !important;
    flex-direction: column !important;
    align-items: center !important;
    justify-content: center !important;
    text-align: center !important;
    gap: 2px !important;
    min-height: 68px !important;
    box-sizing: border-box !important;
  }
  .preset-pill-icon {
    font-size: 1.25rem !important;
    margin-bottom: 2px;
  }
  .preset-pill-title {
    font-size: 0.84rem !important;
    font-weight: 800 !important;
    color: #0f172a;
  }
  .preset-pill-sub {
    font-size: 0.65rem !important;
    color: #64748b;
  }
  .bmkg-clock-only-actions {
    display: flex !important;
    flex-direction: row !important;
    justify-content: space-between !important;
    align-items: center !important;
    width: 100% !important;
    border-top: 1px dashed #e2e8f0 !important;
    padding-top: 10px !important;
    margin-top: 8px !important;
  }
  .toggle-label-text {
    white-space: nowrap !important;
    font-size: 0.78rem !important;
  }
}
</style>
