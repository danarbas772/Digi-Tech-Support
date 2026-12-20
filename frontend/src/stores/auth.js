import { defineStore } from 'pinia';
import axios from 'axios';
import { API_BASE_URL } from '../services/api';

const TOKEN_KEY = 'auth_token';
const USER_KEY  = 'auth_user';

// ─── Cookie helpers ───────────────────────────────────────────────────────────
function setCookie(name, value, maxAgeSeconds) {
  let cookie = `${name}=${encodeURIComponent(value)}; path=/; SameSite=Lax`;
  if (maxAgeSeconds) cookie += `; max-age=${maxAgeSeconds}`;
  document.cookie = cookie;
}

function getCookie(name) {
  const match = document.cookie.match(new RegExp('(?:^|; )' + name + '=([^;]*)'));
  return match ? decodeURIComponent(match[1]) : null;
}

function deleteCookie(name) {
  document.cookie = `${name}=; path=/; max-age=0`;
}

// ─── Read helpers ─────────────────────────────────────────────────────────────
function readToken() {
  return getCookie(TOKEN_KEY) || '';
}

function readUser() {
  const raw = getCookie(USER_KEY);
  if (!raw) return null;
  try { return JSON.parse(raw); } catch { return null; }
}

function toFriendlyTitleCase(text) {
  const UPPER_KEEP = new Set(['CSO', 'DC', 'TS', 'QA', 'SPV', 'HR', 'IT', 'IS', 'ICON+']);
  const LOWER_KEEP = new Set(['OF', 'DAN']);
  return String(text || '')
    .trim()
    .split(/\s+/)
    .map((word, idx) => {
      if (!word) return '';
      const up = word.toUpperCase();
      if (UPPER_KEEP.has(up)) return up;
      if (idx > 0 && LOWER_KEEP.has(up)) return word.toLowerCase();
      if (word === '-' || word === '/') return word;
      return word.charAt(0).toUpperCase() + word.slice(1).toLowerCase();
    })
    .filter(Boolean)
    .join(' ');
}

export function formatUserRoleLabel(user, primaryRole = '') {
  const rawJab = String(user?.layanan || user?.jabatan || '').trim();
  const upper = rawJab.toUpperCase();
  const role = String(primaryRole || '').trim();

  if (upper) {
    if (upper.includes('DESK CONTROL')) return 'Desk Control (DC)';
    if (upper.includes('TECHNICAL SUPPORT')) return 'Technical Support';
    if (upper === 'NON CSO - MIDDLE MANAGEMENT QUALITY ASSURANCE') return 'Quality Assurance (QA)';
    if (upper === 'NON CSO - MIDDLE MANAGEMENT TEAM LEADER') return 'Team Leader';
    if (upper === 'NON CSO - MIDDLE MANAGEMENT TRAINER') return 'Trainer';
    if (upper === 'NON CSO - HEAD OF SITE') return 'Head of Site';
    if (upper === 'NON CSO - ADMIN SITE') return 'Admin Site';
    if (upper.startsWith('NON CSO -')) {
      const cleaned = rawJab
        .replace(/^NON\s+CSO\s*-\s*/i, '')
        .replace(/^MIDDLE\s+MANAGEMENT\s+/i, '');
      return toFriendlyTitleCase(cleaned);
    }
    if (upper.startsWith('CSO')) {
      const formatted = toFriendlyTitleCase(rawJab).replace(/\bBack\s+Office\b/i, 'Backoffice');
      return /^agent\b/i.test(formatted) ? formatted : `Agent ${formatted}`;
    }
    return toFriendlyTitleCase(rawJab);
  }

  switch (role) {
    case 'DC': return 'Desk Control (DC)';
    case 'TS': return 'Technical Support';
    case 'SPV': return 'Supervisor';
    case 'Admin': return 'Administrator';
    case 'Management': return 'Management';
    case 'Non-CSO': return 'Non-CSO';
    case 'Agent': return 'Agent';
    default: return role || 'User';
  }
}

// ─── Store ────────────────────────────────────────────────────────────────────
export const useAuthStore = defineStore('auth', {
  state: () => ({
    token: readToken(),
    user:  readUser(),
  }),
  getters: {
    isAuthenticated: (state) => Boolean(state.token),
    roles: (state) => state.user?.roles || [],
    roleNames: (state) => {
      const roles = state.user?.roles || [];
      return roles.map(r => typeof r === 'object' ? r.name : r);
    },
    primaryRole: (state) => {
      const roles = state.user?.roles || [];
      if (!roles.length) return '';
      const first = roles[0];
      return typeof first === 'object' ? first.name : first;
    },
    userLayanan: (state) => state.user?.layanan || state.user?.jabatan || '',
    displayRoleLabel: (state) => {
      const roles = state.user?.roles || [];
      const first = roles.length ? (typeof roles[0] === 'object' ? roles[0].name : roles[0]) : '';
      return formatUserRoleLabel(state.user, first);
    },
    accountName: (state) => state.user?.email ? state.user.email.replace('@ts.internal', '') : '',
  },
  actions: {
    /**
     * @param {{ token, user }} payload
     * @param {boolean} remember
     *   true  → simpan cookie selama 24 jam (86400 detik)
     *   false → session cookie (hilang saat browser ditutup, tapi dibagikan antar tab)
     */
    setAuth(payload, remember = false) {
      this.token = payload.token;
      this.user  = payload.user;

      const maxAge = remember ? 86400 : undefined; // 24 jam atau session
      setCookie(TOKEN_KEY, payload.token, maxAge);
      setCookie(USER_KEY,  JSON.stringify(payload.user), maxAge);
    },
    updateUser(user) {
      this.user = { ...this.user, ...user };
      setCookie(USER_KEY, JSON.stringify(this.user));
    },
    async fetchMe() {
      if (!this.token) return;
      try {
        const { data } = await axios.get(`${API_BASE_URL}/me`, {
          headers: { Authorization: `Bearer ${this.token}` }
        });
        if (data) this.updateUser(data);
      } catch (err) {
        // ignore
      }
    },
    logout() {
      this.token = '';
      this.user  = null;
      deleteCookie(TOKEN_KEY);
      deleteCookie(USER_KEY);
      window.location.href = '/login';
    },
    hasRole(roleName) {
      return this.roleNames.includes(roleName);
    }
  }
});
