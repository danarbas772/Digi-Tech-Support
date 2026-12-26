<script setup>
import { ref, computed, watch } from 'vue';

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
  editable: {
    type: Boolean,
    default: false,
  },
  saving: {
    type: Boolean,
    default: false,
  },
});

const emit = defineEmits(['save-realisasi']);

const LOCKED_CODES = new Set(['kehadiran', 'ketepatan_hadir']);
const draftValues = ref({});
const initialValues = ref({});

function isLockedIndicator(code) {
  return LOCKED_CODES.has(code);
}

function getInputUnitSuffix(item) {
  const unit = String(item?.satuan || '').toLowerCase();
  if (item?.display_as_pct || unit === 'persen') return '%';
  if (unit === 'detik') return 'dtk';
  if (unit === 'posting') return 'post';
  if (unit === 'aktivitas') return 'akt';
  if (unit === 'kegiatan') return 'keg';
  return '';
}

function getInputPlaceholder(item) {
  if (item?.code === 'pembinaan') return 'nilai';
  const unit = String(item?.satuan || '').toLowerCase();
  if (item?.display_as_pct || unit === 'persen') return '0 - 100';
  if (unit === 'detik') return 'detik';
  if (unit === 'posting') return 'jumlah';
  return 'nilai';
}

function parseDraftNumber(raw) {
  if (raw === null || raw === undefined) return null;
  const cleaned = String(raw).trim().replace(/%/g, '').replace(/\s+/g, '').replace(',', '.');
  if (cleaned === '') return null;
  const num = Number(cleaned);
  if (Number.isNaN(num) || num < 0) return null;
  return num;
}

function computeLiveRow(item) {
  if (!props.editable || isLockedIndicator(item.code)) {
    return item;
  }
  const raw = draftValues.value[item.code];
  const num = parseDraftNumber(raw);
  const zeroEqualsBobot = Boolean(item.zero_equals_bobot);

  if (num === null) {
    return {
      ...item,
      realisasi: null,
      nilai_antara: null,
      nilai_batas_bawah: null,
      nilai_antara_label: zeroEqualsBobot ? 'N/A' : null,
      nilai_batas_bawah_label: zeroEqualsBobot ? 'N/A' : null,
      feedback: null,
    };
  }

  const bobot = Number(item.bobot || 0);
  const target = Number(item.target || 0);
  const polaritas = String(item.polaritas || '');
  const formulaMode = String(item.formula_mode || '');

  if (zeroEqualsBobot && num === 0) {
    return {
      ...item,
      realisasi: 0,
      nilai_antara: null,
      nilai_batas_bawah: null,
      nilai_antara_label: 'N/A',
      nilai_batas_bawah_label: 'N/A',
      feedback: null,
    };
  }

  let rawAntara = 0;
  let rawBatas = 0;
  let feedback = '';

  if (polaritas === 'Positif' || formulaMode === 'positive_ratio') {
    rawAntara = target > 0 ? (num / target) * bobot : bobot;
    rawBatas = Math.min(Math.max(rawAntara, 0), bobot);
    feedback = num >= target ? 'Sudah tercapai' : 'Belum tercapai';
  } else {
    if (target <= 0) {
      rawAntara = num <= 0 ? bobot : 0;
    } else {
      rawAntara = bobot - (((num - target) / target) * bobot);
    }
    rawBatas = Math.min(Math.max(rawAntara, 0), bobot);
    feedback = num <= target ? 'Sudah tercapai' : 'Belum tercapai';
  }

  return {
    ...item,
    realisasi: num,
    nilai_antara: Number(rawAntara.toFixed(2)),
    nilai_batas_bawah: Number(rawBatas.toFixed(2)),
    nilai_antara_label: null,
    nilai_batas_bawah_label: null,
    feedback,
  };
}

const displayPaSections = computed(() => {
  return paSections.value.map((section) => ({
    ...section,
    items: (section.items || []).map((item) => computeLiveRow(item)),
  }));
});

const displayPaTotals = computed(() => {
  let bobot = 0;
  let activeBobot = 0;
  let nilaiAntara = 0;
  let nilaiBatasBawah = 0;
  let filled = 0;
  let scored = 0;
  let total = 0;

  for (const section of displayPaSections.value) {
    for (const item of section.items) {
      total++;
      const itemBobot = Number(item.bobot || 0);
      bobot += itemBobot;

      const excludedFromDenominator = Boolean(item.zero_equals_bobot)
        && (item.realisasi === null || item.realisasi === undefined || item.realisasi === '' || Number(item.realisasi) === 0);
      if (!excludedFromDenominator) {
        activeBobot += itemBobot;
      }

      if (item.nilai_antara !== null && item.nilai_antara !== undefined) {
        nilaiAntara += Number(item.nilai_antara);
        scored++;
      }
      if (item.nilai_batas_bawah !== null && item.nilai_batas_bawah !== undefined) {
        nilaiBatasBawah += Number(item.nilai_batas_bawah);
      }
      if (item.realisasi !== null && item.realisasi !== undefined && item.realisasi !== '' && !excludedFromDenominator) {
        filled++;
      }
    }
  }

  const finalAntara = scored > 0 && activeBobot > 0
    ? Number(((nilaiAntara / activeBobot) * 100).toFixed(2))
    : null;
  const finalBatas = scored > 0 && activeBobot > 0
    ? Number(((nilaiBatasBawah / activeBobot) * 100).toFixed(2))
    : null;

  return {
    bobot: Number(bobot.toFixed(2)),
    active_bobot: Number(activeBobot.toFixed(2)),
    nilai_antara: finalAntara,
    nilai_batas_bawah: finalBatas,
    filled_indicators: filled,
    total_indicators: total,
  };
});

function toDraftString(value) {
  if (value === null || value === undefined || value === '') return '';
  if (typeof value === 'string') return value;
  const num = Number(value);
  if (Number.isNaN(num)) return String(value);
  return Number.isInteger(num) ? String(num) : String(num).replace('.', ',');
}

function syncDraftFromProfile() {
  const next = {};
  const sections = props.profile?.pa_table?.sections || [];
  for (const section of sections) {
    for (const item of (section.items || [])) {
      if (isLockedIndicator(item.code)) continue;
      next[item.code] = toDraftString(item.realisasi);
    }
  }
  draftValues.value = { ...next };
  initialValues.value = { ...next };
}

watch(
  () => props.profile,
  () => {
    syncDraftFromProfile();
  },
  { immediate: true, deep: false }
);

const dirtyCodes = computed(() => {
  const changed = [];
  for (const key of Object.keys(draftValues.value)) {
    const curr = String(draftValues.value[key] ?? '').trim();
    const init = String(initialValues.value[key] ?? '').trim();
    if (curr !== init) {
      changed.push(key);
    }
  }
  return changed;
});

const hasDirtyChanges = computed(() => dirtyCodes.value.length > 0);

function setDraftNa(code) {
  draftValues.value = {
    ...draftValues.value,
    [code]: 'N/A',
  };
}

function resetDraft() {
  draftValues.value = { ...initialValues.value };
}

function emitSave() {
  if (!hasDirtyChanges.value || props.saving) return;
  const payload = {};
  for (const code of dirtyCodes.value) {
    payload[code] = draftValues.value[code];
  }
  emit('save-realisasi', payload);
}

const user = computed(() => props.profile?.user || {});
const kedisiplinan = computed(() => props.profile?.categories?.kedisiplinan || {});
const produktivitas = computed(() => props.profile?.categories?.produktivitas || {});
const kinerjaLayanan = computed(() => props.profile?.categories?.kinerja_layanan || {});
const paSections = computed(() => props.profile?.pa_table?.sections || []);
const paTotals = computed(() => props.profile?.pa_table?.totals || {
  bobot: 100,
  nilai_antara: null,
  nilai_batas_bawah: null,
  filled_indicators: 0,
  total_indicators: 11,
});
const templateLabel = computed(() => props.profile?.pa_table?.template_label || props.profile?.template_label || '');
const targetPa = computed(() => props.profile?.pa_table?.target_pa ?? 85);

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

const jabatanLayananLabel = computed(() => {
  return user.value?.layanan || user.value?.jabatan || '-';
});

function formatPct(value) {
  if (value === null || value === undefined || Number.isNaN(Number(value))) return '-';
  return `${Number(value).toFixed(2).replace('.', ',')}%`;
}

function formatIndicatorValue(value, satuan, displayAsPct = false) {
  if (value === null || value === undefined || value === '') return '';
  if (typeof value === 'string' && ['N/A', 'NA'].includes(value.trim().toUpperCase())) return 'N/A';
  if (Number.isNaN(Number(value))) return String(value);
  const unit = String(satuan || '').toLowerCase();
  const num = Number(value);
  if (displayAsPct || unit === 'persen') {
    return `${num.toFixed(2).replace('.', ',')}%`;
  }
  if (Number.isInteger(num)) {
    return String(num);
  }
  return num.toFixed(2).replace('.', ',');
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
          <span class="pa-meta-label">Jabatan &amp; Layanan</span>
          <strong class="pa-meta-value" :title="jabatanLayananLabel">{{ jabatanLayananLabel }}</strong>
        </div>
        <div class="pa-meta-item">
          <span class="pa-meta-label">NIK / Finger ID</span>
          <strong class="pa-meta-value">{{ user.nik || user.finger_id || '-' }}</strong>
        </div>
        <div class="pa-meta-item">
          <span class="pa-meta-label">Team Leader / Atasan</span>
          <strong class="pa-meta-value">{{ user.team_leader || '-' }}</strong>
        </div>
        <div class="pa-meta-item">
          <span class="pa-meta-label">Site</span>
          <strong class="pa-meta-value">{{ user.site || '-' }}</strong>
        </div>
        <div class="pa-meta-item">
          <span class="pa-meta-label">Periode PA</span>
          <strong class="pa-meta-value">{{ periodLabel || '-' }}</strong>
        </div>
        <div class="pa-meta-item">
          <span class="pa-meta-label">Indikator Terisi</span>
          <strong class="pa-meta-value">{{ paTotals.filled_indicators }} / {{ paTotals.total_indicators }}</strong>
        </div>
      </div>
    </div>

    <!-- 3 Category Summary Cards -->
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
              <h4 class="pa-cat-title">I. Kedisiplinan</h4>
              <p class="pa-cat-sub">Bobot 35,00% • Kehadiran dari Labul</p>
            </div>
          </div>
          <span class="pa-source-badge" :class="kedisiplinan.has_data ? 'is-live' : 'is-pending'">
            {{ kedisiplinan.has_data ? 'Data Labul' : 'Kosong' }}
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
              <span>Telat</span>
              <strong>{{ kedisiplinan.jumlah_telat }}x</strong>
            </div>
            <div class="pa-stat-box">
              <span>Menit Telat</span>
              <strong>{{ kedisiplinan.total_late_minutes }}m</strong>
            </div>
          </div>
        </template>

        <template v-else>
          <div class="pa-empty-cat">
            <p>Data Labul untuk periode <strong>{{ periodLabel }}</strong> belum tersedia.</p>
          </div>
        </template>

        <div v-if="kedisiplinan.cuti_tahunan" class="pa-cat-foot">
          <span>Hak Cuti: <strong>{{ kedisiplinan.cuti_tahunan.hak_cuti }}</strong></span>
          <span>Pakai: <strong>{{ kedisiplinan.cuti_tahunan.cuti_diambil }}</strong></span>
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
              <h4 class="pa-cat-title">II. Produktivitas</h4>
              <p class="pa-cat-sub">Bobot {{ formatPct(produktivitas.bobot ?? 35) }} • Sesuai Layanan</p>
            </div>
          </div>
          <span class="pa-source-badge is-pending">
            {{ produktivitas.has_data ? 'Terisi' : 'Belum Ada Data' }}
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
          {{ produktivitas.note }}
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
              <h4 class="pa-cat-title">III. Kinerja Layanan</h4>
              <p class="pa-cat-sub">Bobot {{ formatPct(kinerjaLayanan.bobot ?? 30) }} • Sesuai Layanan</p>
            </div>
          </div>
          <span class="pa-source-badge is-pending">
            {{ kinerjaLayanan.has_data ? 'Terisi' : 'Belum Ada Data' }}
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
          {{ kinerjaLayanan.note }}
        </div>
      </article>
    </div>

    <!-- Formal PA Evaluation Table (Matching F.PA Format) -->
    <div v-if="paSections.length" class="pa-sheet-card">
      <div class="pa-sheet-top">
        <div class="pa-sheet-info">
          <div><span class="sheet-lbl">Nama</span><span class="sheet-val">{{ user.name || '-' }}</span></div>
          <div><span class="sheet-lbl">Jabatan &amp; Layanan</span><span class="sheet-val">{{ jabatanLayananLabel }}</span></div>
          <div><span class="sheet-lbl">Team Leader / Atasan</span><span class="sheet-val">{{ user.team_leader || '-' }}</span></div>
        </div>

        <div v-if="editable" class="pa-edit-toolbar">
          <button
            v-if="hasDirtyChanges"
            type="button"
            class="btn-pa-reset"
            :disabled="saving"
            @click="resetDraft"
          >
            Batal
          </button>
          <button
            type="button"
            class="btn-pa-save"
            :disabled="!hasDirtyChanges || saving"
            @click="emitSave"
          >
            {{ saving ? 'Menyimpan...' : (hasDirtyChanges ? `Simpan (${dirtyCodes.length})` : 'Simpan Realisasi') }}
          </button>
        </div>
      </div>

      <div class="pa-sheet-table-wrap">
        <table class="pa-sheet-table">
          <thead>
            <tr>
              <th class="col-no">NO</th>
              <th class="col-indikator">Indikator</th>
              <th class="col-center">Satuan</th>
              <th class="col-center">Polaritas</th>
              <th class="col-center">Target</th>
              <th class="col-center">Bobot</th>
              <th class="col-center">Realisasi</th>
              <th class="col-center">Nilai Antara</th>
              <th class="col-center">Nilai Batas Bawah</th>
              <th class="col-feedback">Feedback Improvement</th>
            </tr>
          </thead>
          <tbody>
            <template v-for="section in displayPaSections" :key="section.key">
              <tr class="section-row">
                <td colspan="10">{{ section.title }}</td>
              </tr>
              <tr v-for="item in section.items" :key="item.no" class="data-row">
                <td class="col-no">{{ item.no }}</td>
                <td class="col-indikator">
                  <span>{{ item.indikator }}</span>
                </td>
                <td class="col-center">{{ item.satuan }}</td>
                <td class="col-center">{{ item.polaritas }}</td>
                <td class="col-center">{{ formatIndicatorValue(item.target, item.satuan, item.display_as_pct) }}</td>
                <td class="col-center">{{ formatPct(item.bobot) }}</td>
                <td class="col-center cell-realisasi" :class="{ 'is-locked': editable && isLockedIndicator(item.code) }">
                  <template v-if="editable && !isLockedIndicator(item.code)">
                    <div class="realisasi-edit-wrap">
                      <div class="realisasi-input-group">
                        <input
                          v-model="draftValues[item.code]"
                          type="text"
                          inputmode="decimal"
                          class="realisasi-input"
                          :class="{ 'is-dirty': String(draftValues[item.code] ?? '').trim() !== String(initialValues[item.code] ?? '').trim() }"
                          :placeholder="getInputPlaceholder(item)"
                          :aria-label="`Realisasi ${item.indikator}`"
                          @keydown.enter.prevent="emitSave"
                        />
                        <span v-if="getInputUnitSuffix(item)" class="realisasi-unit">
                          {{ getInputUnitSuffix(item) }}
                        </span>
                      </div>
                    </div>
                  </template>
                  <strong v-else>{{ formatIndicatorValue(item.realisasi, item.satuan, item.display_as_pct) }}</strong>
                </td>
                <td class="col-center">
                  {{ item.nilai_antara_label || (item.nilai_antara !== null ? formatPct(item.nilai_antara) : '') }}
                </td>
                <td class="col-center">
                  {{ item.nilai_batas_bawah_label || (item.nilai_batas_bawah !== null ? formatPct(item.nilai_batas_bawah) : '') }}
                </td>
                <td
                  class="col-feedback"
                  :class="{
                    'fb-good': item.feedback === 'Sudah tercapai',
                    'fb-warn': item.feedback === 'Belum tercapai',
                    'fb-empty': !item.feedback,
                  }"
                >
                  {{ item.feedback || '' }}
                </td>
              </tr>
            </template>
          </tbody>
          <tfoot>
            <tr class="total-row">
              <td colspan="7" class="total-label">Total Nilai PA</td>
              <td class="col-center total-excel-green">
                {{ displayPaTotals.nilai_antara !== null ? formatPct(displayPaTotals.nilai_antara) : '' }}
              </td>
              <td class="col-center total-excel-green">
                {{ displayPaTotals.nilai_batas_bawah !== null ? formatPct(displayPaTotals.nilai_batas_bawah) : '' }}
              </td>
              <td class="col-center total-note"></td>
            </tr>
            <tr class="target-row">
              <td colspan="7" class="total-label">Target PA {{ templateLabel ? `(${templateLabel})` : '' }}</td>
              <td colspan="2" class="col-center target-val">{{ formatPct(targetPa) }}</td>
              <td class="col-center total-note"></td>
            </tr>
          </tfoot>
        </table>
      </div>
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

.chip-role { background: #eff6ff; color: #1d4ed8; border: 1px solid #bfdbfe; }
.chip-resign { background: #fef2f2; color: #b91c1c; border: 1px solid #fecaca; }

.pa-meta-grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(120px, 1fr));
  gap: 10px 14px;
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
  font-size: 0.68rem;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.04em;
  color: #94a3b8;
}

.pa-meta-value {
  font-size: 0.83rem;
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
  font-size: 0.98rem;
  font-weight: 800;
  color: #0f172a;
}

.pa-cat-sub {
  margin: 2px 0 0;
  font-size: 0.74rem;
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

.pa-source-badge.is-live { background: #ecfdf5; color: #047857; border: 1px solid #a7f3d0; }
.pa-source-badge.is-pending { background: #fffbeb; color: #b45309; border: 1px solid #fde68a; }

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

.pa-stat-box span { font-size: 0.7rem; color: #64748b; }
.pa-stat-box strong { font-size: 0.95rem; font-weight: 800; color: #0f172a; }

.pa-metric-list {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.pa-metric-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 10px 12px;
  border-radius: 10px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
}

.pa-metric-name { font-size: 0.81rem; color: #334155; font-weight: 600; }
.pa-metric-val { font-size: 0.95rem; font-weight: 800; color: #0f172a; }

.pa-empty-cat {
  border: 1px dashed #cbd5e1;
  border-radius: 10px;
  padding: 18px 14px;
  background: #f8fafc;
  text-align: center;
  font-size: 0.82rem;
  color: #64748b;
}

.pa-empty-cat p { margin: 0; }

.pa-note-box {
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 9px;
  padding: 9px 11px;
  font-size: 0.76rem;
  line-height: 1.45;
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

/* ── Formal PA Table Sheet ── */
.pa-sheet-card {
  background: #ffffff;
  border: 1px solid #cbd5e1;
  border-radius: 14px;
  overflow: hidden;
}

.pa-sheet-top {
  padding: 16px 20px;
  display: flex;
  flex-wrap: wrap;
  align-items: flex-end;
  justify-content: space-between;
  gap: 14px;
  background: #f8fafc;
  border-bottom: 1px solid #cbd5e1;
}

.pa-sheet-info {
  display: flex;
  flex-direction: column;
  gap: 4px;
  font-size: 0.85rem;
}

.pa-sheet-info > div {
  display: grid;
  grid-template-columns: 165px minmax(0, 1fr);
  gap: 10px;
}

.sheet-lbl {
  font-weight: 700;
  color: #334155;
}

.sheet-val {
  font-weight: 800;
  color: #0f172a;
}

.pa-sheet-doc {
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  gap: 4px;
}

.doc-badges {
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-end;
  gap: 6px;
}

.doc-template-badge {
  font-size: 0.72rem;
  font-weight: 800;
  color: #1d4ed8;
  background: #dbeafe;
  border: 1px solid #bfdbfe;
  padding: 3px 9px;
  border-radius: 6px;
}

.target-row td {
  background: #fef08a;
  font-weight: 800;
}

.target-val {
  color: #0f172a !important;
}

.total-excel-green {
  background: #22c55e !important;
  color: #052e16 !important;
  font-weight: 800;
}

.doc-code {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  font-size: 0.78rem;
  font-weight: 800;
  font-style: italic;
  color: #0f172a;
  background: #e2e8f0;
  padding: 3px 9px;
  border-radius: 6px;
}

.doc-note {
  font-size: 0.74rem;
  color: #64748b;
}

.pa-sheet-table-wrap {
  width: 100%;
  overflow-x: auto;
}

.pa-sheet-table {
  width: 100%;
  table-layout: fixed;
  border-collapse: collapse;
  font-size: 0.77rem;
}

.pa-sheet-table thead th {
  background: #0a1f66;
  color: #ffffff;
  font-weight: 700;
  padding: 8px 6px;
  border: 1px solid #1e3a8a;
  text-align: center;
  vertical-align: middle;
  font-size: 0.71rem;
  line-height: 1.25;
  white-space: normal;
  word-break: break-word;
}

.pa-sheet-table tbody td,
.pa-sheet-table tfoot td {
  border: 1px solid #cbd5e1;
  padding: 7px 6px;
  color: #0f172a;
  vertical-align: middle;
  line-height: 1.3;
  word-break: break-word;
}

.section-row td {
  background: #bfdbfe;
  color: #0f172a;
  font-weight: 800;
  font-size: 0.8rem;
  padding: 6px 10px !important;
}

.data-row:hover td {
  background: #f8fafc;
}

.col-no { width: 4%; text-align: center; font-weight: 600; }
.col-indikator { width: 25%; text-align: left; }
.col-center { text-align: center; white-space: normal; }
.pa-sheet-table thead th:nth-child(3),
.pa-sheet-table tbody td:nth-child(3) { width: 7%; }
.pa-sheet-table thead th:nth-child(4),
.pa-sheet-table tbody td:nth-child(4) { width: 7.5%; }
.pa-sheet-table thead th:nth-child(5),
.pa-sheet-table tbody td:nth-child(5) { width: 7.5%; }
.pa-sheet-table thead th:nth-child(6),
.pa-sheet-table tbody td:nth-child(6) { width: 7%; }
.pa-sheet-table thead th:nth-child(7),
.pa-sheet-table tbody td:nth-child(7) { width: 8.5%; }
.pa-sheet-table thead th:nth-child(8),
.pa-sheet-table tbody td:nth-child(8) { width: 9%; }
.pa-sheet-table thead th:nth-child(9),
.pa-sheet-table tbody td:nth-child(9) { width: 9.5%; }
.col-feedback { width: 15%; text-align: center; font-weight: 700; white-space: normal; }

.source-tag {
  display: inline-block;
  margin-left: 5px;
  padding: 1px 6px;
  border-radius: 999px;
  font-size: 0.63rem;
  font-weight: 700;
  background: #dbeafe;
  color: #1d4ed8;
  vertical-align: middle;
  white-space: nowrap;
}

.cell-realisasi {
  background: #fcfdff;
}

.cell-realisasi.is-locked {
  background: #f1f5f9;
  color: #334155;
}

.pa-edit-toolbar {
  display: flex;
  align-items: center;
  gap: 8px;
}

.btn-pa-save,
.btn-pa-reset {
  height: 34px;
  padding: 0 14px;
  border-radius: 8px;
  font-size: 0.78rem;
  font-weight: 700;
  cursor: pointer;
  white-space: nowrap;
}

.btn-pa-save {
  border: none;
  background: #2563eb;
  color: #ffffff;
}

.btn-pa-save:hover:not(:disabled) {
  background: #1d4ed8;
}

.btn-pa-save:disabled {
  background: #94a3b8;
  cursor: not-allowed;
}

.btn-pa-reset {
  border: 1px solid #cbd5e1;
  background: #ffffff;
  color: #334155;
}

.btn-pa-reset:hover:not(:disabled) {
  background: #f1f5f9;
}

.realisasi-edit-wrap {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 3px;
}

.realisasi-input-group {
  display: flex;
  align-items: center;
  width: 100%;
  max-width: 92px;
  border: 1px solid #cbd5e1;
  border-radius: 6px;
  background: #ffffff;
  overflow: hidden;
}

.realisasi-input-group:focus-within {
  border-color: #2563eb;
  box-shadow: 0 0 0 2px rgba(37, 99, 235, 0.14);
}

.realisasi-input {
  width: 100%;
  min-width: 0;
  height: 26px;
  padding: 0 5px;
  border: none !important;
  outline: none !important;
  background: transparent;
  text-align: center;
  font-size: 0.74rem;
  font-weight: 700;
  color: #0f172a;
  box-sizing: border-box;
}

.realisasi-input.is-dirty {
  background: #fefce8;
}

.realisasi-unit {
  padding: 0 4px 0 2px;
  font-size: 0.63rem;
  font-weight: 700;
  color: #64748b;
  background: #f8fafc;
  height: 26px;
  display: inline-flex;
  align-items: center;
  border-left: 1px solid #e2e8f0;
  flex-shrink: 0;
}

.btn-na-chip {
  padding: 1px 6px;
  border-radius: 999px;
  border: 1px solid #cbd5e1;
  background: #ffffff;
  color: #475569;
  font-size: 0.6rem;
  font-weight: 700;
  line-height: 1.3;
  cursor: pointer;
}

.btn-na-chip.is-selected,
.btn-na-chip:hover {
  background: #dbeafe;
  border-color: #93c5fd;
  color: #1d4ed8;
}

.fb-good {
  background: #22c55e;
  color: #052e16 !important;
}

.fb-warn {
  background: #f59e0b;
  color: #451a03 !important;
}

.fb-empty {
  background: #f8fafc;
  color: #94a3b8 !important;
}

.total-row td {
  background: #f1f5f9;
  font-weight: 800;
}

.total-label {
  text-align: right;
  padding-right: 14px !important;
}

.total-note {
  font-size: 0.75rem;
  color: #64748b !important;
  font-weight: 600 !important;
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
  .pa-sheet-info > div {
    grid-template-columns: 135px minmax(0, 1fr);
  }
  .pa-sheet-table {
    table-layout: auto;
    min-width: 760px;
  }
}
</style>
