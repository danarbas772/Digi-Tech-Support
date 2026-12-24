<script setup>
import { computed } from 'vue';

const props = defineProps({
  profile: {
    type: Object,
    required: true,
  },
  periodLabel: {
    type: String,
    default: '',
  },
  compact: {
    type: Boolean,
    default: false,
  },
});

const user = computed(() => props.profile?.user || {});
const kedisiplinan = computed(() => props.profile?.categories?.kedisiplinan || {});
const produktivitas = computed(() => props.profile?.categories?.produktivitas || {});
const kinerjaLayanan = computed(() => props.profile?.categories?.kinerja_layanan || {});

const initials = computed(() => {
  const name = String(user.value?.name || 'U').trim();
  const parts = name.split(/\s+/).filter(Boolean);
  if (parts.length >= 2) return (parts[0][0] + parts[1][0]).toUpperCase();
  return name.slice(0, 2).toUpperCase();
});

const roleText = computed(() => {
  const roles = user.value?.roles;
  if (Array.isArray(roles) && roles.length > 0) return roles.join(', ');
  return '-';
});

function formatPct(value) {
  if (value === null || value === undefined || Number.isNaN(Number(value))) return '-';
  return `${Number(value).toFixed(2)}%`;
}

function scoreTone(value) {
  if (value === null || value === undefined || Number.isNaN(Number(value))) return 'tone-neutral';
  const n = Number(value);
  if (n >= 95) return 'tone-good';
  if (n >= 85) return 'tone-warn';
  return 'tone-bad';
}

function clampPct(value) {
  const n = Number(value);
  if (Number.isNaN(n)) return 0;
  return Math.max(0, Math.min(100, n));
}
</script>

<template>
  <div class="pa-profile-wrap" :class="{ 'is-compact': compact }">
    <!-- Profile Identity Card -->
    <div class="pa-identity-card">
      <div class="pa-id-left">
        <div class="pa-avatar">{{ initials }}</div>
        <div class="pa-id-main">
          <div class="pa-name-row">
            <h3 class="pa-user-name">{{ user.name || '-' }}</h3>
            <span class="pa-chip chip-role">{{ roleText }}</span>
            <span v-if="user.is_resigned" class="pa-chip chip-resign">Resign</span>
          </div>
          <p class="pa-user-email">{{ user.email || '-' }}</p>
        </div>
      </div>

      <div class="pa-meta-grid">
        <div class="pa-meta-item">
          <span class="pa-meta-label">Under TL</span>
          <strong class="pa-meta-value">{{ user.team_leader || '-' }}</strong>
        </div>
        <div class="pa-meta-item">
          <span class="pa-meta-label">Layanan</span>
          <strong class="pa-meta-value">{{ user.layanan || '-' }}</strong>
        </div>
        <div class="pa-meta-item">
          <span class="pa-meta-label">Site</span>
          <strong class="pa-meta-value">{{ user.site || '-' }}</strong>
        </div>
        <div class="pa-meta-item">
          <span class="pa-meta-label">Jabatan</span>
          <strong class="pa-meta-value">{{ user.jabatan || '-' }}</strong>
        </div>
        <div class="pa-meta-item">
          <span class="pa-meta-label">Finger ID</span>
          <strong class="pa-meta-value">{{ user.finger_id || '-' }}</strong>
        </div>
        <div class="pa-meta-item">
          <span class="pa-meta-label">Periode PA</span>
          <strong class="pa-meta-value">{{ periodLabel || '-' }}</strong>
        </div>
      </div>
    </div>

    <!-- 3 Category Cards -->
    <div class="pa-category-grid">
      <!-- 1. KEDISIPLINAN -->
      <article class="pa-cat-card cat-kedisiplinan">
        <div class="pa-cat-head">
          <div class="pa-cat-title-wrap">
            <div class="pa-cat-icon icon-blue">
              <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <circle cx="12" cy="12" r="10"></circle>
                <polyline points="12 6 12 12 16 14"></polyline>
              </svg>
            </div>
            <div>
              <h4 class="pa-cat-title">Kedisiplinan</h4>
              <p class="pa-cat-sub">Kehadiran, ketepatan hadir & absensi</p>
            </div>
          </div>
          <span class="pa-source-badge" :class="kedisiplinan.has_data ? 'is-live' : 'is-pending'">
            {{ kedisiplinan.has_data ? 'Data Labul' : 'Belum Ada Data' }}
          </span>
        </div>

        <template v-if="kedisiplinan.has_data">
          <div class="pa-progress-group">
            <div class="pa-progress-item">
              <div class="pa-progress-label">
                <span>Kehadiran (Tanpa Cuti)</span>
                <strong :class="scoreTone(kedisiplinan.kehadiran_pct)">
                  {{ formatPct(kedisiplinan.kehadiran_pct) }}
                </strong>
              </div>
              <div class="pa-bar-track">
                <div
                  class="pa-bar-fill"
                  :class="scoreTone(kedisiplinan.kehadiran_pct)"
                  :style="{ width: clampPct(kedisiplinan.kehadiran_pct) + '%' }"
                ></div>
              </div>
            </div>

            <div class="pa-progress-item">
              <div class="pa-progress-label">
                <span>Kehadiran (Dengan Cuti)</span>
                <strong :class="scoreTone(kedisiplinan.kehadiran_dengan_cuti_pct)">
                  {{ formatPct(kedisiplinan.kehadiran_dengan_cuti_pct) }}
                </strong>
              </div>
              <div class="pa-bar-track">
                <div
                  class="pa-bar-fill"
                  :class="scoreTone(kedisiplinan.kehadiran_dengan_cuti_pct)"
                  :style="{ width: clampPct(kedisiplinan.kehadiran_dengan_cuti_pct) + '%' }"
                ></div>
              </div>
            </div>

            <div class="pa-progress-item">
              <div class="pa-progress-label">
                <span>Ketepatan Hadir</span>
                <strong :class="scoreTone(kedisiplinan.ketepatan_hadir_pct)">
                  {{ formatPct(kedisiplinan.ketepatan_hadir_pct) }}
                </strong>
              </div>
              <div class="pa-bar-track">
                <div
                  class="pa-bar-fill"
                  :class="scoreTone(kedisiplinan.ketepatan_hadir_pct)"
                  :style="{ width: clampPct(kedisiplinan.ketepatan_hadir_pct) + '%' }"
                ></div>
              </div>
            </div>
          </div>

          <div class="pa-mini-stats">
            <div class="pa-stat-box">
              <span>Hari Kerja</span>
              <strong>{{ kedisiplinan.total_hari_kerja }}</strong>
            </div>
            <div class="pa-stat-box">
              <span>Telat (x)</span>
              <strong>{{ kedisiplinan.jumlah_telat }}</strong>
            </div>
            <div class="pa-stat-box">
              <span>Menit Telat</span>
              <strong>{{ kedisiplinan.total_late_minutes }}m</strong>
            </div>
          </div>

          <div class="pa-absen-grid">
            <div class="pa-absen-chip"><span>SK</span><strong>{{ kedisiplinan.sk_days }}</strong></div>
            <div class="pa-absen-chip"><span>IZ</span><strong>{{ kedisiplinan.iz_days }}</strong></div>
            <div class="pa-absen-chip"><span>IK</span><strong>{{ kedisiplinan.ik_days }}</strong></div>
            <div class="pa-absen-chip"><span>AL</span><strong>{{ kedisiplinan.al_days }}</strong></div>
            <div class="pa-absen-chip"><span>Cuti</span><strong>{{ kedisiplinan.cuti_days }}</strong></div>
            <div class="pa-absen-chip"><span>CTSK</span><strong>{{ kedisiplinan.ctsk_days }}</strong></div>
            <div class="pa-absen-chip"><span>CTD</span><strong>{{ kedisiplinan.ctd_days }}</strong></div>
            <div class="pa-absen-chip"><span>TR</span><strong>{{ kedisiplinan.tr_days }}</strong></div>
          </div>

          <div v-if="kedisiplinan.catatan || kedisiplinan.ket_telat || kedisiplinan.ket_sakit_ctd" class="pa-note-box">
            <div v-if="kedisiplinan.catatan"><strong>Catatan:</strong> {{ kedisiplinan.catatan }}</div>
            <div v-if="kedisiplinan.ket_telat"><strong>Ket. Telat:</strong> {{ kedisiplinan.ket_telat }}</div>
            <div v-if="kedisiplinan.ket_sakit_ctd"><strong>Ket. Sakit/CTD:</strong> {{ kedisiplinan.ket_sakit_ctd }}</div>
          </div>
        </template>

        <template v-else>
          <div class="pa-empty-cat">
            <p>Data Labul untuk periode <strong>{{ periodLabel }}</strong> belum tersedia pada akun ini.</p>
          </div>
        </template>

        <div v-if="kedisiplinan.cuti_tahunan" class="pa-cat-foot">
          <span>Hak Cuti: <strong>{{ kedisiplinan.cuti_tahunan.hak_cuti }}</strong></span>
          <span>Terpakai: <strong>{{ kedisiplinan.cuti_tahunan.cuti_diambil }}</strong></span>
          <span>Sisa: <strong>{{ kedisiplinan.cuti_tahunan.sisa_cuti }}</strong></span>
        </div>
      </article>

      <!-- 2. PRODUKTIVITAS -->
      <article class="pa-cat-card cat-produktivitas">
        <div class="pa-cat-head">
          <div class="pa-cat-title-wrap">
            <div class="pa-cat-icon icon-purple">
              <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <polyline points="22 12 18 12 15 21 9 3 6 12 2 12"></polyline>
              </svg>
            </div>
            <div>
              <h4 class="pa-cat-title">Produktivitas</h4>
              <p class="pa-cat-sub">Volume kerja & pencapaian target</p>
            </div>
          </div>
          <span class="pa-source-badge is-pending">
            {{ produktivitas.has_data ? 'Terisi' : 'Menunggu Tarikan' }}
          </span>
        </div>

        <div class="pa-metric-list">
          <div
            v-for="(metric, idx) in (produktivitas.metrics || [])"
            :key="idx"
            class="pa-metric-row"
          >
            <span class="pa-metric-name">{{ metric.label }}</span>
            <strong class="pa-metric-val">
              {{ metric.value !== null && metric.value !== undefined ? `${metric.value}${metric.unit || ''}` : '-' }}
            </strong>
          </div>
        </div>

        <div class="pa-note-box is-soft">
          {{ produktivitas.note || 'Data produktivitas akan tampil setelah file data tarikan diunggah.' }}
        </div>
      </article>

      <!-- 3. KINERJA LAYANAN -->
      <article class="pa-cat-card cat-kinerja">
        <div class="pa-cat-head">
          <div class="pa-cat-title-wrap">
            <div class="pa-cat-icon icon-emerald">
              <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z"></path>
              </svg>
            </div>
            <div>
              <h4 class="pa-cat-title">Kinerja Layanan</h4>
              <p class="pa-cat-sub">Kualitas layanan, CSAT & SLA</p>
            </div>
          </div>
          <span class="pa-source-badge is-pending">
            {{ kinerjaLayanan.has_data ? 'Terisi' : 'Menunggu Tarikan' }}
          </span>
        </div>

        <div class="pa-metric-list">
          <div
            v-for="(metric, idx) in (kinerjaLayanan.metrics || [])"
            :key="idx"
            class="pa-metric-row"
          >
            <span class="pa-metric-name">{{ metric.label }}</span>
            <strong class="pa-metric-val">
              {{ metric.value !== null && metric.value !== undefined ? `${metric.value}${metric.unit || ''}` : '-' }}
            </strong>
          </div>
        </div>

        <div class="pa-note-box is-soft">
          {{ kinerjaLayanan.note || 'Data kinerja layanan akan tampil setelah file data tarikan diunggah.' }}
        </div>
      </article>
    </div>
  </div>
</template>

<style scoped>
.pa-profile-wrap {
  display: flex;
  flex-direction: column;
  gap: 18px;
}

.pa-identity-card {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 14px;
  padding: 20px;
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 18px;
}

.pa-id-left {
  display: flex;
  align-items: center;
  gap: 14px;
  min-width: 240px;
}

.pa-avatar {
  width: 54px;
  height: 54px;
  border-radius: 14px;
  background: linear-gradient(135deg, #2563eb 0%, #1d4ed8 100%);
  color: #ffffff;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 1.15rem;
  font-weight: 800;
  flex-shrink: 0;
}

.pa-id-main {
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.pa-name-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}

.pa-user-name {
  margin: 0;
  font-size: 1.15rem;
  font-weight: 800;
  color: #0f172a;
}

.pa-user-email {
  margin: 0;
  font-size: 0.84rem;
  color: #64748b;
}

.pa-chip {
  display: inline-flex;
  align-items: center;
  padding: 2px 9px;
  border-radius: 999px;
  font-size: 0.72rem;
  font-weight: 700;
}

.chip-role {
  background: #eff6ff;
  color: #1d4ed8;
  border: 1px solid #bfdbfe;
}

.chip-resign {
  background: #fef2f2;
  color: #b91c1c;
  border: 1px solid #fecaca;
}

.pa-meta-grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(120px, 1fr));
  gap: 10px 18px;
  flex: 1;
  min-width: 280px;
}

.pa-meta-item {
  display: flex;
  flex-direction: column;
  gap: 2px;
  padding: 8px 10px;
  border-radius: 9px;
  background: #f8fafc;
  border: 1px solid #f1f5f9;
}

.pa-meta-label {
  font-size: 0.7rem;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.04em;
  color: #94a3b8;
}

.pa-meta-value {
  font-size: 0.84rem;
  font-weight: 700;
  color: #1e293b;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.pa-category-grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 16px;
}

.pa-cat-card {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 14px;
  padding: 18px;
  display: flex;
  flex-direction: column;
  gap: 14px;
  border-top: 4px solid #cbd5e1;
}

.cat-kedisiplinan { border-top-color: #2563eb; }
.cat-produktivitas { border-top-color: #7c3aed; }
.cat-kinerja { border-top-color: #059669; }

.pa-cat-head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 10px;
}

.pa-cat-title-wrap {
  display: flex;
  align-items: center;
  gap: 10px;
}

.pa-cat-icon {
  width: 38px;
  height: 38px;
  border-radius: 10px;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}

.icon-blue { background: #eff6ff; color: #2563eb; }
.icon-purple { background: #f5f3ff; color: #7c3aed; }
.icon-emerald { background: #ecfdf5; color: #059669; }

.pa-cat-title {
  margin: 0;
  font-size: 1rem;
  font-weight: 800;
  color: #0f172a;
}

.pa-cat-sub {
  margin: 2px 0 0;
  font-size: 0.76rem;
  color: #64748b;
}

.pa-source-badge {
  display: inline-flex;
  align-items: center;
  padding: 3px 8px;
  border-radius: 999px;
  font-size: 0.68rem;
  font-weight: 700;
  white-space: nowrap;
}

.pa-source-badge.is-live {
  background: #ecfdf5;
  color: #047857;
  border: 1px solid #a7f3d0;
}

.pa-source-badge.is-pending {
  background: #fffbeb;
  color: #b45309;
  border: 1px solid #fde68a;
}

.pa-progress-group {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.pa-progress-item {
  display: flex;
  flex-direction: column;
  gap: 5px;
}

.pa-progress-label {
  display: flex;
  justify-content: space-between;
  font-size: 0.8rem;
  color: #334155;
}

.pa-bar-track {
  width: 100%;
  height: 8px;
  border-radius: 999px;
  background: #e2e8f0;
  overflow: hidden;
}

.pa-bar-fill {
  height: 100%;
  border-radius: 999px;
  transition: width 0.25s ease;
}

.tone-good { color: #059669; }
.tone-warn { color: #d97706; }
.tone-bad { color: #dc2626; }
.tone-neutral { color: #64748b; }

.pa-bar-fill.tone-good { background: #10b981; }
.pa-bar-fill.tone-warn { background: #f59e0b; }
.pa-bar-fill.tone-bad { background: #ef4444; }
.pa-bar-fill.tone-neutral { background: #94a3b8; }

.pa-mini-stats {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 8px;
}

.pa-stat-box {
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 9px;
  padding: 8px 10px;
  display: flex;
  flex-direction: column;
  gap: 2px;
  text-align: center;
}

.pa-stat-box span {
  font-size: 0.7rem;
  color: #64748b;
}

.pa-stat-box strong {
  font-size: 0.95rem;
  font-weight: 800;
  color: #0f172a;
}

.pa-absen-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 6px;
}

.pa-absen-chip {
  background: #f1f5f9;
  border-radius: 7px;
  padding: 5px 8px;
  display: flex;
  justify-content: space-between;
  align-items: center;
  font-size: 0.74rem;
  color: #475569;
}

.pa-absen-chip strong {
  color: #0f172a;
  font-weight: 800;
}

.pa-metric-list {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.pa-metric-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 11px 12px;
  border-radius: 10px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
}

.pa-metric-name {
  font-size: 0.83rem;
  color: #334155;
  font-weight: 600;
}

.pa-metric-val {
  font-size: 0.96rem;
  font-weight: 800;
  color: #0f172a;
}

.pa-empty-cat {
  border: 1px dashed #cbd5e1;
  border-radius: 10px;
  padding: 20px 14px;
  background: #f8fafc;
  text-align: center;
  font-size: 0.83rem;
  color: #64748b;
}

.pa-empty-cat p {
  margin: 0;
}

.pa-note-box {
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 9px;
  padding: 10px 12px;
  font-size: 0.78rem;
  line-height: 1.45;
  color: #475569;
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.pa-note-box.is-soft {
  background: #fafaf9;
  color: #64748b;
  margin-top: auto;
}

.pa-cat-foot {
  margin-top: auto;
  padding-top: 10px;
  border-top: 1px solid #e2e8f0;
  display: flex;
  justify-content: space-between;
  font-size: 0.78rem;
  color: #475569;
}

@media (max-width: 1180px) {
  .pa-category-grid {
    grid-template-columns: 1fr;
  }
}

@media (max-width: 768px) {
  .pa-meta-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
    min-width: 0;
    width: 100%;
  }
}
</style>
