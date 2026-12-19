import api from './api';

const LEGACY_STARTER_IDS = new Set(['sc-1', 'sc-2', 'sc-3', 'sc-4', 'sc-5']);

/**
 * Normalisasi objek shortcut dari API backend menjadi bentuk konsisten untuk UI.
 */
export function mapShortcutFromApi(item) {
  if (!item || typeof item !== 'object') return null;
  return {
    id: item.id,
    name: item.name || '',
    url: item.url || '',
    iconUrl: item.icon_url || item.iconUrl || '',
    category: item.category || 'Eskalasi',
    description: item.description || '',
    createdAt: item.created_at || item.createdAt || null,
    updatedAt: item.updated_at || item.updatedAt || null,
  };
}

/**
 * Ambil data lama yang masih tersimpan di localStorage (jika ada) untuk dimigrasikan ke DB.
 */
function getLegacyStorageKey(userId) {
  return `agent_shortcuts_${userId || 'default'}`;
}

function readLegacyLocalShortcuts(userId) {
  try {
    const keys = [getLegacyStorageKey(userId)];
    if (userId && userId !== 'default') {
      keys.push(getLegacyStorageKey('default'));
    }

    const collected = [];
    for (const key of keys) {
      const raw = localStorage.getItem(key);
      if (!raw) continue;
      const parsed = JSON.parse(raw);
      if (!Array.isArray(parsed)) continue;
      for (const entry of parsed) {
        if (!entry || LEGACY_STARTER_IDS.has(entry.id)) continue;
        if (!entry.name || !entry.url) continue;
        collected.push({
          name: String(entry.name),
          url: String(entry.url),
          icon_url: entry.iconUrl || entry.icon_url || null,
          category: entry.category || 'Eskalasi',
          description: entry.description || null,
        });
      }
    }
    return collected;
  } catch {
    return [];
  }
}

function clearLegacyLocalShortcuts(userId) {
  try {
    localStorage.removeItem(getLegacyStorageKey(userId));
    if (userId && userId !== 'default') {
      localStorage.removeItem(getLegacyStorageKey('default'));
    }
  } catch {
    // Abaikan jika browser memblokir storage
  }
}

/**
 * Ambil semua link shortcut user dari database, sekaligus migrasikan data localStorage lama bila ada.
 */
export async function fetchAgentShortcuts(userId) {
  const legacyItems = readLegacyLocalShortcuts(userId);
  if (legacyItems.length > 0) {
    const syncRes = await api.post('/agent-shortcuts/sync', { items: legacyItems });
    if (syncRes.data?.success) {
      clearLegacyLocalShortcuts(userId);
      const list = Array.isArray(syncRes.data.data) ? syncRes.data.data : [];
      return list.map(mapShortcutFromApi).filter(Boolean);
    }
  }

  const res = await api.get('/agent-shortcuts');
  const list = Array.isArray(res.data?.data) ? res.data.data : [];
  return list.map(mapShortcutFromApi).filter(Boolean);
}

/**
 * Simpan shortcut baru ke database.
 */
export async function createAgentShortcut(payload) {
  const res = await api.post('/agent-shortcuts', {
    name: payload.name,
    url: payload.url,
    icon_url: payload.iconUrl || null,
    category: payload.category || 'Eskalasi',
    description: payload.description || null,
  });
  return mapShortcutFromApi(res.data?.data);
}

/**
 * Perbarui shortcut di database.
 */
export async function updateAgentShortcut(id, payload) {
  const res = await api.put(`/agent-shortcuts/${id}`, {
    name: payload.name,
    url: payload.url,
    icon_url: payload.iconUrl || null,
    category: payload.category || 'Eskalasi',
    description: payload.description || null,
  });
  return mapShortcutFromApi(res.data?.data);
}

/**
 * Hapus shortcut dari database.
 */
export async function deleteAgentShortcut(id) {
  await api.delete(`/agent-shortcuts/${id}`);
}
