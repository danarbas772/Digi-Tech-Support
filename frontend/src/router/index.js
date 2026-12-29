import { createRouter, createWebHistory } from 'vue-router';
import { useAuthStore } from '../stores/auth';
import ClockLandingPage from '../pages/ClockLandingPage.vue';
import LoginPage from '../pages/LoginPage.vue';
import DashboardPage from '../pages/DashboardPage.vue';
import AgentDashboardPage from '../pages/AgentDashboardPage.vue';
import AgentLaporanDetailPage from '../pages/AgentLaporanDetailPage.vue';
import GangguanListPage from '../pages/GangguanListPage.vue';
import GangguanCreatePage from '../pages/GangguanCreatePage.vue';
import GangguanDetailPage from '../pages/GangguanDetailPage.vue';
import UploadEvidencePage from '../pages/UploadEvidencePage.vue';
import SummaryPage from '../pages/SummaryPage.vue';
import BackupPage from '../pages/BackupPage.vue';
import UserManagementPage from '../pages/UserManagementPage.vue';
import SettingsPage from '../pages/SettingsPage.vue';
import CubiclesPage from '../pages/CubiclesPage.vue';
import TsProfilePage from '../pages/TsProfilePage.vue';
import DigiDcPage from '../pages/DigiDcPage.vue';
import AgentTemplatesPage from '../pages/AgentTemplatesPage.vue';
import AgentShortcutsPage from '../pages/AgentShortcutsPage.vue';
import ReportPaPage from '../pages/ReportPaPage.vue';
import ReportAllPaPage from '../pages/ReportAllPaPage.vue';
import ReportPaUploadPage from '../pages/ReportPaUploadPage.vue';
import ReportPaPastePage from '../pages/ReportPaPastePage.vue';
import ReportPaSettingsPage from '../pages/ReportPaSettingsPage.vue';

const routes = [
  { path: '/', name: 'landing-clock', component: ClockLandingPage, meta: { public: true } },
  { path: '/clock', alias: ['/jam'], name: 'clock', component: ClockLandingPage, meta: { public: true } },
  { path: '/login', name: 'login', component: LoginPage, meta: { guestOnly: true } },
  { path: '/dashboard', name: 'dashboard', component: DashboardPage, meta: { roles: ['Admin', 'SPV', 'TS', 'DC'] } },
  { path: '/digi-dc', name: 'digi-dc', component: DigiDcPage, meta: { roles: ['Admin', 'SPV', 'DC', 'TS', 'Agent', 'Management', 'Non-CSO'] } },
  { path: '/profil-ts', name: 'profil-ts', component: TsProfilePage, meta: { roles: ['TS', 'Admin', 'SPV'] } },
  { path: '/agent-dashboard', name: 'agent-dashboard', component: AgentDashboardPage, meta: { roles: ['Agent', 'Management', 'Non-CSO'] } },
  { path: '/agent/templates', alias: '/templates', name: 'agent-templates', component: AgentTemplatesPage, meta: { roles: ['Agent', 'Management', 'Non-CSO'] } },
  { path: '/agent/shortcuts', alias: ['/agent/link-eskalasi', '/shortcuts'], name: 'agent-shortcuts', component: AgentShortcutsPage, meta: { roles: ['Agent', 'Management', 'Non-CSO'] } },
  { path: '/report-pa', name: 'report-pa', component: ReportPaPage, meta: { roles: ['Admin', 'SPV', 'DC', 'Management', 'TS', 'Agent', 'Non-CSO'] } },
  { path: '/report-pa/all', name: 'report-all-pa', component: ReportAllPaPage, meta: { roles: ['Admin', 'SPV', 'DC', 'Management'] } },
  { path: '/report-pa/upload', name: 'report-pa-upload', component: ReportPaUploadPage, meta: { roles: ['Admin', 'SPV', 'DC', 'Management'] } },
  { path: '/report-pa/alternative', name: 'report-pa-alternative', component: ReportPaPastePage, meta: { roles: ['Admin', 'SPV', 'DC', 'Management'] } },
  { path: '/report-pa/settings', name: 'report-pa-settings', component: ReportPaSettingsPage, meta: { roles: ['Admin', 'SPV', 'DC', 'Management'] } },
  { path: '/agent/laporan/:id', name: 'agent-laporan-detail', component: AgentLaporanDetailPage, meta: { roles: ['Agent'] } },
  { path: '/gangguan', name: 'gangguan-list', component: GangguanListPage, meta: { roles: ['Admin', 'SPV', 'TS', 'DC'] } },
  { path: '/gangguan/create', name: 'gangguan-create', component: GangguanCreatePage, meta: { roles: ['Agent', 'TS', 'Admin', 'SPV', 'DC'] } },
  { path: '/gangguan/:id', name: 'gangguan-detail', component: GangguanDetailPage, meta: { roles: ['Admin', 'SPV', 'TS', 'DC'] } },
  { path: '/gangguan/:id/upload', name: 'upload-evidence', component: UploadEvidencePage, meta: { roles: ['Admin', 'SPV', 'TS', 'DC'] } },
  { path: '/summary', name: 'summary', component: SummaryPage, meta: { roles: ['Admin', 'SPV'] } },
  { path: '/backup', redirect: to => ({ path: '/settings', query: { tab: 'backup' } }) },
  { path: '/users', redirect: to => ({ path: '/settings', query: { tab: 'users' } }) },
  { path: '/cubicles', redirect: to => ({ path: '/settings', query: { tab: 'cubicles' } }) },
  { path: '/settings', name: 'settings', component: SettingsPage, meta: { roles: ['Admin', 'SPV'] } }
];

const router = createRouter({
  history: createWebHistory(),
  routes
});

router.beforeEach((to) => {
  const auth = useAuthStore();

  // Route public yang dapat diakses siapa saja (misal landing clock /clock)
  if (to.meta.public) {
    // Jika akses ke root '/' dan user sudah login, langsung arahkan ke dashboard
    if (to.path === '/' && auth.isAuthenticated) {
      if (auth.hasRole('Agent') || auth.hasRole('Management') || auth.hasRole('Non-CSO')) return { name: 'agent-dashboard' };
      if (auth.hasRole('DC')) return { name: 'digi-dc' };
      if (auth.hasRole('TS')) return { name: 'gangguan-list' };
      return { name: 'dashboard' };
    }
    return true;
  }

  // Jika belum login dan halaman butuh autentikasi
  if (!auth.isAuthenticated && !to.meta.guest && !to.meta.guestOnly) {
    return { name: 'login' };
  }

  // Jika sudah login dan membuka halaman khusus guest (seperti /login)
  if (auth.isAuthenticated && (to.meta.guest || to.meta.guestOnly)) {
    if (auth.hasRole('Agent') || auth.hasRole('Management') || auth.hasRole('Non-CSO')) return { name: 'agent-dashboard' };
    if (auth.hasRole('DC')) return { name: 'digi-dc' };
    if (auth.hasRole('TS')) return { name: 'gangguan-list' };
    return { name: 'dashboard' };
  }

  const allowedRoles = to.meta.roles;

  if (Array.isArray(allowedRoles) && allowedRoles.length > 0) {
    const canAccess = allowedRoles.some((role) => auth.hasRole(role));

    if (!canAccess) {
      if (auth.hasRole('Agent') || auth.hasRole('Management') || auth.hasRole('Non-CSO')) {
        return { name: 'agent-dashboard' };
      }

      if (auth.hasRole('DC')) {
        return { name: 'digi-dc' };
      }

      if (auth.hasRole('TS')) {
        return { name: 'gangguan-list' };
      }

      return { name: 'dashboard' };
    }
  }

  return true;
});

export default router;
