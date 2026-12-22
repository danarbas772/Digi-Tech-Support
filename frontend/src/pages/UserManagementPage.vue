<script setup>
import { ref, onMounted, computed } from 'vue';
import api from '../services/api';
import { useAuthStore } from '../stores/auth';
import NakerHistoryTimeline from '../components/NakerHistoryTimeline.vue';
import { formatGenderShort } from '../utils/genderHelper';

const auth       = useAuthStore();
const fileInput  = ref(null);
const uploading  = ref(false);
const previewing = ref(false);
const progress   = ref(0);
const toast      = ref(null);
const users      = ref([]);
const loadingUsers = ref(false);
let toastTimer   = null;

const MONTH_OPTIONS = [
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
const nowDate = new Date();
const YEAR_OPTIONS = Array.from({ length: 5 }, (_, i) => nowDate.getFullYear() - 1 + i);

// View Switch: 'users' (Daftar User) vs 'history' (Riwayat Upload & Tarik Data Plotingan)
const activeView = ref('users');

// ─── Preview Modal State ───────────────────────────────
const showPreviewModal           = ref(false);
const previewData                = ref([]);   // parsed rows from backend
const previewTotal               = ref(0);
const previewExisting            = ref(0);
const previewNewCount            = ref(0);
const previewLayananChangedCount = ref(0);
const previewRoleChangedCount    = ref(0);
const previewResignCount         = ref(0);
const previewTsCount             = ref(0);
const previewTahun               = ref(nowDate.getFullYear());
const previewBulan               = ref(nowDate.getMonth() + 1);
const previewNotes               = ref('');
const pendingImportFile          = ref(null);

// ─── Riwayat Upload Plotingan & Tarik Data (Rollback) State ──────────────────
const importBatches         = ref([]);
const availableImportPeriods = ref([]);
const loadingBatches        = ref(false);
const historyFilterPeriod   = ref(''); // '' or 'YYYY-M'
const historyFilterStatus   = ref(''); // '' | 'active' | 'rolled_back'
const historySearch         = ref('');
const downloadingBatchId    = ref(null);

// Modal Detail Perubahan per Upload Batch
const showBatchDetailModal  = ref(false);
const batchDetailLoading    = ref(false);
const selectedBatchDetail   = ref(null);
const selectedBatchItems    = ref([]);
const batchDetailFilter     = ref('');
const batchDetailSearch     = ref('');

// Modal Simulasi & Eksekusi Tarik Data (Rollback)
const showRollbackModal     = ref(false);
const rollbackPreviewLoading = ref(false);
const rollbackExecuting     = ref(false);
const rollbackMode          = ref('single_batch'); // 'single_batch' | 'period'
const rollbackTargetBatch   = ref(null);
const rollbackTargetPeriod  = ref(null); // { tahun, bulan, period_label }
const rollbackPreviewData   = ref(null);
const rollbackReason        = ref('');

// Modal History Layanan & Jadwal per User
const showHistoryModal    = ref(false);
const historyLoading      = ref(false);
const historyTargetUser   = ref(null);
const historyLayananList  = ref([]);
const historyScheduleList = ref([]);

async function openUserHistoryModal(user) {
  historyTargetUser.value = user;
  historyLayananList.value = Array.isArray(user?.ploting_history) ? [...user.ploting_history].reverse() : [];
  historyScheduleList.value = [];
  showHistoryModal.value = true;
  historyLoading.value = true;
  try {
    const { data } = await api.get('/cuti/naker-history', {
      params: { user_id: user.id, nama: user.name },
    });
    if (Array.isArray(data?.layanan_history)) {
      historyLayananList.value = data.layanan_history;
    }
    if (Array.isArray(data?.schedule_history)) {
      historyScheduleList.value = data.schedule_history;
    }
  } catch (err) {
    console.error('Gagal memuat history naker:', err);
  } finally {
    historyLoading.value = false;
  }
}
const previewDcCount             = ref(0);
const previewAgentCount          = ref(0);
const previewSpvCount            = ref(0);
const previewManagementCount     = ref(0);
const previewNonCsoCount         = ref(0);
const previewSearch              = ref('');
const previewFilterLayanan       = ref('');
const previewFilterRole          = ref('');
const previewPage                = ref(1);
const PREVIEW_PER_PAGE           = 10;

const previewAvailableLayanan = computed(() => {
  const map = {};
  for (const r of previewData.value) {
    if (previewFilterRole.value && (r.role || 'Agent').trim().toLowerCase() !== previewFilterRole.value.toLowerCase()) {
      continue;
    }
    const j = (r.jabatan || '').trim();
    if (j) {
      map[j] = (map[j] || 0) + 1;
    }
  }
  const selected = previewFilterLayanan.value;
  if (selected && !Object.prototype.hasOwnProperty.call(map, selected)) {
    map[selected] = 0;
  }
  return Object.keys(map).sort().map(name => ({
    name,
    count: map[name]
  }));
});

const previewAvailableRoles = computed(() => {
  const map = {};
  for (const r of previewData.value) {
    const role = (r.role || 'Agent').trim();
    map[role] = (map[role] || 0) + 1;
  }
  const order = ['Admin', 'SPV', 'DC', 'Management', 'TS', 'Agent', 'Non-CSO'];
  const keys = [...order.filter(k => map[k]), ...Object.keys(map).filter(k => !order.includes(k)).sort()];
  return keys.map(name => ({
    name,
    count: map[name] || 0,
  }));
});

const filteredPreview = computed(() => {
  const q   = previewSearch.value.toLowerCase().trim();
  const lay = previewFilterLayanan.value;
  const rol = previewFilterRole.value;

  return previewData.value.filter(r => {
    if (q) {
      const match =
        r.name?.toLowerCase().includes(q) ||
        r.email?.toLowerCase().includes(q) ||
        r.account?.toLowerCase().includes(q) ||
        r.jabatan?.toLowerCase().includes(q) ||
        r.role?.toLowerCase().includes(q) ||
        r.status_label?.toLowerCase().includes(q);
      if (!match) return false;
    }

    if (lay) {
      if ((r.jabatan || '').trim() !== lay) return false;
    }

    if (rol) {
      if ((r.role || 'Agent').trim().toLowerCase() !== rol.toLowerCase()) return false;
    }

    return true;
  });
});
const previewLastPage = computed(() => Math.ceil(filteredPreview.value.length / PREVIEW_PER_PAGE) || 1);
const pagedPreview    = computed(() => {
  const start = (previewPage.value - 1) * PREVIEW_PER_PAGE;
  return filteredPreview.value.slice(start, start + PREVIEW_PER_PAGE);
});

function resetPreviewFilters() {
  previewSearch.value        = '';
  previewFilterLayanan.value = '';
  previewFilterRole.value    = '';
  previewPage.value          = 1;
}
// ──────────────────────────────────────────────────────

function showToast(type, text) {
  if (toastTimer) clearTimeout(toastTimer);
  toast.value = { type, text };
  toastTimer = setTimeout(() => { toast.value = null; }, 4000);
}

const userSearch    = ref('');
const accountScope  = ref('naker'); // 'naker' | 'support' | 'all'
const filterLayanan = ref('');
const filterRole    = ref('');
const userPage      = ref(1);
const userPerPage   = ref(10);
const sortField     = ref('name');
const sortDir       = ref('asc');

// Add / Edit User Modal State
const showUserModal  = ref(false);
const savingUser     = ref(false);
const editingUserId  = ref(null);
const userForm = ref({
  is_support: false,
  name: '',
  email: '',
  password: '',
  role: 'Agent',
  jabatan: '',
  gender: '',
  join_date: '',
  team_leader: '',
});

function hasUserLayanan(u) {
  const j = (u?.jabatan || '').trim();
  if (!j || j === '-' || j.startsWith('=')) return false;
  if (j.toLowerCase() === 'tanpa layanan') return false;
  return true;
}

const operationalNakers = computed(() => users.value.filter(u => hasUserLayanan(u)));
const supportAccounts = computed(() => users.value.filter(u => !hasUserLayanan(u)));

const scopedUsers = computed(() => {
  if (accountScope.value === 'naker') return operationalNakers.value;
  if (accountScope.value === 'support') return supportAccounts.value;
  return users.value;
});

function setAccountScope(scope) {
  accountScope.value = scope;
  if (scope === 'support' || (scope === 'naker' && filterLayanan.value === '__EMPTY__')) {
    filterLayanan.value = '';
  }
  userPage.value = 1;
}

const allKnownLayanans = computed(() => {
  const set = new Set();
  for (const u of operationalNakers.value) {
    const j = (u.jabatan || '').trim();
    if (j) set.add(j);
  }
  return Array.from(set).sort((a, b) => a.localeCompare(b));
});

function openCreateUserModal() {
  editingUserId.value = null;
  const defaultSupport = accountScope.value === 'support';
  userForm.value = {
    is_support: defaultSupport,
    name: '',
    email: '',
    password: '',
    role: defaultSupport ? 'TS' : 'Agent',
    jabatan: '',
    gender: '',
    join_date: '',
    team_leader: '',
  };
  showUserModal.value = true;
}

function inferRoleFromLayanan(jabatan) {
  const upper = String(jabatan || '').trim().toUpperCase();
  if (!upper) return 'Agent';
  if (upper.includes('DESK CONTROL')) return 'DC';
  if (upper.includes('TECHNICAL SUPPORT')) return 'TS';
  if (
    upper.includes('HEAD OF SITE') ||
    upper.includes('KOORDINATOR OPERASIONAL') ||
    upper.includes('KOORDINATOR QUALITY ASSURANCE')
  ) {
    return 'SPV';
  }
  if (upper.startsWith('NON CSO')) return 'Management';
  if (upper.includes('PRAMULAYAN') || upper.includes('SECURITY')) return 'Non-CSO';
  return 'Agent';
}

function onUserFormLayananInput() {
  if (userForm.value.is_support) return;
  if (userForm.value.role === 'Admin') return;
  userForm.value.role = inferRoleFromLayanan(userForm.value.jabatan);
}

function openEditUserModal(user) {
  editingUserId.value = user.id;
  const isSupport = !hasUserLayanan(user);
  userForm.value = {
    is_support: isSupport,
    name: user.name || '',
    email: displayAccount(user.email) || '',
    password: '',
    role: getPrimaryRole(user) || 'Agent',
    jabatan: isSupport ? '' : (user.jabatan || ''),
    gender: user.gender || '',
    join_date: user.join_date ? String(user.join_date).slice(0, 10) : '',
    team_leader: user.team_leader || '',
  };
  showUserModal.value = true;
}

function normalizeEmailPayload(rawInput) {
  const clean = (rawInput || '').trim().toLowerCase();
  if (!clean) return '';
  return clean.includes('@') ? clean : `${clean.replace(/\s+/g, '.')}@ts.internal`;
}

async function saveUserModal() {
  const f = userForm.value;
  if (!f.name.trim()) {
    showToast('error', 'Nama wajib diisi.');
    return;
  }
  const normalizedEmail = normalizeEmailPayload(f.email);
  if (!normalizedEmail) {
    showToast('error', 'Account / Email wajib diisi.');
    return;
  }
  if (!editingUserId.value && (!f.password || f.password.length < 5)) {
    showToast('error', 'Password minimal 5 karakter untuk user baru.');
    return;
  }
  if (!f.is_support && !f.jabatan.trim()) {
    showToast('error', 'Pilih atau isi Layanan untuk Naker site, atau aktifkan mode Akun Support / Dummy.');
    return;
  }

  savingUser.value = true;
  try {
    const payload = {
      name: f.name.trim(),
      email: normalizedEmail,
      role: f.role,
      jabatan: f.is_support ? '' : f.jabatan.trim(),
      gender: f.is_support ? '' : (f.gender || ''),
      join_date: f.is_support ? null : (f.join_date || null),
      team_leader: f.is_support ? '' : (f.team_leader || '').trim(),
    };
    if (f.password && f.password.trim() !== '') {
      payload.password = f.password;
    }

    if (editingUserId.value) {
      const { data } = await api.put(`/users/${editingUserId.value}`, payload);
      showToast('success', data.message || 'Akun berhasil diperbarui.');
    } else {
      const { data } = await api.post('/users', payload);
      showToast('success', data.message || 'Akun baru berhasil ditambahkan.');
    }
    showUserModal.value = false;
    await fetchUsers();
  } catch (err) {
    const firstErr = err.response?.data?.errors
      ? Object.values(err.response.data.errors).flat()[0]
      : null;
    showToast('error', firstErr || err.response?.data?.message || 'Gagal menyimpan data user.');
  } finally {
    savingUser.value = false;
  }
}

function getUserRoleNames(user) {
  return (user?.roles || [])
    .map(r => (typeof r === 'string' ? r : r?.name || '').trim())
    .filter(Boolean);
}

function getPrimaryRole(user) {
  return getUserRoleNames(user)[0] || '';
}

function matchesSearch(u, q) {
  if (!q) return true;
  const nameMatch  = u.name?.toLowerCase().includes(q);
  const emailMatch = u.email?.toLowerCase().includes(q);
  const jabMatch   = u.jabatan?.toLowerCase().includes(q);
  const roleMatch  = getUserRoleNames(u).some(name => name.toLowerCase().includes(q));
  return Boolean(nameMatch || emailMatch || jabMatch || roleMatch);
}

function matchesLayanan(u, lay) {
  if (!lay) return true;
  if (lay === '__EMPTY__') return !hasUserLayanan(u);
  if (!hasUserLayanan(u)) return false;
  const uJab = (u.jabatan || '').trim();
  if (lay === '__GROUP_CSO__') return uJab.toUpperCase().startsWith('CSO');
  if (lay === '__GROUP_NON_CSO__') return uJab.toUpperCase().startsWith('NON CSO');
  return uJab.toLowerCase() === lay.toLowerCase();
}

function matchesRole(u, rol) {
  if (!rol) return true;
  const roleNames = getUserRoleNames(u);
  if (rol === '__NONE__') return roleNames.length === 0;
  return roleNames.some(name => name.toLowerCase() === rol.toLowerCase());
}

const usersMatchingSearchAndRole = computed(() => {
  const q   = userSearch.value.toLowerCase().trim();
  const rol = filterRole.value;
  return scopedUsers.value.filter(u => matchesSearch(u, q) && matchesRole(u, rol));
});

const usersMatchingSearchAndLayanan = computed(() => {
  const q   = userSearch.value.toLowerCase().trim();
  const lay = filterLayanan.value;
  return scopedUsers.value.filter(u => matchesSearch(u, q) && matchesLayanan(u, lay));
});

const availableLayanan = computed(() => {
  const map = {};
  for (const u of usersMatchingSearchAndRole.value) {
    if (!hasUserLayanan(u)) continue;
    const j = (u.jabatan || '').trim();
    map[j] = (map[j] || 0) + 1;
  }
  const selected = filterLayanan.value;
  if (
    selected &&
    !['__EMPTY__', '__GROUP_CSO__', '__GROUP_NON_CSO__'].includes(selected) &&
    !Object.keys(map).some(k => k.toLowerCase() === selected.toLowerCase())
  ) {
    map[selected] = 0;
  }
  return Object.keys(map).sort().map(name => ({
    name,
    count: map[name]
  }));
});

const csoLayananList = computed(() => {
  return availableLayanan.value.filter(l => l.name.toUpperCase().startsWith('CSO'));
});

const nonCsoLayananList = computed(() => {
  return availableLayanan.value.filter(l => l.name.toUpperCase().startsWith('NON CSO'));
});

const otherLayananList = computed(() => {
  return availableLayanan.value.filter(l => !l.name.toUpperCase().startsWith('CSO') && !l.name.toUpperCase().startsWith('NON CSO'));
});

const countAllCso = computed(() => {
  return csoLayananList.value.reduce((acc, curr) => acc + curr.count, 0);
});

const countAllNonCso = computed(() => {
  return nonCsoLayananList.value.reduce((acc, curr) => acc + curr.count, 0);
});

function getLayananBadgeClass(jabatan) {
  if (!jabatan) return '';
  const j = jabatan.toUpperCase();
  if (j.includes('TECHNICAL SUPPORT')) return 'badge-ts';
  if (j.startsWith('CSO')) return 'badge-cso';
  if (j.startsWith('NON CSO')) return 'badge-non-cso';
  return 'badge-other';
}

const countTanpaLayanan = computed(() => {
  return usersMatchingSearchAndRole.value.filter(u => !hasUserLayanan(u)).length;
});

const availableRoles = computed(() => {
  const map = {};
  let noRoleCount = 0;
  for (const u of usersMatchingSearchAndLayanan.value) {
    const names = getUserRoleNames(u);
    if (!names.length) {
      noRoleCount++;
    } else {
      for (const name of names) {
        map[name] = (map[name] || 0) + 1;
      }
    }
  }
  const baseRoles = ['Admin', 'SPV', 'DC', 'Management', 'TS', 'Agent', 'Non-CSO'];
  const extraRoles = Object.keys(map)
    .filter(name => !baseRoles.some(b => b.toLowerCase() === name.toLowerCase()))
    .sort();

  const items = [...baseRoles, ...extraRoles].map(r => {
    const matchedKey = Object.keys(map).find(k => k.toLowerCase() === r.toLowerCase());
    return {
      value: r,
      name: r,
      count: matchedKey ? map[matchedKey] : 0,
    };
  });

  if (noRoleCount > 0 || filterRole.value === '__NONE__') {
    items.push({
      value: '__NONE__',
      name: 'Tanpa Role',
      count: noRoleCount,
    });
  }

  return items;
});

function setRoleFilter(roleValue) {
  filterRole.value = filterRole.value === roleValue ? '' : roleValue;
  userPage.value = 1;
}

const hasActiveFilters = computed(() => Boolean(userSearch.value.trim() || filterLayanan.value || filterRole.value));

function resetFilters() {
  userSearch.value = '';
  filterLayanan.value = '';
  filterRole.value = '';
  userPage.value = 1;
}

function sortUsers(field) {
  if (sortField.value === field) sortDir.value = sortDir.value === 'asc' ? 'desc' : 'asc';
  else { sortField.value = field; sortDir.value = 'asc'; }
  userPage.value = 1;
}
function sortIcon(field) {
  if (sortField.value !== field) return '↕';
  return sortDir.value === 'asc' ? '↑' : '↓';
}

const filteredUsers = computed(() => {
  const q   = userSearch.value.toLowerCase().trim();
  const lay = filterLayanan.value;
  const rol = filterRole.value;

  let list = scopedUsers.value.filter(u =>
    matchesSearch(u, q) && matchesLayanan(u, lay) && matchesRole(u, rol)
  );

  list = [...list].sort((a, b) => {
    let va = '';
    let vb = '';
    if (sortField.value === 'role') {
      va = getUserRoleNames(a).join(',').toLowerCase();
      vb = getUserRoleNames(b).join(',').toLowerCase();
    } else if (sortField.value === 'email') {
      va = displayAccount(a.email).toLowerCase();
      vb = displayAccount(b.email).toLowerCase();
    } else {
      va = String(a[sortField.value] || '').toLowerCase();
      vb = String(b[sortField.value] || '').toLowerCase();
    }
    return sortDir.value === 'asc' ? va.localeCompare(vb) : vb.localeCompare(va);
  });
  return list;
});
const userLastPage = computed(() => Math.ceil(filteredUsers.value.length / userPerPage.value) || 1);
const pagedUsers   = computed(() => {
  const start = (userPage.value - 1) * userPerPage.value;
  return filteredUsers.value.slice(start, start + userPerPage.value);
});
function userPageNumbers() {
  const range = [], delta = 2;
  for (let i = Math.max(1, userPage.value - delta); i <= Math.min(userLastPage.value, userPage.value + delta); i++) range.push(i);
  return range;
}

async function fetchUsers() {
  loadingUsers.value = true;
  try {
    const { data } = await api.get('/users');
    users.value = Array.isArray(data) ? data : (data.data || []);
  } catch (error) {
    console.error('Failed to load users:', error);
    showToast('error', 'Gagal memuat data user.');
  } finally {
    loadingUsers.value = false;
  }
}

const activeImportBatchesCount = computed(() => importBatches.value.filter(b => b.status === 'active').length);

const filteredImportBatches = computed(() => {
  const q = historySearch.value.toLowerCase().trim();
  return importBatches.value.filter((b) => {
    if (historyFilterPeriod.value) {
      const [y, m] = historyFilterPeriod.value.split('-').map(Number);
      if (Number(b.tahun) !== y || Number(b.bulan) !== m) return false;
    }
    if (historyFilterStatus.value && b.status !== historyFilterStatus.value) return false;
    if (q) {
      const hay = `${b.period_label || ''} ${b.title || ''} ${b.original_filename || ''} ${b.uploader_name || ''} ${b.notes || ''} ${b.rollback_reason || ''}`.toLowerCase();
      if (!hay.includes(q)) return false;
    }
    return true;
  });
});

const selectedPeriodInfo = computed(() => {
  if (!historyFilterPeriod.value) return null;
  const [y, m] = historyFilterPeriod.value.split('-').map(Number);
  const found = availableImportPeriods.value.find(p => Number(p.tahun) === y && Number(p.bulan) === m);
  if (found) return found;
  const mLabel = MONTH_OPTIONS.find(opt => opt.value === m)?.label || m;
  return { tahun: y, bulan: m, period_label: `${mLabel} ${y}`, active_batches: 0, total_batches: 0 };
});

const filteredBatchDetailItems = computed(() => {
  const q = batchDetailSearch.value.toLowerCase().trim();
  const act = batchDetailFilter.value;
  return selectedBatchItems.value.filter((it) => {
    if (act && it.action_type !== act) return false;
    if (q) {
      const hay = `${it.user_name || ''} ${it.user_email || ''} ${it.rollback_note || ''}`.toLowerCase();
      if (!hay.includes(q)) return false;
    }
    return true;
  });
});

async function fetchImportBatches() {
  loadingBatches.value = true;
  try {
    const { data } = await api.get('/users/import/batches');
    importBatches.value = Array.isArray(data?.data) ? data.data : [];
    availableImportPeriods.value = Array.isArray(data?.available_periods) ? data.available_periods : [];
  } catch (err) {
    console.error('Failed to load import batches:', err);
  } finally {
    loadingBatches.value = false;
  }
}

async function openBatchDetailModal(batch) {
  selectedBatchDetail.value = batch;
  selectedBatchItems.value = [];
  batchDetailFilter.value = '';
  batchDetailSearch.value = '';
  showBatchDetailModal.value = true;
  batchDetailLoading.value = true;
  try {
    const { data } = await api.get(`/users/import/batches/${batch.id}`);
    selectedBatchDetail.value = data.batch || batch;
    selectedBatchItems.value = Array.isArray(data.items) ? data.items : [];
  } catch (err) {
    showToast('error', err.response?.data?.message || 'Gagal memuat detail perubahan upload.');
  } finally {
    batchDetailLoading.value = false;
  }
}

async function downloadBatchFile(batch) {
  if (!batch?.has_file) return;
  downloadingBatchId.value = batch.id;
  try {
    const response = await api.get(`/users/import/batches/${batch.id}/file`, {
      responseType: 'blob',
    });
    const url = window.URL.createObjectURL(new Blob([response.data]));
    const link = document.createElement('a');
    link.href = url;
    link.setAttribute('download', batch.original_filename || `plotingan-${batch.tahun}-${batch.bulan}.xlsx`);
    document.body.appendChild(link);
    link.click();
    link.remove();
    setTimeout(() => window.URL.revokeObjectURL(url), 10000);
  } catch (err) {
    showToast('error', err.response?.data?.message || 'Gagal mengunduh file arsip upload.');
  } finally {
    downloadingBatchId.value = null;
  }
}

async function openRollbackBatchModal(batch) {
  rollbackMode.value = 'single_batch';
  rollbackTargetBatch.value = batch;
  rollbackTargetPeriod.value = null;
  rollbackPreviewData.value = null;
  rollbackReason.value = '';
  showRollbackModal.value = true;
  rollbackPreviewLoading.value = true;
  try {
    const { data } = await api.get(`/users/import/batches/${batch.id}/rollback-preview`);
    rollbackPreviewData.value = data;
  } catch (err) {
    showRollbackModal.value = false;
    showToast('error', err.response?.data?.message || 'Gagal memuat simulasi penarikan data.');
  } finally {
    rollbackPreviewLoading.value = false;
  }
}

async function openRollbackPeriodModal(tahun, bulan, periodLabel) {
  rollbackMode.value = 'period';
  rollbackTargetBatch.value = null;
  rollbackTargetPeriod.value = { tahun, bulan, period_label: periodLabel };
  rollbackPreviewData.value = null;
  rollbackReason.value = '';
  showRollbackModal.value = true;
  rollbackPreviewLoading.value = true;
  try {
    const { data } = await api.post('/users/import/batches/rollback-period-preview', { tahun, bulan });
    rollbackPreviewData.value = data;
  } catch (err) {
    showRollbackModal.value = false;
    showToast('error', err.response?.data?.message || 'Gagal memuat simulasi penarikan periode.');
  } finally {
    rollbackPreviewLoading.value = false;
  }
}

async function executeRollback() {
  rollbackExecuting.value = true;
  try {
    let data;
    if (rollbackMode.value === 'period' && rollbackTargetPeriod.value) {
      const res = await api.post('/users/import/batches/rollback-period', {
        tahun: rollbackTargetPeriod.value.tahun,
        bulan: rollbackTargetPeriod.value.bulan,
        reason: rollbackReason.value.trim() || null,
      });
      data = res.data;
    } else if (rollbackTargetBatch.value) {
      const res = await api.post(`/users/import/batches/${rollbackTargetBatch.value.id}/rollback`, {
        reason: rollbackReason.value.trim() || null,
      });
      data = res.data;
    }
    showRollbackModal.value = false;
    showToast('success', data?.message || 'Penarikan data & mitigasi rollback berhasil dijalankan.');
    await Promise.all([fetchUsers(), fetchImportBatches()]);
  } catch (err) {
    showToast('error', err.response?.data?.message || 'Gagal mengeksekusi penarikan data.');
  } finally {
    rollbackExecuting.value = false;
  }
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

function getBatchActionLabel(act) {
  switch (act) {
    case 'inserted': return 'Baru';
    case 'mutated': return 'Mutasi Layanan/Role';
    case 'updated': return 'Diperbarui';
    case 'resigned': return 'Resign';
    default: return 'Tetap';
  }
}

function getRollbackOutcomeLabel(status) {
  switch (status) {
    case 'restored': return 'Dipulihkan ke Sebelumnya';
    case 'deleted_safe': return 'User Baru Dihapus Bersih';
    case 'deactivated_preserve_relations': return 'Dinonaktifkan (Relasi Aman)';
    case 'skip_superseded': return 'Dilewati (Ada Upload Baru)';
    case 'skipped_superseded': return 'Dilewati (Ada Upload Baru)';
    default: return status || '-';
  }
}

onMounted(() => {
  fetchUsers();
  fetchImportBatches();
});

function triggerFileInput() {
  fileInput.value.click();
}

function applyPreviewResponse(data, originalFile = null) {
  previewData.value                = data.data;
  previewTotal.value               = data.total;
  previewExisting.value            = data.existing_count;
  previewNewCount.value            = data.new_count || 0;
  previewLayananChangedCount.value = data.layanan_changed_count || 0;
  previewRoleChangedCount.value    = data.role_changed_count || 0;
  previewResignCount.value         = data.resign_count || 0;
  previewTsCount.value             = data.ts_count || 0;
  previewDcCount.value             = data.dc_count || 0;
  previewAgentCount.value          = data.agent_count || 0;
  previewSpvCount.value            = data.spv_count || 0;
  previewManagementCount.value     = data.management_count || 0;
  previewNonCsoCount.value         = data.non_cso_count || 0;
  if (data.detected_tahun) previewTahun.value = Number(data.detected_tahun);
  if (data.detected_bulan) previewBulan.value = Number(data.detected_bulan);
  previewNotes.value         = '';
  pendingImportFile.value    = originalFile;
  previewPage.value          = 1;
  previewSearch.value        = '';
  previewFilterLayanan.value = '';
  previewFilterRole.value    = '';
  showPreviewModal.value     = true;
}

function shouldFallbackToClientExcelParser(file, err) {
  const ext = (file?.name || '').split('.').pop()?.toLowerCase() || '';
  if (ext !== 'xlsx' && ext !== 'xls') return false;
  const serverMsg = String(err?.response?.data?.message || err?.message || '').toLowerCase();
  return (
    serverMsg.includes('phpspreadsheet') ||
    serverMsg.includes('iofactory') ||
    serverMsg.includes('ziparchive') ||
    serverMsg.includes('composer install') ||
    serverMsg.includes('format .xls')
  );
}

function escapeCsvCell(val) {
  const str = val === null || val === undefined ? '' : String(val);
  if (/[",\r\n]/.test(str)) {
    return `"${str.replace(/"/g, '""')}"`;
  }
  return str;
}

async function convertExcelFileToCsvFile(file) {
  const XLSX = await import('xlsx');
  const buf = await file.arrayBuffer();
  const wb = XLSX.read(buf, { type: 'array' });

  const sheetMatrices = wb.SheetNames.map((name) =>
    XLSX.utils.sheet_to_json(wb.Sheets[name], { header: 1, raw: true, defval: '' })
  );
  if (!sheetMatrices.length) {
    throw new Error('File Excel kosong.');
  }

  // 1. Peta SIP dari sheet DATA CA atau sheet manapun yang punya kolom NAMA + SIP/ACCOUNT
  const sipMap = {};
  for (const rows of sheetMatrices) {
    let namaCol = -1;
    let sipCol = -1;
    for (let r = 0; r < Math.min(3, rows.length); r++) {
      rows[r].forEach((cell, idx) => {
        const up = String(cell ?? '').trim().toUpperCase();
        if (up === 'NAMA' || up === 'NAME') namaCol = idx;
        if (['SIP', 'ACCOUNT', 'AKUN', 'USERNAME', 'USERNAME SIP'].includes(up)) sipCol = idx;
      });
      if (namaCol !== -1 && sipCol !== -1) break;
    }
    if (namaCol !== -1 && sipCol !== -1) {
      for (let r = 1; r < rows.length; r++) {
        const n = String(rows[r][namaCol] ?? '').trim();
        const s = String(rows[r][sipCol] ?? '').trim();
        if (n && s) sipMap[n.toUpperCase()] = s;
      }
    }
  }

  // 2. Temukan sheet utama berisi NAMA + LAYANAN/JABATAN
  let targetRows = null;
  for (const rows of sheetMatrices) {
    for (let r = 0; r < Math.min(3, rows.length); r++) {
      const headers = rows[r].map((c) => String(c ?? '').trim().toUpperCase()).filter(Boolean);
      if (headers.includes('NAMA') && (headers.includes('LAYANAN') || headers.includes('JABATAN') || headers.includes('KANAL'))) {
        targetRows = rows;
        break;
      }
    }
    if (targetRows) break;
  }
  if (!targetRows) targetRows = sheetMatrices[0];

  // 3. Temukan baris header utama agar baris judul di atas tidak ikut & normalisasi TMT/SIP
  let headerIdx = 0;
  let namaCol = -1;
  let sipCol = -1;
  let joinCol = -1;
  for (let r = 0; r < Math.min(5, targetRows.length); r++) {
    targetRows[r].forEach((cell, idx) => {
      const up = String(cell ?? '').trim().toUpperCase();
      if (up === 'NAMA' || up === 'NAME') {
        namaCol = idx;
        headerIdx = r;
      }
      if (['SIP', 'ACCOUNT', 'AKUN', 'EMAIL', 'USERNAME', 'USERNAME SIP'].includes(up)) sipCol = idx;
      if (['TMT', 'TANGGAL MASUK', 'TGL MASUK', 'JOIN DATE', 'JOIN_DATE', 'MULAI KERJA', 'TANGGAL BERGABUNG'].includes(up)) joinCol = idx;
    });
    if (namaCol !== -1) break;
  }

  const sliced = targetRows.slice(headerIdx).map((row) => [...row]);
  if (sliced.length && namaCol !== -1 && sipCol === -1 && Object.keys(sipMap).length > 0) {
    sliced[0].push('SIP');
    for (let r = 1; r < sliced.length; r++) {
      const nama = String(sliced[r][namaCol] ?? '').trim().toUpperCase();
      sliced[r].push(sipMap[nama] || '');
    }
  }

  if (joinCol !== -1) {
    for (let r = 1; r < sliced.length; r++) {
      const rawVal = sliced[r][joinCol];
      if (typeof rawVal === 'number' && rawVal > 20000 && rawVal < 90000) {
        const dt = XLSX.SSF.parse_date_code(rawVal);
        if (dt && dt.y && dt.m && dt.d) {
          sliced[r][joinCol] = `${dt.y}-${String(dt.m).padStart(2, '0')}-${String(dt.d).padStart(2, '0')}`;
        }
      }
    }
  }

  const csvLines = sliced
    .filter((row) => row.some((c) => String(c ?? '').trim() !== ''))
    .map((row) => row.map(escapeCsvCell).join(','));

  const csvName = (file.name || 'import.xlsx').replace(/\.(xlsx|xls)$/i, '.csv');
  return new File(['\uFEFF' + csvLines.join('\r\n')], csvName, { type: 'text/csv;charset=utf-8' });
}

// Step 1: user picks a file → call /preview endpoint (with SheetJS fallback if server lacks PhpSpreadsheet)
async function onFileChange(event) {
  const file = event.target.files[0];
  if (!file) return;
  event.target.value = null; // reset so same file can be picked again

  previewing.value = true;
  try {
    const fd = new FormData();
    fd.append('file', file);
    const { data } = await api.post('/users/import/preview', fd);
    applyPreviewResponse(data, file);
  } catch (err) {
    if (shouldFallbackToClientExcelParser(file, err)) {
      try {
        const csvFile = await convertExcelFileToCsvFile(file);
        const fallbackFd = new FormData();
        fallbackFd.append('file', csvFile);
        const { data } = await api.post('/users/import/preview', fallbackFd);
        applyPreviewResponse(data, file);
        return;
      } catch (fallbackErr) {
        const fbMsg = fallbackErr.response?.data?.message || fallbackErr.message || 'Gagal membaca file Excel/CSV.';
        showToast('error', fbMsg);
        return;
      }
    }
    const msg = err.response?.data?.message || 'Gagal membaca file Excel/CSV.';
    showToast('error', msg);
  } finally {
    previewing.value = false;
  }
}

// Step 2: user confirms in modal → buat batch upload (arsip file & periode plotingan), lalu kirim JSON per 15 user
const BATCH_SIZE = 15;  // kirim 15 user per request agar tidak timeout
const importStatus = ref(null); // { done, total, failed }

async function confirmImport() {
  uploading.value = true;
  progress.value  = 0;
  importStatus.value = null;
  showPreviewModal.value = false;

  const targetTahun = Number(previewTahun.value);
  const targetBulan = Number(previewBulan.value);
  const targetNotes = previewNotes.value.trim();
  const origFile = pendingImportFile.value;

  let createdBatchId = null;
  try {
    const batchFd = new FormData();
    batchFd.append('tahun', String(targetTahun));
    batchFd.append('bulan', String(targetBulan));
    if (targetNotes) batchFd.append('notes', targetNotes);
    if (origFile) {
      batchFd.append('original_filename', origFile.name);
      batchFd.append('file', origFile);
    }
    const { data: batchRes } = await api.post('/users/import/batches', batchFd);
    createdBatchId = batchRes?.batch?.id || null;
  } catch (batchErr) {
    uploading.value = false;
    showToast('error', batchErr.response?.data?.message || 'Gagal menginisialisasi sesi riwayat upload.');
    return;
  }

  const allUsers  = previewData.value;
  const total     = allUsers.length;
  const batches   = [];
  for (let i = 0; i < total; i += BATCH_SIZE) {
    batches.push(allUsers.slice(i, i + BATCH_SIZE));
  }

  let done   = 0;
  let failed = 0;
  const errors = [];

  for (let bIdx = 0; bIdx < batches.length; bIdx++) {
    try {
      await api.post('/users/import', {
        import_batch_id: createdBatchId,
        tahun: targetTahun,
        bulan: targetBulan,
        users: batches[bIdx],
      });
      done += batches[bIdx].length;
    } catch (err) {
      failed += batches[bIdx].length;
      errors.push(err.response?.data?.message || `Batch ${bIdx + 1} gagal.`);
    }
    // Progress akurat berdasarkan batch yang selesai
    progress.value = Math.round(((bIdx + 1) / batches.length) * 100);
    // Jeda singkat agar server tidak kelelahan
    await new Promise(r => setTimeout(r, 300));
  }

  uploading.value = false;
  pendingImportFile.value = null;

  if (failed === 0) {
    showToast('success', `Berhasil mengimport ${done} dari ${total} data naker untuk Plotingan ${MONTH_OPTIONS.find(m => m.value === targetBulan)?.label || targetBulan} ${targetTahun}.`);
  } else if (done > 0) {
    showToast('error', `${done} berhasil, ${failed} gagal. ${errors[0] || ''}`);
  } else {
    showToast('error', `Semua data gagal diimport. ${errors[0] || ''}`);
  }

  setTimeout(() => { progress.value = 0; }, 1000);
  await Promise.all([fetchUsers(), fetchImportBatches()]);
}

function displayAccount(email) {
  return email?.replace('@ts.internal', '') || email;
}

const deleting = ref(null);

async function deleteUser(user) {
  if (!confirm(`Hapus akun "${user.name}"? Tindakan ini tidak dapat dibatalkan.`)) return;

  deleting.value = user.id;
  toast.value = null;
  try {
    const { data } = await api.delete(`/users/${user.id}`);
    showToast('success', data.message);
    fetchUsers();
  } catch (error) {
    showToast('error', error.response?.data?.message || 'Gagal menghapus akun.');
  } finally {
    deleting.value = null;
  }
}
</script>

<template>
  <!-- Toast Notification -->
  <Transition name="toast">
    <div v-if="toast" :style="{
      position: 'fixed',
      top: '24px',
      right: '24px',
      zIndex: 9999,
      display: 'flex',
      alignItems: 'center',
      gap: '12px',
      padding: '14px 20px',
      borderRadius: '12px',
      boxShadow: '0 8px 32px rgba(0,0,0,0.15)',
      background: toast.type === 'success' ? '#16a34a' : '#dc2626',
      color: '#fff',
      fontWeight: 500,
      fontSize: '0.92rem',
      maxWidth: '380px',
      lineHeight: 1.4,
    }">
      <svg v-if="toast.type === 'success'" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink:0;"><path d="M20 6L9 17l-5-5"/></svg>
      <svg v-else width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink:0;"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
      <span>{{ toast.text }}</span>
    </div>
  </Transition>

  <!-- ═══════════════════════════════════════════
       PREVIEW MODAL
  ═══════════════════════════════════════════ -->
  <Teleport to="body">
    <Transition name="modal-fade">
      <div v-if="showPreviewModal" class="modal-overlay" @click.self="showPreviewModal = false">
        <div class="modal-box">
          <!-- Header -->
          <div style="display:flex; justify-content:space-between; align-items:flex-start; padding: 20px 24px; border-bottom: 1px solid #e2e8f0;">
            <div>
              <h3 style="margin:0; font-size:1.15rem; font-weight:800; color:#0f172a; display:flex; align-items:center; gap:8px;">
                <span>📋</span> Preview & Mitigasi Data Plotingan Naker
              </h3>
              <div style="margin:8px 0 0; display:flex; flex-wrap:wrap; gap:6px; font-size:0.8rem;">
                <span style="background:#f1f5f9; color:#334155; padding:2px 8px; border-radius:6px; font-weight:700;">Total: {{ previewTotal }}</span>
                <span v-if="previewNewCount > 0" style="background:#dcfce7; color:#166534; padding:2px 8px; border-radius:6px; font-weight:700;">+{{ previewNewCount }} Baru</span>
                <span v-if="previewLayananChangedCount > 0" style="background:#e0f2fe; color:#0369a1; padding:2px 8px; border-radius:6px; font-weight:700;">🔀 {{ previewLayananChangedCount }} Pindah Layanan</span>
                <span v-if="previewRoleChangedCount > 0" style="background:#fef3c7; color:#92400e; padding:2px 8px; border-radius:6px; font-weight:700;">⚡ {{ previewRoleChangedCount }} Assesment Role</span>
                <span v-if="previewResignCount > 0" style="background:#fef2f2; color:#b91c1c; padding:2px 8px; border-radius:6px; font-weight:700;">🚫 {{ previewResignCount }} Resign</span>
                <span v-if="previewSpvCount > 0" style="background:#f3e8ff; color:#6b21a8; padding:2px 8px; border-radius:6px; font-weight:700;">🛡️ {{ previewSpvCount }} SPV</span>
                <span style="background:#e0e7ff; color:#3730a3; padding:2px 8px; border-radius:6px; font-weight:700;"><span v-if="previewDcCount > 0">{{ previewDcCount }} DC · </span><span v-if="previewManagementCount > 0">{{ previewManagementCount }} Management · </span>{{ previewTsCount }} TS · {{ previewAgentCount }} Agent<span v-if="previewNonCsoCount > 0"> · {{ previewNonCsoCount }} Non-CSO</span></span>
              </div>
            </div>
            <button @click="showPreviewModal = false" style="background:none; border:none; cursor:pointer; font-size:1.4rem; color:#94a3b8; line-height:1;">&times;</button>
          </div>

          <!-- Periode Plotingan Bulan & Catatan -->
          <div class="um-preview-period-bar">
            <div class="um-preview-period-group">
              <label class="um-period-lbl">Plotingan Bulan *</label>
              <select v-model="previewBulan" class="um-period-select">
                <option v-for="m in MONTH_OPTIONS" :key="m.value" :value="m.value">{{ m.label }}</option>
              </select>
              <select v-model="previewTahun" class="um-period-select">
                <option v-for="y in YEAR_OPTIONS" :key="y" :value="y">{{ y }}</option>
              </select>
            </div>
            <div class="um-preview-notes-group">
              <input
                v-model="previewNotes"
                type="text"
                placeholder="Catatan upload (opsional, mis. Plotingan awal Februari)"
                class="um-period-notes-input"
              />
            </div>
          </div>

          <!-- Data Integrity Banner -->
          <div style="margin: 12px 24px 6px; padding: 10px 14px; background: #f0fdf4; border: 1px solid #bbf7d0; border-radius: 8px; display: flex; align-items: flex-start; gap: 10px;">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#16a34a" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink:0; margin-top:2px;"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
            <div style="font-size: 0.8rem; color: #166534; line-height: 1.45;">
              <strong>Mitigasi Data &amp; Kredensial Aktif:</strong> Profil dicocokkan otomatis berdasarkan Nama &amp; SIP sekaligus menjadi acuan pendeteksi saat Upload Jadwal Final. Kredensial login, Link Eskalasi, Template, dan riwayat gangguan naker lama tetap tersimpan utuh dan tidak akan berubah.
            </div>
          </div>

          <!-- Search & Filter Layanan / Role in Modal -->
          <div class="modal-filter-bar">
            <div class="modal-search-wrap">
              <svg class="modal-search-svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
              <input v-model="previewSearch" @input="previewPage=1" type="text" placeholder="Cari nama, account, layanan, role, status..."
                class="modal-search-input">
              <button v-if="previewSearch" @click="previewSearch=''; previewPage=1" class="search-clear-btn" style="right:8px;" title="Hapus pencarian">&times;</button>
            </div>

            <div class="modal-filter-controls">
              <div class="filter-pill-wrap">
                <span class="filter-pill-label">Role</span>
                <select v-model="previewFilterRole" @change="previewPage=1" class="filter-pill-select" style="max-width: 150px;">
                  <option value="">Semua ({{ previewTotal }})</option>
                  <option v-for="r in previewAvailableRoles" :key="r.name" :value="r.name">
                    {{ r.name }} ({{ r.count }})
                  </option>
                </select>
              </div>

              <div class="filter-pill-wrap">
                <span class="filter-pill-label">Layanan</span>
                <select v-model="previewFilterLayanan" @change="previewPage=1" class="filter-pill-select" style="max-width: 230px;">
                  <option value="">Semua Layanan ({{ previewFilterRole ? filteredPreview.length : previewTotal }})</option>
                  <option v-for="l in previewAvailableLayanan" :key="l.name" :value="l.name">
                    {{ l.name }} ({{ l.count }})
                  </option>
                </select>
              </div>

              <button
                v-if="previewSearch || previewFilterLayanan || previewFilterRole"
                @click="resetPreviewFilters"
                class="btn-reset-filter"
                title="Reset filter preview"
              >
                Reset
              </button>
            </div>
          </div>

          <!-- Table -->
          <div style="overflow-x: auto; max-height: 380px; overflow-y: auto;">
            <table style="width:100%; border-collapse:collapse; font-size:0.88rem;">
              <thead style="position:sticky; top:0; background:#f8fafc; z-index:1;">
                <tr>
                  <th class="pth">#</th>
                  <th class="pth">Nama Naker</th>
                  <th class="pth">JK</th>
                  <th class="pth">Layanan Baru</th>
                  <th class="pth">Account / SIP</th>
                  <th class="pth">Role Baru</th>
                  <th class="pth">Status Mutasi & Mitigasi</th>
                </tr>
              </thead>
              <tbody>
                <tr v-if="filteredPreview.length === 0">
                  <td colspan="7" style="padding:24px; text-align:center; color:#94a3b8;">
                    Tidak ada data yang cocok.
                    <button v-if="previewSearch || previewFilterLayanan || previewFilterRole" @click="resetPreviewFilters" class="btn-inline-reset">Reset Filter</button>
                  </td>
                </tr>
                <tr v-for="(row, i) in pagedPreview" :key="i"
                    :style="{ borderBottom: '1px solid #f1f5f9', background: row.is_spv ? '#faf5ff' : row.is_role_changed ? '#fffbeb' : row.is_layanan_changed ? '#f0f9ff' : 'white' }">
                  <td style="padding:9px 12px; color:#94a3b8;">{{ (previewPage-1)*PREVIEW_PER_PAGE + i + 1 }}</td>
                  <td style="padding:8px 12px; font-weight:600; color:#0f172a;">{{ row.name }}</td>
                  <td style="padding:8px 12px; color:#64748b;">{{ row.gender || '-' }}</td>
                  <td style="padding:8px 12px; color:#475569; font-size:0.83rem;">{{ row.jabatan || '-' }}</td>
                  <td style="padding:8px 12px;">
                    <code style="background:#f1f5f9; padding:2px 7px; border-radius:5px; font-weight:600; color:#2563eb;">{{ displayAccount(row.email) }}</code>
                  </td>
                  <td style="padding:8px 12px;">
                    <span class="role-chip" :class="(row.role || 'agent').toLowerCase().replace(/[^a-z0-9]/g, '')">
                      {{ row.role || 'Agent' }}
                    </span>
                  </td>
                  <td style="padding:8px 12px;">
                    <span v-if="row.status === 'spv_tetap'" style="background:#f3e8ff; color:#6b21a8; border:1px solid #d8b4fe; border-radius:99px; padding:3px 10px; font-size:0.75rem; font-weight:700; display:inline-flex; align-items:center; gap:4px;">🛡️ SPV (Tetap)</span>
                    <div v-else-if="row.status === 'role_and_layanan_changed'" style="display:flex; flex-direction:column; gap:2px;">
                      <span style="background:#fef3c7; color:#92400e; border:1px solid #fde68a; border-radius:99px; padding:2px 8px; font-size:0.75rem; font-weight:700; width:fit-content;">🔄 Assesment & Pindah</span>
                      <span style="font-size:0.72rem; color:#b45309;">{{ row.prev_jabatan }} ({{ row.prev_role }}) → {{ row.jabatan }} ({{ row.role }})</span>
                    </div>
                    <div v-else-if="row.status === 'role_changed'" style="display:flex; flex-direction:column; gap:2px;">
                      <span style="background:#e0e7ff; color:#3730a3; border:1px solid #c7d2fe; border-radius:99px; padding:2px 8px; font-size:0.75rem; font-weight:700; width:fit-content;">⚡ Assesment ({{ row.prev_role }} → {{ row.role }})</span>
                      <span style="font-size:0.72rem; color:#4338ca;">Riwayat tiket lama tetap tersimpan</span>
                    </div>
                    <div v-else-if="row.status === 'layanan_changed'" style="display:flex; flex-direction:column; gap:2px;">
                      <span style="background:#e0f2fe; color:#0369a1; border:1px solid #bae6fd; border-radius:99px; padding:2px 8px; font-size:0.75rem; font-weight:700; width:fit-content;">🔀 Pindah Layanan</span>
                      <span style="font-size:0.72rem; color:#0284c7;">{{ row.prev_jabatan }} → {{ row.jabatan }}</span>
                    </div>
                    <div v-else-if="row.status === 'resign'" style="display:flex; flex-direction:column; gap:2px;">
                      <span style="background:#fef2f2; color:#b91c1c; border:1px solid #fecaca; border-radius:99px; padding:2px 8px; font-size:0.75rem; font-weight:700; width:fit-content;">🚫 Resign</span>
                      <span style="font-size:0.72rem; color:#dc2626;">{{ row.status_desc }}</span>
                    </div>
                    <span v-else-if="row.status === 'tetap'" style="background:#f1f5f9; color:#475569; border:1px solid #e2e8f0; border-radius:99px; padding:3px 10px; font-size:0.75rem; font-weight:700;">✓ Tetap</span>
                    <span v-else style="background:#d1fae5; color:#065f46; border:1px solid #a7f3d0; border-radius:99px; padding:3px 10px; font-size:0.75rem; font-weight:700;">+ Baru</span>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>

          <!-- Pagination -->
          <div v-if="previewLastPage > 1" style="display:flex; justify-content:center; gap:4px; padding:10px 24px; border-top:1px solid #f1f5f9;">
            <button class="pg-btn" :disabled="previewPage<=1" @click="previewPage--">‹</button>
            <span style="font-size:0.82rem; color:#64748b; line-height:2;">{{ previewPage }} / {{ previewLastPage }}</span>
            <button class="pg-btn" :disabled="previewPage>=previewLastPage" @click="previewPage++">›</button>
          </div>

          <!-- Footer Actions -->
          <div style="display:flex; gap:10px; justify-content:flex-end; padding:16px 24px; border-top:1px solid #e2e8f0;">
            <button @click="showPreviewModal = false" style="background:#f1f5f9; border:none; border-radius:8px; padding:9px 20px; font-weight:600; color:#475569; cursor:pointer; font-size:0.9rem;">Batal</button>
            <button @click="confirmImport" :disabled="uploading"
              style="background: linear-gradient(135deg, #2563eb, #1d4ed8); border:none; border-radius:8px; padding:9px 22px; font-weight:700; color:white; cursor:pointer; font-size:0.9rem; display:flex; align-items:center; gap:8px; box-shadow:0 4px 6px -1px rgba(37,99,235,0.4);">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
              Konfirmasi Import ({{ previewTotal }} data)
            </button>
          </div>
        </div>
      </div>
    </Transition>
  </Teleport>

  <!-- Modal History Layanan & Jadwal User -->
  <Teleport to="body">
    <Transition name="modal-fade">
      <div v-if="showHistoryModal" class="modal-overlay" @click.self="showHistoryModal = false">
        <div class="modal-box" style="max-width: 760px;">
          <div style="display:flex; justify-content:space-between; align-items:flex-start; padding: 18px 22px; border-bottom: 1px solid #e2e8f0;">
            <div>
              <h3 style="margin:0; font-size:1.1rem; font-weight:800; color:#0f172a;">
                Profile History Layanan &amp; Jadwal Naker
              </h3>
              <p style="margin:4px 0 0; font-size:0.82rem; color:#64748b;">
                {{ historyTargetUser?.name }} &bull; {{ historyTargetUser?.jabatan || '-' }}
              </p>
            </div>
            <button @click="showHistoryModal = false" style="background:none; border:none; cursor:pointer; font-size:1.4rem; color:#94a3b8; line-height:1;">&times;</button>
          </div>
          <div style="padding: 18px 22px; max-height: 68vh; overflow-y: auto;">
            <NakerHistoryTimeline
              :layanan-history="historyLayananList"
              :schedule-history="historyScheduleList"
              :loading="historyLoading"
            />
          </div>
          <div style="display:flex; justify-content:flex-end; padding:12px 22px; border-top:1px solid #e2e8f0;">
            <button @click="showHistoryModal = false" style="background:#f1f5f9; border:none; border-radius:8px; padding:8px 18px; font-weight:600; color:#475569; cursor:pointer;">Tutup</button>
          </div>
        </div>
      </div>
    </Transition>
  </Teleport>

  <!-- Modal Tambah / Edit User -->
  <Teleport to="body">
    <Transition name="modal-fade">
      <div v-if="showUserModal" class="modal-overlay" @click.self="showUserModal = false">
        <div class="modal-box" style="max-width: 540px;">
          <div style="display:flex; justify-content:space-between; align-items:center; padding: 16px 22px; border-bottom: 1px solid #e2e8f0;">
            <h3 style="margin:0; font-size:1.06rem; font-weight:800; color:#0f172a;">
              {{ editingUserId ? 'Edit Akun User' : 'Tambah User Baru' }}
            </h3>
            <button @click="showUserModal = false" style="background:none; border:none; cursor:pointer; font-size:1.4rem; color:#94a3b8; line-height:1;">&times;</button>
          </div>

          <form @submit.prevent="saveUserModal" style="padding: 18px 22px; max-height: 75vh; overflow-y: auto; display:flex; flex-direction:column; gap:14px;">
            <!-- Tipe Akun Switch -->
            <div class="um-modal-type-switch" role="group">
              <button
                type="button"
                class="um-type-btn"
                :class="{ active: !userForm.is_support }"
                @click="userForm.is_support = false"
              >
                Naker Site (Punya Layanan)
              </button>
              <button
                type="button"
                class="um-type-btn support-mode"
                :class="{ active: userForm.is_support }"
                @click="userForm.is_support = true; userForm.jabatan = ''"
              >
                Support / Dummy (Tanpa Layanan)
              </button>
            </div>
            <div v-if="userForm.is_support" class="um-support-hint">
              Akun tanpa layanan tidak masuk hitungan naker bulanan site maupun kuota cuti.
            </div>

            <div class="um-form-grid">
              <div class="um-field um-span-2">
                <label class="um-label">Nama Lengkap *</label>
                <input v-model="userForm.name" type="text" required placeholder="Contoh: RINA WIJAYA / Support NOC" class="um-input" />
              </div>

              <div class="um-field">
                <label class="um-label">Account / Email *</label>
                <input v-model="userForm.email" type="text" required placeholder="username atau user@email.com" class="um-input" />
              </div>

              <div class="um-field">
                <label class="um-label">Role *</label>
                <select v-model="userForm.role" class="um-input">
                  <option value="Agent">Agent (CSO)</option>
                  <option value="Management">Management</option>
                  <option value="Non-CSO">Non-CSO</option>
                  <option value="TS">TS</option>
                  <option value="DC">DC</option>
                  <option value="SPV">SPV</option>
                  <option value="Admin">Admin</option>
                </select>
              </div>

              <div class="um-field um-span-2">
                <label class="um-label">
                  Password {{ editingUserId ? '(opsional, isi untuk ganti)' : '*' }}
                </label>
                <input
                  v-model="userForm.password"
                  type="password"
                  :required="!editingUserId"
                  minlength="5"
                  placeholder="Minimal 5 karakter"
                  class="um-input"
                />
              </div>

              <template v-if="!userForm.is_support">
                <div class="um-field um-span-2">
                  <label class="um-label">Layanan / Jabatan *</label>
                  <input
                    v-model="userForm.jabatan"
                    @input="onUserFormLayananInput"
                    type="text"
                    list="um-layanan-datalist"
                    required
                    placeholder="Pilih atau ketik nama layanan..."
                    class="um-input"
                  />
                  <datalist id="um-layanan-datalist">
                    <option v-for="l in allKnownLayanans" :key="l" :value="l" />
                  </datalist>
                </div>

                <div class="um-field">
                  <label class="um-label">Jenis Kelamin</label>
                  <select v-model="userForm.gender" class="um-input">
                    <option value="">- Kosongkan -</option>
                    <option value="PRIA">PRIA</option>
                    <option value="WANITA">WANITA</option>
                  </select>
                </div>

                <div class="um-field">
                  <label class="um-label">Tanggal Masuk (TMT)</label>
                  <input v-model="userForm.join_date" type="date" class="um-input" />
                </div>

                <div class="um-field um-span-2">
                  <label class="um-label">Team Leader</label>
                  <input v-model="userForm.team_leader" type="text" placeholder="Opsional" class="um-input" />
                </div>
              </template>
            </div>

            <div style="display:flex; justify-content:flex-end; gap:10px; padding-top:8px; border-top:1px solid #f1f5f9;">
              <button type="button" @click="showUserModal = false" class="um-btn-cancel">Batal</button>
              <button type="submit" :disabled="savingUser" class="um-btn-save">
                {{ savingUser ? 'Menyimpan...' : editingUserId ? 'Simpan Perubahan' : 'Buat Akun' }}
              </button>
            </div>
          </form>
        </div>
      </div>
    </Transition>
  </Teleport>

  <!-- Modal Detail Perubahan Upload Batch -->
  <Teleport to="body">
    <Transition name="modal-fade">
      <div v-if="showBatchDetailModal" class="modal-overlay" @click.self="showBatchDetailModal = false">
        <div class="modal-box" style="max-width: 880px;">
          <div style="display:flex; justify-content:space-between; align-items:flex-start; padding: 18px 22px; border-bottom: 1px solid #e2e8f0;">
            <div>
              <h3 style="margin:0; font-size:1.1rem; font-weight:800; color:#0f172a;">
                Detail Perubahan Upload Plotingan {{ selectedBatchDetail?.period_label }}
              </h3>
              <p style="margin:4px 0 0; font-size:0.8rem; color:#64748b;">
                {{ selectedBatchDetail?.original_filename || selectedBatchDetail?.title }}
                &bull; Diupload oleh {{ selectedBatchDetail?.uploader_name || '-' }} ({{ formatDateTimeId(selectedBatchDetail?.created_at) }})
              </p>
            </div>
            <button @click="showBatchDetailModal = false" style="background:none; border:none; cursor:pointer; font-size:1.4rem; color:#94a3b8; line-height:1;">&times;</button>
          </div>

          <div class="modal-filter-bar" style="padding-top: 12px;">
            <div class="modal-search-wrap">
              <svg class="modal-search-svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
              <input v-model="batchDetailSearch" type="text" placeholder="Cari nama atau account naker..." class="modal-search-input" />
            </div>
            <div class="modal-filter-controls">
              <select v-model="batchDetailFilter" class="user-perpage-select">
                <option value="">Semua Aksi ({{ selectedBatchItems.length }})</option>
                <option value="inserted">Baru</option>
                <option value="mutated">Mutasi Layanan / Role</option>
                <option value="updated">Diperbarui</option>
                <option value="resigned">Resign</option>
                <option value="unchanged">Tetap</option>
              </select>
            </div>
          </div>

          <div style="overflow:auto; max-height: 55vh; padding: 0 22px 16px;">
            <div v-if="batchDetailLoading" style="padding: 30px; text-align:center; color:#64748b;">Memuat daftar perubahan...</div>
            <div v-else-if="filteredBatchDetailItems.length === 0" style="padding: 30px; text-align:center; color:#94a3b8;">Tidak ada rincian item yang cocok.</div>
            <table v-else style="width:100%; border-collapse:collapse; font-size:0.84rem;">
              <thead style="position:sticky; top:0; background:#f8fafc; z-index:1;">
                <tr>
                  <th class="pth">#</th>
                  <th class="pth">Nama &amp; Account</th>
                  <th class="pth">Jenis</th>
                  <th class="pth">Perubahan Data</th>
                  <th v-if="selectedBatchDetail?.status === 'rolled_back'" class="pth">Hasil Penarikan</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="(it, idx) in filteredBatchDetailItems" :key="it.id" style="border-bottom:1px solid #f1f5f9;">
                  <td style="padding:9px 10px; color:#94a3b8;">{{ idx + 1 }}</td>
                  <td style="padding:9px 10px;">
                    <div style="font-weight:700; color:#0f172a;">{{ it.user_name }}</div>
                    <code style="font-size:0.74rem; color:#2563eb; background:#f1f5f9; padding:1px 6px; border-radius:4px;">{{ displayAccount(it.user_email) }}</code>
                  </td>
                  <td style="padding:9px 10px;">
                    <span class="um-act-badge" :class="'act-' + it.action_type">{{ getBatchActionLabel(it.action_type) }}</span>
                  </td>
                  <td style="padding:9px 10px;">
                    <div v-if="it.changes && it.changes.length" class="um-diff-list">
                      <div v-for="(chg, cIdx) in it.changes" :key="cIdx" class="um-diff-item">
                        <span class="um-diff-field">{{ chg.label }}:</span>
                        <span v-if="chg.from !== null" class="um-diff-from">{{ chg.from }}</span>
                        <span v-if="chg.from !== null" class="um-diff-arrow">&rarr;</span>
                        <span class="um-diff-to">{{ chg.to }}</span>
                      </div>
                    </div>
                    <span v-else style="color:#94a3b8; font-size:0.78rem;">Tidak ada perubahan field (data tetap)</span>
                  </td>
                  <td v-if="selectedBatchDetail?.status === 'rolled_back'" style="padding:9px 10px;">
                    <span v-if="it.rollback_status" class="um-rb-status" :class="'rb-' + it.rollback_status">
                      {{ getRollbackOutcomeLabel(it.rollback_status) }}
                    </span>
                    <div v-if="it.rollback_note" style="font-size:0.73rem; color:#64748b; margin-top:3px;">{{ it.rollback_note }}</div>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>

          <div style="display:flex; justify-content:space-between; align-items:center; gap:10px; padding:14px 22px; border-top:1px solid #e2e8f0;">
            <button
              v-if="selectedBatchDetail?.has_file"
              type="button"
              @click="downloadBatchFile(selectedBatchDetail)"
              class="um-btn-outline"
            >
              Unduh File Asli
            </button>
            <div style="margin-left:auto; display:flex; gap:8px;">
              <button
                v-if="selectedBatchDetail?.status === 'active'"
                type="button"
                @click="showBatchDetailModal = false; openRollbackBatchModal(selectedBatchDetail)"
                class="um-btn-danger"
              >
                Tarik Data Upload Ini
              </button>
              <button @click="showBatchDetailModal = false" class="um-btn-cancel">Tutup</button>
            </div>
          </div>
        </div>
      </div>
    </Transition>
  </Teleport>

  <!-- Modal Simulasi Mitigasi & Eksekusi Tarik Data (Rollback) -->
  <Teleport to="body">
    <Transition name="modal-fade">
      <div v-if="showRollbackModal" class="modal-overlay" @click.self="showRollbackModal = false">
        <div class="modal-box" style="max-width: 820px;">
          <div style="display:flex; justify-content:space-between; align-items:flex-start; padding: 18px 22px; border-bottom: 1px solid #e2e8f0;">
            <div>
              <h3 style="margin:0; font-size:1.1rem; font-weight:800; color:#991b1b;">
                {{ rollbackMode === 'period'
                  ? `Tarik Seluruh Upload Plotingan ${rollbackTargetPeriod?.period_label}`
                  : `Tarik Data Upload #${rollbackTargetBatch?.id} (${rollbackTargetBatch?.period_label})` }}
              </h3>
              <p style="margin:4px 0 0; font-size:0.8rem; color:#64748b;">
                Simulasi mitigasi rollback ke data sebelum upload agar data terkait tetap aman (low-impact).
              </p>
            </div>
            <button @click="showRollbackModal = false" style="background:none; border:none; cursor:pointer; font-size:1.4rem; color:#94a3b8; line-height:1;">&times;</button>
          </div>

          <div v-if="rollbackPreviewLoading" style="padding: 36px; text-align:center; color:#64748b;">
            Menghitung simulasi dampak penarikan data...
          </div>

          <div v-else-if="rollbackPreviewData" style="padding: 16px 22px; overflow-y:auto; max-height: 62vh; display:flex; flex-direction:column; gap:14px;">
            <!-- Summary Impact KPIs -->
            <div class="um-rb-kpi-grid">
              <div class="um-rb-kpi is-restore">
                <div class="um-rb-kpi-num">{{ rollbackPreviewData.summary?.will_restore || 0 }}</div>
                <div class="um-rb-kpi-lbl">Dipulihkan ke Data Sebelumnya</div>
              </div>
              <div class="um-rb-kpi is-delete">
                <div class="um-rb-kpi-num">{{ rollbackPreviewData.summary?.will_delete_safe || 0 }}</div>
                <div class="um-rb-kpi-lbl">User Baru Dihapus Bersih</div>
              </div>
              <div class="um-rb-kpi is-lowimpact">
                <div class="um-rb-kpi-num">{{ rollbackPreviewData.summary?.will_deactivate_preserve || 0 }}</div>
                <div class="um-rb-kpi-lbl">Dinonaktifkan (Relasi Aman)</div>
              </div>
              <div class="um-rb-kpi is-skip">
                <div class="um-rb-kpi-num">{{ rollbackPreviewData.summary?.will_skip_superseded || 0 }}</div>
                <div class="um-rb-kpi-lbl">Dilewati (Ada Upload Baru)</div>
              </div>
            </div>

            <!-- Low Impact Notice -->
            <div class="um-rb-safe-banner">
              <strong>Mitigasi Low-Impact Aktif:</strong>
              <span>{{ rollbackPreviewData.period_impact?.notes }}</span>
              <div v-if="rollbackPreviewData.period_impact" style="margin-top:4px; font-size:0.76rem; color:#92400e;">
                Tercatat pada periode ini: {{ rollbackPreviewData.period_impact.cuti_requests_count }} pengajuan cuti/OFF,
                {{ rollbackPreviewData.period_impact.final_schedules_count }} jadwal final,
                {{ rollbackPreviewData.period_impact.labul_count }} labul (seluruhnya tetap utuh).
              </div>
            </div>

            <!-- Reason input -->
            <div class="um-field">
              <label class="um-label">Alasan Penarikan Data (opsional)</label>
              <input
                v-model="rollbackReason"
                type="text"
                placeholder="Contoh: Kesalahan plottingan layanan bulan Februari, rollback ke data Januari"
                class="um-input"
              />
            </div>

            <!-- Preview Item Table -->
            <div style="border:1px solid #e2e8f0; border-radius:10px; overflow:auto; max-height: 240px;">
              <table style="width:100%; border-collapse:collapse; font-size:0.8rem;">
                <thead style="position:sticky; top:0; background:#f8fafc;">
                  <tr>
                    <th class="pth">Naker</th>
                    <th class="pth">Sebelum Upload Ini</th>
                    <th class="pth">Kondisi Saat Ini</th>
                    <th class="pth">Aksi Mitigasi</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="(it, i) in rollbackPreviewData.items" :key="i" style="border-bottom:1px solid #f1f5f9;">
                    <td style="padding:8px 10px;">
                      <div style="font-weight:700; color:#0f172a;">{{ it.user_name }}</div>
                      <div style="font-size:0.72rem; color:#64748b;">{{ it.period_label }}</div>
                    </td>
                    <td style="padding:8px 10px; color:#0369a1; font-weight:600;">{{ it.before_summary }}</td>
                    <td style="padding:8px 10px; color:#475569;">{{ it.current_summary }}</td>
                    <td style="padding:8px 10px;">
                      <span class="um-rb-status" :class="'rb-' + it.outcome">{{ it.outcome_label }}</span>
                      <div style="font-size:0.71rem; color:#64748b; margin-top:2px;">{{ it.reason }}</div>
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
          </div>

          <div style="display:flex; justify-content:flex-end; gap:10px; padding:14px 22px; border-top:1px solid #e2e8f0;">
            <button type="button" @click="showRollbackModal = false" class="um-btn-cancel" :disabled="rollbackExecuting">Batal</button>
            <button
              type="button"
              @click="executeRollback"
              :disabled="rollbackPreviewLoading || rollbackExecuting || !rollbackPreviewData"
              class="um-btn-danger"
            >
              {{ rollbackExecuting ? 'Memproses Rollback...' : 'Ya, Tarik Data & Jalankan Mitigasi' }}
            </button>
          </div>
        </div>
      </div>
    </Transition>
  </Teleport>

  <section class="section-card card">
    <div class="section-header-wrap">
      <div class="header-left">
        <h2 class="page-title">User Management</h2>
        <div class="um-scope-tabs" role="tablist" aria-label="Kategori Akun">
          <button
            type="button"
            class="um-scope-tab"
            :class="{ active: accountScope === 'naker' }"
            @click="setAccountScope('naker')"
          >
            <span>Naker Site</span>
            <span class="um-scope-count">{{ operationalNakers.length }}</span>
          </button>
          <button
            type="button"
            class="um-scope-tab scope-support"
            :class="{ active: accountScope === 'support' }"
            @click="setAccountScope('support')"
          >
            <span>Support / Dummy</span>
            <span class="um-scope-count">{{ supportAccounts.length }}</span>
          </button>
          <button
            type="button"
            class="um-scope-tab"
            :class="{ active: accountScope === 'all' }"
            @click="setAccountScope('all')"
          >
            <span>Semua</span>
            <span class="um-scope-count">{{ users.length }}</span>
          </button>
        </div>
      </div>
      <div class="header-right">
        <input type="file" ref="fileInput" @change="onFileChange" accept=".xlsx,.xls,.csv,.txt" style="display: none;" />
        <button
          type="button"
          class="btn-history-toggle"
          :class="{ active: activeView === 'history' }"
          @click="activeView = activeView === 'history' ? 'users' : 'history'; if (activeView === 'history') fetchImportBatches();"
        >
          <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
          <span>{{ activeView === 'history' ? 'Daftar User' : 'Riwayat Upload' }}</span>
          <span v-if="importBatches.length" class="um-hist-badge">{{ activeImportBatchesCount }}</span>
        </button>
        <button type="button" class="btn-add-user" @click="openCreateUserModal">
          <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
          <span>Tambah User</span>
        </button>
        <button class="btn-import-header" @click="triggerFileInput" :disabled="uploading || previewing">
          <svg v-if="!uploading && !previewing" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
          <span>{{ uploading ? 'Mengimport...' : previewing ? 'Membaca File...' : 'Import Excel / CSV' }}</span>
        </button>
      </div>
    </div>

    <template v-if="activeView === 'users'">
    <div v-if="accountScope === 'support'" class="um-support-notice">
      Akun tanpa layanan (support akses / dummy) otomatis dikecualikan dari perhitungan Naker bulanan site &amp; kuota cuti.
    </div>

    <!-- Progress Bar -->
    <div v-if="uploading" style="margin-bottom: 16px;">
      <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px;">
        <span style="font-size:0.85rem;color:var(--primary);font-weight:500;">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:middle;margin-right:4px;animation:spin 1s linear infinite;"><path d="M21 12a9 9 0 1 1-6.219-8.56"/></svg>
          Mengimport data ke database...
        </span>
        <span style="font-size:0.82rem;color:var(--muted);">{{ Math.round(progress) }}%</span>
      </div>
      <div style="background:var(--border,#e2e8f0);border-radius:99px;height:7px;overflow:hidden;">
        <div :style="{ width: progress + '%', height: '100%', background: 'linear-gradient(90deg, var(--primary, #2563eb), #60a5fa)', borderRadius: '99px', transition: 'width 0.2s ease' }"></div>
      </div>
    </div>

    <!-- Toolbar -->
    <div class="user-toolbar-wrap">
      <!-- Row 1: Search, Layanan Dropdown, Counter & Per-Page -->
      <div class="user-toolbar-top">
        <!-- Search Box -->
        <div class="user-search-box">
          <svg class="user-search-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
          <input v-model="userSearch" @input="userPage=1" type="text" placeholder="Cari nama, layanan, akun, atau role..." class="user-search-input">
          <button v-if="userSearch" @click="userSearch=''; userPage=1" class="search-clear-btn" title="Hapus pencarian">&times;</button>
        </div>

        <!-- Filter Layanan -->
        <div v-if="accountScope !== 'support'" class="filter-pill-wrap layanan-filter-wrap">
          <span class="filter-pill-label">Layanan</span>
          <select v-model="filterLayanan" @change="userPage=1" class="filter-pill-select">
            <option value="">Semua Layanan ({{ usersMatchingSearchAndRole.length }})</option>

            <optgroup label="Grup Kategori" v-if="countAllCso > 0 || countAllNonCso > 0">
              <option value="__GROUP_CSO__">Semua Kanal CSO ({{ countAllCso }})</option>
              <option value="__GROUP_NON_CSO__">Semua Non-CSO ({{ countAllNonCso }})</option>
            </optgroup>

            <optgroup label="Kanal CSO" v-if="csoLayananList.length">
              <option v-for="l in csoLayananList" :key="l.name" :value="l.name">
                {{ l.name }} ({{ l.count }})
              </option>
            </optgroup>

            <optgroup label="Non-CSO & Manajemen" v-if="nonCsoLayananList.length">
              <option v-for="l in nonCsoLayananList" :key="l.name" :value="l.name">
                {{ l.name }} ({{ l.count }})
              </option>
            </optgroup>

            <optgroup label="Operasional Lain" v-if="otherLayananList.length">
              <option v-for="l in otherLayananList" :key="l.name" :value="l.name">
                {{ l.name }} ({{ l.count }})
              </option>
            </optgroup>

            <optgroup label="Support / Dummy" v-if="accountScope === 'all' && (countTanpaLayanan > 0 || filterLayanan === '__EMPTY__')">
              <option value="__EMPTY__">Tanpa Layanan ({{ countTanpaLayanan }})</option>
            </optgroup>
          </select>
        </div>

        <!-- Counter & Perpage Select -->
        <div class="user-toolbar-sub">
          <span class="user-count-badge">
            Total: <strong>{{ filteredUsers.length }}</strong><span v-if="filteredUsers.length !== scopedUsers.length" class="user-count-muted"> / {{ scopedUsers.length }}</span> {{ accountScope === 'naker' ? 'naker' : 'akun' }}
          </span>
          <select v-model="userPerPage" @change="userPage=1" class="user-perpage-select">
            <option :value="10">10 / hal</option>
            <option :value="25">25 / hal</option>
            <option :value="50">50 / hal</option>
            <option :value="100">100 / hal</option>
          </select>
        </div>
      </div>

      <!-- Row 2: Dedicated Role Filter Bar (1-Click Pills) -->
      <div class="user-role-filter-bar">
        <span class="role-filter-heading">Filter Role</span>
        <div class="role-pills-scroller" role="group" aria-label="Filter berdasarkan role">
          <button
            type="button"
            class="role-filter-pill"
            :class="{ active: filterRole === '' }"
            @click="filterRole = ''; userPage = 1"
          >
            <span>Semua</span>
            <span class="role-pill-count">{{ usersMatchingSearchAndLayanan.length }}</span>
          </button>

          <button
            v-for="r in availableRoles"
            :key="r.value"
            type="button"
            class="role-filter-pill"
            :class="[
              'pill-' + r.value.toLowerCase().replace(/[^a-z0-9]/g, ''),
              { active: filterRole === r.value }
            ]"
            @click="setRoleFilter(r.value)"
          >
            <span class="role-pill-dot"></span>
            <span>{{ r.name }}</span>
            <span class="role-pill-count">{{ r.count }}</span>
          </button>
        </div>

        <button
          v-if="hasActiveFilters"
          type="button"
          @click="resetFilters"
          class="btn-reset-filter"
          title="Reset semua filter"
        >
          <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round"><path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/></svg>
          <span>Reset Filter</span>
        </button>
      </div>
    </div>

    <!-- Desktop Table View (>= 769px) -->
    <div class="desktop-user-table table-frame">
      <div class="table-scroll-container elegant-scroll">
        <table class="user-table">
          <thead>
            <tr>
              <th class="uth uth-num">#</th>
              <th class="uth uth-sortable" @click="sortUsers('name')">
                <span>Nama</span>
                <span class="sort-indicator" :class="{ active: sortField === 'name' }">{{ sortIcon('name') }}</span>
              </th>
              <th class="uth uth-sortable uth-center" @click="sortUsers('gender')">
                <span>JK</span>
                <span class="sort-indicator" :class="{ active: sortField === 'gender' }">{{ sortIcon('gender') }}</span>
              </th>
              <th class="uth uth-sortable" @click="sortUsers('jabatan')">
                <span>Layanan</span>
                <span class="sort-indicator" :class="{ active: sortField === 'jabatan' }">{{ sortIcon('jabatan') }}</span>
              </th>
              <th class="uth uth-sortable" @click="sortUsers('email')">
                <span>Account</span>
                <span class="sort-indicator" :class="{ active: sortField === 'email' }">{{ sortIcon('email') }}</span>
              </th>
              <th class="uth uth-sortable uth-center" @click="sortUsers('role')">
                <span>Role</span>
                <span class="sort-indicator" :class="{ active: sortField === 'role' }">{{ sortIcon('role') }}</span>
              </th>
              <th class="uth uth-right">Aksi</th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="loadingUsers">
              <td colspan="7" class="utd-empty">
                <div class="table-empty-state">Memuat data user...</div>
              </td>
            </tr>
            <tr v-else-if="pagedUsers.length === 0">
              <td colspan="7" class="utd-empty">
                <div class="table-empty-state">
                  <span>Tidak ada user yang cocok dengan filter saat ini.</span>
                  <button v-if="hasActiveFilters" @click="resetFilters" class="btn-inline-reset">Reset Filter</button>
                </div>
              </td>
            </tr>
            <tr v-for="(user, idx) in pagedUsers" :key="user.id" v-else class="user-row">
              <td class="utd utd-num">{{ (userPage - 1) * userPerPage + idx + 1 }}</td>
              <td class="utd utd-name">
                <div class="user-name-cell">
                  <span class="user-name-text">{{ user.name }}</span>
                  <span v-if="auth.user?.id === user.id" class="self-badge">Anda</span>
                  <span v-if="!hasUserLayanan(user)" class="support-acct-badge">Support / Dummy</span>
                  <span v-if="user.resigned_year" class="resign-user-badge">
                    Resign (Mulai {{ user.resign_effective_label || '-' }})
                  </span>
                </div>
                <div v-if="user.join_date || (user.ploting_history && user.ploting_history.length)" style="font-size: 0.72rem; color: #64748b; margin-top: 2px;">
                  <span v-if="user.join_date">TMT: {{ user.join_date }}</span>
                  <span v-if="user.join_date && user.ploting_history?.length"> &bull; </span>
                  <span v-if="user.ploting_history?.length" style="color:#0369a1; font-weight:600;">{{ user.ploting_history.length }} riwayat</span>
                </div>
              </td>
              <td class="utd utd-center">
                <span
                  v-if="user.gender"
                  class="jk-badge"
                  :class="formatGenderShort(user.gender) === 'P' ? 'jk-f' : 'jk-m'"
                  :title="user.gender"
                >
                  {{ formatGenderShort(user.gender) }}
                </span>
                <span v-else class="muted-dash">-</span>
              </td>
              <td class="utd">
                <span v-if="hasUserLayanan(user)" class="layanan-badge" :class="getLayananBadgeClass(user.jabatan)" :title="user.jabatan">
                  {{ user.jabatan }}
                </span>
                <span v-else class="layanan-badge badge-support-empty">Tanpa Layanan</span>
              </td>
              <td class="utd">
                <code class="account-code-pill" :title="displayAccount(user.email)">{{ displayAccount(user.email) }}</code>
              </td>
              <td class="utd utd-center">
                <span v-for="r in user.roles" :key="r.id" class="role-chip" :class="r.name.toLowerCase().replace(/[^a-z0-9]/g, '')">
                  {{ r.name }}
                </span>
                <span v-if="!user.roles?.length" class="role-chip default">Tanpa Role</span>
              </td>
              <td class="utd utd-right">
                <div class="um-table-actions">
                  <button
                    type="button"
                    @click="openEditUserModal(user)"
                    class="btn-table-edit"
                    title="Edit akun, layanan, atau role"
                  >
                    Edit
                  </button>
                  <button
                    v-if="hasUserLayanan(user) || (user.ploting_history && user.ploting_history.length)"
                    type="button"
                    @click="openUserHistoryModal(user)"
                    class="btn-table-hist"
                    title="Lihat History Layanan & Jadwal Terupload"
                  >
                    Riwayat
                  </button>
                  <span v-if="auth.user?.id === user.id" class="self-protected-label" title="Tidak dapat menghapus akun yang sedang digunakan">Aktif</span>
                  <button
                    v-else
                    @click="deleteUser(user)"
                    :disabled="deleting === user.id"
                    class="btn-table-del"
                    title="Hapus akun user ini"
                  >
                    <svg v-if="deleting !== user.id" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path></svg>
                    <span>{{ deleting === user.id ? '...' : 'Hapus' }}</span>
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Mobile Native User Cards (< 769px) -->
    <div class="mobile-user-list">
      <div v-if="loadingUsers" class="mob-empty-box">
        Memuat data user...
      </div>
      <div v-else-if="pagedUsers.length === 0" class="mob-empty-box">
        <p style="margin-bottom: 10px;">Tidak ada user yang ditemukan.</p>
        <button v-if="hasActiveFilters" @click="resetFilters" class="btn-inline-reset">Reset Filter</button>
      </div>
      <div
        v-for="user in pagedUsers"
        :key="'mob-u-' + user.id"
        class="mob-user-card"
        v-else
      >
        <div class="mob-user-avatar" :class="'avatar-' + (getPrimaryRole(user) || 'default').toLowerCase().replace(/[^a-z0-9]/g, '')">
          {{ user.name ? user.name.charAt(0).toUpperCase() : 'U' }}
        </div>
        <div class="mob-user-content">
          <div class="mob-user-header">
            <h4 class="mob-user-name">
              {{ user.name }}
              <span v-if="auth.user?.id === user.id" class="self-badge">Anda</span>
              <span v-if="!hasUserLayanan(user)" class="support-acct-badge">Support</span>
            </h4>
            <div style="display:inline-flex; align-items:center; gap:6px; flex-shrink:0;">
              <button
                type="button"
                @click="openEditUserModal(user)"
                class="mob-icon-edit"
                title="Edit user"
              >
                Edit
              </button>
              <button
                v-if="auth.user?.id !== user.id"
                @click="deleteUser(user)"
                :disabled="deleting === user.id"
                class="mob-icon-del"
                title="Hapus user"
              >
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path></svg>
              </button>
            </div>
          </div>
          
          <div class="mob-user-meta-row">
            <span class="mob-meta-account">{{ displayAccount(user.email) }}</span>
            <span v-if="hasUserLayanan(user)" class="layanan-badge" :class="getLayananBadgeClass(user.jabatan)">{{ user.jabatan }}</span>
            <span v-else class="layanan-badge badge-support-empty">Tanpa Layanan</span>
            <span v-if="user.gender" class="jk-badge" :class="formatGenderShort(user.gender) === 'P' ? 'jk-f' : 'jk-m'" :title="user.gender">{{ formatGenderShort(user.gender) }}</span>
          </div>

          <div class="mob-user-roles">
            <span v-for="r in user.roles" :key="r.id" class="role-chip" :class="r.name.toLowerCase().replace(/[^a-z0-9]/g, '')">
              {{ r.name }}
            </span>
            <span v-if="!user.roles?.length" class="role-chip default">Tanpa Role</span>
          </div>
        </div>
      </div>
    </div>

    <!-- User Pagination (Desktop & Mobile-Native Dual Mode) -->
    <div v-if="userLastPage > 1" class="user-pagination-wrap">
      <!-- Desktop Pagination (>= 769px) -->
      <div class="desktop-pagination-inner">
        <span class="pagination-info-text">
          Menampilkan <strong>{{ (userPage-1)*userPerPage+1 }}–{{ Math.min(userPage*userPerPage, filteredUsers.length) }}</strong> dari <strong>{{ filteredUsers.length }}</strong> user
        </span>
        <div class="pagination-btn-group">
          <button class="pg-btn" :disabled="userPage<=1" @click="userPage=1" title="Halaman Pertama">«</button>
          <button class="pg-btn" :disabled="userPage<=1" @click="userPage--" title="Halaman Sebelumnya">‹</button>
          <button v-for="n in userPageNumbers()" :key="n" class="pg-btn" :class="{'pg-active':n===userPage}" @click="userPage=n">{{ n }}</button>
          <button class="pg-btn" :disabled="userPage>=userLastPage" @click="userPage++" title="Halaman Selanjutnya">›</button>
          <button class="pg-btn" :disabled="userPage>=userLastPage" @click="userPage=userLastPage" title="Halaman Terakhir">»</button>
        </div>
      </div>

      <!-- Mobile Thumb-Friendly Pagination (< 769px) -->
      <div class="mobile-pagination-inner">
        <button class="mob-pg-action-btn" :disabled="userPage<=1" @click="userPage--">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="15 18 9 12 15 6"></polyline></svg>
          <span>Prev</span>
        </button>

        <div class="mob-pg-indicator">
          <span class="mob-pg-current">Halaman <strong>{{ userPage }}</strong> / {{ userLastPage }}</span>
          <span class="mob-pg-total">({{ filteredUsers.length }} user)</span>
        </div>

        <button class="mob-pg-action-btn" :disabled="userPage>=userLastPage" @click="userPage++">
          <span>Next</span>
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"></polyline></svg>
        </button>
      </div>
    </div>
    </template>

    <!-- Panel Riwayat Upload Plotingan & Tarik Data -->
    <template v-else>
      <div class="um-hist-toolbar">
        <div class="um-hist-toolbar-row">
          <div class="user-search-box">
            <svg class="user-search-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
            <input v-model="historySearch" type="text" placeholder="Cari periode, nama file, pengunggah, atau catatan..." class="user-search-input" />
          </div>

          <div class="filter-pill-wrap">
            <span class="filter-pill-label">Plotingan</span>
            <select v-model="historyFilterPeriod" class="filter-pill-select">
              <option value="">Semua Periode ({{ importBatches.length }})</option>
              <option v-for="p in availableImportPeriods" :key="`${p.tahun}-${p.bulan}`" :value="`${p.tahun}-${p.bulan}`">
                {{ p.period_label }} ({{ p.active_batches }} aktif / {{ p.total_batches }} total)
              </option>
            </select>
          </div>

          <select v-model="historyFilterStatus" class="user-perpage-select">
            <option value="">Semua Status</option>
            <option value="active">Aktif</option>
            <option value="rolled_back">Ditarik / Rollback</option>
          </select>

          <button
            v-if="selectedPeriodInfo && Number(selectedPeriodInfo.active_batches) > 0"
            type="button"
            class="um-btn-danger"
            @click="openRollbackPeriodModal(selectedPeriodInfo.tahun, selectedPeriodInfo.bulan, selectedPeriodInfo.period_label)"
          >
            Tarik Plotingan {{ selectedPeriodInfo.period_label }} ({{ selectedPeriodInfo.active_batches }})
          </button>
        </div>
      </div>

      <div class="table-frame">
        <div class="table-scroll-container elegant-scroll">
          <table class="user-table">
            <thead>
              <tr>
                <th class="uth">Periode Plotingan</th>
                <th class="uth">File &amp; Pengunggah</th>
                <th class="uth">Ringkasan Dampak</th>
                <th class="uth uth-center">Status</th>
                <th class="uth uth-right">Aksi</th>
              </tr>
            </thead>
            <tbody>
              <tr v-if="loadingBatches">
                <td colspan="5" class="utd-empty">Memuat riwayat upload...</td>
              </tr>
              <tr v-else-if="filteredImportBatches.length === 0">
                <td colspan="5" class="utd-empty">Belum ada riwayat upload data naker yang tercatat.</td>
              </tr>
              <tr v-for="batch in filteredImportBatches" :key="batch.id" class="user-row">
                <td class="utd">
                  <div style="font-weight:800; color:#0f172a;">{{ batch.period_label }}</div>
                  <div style="font-size:0.74rem; color:#64748b;">Upload #{{ batch.id }}</div>
                </td>
                <td class="utd" style="white-space:normal; max-width:290px;">
                  <div style="font-weight:600; color:#1e293b;">{{ batch.original_filename || batch.title }}</div>
                  <div style="font-size:0.74rem; color:#64748b;">
                    {{ batch.uploader_name || 'Admin' }} &bull; {{ formatDateTimeId(batch.created_at) }}
                  </div>
                  <div v-if="batch.notes" style="font-size:0.74rem; color:#475569; margin-top:2px;">{{ batch.notes }}</div>
                </td>
                <td class="utd">
                  <div style="display:flex; flex-wrap:wrap; gap:4px;">
                    <span class="um-stat-pill">Total {{ batch.total_count }}</span>
                    <span v-if="batch.inserted_count > 0" class="um-stat-pill is-green">+{{ batch.inserted_count }} Baru</span>
                    <span v-if="batch.mutated_count > 0" class="um-stat-pill is-blue">{{ batch.mutated_count }} Mutasi</span>
                    <span v-if="batch.resigned_count > 0" class="um-stat-pill is-red">{{ batch.resigned_count }} Resign</span>
                  </div>
                  <div v-if="batch.status === 'rolled_back' && batch.rollback_summary" style="font-size:0.72rem; color:#b91c1c; margin-top:4px;">
                    Rollback: {{ batch.rollback_summary.restored || 0 }} pulih &bull; {{ batch.rollback_summary.deleted_safe || 0 }} hapus &bull; {{ batch.rollback_summary.deactivated_preserve || 0 }} low-impact
                  </div>
                </td>
                <td class="utd utd-center">
                  <span v-if="batch.status === 'active'" class="um-status-pill is-active">Aktif</span>
                  <div v-else>
                    <span class="um-status-pill is-rolledback">Ditarik</span>
                    <div style="font-size:0.7rem; color:#64748b; margin-top:2px;">{{ formatDateTimeId(batch.rolled_back_at) }}</div>
                  </div>
                </td>
                <td class="utd utd-right">
                  <div class="um-table-actions">
                    <button type="button" class="btn-table-hist" @click="openBatchDetailModal(batch)">Perubahan</button>
                    <button
                      v-if="batch.has_file"
                      type="button"
                      class="btn-table-edit"
                      :disabled="downloadingBatchId === batch.id"
                      @click="downloadBatchFile(batch)"
                    >
                      {{ downloadingBatchId === batch.id ? '...' : 'Unduh' }}
                    </button>
                    <button
                      v-if="batch.status === 'active'"
                      type="button"
                      class="btn-table-del"
                      @click="openRollbackBatchModal(batch)"
                    >
                      Tarik Data
                    </button>
                  </div>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </template>
  </section>
</template>

<style scoped>
/* ─── Card Container ─── */
.section-card {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 16px;
  padding: 24px;
  box-shadow: 0 2px 10px rgba(15, 23, 42, 0.04);
}

/* ─── Header & Import Button ─── */
.section-header-wrap {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
  padding-bottom: 16px;
  margin-bottom: 16px;
  border-bottom: 1px solid #f1f5f9;
  flex-wrap: wrap;
}
.header-left {
  flex: 1;
  min-width: 240px;
  display: flex;
  flex-direction: column;
  gap: 10px;
}
.page-title {
  margin: 0;
  font-size: 1.32rem;
  font-weight: 800;
  color: #0f172a;
  letter-spacing: -0.01em;
}
.um-scope-tabs {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  background: #f1f5f9;
  padding: 4px;
  border-radius: 10px;
  border: 1px solid #e2e8f0;
  width: fit-content;
  flex-wrap: wrap;
}
.um-scope-tab {
  display: inline-flex;
  align-items: center;
  gap: 7px;
  padding: 6px 12px;
  border-radius: 7px;
  border: none;
  background: transparent;
  color: #475569;
  font-size: 0.82rem;
  font-weight: 600;
  cursor: pointer;
  transition: all 0.15s ease;
}
.um-scope-tab:hover {
  color: #0f172a;
  background: rgba(255, 255, 255, 0.55);
}
.um-scope-tab.active {
  background: #ffffff;
  color: #1d4ed8;
  box-shadow: 0 1px 4px rgba(15, 23, 42, 0.08);
}
.um-scope-tab.scope-support.active {
  color: #b45309;
}
.um-scope-count {
  font-size: 0.72rem;
  font-weight: 700;
  padding: 1px 6px;
  border-radius: 999px;
  background: #e2e8f0;
  color: #334155;
  font-variant-numeric: tabular-nums;
}
.um-scope-tab.active .um-scope-count {
  background: #dbeafe;
  color: #1d4ed8;
}
.um-scope-tab.scope-support.active .um-scope-count {
  background: #fef3c7;
  color: #b45309;
}
.um-support-notice {
  margin: -4px 0 14px;
  padding: 8px 12px;
  border-radius: 9px;
  background: #fffbeb;
  border: 1px solid #fde68a;
  color: #92400e;
  font-size: 0.8rem;
  font-weight: 500;
}
.header-right {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}
.btn-add-user {
  background: #ffffff;
  color: #1d4ed8;
  border: 1.5px solid #bfdbfe;
  border-radius: 10px;
  padding: 9px 15px;
  font-size: 0.85rem;
  font-weight: 600;
  cursor: pointer;
  display: inline-flex;
  align-items: center;
  gap: 6px;
  transition: all 0.15s ease;
  white-space: nowrap;
}
.btn-add-user:hover {
  background: #eff6ff;
  border-color: #60a5fa;
}
.btn-import-header {
  background: linear-gradient(135deg, #2563eb, #1d4ed8);
  color: #fff;
  border: none;
  border-radius: 10px;
  padding: 10px 18px;
  font-size: 0.86rem;
  font-weight: 600;
  cursor: pointer;
  display: inline-flex;
  align-items: center;
  gap: 8px;
  box-shadow: 0 4px 10px rgba(37, 99, 235, 0.22);
  transition: all 0.2s ease;
  white-space: nowrap;
}
.btn-import-header:hover:not(:disabled) {
  background: linear-gradient(135deg, #1d4ed8, #1e40af);
  transform: translateY(-1px);
  box-shadow: 0 6px 14px rgba(37, 99, 235, 0.3);
}
.btn-import-header:disabled {
  opacity: 0.7;
  cursor: not-allowed;
}

/* ─── Two-Row Structured Filter Toolbar ─── */
.user-toolbar-wrap {
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 12px;
  padding: 12px 14px;
  margin-bottom: 16px;
  display: flex;
  flex-direction: column;
  gap: 10px;
}
.user-toolbar-top {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
}
.user-search-box {
  position: relative;
  flex: 1 1 260px;
  min-width: 220px;
}
.user-search-input {
  width: 100%;
  height: 38px;
  margin: 0;
  padding: 0 32px 0 36px;
  border: 1.5px solid #e2e8f0;
  border-radius: 8px;
  font-size: 0.86rem;
  outline: none;
  background: #ffffff;
  color: #1e293b;
  box-sizing: border-box;
  transition: border-color 0.15s ease, box-shadow 0.15s ease;
}
.user-search-input:focus {
  border-color: #2563eb;
  box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.1);
}
.user-search-icon {
  position: absolute;
  left: 12px;
  top: 50%;
  transform: translateY(-50%);
  color: #94a3b8;
  pointer-events: none;
}
.search-clear-btn {
  position: absolute;
  right: 8px;
  top: 50%;
  transform: translateY(-50%);
  background: none;
  border: none;
  font-size: 1.15rem;
  color: #94a3b8;
  cursor: pointer;
  line-height: 1;
  padding: 2px 6px;
}
.search-clear-btn:hover {
  color: #475569;
}
.filter-pill-wrap {
  display: inline-flex;
  align-items: center;
  background: #ffffff;
  border: 1.5px solid #e2e8f0;
  border-radius: 8px;
  overflow: hidden;
  height: 38px;
  transition: border-color 0.15s ease, box-shadow 0.15s ease;
}
.layanan-filter-wrap {
  flex: 0 1 290px;
  max-width: 100%;
}
.filter-pill-wrap:focus-within {
  border-color: #2563eb;
  box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.1);
}
.filter-pill-label {
  padding: 0 11px;
  font-size: 0.75rem;
  font-weight: 700;
  color: #64748b;
  background: #f1f5f9;
  height: 100%;
  display: flex;
  align-items: center;
  border-right: 1px solid #e2e8f0;
  letter-spacing: 0.02em;
  user-select: none;
  white-space: nowrap;
  flex-shrink: 0;
}
.filter-pill-select {
  width: auto;
  min-width: 120px;
  max-width: 240px;
  flex: 1;
  margin: 0;
  padding: 0 10px;
  border: none;
  border-radius: 0;
  background: transparent;
  font-size: 0.84rem;
  color: #1e293b;
  font-weight: 500;
  height: 100%;
  outline: none;
  cursor: pointer;
  box-shadow: none;
}
.filter-pill-select:focus {
  box-shadow: none;
}
.user-toolbar-sub {
  display: flex;
  align-items: center;
  gap: 10px;
  margin-left: auto;
  white-space: nowrap;
}
.user-count-badge {
  font-size: 0.82rem;
  color: #64748b;
  white-space: nowrap;
}
.user-count-badge strong {
  color: #0f172a;
}
.user-count-muted {
  color: #94a3b8;
}
.user-perpage-select {
  width: auto;
  height: 38px;
  margin: 0;
  padding: 0 10px;
  border: 1.5px solid #e2e8f0;
  border-radius: 8px;
  font-size: 0.82rem;
  background: #ffffff;
  cursor: pointer;
  color: #334155;
  font-weight: 600;
  outline: none;
}
.user-perpage-select:focus {
  border-color: #2563eb;
}

/* ─── Role Filter Bar ─── */
.user-role-filter-bar {
  display: flex;
  align-items: center;
  gap: 10px;
  padding-top: 10px;
  border-top: 1px solid #e2e8f0;
  flex-wrap: wrap;
}
.role-filter-heading {
  font-size: 0.74rem;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.04em;
  color: #64748b;
  white-space: nowrap;
}
.role-pills-scroller {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
  flex: 1;
  min-width: 0;
}
.role-filter-pill {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  height: 31px;
  padding: 0 11px;
  border-radius: 999px;
  background: #ffffff;
  border: 1px solid #cbd5e1;
  color: #475569;
  font-size: 0.78rem;
  font-weight: 600;
  cursor: pointer;
  transition: all 0.15s ease;
  white-space: nowrap;
  user-select: none;
}
.role-filter-pill:hover {
  border-color: #94a3b8;
  background: #f1f5f9;
  color: #0f172a;
}
.role-pill-dot {
  width: 7px;
  height: 7px;
  border-radius: 50%;
  background: #94a3b8;
  flex-shrink: 0;
}
.role-filter-pill.pill-admin .role-pill-dot      { background: #ef4444; }
.role-filter-pill.pill-spv .role-pill-dot        { background: #a855f7; }
.role-filter-pill.pill-dc .role-pill-dot         { background: #4f46e5; }
.role-filter-pill.pill-management .role-pill-dot { background: #d97706; }
.role-filter-pill.pill-ts .role-pill-dot         { background: #2563eb; }
.role-filter-pill.pill-agent .role-pill-dot      { background: #10b981; }
.role-filter-pill.pill-noncso .role-pill-dot     { background: #0891b2; }
.role-filter-pill.pill-none .role-pill-dot       { background: #64748b; }

.role-pill-count {
  font-size: 0.71rem;
  font-weight: 700;
  padding: 1px 6px;
  border-radius: 999px;
  background: #f1f5f9;
  color: #475569;
  font-variant-numeric: tabular-nums;
}

.role-filter-pill.active {
  background: #2563eb;
  border-color: #2563eb;
  color: #ffffff;
  box-shadow: 0 2px 6px rgba(37, 99, 235, 0.25);
}
.role-filter-pill.active .role-pill-count {
  background: rgba(255, 255, 255, 0.22);
  color: #ffffff;
}
.role-filter-pill.pill-admin.active {
  background: #dc2626;
  border-color: #dc2626;
  box-shadow: 0 2px 6px rgba(220, 38, 38, 0.24);
}
.role-filter-pill.pill-spv.active {
  background: #9333ea;
  border-color: #9333ea;
  box-shadow: 0 2px 6px rgba(147, 51, 234, 0.24);
}
.role-filter-pill.pill-dc.active {
  background: #4338ca;
  border-color: #4338ca;
  box-shadow: 0 2px 6px rgba(67, 56, 202, 0.24);
}
.role-filter-pill.pill-management.active {
  background: #d97706;
  border-color: #d97706;
  box-shadow: 0 2px 6px rgba(217, 119, 6, 0.24);
}
.role-filter-pill.pill-ts.active {
  background: #2563eb;
  border-color: #2563eb;
  box-shadow: 0 2px 6px rgba(37, 99, 235, 0.24);
}
.role-filter-pill.pill-agent.active {
  background: #059669;
  border-color: #059669;
  box-shadow: 0 2px 6px rgba(5, 150, 105, 0.24);
}
.role-filter-pill.pill-noncso.active {
  background: #0e7490;
  border-color: #0e7490;
  box-shadow: 0 2px 6px rgba(14, 116, 144, 0.24);
}
.role-filter-pill.active .role-pill-dot {
  background: #ffffff;
}

.btn-reset-filter {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  height: 31px;
  padding: 0 11px;
  border-radius: 8px;
  border: 1px solid #fecaca;
  background: #fef2f2;
  color: #dc2626;
  font-size: 0.78rem;
  font-weight: 600;
  cursor: pointer;
  transition: all 0.15s ease;
  white-space: nowrap;
  margin-left: auto;
}
.btn-reset-filter:hover {
  background: #fee2e2;
  border-color: #f87171;
}
.btn-inline-reset {
  margin-left: 8px;
  padding: 5px 12px;
  border-radius: 7px;
  border: 1px solid #bfdbfe;
  background: #eff6ff;
  color: #2563eb;
  font-size: 0.8rem;
  font-weight: 600;
  cursor: pointer;
}
.btn-inline-reset:hover {
  background: #dbeafe;
}

/* ─── Desktop Table Frame & Alignment ─── */
.table-frame {
  border: 1px solid #e2e8f0;
  border-radius: 12px;
  overflow: hidden;
  background: #ffffff;
}
.table-scroll-container {
  width: 100%;
  overflow-x: auto;
}
.user-table {
  width: 100%;
  border-collapse: collapse;
  white-space: nowrap;
}
.user-table thead tr {
  background: #f8fafc;
}
.uth {
  text-align: left;
  border-bottom: 1.5px solid #e2e8f0;
  padding: 10px 9px;
  font-size: 0.72rem;
  text-transform: uppercase;
  letter-spacing: 0.04em;
  color: #475569;
  font-weight: 700;
  vertical-align: middle;
}
.uth-num {
  width: 34px;
  padding: 10px 6px;
  text-align: center;
  color: #94a3b8;
}
.uth-center {
  text-align: center;
}
.uth-right {
  text-align: right;
  width: 1%;
  white-space: nowrap;
}
.uth-sortable {
  cursor: pointer;
  user-select: none;
  transition: background 0.12s ease, color 0.12s ease;
}
.uth-sortable:hover {
  background: #f1f5f9;
  color: #0f172a;
}
.sort-indicator {
  display: inline-block;
  margin-left: 4px;
  opacity: 0.4;
  font-size: 0.78rem;
}
.sort-indicator.active {
  opacity: 1;
  color: #2563eb;
}

.user-row {
  transition: background 0.12s ease;
}
.user-row:hover td {
  background: #f8fafc !important;
}
.utd {
  padding: 10px 9px;
  border-bottom: 1px solid #f1f5f9;
  font-size: 0.84rem;
  color: #1e293b;
  vertical-align: middle;
}
.user-row:last-child .utd {
  border-bottom: none;
}
.utd-num {
  padding: 10px 6px;
  text-align: center;
  color: #94a3b8;
  font-size: 0.76rem;
  font-weight: 600;
  font-variant-numeric: tabular-nums;
}
.utd-name {
  font-weight: 600;
  color: #0f172a;
  white-space: normal;
  min-width: 145px;
  max-width: 210px;
  line-height: 1.3;
}
.user-name-cell {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 5px;
}
.self-badge {
  display: inline-block;
  padding: 1px 6px;
  border-radius: 5px;
  font-size: 0.68rem;
  font-weight: 700;
  background: #eff6ff;
  color: #2563eb;
  border: 1px solid #bfdbfe;
  text-transform: uppercase;
  letter-spacing: 0.03em;
}
.self-protected-label {
  display: inline-block;
  padding: 3px 9px;
  border-radius: 6px;
  font-size: 0.74rem;
  font-weight: 600;
  color: #64748b;
  background: #f1f5f9;
  border: 1px solid #e2e8f0;
}
.utd-center {
  text-align: center;
}
.utd-right {
  text-align: right;
}
.utd-empty {
  padding: 32px 16px;
  text-align: center;
  color: #64748b;
  font-size: 0.88rem;
}
.table-empty-state {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
  justify-content: center;
}
.muted-dash {
  color: #94a3b8;
}

.jk-badge {
  display: inline-block;
  min-width: 24px;
  text-align: center;
  padding: 2px 7px;
  border-radius: 6px;
  font-size: 0.72rem;
  font-weight: 700;
  letter-spacing: 0.02em;
}
.jk-badge.jk-m {
  background: #f0f9ff;
  color: #0369a1;
  border: 1px solid #bae6fd;
}
.jk-badge.jk-f {
  background: #fdf2f8;
  color: #be185d;
  border: 1px solid #fbcfe8;
}

.account-code-pill {
  display: inline-block;
  max-width: 138px;
  overflow: hidden;
  text-overflow: ellipsis;
  vertical-align: middle;
  background: #f1f5f9;
  padding: 2px 7px;
  border-radius: 6px;
  font-size: 0.76rem;
  color: #1d4ed8;
  font-weight: 600;
  border: 1px solid #e2e8f0;
}

/* ─── Role & Layanan Badges ─── */
.layanan-badge {
  display: inline-block;
  max-width: 215px;
  overflow: hidden;
  text-overflow: ellipsis;
  vertical-align: middle;
  padding: 3px 8px;
  border-radius: 6px;
  font-size: 0.74rem;
  font-weight: 600;
  white-space: nowrap;
}
.layanan-badge.badge-cso {
  background: #eff6ff;
  color: #1d4ed8;
  border: 1px solid #bfdbfe;
}
.layanan-badge.badge-ts {
  background: #f0fdf4;
  color: #15803d;
  border: 1px solid #bbf7d0;
}
.layanan-badge.badge-non-cso {
  background: #f8fafc;
  color: #475569;
  border: 1px solid #e2e8f0;
}
.layanan-badge.badge-other {
  background: #fdf4ff;
  color: #86198f;
  border: 1px solid #f5d0fe;
}

.role-chip {
  display: inline-block;
  padding: 2px 7px;
  border-radius: 6px;
  font-size: 0.69rem;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.03em;
  margin-right: 4px;
}
.role-chip:last-child {
  margin-right: 0;
}
.role-chip.admin { background: #fef2f2; color: #dc2626; border: 1px solid #fecaca; }
.role-chip.spv { background: #fdf4ff; color: #9333ea; border: 1px solid #f5d0fe; }
.role-chip.dc { background: #e0e7ff; color: #3730a3; border: 1px solid #c7d2fe; }
.role-chip.management { background: #fffbeb; color: #b45309; border: 1px solid #fde68a; }
.role-chip.ts { background: #eff6ff; color: #2563eb; border: 1px solid #bfdbfe; }
.role-chip.agent { background: #ecfdf5; color: #059669; border: 1px solid #a7f3d0; }
.role-chip.noncso { background: #ecfeff; color: #0e7490; border: 1px solid #a5f3fc; }
.role-chip.default { background: #f1f5f9; color: #475569; border: 1px solid #e2e8f0; }

.um-table-actions {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  justify-content: flex-end;
  white-space: nowrap;
}

.btn-table-del {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  background: #fff;
  border: 1px solid #fecaca;
  color: #dc2626;
  border-radius: 6px;
  padding: 4px 8px;
  cursor: pointer;
  font-size: 0.73rem;
  font-weight: 600;
  transition: all 0.15s ease;
}
.btn-table-del:hover:not(:disabled) {
  background: #dc2626;
  border-color: #dc2626;
  color: #fff;
}

/* ─── Pagination ─── */
.desktop-pagination-inner {
  display: flex;
  justify-content: space-between;
  align-items: center;
  width: 100%;
}
.mobile-pagination-inner {
  display: none;
}
.user-pagination-wrap {
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: 14px 4px 2px;
  flex-wrap: wrap;
  gap: 12px;
  margin-top: 6px;
}
.pagination-info-text {
  font-size: 0.82rem;
  color: #64748b;
}
.pagination-btn-group {
  display: flex;
  gap: 5px;
  align-items: center;
}
.pg-btn {
  min-width: 34px;
  height: 34px;
  padding: 0 10px;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  background: #fff;
  color: #334155;
  font-size: 0.84rem;
  font-weight: 600;
  cursor: pointer;
  transition: all 0.15s ease;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  user-select: none;
}
.pg-btn:hover:not(:disabled) { background: #eff6ff; border-color: #93c5fd; color: #2563eb; }
.pg-btn:disabled { opacity: 0.4; cursor: default; }
.pg-active { background: #2563eb !important; color: #fff !important; border-color: #2563eb !important; box-shadow: 0 2px 6px rgba(37, 99, 235, 0.3); }

/* ─── Modal & Modal Filters ─── */
.toast-enter-active { animation: slideIn 0.3s ease; }
.toast-leave-active { animation: slideIn 0.25s ease reverse; }
@keyframes slideIn {
  from { opacity: 0; transform: translateX(40px); }
  to   { opacity: 1; transform: translateX(0); }
}
@keyframes spin {
  from { transform: rotate(0deg); }
  to   { transform: rotate(360deg); }
}
.modal-overlay {
  position: fixed; inset: 0; background: rgba(0,0,0,0.45);
  display: flex; align-items: center; justify-content: center;
  z-index: 9000; padding: 20px; box-sizing: border-box;
}
.modal-box {
  background: white; border-radius: 16px;
  box-shadow: 0 25px 50px -12px rgba(0,0,0,0.25);
  width: 100%; max-width: 880px;
  display: flex; flex-direction: column;
  max-height: 90vh; overflow: hidden;
}
.modal-fade-enter-active { animation: modalIn 0.25s ease; }
.modal-fade-leave-active { animation: modalIn 0.2s ease reverse; }
@keyframes modalIn {
  from { opacity: 0; transform: scale(0.95) translateY(-20px); }
  to   { opacity: 1; transform: scale(1) translateY(0); }
}
.pth {
  text-align: left;
  padding: 10px 12px;
  font-size: 0.74rem;
  text-transform: uppercase;
  letter-spacing: 0.04em;
  color: #475569;
  font-weight: 700;
  border-bottom: 1.5px solid #e2e8f0;
}
.modal-filter-bar {
  padding: 10px 24px 12px;
  border-bottom: 1px solid #f1f5f9;
  display: flex;
  gap: 10px;
  flex-wrap: wrap;
  align-items: center;
}
.modal-search-wrap {
  position: relative;
  flex: 1;
  min-width: 220px;
}
.modal-search-svg {
  position: absolute;
  left: 11px;
  top: 50%;
  transform: translateY(-50%);
  color: #94a3b8;
  pointer-events: none;
}
.modal-search-input {
  width: 100%;
  height: 38px;
  margin: 0;
  padding: 0 30px 0 34px;
  border: 1.5px solid #e2e8f0;
  border-radius: 8px;
  font-size: 0.85rem;
  outline: none;
  box-sizing: border-box;
  background: #ffffff;
}
.modal-search-input:focus {
  border-color: #2563eb;
  box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.1);
}
.modal-filter-controls {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

/* ─── Mobile Cards List ─── */
.mobile-user-list {
  display: none;
}

@media (max-width: 768px) {
  .section-card {
    background: transparent !important;
    border: none !important;
    box-shadow: none !important;
    padding: 0 !important;
  }
  .section-header-wrap {
    margin-bottom: 12px;
    padding-bottom: 0;
    border-bottom: none;
    flex-direction: column;
    align-items: stretch;
    gap: 10px;
  }
  .page-title {
    display: none;
  }
  .um-scope-tabs {
    width: 100%;
    justify-content: space-between;
  }
  .um-scope-tab {
    flex: 1;
    justify-content: center;
    padding: 6px 8px;
    font-size: 0.78rem;
  }
  .header-right {
    width: 100%;
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 8px;
  }
  .btn-add-user,
  .btn-import-header {
    width: 100%;
    justify-content: center;
  }

  .user-toolbar-wrap {
    background: #ffffff;
    padding: 12px;
    gap: 10px;
  }
  .user-toolbar-top {
    flex-direction: column;
    align-items: stretch;
    gap: 8px;
  }
  .user-search-box {
    width: 100%;
    flex: none;
  }
  .layanan-filter-wrap {
    width: 100%;
    flex: none;
  }
  .filter-pill-select {
    max-width: none;
  }
  .user-toolbar-sub {
    justify-content: space-between;
    width: 100%;
    margin-left: 0;
    padding-top: 8px;
    border-top: 1px solid #f1f5f9;
  }

  .user-role-filter-bar {
    flex-direction: column;
    align-items: stretch;
    gap: 8px;
    padding-top: 10px;
  }
  .role-pills-scroller {
    flex-wrap: nowrap;
    overflow-x: auto;
    -webkit-overflow-scrolling: touch;
    scrollbar-width: none;
    padding-bottom: 2px;
  }
  .role-pills-scroller::-webkit-scrollbar {
    display: none;
  }
  .btn-reset-filter {
    width: 100%;
    justify-content: center;
    margin-left: 0;
  }

  .desktop-user-table {
    display: none !important;
  }
  .mobile-user-list {
    display: flex !important;
    flex-direction: column;
    gap: 10px;
    margin-bottom: 12px;
  }
  .mob-empty-box {
    background: #ffffff;
    border: 1px solid #e2e8f0;
    border-radius: 12px;
    padding: 32px 16px;
    text-align: center;
    color: #64748b;
    font-size: 0.88rem;
  }
  .mob-user-card {
    background: #ffffff;
    border-radius: 12px;
    border: 1px solid #e2e8f0;
    box-shadow: 0 2px 6px rgba(15, 23, 42, 0.03);
    padding: 12px 14px;
    display: flex;
    gap: 12px;
    align-items: flex-start;
  }
  .mob-user-avatar {
    width: 38px;
    height: 38px;
    border-radius: 50%;
    background: linear-gradient(135deg, #3b82f6, #1d4ed8);
    color: #fff;
    font-weight: 800;
    font-size: 1rem;
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
  }
  .mob-user-avatar.avatar-admin      { background: linear-gradient(135deg, #ef4444, #b91c1c); }
  .mob-user-avatar.avatar-spv        { background: linear-gradient(135deg, #a855f7, #7e22ce); }
  .mob-user-avatar.avatar-dc         { background: linear-gradient(135deg, #6366f1, #3730a3); }
  .mob-user-avatar.avatar-management { background: linear-gradient(135deg, #f59e0b, #b45309); }
  .mob-user-avatar.avatar-ts         { background: linear-gradient(135deg, #3b82f6, #1d4ed8); }
  .mob-user-avatar.avatar-agent      { background: linear-gradient(135deg, #10b981, #047857); }
  .mob-user-avatar.avatar-noncso     { background: linear-gradient(135deg, #06b6d4, #0e7490); }
  .mob-user-content {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 6px;
  }
  .mob-user-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 8px;
  }
  .mob-user-name {
    margin: 0;
    font-size: 0.92rem;
    font-weight: 700;
    color: #0f172a;
    line-height: 1.3;
    word-break: break-word;
  }
  .mob-icon-del {
    background: #fef2f2;
    border: 1px solid #fee2e2;
    color: #dc2626;
    border-radius: 8px;
    padding: 6px 8px;
    cursor: pointer;
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
  }
  .mob-icon-del:active {
    background: #fecaca;
  }
  .mob-user-meta-row {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 6px;
  }
  .mob-meta-account {
    font-family: monospace;
    font-size: 0.76rem;
    background: #f1f5f9;
    color: #2563eb;
    padding: 2px 6px;
    border-radius: 4px;
    font-weight: 600;
  }
  .mob-user-roles {
    margin-top: 2px;
  }

  .desktop-pagination-inner {
    display: none !important;
  }
  .mobile-pagination-inner {
    display: flex !important;
    align-items: center;
    justify-content: space-between;
    width: 100%;
    gap: 8px;
  }
  .user-pagination-wrap {
    background: #ffffff !important;
    border: 1px solid #e2e8f0 !important;
    border-radius: 14px !important;
    padding: 10px 14px !important;
    margin-top: 14px !important;
    margin-bottom: 24px !important;
    box-shadow: 0 2px 8px rgba(15, 23, 42, 0.05) !important;
  }
  .mob-pg-action-btn {
    display: flex;
    align-items: center;
    gap: 4px;
    padding: 8px 16px;
    background: #f8fafc;
    border: 1.5px solid #e2e8f0;
    border-radius: 10px;
    font-size: 0.85rem;
    font-weight: 700;
    color: #1e293b;
    cursor: pointer;
    transition: all 0.15s ease;
    user-select: none;
    -webkit-tap-highlight-color: transparent;
  }
  .mob-pg-action-btn:active:not(:disabled) {
    background: #2563eb;
    color: #ffffff;
    border-color: #2563eb;
    transform: scale(0.95);
  }
  .mob-pg-action-btn:disabled {
    opacity: 0.35;
    cursor: default;
    background: #f1f5f9;
  }
  .mob-pg-indicator {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 1px;
  }
  .mob-pg-current {
    font-size: 0.82rem;
    font-weight: 600;
    color: #0f172a;
  }
  .mob-pg-current strong {
    color: #2563eb;
    font-size: 0.95rem;
  }
  .mob-pg-total {
    font-size: 0.72rem;
    color: #64748b;
  }
}

.resign-user-badge {
  display: inline-block;
  padding: 2px 7px;
  border-radius: 99px;
  background: #fef2f2;
  color: #b91c1c;
  border: 1px solid #fecaca;
  font-size: 0.68rem;
  font-weight: 700;
}

.btn-table-hist {
  padding: 4px 8px;
  border-radius: 6px;
  border: 1px solid #cbd5e1;
  background: #f8fafc;
  color: #1e293b;
  font-size: 0.73rem;
  font-weight: 700;
  cursor: pointer;
}

.btn-table-hist:hover {
  background: #eff6ff;
  border-color: #93c5fd;
  color: #1d4ed8;
}

.btn-table-edit {
  padding: 4px 8px;
  border-radius: 6px;
  border: 1px solid #bfdbfe;
  background: #eff6ff;
  color: #1d4ed8;
  font-size: 0.73rem;
  font-weight: 700;
  cursor: pointer;
}
.btn-table-edit:hover {
  background: #dbeafe;
  border-color: #93c5fd;
}

.mob-icon-edit {
  padding: 5px 9px;
  border-radius: 7px;
  border: 1px solid #bfdbfe;
  background: #eff6ff;
  color: #1d4ed8;
  font-size: 0.74rem;
  font-weight: 700;
  cursor: pointer;
}

.support-acct-badge {
  display: inline-block;
  padding: 1px 6px;
  border-radius: 5px;
  font-size: 0.67rem;
  font-weight: 700;
  background: #fef3c7;
  color: #92400e;
  border: 1px solid #fde68a;
  text-transform: uppercase;
  letter-spacing: 0.02em;
}
.layanan-badge.badge-support-empty {
  background: #fffbeb;
  color: #92400e;
  border: 1px dashed #fcd34d;
  font-weight: 600;
}

.um-modal-type-switch {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 6px;
  background: #f1f5f9;
  padding: 4px;
  border-radius: 10px;
  border: 1px solid #e2e8f0;
}
.um-type-btn {
  padding: 8px 10px;
  border-radius: 7px;
  border: none;
  background: transparent;
  color: #475569;
  font-size: 0.8rem;
  font-weight: 600;
  cursor: pointer;
  transition: all 0.15s ease;
}
.um-type-btn.active {
  background: #ffffff;
  color: #1d4ed8;
  box-shadow: 0 1px 4px rgba(15, 23, 42, 0.08);
}
.um-type-btn.support-mode.active {
  color: #b45309;
}
.um-support-hint {
  font-size: 0.78rem;
  color: #92400e;
  background: #fffbeb;
  border: 1px solid #fde68a;
  border-radius: 8px;
  padding: 8px 11px;
}
.um-form-grid {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 12px;
}
.um-field {
  display: flex;
  flex-direction: column;
  gap: 5px;
}
.um-span-2 {
  grid-column: span 2;
}
.um-label {
  font-size: 0.77rem;
  font-weight: 700;
  color: #475569;
}
.um-input {
  width: 100%;
  height: 38px;
  padding: 0 11px;
  border: 1.5px solid #e2e8f0;
  border-radius: 8px;
  font-size: 0.85rem;
  color: #0f172a;
  background: #ffffff;
  box-sizing: border-box;
  outline: none;
}
.um-input:focus {
  border-color: #2563eb;
  box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.1);
}
.um-btn-cancel {
  background: #f1f5f9;
  color: #475569;
  border: none;
  border-radius: 8px;
  padding: 8px 16px;
  font-size: 0.84rem;
  font-weight: 600;
  cursor: pointer;
}
.um-btn-save {
  background: #2563eb;
  color: #ffffff;
  border: none;
  border-radius: 8px;
  padding: 8px 18px;
  font-size: 0.84rem;
  font-weight: 600;
  cursor: pointer;
}
.um-btn-save:disabled {
  opacity: 0.6;
  cursor: not-allowed;
}
@media (max-width: 640px) {
  .um-form-grid {
    grid-template-columns: 1fr;
  }
  .um-span-2 {
    grid-column: span 1;
  }
}

.btn-history-toggle {
  background: #f8fafc;
  color: #334155;
  border: 1.5px solid #cbd5e1;
  border-radius: 10px;
  padding: 9px 14px;
  font-size: 0.85rem;
  font-weight: 600;
  cursor: pointer;
  display: inline-flex;
  align-items: center;
  gap: 7px;
  transition: all 0.15s ease;
  white-space: nowrap;
}
.btn-history-toggle:hover,
.btn-history-toggle.active {
  background: #eff6ff;
  border-color: #3b82f6;
  color: #1d4ed8;
}
.um-hist-badge {
  background: #e2e8f0;
  color: #334155;
  font-size: 0.72rem;
  font-weight: 800;
  padding: 1px 7px;
  border-radius: 99px;
}
.btn-history-toggle.active .um-hist-badge {
  background: #2563eb;
  color: #ffffff;
}

.um-preview-period-bar {
  margin: 12px 24px 0;
  padding: 10px 14px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px;
}
.um-preview-period-group {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
}
.um-period-lbl {
  font-size: 0.78rem;
  font-weight: 700;
  color: #334155;
}
.um-period-select {
  height: 34px;
  padding: 0 10px;
  border: 1.5px solid #cbd5e1;
  border-radius: 8px;
  font-size: 0.82rem;
  font-weight: 600;
  color: #0f172a;
  background: #ffffff;
}
.um-preview-notes-group {
  flex: 1 1 220px;
}
.um-period-notes-input {
  width: 100%;
  height: 34px;
  padding: 0 11px;
  border: 1.5px solid #e2e8f0;
  border-radius: 8px;
  font-size: 0.82rem;
  background: #ffffff;
  box-sizing: border-box;
}

.um-hist-toolbar {
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 12px;
  padding: 12px 14px;
  margin-bottom: 14px;
}
.um-hist-toolbar-row {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
}

.um-stat-pill {
  font-size: 0.72rem;
  font-weight: 700;
  padding: 2px 7px;
  border-radius: 6px;
  background: #f1f5f9;
  color: #334155;
}
.um-stat-pill.is-green { background: #dcfce7; color: #166534; }
.um-stat-pill.is-blue { background: #e0f2fe; color: #0369a1; }
.um-stat-pill.is-red { background: #fef2f2; color: #b91c1c; }

.um-status-pill {
  display: inline-block;
  font-size: 0.72rem;
  font-weight: 800;
  padding: 3px 9px;
  border-radius: 99px;
}
.um-status-pill.is-active { background: #dcfce7; color: #166534; border: 1px solid #bbf7d0; }
.um-status-pill.is-rolledback { background: #fef2f2; color: #b91c1c; border: 1px solid #fecaca; }

.um-act-badge {
  display: inline-block;
  font-size: 0.71rem;
  font-weight: 700;
  padding: 2px 8px;
  border-radius: 99px;
  white-space: nowrap;
}
.um-act-badge.act-inserted { background: #dcfce7; color: #166534; }
.um-act-badge.act-mutated { background: #e0f2fe; color: #0369a1; }
.um-act-badge.act-updated { background: #fef3c7; color: #92400e; }
.um-act-badge.act-resigned { background: #fef2f2; color: #b91c1c; }
.um-act-badge.act-unchanged { background: #f1f5f9; color: #475569; }

.um-diff-list {
  display: flex;
  flex-direction: column;
  gap: 3px;
}
.um-diff-item {
  font-size: 0.78rem;
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
  align-items: center;
}
.um-diff-field { font-weight: 700; color: #334155; }
.um-diff-from { color: #64748b; text-decoration: line-through; }
.um-diff-arrow { color: #94a3b8; font-weight: 700; }
.um-diff-to { color: #0f172a; font-weight: 700; }

.um-rb-kpi-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 8px;
}
.um-rb-kpi {
  padding: 10px 12px;
  border-radius: 10px;
  border: 1px solid #e2e8f0;
  background: #f8fafc;
}
.um-rb-kpi.is-restore { background: #eff6ff; border-color: #bfdbfe; color: #1e40af; }
.um-rb-kpi.is-delete { background: #fef2f2; border-color: #fecaca; color: #b91c1c; }
.um-rb-kpi.is-lowimpact { background: #fffbeb; border-color: #fde68a; color: #92400e; }
.um-rb-kpi.is-skip { background: #f1f5f9; border-color: #cbd5e1; color: #475569; }
.um-rb-kpi-num { font-size: 1.25rem; font-weight: 800; line-height: 1.1; }
.um-rb-kpi-lbl { font-size: 0.72rem; font-weight: 600; margin-top: 3px; }

.um-rb-safe-banner {
  background: #fffbeb;
  border: 1px solid #fde68a;
  color: #78350f;
  padding: 10px 13px;
  border-radius: 9px;
  font-size: 0.8rem;
  line-height: 1.45;
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.um-rb-status {
  display: inline-block;
  font-size: 0.71rem;
  font-weight: 700;
  padding: 2px 7px;
  border-radius: 6px;
}
.um-rb-status.rb-restore,
.um-rb-status.rb-restored { background: #dbeafe; color: #1e40af; }
.um-rb-status.rb-delete_safe,
.um-rb-status.rb-deleted_safe { background: #fee2e2; color: #b91c1c; }
.um-rb-status.rb-deactivate_preserve_relations,
.um-rb-status.rb-deactivated_preserve_relations { background: #fef3c7; color: #92400e; }
.um-rb-status.rb-skip_superseded,
.um-rb-status.rb-skipped_superseded { background: #f1f5f9; color: #475569; }

.um-btn-outline {
  background: #ffffff;
  color: #1d4ed8;
  border: 1.5px solid #bfdbfe;
  border-radius: 8px;
  padding: 8px 14px;
  font-size: 0.83rem;
  font-weight: 600;
  cursor: pointer;
}
.um-btn-danger {
  background: #dc2626;
  color: #ffffff;
  border: none;
  border-radius: 8px;
  padding: 8px 16px;
  font-size: 0.83rem;
  font-weight: 700;
  cursor: pointer;
  white-space: nowrap;
}
.um-btn-danger:disabled {
  opacity: 0.6;
  cursor: not-allowed;
}
@media (max-width: 768px) {
  .um-rb-kpi-grid {
    grid-template-columns: 1fr 1fr;
  }
}
</style>
