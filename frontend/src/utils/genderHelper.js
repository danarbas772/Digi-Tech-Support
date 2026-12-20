const PRIA_VALUES = new Set(['PRIA', 'L', 'LAKI-LAKI', 'LAKI LAKI', 'M', 'MALE']);
const WANITA_VALUES = new Set(['WANITA', 'P', 'W', 'PEREMPUAN', 'F', 'FEMALE']);

export function normalizeGenderValue(raw) {
  const g = String(raw || '').trim().toUpperCase();
  if (!g || g === '-' || g === '0') return '';
  if (WANITA_VALUES.has(g)) return 'WANITA';
  if (PRIA_VALUES.has(g)) return 'PRIA';
  return g;
}

export function isWanitaGender(raw) {
  return normalizeGenderValue(raw) === 'WANITA';
}

export function formatGenderShort(raw) {
  const canonical = normalizeGenderValue(raw);
  if (canonical === 'WANITA') return 'P';
  if (canonical === 'PRIA') return 'L';
  return canonical;
}
