<script setup>
import { ref, computed } from 'vue';
import { getFinalShiftBadgeClass, getFinalShiftLabel } from '../utils/finalScheduleHelper';

const props = defineProps({
  layananHistory: {
    type: Array,
    default: () => [],
  },
  scheduleHistory: {
    type: Array,
    default: () => [],
  },
  loading: {
    type: Boolean,
    default: false,
  },
  initialTab: {
    type: String,
    default: 'layanan',
  },
  showTabs: {
    type: Boolean,
    default: true,
  },
});

const activeTab = ref(props.initialTab === 'jadwal' ? 'jadwal' : 'layanan');
const expandedEntryIds = ref({});

function toggleEntryExpand(entryId) {
  expandedEntryIds.value = {
    ...expandedEntryIds.value,
    [entryId]: !expandedEntryIds.value[entryId],
  };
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

function getSourceLabel(src) {
  switch (String(src || '').toLowerCase()) {
    case 'import_naker': return 'Upload Data Naker';
    case 'import_rollback': return 'Tarik Data / Rollback Upload';
    case 'jadwal_final': return 'Upload Jadwal Final';
    case 'manual_dc': return 'Update Manual DC';
    default: return 'Sistem';
  }
}

function getEventBadgeMeta(evType) {
  switch (String(evType || '').toLowerCase()) {
    case 'pemutusan_mendadak':
      return { label: 'Pemutusan Mendadak', cls: 'ev-resign' };
    case 'resign':
      return { label: 'Resign / Eliminasi', cls: 'ev-resign' };
    case 'role_and_layanan_changed':
      return { label: 'Mutasi & Assesment', cls: 'ev-role' };
    case 'role_changed':
      return { label: 'Assesment Role', cls: 'ev-role' };
    case 'layanan_changed':
    case 'pindah_layanan':
      return { label: 'Pindah Layanan', cls: 'ev-layanan' };
    case 'tl_changed':
      return { label: 'Ganti Team Leader', cls: 'ev-tl' };
    case 'import_rollback':
      return { label: 'Tarik Data / Rollback', cls: 'ev-rollback' };
    case 'reactivated':
      return { label: 'Aktifkan Kembali', cls: 'ev-ok' };
    case 'baru':
      return { label: 'Terdaftar Baru', cls: 'ev-ok' };
    default:
      return { label: 'Pembaruan Data', cls: 'ev-default' };
  }
}

function sortedDaysKeys(daysObj) {
  if (!daysObj || typeof daysObj !== 'object') return [];
  return Object.keys(daysObj)
    .map(Number)
    .filter(n => Number.isFinite(n) && n >= 1 && n <= 31)
    .sort((a, b) => a - b);
}

const layananCount = computed(() => props.layananHistory?.length || 0);
const scheduleCount = computed(() => props.scheduleHistory?.length || 0);
</script>

<template>
  <div class="nht-wrap">
    <div v-if="showTabs" class="nht-tabs" role="tablist">
      <button
        type="button"
        class="nht-tab-btn"
        :class="{ active: activeTab === 'layanan' }"
        @click="activeTab = 'layanan'"
      >
        <span>History Layanan &amp; Mutasi</span>
        <span class="nht-count-pill">{{ layananCount }}</span>
      </button>
      <button
        type="button"
        class="nht-tab-btn"
        :class="{ active: activeTab === 'jadwal' }"
        @click="activeTab = 'jadwal'"
      >
        <span>History Jadwal Terupload</span>
        <span class="nht-count-pill">{{ scheduleCount }}</span>
      </button>
    </div>

    <div v-if="loading" class="nht-state-box">
      Memuat riwayat naker...
    </div>

    <!-- TAB 1: HISTORY LAYANAN & MUTASI -->
    <div v-else-if="activeTab === 'layanan'" class="nht-tab-body">
      <div v-if="!layananHistory || layananHistory.length === 0" class="nht-empty">
        Belum ada catatan perubahan layanan atau mutasi untuk naker ini.
      </div>
      <div v-else class="nht-timeline">
        <div
          v-for="(item, idx) in layananHistory"
          :key="'hl-' + idx"
          class="nht-tl-item"
        >
          <div class="nht-tl-dot" :class="getEventBadgeMeta(item.event_type).cls"></div>
          <div class="nht-tl-card">
            <div class="nht-tl-top">
              <div class="nht-tl-badges">
                <span class="nht-ev-badge" :class="getEventBadgeMeta(item.event_type).cls">
                  {{ getEventBadgeMeta(item.event_type).label }}
                </span>
                <span class="nht-src-badge">{{ getSourceLabel(item.source) }}</span>
                <span v-if="item.period_label" class="nht-period-badge">{{ item.period_label }}</span>
              </div>
              <span class="nht-time-txt">{{ formatDateTimeId(item.changed_at) }}</span>
            </div>

            <div class="nht-tl-transition" v-if="item.from_jabatan || item.to_jabatan">
              <span class="nht-lay-old">{{ item.from_jabatan || '-' }}</span>
              <span class="nht-arrow">&rarr;</span>
              <span class="nht-lay-new" :class="{ 'is-resign': item.to_jabatan === 'RESIGN' }">
                {{ item.to_jabatan || '-' }}
              </span>
            </div>

            <div v-if="item.from_role && item.to_role && item.from_role !== item.to_role" class="nht-tl-sub">
              Role: <strong>{{ item.from_role }}</strong> &rarr; <strong>{{ item.to_role }}</strong>
            </div>
            <div v-if="item.effective_from" class="nht-tl-sub is-warn">
              Tereliminasi otomatis mulai: <strong>{{ item.effective_from }}</strong>
            </div>
            <p v-if="item.notes" class="nht-tl-notes">{{ item.notes }}</p>
            <div v-if="item.changed_by" class="nht-tl-actor">Oleh: {{ item.changed_by }}</div>
          </div>
        </div>
      </div>
    </div>

    <!-- TAB 2: HISTORY SETIAP JADWAL FINAL YANG DIUPLOAD -->
    <div v-else class="nht-tab-body">
      <div v-if="!scheduleHistory || scheduleHistory.length === 0" class="nht-empty">
        Belum ada riwayat Jadwal Final yang diupload untuk naker ini.
      </div>
      <div v-else class="nht-sched-list">
        <div
          v-for="row in scheduleHistory"
          :key="'hs-' + row.entry_id"
          class="nht-sched-card"
          :class="{ 'is-resign-row': row.is_resigned }"
        >
          <div class="nht-sched-head">
            <div class="nht-sched-title-col">
              <div class="nht-sched-title-row">
                <strong class="nht-sched-period">{{ row.periode_label }}</strong>
                <span v-if="row.is_resigned" class="nht-ev-badge ev-resign">RESIGN</span>
                <span v-else-if="row.change_status === 'pindah_layanan'" class="nht-ev-badge ev-layanan">Pindah Layanan</span>
                <span v-else-if="row.change_status === 'baru'" class="nht-ev-badge ev-ok">Baru</span>
                <span v-else class="nht-ev-badge ev-default">Terjadwal</span>
              </div>
              <div class="nht-sched-meta">
                <span>{{ row.schedule_title }}</span>
                <span v-if="row.original_filename"> &bull; File: <code>{{ row.original_filename }}</code></span>
              </div>
              <div class="nht-sched-layanan">
                <strong>{{ row.layanan }}</strong>
                <span v-if="row.prev_layanan && row.prev_layanan !== row.layanan" class="nht-prev-lay">
                  (sebelumnya: {{ row.prev_layanan }})
                </span>
                <span v-if="row.team_leader"> &bull; TL: {{ row.team_leader }}</span>
              </div>
            </div>

            <div class="nht-sched-right">
              <div class="nht-sched-kpis">
                <span class="nht-kpi-pill is-work">{{ row.total_hari_kerja || 0 }} Kerja</span>
                <span class="nht-kpi-pill is-off">{{ row.off_days || 0 }} OFF</span>
                <span v-if="row.cuti_days > 0" class="nht-kpi-pill is-cuti">{{ row.cuti_days }} Cuti</span>
              </div>
              <div class="nht-time-txt">Diunggah: {{ formatDateTimeId(row.uploaded_at) }}</div>
              <button
                type="button"
                class="nht-btn-expand"
                @click="toggleEntryExpand(row.entry_id)"
              >
                {{ expandedEntryIds[row.entry_id] ? 'Tutup Shift Harian' : 'Lihat Shift 1–31' }}
              </button>
            </div>
          </div>

          <p v-if="row.change_notes" class="nht-sched-note">{{ row.change_notes }}</p>

          <!-- Expandable 1-31 Daily Shift Strip -->
          <div v-if="expandedEntryIds[row.entry_id]" class="nht-days-strip">
            <div
              v-for="dNum in sortedDaysKeys(row.days)"
              :key="'d-' + row.entry_id + '-' + dNum"
              class="nht-day-cell"
              :title="`Tgl ${dNum}: ${getFinalShiftLabel(row.days[dNum] ?? row.days[String(dNum)])}`"
            >
              <span class="nht-day-num">{{ dNum }}</span>
              <span class="fs-badge" :class="getFinalShiftBadgeClass(row.days[dNum] ?? row.days[String(dNum)])">
                {{ row.days[dNum] ?? row.days[String(dNum)] }}
              </span>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped>
.nht-wrap {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.nht-tabs {
  display: flex;
  gap: 8px;
  border-bottom: 1px solid #e2e8f0;
  padding-bottom: 8px;
  flex-wrap: wrap;
}

.nht-tab-btn {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 6px 12px;
  border-radius: 9px;
  border: 1px solid #e2e8f0;
  background: #f8fafc;
  color: #475569;
  font-size: 0.8rem;
  font-weight: 700;
  cursor: pointer;
  transition: all 0.15s ease;
}

.nht-tab-btn.active {
  background: #eff6ff;
  border-color: #3b82f6;
  color: #1d4ed8;
}

.nht-count-pill {
  background: #e2e8f0;
  color: #334155;
  padding: 1px 7px;
  border-radius: 99px;
  font-size: 0.72rem;
  font-weight: 800;
}

.nht-tab-btn.active .nht-count-pill {
  background: #2563eb;
  color: #ffffff;
}

.nht-state-box,
.nht-empty {
  padding: 20px;
  text-align: center;
  background: #f8fafc;
  border: 1px dashed #cbd5e1;
  border-radius: 10px;
  color: #64748b;
  font-size: 0.84rem;
}

.nht-timeline {
  display: flex;
  flex-direction: column;
  gap: 10px;
  position: relative;
  padding-left: 16px;
}

.nht-timeline::before {
  content: '';
  position: absolute;
  left: 5px;
  top: 8px;
  bottom: 8px;
  width: 2px;
  background: #e2e8f0;
}

.nht-tl-item {
  position: relative;
}

.nht-tl-dot {
  position: absolute;
  left: -15px;
  top: 12px;
  width: 10px;
  height: 10px;
  border-radius: 50%;
  background: #3b82f6;
  border: 2px solid #ffffff;
  box-shadow: 0 0 0 1px #cbd5e1;
}

.nht-tl-dot.ev-resign { background: #dc2626; }
.nht-tl-dot.ev-layanan { background: #0284c7; }
.nht-tl-dot.ev-role { background: #d97706; }
.nht-tl-dot.ev-rollback { background: #e11d48; }
.nht-tl-dot.ev-ok { background: #16a34a; }

.nht-tl-card {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
  padding: 10px 12px;
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.nht-tl-top {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.nht-tl-badges {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  align-items: center;
}

.nht-ev-badge {
  font-size: 0.7rem;
  font-weight: 800;
  padding: 2px 8px;
  border-radius: 99px;
}

.nht-ev-badge.ev-resign { background: #fef2f2; color: #b91c1c; border: 1px solid #fecaca; }
.nht-ev-badge.ev-layanan { background: #e0f2fe; color: #0369a1; border: 1px solid #bae6fd; }
.nht-ev-badge.ev-role { background: #fef3c7; color: #92400e; border: 1px solid #fde68a; }
.nht-ev-badge.ev-tl { background: #f3e8ff; color: #6b21a8; border: 1px solid #e9d5ff; }
.nht-ev-badge.ev-rollback { background: #fff1f2; color: #be123c; border: 1px solid #fecdd3; }
.nht-ev-badge.ev-ok { background: #dcfce7; color: #166534; border: 1px solid #bbf7d0; }
.nht-ev-badge.ev-default { background: #f1f5f9; color: #475569; border: 1px solid #e2e8f0; }

.nht-src-badge {
  font-size: 0.7rem;
  font-weight: 700;
  background: #f1f5f9;
  color: #475569;
  padding: 2px 7px;
  border-radius: 6px;
}

.nht-period-badge {
  font-size: 0.7rem;
  font-weight: 700;
  background: #eff6ff;
  color: #1d4ed8;
  padding: 2px 7px;
  border-radius: 6px;
}

.nht-time-txt {
  font-size: 0.72rem;
  color: #64748b;
}

.nht-tl-transition {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px;
  font-size: 0.82rem;
}

.nht-lay-old {
  color: #64748b;
  font-weight: 600;
}

.nht-arrow {
  color: #94a3b8;
  font-weight: 800;
}

.nht-lay-new {
  color: #0f172a;
  font-weight: 800;
}

.nht-lay-new.is-resign {
  color: #dc2626;
}

.nht-tl-sub {
  font-size: 0.78rem;
  color: #475569;
}

.nht-tl-sub.is-warn {
  color: #b91c1c;
}

.nht-tl-notes {
  margin: 0;
  font-size: 0.78rem;
  color: #334155;
  line-height: 1.4;
}

.nht-tl-actor {
  font-size: 0.71rem;
  color: #94a3b8;
}

.nht-sched-list {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.nht-sched-card {
  border: 1px solid #e2e8f0;
  border-radius: 10px;
  padding: 12px;
  background: #ffffff;
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.nht-sched-card.is-resign-row {
  border-color: #fecaca;
  background: #fffafa;
}

.nht-sched-head {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  gap: 12px;
  flex-wrap: wrap;
}

.nht-sched-title-col {
  display: flex;
  flex-direction: column;
  gap: 3px;
}

.nht-sched-title-row {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
}

.nht-sched-period {
  font-size: 0.9rem;
  color: #0f172a;
}

.nht-sched-meta {
  font-size: 0.76rem;
  color: #64748b;
}

.nht-sched-layanan {
  font-size: 0.8rem;
  color: #1e293b;
}

.nht-prev-lay {
  color: #0284c7;
  font-weight: 600;
  margin-left: 4px;
}

.nht-sched-right {
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  gap: 4px;
}

.nht-sched-kpis {
  display: flex;
  gap: 5px;
  flex-wrap: wrap;
}

.nht-kpi-pill {
  font-size: 0.7rem;
  font-weight: 800;
  padding: 2px 7px;
  border-radius: 6px;
}

.nht-kpi-pill.is-work { background: #ecfdf5; color: #047857; }
.nht-kpi-pill.is-off { background: #f1f5f9; color: #334155; }
.nht-kpi-pill.is-cuti { background: #f3e8ff; color: #7e22ce; }

.nht-btn-expand {
  border: 1px solid #cbd5e1;
  background: #f8fafc;
  color: #334155;
  font-size: 0.74rem;
  font-weight: 700;
  padding: 4px 10px;
  border-radius: 7px;
  cursor: pointer;
}

.nht-btn-expand:hover {
  background: #eff6ff;
  border-color: #93c5fd;
  color: #1d4ed8;
}

.nht-sched-note {
  margin: 0;
  font-size: 0.76rem;
  color: #475569;
  background: #f8fafc;
  padding: 6px 9px;
  border-radius: 7px;
}

.nht-days-strip {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(66px, 1fr));
  gap: 6px;
  padding-top: 8px;
  border-top: 1px dashed #e2e8f0;
}

.nht-day-cell {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 4px;
  background: #f8fafc;
  padding: 5px 4px;
  border-radius: 7px;
  border: 1px solid #e2e8f0;
}

.nht-day-num {
  font-size: 0.66rem;
  font-weight: 700;
  color: #64748b;
}

.nht-day-cell .fs-badge {
  display: inline-block;
  padding: 2px 6px;
  border-radius: 5px;
  font-size: 0.66rem;
  font-weight: 800;
  line-height: 1.2;
  white-space: nowrap;
}

.nht-day-cell .fs-badge-shift { background: #ecfdf5; color: #047857; border: 1px solid #a7f3d0; }
.nht-day-cell .fs-badge-po { background: #ffedd5; color: #c2410c; border: 1px solid #fdba74; }
.nht-day-cell .fs-badge-fg { background: #fef9c3; color: #a16207; border: 1px solid #fde047; }
.nht-day-cell .fs-badge-ai { background: #f8fafc; color: #334155; border: 1px solid #cbd5e1; }
.nht-day-cell .fs-badge-off { background: #0f172a; color: #ffffff; }
.nht-day-cell .fs-badge-cuti { background: #9333ea; color: #ffffff; }
.nht-day-cell .fs-badge-ctd { background: #e11d48; color: #ffffff; }
.nht-day-cell .fs-badge-ctsk { background: #84cc16; color: #1a2e05; }
.nht-day-cell .fs-badge-tr { background: #e0f2fe; color: #0369a1; border: 1px solid #bae6fd; }
.nht-day-cell .fs-badge-resign { background: #fef2f2; color: #b91c1c; border: 1px solid #fecaca; }
</style>
