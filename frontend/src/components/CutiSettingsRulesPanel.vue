<script setup>
import { ref, computed, onMounted, onUnmounted } from 'vue';
import api from '../services/api';
import SearchableCombobox from './SearchableCombobox.vue';

const emit = defineEmits(['updated']);

const loading = ref(false);
const savingRules = ref(false);
const savingRowId = ref(null);
const addingIneligible = ref(false);
const errorMsg = ref('');
const successMsg = ref('');

const rulesForm = ref({
  annual_quota: 12,
  min_tenure_enabled: true,
  min_tenure_months: 12,
  submission_window_start_day: 5,
  submission_window_end_day: 10,
  submission_window_mode: 'SCHEDULED',
  daily_quota_mode: 'AUTO_RATIO',
  daily_quota_fixed_max: 5,
  daily_quota_ratio_divisor: 10,
  daily_quota_by_layanan: {},
});
const submissionPeriodInfo = ref(null);
const savingWindow = ref(false);
const savingDailyQuota = ref(false);
const settingsLayanans = ref([]);
const newOverrideLayanan = ref('');
const newOverrideMax = ref(5);
const showPerLayananOverrides = ref(false);

const settingsSummary = ref({
  total_naker: 0,
  eligible_count: 0,
  ineligible_count: 0,
  custom_count: 0,
});

// Sorotan utama: naker belum 1 tahun / kuota 0
const ineligibleNakers = ref([]);
const eligibleOptions = ref([]);
const quickAddNama = ref('');

// Daftar semua naker (tampilan bersih)
const nakers = ref([]);
const layanansList = ref([]);
const teamLeadersList = ref([]);
const searchNama = ref('');
const filterLayanan = ref('');
const filterEligibility = ref('');
const page = ref(1);
const perPage = ref(15);
const totalPages = ref(1);
const totalRecords = ref(0);

// Modal ringkas penyesuaian per 1 naker
const showEditModal = ref(false);
const savingModal = ref(false);
const editTarget = ref(null);
const editForm = ref({
  is_below_min_tenure: false,
  custom_hak_cuti: 12,
  join_date: '',
  finger_id: '',
  team_leader: '',
});

const tenureLabelShort = computed(() => {
  const m = Number(rulesForm.value.min_tenure_months || 0);
  if (m <= 0) return 'Bebas';
  const y = Math.floor(m / 12);
  const rem = m % 12;
  if (y > 0 && rem === 0) return `${y} Thn`;
  if (y > 0) return `${y} Thn ${rem} Bln`;
  return `${rem} Bln`;
});

const allLayananOptions = computed(() => {
  const merged = new Set([
    ...(settingsLayanans.value || []),
    ...(layanansList.value || []),
    ...Object.keys(rulesForm.value.daily_quota_by_layanan || {}),
  ].map(v => String(v || '').trim().toUpperCase()).filter(Boolean));
  return Array.from(merged).sort();
});

const dailyQuotaOverridesEntries = computed(() =>
  Object.entries(rulesForm.value.daily_quota_by_layanan || {}).sort(([a], [b]) => a.localeCompare(b))
);

const dailyQuotaStatusPill = computed(() => {
  const mode = rulesForm.value.daily_quota_mode || 'AUTO_RATIO';
  if (mode === 'UNLIMITED') return '🟢 Tanpa Batas Harian';
  if (mode === 'FIXED') return `🛑 Maks ${rulesForm.value.daily_quota_fixed_max || 5} Org / Hari / Layanan`;
  return `📐 Rasio 1/${rulesForm.value.daily_quota_ratio_divisor || 10} Naker / Layanan`;
});

const dailyQuotaHelperText = computed(() => {
  const mode = rulesForm.value.daily_quota_mode || 'AUTO_RATIO';
  if (mode === 'UNLIMITED') {
    return 'Tidak ada pembatasan jumlah orang per hari per layanan. Agent bebas memilih tanggal selama saldo cuti mencukupi.';
  }
  if (mode === 'FIXED') {
    const maks = Math.max(1, Number(rulesForm.value.daily_quota_fixed_max || 5));
    return `Maksimal ${maks} orang per layanan per tanggal. Contoh: jika sudah ada ${maks} orang mengajukan cuti di 1 layanan pada tgl 5, pengajuan berikutnya di tanggal tersebut otomatis ditolak dengan alert batas terlampaui.`;
  }
  const div = Math.max(1, Number(rulesForm.value.daily_quota_ratio_divisor || 10));
  return `Batas maksimal cuti harian dihitung otomatis 1/${div} dari total naker di setiap layanan (minimal 1 orang/hari). Jika sudah penuh, tanggal otomatis diblokir.`;
});

function hydrateDailyRules(rules) {
  if (!rules) return;
  rulesForm.value.daily_quota_mode = rules.daily_quota_mode || 'AUTO_RATIO';
  rulesForm.value.daily_quota_fixed_max = rules.daily_quota_fixed_max ?? 5;
  rulesForm.value.daily_quota_ratio_divisor = rules.daily_quota_ratio_divisor ?? 10;
  const rawOverrides = rules.daily_quota_by_layanan;
  const cleanOverrides =
    rawOverrides && typeof rawOverrides === 'object' && !Array.isArray(rawOverrides)
      ? { ...rawOverrides }
      : {};
  rulesForm.value.daily_quota_by_layanan = cleanOverrides;
  if (Object.keys(cleanOverrides).length > 0) {
    showPerLayananOverrides.value = true;
  }
}

async function fetchData() {
  loading.value = true;
  errorMsg.value = '';
  try {
    const [settingsRes, rekapRes, allRes] = await Promise.all([
      api.get('/cuti/settings'),
      api.get('/cuti/rekap', {
        params: {
          page: page.value,
          per_page: perPage.value,
          search: searchNama.value || undefined,
          layanan: filterLayanan.value || undefined,
          eligibility: filterEligibility.value || undefined,
        },
      }),
      api.get('/cuti/rekap', { params: { per_page: 1000, eligibility: 'eligible' } }),
    ]);

    if (settingsRes.data?.rules) {
      rulesForm.value.annual_quota = settingsRes.data.rules.annual_quota ?? 12;
      rulesForm.value.min_tenure_months = settingsRes.data.rules.min_tenure_months ?? 12;
      rulesForm.value.min_tenure_enabled = Boolean(settingsRes.data.rules.min_tenure_enabled ?? true);
      rulesForm.value.submission_window_start_day = settingsRes.data.rules.submission_window_start_day ?? 5;
      rulesForm.value.submission_window_end_day = settingsRes.data.rules.submission_window_end_day ?? 10;
      rulesForm.value.submission_window_mode = settingsRes.data.rules.submission_window_mode || 'SCHEDULED';
      hydrateDailyRules(settingsRes.data.rules);
    }
    if (Array.isArray(settingsRes.data?.layanans)) {
      settingsLayanans.value = settingsRes.data.layanans;
    }
    if (settingsRes.data?.submission_period) {
      submissionPeriodInfo.value = settingsRes.data.submission_period;
    }
    if (settingsRes.data?.summary) {
      settingsSummary.value = settingsRes.data.summary;
    }
    ineligibleNakers.value = Array.isArray(settingsRes.data?.ineligible_nakers)
      ? settingsRes.data.ineligible_nakers
      : (rekapRes.data?.ineligible_nakers || []);

    const rData = rekapRes.data || {};
    nakers.value = Array.isArray(rData.data) ? rData.data : [];
    layanansList.value = Array.isArray(rData.layanans) ? rData.layanans : [];
    teamLeadersList.value = Array.isArray(rData.team_leaders) ? rData.team_leaders : [];
    page.value = rData.current_page || 1;
    totalPages.value = rData.last_page || 1;
    totalRecords.value = rData.total || nakers.value.length;

    eligibleOptions.value = Array.isArray(allRes.data?.data) ? allRes.data.data : [];
  } catch (err) {
    errorMsg.value = err.response?.data?.message || 'Gagal memuat pengaturan kuota cuti.';
  } finally {
    loading.value = false;
  }
}

async function saveRules() {
  savingRules.value = true;
  errorMsg.value = '';
  successMsg.value = '';
  const minMonths = Math.max(0, Math.min(120, Number(rulesForm.value.min_tenure_months || 0)));
  const winStart = Math.max(1, Math.min(31, Number(rulesForm.value.submission_window_start_day || 5)));
  const winEnd = Math.max(1, Math.min(31, Number(rulesForm.value.submission_window_end_day || 10)));
  try {
    const { data } = await api.post('/cuti/settings', {
      annual_quota: Number(rulesForm.value.annual_quota),
      min_tenure_enabled: minMonths > 0,
      min_tenure_months: minMonths,
      submission_window_start_day: winStart,
      submission_window_end_day: winEnd,
      submission_window_mode: rulesForm.value.submission_window_mode || 'SCHEDULED',
    });
    if (data?.submission_period) {
      submissionPeriodInfo.value = data.submission_period;
    }
    successMsg.value = data.message || 'Standar jatah kuota berhasil disimpan.';
    await fetchData();
    emit('updated');
  } catch (err) {
    errorMsg.value = err.response?.data?.message || 'Gagal menyimpan standar kuota.';
  } finally {
    savingRules.value = false;
  }
}

async function saveSubmissionWindow(overrideMode = null) {
  savingWindow.value = true;
  errorMsg.value = '';
  successMsg.value = '';
  const winStart = Math.max(1, Math.min(31, Number(rulesForm.value.submission_window_start_day || 5)));
  const winEnd = Math.max(1, Math.min(31, Number(rulesForm.value.submission_window_end_day || 10)));
  const mode = overrideMode || rulesForm.value.submission_window_mode || 'SCHEDULED';
  try {
    const { data } = await api.post('/cuti/settings', {
      submission_window_start_day: winStart,
      submission_window_end_day: winEnd,
      submission_window_mode: mode,
    });
    rulesForm.value.submission_window_mode = mode;
    if (data?.rules) {
      rulesForm.value.submission_window_start_day = data.rules.submission_window_start_day ?? winStart;
      rulesForm.value.submission_window_end_day = data.rules.submission_window_end_day ?? winEnd;
      rulesForm.value.submission_window_mode = data.rules.submission_window_mode || mode;
    }
    if (data?.submission_period) {
      submissionPeriodInfo.value = data.submission_period;
    }
    successMsg.value = data?.submission_period?.status_text || 'Jadwal buka-tutup pengajuan berhasil diperbarui.';
    emit('updated');
  } catch (err) {
    errorMsg.value = err.response?.data?.message || 'Gagal menyimpan jadwal buka-tutup pengajuan.';
  } finally {
    savingWindow.value = false;
  }
}

async function saveDailyQuotaSettings(customSuccessMsg = '') {
  savingDailyQuota.value = true;
  errorMsg.value = '';
  successMsg.value = '';
  const fixedMax = Math.max(1, Math.min(100, Number(rulesForm.value.daily_quota_fixed_max || 5)));
  const ratioDiv = Math.max(1, Math.min(100, Number(rulesForm.value.daily_quota_ratio_divisor || 10)));
  const mode = rulesForm.value.daily_quota_mode || 'AUTO_RATIO';
  try {
    const { data } = await api.post('/cuti/settings', {
      daily_quota_mode: mode,
      daily_quota_fixed_max: fixedMax,
      daily_quota_ratio_divisor: ratioDiv,
      daily_quota_by_layanan: { ...(rulesForm.value.daily_quota_by_layanan || {}) },
    });
    if (data?.rules) {
      hydrateDailyRules(data.rules);
    }
    successMsg.value = customSuccessMsg || 'Batas maksimal pengajuan cuti harian berhasil disimpan.';
    emit('updated');
  } catch (err) {
    errorMsg.value = err.response?.data?.message || 'Gagal menyimpan batas maksimal cuti harian.';
  } finally {
    savingDailyQuota.value = false;
  }
}

async function addLayananDailyOverride() {
  const layKey = String(newOverrideLayanan.value || '').trim().toUpperCase();
  const maxVal = Math.max(1, Math.min(100, Number(newOverrideMax.value || 1)));
  if (!layKey) {
    errorMsg.value = 'Pilih layanan terlebih dahulu untuk menetapkan batas khusus.';
    return;
  }
  rulesForm.value.daily_quota_by_layanan = {
    ...(rulesForm.value.daily_quota_by_layanan || {}),
    [layKey]: maxVal,
  };
  newOverrideLayanan.value = '';
  await saveDailyQuotaSettings(`Batas cuti khusus layanan ${layKey} (${maxVal} orang/hari) berhasil disimpan.`);
}

async function removeLayananDailyOverride(layKey) {
  const next = { ...(rulesForm.value.daily_quota_by_layanan || {}) };
  delete next[layKey];
  rulesForm.value.daily_quota_by_layanan = next;
  await saveDailyQuotaSettings(`Batas khusus layanan ${layKey} dihapus (kembali mengikuti aturan global).`);
}

async function markQuickBelowOneYear() {
  const chosenName = quickAddNama.value.trim();
  if (!chosenName) return;
  const target = eligibleOptions.value.find(
    n => n.nama.toLowerCase() === chosenName.toLowerCase()
  );
  if (!target) return;

  addingIneligible.value = true;
  errorMsg.value = '';
  successMsg.value = '';
  try {
    await api.post('/cuti/naker-tenure', {
      kuota_id: target.id,
      user_id: target.user_id || null,
      nama: target.nama,
      is_below_min_tenure: true,
    });
    successMsg.value = `${target.nama} ditandai belum 1 tahun (kuota 0 hari).`;
    quickAddNama.value = '';
    await fetchData();
    emit('updated');
  } catch (err) {
    errorMsg.value = err.response?.data?.message || 'Gagal menandai naker.';
  } finally {
    addingIneligible.value = false;
  }
}

async function toggleBelowOneYear(item, makeBelow) {
  savingRowId.value = item.id;
  errorMsg.value = '';
  successMsg.value = '';
  try {
    await api.post('/cuti/naker-tenure', {
      kuota_id: item.id,
      user_id: item.user_id || null,
      nama: item.nama,
      is_below_min_tenure: makeBelow,
    });
    successMsg.value = makeBelow
      ? `${item.nama} ditandai belum 1 tahun (kuota 0 hari).`
      : `${item.nama} diberi kuota (${rulesForm.value.annual_quota} hari/tahun).`;
    await fetchData();
    emit('updated');
  } catch (err) {
    errorMsg.value = err.response?.data?.message || 'Gagal mengubah status naker.';
  } finally {
    savingRowId.value = null;
  }
}

function openEditModal(item) {
  editTarget.value = item;
  editForm.value = {
    is_below_min_tenure: !item.eligible_cuti,
    custom_hak_cuti: item.hak_cuti ?? rulesForm.value.annual_quota,
    join_date: item.join_date || '',
    finger_id: item.finger_id || '',
    team_leader: item.team_leader || '',
  };
  showEditModal.value = true;
}

function closeEditModal() {
  showEditModal.value = false;
  editTarget.value = null;
}

async function saveEditModal() {
  if (!editTarget.value) return;
  savingModal.value = true;
  errorMsg.value = '';
  successMsg.value = '';

  const payload = {
    kuota_id: editTarget.value.id,
    user_id: editTarget.value.user_id || null,
    nama: editTarget.value.nama,
    join_date: editForm.value.join_date || null,
  };

  if (editForm.value.is_below_min_tenure) {
    payload.is_below_min_tenure = true;
  } else {
    payload.is_below_min_tenure = false;
    const quotaNum = Math.max(0, Math.min(60, Number(editForm.value.custom_hak_cuti ?? rulesForm.value.annual_quota)));
    if (quotaNum === Number(rulesForm.value.annual_quota) && !editForm.value.join_date) {
      payload.reset_to_standard = true;
    } else {
      payload.custom_hak_cuti = quotaNum;
    }
  }

  try {
    await Promise.all([
      api.post('/cuti/naker-tenure', payload),
      api.post('/cuti/naker-profile', {
        kuota_id: editTarget.value.id,
        user_id: editTarget.value.user_id || null,
        nama: editTarget.value.nama,
        finger_id: editForm.value.finger_id || '',
        team_leader: editForm.value.team_leader || '',
      }),
    ]);
    successMsg.value = `Kuota & profil operasional ${editTarget.value.nama} berhasil disesuaikan.`;
    closeEditModal();
    await fetchData();
    emit('updated');
  } catch (err) {
    errorMsg.value = err.response?.data?.message || 'Gagal menyimpan penyesuaian naker.';
  } finally {
    savingModal.value = false;
  }
}

async function resetModalToStandard() {
  if (!editTarget.value) return;
  savingModal.value = true;
  errorMsg.value = '';
  successMsg.value = '';
  try {
    await api.post('/cuti/naker-tenure', {
      kuota_id: editTarget.value.id,
      user_id: editTarget.value.user_id || null,
      nama: editTarget.value.nama,
      join_date: null,
      reset_to_standard: true,
    });
    successMsg.value = `Kuota ${editTarget.value.nama} dikembalikan ke standar (${rulesForm.value.annual_quota} hari).`;
    closeEditModal();
    await fetchData();
    emit('updated');
  } catch (err) {
    errorMsg.value = err.response?.data?.message || 'Gagal mengembalikan ke standar.';
  } finally {
    savingModal.value = false;
  }
}

function onKeyDown(e) {
  if (e.key === 'Escape' && showEditModal.value) {
    closeEditModal();
  }
}

onMounted(() => {
  fetchData();
  window.addEventListener('keydown', onKeyDown);
});

onUnmounted(() => {
  window.removeEventListener('keydown', onKeyDown);
});

defineExpose({ fetchData });
</script>

<template>
  <div class="simple-quota-panel">
    <!-- Feedback Alerts -->
    <div v-if="successMsg" class="sq-alert sq-alert-success">
      <span>✓ {{ successMsg }}</span>
      <button type="button" @click="successMsg = ''" class="sq-alert-close">&times;</button>
    </div>
    <div v-if="errorMsg" class="sq-alert sq-alert-error">
      <span>⚠️ {{ errorMsg }}</span>
      <button type="button" @click="errorMsg = ''" class="sq-alert-close">&times;</button>
    </div>

    <!-- 1. Aturan Standar Ringkas -->
    <section class="sq-top-bar">
      <form @submit.prevent="saveRules" class="sq-rule-inline-form">
        <div class="sq-rule-item">
          <label class="sq-inline-label">Jatah Standar:</label>
          <div class="sq-inline-input-group">
            <input v-model.number="rulesForm.annual_quota" type="number" min="0" max="60" class="sq-num-input" required />
            <span class="sq-unit">Hari/Thn</span>
          </div>
        </div>

        <div class="sq-rule-item">
          <label class="sq-inline-label">Minimal Kerja:</label>
          <div class="sq-inline-input-group">
            <input v-model.number="rulesForm.min_tenure_months" type="number" min="0" max="120" class="sq-num-input" required />
            <span class="sq-unit">Bln ({{ tenureLabelShort }})</span>
          </div>
        </div>

        <button type="submit" class="sq-btn-primary" :disabled="savingRules">
          {{ savingRules ? 'Menyimpan...' : 'Simpan Standar' }}
        </button>
      </form>

      <div class="sq-summary-pills">
        <span class="sq-pill pill-neutral">Total: <strong>{{ settingsSummary.total_naker }}</strong></span>
        <span class="sq-pill pill-green">Dapat Kuota: <strong>{{ settingsSummary.eligible_count }}</strong></span>
        <span class="sq-pill pill-red">Belum 1 Thn: <strong>{{ settingsSummary.ineligible_count }}</strong></span>
        <span v-if="settingsSummary.custom_count > 0" class="sq-pill pill-purple">Khusus: <strong>{{ settingsSummary.custom_count }}</strong></span>
      </div>
    </section>

    <!-- 1B. Pengaturan Jadwal Buka-Tutup Pengajuan (Req OFF / Cuti / CTSK) -->
    <section class="sq-window-card">
      <div class="sq-window-head">
        <div>
          <h3 class="sq-window-title">
            🗓️ Jadwal Buka–Tutup Pengajuan (Req OFF, Cuti, CTSK, dll)
          </h3>
          <p class="sq-window-sub">
            {{ submissionPeriodInfo?.status_text || `Standar pengajuan dibuka setiap bulan pada tanggal ${rulesForm.submission_window_start_day} s/d ${rulesForm.submission_window_end_day} WIB.` }}
          </p>
        </div>
        <span
          class="sq-win-status-pill"
          :class="submissionPeriodInfo?.window_is_open ? 'is-open' : 'is-closed'"
        >
          {{ submissionPeriodInfo?.window_is_open ? '🟢 FORM TERBUKA' : '🔒 FORM DITUTUP' }}
        </span>
      </div>

      <form @submit.prevent="saveSubmissionWindow()" class="sq-window-controls">
        <div class="sq-rule-item">
          <label class="sq-inline-label">Tgl Mulai Buka:</label>
          <div class="sq-inline-input-group">
            <input v-model.number="rulesForm.submission_window_start_day" type="number" min="1" max="31" class="sq-num-input" required />
            <span class="sq-unit">/ bln</span>
          </div>
        </div>

        <div class="sq-rule-item">
          <label class="sq-inline-label">Tgl Tutup:</label>
          <div class="sq-inline-input-group">
            <input v-model.number="rulesForm.submission_window_end_day" type="number" min="1" max="31" class="sq-num-input" required />
            <span class="sq-unit">/ bln</span>
          </div>
        </div>

        <div class="sq-rule-item">
          <label class="sq-inline-label">Mode Akses:</label>
          <select v-model="rulesForm.submission_window_mode" class="sq-mode-select">
            <option value="SCHEDULED">
              Ikut Jadwal Tanggal (Tgl {{ rulesForm.submission_window_start_day }} s/d {{ rulesForm.submission_window_end_day }})
            </option>
            <option value="OPEN">Buka Manual Sekarang (DC Override)</option>
            <option value="CLOSED">Tutup Manual Sekarang (DC Override)</option>
          </select>
        </div>

        <button type="submit" class="sq-btn-primary" :disabled="savingWindow">
          {{ savingWindow ? 'Menyimpan...' : 'Simpan Jadwal' }}
        </button>

        <div class="sq-win-quick-actions">
          <button
            v-if="submissionPeriodInfo?.window_mode !== 'OPEN'"
            type="button"
            class="sq-quick-open-btn"
            :disabled="savingWindow"
            @click="saveSubmissionWindow('OPEN')"
            title="Buka form pengajuan sekarang secara manual"
          >
            🟢 Buka Sekarang
          </button>
          <button
            v-if="submissionPeriodInfo?.window_mode !== 'CLOSED'"
            type="button"
            class="sq-quick-close-btn"
            :disabled="savingWindow"
            @click="saveSubmissionWindow('CLOSED')"
            title="Tutup form pengajuan sekarang secara manual"
          >
            🔒 Tutup Sekarang
          </button>
          <button
            v-if="submissionPeriodInfo?.window_mode && submissionPeriodInfo.window_mode !== 'SCHEDULED'"
            type="button"
            class="sq-quick-sched-btn"
            :disabled="savingWindow"
            @click="saveSubmissionWindow('SCHEDULED')"
          >
            🗓️ Kembali ke Tgl {{ rulesForm.submission_window_start_day }}–{{ rulesForm.submission_window_end_day }}
          </button>
        </div>
      </form>
    </section>

    <!-- 1C. Pengaturan Batas Maksimal Pengajuan Cuti Harian Per Layanan -->
    <section class="sq-window-card sq-daily-limit-card">
      <div class="sq-window-head">
        <div>
          <h3 class="sq-window-title">
            🚦 Batas Maksimal Pengajuan Cuti Harian Per Layanan
          </h3>
          <p class="sq-window-sub">
            {{ dailyQuotaHelperText }}
          </p>
        </div>
        <span
          class="sq-win-status-pill"
          :class="rulesForm.daily_quota_mode === 'UNLIMITED' ? 'is-open' : 'is-limit-active'"
        >
          {{ dailyQuotaStatusPill }}
        </span>
      </div>

      <form @submit.prevent="saveDailyQuotaSettings()" class="sq-window-controls">
        <div class="sq-rule-item">
          <label class="sq-inline-label">Aturan Batas Harian:</label>
          <select v-model="rulesForm.daily_quota_mode" class="sq-mode-select">
            <option value="FIXED">Batas Maksimal Tetap (Orang/Hari/Layanan)</option>
            <option value="AUTO_RATIO">Rasio Otomatis (1 / N dari Total Naker)</option>
            <option value="UNLIMITED">Tanpa Batas Harian</option>
          </select>
        </div>

        <div v-if="rulesForm.daily_quota_mode === 'FIXED'" class="sq-rule-item">
          <label class="sq-inline-label">Maksimal Cuti / Hari:</label>
          <div class="sq-inline-input-group">
            <input v-model.number="rulesForm.daily_quota_fixed_max" type="number" min="1" max="100" class="sq-num-input" required />
            <span class="sq-unit">Org / Layanan</span>
          </div>
        </div>

        <div v-else-if="rulesForm.daily_quota_mode === 'AUTO_RATIO'" class="sq-rule-item">
          <label class="sq-inline-label">Pembagi Rasio (1 / N):</label>
          <div class="sq-inline-input-group">
            <input v-model.number="rulesForm.daily_quota_ratio_divisor" type="number" min="1" max="100" class="sq-num-input" required />
            <span class="sq-unit">Naker (min 1)</span>
          </div>
        </div>

        <button type="submit" class="sq-btn-primary" :disabled="savingDailyQuota">
          {{ savingDailyQuota ? 'Menyimpan...' : 'Simpan Batas Cuti' }}
        </button>

        <button
          type="button"
          class="sq-quick-sched-btn"
          @click="showPerLayananOverrides = !showPerLayananOverrides"
        >
          {{ showPerLayananOverrides ? '▲ Tutup Batas Per Layanan' : `⚙️ Atur Per Layanan (${dailyQuotaOverridesEntries.length})` }}
        </button>
      </form>

      <div v-if="showPerLayananOverrides" class="sq-layanan-override-box">
        <div class="sq-override-head">
          <span class="sq-override-title">Aturan Khusus Per Layanan (Opsional — menimpa aturan global di atas)</span>
        </div>

        <div class="sq-override-add-row">
          <select v-model="newOverrideLayanan" class="sq-mode-select sq-override-select">
            <option value="">-- Pilih Layanan --</option>
            <option v-for="lay in allLayananOptions" :key="lay" :value="lay">{{ lay }}</option>
          </select>
          <div class="sq-inline-input-group">
            <input v-model.number="newOverrideMax" type="number" min="1" max="100" class="sq-num-input" />
            <span class="sq-unit">Org / Hari</span>
          </div>
          <button
            type="button"
            class="sq-quick-open-btn"
            :disabled="savingDailyQuota || !newOverrideLayanan"
            @click="addLayananDailyOverride"
          >
            + Terapkan Layanan
          </button>
        </div>

        <div v-if="dailyQuotaOverridesEntries.length" class="sq-override-chips">
          <div v-for="[layName, maxVal] in dailyQuotaOverridesEntries" :key="layName" class="sq-override-chip">
            <span><strong>{{ layName }}</strong>: Maks {{ maxVal }} Org/Hari</span>
            <button
              type="button"
              class="sq-override-remove"
              :disabled="savingDailyQuota"
              @click="removeLayananDailyOverride(layName)"
              title="Hapus aturan khusus layanan ini"
            >
              ✕
            </button>
          </div>
        </div>
        <p v-else class="sq-override-empty">
          Belum ada batas khusus per layanan. Semua layanan mengikuti aturan global di atas.
        </p>
      </div>
    </section>

    <!-- 2. Sorotan Utama: Naker Belum 1 Tahun / Belum Dapat Cuti -->
    <section class="sq-spotlight-card">
      <div class="sq-spotlight-header">
        <div>
          <h3 class="sq-spotlight-title">
            🚨 Sorotan: Naker Belum 1 Tahun / Belum Dapat Cuti
            <span class="sq-count-badge">{{ ineligibleNakers.length }}</span>
          </h3>
          <p class="sq-spotlight-sub">
            Jatah cuti otomatis <strong>0 hari</strong> dan belum bisa mengajukan cuti tahunan.
          </p>
        </div>

        <div class="sq-quick-add-box">
          <select v-model="quickAddNama" class="sq-quick-select">
            <option value="">-- Tandai naker belum 1 tahun --</option>
            <option v-for="n in eligibleOptions" :key="'opt-' + n.id" :value="n.nama">
              {{ n.nama }} ({{ n.layanan || 'CSO' }})
            </option>
          </select>
          <button
            type="button"
            class="sq-btn-danger-outline"
            :disabled="addingIneligible || !quickAddNama"
            @click="markQuickBelowOneYear"
          >
            {{ addingIneligible ? '...' : '+ Tandai' }}
          </button>
        </div>
      </div>

      <div v-if="ineligibleNakers.length === 0" class="sq-spotlight-empty">
        Belum ada naker yang ditandai &lt; 1 tahun. Pilih nama di atas atau klik <strong>Belum 1 Thn</strong> pada daftar di bawah.
      </div>

      <div v-else class="sq-spotlight-grid">
        <div v-for="item in ineligibleNakers" :key="'spot-' + item.id" class="sq-spot-chip-card">
          <div class="sq-spot-info">
            <div class="sq-spot-name">{{ item.nama }}</div>
            <div class="sq-spot-meta">{{ item.layanan || '-' }} &bull; <span class="text-rose">{{ item.tenure_label || 'Belum 1 Tahun' }}</span></div>
          </div>
          <div class="sq-spot-actions">
            <span class="sq-zero-badge">0 Hr</span>
            <button
              type="button"
              class="sq-btn-grant"
              :disabled="savingRowId === item.id"
              @click="toggleBelowOneYear(item, false)"
            >
              ✓ Beri Kuota
            </button>
          </div>
        </div>
      </div>
    </section>

    <!-- 3. Daftar Naker Bersih & Ringkas -->
    <section class="sq-card">
      <div class="sq-card-head">
        <div>
          <h3 class="sq-card-title">Daftar Kuota Naker</h3>
          <p class="sq-card-sub">Klik <strong>Belum 1 Thn</strong> atau <strong>Sesuaikan</strong> pada naker yang memerlukan penyesuaian.</p>
        </div>

        <div class="sq-filter-pills">
          <button type="button" class="sq-f-pill" :class="{ active: filterEligibility === '' }" @click="filterEligibility = ''; page = 1; fetchData();">
            Semua ({{ settingsSummary.total_naker }})
          </button>
          <button type="button" class="sq-f-pill pill-warn" :class="{ active: filterEligibility === 'ineligible' }" @click="filterEligibility = 'ineligible'; page = 1; fetchData();">
            Belum 1 Thn ({{ settingsSummary.ineligible_count }})
          </button>
          <button type="button" class="sq-f-pill" :class="{ active: filterEligibility === 'custom' }" @click="filterEligibility = 'custom'; page = 1; fetchData();">
            Disesuaikan ({{ settingsSummary.custom_count || 0 }})
          </button>
        </div>
      </div>

      <div class="sq-toolbar">
        <div class="sq-search-wrap">
          <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#64748b" stroke-width="2.2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
          <input
            v-model="searchNama"
            @input="page = 1; fetchData();"
            type="text"
            class="sq-search-input"
            placeholder="Cari nama atau layanan..."
          />
          <button v-if="searchNama" type="button" class="sq-clear-search" @click="searchNama = ''; page = 1; fetchData();">&times;</button>
        </div>

        <select v-model="filterLayanan" @change="page = 1; fetchData();" class="sq-select">
          <option value="">Semua Layanan</option>
          <option v-for="lay in layanansList" :key="lay" :value="lay">{{ lay }}</option>
        </select>

        <select v-model.number="perPage" @change="page = 1; fetchData();" class="sq-select small">
          <option :value="10">10 / hal</option>
          <option :value="15">15 / hal</option>
          <option :value="25">25 / hal</option>
          <option :value="50">50 / hal</option>
        </select>
      </div>

      <!-- Desktop Clean 4-Column Table -->
      <div class="sq-table-wrap">
        <table class="sq-table">
          <thead>
            <tr>
              <th>NAKER &amp; LAYANAN</th>
              <th>KUOTA / SISA</th>
              <th>STATUS</th>
              <th style="text-align: right;">AKSI</th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="loading">
              <td colspan="4" class="sq-empty-cell">Memuat daftar naker...</td>
            </tr>
            <tr v-else-if="nakers.length === 0">
              <td colspan="4" class="sq-empty-cell">Tidak ada naker yang sesuai filter.</td>
            </tr>
            <tr v-else v-for="item in nakers" :key="'row-' + item.id" :class="{ 'row-ineligible': !item.eligible_cuti }">
              <td>
                <div class="sq-naker-name">
                  <span>{{ item.nama }}</span>
                  <span v-if="item.join_date" class="sq-tmt-tag">TMT {{ item.join_date }}</span>
                </div>
                <div class="sq-naker-layanan">
                  {{ item.layanan || '-' }}
                  <span v-if="item.finger_id"> &bull; Finger: {{ item.finger_id }}</span>
                  <span v-if="item.team_leader"> &bull; TL: {{ item.team_leader }}</span>
                </div>
              </td>

              <td>
                <span class="sq-quota-main" :class="!item.eligible_cuti ? 'text-rose' : ''">{{ item.hak_cuti }} Hari</span>
                <span class="sq-quota-sisa"> &bull; Sisa {{ item.sisa_cuti }}</span>
              </td>

              <td>
                <span v-if="!item.eligible_cuti" class="sq-badge badge-below">Belum 1 Tahun</span>
                <span v-else-if="item.is_custom_quota" class="sq-badge badge-custom">Disesuaikan</span>
                <span v-else class="sq-badge badge-ok">Dapat Cuti</span>
              </td>

              <td style="text-align: right; white-space: nowrap;">
                <button
                  v-if="item.eligible_cuti"
                  type="button"
                  class="sq-act-btn act-warn"
                  :disabled="savingRowId === item.id"
                  @click="toggleBelowOneYear(item, true)"
                >
                  Belum 1 Thn
                </button>
                <button
                  v-else
                  type="button"
                  class="sq-act-btn act-ok"
                  :disabled="savingRowId === item.id"
                  @click="toggleBelowOneYear(item, false)"
                >
                  Beri Kuota
                </button>
                <button
                  type="button"
                  class="sq-act-btn act-edit"
                  @click="openEditModal(item)"
                >
                  Sesuaikan
                </button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <!-- Mobile Native Cards (< 769px) -->
      <div class="sq-mobile-list">
        <div v-if="loading" class="sq-mob-empty">Memuat daftar naker...</div>
        <div v-else-if="nakers.length === 0" class="sq-mob-empty">Tidak ada naker yang sesuai filter.</div>
        <div
          v-else
          v-for="item in nakers"
          :key="'mob-' + item.id"
          class="sq-mob-card"
          :class="{ 'is-below': !item.eligible_cuti }"
        >
          <div class="sq-mob-top">
            <div class="sq-mob-identity">
              <div class="sq-naker-name">{{ item.nama }}</div>
              <div class="sq-naker-layanan">{{ item.layanan || '-' }}</div>
            </div>
            <span v-if="!item.eligible_cuti" class="sq-badge badge-below">Belum 1 Thn</span>
            <span v-else-if="item.is_custom_quota" class="sq-badge badge-custom">Disesuaikan</span>
            <span v-else class="sq-badge badge-ok">Dapat Cuti</span>
          </div>

          <div class="sq-mob-bottom">
            <div class="sq-mob-quota">
              <strong :class="!item.eligible_cuti ? 'text-rose' : ''">{{ item.hak_cuti }} Hari</strong>
              <span> &bull; Sisa {{ item.sisa_cuti }} Hari</span>
            </div>
            <div class="sq-mob-btns">
              <button
                v-if="item.eligible_cuti"
                type="button"
                class="sq-act-btn act-warn"
                :disabled="savingRowId === item.id"
                @click="toggleBelowOneYear(item, true)"
              >
                Belum 1 Thn
              </button>
              <button
                v-else
                type="button"
                class="sq-act-btn act-ok"
                :disabled="savingRowId === item.id"
                @click="toggleBelowOneYear(item, false)"
              >
                Beri Kuota
              </button>
              <button type="button" class="sq-act-btn act-edit" @click="openEditModal(item)">
                Sesuaikan
              </button>
            </div>
          </div>
        </div>
      </div>

      <div v-if="totalPages > 1" class="sq-pagination">
        <span class="sq-page-info">Halaman <strong>{{ page }}</strong> / {{ totalPages }} ({{ totalRecords }} naker)</span>
        <div class="sq-page-btns">
          <button type="button" class="sq-pg-btn" :disabled="page <= 1" @click="page--; fetchData();">&larr; Sebelumnya</button>
          <button type="button" class="sq-pg-btn" :disabled="page >= totalPages" @click="page++; fetchData();">Selanjutnya &rarr;</button>
        </div>
      </div>
    </section>

    <!-- Modal Penyesuaian Ringkas (Hanya Muncul Saat Klik "Sesuaikan") -->
    <Teleport to="body">
      <div v-if="showEditModal && editTarget" class="sq-modal-backdrop" @click.self="closeEditModal">
        <div class="sq-modal-card">
          <div class="sq-modal-head">
            <div>
              <h4 class="sq-modal-title">Sesuaikan Kuota Naker</h4>
              <p class="sq-modal-sub">{{ editTarget.nama }} &bull; {{ editTarget.layanan || '-' }}</p>
            </div>
            <button type="button" class="sq-modal-close" @click="closeEditModal">&times;</button>
          </div>

          <form @submit.prevent="saveEditModal" class="sq-modal-body">
            <div class="sq-modal-status-row">
              <button
                type="button"
                class="sq-modal-choice"
                :class="{ active: !editForm.is_below_min_tenure }"
                @click="editForm.is_below_min_tenure = false"
              >
                ✓ Sudah &ge; 1 Tahun (Dapat Cuti)
              </button>
              <button
                type="button"
                class="sq-modal-choice is-danger"
                :class="{ active: editForm.is_below_min_tenure }"
                @click="editForm.is_below_min_tenure = true"
              >
                ✕ Belum 1 Tahun (Kuota 0)
              </button>
            </div>

            <div v-if="!editForm.is_below_min_tenure" class="sq-modal-field">
              <label class="sq-modal-label">Jatah Kuota Naker Ini (Hari / Tahun)</label>
              <input v-model.number="editForm.custom_hak_cuti" type="number" min="0" max="60" class="sq-modal-input" />
              <span class="sq-modal-hint">Standar saat ini adalah {{ rulesForm.annual_quota }} hari. Ubah jika naker ini memiliki jatah khusus.</span>
            </div>

            <div class="sq-modal-field">
              <label class="sq-modal-label">Tanggal Masuk / TMT (Opsional)</label>
              <input v-model="editForm.join_date" type="date" class="sq-modal-input" />
              <span class="sq-modal-hint">Kosongkan bila tidak ingin menghitung otomatis berdasarkan tanggal masuk.</span>
            </div>

            <div class="sq-modal-field">
              <label class="sq-modal-label">No. Akun Finger &amp; Team Leader (Untuk Ekspor Excel DC)</label>
              <div style="display: grid; grid-template-columns: 1fr 1.6fr; gap: 8px; align-items: center;">
                <input
                  v-model="editForm.finger_id"
                  type="text"
                  class="sq-modal-input"
                  placeholder="No. Finger (cth: 1234)"
                />
                <SearchableCombobox
                  v-model="editForm.team_leader"
                  :options="teamLeadersList"
                  placeholder="Nama Team Leader"
                />
              </div>
            </div>

            <div class="sq-modal-footer">
              <button type="button" class="sq-btn-reset" :disabled="savingModal" @click="resetModalToStandard">
                Reset Standar ({{ rulesForm.annual_quota }} Hr)
              </button>
              <div class="sq-modal-right-btns">
                <button type="button" class="sq-btn-cancel" @click="closeEditModal">Batal</button>
                <button type="submit" class="sq-btn-primary" :disabled="savingModal">
                  {{ savingModal ? 'Menyimpan...' : 'Simpan' }}
                </button>
              </div>
            </div>
          </form>
        </div>
      </div>
    </Teleport>
  </div>
</template>

<style scoped>
.simple-quota-panel {
  display: flex;
  flex-direction: column;
  gap: 16px;
}

.sq-alert {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  padding: 11px 16px;
  border-radius: 12px;
  font-size: 0.85rem;
  font-weight: 600;
}
.sq-alert-success {
  background: #ecfdf5;
  border: 1px solid #a7f3d0;
  color: #065f46;
}
.sq-alert-error {
  background: #fef2f2;
  border: 1px solid #fecaca;
  color: #991b1b;
}
.sq-alert-close {
  border: none;
  background: transparent;
  padding: 0 4px;
  font-size: 18px;
  line-height: 1;
  cursor: pointer;
  color: inherit;
}

/* 1. Compact Header Bar */
.sq-top-bar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 12px 18px;
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 16px;
  padding: 14px 20px;
  box-shadow: 0 2px 10px rgba(15, 23, 42, 0.04);
}
.sq-rule-inline-form {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 12px 16px;
}
.sq-rule-item {
  display: inline-flex;
  align-items: center;
  gap: 8px;
}
.sq-inline-label {
  display: inline-flex;
  align-items: center;
  font-size: 0.83rem;
  font-weight: 700;
  color: #334155;
  text-transform: none;
  letter-spacing: normal;
  margin-bottom: 0;
  white-space: nowrap;
}
.sq-inline-input-group {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  height: 38px;
  background: #f8fafc;
  border: 1px solid #cbd5e1;
  border-radius: 10px;
  padding: 0 10px 0 6px;
}
.sq-num-input {
  width: 46px;
  height: 28px;
  margin-top: 0;
  padding: 0;
  border: none;
  background: transparent;
  font-size: 0.92rem;
  font-weight: 800;
  color: #0f172a;
  text-align: center;
}
.sq-num-input:focus {
  outline: none;
  box-shadow: none;
}
.sq-unit {
  font-size: 0.78rem;
  font-weight: 600;
  color: #64748b;
  white-space: nowrap;
}
.sq-btn-primary {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  height: 38px;
  padding: 0 16px;
  border: none;
  border-radius: 10px;
  background: #2563eb;
  color: #ffffff;
  font-size: 0.83rem;
  font-weight: 700;
  cursor: pointer;
  white-space: nowrap;
}
.sq-btn-primary:hover:not(:disabled) {
  background: #1d4ed8;
}

.sq-summary-pills {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}
.sq-pill {
  font-size: 0.78rem;
  padding: 5px 11px;
  border-radius: 999px;
  font-weight: 600;
}
.pill-neutral { background: #f1f5f9; color: #334155; }
.pill-green { background: #ecfdf5; color: #047857; }
.pill-red { background: #fef2f2; color: #b91c1c; }
.pill-purple { background: #f5f3ff; color: #6d28d9; }

/* 1B. Submission Window Control Card */
.sq-window-card {
  background: #ffffff;
  border: 1px solid #cbd5e1;
  border-radius: 16px;
  padding: 16px 20px;
  box-shadow: 0 2px 10px rgba(15, 23, 42, 0.04);
  display: flex;
  flex-direction: column;
  gap: 12px;
}
.sq-window-head {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: 10px;
}
.sq-window-title {
  margin: 0 0 2px;
  font-size: 0.98rem;
  font-weight: 800;
  color: #0f172a;
}
.sq-window-sub {
  margin: 0;
  font-size: 0.82rem;
  color: #475569;
}
.sq-win-status-pill {
  display: inline-flex;
  align-items: center;
  padding: 5px 12px;
  border-radius: 999px;
  font-size: 0.76rem;
  font-weight: 800;
  white-space: nowrap;
}
.sq-win-status-pill.is-open {
  background: #dcfce7;
  color: #166534;
  border: 1px solid #86efac;
}
.sq-win-status-pill.is-closed {
  background: #fee2e2;
  color: #991b1b;
  border: 1px solid #fca5a5;
}
.sq-window-controls {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px 14px;
}
.sq-mode-select {
  width: auto;
  height: 38px;
  margin: 0;
  padding: 0 10px;
  border: 1px solid #cbd5e1;
  border-radius: 10px;
  background: #f8fafc;
  font-size: 0.82rem;
  font-weight: 700;
  color: #0f172a;
}
.sq-win-quick-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin-left: auto;
}
.sq-quick-open-btn,
.sq-quick-close-btn,
.sq-quick-sched-btn {
  display: inline-flex;
  align-items: center;
  height: 36px;
  padding: 0 12px;
  border-radius: 9px;
  font-size: 0.78rem;
  font-weight: 700;
  cursor: pointer;
  white-space: nowrap;
}
.sq-quick-open-btn {
  background: #ecfdf5;
  border: 1px solid #6ee7b7;
  color: #047857;
}
.sq-quick-open-btn:hover:not(:disabled) { background: #d1fae5; }
.sq-quick-close-btn {
  background: #fef2f2;
  border: 1px solid #fca5a5;
  color: #b91c1c;
}
.sq-quick-close-btn:hover:not(:disabled) { background: #fee2e2; }
.sq-quick-sched-btn {
  background: #eff6ff;
  border: 1px solid #bfdbfe;
  color: #1d4ed8;
}
.sq-quick-sched-btn:hover:not(:disabled) { background: #dbeafe; }

.sq-daily-limit-card {
  border-color: #fde68a;
  background: linear-gradient(135deg, #ffffff 0%, #fffbeb 100%);
}
.sq-win-status-pill.is-limit-active {
  background: #fef3c7;
  color: #92400e;
  border: 1px solid #fcd34d;
}
.sq-layanan-override-box {
  margin-top: 12px;
  padding-top: 12px;
  border-top: 1px dashed #e2e8f0;
  display: flex;
  flex-direction: column;
  gap: 10px;
}
.sq-override-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
}
.sq-override-title {
  font-size: 0.78rem;
  font-weight: 700;
  color: #334155;
}
.sq-override-add-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px 10px;
}
.sq-override-select {
  min-width: 220px;
}
.sq-override-chips {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}
.sq-override-chip {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  padding: 5px 10px;
  border-radius: 999px;
  background: #eff6ff;
  border: 1px solid #bfdbfe;
  color: #1e40af;
  font-size: 0.76rem;
}
.sq-override-remove {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 18px;
  height: 18px;
  border: none;
  border-radius: 50%;
  background: #dbeafe;
  color: #1e3a8a;
  font-size: 0.7rem;
  font-weight: 800;
  cursor: pointer;
}
.sq-override-remove:hover:not(:disabled) {
  background: #fecaca;
  color: #991b1b;
}
.sq-override-empty {
  margin: 0;
  font-size: 0.76rem;
  color: #64748b;
}

/* 2. Spotlight Card */
.sq-spotlight-card {
  background: linear-gradient(135deg, #fffcfc 0%, #fff5f5 100%);
  border: 1px solid #fecaca;
  border-left: 5px solid #ef4444;
  border-radius: 16px;
  padding: 16px 20px;
  box-shadow: 0 2px 10px rgba(239, 68, 68, 0.04);
}
.sq-spotlight-header {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 12px 16px;
  margin-bottom: 12px;
}
.sq-spotlight-title {
  margin: 0 0 3px;
  font-size: 1rem;
  font-weight: 800;
  color: #991b1b;
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
}
.sq-count-badge {
  background: #ef4444;
  color: #ffffff;
  font-size: 0.74rem;
  font-weight: 800;
  padding: 2px 9px;
  border-radius: 999px;
}
.sq-spotlight-sub {
  margin: 0;
  font-size: 0.82rem;
  color: #7f1d1d;
}
.sq-quick-add-box {
  display: flex;
  align-items: center;
  gap: 8px;
}
.sq-quick-select {
  width: 245px;
  height: 38px;
  margin-top: 0;
  padding: 0 12px;
  border: 1px solid #fca5a5;
  border-radius: 10px;
  font-size: 0.83rem;
  color: #0f172a;
  background: #ffffff;
}
.sq-btn-danger-outline {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  height: 38px;
  padding: 0 14px;
  border: 1.5px solid #ef4444;
  background: #ffffff;
  color: #dc2626;
  border-radius: 10px;
  font-size: 0.82rem;
  font-weight: 700;
  cursor: pointer;
  white-space: nowrap;
}
.sq-btn-danger-outline:hover:not(:disabled) {
  background: #ef4444;
  color: #ffffff;
}
.sq-spotlight-empty {
  padding: 12px 14px;
  background: rgba(255, 255, 255, 0.8);
  border: 1px dashed #fca5a5;
  border-radius: 10px;
  font-size: 0.82rem;
  color: #7f1d1d;
}
.sq-spotlight-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(300px, 1fr));
  gap: 10px;
}
.sq-spot-chip-card {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  background: #ffffff;
  border: 1px solid #fecaca;
  border-radius: 12px;
  padding: 10px 12px;
}
.sq-spot-name {
  font-size: 0.85rem;
  font-weight: 700;
  color: #0f172a;
}
.sq-spot-meta {
  font-size: 0.74rem;
  color: #64748b;
  margin-top: 2px;
}
.sq-spot-actions {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-shrink: 0;
}
.sq-zero-badge {
  background: #fef2f2;
  color: #b91c1c;
  font-size: 0.73rem;
  font-weight: 800;
  padding: 3px 8px;
  border-radius: 999px;
}
.sq-btn-grant {
  display: inline-flex;
  align-items: center;
  height: 30px;
  padding: 0 10px;
  border: none;
  border-radius: 8px;
  background: #10b981;
  color: #ffffff;
  font-size: 0.75rem;
  font-weight: 700;
  cursor: pointer;
}
.sq-btn-grant:hover:not(:disabled) {
  background: #059669;
}

/* 3. Clean Table Card */
.sq-card {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 16px;
  padding: 20px;
  box-shadow: 0 2px 10px rgba(15, 23, 42, 0.04);
}
.sq-card-head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  margin-bottom: 14px;
}
.sq-card-title {
  margin: 0 0 2px;
  font-size: 1.05rem;
  font-weight: 800;
  color: #0f172a;
}
.sq-card-sub {
  margin: 0;
  font-size: 0.83rem;
  color: #64748b;
}
.sq-filter-pills {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}
.sq-f-pill {
  display: inline-flex;
  align-items: center;
  height: 32px;
  padding: 0 12px;
  border: 1px solid #cbd5e1;
  background: #ffffff;
  color: #475569;
  border-radius: 999px;
  font-size: 0.78rem;
  font-weight: 700;
  cursor: pointer;
  white-space: nowrap;
}
.sq-f-pill.active {
  background: #2563eb;
  border-color: #2563eb;
  color: #ffffff;
}
.sq-f-pill.pill-warn.active {
  background: #ef4444;
  border-color: #ef4444;
}

.sq-toolbar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px;
  margin-bottom: 14px;
}
.sq-search-wrap {
  flex: 1 1 240px;
  display: flex;
  align-items: center;
  gap: 8px;
  height: 38px;
  padding: 0 12px;
  background: #f8fafc;
  border: 1px solid #cbd5e1;
  border-radius: 10px;
}
.sq-search-input {
  flex: 1;
  width: auto;
  height: 100%;
  margin-top: 0;
  padding: 0;
  border: none;
  background: transparent;
  font-size: 0.85rem;
  color: #0f172a;
}
.sq-search-input:focus {
  outline: none;
  box-shadow: none;
}
.sq-clear-search {
  border: none;
  background: transparent;
  padding: 0 4px;
  font-size: 16px;
  line-height: 1;
  color: #94a3b8;
  cursor: pointer;
}
.sq-select {
  width: auto;
  min-width: 170px;
  height: 38px;
  margin-top: 0;
  padding: 0 12px;
  border: 1px solid #cbd5e1;
  border-radius: 10px;
  font-size: 0.84rem;
  font-weight: 600;
  color: #0f172a;
  background: #ffffff;
}
.sq-select.small {
  min-width: 105px;
}

.sq-table-wrap {
  width: 100%;
  overflow-x: auto;
  border: 1px solid #e2e8f0;
  border-radius: 12px;
}
.sq-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 0.85rem;
}
.sq-table th {
  text-align: left;
  padding: 11px 16px;
  font-size: 0.72rem;
  font-weight: 800;
  letter-spacing: 0.04em;
  text-transform: uppercase;
  color: #64748b;
  background: #f8fafc;
  border-bottom: 1.5px solid #e2e8f0;
  white-space: nowrap;
}
.sq-table td {
  padding: 11px 16px;
  border-bottom: 1px solid #f1f5f9;
  vertical-align: middle;
}
.sq-table tr:hover td {
  background: #f8fafc;
}
.sq-table tr.row-ineligible td {
  background: #fff9f9;
}
.sq-table tr.row-ineligible:hover td {
  background: #fef2f2;
}
.sq-empty-cell {
  text-align: center;
  padding: 24px !important;
  color: #64748b;
}
.sq-naker-name {
  font-weight: 700;
  color: #0f172a;
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
}
.sq-tmt-tag {
  font-size: 0.7rem;
  font-weight: 600;
  padding: 1px 7px;
  border-radius: 999px;
  background: #f1f5f9;
  color: #475569;
}
.sq-naker-layanan {
  font-size: 0.74rem;
  color: #64748b;
  margin-top: 2px;
}
.sq-quota-main {
  font-weight: 800;
  color: #0f172a;
}
.sq-quota-sisa {
  font-size: 0.8rem;
  color: #64748b;
}
.sq-badge {
  display: inline-flex;
  align-items: center;
  padding: 3px 10px;
  border-radius: 999px;
  font-size: 0.74rem;
  font-weight: 700;
}
.badge-ok { background: #ecfdf5; color: #047857; }
.badge-below { background: #fef2f2; color: #b91c1c; }
.badge-custom { background: #f5f3ff; color: #6d28d9; }

.sq-act-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  height: 30px;
  padding: 0 11px;
  border-radius: 8px;
  font-size: 0.76rem;
  font-weight: 700;
  cursor: pointer;
  border: 1px solid transparent;
}
.sq-act-btn + .sq-act-btn {
  margin-left: 6px;
}
.act-warn {
  background: #fff5f5;
  border-color: #fecaca;
  color: #b91c1c;
}
.act-warn:hover:not(:disabled) {
  background: #fee2e2;
}
.act-ok {
  background: #ecfdf5;
  border-color: #a7f3d0;
  color: #047857;
}
.act-ok:hover:not(:disabled) {
  background: #d1fae5;
}
.act-edit {
  background: #f8fafc;
  border-color: #cbd5e1;
  color: #334155;
}
.act-edit:hover {
  background: #f1f5f9;
}
.text-rose {
  color: #be123c;
}

/* Mobile Native Cards */
.sq-mobile-list {
  display: none;
  flex-direction: column;
  gap: 10px;
}
.sq-mob-empty {
  padding: 20px;
  text-align: center;
  font-size: 0.84rem;
  color: #64748b;
  background: #f8fafc;
  border-radius: 12px;
  border: 1px dashed #cbd5e1;
}
.sq-mob-card {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 14px;
  padding: 13px 14px;
  display: flex;
  flex-direction: column;
  gap: 10px;
}
.sq-mob-card.is-below {
  background: #fffafa;
  border-color: #fecaca;
}
.sq-mob-top {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 10px;
}
.sq-mob-identity {
  min-width: 0;
  flex: 1;
}
.sq-mob-bottom {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  padding-top: 8px;
  border-top: 1px solid #f1f5f9;
}
.sq-mob-quota {
  font-size: 0.84rem;
  color: #475569;
}
.sq-mob-btns {
  display: flex;
  align-items: center;
}

/* Pagination */
.sq-pagination {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  margin-top: 14px;
}
.sq-page-info {
  font-size: 0.82rem;
  color: #64748b;
}
.sq-page-btns {
  display: flex;
  gap: 8px;
}
.sq-pg-btn {
  display: inline-flex;
  align-items: center;
  height: 34px;
  padding: 0 12px;
  border-radius: 8px;
  border: 1px solid #cbd5e1;
  background: #ffffff;
  font-size: 0.8rem;
  font-weight: 600;
  color: #0f172a;
  cursor: pointer;
}
.sq-pg-btn:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}

/* Modal Penyesuaian */
.sq-modal-backdrop {
  position: fixed;
  inset: 0;
  background: rgba(15, 23, 42, 0.52);
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 16px;
  z-index: 1000;
}
.sq-modal-card {
  width: 100%;
  max-width: 460px;
  background: #ffffff;
  border-radius: 16px;
  border: 1px solid #e2e8f0;
  box-shadow: 0 16px 36px rgba(15, 23, 42, 0.2);
  overflow: hidden;
}
.sq-modal-head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 12px;
  padding: 16px 20px;
  border-bottom: 1px solid #f1f5f9;
}
.sq-modal-title {
  margin: 0;
  font-size: 1.05rem;
  font-weight: 800;
  color: #0f172a;
}
.sq-modal-sub {
  margin: 3px 0 0;
  font-size: 0.8rem;
  color: #64748b;
}
.sq-modal-close {
  border: none;
  background: transparent;
  padding: 0 4px;
  font-size: 22px;
  line-height: 1;
  color: #94a3b8;
  cursor: pointer;
}
.sq-modal-body {
  padding: 18px 20px;
  display: flex;
  flex-direction: column;
  gap: 14px;
}
.sq-modal-status-row {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 8px;
}
.sq-modal-choice {
  padding: 10px 10px;
  border-radius: 10px;
  border: 1.5px solid #e2e8f0;
  background: #f8fafc;
  color: #475569;
  font-size: 0.78rem;
  font-weight: 700;
  cursor: pointer;
  text-align: center;
}
.sq-modal-choice.active {
  background: #ecfdf5;
  border-color: #10b981;
  color: #047857;
}
.sq-modal-choice.is-danger.active {
  background: #fef2f2;
  border-color: #ef4444;
  color: #b91c1c;
}
.sq-modal-field {
  display: flex;
  flex-direction: column;
  gap: 5px;
}
.sq-modal-label {
  font-size: 0.78rem;
  font-weight: 700;
  color: #334155;
  text-transform: none;
  letter-spacing: normal;
  margin-bottom: 0;
}
.sq-modal-input {
  width: 100%;
  height: 40px;
  margin-top: 0;
  padding: 0 12px;
  border: 1.5px solid #cbd5e1;
  border-radius: 10px;
  font-size: 0.9rem;
  color: #0f172a;
  background: #ffffff;
}
.sq-modal-hint {
  font-size: 0.74rem;
  color: #64748b;
}
.sq-modal-footer {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  padding-top: 8px;
  border-top: 1px solid #f1f5f9;
}
.sq-modal-right-btns {
  display: flex;
  align-items: center;
  gap: 8px;
}
.sq-btn-reset {
  display: inline-flex;
  align-items: center;
  height: 36px;
  padding: 0 12px;
  border: 1px solid #cbd5e1;
  border-radius: 9px;
  background: #ffffff;
  color: #475569;
  font-size: 0.78rem;
  font-weight: 600;
  cursor: pointer;
}
.sq-btn-cancel {
  display: inline-flex;
  align-items: center;
  height: 36px;
  padding: 0 14px;
  border: none;
  border-radius: 9px;
  background: #f1f5f9;
  color: #475569;
  font-size: 0.8rem;
  font-weight: 600;
  cursor: pointer;
}

@media (max-width: 768px) {
  .sq-top-bar,
  .sq-spotlight-card,
  .sq-card {
    padding: 14px;
  }
  .sq-rule-inline-form {
    width: 100%;
    flex-direction: column;
    align-items: stretch;
    gap: 10px;
  }
  .sq-rule-item {
    justify-content: space-between;
    width: 100%;
  }
  .sq-btn-primary {
    width: 100%;
    height: 40px;
  }
  .sq-quick-add-box {
    width: 100%;
  }
  .sq-quick-select {
    flex: 1;
    width: auto;
    height: 40px;
    font-size: 15px;
  }
  .sq-btn-danger-outline {
    height: 40px;
  }
  .sq-spotlight-grid {
    grid-template-columns: 1fr;
  }
  .sq-search-wrap,
  .sq-select,
  .sq-select.small {
    width: 100%;
    flex: 1 1 100%;
    height: 40px;
  }
  .sq-table-wrap {
    display: none;
  }
  .sq-mobile-list {
    display: flex;
  }
  .sq-modal-status-row {
    grid-template-columns: 1fr;
  }
}
</style>
