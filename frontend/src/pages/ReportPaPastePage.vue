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

const loadingUsers = ref(false);
const allUsers = ref([]);
const selectedTl = ref('');
const selectedLayanan = ref('');
const rawPasteText = ref('');
const parsedRows = ref([]);
const uiNotice = ref('');
const errorMsg = ref('');

const KEDISIPLINAN_PA_COLUMNS = [
  { key: 'kepatuhan', label: 'Kepatuhan', unit: 'Nilai', aliases: ['kepatuhan'] },
  { key: 'auxiliary', label: 'Auxiliary (%)', unit: '%', aliases: ['auxiliary', 'aux'] },
  { key: 'pembinaan', label: 'Pembinaan', unit: 'Kegiatan', aliases: ['pembinaan', 'kegiatan pembinaan', 'pelaksanaan kegiatan pembinaan'] },
  { key: 'interactive_briefing', label: 'Interactive Briefing (%)', unit: '%', aliases: ['interactive briefing', 'interactive briefing (ib)', 'ib'] },
];

const SERVICE_COLUMNS = {
  email: [
    ...KEDISIPLINAN_PA_COLUMNS,
    { key: 'total_handling_email', label: 'Total Handling Email', unit: 'Posting', aliases: ['total handling email', 'total handling', 'handling email', 'handling'] },
    { key: 'read_time_email', label: 'Read-Time (detik)', unit: 'detik', aliases: ['read-time', 'read time', 'readtime'] },
    { key: 'ca_individu', label: 'CA (%) Individu', unit: '%', aliases: ['ca (%) individu', 'ca % individu', 'ca individu', 'ca (%)', 'ca %', 'ca'] },
    { key: 'fcr_individu', label: 'FCR (%) Individu', unit: '%', aliases: ['fcr (%) individu', 'fcr % individu', 'fcr individu', 'fcr (%)', 'fcr %', 'fcr'] },
    { key: 'pencapaian_kuis', label: 'Pencapaian Kuis', unit: 'nilai', aliases: ['pencapaian kuis', 'kuis', 'quiz'] },
  ],
  digilive: [
    ...KEDISIPLINAN_PA_COLUMNS,
    { key: 'total_handling_chat', label: 'Total Handling Chat', unit: 'Posting', aliases: ['total handling digital live chat', 'total handling chat', 'total handling', 'total ticket', 'ticket', 'tiket', 'handling'] },
    { key: 'art_chat', label: 'ART Chat (detik)', unit: 'detik', aliases: ['agent respon time chat', 'agent response time chat', 'agent respon time', 'art chat', 'art'] },
    { key: 'ca_individu', label: 'CA (%) Individu', unit: '%', aliases: ['ca (%) individu', 'ca % individu', 'ca individu', 'ca (%)', 'ca %', 'ca'] },
    { key: 'fcr_individu', label: 'FCR (%) Individu', unit: '%', aliases: ['fcr (%) individu', 'fcr % individu', 'fcr individu', 'fcr (%)', 'fcr %', 'fcr'] },
    { key: 'pencapaian_kuis', label: 'Pencapaian Kuis', unit: 'nilai', aliases: ['pencapaian kuis', 'kuis', 'quiz'] },
  ],
  inbound: [
    ...KEDISIPLINAN_PA_COLUMNS,
    { key: 'occupancy_rate', label: 'Occupancy Rate (%)', unit: '%', aliases: ['occupancy rate', 'occupancy', 'occ'] },
    { key: 'total_call', label: 'Total Call', unit: 'Nilai', aliases: ['total call', 'call'] },
    { key: 'frekuensi_hold', label: 'Frekuensi Hold', unit: 'Nilai', aliases: ['frekuensi hold', 'frek hold', 'hold count'] },
    { key: 'durasi_hold', label: 'Durasi Hold (detik)', unit: 'detik', aliases: ['durasi hold', 'hold duration'] },
    { key: 'ca_individu', label: 'CA (%) Individu', unit: '%', aliases: ['ca (%) individu', 'ca % individu', 'ca individu', 'ca (%)', 'ca %', 'ca'] },
    { key: 'fcr_individu', label: 'FCR (%) Individu', unit: '%', aliases: ['fcr (%) individu', 'fcr % individu', 'fcr individu', 'fcr (%)', 'fcr %', 'fcr'] },
    { key: 'pencapaian_kuis', label: 'Pencapaian Kuis', unit: 'nilai', aliases: ['pencapaian kuis', 'kuis', 'quiz'] },
  ],
  outbound: [
    ...KEDISIPLINAN_PA_COLUMNS,
    { key: 'success_outbound_ratio', label: 'Success Outbound Ratio (%)', unit: '%', aliases: ['success outbound call ratio', 'success outbound ratio', 'success ratio', 'outbound ratio'] },
    { key: 'handling_ticket_outbound', label: 'Handling Ticket', unit: 'Aktivitas', aliases: ['handling ticket (call + email)', 'handling ticket', 'total ticket', 'ticket', 'tiket'] },
    { key: 'monitoring_tiket_division_pct', label: 'Monitoring Tiket Division (%)', unit: '%', aliases: ['monitoring tiket division', 'monitoring tiket'] },
    { key: 'avg_outbound_handling_time', label: 'Avg Outbound Handling Time (detik)', unit: 'detik', aliases: ['avg outbound handling time', 'avg. outbound handling time', 'avg handling time'] },
    { key: 'ca_individu', label: 'CA (%) Individu', unit: '%', aliases: ['ca (%) individu', 'ca % individu', 'ca individu', 'ca (%)', 'ca %', 'ca'] },
    { key: 'pencapaian_kuis', label: 'Pencapaian Kuis', unit: 'nilai', aliases: ['pencapaian kuis', 'kuis', 'quiz'] },
  ],
  back_office: [
    ...KEDISIPLINAN_PA_COLUMNS,
    { key: 'monitoring_tiket_division', label: 'Monitoring Tiket Division', unit: 'Posting', aliases: ['monitoring tiket division', 'monitoring tiket'] },
    { key: 'monitoring_eskalasi', label: 'Monitoring Eskalasi', unit: 'Satuan', aliases: ['monitoring eskalasi', 'eskalasi'] },
    { key: 'avg_handling_tiket', label: 'Avg Handling Tiket (detik)', unit: 'detik', aliases: ['avg. handling tiket', 'avg handling tiket', 'avg handling'] },
    { key: 'ketepatan_eskalasi', label: 'Ketepatan Eskalasi (%)', unit: '%', aliases: ['ketepatan eskalasi'] },
    { key: 'pencapaian_kuis', label: 'Pencapaian Kuis', unit: 'nilai', aliases: ['pencapaian kuis', 'kuis', 'quiz'] },
  ],
};

// Filter metadata hasil parsing agar user tahu apa yang otomatis disaring
const parseMeta = ref({
  headerDetected: false,
  skippedHeaderRows: 0,
  skippedSummaryRows: 0,
  ignoredColumns: [], // [{ index, header, reason }]
  detectedColumns: [], // [colKey]
});

const years = computed(() => {
  const current = now.getFullYear();
  return [current - 1, current, current + 1];
});

const selectedPeriodLabel = computed(() => {
  const m = Number(selectedMonth.value || now.getMonth() + 1);
  const y = Number(selectedYear.value || now.getFullYear());
  const monthName = months.find((item) => item.value === m)?.label || '';
  return `${monthName} ${y}`;
});

// Daftar unik Team Leader dari master user (hanya yang membawahi minimal 1 naker)
const teamLeaders = computed(() => {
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

const selectedTlObj = computed(() => {
  if (!selectedTl.value) return null;
  return teamLeaders.value.find((t) => t.name === selectedTl.value) || null;
});

// Pilihan layanan di bawah TL terpilih
const availableLayanansForTl = computed(() => {
  return selectedTlObj.value ? selectedTlObj.value.layanans : [];
});

// Tampilkan dropdown layanan hanya jika TL membawahi lebih dari 1 layanan berbeda
const hasMultipleLayanans = computed(() => availableLayanansForTl.value.length > 1);

const activeLayanan = computed(() => {
  if (!selectedTl.value) return '';
  if (hasMultipleLayanans.value) return selectedLayanan.value;
  return availableLayanansForTl.value[0] || '';
});

// Daftar agent di bawah TL (+ layanan terpilih)
const agentsUnderSelection = computed(() => {
  if (!selectedTl.value) return [];
  return allUsers.value.filter((u) => {
    if (String(u.team_leader || '').trim() !== selectedTl.value) return false;
    if (activeLayanan.value && String(u.layanan || '').trim() !== activeLayanan.value) return false;
    return true;
  });
});

function resolveTemplateKey(layanan) {
  const s = String(layanan || '').toUpperCase();
  if (s.includes('EMAIL')) return 'email';
  if (s.includes('BACK OFFICE') || /\bBO\b/.test(s)) return 'back_office';
  if (s.includes('OUTBOUND')) return 'outbound';
  if (s.includes('INBOUND')) return 'inbound';
  return 'digilive';
}

const activeTemplateKey = computed(() => resolveTemplateKey(activeLayanan.value));

const activeColumns = computed(() => {
  return SERVICE_COLUMNS[activeTemplateKey.value] || SERVICE_COLUMNS.digilive;
});

function normalizeName(name) {
  return String(name || '')
    .toUpperCase()
    .replace(/^(SMG|JKT|BDG|SBY|MDN|MKS|PLM|BLP|PKU|YGY|SOL|MLG|DPS)[\s\-_]+/i, '')
    .replace(/[^A-Z0-9\s]/g, ' ')
    .replace(/\s+/g, ' ')
    .trim();
}

function normalizeHeaderToken(val) {
  return String(val || '')
    .toLowerCase()
    .replace(/^\d+[\.\)\-\s]+/, '')
    .replace(/[:_\-]+/g, ' ')
    .replace(/\s+/g, ' ')
    .trim();
}

function splitRow(line) {
  if (line.includes('\t')) {
    return line.split('\t').map((p) => p.trim());
  }
  if (line.includes(';')) {
    return line.split(';').map((p) => p.trim());
  }
  return line.split(',').map((p) => p.trim());
}

function isLabulLockedHeader(token) {
  return (
    token.includes('kehadiran')
    || token.includes('ketepatan hadir')
    || token.includes('adherence to schedule')
    || token.includes('adherence to scedule')
    || token.includes('attendance to schedule')
    || token.includes('attendence to schedule')
  );
}

function isNameHeader(token) {
  return (
    token === 'nama'
    || token === 'nama lengkap'
    || token === 'nama agent'
    || token === 'nama naker'
    || token === 'agent'
    || token === 'name'
  );
}

function isIgnoredMetaHeader(token) {
  return (
    token === ''
    || token === 'no'
    || token === 'no.'
    || token === 'nomor'
    || token === 'team leader'
    || token === 'team tl'
    || token === 'tl'
    || token === 'under tl'
    || token === 'layanan'
    || token === 'jabatan'
    || token === 'jabatan & layanan'
    || token === 'site'
    || token === 'nip'
    || token === 'jk'
    || token === 'satuan'
    || token === 'polaritas'
    || token === 'target'
    || token === 'bobot'
    || token === 'nilai antara'
    || token === 'nilai batas bawah'
    || token === 'feedback'
    || token === 'feedback improvement'
    || token === 'feedback improvment'
    || token === 'aht'
    || token === 'sla aht'
    || token === 'under'
    || token === 'over'
    || token === 'total nilai antara'
    || token === 'total pencapaian nilai batas bawah'
    || token === 'avg produktivitass'
    || token === 'avg produktivitas'
  );
}

function matchColumnDef(token, cols) {
  if (!token || isLabulLockedHeader(token) || isNameHeader(token) || isIgnoredMetaHeader(token)) {
    return null;
  }
  // Prioritaskan exact match alias lebih dulu
  for (const col of cols) {
    for (const alias of col.aliases || [col.label.toLowerCase()]) {
      if (token === alias) return col;
    }
  }
  // Lalu substring match yang cukup spesifik (>= 3 karakter, kecuali 'ca' / 'ib' exact di atas)
  for (const col of cols) {
    for (const alias of col.aliases || [col.label.toLowerCase()]) {
      if (alias.length >= 3 && (token.includes(alias) || alias.includes(token))) {
        return col;
      }
    }
  }
  return null;
}

function isHeaderLikeRow(parts, cols) {
  let score = 0;
  for (const part of parts) {
    const token = normalizeHeaderToken(part);
    if (!token) continue;
    if (isNameHeader(token) || isLabulLockedHeader(token) || isIgnoredMetaHeader(token) || matchColumnDef(token, cols)) {
      score++;
    }
  }
  return score >= 2 || (parts.length === 1 && isNameHeader(normalizeHeaderToken(parts[0])));
}

function isSummaryOrGarbageRow(name) {
  const u = String(name || '').toUpperCase().trim();
  if (!u) return true;
  if (/^\d+$/.test(u)) return true;
  return (
    u === 'TOTAL'
    || u === 'GRAND TOTAL'
    || u === 'AVERAGE'
    || u === 'RATA-RATA'
    || u === 'RATA RATA'
    || u.startsWith('RATA RATA ')
    || u.startsWith('TOTAL ')
    || u.startsWith('TARGET ')
  );
}

function sanitizeNumericCell(raw, allowNa = false) {
  if (raw === null || raw === undefined) return '';
  const s = String(raw).trim();
  if (!s || s === '-') return '';
  const upper = s.toUpperCase();
  if (upper === 'N/A' || upper === 'NA') {
    return allowNa ? 'N/A' : '';
  }
  // Tolak jika masih berupa teks error Excel atau teks judul kolom
  if (upper.startsWith('#')) return '';
  const cleaned = s.replace(/%/g, '').replace(/\s+/g, '').replace(',', '.');
  if (!/^-?\d+(\.\d+)?$/.test(cleaned)) return '';
  return cleaned;
}

function parsePastedText() {
  uiNotice.value = '';
  const text = rawPasteText.value.replace(/\r/g, '').trim();
  if (!text) {
    parsedRows.value = [];
    parseMeta.value = {
      headerDetected: false,
      skippedHeaderRows: 0,
      skippedSummaryRows: 0,
      ignoredColumns: [],
      detectedColumns: [],
    };
    return;
  }

  const lines = text.split('\n').map((l) => l.replace(/\s+$/g, '')).filter((l) => l.trim() !== '');
  const cols = activeColumns.value;

  const tlAgentMap = new Map();
  for (const u of agentsUnderSelection.value) {
    tlAgentMap.set(normalizeName(u.name), u);
  }
  const allAgentMap = new Map();
  for (const u of allUsers.value) {
    allAgentMap.set(normalizeName(u.name), u);
  }

  // 1. Cek apakah 1-2 baris awal adalah judul tabel (header)
  let headerDetected = false;
  let dataStartIdx = 0;
  let nameColIdx = 0;
  let colIdxToDef = {}; // { [colIndex]: colDef }
  const ignoredColumns = [];
  const detectedColKeys = new Set();

  const firstParts = splitRow(lines[0]);
  if (isHeaderLikeRow(firstParts, cols)) {
    headerDetected = true;
    dataStartIdx = 1;

    // Jika baris ke-2 juga header (seperti Excel merged 2 baris: REALISASI / UNDER / OVER)
    let secondParts = null;
    if (lines.length > 1) {
      const candidate = splitRow(lines[1]);
      if (isHeaderLikeRow(candidate, cols)) {
        secondParts = candidate;
        dataStartIdx = 2;
      }
    }

    const maxCols = Math.max(firstParts.length, secondParts ? secondParts.length : 0);
    let foundNameIdx = -1;
    for (let i = 0; i < maxCols; i++) {
      const h1 = normalizeHeaderToken(firstParts[i] || '');
      const h2 = secondParts ? normalizeHeaderToken(secondParts[i] || '') : '';

      if (foundNameIdx === -1 && (isNameHeader(h1) || isNameHeader(h2))) {
        foundNameIdx = i;
        continue;
      }

      if (isLabulLockedHeader(h1) || isLabulLockedHeader(h2)) {
        ignoredColumns.push({
          index: i + 1,
          header: firstParts[i] || secondParts?.[i] || `Kolom ${i + 1}`,
          reason: 'Otomatis dari Labul',
        });
        continue;
      }

      const matched = matchColumnDef(h1, cols) || matchColumnDef(h2, cols);
      if (matched) {
        if (!detectedColKeys.has(matched.key)) {
          colIdxToDef[i] = matched;
          detectedColKeys.add(matched.key);
        }
      } else {
        const rawH = String(firstParts[i] || secondParts?.[i] || '').trim();
        if (rawH !== '') {
          ignoredColumns.push({
            index: i + 1,
            header: rawH,
            reason: 'Tidak sesuai kolom PA / difilter',
          });
        }
      }
    }
    nameColIdx = foundNameIdx >= 0 ? foundNameIdx : 0;
  } else {
    // Mode urutan default (tanpa baris header)
    cols.forEach((col, idx) => {
      colIdxToDef[idx + 1] = col;
      detectedColKeys.add(col.key);
    });
  }

  let skippedHeaderRows = dataStartIdx;
  let skippedSummaryRows = 0;
  const rows = [];

  for (let lineIdx = dataStartIdx; lineIdx < lines.length; lineIdx++) {
    const parts = splitRow(lines[lineIdx]);

    // Filter baris judul tabel tambahan yang mungkin ikut tersalin di tengah
    if (isHeaderLikeRow(parts, cols)) {
      skippedHeaderRows++;
      continue;
    }

    const rawName = String(parts[nameColIdx] || '').trim();
    if (!rawName || isSummaryOrGarbageRow(rawName)) {
      skippedSummaryRows++;
      continue;
    }

    const norm = normalizeName(rawName);
    const matchedInSelection = tlAgentMap.get(norm) || null;
    const matchedAnywhere = matchedInSelection || allAgentMap.get(norm) || null;

    let status = 'unmatched';
    if (matchedInSelection) {
      status = 'matched';
    } else if (matchedAnywhere) {
      status = 'other_group';
    }

    const values = {};
    let hasAnyValue = false;
    cols.forEach((col) => {
      values[col.key] = '';
    });

    for (const [idxStr, colDef] of Object.entries(colIdxToDef)) {
      const idx = Number(idxStr);
      const cleanVal = sanitizeNumericCell(parts[idx], colDef.key === 'pembinaan');
      values[colDef.key] = cleanVal;
      if (cleanVal !== '') hasAnyValue = true;
    }

    // Jika baris tidak punya satupun nilai angka valid, anggap baris noise / header sisa
    if (!hasAnyValue && headerDetected) {
      skippedSummaryRows++;
      continue;
    }

    rows.push({
      id: `${norm}-${rows.length}`,
      rawName,
      matchedName: matchedAnywhere?.name || null,
      matchedLayanan: matchedAnywhere?.layanan || null,
      matchedTl: matchedAnywhere?.team_leader || null,
      status,
      values,
    });
  }

  parseMeta.value = {
    headerDetected,
    skippedHeaderRows,
    skippedSummaryRows,
    ignoredColumns,
    detectedColumns: Array.from(detectedColKeys),
  };
  parsedRows.value = rows;
}

const displayedColumns = computed(() => {
  if (parseMeta.value.headerDetected && parseMeta.value.detectedColumns.length > 0) {
    return activeColumns.value.filter((c) => parseMeta.value.detectedColumns.includes(c.key));
  }
  return activeColumns.value;
});

const matchedCount = computed(() => parsedRows.value.filter((r) => r.status === 'matched').length);
const otherGroupCount = computed(() => parsedRows.value.filter((r) => r.status === 'other_group').length);
const unmatchedCount = computed(() => parsedRows.value.filter((r) => r.status === 'unmatched').length);

function fillExamplePaste() {
  if (!agentsUnderSelection.value.length) {
    uiNotice.value = 'Pilih Team Leader (& Layanan) terlebih dahulu untuk mengisi contoh format.';
    return;
  }
  const cols = activeColumns.value;
  const headerLine = ['NAMA', ...cols.map((c) => c.label)].join('\t');
  const sampleLines = agentsUnderSelection.value.slice(0, 3).map((agent, idx) => {
    const sampleVals = cols.map((c) => {
      if (c.key === 'kepatuhan') return '0';
      if (c.key === 'auxiliary' || c.key === 'interactive_briefing') return '100';
      if (c.key === 'pembinaan') return 'N/A';
      if (c.key === 'total_handling_email') return String(1100 + idx * 45);
      if (c.key === 'read_time_email') return (5.4 + idx * 0.2).toFixed(2);
      if (c.key === 'total_handling_chat') return String(720 + idx * 25);
      if (c.key === 'art_chat') return String(12 + idx * 2);
      if (c.key === 'ca_individu' || c.key === 'fcr_individu') return String(95 + idx);
      if (c.key === 'pencapaian_kuis') return String(90 + idx * 2);
      return String(80 + idx * 5);
    });
    return [agent.name, ...sampleVals].join('\t');
  });
  rawPasteText.value = [headerLine, ...sampleLines].join('\n');
  parsePastedText();
}

function clearAll() {
  rawPasteText.value = '';
  parsedRows.value = [];
  parseMeta.value = {
    headerDetected: false,
    skippedHeaderRows: 0,
    skippedSummaryRows: 0,
    ignoredColumns: [],
    detectedColumns: [],
  };
  uiNotice.value = '';
}

function removeRow(index) {
  parsedRows.value.splice(index, 1);
}

function handleSavePreview() {
  uiNotice.value = `Preview siap (${matchedCount.value} agent cocok dari ${parsedRows.value.length} baris untuk periode ${selectedPeriodLabel.value}). Fitur simpan ke backend akan dihubungkan pada tahap berikutnya.`;
}

async function fetchUsers() {
  loadingUsers.value = true;
  errorMsg.value = '';
  try {
    const { data } = await api.get('/report-pa/settings', {
      params: {
        tahun: selectedYear.value,
        bulan: selectedMonth.value,
      },
    });
    allUsers.value = Array.isArray(data?.users) ? data.users : [];
  } catch (err) {
    errorMsg.value = err?.response?.data?.message || 'Gagal memuat daftar Team Leader dan layanan.';
  } finally {
    loadingUsers.value = false;
  }
}

watch(selectedTl, () => {
  if (hasMultipleLayanans.value) {
    selectedLayanan.value = availableLayanansForTl.value[0] || '';
  } else {
    selectedLayanan.value = '';
  }
  parsePastedText();
});

watch(selectedLayanan, () => {
  parsePastedText();
});

watch([selectedMonth, selectedYear], () => {
  fetchUsers();
});

onMounted(() => {
  fetchUsers();
});
</script>

<template>
  <section class="paste-pa-page">
    <!-- Header -->
    <div class="paste-pa-header">
      <div class="paste-pa-header-left">
        <div class="badges-row">
          <span class="badge-pill badge-primary">REPORTING</span>
          <span class="badge-pill badge-neutral">Periode: {{ selectedPeriodLabel }}</span>
          <span class="badge-pill badge-role">{{ auth.displayRoleLabel }}</span>
          <span class="badge-pill badge-ui">UI Draft</span>
        </div>
        <h2 class="page-title">Upload Alternatif (Copy-Paste)</h2>
        <p class="page-desc">
          Masukkan data PA secara alternatif dengan <strong>copy-paste</strong> langsung dari Excel atau Spreadsheet berdasarkan <strong>Team Leader</strong> dan <strong>Layanan</strong>.
        </p>
      </div>

      <div class="period-pill-bar">
        <select v-model="selectedMonth" class="filter-select filter-month" aria-label="Pilih Bulan">
          <option v-for="m in months" :key="m.value" :value="m.value">{{ m.label }}</option>
        </select>
        <select v-model="selectedYear" class="filter-select filter-year" aria-label="Pilih Tahun">
          <option v-for="y in years" :key="y" :value="y">{{ y }}</option>
        </select>
      </div>
    </div>

    <div v-if="errorMsg" class="alert-banner is-error">{{ errorMsg }}</div>

    <!-- Step 1: Pilih Team Leader & Layanan (Kondisional) -->
    <div class="content-card">
      <div class="card-head">
        <div>
          <h3 class="card-title">1. Pilih Team Leader &amp; Layanan</h3>
          <p class="card-sub">Jika Team Leader membawahi lebih dari satu layanan, pilihan layanan akan otomatis muncul.</p>
        </div>
        <span v-if="selectedTl && activeLayanan" class="agent-count-pill">
          {{ agentsUnderSelection.length }} agent terdaftar
        </span>
      </div>

      <div class="picker-grid" :class="{ 'has-service': hasMultipleLayanans }">
        <div class="field-group">
          <label for="alt-tl" class="field-label">TEAM LEADER (TL) <span class="req-star">*</span></label>
          <select id="alt-tl" v-model="selectedTl" class="field-control" :disabled="loadingUsers">
            <option value="">{{ loadingUsers ? 'Memuat daftar TL...' : '-- Pilih Team Leader --' }}</option>
            <option v-for="tl in teamLeaders" :key="tl.name" :value="tl.name">
              {{ tl.name }} ({{ tl.count }} agent{{ tl.layanans.length > 1 ? ` • ${tl.layanans.length} layanan` : '' }})
            </option>
          </select>
        </div>

        <!-- Muncul otomatis hanya jika TL membawahi lebih dari 1 layanan berbeda -->
        <div v-if="hasMultipleLayanans" class="field-group field-service-appear">
          <label for="alt-layanan" class="field-label">PILIH LAYANAN <span class="req-star">*</span></label>
          <select id="alt-layanan" v-model="selectedLayanan" class="field-control field-highlight">
            <option v-for="lay in availableLayanansForTl" :key="lay" :value="lay">
              {{ lay }}
            </option>
          </select>
        </div>

        <!-- Chip read-only jika TL hanya membawahi 1 layanan -->
        <div v-else-if="selectedTl && activeLayanan" class="field-group">
          <label class="field-label">LAYANAN OTOMATIS</label>
          <div class="single-service-box">
            {{ activeLayanan }}
          </div>
        </div>
      </div>

      <div v-if="selectedTl && hasMultipleLayanans" class="multi-layanan-hint">
        Team Leader <strong>{{ selectedTl }}</strong> membawahi <strong>{{ availableLayanansForTl.length }} layanan berbeda</strong>. Silakan pilih layanan tujuan sebelum melakukan copy-paste.
      </div>
    </div>

    <!-- Step 2: Area Copy-Paste dari Keyboard -->
    <div class="content-card">
      <div class="card-head">
        <div>
          <h3 class="card-title">2. Copy-Paste Data dari Excel / Spreadsheet</h3>
          <p class="card-sub">
            Salin baris dari Excel (<code>Ctrl+C</code>) lalu tempel di area bawah (<code>Ctrl+V</code>). Urutan kolom:
          </p>
        </div>
        <div class="head-actions">
          <button type="button" class="btn-outline" :disabled="!selectedTl" @click="fillExamplePaste">
            Isi Contoh
          </button>
          <button type="button" class="btn-outline" :disabled="!rawPasteText && !parsedRows.length" @click="clearAll">
            Bersihkan
          </button>
        </div>
      </div>

      <div class="col-order-pills">
        <span class="order-pill is-name">1. Nama Agent</span>
        <span v-for="(col, idx) in activeColumns" :key="col.key" class="order-pill">
          {{ idx + 2 }}. {{ col.label }}
        </span>
      </div>
      <div class="labul-auto-note">
        <strong>Info:</strong> Anda boleh copy-paste langsung <strong>dengan judul tabel</strong> (otomatis terdeteksi &amp; disaring). Kolom <strong>Kehadiran</strong> dan <strong>Ketepatan Hadir</strong> otomatis dilewati karena ditarik dari <strong>Labul</strong>.
      </div>

      <textarea
        v-model="rawPasteText"
        class="paste-textarea"
        :disabled="!selectedTl"
        rows="7"
        :placeholder="selectedTl
          ? `Tempel data di sini (Ctrl+V)...\nContoh:\n${['NAMA AGENT', ...activeColumns.map((c) => c.label)].join('\t')}`
          : 'Pilih Team Leader terlebih dahulu untuk mengaktifkan area copy-paste...'"
        @input="parsePastedText"
      ></textarea>
    </div>

    <!-- Step 3: Preview Tabel Hasil Paste -->
    <div class="content-card">
      <div class="card-head">
        <div>
          <h3 class="card-title">3. Preview Data Hasil Paste ({{ parsedRows.length }} baris)</h3>
          <p class="card-sub">Periksa kembali kecocokan nama dan nilai sebelum melanjutkan proses simpan.</p>
        </div>
        <div v-if="parsedRows.length" class="summary-chips">
          <span class="chip-ok">{{ matchedCount }} cocok</span>
          <span v-if="otherGroupCount" class="chip-warn">{{ otherGroupCount }} beda TL/layanan</span>
          <span v-if="unmatchedCount" class="chip-bad">{{ unmatchedCount }} tidak ditemukan</span>
        </div>
      </div>

      <div v-if="uiNotice" class="alert-banner is-info">{{ uiNotice }}</div>

      <div
        v-if="parseMeta.headerDetected || parseMeta.skippedHeaderRows > 0 || parseMeta.ignoredColumns.length > 0 || parseMeta.skippedSummaryRows > 0"
        class="filter-report-bar"
      >
        <span v-if="parseMeta.headerDetected" class="filter-chip is-blue">
          Header terdeteksi &amp; dipetakan otomatis
        </span>
        <span v-if="parseMeta.skippedHeaderRows > 0" class="filter-chip">
          {{ parseMeta.skippedHeaderRows }} baris judul dilewati
        </span>
        <span v-if="parseMeta.skippedSummaryRows > 0" class="filter-chip">
          {{ parseMeta.skippedSummaryRows }} baris kosong/total dilewati
        </span>
        <span v-if="parseMeta.ignoredColumns.length > 0" class="filter-chip is-warn">
          Kolom disaring: {{ parseMeta.ignoredColumns.map((c) => `${c.header} (${c.reason})`).join(', ') }}
        </span>
      </div>

      <div v-if="!parsedRows.length" class="empty-box">
        Belum ada data yang ditempel. Pilih Team Leader lalu tempel baris dari Excel pada kolom di atas.
      </div>

      <div v-else class="preview-table-scroll">
        <table class="paste-table">
          <thead>
            <tr>
              <th class="col-no">No</th>
              <th>Nama dari Paste</th>
              <th>Status</th>
              <th v-for="col in displayedColumns" :key="col.key" class="num">{{ col.label }}</th>
              <th class="col-act">Aksi</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="(row, idx) in parsedRows"
              :key="row.id"
              :class="{
                'is-row-warn': row.status === 'other_group',
                'is-row-bad': row.status === 'unmatched',
              }"
            >
              <td class="col-no">{{ idx + 1 }}</td>
              <td>
                <div class="agent-cell">
                  <strong>{{ row.rawName }}</strong>
                  <span v-if="row.status === 'other_group'" class="agent-meta">
                    Terdaftar di: {{ row.matchedTl || '-' }} &bull; {{ row.matchedLayanan || '-' }}
                  </span>
                </div>
              </td>
              <td>
                <span v-if="row.status === 'matched'" class="status-badge is-ok">Cocok</span>
                <span v-else-if="row.status === 'other_group'" class="status-badge is-warn">Beda TL/Layanan</span>
                <span v-else class="status-badge is-bad">Tidak Ditemukan</span>
              </td>
              <td v-for="col in displayedColumns" :key="col.key" class="num">
                <input
                  v-model="row.values[col.key]"
                  type="text"
                  class="cell-input"
                  :aria-label="`${col.label} untuk ${row.rawName}`"
                />
              </td>
              <td class="col-act">
                <button type="button" class="btn-del-row" title="Hapus baris" @click="removeRow(idx)">
                  Hapus
                </button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <div class="card-foot">
        <span class="foot-hint">Backend penyimpanan belum dihubungkan — tampilan ini siap untuk review UI.</span>
        <div class="foot-actions">
          <button type="button" class="btn-outline" :disabled="!parsedRows.length" @click="clearAll">
            Batal
          </button>
          <button type="button" class="btn-primary" :disabled="!parsedRows.length || !selectedTl" @click="handleSavePreview">
            Simpan ke Report PA
          </button>
        </div>
      </div>
    </div>
  </section>
</template>

<style scoped>
.paste-pa-page {
  display: flex;
  flex-direction: column;
  gap: 18px;
  width: 100%;
  max-width: 100%;
  box-sizing: border-box;
}

.paste-pa-header {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-end;
  justify-content: space-between;
  gap: 14px;
}

.paste-pa-header-left {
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
.badge-ui { background: #fffbeb; color: #b45309; border: 1px solid #fde68a; }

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

.period-pill-bar {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  padding: 6px;
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 12px;
  box-shadow: 0 1px 2px rgba(15, 23, 42, 0.04);
}

.filter-select {
  height: 36px;
  width: auto !important;
  padding: 0 12px;
  border: 1px solid #cbd5e1;
  border-radius: 8px;
  background: #f8fafc;
  color: #0f172a;
  font-size: 0.84rem;
  font-weight: 600;
  outline: none;
}

.filter-month { min-width: 138px; }
.filter-year { min-width: 88px; }

.content-card {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 14px;
  padding: 20px;
  display: flex;
  flex-direction: column;
  gap: 14px;
}

.card-head {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  justify-content: space-between;
  gap: 12px;
}

.card-title {
  margin: 0;
  font-size: 1.02rem;
  font-weight: 800;
  color: #0f172a;
}

.card-sub {
  margin: 3px 0 0;
  font-size: 0.82rem;
  color: #64748b;
}

.card-sub code {
  padding: 1px 5px;
  border-radius: 4px;
  background: #f1f5f9;
  color: #0f172a;
  font-size: 0.78rem;
}

.agent-count-pill {
  padding: 5px 12px;
  border-radius: 999px;
  background: #eff6ff;
  color: #1d4ed8;
  border: 1px solid #bfdbfe;
  font-size: 0.76rem;
  font-weight: 700;
}

.picker-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 16px;
}

.field-group {
  display: flex;
  flex-direction: column;
  gap: 6px;
  min-width: 0;
}

.field-label {
  font-size: 0.72rem;
  font-weight: 800;
  letter-spacing: 0.04em;
  color: #475569;
}

.req-star { color: #dc2626; }

.field-control {
  height: 42px;
  width: 100%;
  box-sizing: border-box;
  padding: 0 12px;
  border: 1px solid #cbd5e1;
  border-radius: 9px;
  background: #f8fafc;
  color: #0f172a;
  font-size: 0.86rem;
  font-weight: 600;
  outline: none;
}

.field-control:focus {
  border-color: #2563eb;
  background: #ffffff;
  box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.12);
}

.field-highlight {
  border-color: #3b82f6;
  background: #eff6ff;
}

.single-service-box {
  height: 42px;
  padding: 0 14px;
  border: 1px solid #e2e8f0;
  border-radius: 9px;
  background: #f8fafc;
  color: #334155;
  font-size: 0.86rem;
  font-weight: 700;
  display: flex;
  align-items: center;
}

.multi-layanan-hint {
  padding: 9px 12px;
  border-radius: 8px;
  background: #eff6ff;
  border: 1px solid #bfdbfe;
  color: #1e40af;
  font-size: 0.8rem;
}

.head-actions {
  display: inline-flex;
  gap: 8px;
}

.col-order-pills {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}

.order-pill {
  display: inline-flex;
  align-items: center;
  padding: 4px 10px;
  border-radius: 8px;
  background: #f1f5f9;
  color: #334155;
  font-size: 0.76rem;
  font-weight: 700;
  border: 1px solid #e2e8f0;
}

.order-pill.is-name {
  background: #eff6ff;
  color: #1d4ed8;
  border-color: #bfdbfe;
}

.labul-auto-note {
  padding: 8px 12px;
  border-radius: 8px;
  background: #f0fdfa;
  border: 1px solid #99f6e4;
  color: #115e59;
  font-size: 0.78rem;
  line-height: 1.45;
}

.filter-report-bar {
  display: flex;
  flex-wrap: wrap;
  gap: 7px;
  padding: 9px 12px;
  border-radius: 9px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
}

.filter-chip {
  display: inline-flex;
  align-items: center;
  padding: 3px 9px;
  border-radius: 999px;
  background: #e2e8f0;
  color: #334155;
  font-size: 0.72rem;
  font-weight: 700;
}

.filter-chip.is-blue {
  background: #dbeafe;
  color: #1e40af;
}

.filter-chip.is-warn {
  background: #fef3c7;
  color: #92400e;
}

.paste-textarea {
  width: 100%;
  box-sizing: border-box;
  padding: 12px 14px;
  border: 1.5px dashed #94a3b8;
  border-radius: 10px;
  background: #f8fafc;
  color: #0f172a;
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  font-size: 0.82rem;
  line-height: 1.55;
  resize: vertical;
  outline: none;
}

.paste-textarea:focus {
  border-color: #2563eb;
  border-style: solid;
  background: #ffffff;
  box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.1);
}

.paste-textarea:disabled {
  background: #f1f5f9;
  color: #94a3b8;
  cursor: not-allowed;
}

.summary-chips {
  display: inline-flex;
  flex-wrap: wrap;
  gap: 6px;
}

.chip-ok,
.chip-warn,
.chip-bad {
  padding: 4px 10px;
  border-radius: 999px;
  font-size: 0.74rem;
  font-weight: 700;
}

.chip-ok { background: #ecfdf5; color: #047857; border: 1px solid #a7f3d0; }
.chip-warn { background: #fffbeb; color: #b45309; border: 1px solid #fde68a; }
.chip-bad { background: #fef2f2; color: #b91c1c; border: 1px solid #fecaca; }

.alert-banner {
  padding: 10px 14px;
  border-radius: 9px;
  font-size: 0.82rem;
  font-weight: 600;
}

.alert-banner.is-info { background: #eff6ff; border: 1px solid #bfdbfe; color: #1e40af; }
.alert-banner.is-error { background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; }

.empty-box {
  border: 1px dashed #cbd5e1;
  border-radius: 10px;
  background: #f8fafc;
  padding: 26px 16px;
  text-align: center;
  color: #64748b;
  font-size: 0.86rem;
}

.preview-table-scroll {
  max-height: 440px;
  overflow: auto;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
  background: #ffffff;
}

.paste-table {
  width: 100%;
  border-collapse: separate;
  border-spacing: 0;
  font-size: 0.82rem;
  color: #0f172a;
}

.paste-table thead th {
  position: sticky;
  top: 0;
  z-index: 2;
  background: #0f766e;
  color: #ffffff;
  font-weight: 700;
  font-size: 0.74rem;
  padding: 10px 12px;
  text-align: left;
  white-space: nowrap;
}

.paste-table tbody td {
  padding: 9px 12px;
  border-bottom: 1px solid #f1f5f9;
  vertical-align: middle;
}

.paste-table tbody tr.is-row-warn td { background: #fffbeb; }
.paste-table tbody tr.is-row-bad td { background: #fef2f2; }

.col-no { width: 46px; text-align: center !important; }
.col-act { width: 82px; text-align: center !important; }
.num { text-align: right !important; white-space: nowrap; }

.agent-cell {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.agent-meta {
  font-size: 0.72rem;
  color: #b45309;
}

.status-badge {
  display: inline-flex;
  align-items: center;
  padding: 2px 8px;
  border-radius: 999px;
  font-size: 0.7rem;
  font-weight: 700;
  white-space: nowrap;
}

.status-badge.is-ok { background: #ecfdf5; color: #047857; }
.status-badge.is-warn { background: #fef3c7; color: #92400e; }
.status-badge.is-bad { background: #fee2e2; color: #b91c1c; }

.cell-input {
  width: 96px;
  height: 32px;
  padding: 0 8px;
  border: 1px solid #cbd5e1;
  border-radius: 6px;
  text-align: right;
  font-size: 0.8rem;
  font-weight: 600;
  background: #ffffff;
}

.cell-input:focus {
  border-color: #2563eb;
  outline: none;
}

.btn-del-row {
  padding: 4px 10px;
  border: 1px solid #fecaca;
  border-radius: 6px;
  background: #fef2f2;
  color: #b91c1c;
  font-size: 0.72rem;
  font-weight: 700;
  cursor: pointer;
}

.card-foot {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  padding-top: 8px;
  border-top: 1px solid #e2e8f0;
}

.foot-hint {
  font-size: 0.78rem;
  color: #64748b;
}

.foot-actions {
  display: inline-flex;
  gap: 8px;
}

.btn-primary,
.btn-outline {
  height: 38px;
  padding: 0 16px;
  border-radius: 8px;
  font-size: 0.82rem;
  font-weight: 700;
  cursor: pointer;
  white-space: nowrap;
  width: auto !important;
}

.btn-primary {
  border: none;
  background: #2563eb;
  color: #ffffff;
}

.btn-primary:hover:not(:disabled) { background: #1d4ed8; }
.btn-primary:disabled { background: #94a3b8; opacity: 0.7; cursor: not-allowed; }

.btn-outline {
  border: 1px solid #cbd5e1;
  background: #ffffff;
  color: #334155;
}

.btn-outline:hover:not(:disabled) { background: #f1f5f9; }
.btn-outline:disabled { opacity: 0.6; cursor: not-allowed; }

@media (max-width: 780px) {
  .picker-grid {
    grid-template-columns: 1fr;
  }
}
</style>
