<script setup>
import { ref, computed, watch, onMounted, provide } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useAuthStore } from './stores/auth';
import { useBmkgTime } from './composables/useBmkgTime';
import { useAgentBreakTimer } from './composables/useAgentBreakTimer';

const route = useRoute();
const router = useRouter();
const auth = useAuthStore();
const bmkgTime = useBmkgTime();
const breakTimer = useAgentBreakTimer();

const isFullscreenClock = computed(() => route.name === 'landing-clock' || route.name === 'clock');
const showNav = computed(() => route.name !== 'login' && !isFullscreenClock.value);
const showTopbarClock = computed(() => route.name !== 'agent-dashboard' && !isFullscreenClock.value);
const isDcOrAdmin = computed(() => auth.hasRole('DC') || auth.hasRole('SPV') || auth.hasRole('Admin'));
const hasReportPaDropdown = computed(() =>
  auth.hasRole('Admin') || auth.hasRole('Management') || auth.hasRole('SPV') || auth.hasRole('DC')
);
const openReportPaMenu = ref(false);

const REPORT_PA_SUBMENU = [
  { to: '/report-pa', label: 'Report PA' },
  { to: '/report-pa/all', label: 'Report All PA' },
  { to: '/report-pa/upload', label: 'Upload Data Tarikan' },
  { to: '/report-pa/alternative', label: 'Upload Alternatif' },
  { to: '/report-pa/settings', label: 'Setting PA' },
];

// Desktop sidebar & mobile drawer state
const sidebarCollapsed = ref(false);
const mobileDrawerOpen = ref(false);

provide('sidebarCollapsed', sidebarCollapsed);
provide('hasSidebarShell', showNav);

// Accordion state untuk 3 menu Digi DC (Monitoring Cuti, Approval & Validasi DC, History Naker)
const openDigiDcMenu = ref(true);
const openDcGroups = ref({
  monitoring: true,
  approval: true,
  history: true,
  report_pa: true,
});

const MONITORING_TABS = [
  { tab: 'sisa_cuti', label: 'Sisa Cuti Naker' },
  { tab: 'rekap_bulan', label: 'Rekap Bulanan' },
  { tab: 'input_request', label: 'Pengajuan req OFF/CUTI' },
  { tab: 'pengajuan_ctd', label: 'Pengajuan CTD' },
  { tab: 'cuti_settings', label: 'Setting Kuota & Rules' },
];

const APPROVAL_TABS = [
  { tab: 'approval_dc', label: 'Validasi & Approval DC' },
  { tab: 'jadwal_matriks', label: 'Jadwal Matriks & Request' },
  { tab: 'input_ctd', label: 'Validasi & Approval CTD' },
  { tab: 'upload_final', label: 'Jadwal Final' },
  { tab: 'upload_labul', label: 'Labul & Preview' },
];

const HISTORY_TABS = [
  { tab: 'history_mutasi', label: 'Perubahan & Mutasi' },
  { tab: 'history_resign', label: 'Naker Resign & Eliminasi' },
  { tab: 'history_jadwal', label: 'Riwayat Layanan & Jadwal' },
];

const DC_NAV_GROUPS = [
  { key: 'monitoring', title: '📊 Monitoring Cuti', breadcrumb: 'Monitoring Cuti', tabs: MONITORING_TABS },
  { key: 'approval', title: '✅ Approval & Validasi DC', breadcrumb: 'Approval & Validasi DC', tabs: APPROVAL_TABS },
  { key: 'history', title: '📜 History Naker', breadcrumb: 'History Naker', tabs: HISTORY_TABS },
];

const currentDcTab = computed(() => {
  if (route.path !== '/digi-dc') return '';
  const qTab = String(route.query.tab || '').trim();
  const validTabs = DC_NAV_GROUPS.flatMap(g => g.tabs.map(t => t.tab));
  return validTabs.includes(qTab) ? qTab : 'approval_dc';
});

function isDcGroupActive(grp) {
  return grp.tabs.some(t => t.tab === currentDcTab.value);
}

const bmkgTimeShort = computed(() => {
  return bmkgTime.showSecondsInTitle.value
    ? bmkgTime.timeString.value
    : bmkgTime.shortTimeString.value;
});

// Mulai jam BMKG dan sinkronisasi tanda waktu resmi
onMounted(() => {
  bmkgTime.startBmkgClock();
  bmkgTime.skipInitialTitlePhase();

  if (auth.isAuthenticated) {
    auth.fetchMe();
  }
});

// Update title tab browser: tampilkan langsung "Time : (waktu)" seketika
watch(
  [
    () => bmkgTime.timeString.value,
    () => bmkgTime.shortTimeString.value,
    () => bmkgTime.showSecondsInTitle.value,
    () => breakTimer.isRunning.value,
    () => breakTimer.titleSnippet.value
  ],
  () => {
    const timeDisplay = bmkgTime.showSecondsInTitle.value
      ? bmkgTime.timeString.value
      : bmkgTime.shortTimeString.value;

    if (breakTimer.isRunning.value && breakTimer.titleSnippet.value) {
      document.title = `${breakTimer.titleSnippet.value} • Time : ${timeDisplay} WIB`;
    } else {
      document.title = `Time : ${timeDisplay} WIB`;
    }
  },
  { immediate: true }
);

// Auto-expand submenu sesuai route / query aktif & tutup drawer mobile saat pindah halaman
watch(
  () => route.fullPath,
  () => {
    mobileDrawerOpen.value = false;
    if (route.path === '/digi-dc') {
      openDigiDcMenu.value = true;
      const activeGroup = DC_NAV_GROUPS.find(g => isDcGroupActive(g));
      if (activeGroup) {
        openDcGroups.value[activeGroup.key] = true;
      }
    }
    if (route.path.startsWith('/report-pa')) {
      openReportPaMenu.value = true;
      if (isDcOrAdmin.value) {
        openDigiDcMenu.value = true;
        openDcGroups.value.report_pa = true;
      }
    }
  },
  { immediate: true }
);

const navItems = computed(() => {
  if (auth.hasRole('Admin') || auth.hasRole('SPV')) return [
    { to: '/dashboard', label: 'Dashboard Analitik', mobileLabel: 'Dashboard', icon: 'dashboard', sectionLabel: 'DASHBOARD' },
    { to: '/digi-dc',   label: 'Digi DC',            mobileLabel: 'Digi DC',   icon: 'monitor', hasSubmenu: true, sectionLabel: 'MODUL CUTI & JADWAL' },
    { to: '/gangguan',  label: 'Gangguan',           mobileLabel: 'Gangguan',  icon: 'gangguan', sectionLabel: 'OPERASIONAL' },
    { to: '/gangguan/create', label: 'Input Gangguan', mobileLabel: 'Tambah', icon: 'create', isPrimary: true },
    { to: '/settings',  label: 'Settings',           mobileLabel: 'Settings',  icon: 'settings'  },
  ];
  if (auth.hasRole('DC')) return [
    { to: '/digi-dc',   label: 'Digi DC',            mobileLabel: 'Digi DC',   icon: 'monitor', hasSubmenu: true, sectionLabel: 'MODUL CUTI & JADWAL' },
    { to: '/dashboard', label: 'Dashboard Analitik', mobileLabel: 'Dashboard', icon: 'dashboard', sectionLabel: 'DASHBOARD' },
    { to: '/gangguan',  label: 'Gangguan',           mobileLabel: 'Gangguan',  icon: 'gangguan', sectionLabel: 'OPERASIONAL' },
    { to: '/gangguan/create', label: 'Input Gangguan', mobileLabel: 'Tambah', icon: 'create', isPrimary: true },
  ];
  if (auth.hasRole('TS')) return [
    { key: 'dashboard', to: '/dashboard', label: 'Dashboard Analitik', mobileLabel: 'Dashboard', icon: 'dashboard', sectionLabel: 'DASHBOARD' },
    { key: 'cuti-off',  to: '/digi-dc', tab: 'input_request', label: 'Cuti & OFF', mobileLabel: 'Cuti', icon: 'calendar', sectionLabel: 'CUTI & JADWAL' },
    { key: 'cuti-ctd',  to: { path: '/digi-dc', query: { tab: 'input_ctd' } }, tab: 'input_ctd', label: 'Pengajuan CTD', icon: 'ctd', desktopOnly: true },
    { key: 'gangguan',  to: '/gangguan',  label: 'Gangguan',           mobileLabel: 'Gangguan',  icon: 'gangguan', sectionLabel: 'OPERASIONAL'  },
    { key: 'create',    to: '/gangguan/create', label: 'Input Gangguan', mobileLabel: 'Tambah', icon: 'create', isPrimary: true },
    { key: 'profil-ts', to: '/profil-ts', label: 'Digi TS',            mobileLabel: 'Digi TS',   icon: 'profil'    },
    { key: 'report-pa', to: '/report-pa', label: 'Report PA',          mobileLabel: 'Report PA', icon: 'report', sectionLabel: 'REPORTING' },
  ];
  if (auth.hasRole('Agent') || auth.hasRole('Management') || auth.hasRole('Non-CSO')) {
    const isAgent = auth.hasRole('Agent');
    const items = [
      { key: 'agent-dash', to: '/agent-dashboard', label: isAgent ? 'Dashboard Agent' : 'Dashboard', mobileLabel: 'Dashboard', icon: 'dashboard', sectionLabel: 'DASHBOARD' },
      { key: 'cuti-off',   to: '/digi-dc', tab: 'input_request', label: 'Cuti & OFF', mobileLabel: 'Cuti', icon: 'calendar', sectionLabel: 'LAYANAN & CUTI' },
      { key: 'cuti-ctd',   to: { path: '/digi-dc', query: { tab: 'input_ctd' } }, tab: 'input_ctd', label: 'Pengajuan CTD', icon: 'ctd', desktopOnly: true },
    ];
    if (isAgent) {
      items.push({ key: 'create', to: '/gangguan/create', label: 'Tambah Gangguan', mobileLabel: 'Tambah', icon: 'create', isPrimary: true });
    }
    items.push(
      { key: 'templates', to: '/agent/templates', label: 'Template',      mobileLabel: 'Template',   icon: 'template' },
      { key: 'shortcuts', to: '/agent/shortcuts', label: 'Link Eskalasi', mobileLabel: 'Link Cepat', icon: 'link' },
      { key: 'report-pa', to: '/report-pa',       label: 'Report PA',     mobileLabel: 'Report PA',  icon: 'report', hasReportPaSubmenu: auth.hasRole('Management'), sectionLabel: 'REPORTING' },
    );
    return items;
  }
  return [];
});

const mobileNavItems = computed(() => navItems.value.filter(item => !item.desktopOnly));

function isNakerTabActive(tabKey) {
  if (route.path !== '/digi-dc' || isDcOrAdmin.value) return false;
  const qTab = String(route.query.tab || '').trim();
  const active = qTab === 'input_ctd' ? 'input_ctd' : 'input_request';
  return active === tabKey;
}

const roleLabel = computed(() => auth.primaryRole);
const displayRoleLabel = computed(() => auth.displayRoleLabel);

const pageBreadcrumb = computed(() => {
  if (route.path === '/digi-dc') {
    if (!isDcOrAdmin.value) {
      return String(route.query.tab || '').trim() === 'input_ctd'
        ? 'Cuti & OFF  /  Pengajuan CTD'
        : 'Cuti & OFF';
    }
    for (const grp of DC_NAV_GROUPS) {
      const matched = grp.tabs.find(t => t.tab === currentDcTab.value);
      if (matched) return `Digi DC  /  ${grp.breadcrumb}  /  ${matched.label}`;
    }
    return 'Digi DC';
  }
  if (route.path === '/dashboard' || route.path === '/agent-dashboard') return 'Dashboard';
  if (route.path === '/gangguan') return 'Data Gangguan';
  if (route.path === '/gangguan/create') return 'Input Gangguan';
  if (route.path === '/profil-ts') return 'Digi TS';
  if (route.path === '/settings') return 'Settings';
  if (route.path === '/agent/templates') return 'Template Operasional';
  if (route.path === '/agent/shortcuts') return 'Link Eskalasi';
  if (route.path === '/report-pa') return 'Reporting  /  Report PA';
  if (route.path === '/report-pa/all') return 'Reporting  /  Report PA  /  Report All PA';
  if (route.path === '/report-pa/upload') return 'Reporting  /  Report PA  /  Upload Data Tarikan';
  if (route.path === '/report-pa/alternative') return 'Reporting  /  Report PA  /  Upload Alternatif';
  if (route.path === '/report-pa/settings') return 'Reporting  /  Report PA  /  Setting PA';
  return 'WORKHUB';
});

function toggleSidebar() {
  if (window.innerWidth <= 960) {
    mobileDrawerOpen.value = !mobileDrawerOpen.value;
  } else {
    sidebarCollapsed.value = !sidebarCollapsed.value;
  }
}

function goDcTab(tabKey) {
  router.push({ path: '/digi-dc', query: { tab: tabKey } });
  mobileDrawerOpen.value = false;
}

function handleDigiDcParentClick() {
  openDigiDcMenu.value = !openDigiDcMenu.value;
  if (route.path !== '/digi-dc') {
    router.push({ path: '/digi-dc', query: { tab: 'approval_dc' } });
  }
}

function handleReportPaParentClick() {
  openReportPaMenu.value = !openReportPaMenu.value;
  if (!route.path.startsWith('/report-pa')) {
    router.push('/report-pa');
  }
}

function goReportPaPath(path) {
  router.push(path);
  mobileDrawerOpen.value = false;
}
</script>

<template>
  <div
    class="app-layout"
    :class="{
      'has-sidebar-shell': showNav,
      'sidebar-is-collapsed': showNav && sidebarCollapsed
    }"
  >
    <!-- Backdrop Mobile Drawer -->
    <div
      v-if="showNav && mobileDrawerOpen"
      class="sb-mobile-backdrop"
      @click="mobileDrawerOpen = false"
    ></div>

    <!-- ── LEFT SIDEBAR (Referensi Tata Letak SIP: Kiri Menu & Sub-Menu) ── -->
    <aside
      v-if="showNav"
      class="app-sidebar"
      :class="{
        'is-collapsed': sidebarCollapsed,
        'is-mobile-open': mobileDrawerOpen
      }"
    >
      <!-- Brand Header -->
      <div class="sb-brand">
        <img
          :src="'/logo.png'"
          alt="Logo"
          class="sb-logo"
          @error="$event.target.style.display='none'; $event.target.nextElementSibling.style.display='flex';"
        />
        <div class="sb-logo-fallback">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M12 2L2 7l10 5 10-5-10-5z"/><path d="M2 17l10 5 10-5"/><path d="M2 12l10 5 10-5"/>
          </svg>
        </div>
        <div class="sb-brand-text">
          <strong class="sb-brand-title">WORKHUB</strong>
          <span class="sb-brand-sub">ICONNET Contact Center Platform</span>
        </div>
        <button
          type="button"
          class="sb-mobile-close"
          @click="mobileDrawerOpen = false"
          title="Tutup Menu"
        >
          &times;
        </button>
      </div>

      <!-- Profil User (Hanya tampil di Sidebar pada Desktop) -->
      <div v-if="auth.isAuthenticated" class="sb-user-panel">
        <div class="sb-user-card">
          <div class="sb-avatar">
            {{ (auth.user?.name || 'U').slice(0, 2).toUpperCase() }}
          </div>
          <div class="sb-user-info">
            <div class="sb-user-name" :title="auth.user?.name">{{ auth.user?.name }}</div>
            <div class="sb-user-role" :title="displayRoleLabel">
              {{ displayRoleLabel }}
            </div>
          </div>
        </div>
      </div>

      <!-- Menu & Accordion Sub-Menu -->
      <nav v-if="navItems.length" class="sb-nav">
        <template v-for="(item, navIdx) in navItems" :key="item.key || item.to">
          <div
            v-if="item.sectionLabel"
            class="sb-menu-section-head"
            :class="{ 'has-top-rule': navIdx > 0 }"
          >
            <span class="sb-menu-section-text">{{ item.sectionLabel }}</span>
          </div>

          <!-- Digi DC dengan Sub-Menu Monitoring Cuti & Approval & Validasi DC -->
          <div
            v-if="item.hasSubmenu && isDcOrAdmin"
            class="sb-accordion"
            :class="{ 'is-expanded': openDigiDcMenu }"
          >
            <button
              type="button"
              class="sb-item sb-parent-btn"
              :class="{ 'is-active': route.path === '/digi-dc' || route.path.startsWith('/report-pa') }"
              @click="handleDigiDcParentClick"
            >
              <span class="sb-item-left">
                <svg class="sb-svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                  <rect x="2" y="3" width="20" height="14" rx="2" ry="2"></rect>
                  <line x1="8" y1="21" x2="16" y2="21"></line>
                  <line x1="12" y1="17" x2="12" y2="21"></line>
                </svg>
                <span>{{ item.label }}</span>
              </span>
              <svg
                class="sb-chevron"
                :class="{ 'is-open': openDigiDcMenu }"
                width="15"
                height="15"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2.2"
              >
                <polyline points="15 18 9 12 15 6"></polyline>
              </svg>
            </button>

            <div v-show="openDigiDcMenu" class="sb-submenu-tree">
              <div
                v-for="(grp, idx) in DC_NAV_GROUPS"
                :key="grp.key"
                class="sb-subgroup"
                :class="{ 'sb-subgroup-divided': idx > 0 }"
              >
                <button
                  type="button"
                  class="sb-subgroup-btn"
                  :class="{ 'is-group-active': isDcGroupActive(grp) }"
                  @click="openDcGroups[grp.key] = !openDcGroups[grp.key]"
                >
                  <span>{{ grp.title }}</span>
                  <svg
                    class="sb-chevron-sm"
                    :class="{ 'is-open': openDcGroups[grp.key] }"
                    width="13"
                    height="13"
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="2.2"
                  >
                    <polyline points="15 18 9 12 15 6"></polyline>
                  </svg>
                </button>

                <div v-show="openDcGroups[grp.key]" class="sb-leaf-list">
                  <button
                    v-for="sub in grp.tabs"
                    :key="sub.tab"
                    type="button"
                    class="sb-leaf-btn"
                    :class="{ 'is-leaf-active': currentDcTab === sub.tab }"
                    @click="goDcTab(sub.tab)"
                  >
                    <span class="sb-leaf-dot"></span>
                    <span>{{ sub.label }}</span>
                  </button>
                </div>
              </div>

              <!-- Report PA di dalam sub Digi DC (di bawah History Naker) -->
              <div class="sb-subgroup sb-subgroup-divided">
                <button
                  type="button"
                  class="sb-subgroup-btn"
                  :class="{ 'is-group-active': route.path.startsWith('/report-pa') }"
                  @click="openDcGroups.report_pa = !openDcGroups.report_pa"
                >
                  <span>📈 Report PA</span>
                  <svg
                    class="sb-chevron-sm"
                    :class="{ 'is-open': openDcGroups.report_pa }"
                    width="13"
                    height="13"
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="2.2"
                  >
                    <polyline points="15 18 9 12 15 6"></polyline>
                  </svg>
                </button>

                <div v-show="openDcGroups.report_pa" class="sb-leaf-list">
                  <button
                    v-for="sub in REPORT_PA_SUBMENU"
                    :key="sub.to"
                    type="button"
                    class="sb-leaf-btn"
                    :class="{ 'is-leaf-active': route.path === sub.to }"
                    @click="goReportPaPath(sub.to)"
                  >
                    <span class="sb-leaf-dot"></span>
                    <span>{{ sub.label }}</span>
                  </button>
                </div>
              </div>
            </div>
          </div>

          <!-- Report PA dengan Dropdown Sub-Menu (khusus Admin, SPV, DC, Management) -->
          <div
            v-else-if="item.hasReportPaSubmenu && hasReportPaDropdown"
            class="sb-accordion"
            :class="{ 'is-expanded': openReportPaMenu }"
          >
            <button
              type="button"
              class="sb-item sb-parent-btn"
              :class="{ 'is-active': route.path.startsWith('/report-pa') }"
              @click="handleReportPaParentClick"
            >
              <span class="sb-item-left">
                <svg class="sb-svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                  <line x1="18" y1="20" x2="18" y2="10"></line><line x1="12" y1="20" x2="12" y2="4"></line><line x1="6" y1="20" x2="6" y2="14"></line>
                </svg>
                <span>{{ item.label }}</span>
              </span>
              <svg
                class="sb-chevron"
                :class="{ 'is-open': openReportPaMenu }"
                width="15"
                height="15"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2.2"
              >
                <polyline points="15 18 9 12 15 6"></polyline>
              </svg>
            </button>

            <div v-show="openReportPaMenu" class="sb-submenu-tree">
              <div class="sb-leaf-list">
                <button
                  v-for="sub in REPORT_PA_SUBMENU"
                  :key="sub.to"
                  type="button"
                  class="sb-leaf-btn"
                  :class="{ 'is-leaf-active': route.path === sub.to }"
                  @click="goReportPaPath(sub.to)"
                >
                  <span class="sb-leaf-dot"></span>
                  <span>{{ sub.label }}</span>
                </button>
              </div>
            </div>
          </div>

          <!-- Tab Naker (Cuti & OFF / Pengajuan CTD) -->
          <button
            v-else-if="item.tab"
            type="button"
            class="sb-item sb-nav-btn"
            :class="{ 'router-link-active': isNakerTabActive(item.tab) }"
            @click="goDcTab(item.tab)"
          >
            <span class="sb-item-left">
              <svg v-if="item.icon === 'ctd'" class="sb-svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <circle cx="12" cy="12" r="10"></circle><line x1="12" y1="8" x2="12" y2="12"></line><line x1="12" y1="16" x2="12.01" y2="16"></line>
              </svg>
              <svg v-else class="sb-svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line>
              </svg>
              <span>{{ item.label }}</span>
            </span>
          </button>

          <!-- Link Menu Standar -->
          <RouterLink v-else :to="item.to" class="sb-item">
            <span class="sb-item-left">
              <svg v-if="item.icon === 'dashboard'" class="sb-svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <rect x="3" y="3" width="7" height="9"></rect><rect x="14" y="3" width="7" height="5"></rect><rect x="14" y="12" width="7" height="9"></rect><rect x="3" y="16" width="7" height="5"></rect>
              </svg>
              <svg v-else-if="item.icon === 'calendar'" class="sb-svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line>
              </svg>
              <svg v-else-if="item.icon === 'gangguan' || item.icon === 'template'" class="sb-svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="16" y1="13" x2="8" y2="13"></line><line x1="16" y1="17" x2="8" y2="17"></line>
              </svg>
              <svg v-else-if="item.icon === 'create'" class="sb-svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <circle cx="12" cy="12" r="10"></circle><line x1="12" y1="8" x2="12" y2="16"></line><line x1="8" y1="12" x2="16" y2="12"></line>
              </svg>
              <svg v-else-if="item.icon === 'profil'" class="sb-svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path><circle cx="12" cy="7" r="4"></circle>
              </svg>
              <svg v-else-if="item.icon === 'link'" class="sb-svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"></path><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"></path>
              </svg>
              <svg v-else-if="item.icon === 'report'" class="sb-svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <line x1="18" y1="20" x2="18" y2="10"></line><line x1="12" y1="20" x2="12" y2="4"></line><line x1="6" y1="20" x2="6" y2="14"></line>
              </svg>
              <svg v-else class="sb-svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <circle cx="12" cy="12" r="3"></circle><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9c.26.604.852.997 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"></path>
              </svg>
              <span>{{ item.label }}</span>
            </span>
          </RouterLink>
        </template>

        <button v-if="auth.isAuthenticated" type="button" class="sb-item sb-logout-item" @click="auth.logout()">
          <span class="sb-item-left">
            <svg class="sb-svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"></path>
              <polyline points="16 17 21 12 16 7"></polyline>
              <line x1="21" y1="12" x2="9" y2="12"></line>
            </svg>
            <span>Logout</span>
          </span>
        </button>
      </nav>
    </aside>

    <!-- ── RIGHT SHELL: TOP UTILITY BAR + MOCKUP WORKSPACE ── -->
    <div class="app-main-shell">
      <header v-if="showNav" class="top-bar">
        <div class="shell-topbar-inner">
          <div class="topbar-left">
            <button
              type="button"
              class="btn-hamburger"
              @click="toggleSidebar"
              title="Tampilkan / Sembunyikan Menu Samping"
            >
              <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round">
                <line x1="3" y1="6" x2="21" y2="6"></line>
                <line x1="3" y1="12" x2="21" y2="12"></line>
                <line x1="3" y1="18" x2="21" y2="18"></line>
              </svg>
            </button>
            <div class="topbar-breadcrumb">
              <span class="bc-home">{{ pageBreadcrumb }}</span>
            </div>
          </div>

          <div v-if="auth.isAuthenticated" class="header-actions">
            <span v-if="showTopbarClock" class="topbar-time-chip" title="Jam Resmi BMKG WIB">
              <span class="clock-dot"></span>
              <span>{{ bmkgTimeShort || '00:00' }} WIB</span>
            </span>
            <button class="btn-logout mobile-only-logout" @click="auth.logout()" title="Keluar dari akun">
              <svg class="logout-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"></path>
                <polyline points="16 17 21 12 16 7"></polyline>
                <line x1="21" y1="12" x2="9" y2="12"></line>
              </svg>
              <span class="logout-text">Logout</span>
            </button>
          </div>
        </div>
      </header>

      <!-- Content Workspace (Mockup sebelah kanan) -->
      <main :class="['main-content', { 'shell-workspace': !isFullscreenClock, 'main-fullscreen': isFullscreenClock }]">
        <RouterView />
      </main>

      <footer v-if="showNav" class="app-footer">
        ICONNET Contact Center Platform &mdash; WORKHUB
      </footer>
    </div>

    <!-- ── Mobile Bottom Navigation Bar (Native App Style) ── -->
    <nav v-if="showNav && mobileNavItems.length" class="mobile-bottom-nav">
      <RouterLink
        v-for="item in mobileNavItems"
        :key="item.key || item.to"
        :to="item.to"
        class="mobile-nav-item"
      >
        <svg v-if="item.icon === 'dashboard'" class="nav-svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <rect x="3" y="3" width="7" height="9"></rect>
          <rect x="14" y="3" width="7" height="5"></rect>
          <rect x="14" y="12" width="7" height="9"></rect>
          <rect x="3" y="16" width="7" height="5"></rect>
        </svg>

        <svg v-else-if="item.icon === 'monitor' || item.icon === 'dc'" class="nav-svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <rect x="2" y="3" width="20" height="14" rx="2" ry="2"></rect>
          <line x1="8" y1="21" x2="16" y2="21"></line>
          <line x1="12" y1="17" x2="12" y2="21"></line>
        </svg>

        <svg v-else-if="item.icon === 'calendar'" class="nav-svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect>
          <line x1="16" y1="2" x2="16" y2="6"></line>
          <line x1="8" y1="2" x2="8" y2="6"></line>
          <line x1="3" y1="10" x2="21" y2="10"></line>
        </svg>

        <svg v-else-if="item.icon === 'gangguan'" class="nav-svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
          <polyline points="14 2 14 8 20 8"></polyline>
          <line x1="16" y1="13" x2="8" y2="13"></line>
          <line x1="16" y1="17" x2="8" y2="17"></line>
          <polyline points="10 9 9 9 8 9"></polyline>
        </svg>

        <svg v-else-if="item.icon === 'create'" class="nav-svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <circle cx="12" cy="12" r="10"></circle>
          <line x1="12" y1="8" x2="12" y2="16"></line>
          <line x1="8" y1="12" x2="16" y2="12"></line>
        </svg>

        <svg v-else-if="item.icon === 'profil'" class="nav-svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path>
          <circle cx="12" cy="7" r="4"></circle>
        </svg>

        <svg v-else-if="item.icon === 'settings'" class="nav-svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <circle cx="12" cy="12" r="3"></circle>
          <path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"></path>
        </svg>

        <svg v-else-if="item.icon === 'template'" class="nav-svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
          <polyline points="14 2 14 8 20 8"></polyline>
          <line x1="16" y1="13" x2="8" y2="13"></line>
          <line x1="16" y1="17" x2="8" y2="17"></line>
          <polyline points="10 9 9 9 8 9"></polyline>
        </svg>

        <svg v-else-if="item.icon === 'link'" class="nav-svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"></path>
          <path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"></path>
        </svg>

        <svg v-else-if="item.icon === 'report'" class="nav-svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <line x1="18" y1="20" x2="18" y2="10"></line>
          <line x1="12" y1="20" x2="12" y2="4"></line>
          <line x1="6" y1="20" x2="6" y2="14"></line>
        </svg>

        <span class="mobile-nav-label">{{ item.mobileLabel || item.label }}</span>
      </RouterLink>
    </nav>
  </div>
</template>

<style scoped>
.app-layout {
  display: flex;
  flex-direction: column;
  min-height: 100vh;
}

.app-layout.has-sidebar-shell {
  flex-direction: row;
  align-items: stretch;
}

/* ─── LEFT SIDEBAR (SIP-Inspired Dark Slate Shell) ─── */
.app-sidebar {
  width: 264px;
  flex-shrink: 0;
  background: linear-gradient(180deg, #1e293b 0%, #0f172a 100%);
  color: #e2e8f0;
  display: flex;
  flex-direction: column;
  position: sticky;
  top: 0;
  height: 100vh;
  overflow-y: auto;
  overflow-x: hidden;
  border-right: 1px solid rgba(255, 255, 255, 0.08);
  z-index: 60;
  transition: width 0.2s ease, opacity 0.2s ease;
}

.app-sidebar.is-collapsed {
  width: 0;
  min-width: 0;
  border-right: none;
  opacity: 0;
  pointer-events: none;
}

.sb-brand {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 15px 16px;
  border-bottom: 1px solid rgba(255, 255, 255, 0.08);
  background: rgba(15, 23, 42, 0.35);
}

.sb-logo {
  width: 34px;
  height: 34px;
  object-fit: contain;
  background: #ffffff;
  border-radius: 8px;
  padding: 2px;
  flex-shrink: 0;
}

.sb-logo-fallback {
  width: 34px;
  height: 34px;
  border-radius: 9px;
  background: #2563eb;
  display: none;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}

.sb-brand-text {
  display: flex;
  flex-direction: column;
  min-width: 0;
}

.sb-brand-title {
  font-size: 0.98rem;
  font-weight: 800;
  color: #ffffff;
  line-height: 1.2;
}

.sb-brand-sub {
  font-size: 0.67rem;
  line-height: 1.25;
  color: #94a3b8;
}

.sb-mobile-close {
  display: none;
  margin-left: auto;
  background: transparent;
  color: #cbd5e1;
  border: none;
  font-size: 1.5rem;
  padding: 0 6px;
}

.sb-user-panel {
  padding: 12px 14px;
  border-bottom: 1px solid rgba(255, 255, 255, 0.08);
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.sb-clock-pill {
  display: inline-flex;
  align-items: center;
  gap: 7px;
  background: rgba(16, 185, 129, 0.14);
  border: 1px solid rgba(16, 185, 129, 0.28);
  color: #6ee7b7;
  font-size: 0.76rem;
  font-weight: 700;
  padding: 5px 10px;
  border-radius: 8px;
  width: fit-content;
}

.clock-dot {
  width: 7px;
  height: 7px;
  border-radius: 50%;
  background: #10b981;
}

.sb-user-card {
  display: flex;
  align-items: center;
  gap: 10px;
}

.sb-avatar {
  width: 34px;
  height: 34px;
  border-radius: 10px;
  background: rgba(59, 130, 246, 0.25);
  border: 1px solid rgba(96, 165, 250, 0.4);
  color: #bfdbfe;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 0.78rem;
  font-weight: 800;
  flex-shrink: 0;
}

.sb-user-info {
  min-width: 0;
  flex: 1;
}

.sb-user-name {
  font-size: 0.82rem;
  font-weight: 700;
  color: #f8fafc;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.sb-user-role {
  font-size: 0.71rem;
  color: #94a3b8;
  line-height: 1.3;
  word-break: break-word;
}

.sb-nav {
  padding: 10px 10px 24px;
  display: flex;
  flex-direction: column;
  gap: 3px;
  flex: 1;
}

.sb-menu-section-head {
  padding: 4px 10px 2px;
  margin-top: 2px;
}
.sb-menu-section-head.has-top-rule {
  margin-top: 10px;
  padding-top: 10px;
  border-top: 1px solid rgba(148, 163, 184, 0.2);
}
.sb-menu-section-text {
  display: block;
  font-size: 0.64rem;
  font-weight: 800;
  letter-spacing: 0.09em;
  text-transform: uppercase;
  color: #64748b;
}

.sb-item {
  width: 100%;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  padding: 10px 12px;
  border-radius: 9px;
  color: #cbd5e1;
  background: transparent;
  border: none;
  font-size: 0.85rem;
  font-weight: 600;
  text-align: left;
  text-decoration: none;
  cursor: pointer;
  transition: background 0.15s ease, color 0.15s ease;
}

.sb-item:hover {
  background: rgba(255, 255, 255, 0.08);
  color: #ffffff;
}

.sb-item.router-link-active,
.sb-item.is-active {
  background: #2563eb;
  color: #ffffff;
  font-weight: 700;
  box-shadow: 0 2px 8px rgba(37, 99, 235, 0.35);
}

.sb-item-left {
  display: flex;
  align-items: center;
  gap: 10px;
  min-width: 0;
}

.sb-svg {
  flex-shrink: 0;
}

.sb-chevron,
.sb-chevron-sm {
  flex-shrink: 0;
  transition: transform 0.16s ease;
}

.sb-chevron.is-open,
.sb-chevron-sm.is-open {
  transform: rotate(-90deg);
}

.sb-accordion {
  display: flex;
  flex-direction: column;
  gap: 4px;
  border-radius: 11px;
  transition: background 0.15s ease;
}
.sb-accordion.is-expanded {
  background: rgba(15, 23, 42, 0.42);
  border: 1px solid rgba(148, 163, 184, 0.18);
  padding: 4px;
}

.sb-submenu-tree {
  margin-left: 10px;
  padding-left: 10px;
  border-left: 2px solid rgba(96, 165, 250, 0.38);
  display: flex;
  flex-direction: column;
  gap: 6px;
  padding-top: 5px;
  padding-bottom: 5px;
}

.sb-subgroup {
  display: flex;
  flex-direction: column;
  gap: 3px;
}
.sb-subgroup-divided {
  margin-top: 4px;
  padding-top: 8px;
  border-top: 1px dashed rgba(148, 163, 184, 0.28);
}

.sb-subgroup-btn {
  width: 100%;
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 7px 9px;
  border: none;
  border-bottom: 1px solid rgba(148, 163, 184, 0.12);
  border-radius: 7px;
  background: rgba(255, 255, 255, 0.05);
  color: #cbd5e1;
  font-size: 0.78rem;
  font-weight: 700;
  cursor: pointer;
}

.sb-subgroup-btn:hover,
.sb-subgroup-btn.is-group-active {
  background: rgba(59, 130, 246, 0.18);
  color: #93c5fd;
  border-bottom-color: rgba(96, 165, 250, 0.3);
}

.sb-leaf-list {
  display: flex;
  flex-direction: column;
  gap: 2px;
  padding-left: 8px;
  margin-left: 4px;
  border-left: 1px solid rgba(148, 163, 184, 0.22);
}

.sb-leaf-btn {
  width: 100%;
  position: relative;
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 7px 10px;
  border: none;
  border-left: 2px solid transparent;
  border-radius: 0 7px 7px 0;
  background: transparent;
  color: #94a3b8;
  font-size: 0.77rem;
  font-weight: 600;
  text-align: left;
  cursor: pointer;
}
.sb-leaf-btn::before {
  content: '';
  position: absolute;
  left: -10px;
  top: 50%;
  width: 7px;
  height: 1px;
  background: rgba(148, 163, 184, 0.28);
}

.sb-leaf-btn:hover {
  background: rgba(255, 255, 255, 0.07);
  color: #f8fafc;
}

.sb-leaf-btn.is-leaf-active {
  background: rgba(59, 130, 246, 0.22);
  border-left-color: #60a5fa;
  color: #ffffff;
  font-weight: 700;
}

.sb-leaf-dot {
  width: 5px;
  height: 5px;
  border-radius: 50%;
  background: currentColor;
  flex-shrink: 0;
}

.sb-logout-item {
  margin-top: auto;
  color: #fca5a5;
}
.sb-logout-item:hover {
  background: rgba(239, 68, 68, 0.18);
  color: #fecaca;
}

/* ─── RIGHT SHELL (TOP BAR + MOCKUP WORKSPACE) ─── */
.app-main-shell {
  flex: 1;
  min-width: 0;
  display: flex;
  flex-direction: column;
  min-height: 100vh;
}

.shell-topbar-inner {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 14px;
  padding: 10px 22px;
}

.topbar-left {
  display: flex;
  align-items: center;
  gap: 12px;
  min-width: 0;
}

.btn-hamburger {
  width: 36px;
  height: 36px;
  padding: 0;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  border-radius: 9px;
  border: 1px solid #e2e8f0;
  background: #ffffff;
  color: #334155;
  flex-shrink: 0;
}
.btn-hamburger:hover {
  background: #f8fafc;
  color: #0f172a;
}

.topbar-breadcrumb {
  min-width: 0;
}
.bc-home {
  font-size: 0.88rem;
  font-weight: 700;
  color: #0f172a;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  display: block;
}

.topbar-time-chip {
  display: inline-flex;
  align-items: center;
  gap: 7px;
  font-size: 0.8rem;
  font-weight: 800;
  font-variant-numeric: tabular-nums;
  color: #0f172a;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 999px;
  padding: 5px 12px;
  white-space: nowrap;
}

.mobile-only-logout {
  display: none !important;
}

.shell-workspace {
  width: 100%;
  max-width: 1920px;
  margin: 0 auto;
  padding: 20px 24px;
  flex: 1;
}

.main-fullscreen {
  padding: 0 !important;
  width: 100% !important;
  max-width: 100% !important;
  margin: 0 !important;
  min-height: 100vh;
}

.user-name {
  font-size: 0.85rem;
  font-weight: 700;
  line-height: 1.2;
  margin: 0;
  color: #0f172a;
}

.user-role {
  font-size: 0.72rem;
  color: var(--muted);
  text-transform: uppercase;
  letter-spacing: 0.04em;
  font-weight: 600;
  margin: 0;
}

.user-meta-sub {
  display: flex;
  align-items: center;
  gap: 6px;
  margin-top: 2px;
}

.header-layanan-badge {
  display: inline-block;
  font-size: 0.68rem;
  font-weight: 700;
  color: #1d4ed8;
  background: #eff6ff;
  border: 1px solid #dbeafe;
  border-radius: 99px;
  padding: 1px 7px;
  max-width: 150px;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  letter-spacing: 0.02em;
}

.btn-logout {
  display: flex;
  align-items: center;
  gap: 6px;
}

.app-footer {
  text-align: center;
  padding: 16px 0 22px;
  font-size: 0.78rem;
  color: var(--muted);
}

.sb-mobile-backdrop {
  display: none;
}

/* ─── Mobile Bottom Nav (Native Mobile Style) ─── */
.mobile-bottom-nav {
  display: none;
}

@media (max-width: 960px) {
  .app-layout.has-sidebar-shell {
    flex-direction: column;
  }

  .sb-mobile-backdrop {
    display: block;
    position: fixed;
    inset: 0;
    background: rgba(15, 23, 42, 0.55);
    z-index: 1100;
  }

  .app-sidebar {
    position: fixed;
    left: -280px;
    top: 0;
    bottom: 0;
    width: 268px !important;
    opacity: 1 !important;
    pointer-events: auto !important;
    z-index: 1200;
    transition: left 0.22s ease;
  }

  .app-sidebar.is-mobile-open {
    left: 0;
  }

  .sb-mobile-close {
    display: inline-flex;
  }
}

@media (max-width: 768px) {
  .shell-topbar-inner {
    padding: 10px 14px !important;
  }

  .mobile-only-logout {
    display: inline-flex !important;
  }

  .topbar-time-chip {
    font-size: 0.72rem;
    padding: 4px 9px;
  }

  .user-info-text {
    display: none;
  }

  .header-divider {
    display: none;
  }

  .logout-text {
    display: none;
  }

  .btn-logout {
    padding: 8px !important;
    border-radius: 10px !important;
    background: #fef2f2 !important;
    color: #dc2626 !important;
  }

  .shell-workspace {
    padding: 14px 12px 130px !important;
  }

  .app-footer {
    display: none;
  }

  /* Native Material 3 Bottom Nav Bar */
  .mobile-bottom-nav {
    display: flex;
    position: fixed;
    bottom: 0;
    left: 0;
    right: 0;
    height: 64px;
    background: #ffffff;
    border-top: 1px solid #e2e8f0;
    box-shadow: 0 -4px 16px rgba(15, 23, 42, 0.06);
    z-index: 999;
    padding: 4px 8px max(6px, env(safe-area-inset-bottom, 8px)) 8px;
    justify-content: space-around;
    align-items: center;
  }

  .mobile-nav-item {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 3px;
    flex: 1;
    height: 100%;
    color: #64748b;
    text-decoration: none;
    font-size: 0.72rem;
    font-weight: 600;
    transition: all 0.15s ease;
    border-radius: 14px;
    position: relative;
    user-select: none;
    -webkit-tap-highlight-color: transparent;
    padding: 2px 0;
  }

  .mobile-nav-item:active {
    transform: scale(0.92);
  }

  .mobile-nav-item.router-link-active {
    color: #1d4ed8;
    font-weight: 700;
  }

  .mobile-nav-item.router-link-active .nav-svg {
    stroke: #1d4ed8;
    background: #eff6ff;
    padding: 2px 14px;
    border-radius: 14px;
    box-sizing: content-box;
  }

  .mobile-nav-label {
    font-size: 0.72rem;
    line-height: 1;
    letter-spacing: -0.01em;
  }
}
</style>
