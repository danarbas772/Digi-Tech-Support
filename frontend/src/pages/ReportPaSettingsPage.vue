<script setup>
import { ref, computed, onMounted, watch } from 'vue';
import api from '../services/api';
import { useAuthStore } from '../stores/auth';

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

const activeTab = ref('service'); // 'service' | 'user' | 'history' | 'edit_pa'
const historySearch = ref('');
const historyServiceFilter = ref('all');
const services = ref([]);
const userOverrides = ref([]);
const allUsers = ref([]);

// Edit PA per TL & Layanan state
const editTl = ref('');
const editLayanan = ref('');
const editIndicators = ref([]);
const editAgents = ref([]);
const editLoading = ref(false);
const editSaving = ref(false);
const editNotice = ref('');
const editNoticeType = ref('success');

const editTeamLeaders = computed(() => {
  const map = new Map();
  for (const u of allUsers.value) {
    const tl = String(u.team_leader || '').trim();
    if (!tl) continue;
    if (!map.has(tl)) {
      map.set(tl, { name: tl, layanans: new Set(), count: 0 });
    }
    const entry = map.get(tl);
    entry.count++;
    if (u.layanan) entry.layanans.add(String(u.layanan).trim());
  }
  return Array.from(map.values())
    .map((e) => ({
      name: e.name,
      count: e.count,
      layanans: Array.from(e.layanans).sort((a, b) => a.localeCompare(b)),
    }))
    .sort((a, b) => a.name.localeCompare(b.name));
});

const editSelectedTlObj = computed(() => {
  if (!editTl.value) return null;
  return editTeamLeaders.value.find((t) => t.name === editTl.value) || null;
});

const editAvailableLayanans = computed(() => {
  return editSelectedTlObj.value ? editSelectedTlObj.value.layanans : [];
});

const editHasMultipleLayanans = computed(() => editAvailableLayanans.value.length > 1);

const editActiveLayanan = computed(() => {
  if (!editTl.value) return '';
  if (editHasMultipleLayanans.value) return editLayanan.value;
  return editAvailableLayanans.value[0] || '';
});

async function fetchTeamPaValues() {
  if (!editTl.value) {
    editIndicators.value = [];
    editAgents.value = [];
    return;
  }
  editLoading.value = true;
  editNotice.value = '';
  try {
    const params = {
      tahun: Number(selectedYear.value),
      bulan: Number(selectedMonth.value),
      team_leader: editTl.value,
    };
    if (editActiveLayanan.value) {
      params.layanan = editActiveLayanan.value;
    }
    const { data } = await api.get('/report-pa/team-values', { params });
    editIndicators.value = Array.isArray(data?.indicators) ? data.indicators : [];
    const agents = Array.isArray(data?.agents) ? data.agents : [];
    editAgents.value = agents.map((a) => {
      const drafts = {};
      for (const ind of editIndicators.value) {
        const val = a.values?.[ind.code];
        drafts[ind.code] = val !== null && val !== undefined ? toInputStr(val) : '';
      }
      return {
        ...a,
        drafts,
      };
    });
  } catch (err) {
    editNotice.value = err?.response?.data?.message || 'Gagal memuat data PA agent.';
    editNoticeType.value = 'error';
  } finally {
    editLoading.value = false;
  }
}

async function saveTeamPaValues() {
  if (!editAgents.value.length || editSaving.value) return;
  editSaving.value = true;
  editNotice.value = '';
  try {
    const payload = {
      tahun: Number(selectedYear.value),
      bulan: Number(selectedMonth.value),
      clear_empty: true,
      rows: editAgents.value.map((a) => ({
        user_id: Number(a.user_id),
        values: { ...a.drafts },
      })),
    };
    const { data } = await api.post('/report-pa/paste-save', payload);
    editNotice.value = data?.message || 'Perubahan nilai PA berhasil disimpan.';
    editNoticeType.value = 'success';
    await fetchTeamPaValues();
  } catch (err) {
    editNotice.value = err?.response?.data?.message || 'Gagal menyimpan perubahan PA.';
    editNoticeType.value = 'error';
  } finally {
    editSaving.value = false;
  }
}

watch(editTl, () => {
  if (editHasMultipleLayanans.value) {
    editLayanan.value = editAvailableLayanans.value[0] || '';
  } else {
    editLayanan.value = '';
  }
  fetchTeamPaValues();
});

watch(editLayanan, () => {
  if (editTl.value) {
    fetchTeamPaValues();
  }
});

const filteredUserOverrides = computed(() => {
  let list = userOverrides.value || [];
  if (historyServiceFilter.value !== 'all') {
    list = list.filter((r) => r.template_key === historyServiceFilter.value);
  }
  const q = historySearch.value.trim().toLowerCase();
  if (q) {
    list = list.filter((r) =>
      String(r.name || '').toLowerCase().includes(q)
      || String(r.email || '').toLowerCase().includes(q)
      || String(r.layanan || '').toLowerCase().includes(q)
      || String(r.team_leader || '').toLowerCase().includes(q)
    );
  }
  return list;
});

const serviceDrafts = ref({}); // { [templateKey]: { [code]: string } }
const savingServiceKey = ref('');

// Per-user override form
const userSearch = ref('');
const selectedUserId = ref('');
const userDrafts = ref({}); // { [code]: string }
const savingUser = ref(false);

const loading = ref(false);
const errorMsg = ref('');
const noticeMsg = ref('');

const years = computed(() => {
  const current = now.getFullYear();
  const list = new Set([current - 1, current, current + 1]);
  availablePeriods.value.forEach((p) => {
    if (p?.tahun) list.add(Number(p.tahun));
  });
  return Array.from(list).sort((a, b) => b - a);
});

const selectedPeriodLabel = computed(() => {
  const m = Number(selectedMonth.value || now.getMonth() + 1);
  const y = Number(selectedYear.value || now.getFullYear());
  const monthName = months.find((item) => item.value === m)?.label || '';
  return `${monthName} ${y}`;
});

const filteredUsers = computed(() => {
  const q = userSearch.value.trim().toLowerCase();
  if (!q) return allUsers.value.slice(0, 60);
  return allUsers.value.filter((u) => {
    const hay = `${u.name} ${u.email} ${u.layanan} ${u.team_leader || ''}`.toLowerCase();
    return hay.includes(q);
  }).slice(0, 60);
});

const selectedUser = computed(() => {
  if (!selectedUserId.value) return null;
  return allUsers.value.find((u) => Number(u.id) === Number(selectedUserId.value)) || null;
});

const selectedUserService = computed(() => {
  if (!selectedUser.value) return null;
  return services.value.find((s) => s.key === selectedUser.value.template_key) || null;
});

function toInputStr(val) {
  if (val === null || val === undefined || val === '') return '';
  const n = Number(val);
  if (Number.isNaN(n)) return String(val);
  return Number.isInteger(n) ? String(n) : String(n).replace('.', ',');
}

function formatNum(val) {
  if (val === null || val === undefined || val === '') return '-';
  const n = Number(val);
  if (Number.isNaN(n)) return String(val);
  return Number.isInteger(n) ? String(n) : n.toFixed(2).replace('.', ',');
}

function syncServiceDrafts() {
  const next = {};
  for (const svc of services.value) {
    const map = {};
    for (const ind of svc.indicators || []) {
      map[ind.code] = toInputStr(ind.effective_target);
    }
    next[svc.key] = map;
  }
  serviceDrafts.value = next;
}

function syncUserDrafts() {
  const svc = selectedUserService.value;
  if (!svc || !selectedUser.value) {
    userDrafts.value = {};
    return;
  }
  const existing = userOverrides.value.find((o) => Number(o.user_id) === Number(selectedUser.value.id));
  const existingMap = {};
  if (existing && Array.isArray(existing.targets)) {
    for (const t of existing.targets) {
      existingMap[t.code] = t.target_value;
    }
  }
  const next = {};
  for (const ind of svc.indicators || []) {
    next[ind.code] = Object.prototype.hasOwnProperty.call(existingMap, ind.code)
      ? toInputStr(existingMap[ind.code])
      : '';
  }
  userDrafts.value = next;
}

async function fetchSettings(useExplicitPeriod = false) {
  loading.value = true;
  errorMsg.value = '';
  try {
    const params = {};
    if (useExplicitPeriod && selectedYear.value && selectedMonth.value) {
      params.tahun = selectedYear.value;
      params.bulan = selectedMonth.value;
    }
    const { data } = await api.get('/report-pa/settings', { params });
    availablePeriods.value = Array.isArray(data?.available_periods) ? data.available_periods : [];
    services.value = Array.isArray(data?.services) ? data.services : [];
    userOverrides.value = Array.isArray(data?.user_overrides) ? data.user_overrides : [];
    allUsers.value = Array.isArray(data?.users) ? data.users : [];
    if (!useExplicitPeriod && data?.period) {
      selectedYear.value = Number(data.period.tahun);
      selectedMonth.value = Number(data.period.bulan);
    }
    syncServiceDrafts();
    syncUserDrafts();
  } catch (err) {
    errorMsg.value = err?.response?.data?.message || 'Gagal memuat konfigurasi Setting PA.';
  } finally {
    loading.value = false;
  }
}

async function saveServiceTargets(svc) {
  savingServiceKey.value = svc.key;
  errorMsg.value = '';
  noticeMsg.value = '';
  try {
    const payload = {
      template_key: svc.key,
      tahun: Number(selectedYear.value),
      bulan: Number(selectedMonth.value),
      targets: serviceDrafts.value[svc.key] || {},
    };
    const { data } = await api.put('/report-pa/targets', payload);
    noticeMsg.value = data?.message || `Target layanan ${svc.label} berhasil disimpan.`;
    await fetchSettings(true);
  } catch (err) {
    errorMsg.value = err?.response?.data?.message || `Gagal menyimpan target layanan ${svc.label}.`;
  } finally {
    savingServiceKey.value = '';
  }
}

async function resetServiceTargets(svc) {
  savingServiceKey.value = svc.key;
  errorMsg.value = '';
  noticeMsg.value = '';
  try {
    const emptyTargets = {};
    for (const ind of svc.indicators || []) {
      emptyTargets[ind.code] = '';
    }
    await api.put('/report-pa/targets', {
      template_key: svc.key,
      tahun: Number(selectedYear.value),
      bulan: Number(selectedMonth.value),
      targets: emptyTargets,
    });
    noticeMsg.value = `Target layanan ${svc.label} dikembalikan ke nilai default.`;
    await fetchSettings(true);
  } catch (err) {
    errorMsg.value = err?.response?.data?.message || 'Gagal mereset target layanan.';
  } finally {
    savingServiceKey.value = '';
  }
}

function selectUserForOverride(uid) {
  selectedUserId.value = uid ? String(uid) : '';
  activeTab.value = 'user';
  syncUserDrafts();
}

async function saveUserOverride() {
  if (!selectedUser.value) return;
  savingUser.value = true;
  errorMsg.value = '';
  noticeMsg.value = '';
  try {
    const payload = {
      user_id: Number(selectedUser.value.id),
      tahun: Number(selectedYear.value),
      bulan: Number(selectedMonth.value),
      targets: userDrafts.value || {},
    };
    const { data } = await api.put('/report-pa/user-targets', payload);
    noticeMsg.value = data?.message || 'Target khusus naker berhasil disimpan.';
    await fetchSettings(true);
  } catch (err) {
    errorMsg.value = err?.response?.data?.message || 'Gagal menyimpan target khusus naker.';
  } finally {
    savingUser.value = false;
  }
}

async function deleteUserOverride(overrideRow) {
  savingUser.value = true;
  errorMsg.value = '';
  noticeMsg.value = '';
  try {
    const { data } = await api.delete(`/report-pa/user-targets/${overrideRow.user_id}`, {
      params: {
        tahun: Number(selectedYear.value),
        bulan: Number(selectedMonth.value),
      },
    });
    noticeMsg.value = data?.message || 'Target khusus naker berhasil direset.';
    await fetchSettings(true);
  } catch (err) {
    errorMsg.value = err?.response?.data?.message || 'Gagal mereset target khusus naker.';
  } finally {
    savingUser.value = false;
  }
}

watch(selectedUserId, () => {
  syncUserDrafts();
});

watch([selectedMonth, selectedYear], ([newM, newY], [oldM, oldY]) => {
  if (oldM === null || oldY === null) return;
  if (newM && newY && (newM !== oldM || newY !== oldY)) {
    noticeMsg.value = '';
    fetchSettings(true);
    if (activeTab.value === 'edit_pa' && editTl.value) {
      fetchTeamPaValues();
    }
  }
});

onMounted(() => {
  fetchSettings(true);
});
</script>

<template>
  <section class="setting-pa-page">
    <!-- Header -->
    <div class="page-head">
      <div class="page-head-left">
        <div class="badges-row">
          <span class="badge-pill badge-primary">REPORTING</span>
          <span class="badge-pill badge-neutral">Periode: {{ selectedPeriodLabel }}</span>
          <span class="badge-pill badge-role">{{ auth.displayRoleLabel }}</span>
        </div>
        <h2 class="page-title">Setting PA</h2>
        <p class="page-desc">
          Atur <strong>TARGET</strong> per layanan (berlaku untuk seluruh naker pada layanan tersebut) atau override khusus per <strong>akun naker</strong>.
        </p>
      </div>
    </div>

    <!-- Period Filter Card -->
    <div class="period-filter-card">
      <div class="period-card-grid">
        <div class="period-field">
          <label for="sp-bulan" class="period-field-label">BULAN PA <span class="req-star">*</span></label>
          <select id="sp-bulan" v-model="selectedMonth" class="period-field-control">
            <option v-for="m in months" :key="m.value" :value="m.value">{{ m.label }}</option>
          </select>
        </div>

        <div class="period-field">
          <label for="sp-tahun" class="period-field-label">TAHUN <span class="req-star">*</span></label>
          <select id="sp-tahun" v-model="selectedYear" class="period-field-control">
            <option v-for="y in years" :key="y" :value="y">{{ y }}</option>
          </select>
        </div>

        <div class="period-field">
          <button type="button" class="btn-search" :disabled="loading" @click="fetchSettings(true)">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round">
              <circle cx="11" cy="11" r="8"></circle>
              <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
            </svg>
            <span>{{ loading ? 'Searching...' : 'Search' }}</span>
          </button>
        </div>
      </div>
    </div>

    <!-- Notices -->
    <div v-if="noticeMsg" class="success-banner">{{ noticeMsg }}</div>
    <div v-if="errorMsg" class="error-banner">{{ errorMsg }}</div>

    <!-- Tabs (Labul Style) -->
    <div class="ulp-subtab-bar">
      <button
        type="button"
        class="ulp-subtab-btn"
        :class="{ active: activeTab === 'service' }"
        @click="activeTab = 'service'"
      >
        Target per Layanan
        <span class="ulp-subtab-count">{{ services.length }}</span>
      </button>
      <button
        type="button"
        class="ulp-subtab-btn"
        :class="{ active: activeTab === 'user' }"
        @click="activeTab = 'user'"
      >
        Target per Akun Naker
        <span class="ulp-subtab-count">{{ allUsers.length }}</span>
      </button>
      <button
        type="button"
        class="ulp-subtab-btn"
        :class="{ active: activeTab === 'history' }"
        @click="activeTab = 'history'"
      >
        🕘 Riwayat Target Khusus
        <span class="ulp-subtab-count">{{ userOverrides.length }}</span>
      </button>
      <button
        type="button"
        class="ulp-subtab-btn"
        :class="{ active: activeTab === 'edit_pa' }"
        @click="activeTab = 'edit_pa'; if (editTl) fetchTeamPaValues();"
      >
        ✏️ Edit PA
        <span class="ulp-subtab-count">{{ editAgents.length }}</span>
      </button>
    </div>

    <!-- TAB 1: Target per Layanan -->
    <div v-if="activeTab === 'service'" class="services-grid">
      <article
        v-for="svc in services"
        :key="svc.key"
        class="service-card"
        :class="`svc-${svc.key}`"
      >
        <div class="svc-card-head">
          <div>
            <h3 class="svc-title">{{ svc.label }}</h3>
            <p class="svc-sub">Berlaku otomatis untuk seluruh <strong>{{ svc.naker_count }}</strong> naker layanan ini</p>
          </div>
          <span class="svc-badge">{{ svc.naker_count }} naker</span>
        </div>

        <div class="ind-list">
          <div v-for="ind in svc.indicators" :key="ind.code" class="ind-row">
            <div class="ind-info">
              <div class="ind-name">
                {{ ind.indikator }}
                <span v-if="ind.has_override" class="custom-pill">Custom</span>
              </div>
              <div class="ind-meta">
                Satuan: <strong>{{ ind.satuan }}</strong> &bull; Default: <strong>{{ formatNum(ind.default_target) }}</strong>
              </div>
            </div>

            <div class="ind-input-wrap">
              <input
                v-if="serviceDrafts[svc.key]"
                v-model="serviceDrafts[svc.key][ind.code]"
                type="text"
                inputmode="decimal"
                class="target-input"
                :aria-label="`Target ${ind.indikator}`"
                @keydown.enter.prevent="saveServiceTargets(svc)"
              />
              <span class="unit-tag">{{ ind.satuan }}</span>
            </div>
          </div>
        </div>

        <div class="svc-card-foot">
          <button
            v-if="svc.indicators.some((i) => i.has_override)"
            type="button"
            class="btn-outline"
            :disabled="savingServiceKey === svc.key"
            @click="resetServiceTargets(svc)"
          >
            Reset Default
          </button>
          <button
            type="button"
            class="btn-primary"
            :disabled="savingServiceKey === svc.key"
            @click="saveServiceTargets(svc)"
          >
            {{ savingServiceKey === svc.key ? 'Menyimpan...' : 'Simpan Target Layanan' }}
          </button>
        </div>
      </article>
    </div>

    <!-- TAB 2: Target per Akun Naker -->
    <div v-else-if="activeTab === 'user'" class="user-tab-wrap">
      <div class="content-card">
        <h3 class="card-title">Atur Target Khusus per Akun Naker</h3>
        <p class="card-sub">
          Prioritas perhitungan: <strong>Target Khusus Akun</strong> &rarr; <strong>Target Layanan</strong> &rarr; <strong>Default</strong>.
          Kosongkan kolom untuk kembali mengikuti target layanan.
        </p>

        <div class="user-picker-grid">
          <div class="period-field">
            <label for="sp-user-search" class="period-field-label">CARI NAMA / EMAIL / LAYANAN</label>
            <input
              id="sp-user-search"
              v-model="userSearch"
              type="search"
              class="period-field-control"
              placeholder="Ketik nama naker..."
            />
          </div>

          <div class="period-field">
            <label for="sp-user-select" class="period-field-label">PILIH AKUN NAKER <span class="req-star">*</span></label>
            <select id="sp-user-select" v-model="selectedUserId" class="period-field-control">
              <option value="">-- Pilih Akun Naker --</option>
              <option v-for="u in filteredUsers" :key="u.id" :value="String(u.id)">
                {{ u.name }} — {{ u.layanan }}
              </option>
            </select>
          </div>
        </div>

        <div v-if="selectedUser && selectedUserService" class="selected-user-panel">
          <div class="sel-user-head">
            <div>
              <strong>{{ selectedUser.name }}</strong>
              <span class="sel-user-meta">{{ selectedUser.email }} &bull; {{ selectedUser.layanan }}<template v-if="selectedUser.team_leader"> &bull; TL: {{ selectedUser.team_leader }}</template></span>
            </div>
            <span class="svc-badge">{{ selectedUserService.label }}</span>
          </div>

          <div class="ind-list">
            <div v-for="ind in selectedUserService.indicators" :key="ind.code" class="ind-row">
              <div class="ind-info">
                <div class="ind-name">{{ ind.indikator }}</div>
                <div class="ind-meta">
                  Satuan: <strong>{{ ind.satuan }}</strong> &bull;
                  Target Layanan Aktif: <strong>{{ formatNum(ind.effective_target) }}</strong>
                  (Default: {{ formatNum(ind.default_target) }})
                </div>
              </div>

              <div class="ind-input-wrap">
                <input
                  v-model="userDrafts[ind.code]"
                  type="text"
                  inputmode="decimal"
                  class="target-input"
                  :placeholder="formatNum(ind.effective_target)"
                  @keydown.enter.prevent="saveUserOverride"
                />
                <span class="unit-tag">{{ ind.satuan }}</span>
              </div>
            </div>
          </div>

          <div class="svc-card-foot">
            <button type="button" class="btn-primary" :disabled="savingUser" @click="saveUserOverride">
              {{ savingUser ? 'Menyimpan...' : 'Simpan Target Khusus Akun' }}
            </button>
          </div>
        </div>
      </div>
    </div>

    <!-- TAB 3: Riwayat Target Khusus (Labul Style) -->
    <div v-else-if="activeTab === 'history'" class="content-card">
      <div class="ulp-card-head">
        <div>
          <h4>🕘 Riwayat &amp; Daftar Target Khusus ({{ filteredUserOverrides.length }})</h4>
          <p>Akun yang targetnya diubah berbeda dari settingan layanannya pada periode <strong>{{ selectedPeriodLabel }}</strong>.</p>
        </div>
        <div class="ulp-filter-bar">
          <input
            v-model="historySearch"
            type="text"
            placeholder="Cari nama, email, TL, layanan..."
            class="ulp-search-sm"
          />
          <select v-model="historyServiceFilter" class="ulp-input-sm">
            <option value="all">Semua Layanan</option>
            <option v-for="svc in services" :key="svc.key" :value="svc.key">{{ svc.label }}</option>
          </select>
          <button type="button" class="ulp-btn-sm" :disabled="loading" @click="fetchSettings(true)">
            ↻ Refresh
          </button>
        </div>
      </div>

      <div v-if="!filteredUserOverrides.length" class="empty-box">
        Belum ada akun naker dengan target khusus pada filter periode {{ selectedPeriodLabel }}.
      </div>

      <div v-else class="ulp-table-scroll">
        <table class="ulp-table">
          <thead>
            <tr>
              <th class="th-left">Nama Naker</th>
              <th>Layanan</th>
              <th class="th-left">Under TL</th>
              <th class="th-left">Target Khusus</th>
              <th class="th-right">Aksi</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="row in filteredUserOverrides" :key="row.user_id">
              <td class="td-left">
                <strong>{{ row.name }}</strong>
                <div class="u-email">{{ row.email }}</div>
              </td>
              <td>
                <span class="ua-period-badge">{{ row.layanan || '-' }}</span>
              </td>
              <td class="td-left">{{ row.team_leader || '-' }}</td>
              <td class="td-left">
                <div class="override-chips">
                  <span v-for="t in row.targets" :key="t.code" class="override-chip">
                    {{ t.indikator }}: <strong>{{ formatNum(t.target_value) }}</strong> {{ t.satuan }}
                  </span>
                </div>
              </td>
              <td>
                <div class="row-actions" style="justify-content: flex-end;">
                  <button type="button" class="ulp-btn-sm is-primary" @click="selectUserForOverride(row.user_id)">
                    Edit
                  </button>
                  <button type="button" class="ulp-btn-sm is-danger" :disabled="savingUser" @click="deleteUserOverride(row)">
                    Reset
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- TAB 4: Edit PA per Team Leader & Layanan -->
    <div v-else class="content-card">
      <div class="ulp-card-head">
        <div>
          <h4>✏️ Edit Nilai PA per Team Leader ({{ editAgents.length }} agent)</h4>
          <p>Pilih Team Leader (dan Layanan jika lebih dari 1) untuk mengedit nilai PA periode <strong>{{ selectedPeriodLabel }}</strong>. Kolom <strong>Kehadiran</strong> dan <strong>Ketepatan</strong> otomatis dari Labul.</p>
        </div>
        <button
          v-if="editTl"
          type="button"
          class="ulp-btn-sm"
          :disabled="editLoading"
          @click="fetchTeamPaValues"
        >
          ↻ Refresh
        </button>
      </div>

      <div class="edit-pa-picker-grid">
        <div class="period-field">
          <label for="ep-tl" class="period-field-label">TEAM LEADER (TL) <span class="req-star">*</span></label>
          <select id="ep-tl" v-model="editTl" class="period-field-control">
            <option value="">-- Pilih Team Leader --</option>
            <option v-for="tl in editTeamLeaders" :key="tl.name" :value="tl.name">
              {{ tl.name }} ({{ tl.count }} agent{{ tl.layanans.length > 1 ? ` • ${tl.layanans.length} layanan` : '' }})
            </option>
          </select>
        </div>

        <div v-if="editHasMultipleLayanans" class="period-field">
          <label for="ep-layanan" class="period-field-label">PILIH LAYANAN <span class="req-star">*</span></label>
          <select id="ep-layanan" v-model="editLayanan" class="period-field-control edit-layanan-highlight">
            <option v-for="lay in editAvailableLayanans" :key="lay" :value="lay">{{ lay }}</option>
          </select>
        </div>

        <div v-else-if="editTl && editActiveLayanan" class="period-field">
          <label class="period-field-label">LAYANAN OTOMATIS</label>
          <div class="single-service-box">{{ editActiveLayanan }}</div>
        </div>
      </div>

      <div v-if="editNotice" :class="editNoticeType === 'error' ? 'error-banner' : 'success-banner'">
        {{ editNotice }}
      </div>

      <div v-if="!editTl" class="empty-box">
        Silakan pilih <strong>Team Leader</strong> terlebih dahulu untuk menampilkan tabel agent.
      </div>
      <div v-else-if="editLoading" class="empty-box">
        Memuat daftar agent dan nilai PA...
      </div>
      <div v-else-if="!editAgents.length" class="empty-box">
        Tidak ada agent terdaftar untuk Team Leader &amp; Layanan yang dipilih pada periode {{ selectedPeriodLabel }}.
      </div>
      <template v-else>
        <div class="ulp-table-scroll">
          <table class="ulp-table">
            <thead>
              <tr>
                <th>No</th>
                <th class="th-left">Nama Agent</th>
                <th>Kehadiran</th>
                <th>Ketepatan</th>
                <th v-for="ind in editIndicators" :key="ind.code">{{ ind.label }}</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="(agent, idx) in editAgents" :key="agent.user_id">
                <td>{{ idx + 1 }}</td>
                <td class="td-left edit-agent-col">
                  <strong>{{ agent.name }}</strong>
                  <div class="u-email">{{ agent.email }}</div>
                </td>
                <td>
                  <span class="labul-ro-pill">{{ agent.kehadiran_pct !== null ? `${agent.kehadiran_pct}%` : '-' }}</span>
                </td>
                <td>
                  <span class="labul-ro-pill">{{ agent.ketepatan_hadir_pct !== null ? `${agent.ketepatan_hadir_pct}%` : '-' }}</span>
                </td>
                <td v-for="ind in editIndicators" :key="ind.code">
                  <input
                    v-model="agent.drafts[ind.code]"
                    type="text"
                    inputmode="decimal"
                    class="edit-pa-input"
                    :placeholder="ind.satuan"
                  />
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <div class="svc-card-foot" style="margin-top: 12px;">
          <button
            type="button"
            class="btn-outline"
            :disabled="editSaving || editLoading"
            @click="fetchTeamPaValues"
          >
            Reset Perubahan
          </button>
          <button
            type="button"
            class="btn-primary"
            :disabled="editSaving"
            @click="saveTeamPaValues"
          >
            {{ editSaving ? 'Menyimpan...' : 'Simpan Perubahan PA' }}
          </button>
        </div>
      </template>
    </div>
  </section>
</template>

<style scoped>
.setting-pa-page {
  display: flex;
  flex-direction: column;
  gap: 18px;
  width: 100%;
  max-width: 100%;
  box-sizing: border-box;
}

.page-head-left {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.badges-row {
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

/* Labul-style Sub-tabs & Riwayat Table */
.ulp-subtab-bar {
  display: inline-flex;
  flex-wrap: wrap;
  background: #f1f5f9;
  padding: 4px;
  border-radius: 10px;
  gap: 4px;
  width: fit-content;
}

.ulp-subtab-btn {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 8px 14px;
  border-radius: 8px;
  border: none;
  background: transparent;
  color: #475569;
  font-size: 0.8rem;
  font-weight: 700;
  cursor: pointer;
}

.ulp-subtab-btn.active {
  background: #ffffff;
  color: #1d4ed8;
  box-shadow: 0 1px 3px rgba(15, 23, 42, 0.12);
}

.ulp-subtab-count {
  padding: 1px 7px;
  border-radius: 999px;
  font-size: 0.68rem;
  background: #dbeafe;
  color: #1e40af;
}

.ulp-card-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 12px;
  margin-bottom: 12px;
}

.ulp-card-head h4 {
  margin: 0;
  font-size: 0.96rem;
  font-weight: 800;
  color: #0f172a;
}

.ulp-card-head p {
  margin: 3px 0 0;
  font-size: 0.78rem;
  color: #64748b;
}

.ulp-filter-bar {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
}

.ulp-search-sm,
.ulp-input-sm {
  height: 34px;
  padding: 0 10px;
  border: 1px solid #cbd5e1;
  border-radius: 8px;
  background: #ffffff;
  color: #0f172a;
  font-size: 0.78rem;
  outline: none;
}

.ulp-search-sm { min-width: 220px; }

.ulp-search-sm:focus,
.ulp-input-sm:focus {
  border-color: #2563eb;
  box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.1);
}

.ulp-table-scroll {
  max-height: 460px;
  overflow: auto;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
  background: #ffffff;
}

.ulp-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 0.8rem;
  color: #0f172a;
}

.ulp-table th,
.ulp-table td {
  padding: 9px 11px;
  border-bottom: 1px solid #e2e8f0;
  text-align: center;
  white-space: nowrap;
}

.ulp-table thead th {
  position: sticky;
  top: 0;
  z-index: 2;
  background: #0f766e;
  color: #ffffff;
  font-weight: 800;
  font-size: 0.75rem;
}

.ulp-table th.th-left,
.ulp-table td.td-left {
  text-align: left;
  white-space: normal;
}

.ulp-table th.th-right {
  text-align: right;
}

.ulp-table tbody tr:hover {
  background: #f8fafc;
}

.ua-period-badge {
  display: inline-block;
  padding: 2px 8px;
  border-radius: 999px;
  background: #1d4ed8;
  color: #ffffff;
  font-size: 0.68rem;
  font-weight: 800;
}

.ulp-btn-sm {
  height: 32px;
  padding: 0 10px;
  border-radius: 8px;
  border: 1px solid #cbd5e1;
  background: #ffffff;
  color: #1e293b;
  font-size: 0.74rem;
  font-weight: 700;
  cursor: pointer;
  white-space: nowrap;
}

.ulp-btn-sm.is-primary {
  border-color: #bfdbfe;
  background: #eff6ff;
  color: #1d4ed8;
}

.ulp-btn-sm.is-danger {
  border-color: #fecaca;
  background: #fef2f2;
  color: #b91c1c;
}

.edit-pa-picker-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 14px;
  margin-bottom: 14px;
}

.edit-layanan-highlight {
  border-color: #3b82f6 !important;
  background: #eff6ff !important;
}

.single-service-box {
  height: 40px;
  padding: 0 12px;
  border: 1px solid #e2e8f0;
  border-radius: 9px;
  background: #f8fafc;
  color: #334155;
  font-size: 0.84rem;
  font-weight: 700;
  display: flex;
  align-items: center;
}

.edit-agent-col {
  min-width: 190px;
}

.labul-ro-pill {
  display: inline-block;
  padding: 2px 8px;
  border-radius: 999px;
  background: #f1f5f9;
  color: #475569;
  font-size: 0.72rem;
  font-weight: 700;
}

.edit-pa-input {
  width: 82px;
  height: 30px;
  padding: 0 6px;
  border: 1px solid #cbd5e1;
  border-radius: 6px;
  text-align: right;
  font-size: 0.78rem;
  font-weight: 600;
  background: #ffffff;
}

.edit-pa-input:focus {
  border-color: #2563eb;
  outline: none;
  box-shadow: 0 0 0 2px rgba(37, 99, 235, 0.14);
}

@media (max-width: 780px) {
  .edit-pa-picker-grid {
    grid-template-columns: 1fr;
  }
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

.req-star { color: #dc2626; }

.period-field-control {
  width: 100%;
  height: 40px;
  padding: 0 12px;
  border: 1px solid #cbd5e1;
  border-radius: 9px;
  background: #ffffff;
  color: #0f172a;
  font-size: 0.88rem;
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
  padding: 0 20px;
  border: none;
  border-radius: 9px;
  background: #2563eb;
  color: #ffffff;
  font-size: 0.86rem;
  font-weight: 700;
  cursor: pointer;
  white-space: nowrap;
}

.btn-search:hover:not(:disabled) { background: #1d4ed8; }

.success-banner {
  padding: 12px 14px;
  border-radius: 10px;
  background: #ecfdf5;
  border: 1px solid #a7f3d0;
  color: #065f46;
  font-size: 0.86rem;
  font-weight: 700;
}

.error-banner {
  padding: 12px 14px;
  border-radius: 10px;
  background: #fef2f2;
  border: 1px solid #fecaca;
  color: #b91c1c;
  font-size: 0.86rem;
  font-weight: 600;
}

.tabs-bar {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}

.tab-btn {
  height: 38px;
  padding: 0 16px;
  border-radius: 9px;
  border: 1px solid #cbd5e1;
  background: #ffffff;
  color: #334155;
  font-size: 0.84rem;
  font-weight: 700;
  cursor: pointer;
}

.tab-btn.is-active {
  background: #2563eb;
  border-color: #2563eb;
  color: #ffffff;
}

.services-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 16px;
}

.service-card {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-top: 4px solid #cbd5e1;
  border-radius: 14px;
  padding: 18px;
  display: flex;
  flex-direction: column;
  gap: 14px;
}

.svc-digilive { border-top-color: #0891b2; }
.svc-inbound { border-top-color: #059669; }
.svc-outbound { border-top-color: #d97706; }
.svc-back_office { border-top-color: #2563eb; }
.svc-email { border-top-color: #7c3aed; }

.svc-card-head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 10px;
}

.svc-title {
  margin: 0;
  font-size: 1rem;
  font-weight: 800;
  color: #0f172a;
}

.svc-sub {
  margin: 3px 0 0;
  font-size: 0.78rem;
  color: #64748b;
}

.svc-badge {
  padding: 3px 9px;
  border-radius: 999px;
  background: #eff6ff;
  color: #1d4ed8;
  font-size: 0.72rem;
  font-weight: 800;
  white-space: nowrap;
}

.ind-list {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.ind-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  padding: 11px 12px;
  border-radius: 10px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
}

.ind-info {
  display: flex;
  flex-direction: column;
  gap: 2px;
  flex: 1;
  min-width: 180px;
}

.ind-name {
  font-size: 0.86rem;
  font-weight: 700;
  color: #0f172a;
  display: flex;
  align-items: center;
  gap: 6px;
}

.custom-pill {
  padding: 1px 6px;
  border-radius: 999px;
  background: #fef08a;
  color: #854d0e;
  font-size: 0.65rem;
  font-weight: 800;
}

.ind-meta {
  font-size: 0.74rem;
  color: #64748b;
}

.ind-input-wrap {
  display: flex;
  align-items: center;
  border: 1px solid #cbd5e1;
  border-radius: 8px;
  background: #ffffff;
  overflow: hidden;
}

.ind-input-wrap:focus-within {
  border-color: #2563eb;
  box-shadow: 0 0 0 2px rgba(37, 99, 235, 0.14);
}

.target-input {
  width: 105px;
  height: 36px;
  padding: 0 10px;
  border: none !important;
  outline: none !important;
  font-size: 0.88rem;
  font-weight: 800;
  color: #0f172a;
  text-align: right;
  background: transparent;
}

.unit-tag {
  height: 36px;
  padding: 0 9px;
  display: inline-flex;
  align-items: center;
  background: #f1f5f9;
  border-left: 1px solid #e2e8f0;
  font-size: 0.72rem;
  font-weight: 700;
  color: #475569;
  white-space: nowrap;
}

.svc-card-foot {
  margin-top: auto;
  display: flex;
  justify-content: flex-end;
  gap: 8px;
}

.btn-primary,
.btn-outline {
  height: 36px;
  padding: 0 15px;
  border-radius: 8px;
  font-size: 0.82rem;
  font-weight: 700;
  cursor: pointer;
}

.btn-primary {
  border: none;
  background: #2563eb;
  color: #ffffff;
}

.btn-primary:hover:not(:disabled) { background: #1d4ed8; }
.btn-primary:disabled { opacity: 0.6; cursor: not-allowed; }

.btn-outline {
  border: 1px solid #cbd5e1;
  background: #ffffff;
  color: #334155;
}

.btn-outline:hover:not(:disabled) { background: #f1f5f9; }

.user-tab-wrap {
  display: flex;
  flex-direction: column;
  gap: 16px;
}

.content-card {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 14px;
  padding: 18px;
  display: flex;
  flex-direction: column;
  gap: 14px;
}

.card-title {
  margin: 0;
  font-size: 1.02rem;
  font-weight: 800;
  color: #0f172a;
}

.card-sub {
  margin: 2px 0 0;
  font-size: 0.82rem;
  color: #64748b;
}

.user-picker-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 12px;
}

.selected-user-panel {
  border: 1px solid #bfdbfe;
  background: #f8fbff;
  border-radius: 12px;
  padding: 14px;
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.sel-user-head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.sel-user-meta {
  display: block;
  font-size: 0.78rem;
  color: #64748b;
  margin-top: 2px;
}

.empty-box {
  padding: 28px 16px;
  text-align: center;
  border: 1px dashed #cbd5e1;
  border-radius: 10px;
  background: #f8fafc;
  color: #64748b;
  font-size: 0.85rem;
}

.table-wrap { width: 100%; overflow-x: auto; }

.override-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 0.83rem;
}

.override-table th {
  text-align: left;
  padding: 10px 12px;
  background: #f8fafc;
  border-bottom: 1px solid #e2e8f0;
  font-size: 0.72rem;
  font-weight: 800;
  text-transform: uppercase;
  color: #475569;
}

.override-table td {
  padding: 10px 12px;
  border-bottom: 1px solid #f1f5f9;
  color: #1e293b;
  vertical-align: middle;
}

.override-table .center { text-align: center; white-space: nowrap; }
.u-email { font-size: 0.74rem; color: #64748b; }

.override-chips {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}

.override-chip {
  padding: 3px 8px;
  border-radius: 6px;
  background: #eff6ff;
  border: 1px solid #bfdbfe;
  font-size: 0.75rem;
  color: #1e3a8a;
}

.row-actions {
  display: inline-flex;
  gap: 6px;
}

.btn-sm {
  height: 30px;
  padding: 0 11px;
  border-radius: 7px;
  font-size: 0.76rem;
  font-weight: 700;
  cursor: pointer;
}

.btn-edit {
  border: 1px solid #bfdbfe;
  background: #eff6ff;
  color: #1d4ed8;
}

.btn-del {
  border: 1px solid #fecaca;
  background: #fef2f2;
  color: #b91c1c;
}

@media (max-width: 1024px) {
  .services-grid { grid-template-columns: 1fr; }
}

@media (max-width: 768px) {
  .period-card-grid,
  .user-picker-grid { grid-template-columns: 1fr; }
}
</style>
