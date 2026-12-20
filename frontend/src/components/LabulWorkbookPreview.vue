<script setup>
import { computed, ref, watch } from 'vue';

const props = defineProps({
  sheets: {
    type: Array,
    default: () => [],
  },
  entries: {
    type: Array,
    default: () => [],
  },
  researchSummary: {
    type: Object,
    default: null,
  },
  sourceSheet: {
    type: String,
    default: '',
  },
  title: {
    type: String,
    default: '',
  },
  periodLabel: {
    type: String,
    default: '',
  },
  hasFile: {
    type: Boolean,
    default: false,
  },
  downloadingFile: {
    type: Boolean,
    default: false,
  },
  initialViewMode: {
    type: String,
    default: 'summary', // 'summary' | 'sheets' | 'layanan'
  },
});

const emit = defineEmits(['download-file']);

const viewMode = ref(props.initialViewMode || 'summary');
const activeSheetIdx = ref(0);
const searchNaker = ref('');
const filterLayanan = ref('');
const filterEligibility = ref('all'); // 'all' | 'blocked' | 'eligible'
const rawSheetSearch = ref('');
const showResearchDetails = ref(true);

watch(
  () => props.sheets,
  (next) => {
    if (!Array.isArray(next) || activeSheetIdx.value >= next.length) {
      activeSheetIdx.value = 0;
    }
  }
);

const nakerStats = computed(() => {
  if (props.researchSummary?.naker_stats) {
    return props.researchSummary.naker_stats;
  }
  const list = props.entries || [];
  const blocked = list.filter(e => Number(e.kehadiran_pct ?? 100) < 100 || Number(e.ketepatan_hadir_pct ?? 100) < 100).length;
  return {
    total_nakers: list.length,
    active_hk_count: list.filter(e => Number(e.total_hari_kerja ?? 0) > 0).length || list.length,
    zero_hk_count: list.filter(e => Number(e.total_hari_kerja ?? 0) === 0).length,
    eligible_cuti_count: list.length - blocked,
    blocked_cuti_count: blocked,
    kehadiran_tanpa_cuti_below_100: list.filter(e => Number(e.kehadiran_pct ?? 100) < 100).length,
    kehadiran_dengan_cuti_below_100: list.filter(e => Number(e.kehadiran_dengan_cuti_pct ?? e.kehadiran_pct ?? 100) < 100).length,
    ketepatan_hadir_below_100: list.filter(e => Number(e.ketepatan_hadir_pct ?? 100) < 100).length,
    weighted_kehadiran_pct: null,
    weighted_kehadiran_cuti_pct: null,
    weighted_ketepatan_pct: null,
    sums: null,
  };
});

const availableLayanans = computed(() => {
  const set = new Set();
  for (const e of props.entries || []) {
    if (e.layanan) set.add(e.layanan);
  }
  return Array.from(set).sort((a, b) => a.localeCompare(b));
});

function isRowEligibleCuti(row) {
  return Number(row.kehadiran_pct ?? 100) >= 100 && Number(row.ketepatan_hadir_pct ?? 100) >= 100;
}

const filteredEntries = computed(() => {
  let list = props.entries || [];
  if (filterEligibility.value === 'blocked') {
    list = list.filter(r => !isRowEligibleCuti(r));
  } else if (filterEligibility.value === 'eligible') {
    list = list.filter(r => isRowEligibleCuti(r));
  }
  if (filterLayanan.value) {
    const layLower = filterLayanan.value.trim().toLowerCase();
    list = list.filter(r => (r.layanan || '').trim().toLowerCase() === layLower);
  }
  const q = searchNaker.value.trim().toLowerCase();
  if (q) {
    list = list.filter(r =>
      (r.nama || '').toLowerCase().includes(q)
      || (r.username_sip || '').toLowerCase().includes(q)
      || (r.layanan || '').toLowerCase().includes(q)
      || (r.catatan || '').toLowerCase().includes(q)
    );
  }
  return list;
});

const activeSheet = computed(() => {
  if (!Array.isArray(props.sheets) || props.sheets.length === 0) return null;
  return props.sheets[activeSheetIdx.value] || props.sheets[0];
});

const activeSheetMergeLookup = computed(() => {
  const sheet = activeSheet.value;
  const origins = new Map();
  const covered = new Set();
  if (!sheet || !Array.isArray(sheet.merges)) {
    return { origins, covered };
  }
  for (const m of sheet.merges) {
    const sr = Number(m.start_row);
    const sc = Number(m.start_col);
    const er = Number(m.end_row);
    const ec = Number(m.end_col);
    origins.set(`${sr}:${sc}`, {
      rowspan: Math.max(1, er - sr + 1),
      colspan: Math.max(1, ec - sc + 1),
    });
    for (let r = sr; r <= er; r++) {
      for (let c = sc; c <= ec; c++) {
        if (r === sr && c === sc) continue;
        covered.add(`${r}:${c}`);
      }
    }
  }
  return { origins, covered };
});

const activeSheetIsMainMatrix = computed(() => {
  const sheet = activeSheet.value;
  return Boolean(sheet && sheet.row_count > 60 && sheet.col_count >= 25);
});

const activeSheetPercentMeta = computed(() => {
  const sheet = activeSheet.value;
  const cols = new Set(sheet?.percent_cols || []);
  const rows = new Set(sheet?.percent_rows || []);
  const extra = new Set(sheet?.extra_percent_cells || []);

  // Fallback jika data lama tidak membawa percent_cols: deteksi dari header '%TASE' atau '%'
  if (cols.size === 0 && Array.isArray(sheet?.rows)) {
    const hdrLimit = Math.min(5, sheet.rows.length);
    for (let r = 0; r < hdrLimit; r++) {
      const row = sheet.rows[r] || [];
      for (let c = 0; c < row.length; c++) {
        const hdrTxt = String(row[c] ?? '').toUpperCase();
        if (hdrTxt.includes('%TASE') || hdrTxt.includes('% KEHADIRAN') || hdrTxt.includes('% KETEPATAN') || hdrTxt.includes('PERSENTASE')) {
          cols.add(c);
        }
      }
    }
  }

  return { cols, rows, extra };
});

function toNumericCell(val) {
  if (typeof val === 'number' && Number.isFinite(val)) return val;
  if (typeof val === 'string') {
    const t = val.trim();
    if (t !== '' && /^-?\d+(\.\d+)?$/.test(t)) {
      const n = Number(t);
      if (Number.isFinite(n)) return n;
    }
  }
  return null;
}

const activeSheetRowsWithIndex = computed(() => {
  const sheet = activeSheet.value;
  if (!sheet || !Array.isArray(sheet.rows)) return [];

  const q = rawSheetSearch.value.trim().toLowerCase();
  const isMainMatrix = sheet.row_count > 60 && sheet.col_count >= 25;
  const headerRowsCount = isMainMatrix ? 4 : 0;

  return sheet.rows
    .map((cells, rIdx) => ({ rIdx, cells }))
    .filter(({ rIdx, cells }) => {
      if (!q) return true;
      if (rIdx < headerRowsCount) return true;
      const firstCell = String(cells?.[0] ?? '').toUpperCase();
      if (firstCell === 'TOTAL' || firstCell === 'TOTAL SDM' || firstCell.startsWith('PERSENTASE')) {
        return true;
      }
      return (cells || []).some(v => String(v ?? '').toLowerCase().includes(q));
    });
});

function getCellMergeSpan(rIdx, cIdx) {
  return activeSheetMergeLookup.value.origins.get(`${rIdx}:${cIdx}`) || null;
}

function isCellCoveredByMerge(rIdx, cIdx) {
  return activeSheetMergeLookup.value.covered.has(`${rIdx}:${cIdx}`);
}

function isPercentCell(rIdx, cIdx) {
  const meta = activeSheetPercentMeta.value;
  return meta.cols.has(cIdx) || meta.rows.has(rIdx) || meta.extra.has(`${rIdx}:${cIdx}`);
}

function formatRawSheetCell(val, rIdx, cIdx) {
  if (val === null || val === undefined || val === '') return '';
  const num = toNumericCell(val);
  if (num !== null) {
    if (isPercentCell(rIdx, cIdx)) {
      return `${(num * 100).toFixed(2)}%`;
    }
    if (!Number.isInteger(num)) {
      return Number(num.toFixed(2)).toString();
    }
    return String(num);
  }
  return String(val);
}

function getRawCellFormula(rIdx, cIdx) {
  return activeSheet.value?.formulas?.[`${rIdx}:${cIdx}`] || null;
}

function getRawCellClass(val, rIdx, cIdx) {
  const classes = [];
  const str = String(val ?? '').trim().toUpperCase();

  const sheet = activeSheet.value;
  const isMainMatrix = activeSheetIsMainMatrix.value;
  const isHeader = isMainMatrix ? rIdx < 4 : rIdx < 2;
  if (isHeader) {
    classes.push('raw-hdr-cell');
    const span = getCellMergeSpan(rIdx, cIdx);
    if (span && span.colspan >= 5 && rIdx < 3) {
      classes.push('raw-merged-banner');
    }
    return classes;
  }

  const firstCell = String(sheet?.rows?.[rIdx]?.[0] ?? '').toUpperCase();
  if (firstCell.startsWith('TOTAL') || firstCell.startsWith('PERSENTASE')) {
    classes.push('raw-total-cell');
  }

  const num = toNumericCell(val);
  if (num !== null && isPercentCell(rIdx, cIdx)) {
    const pct = num * 100;
    classes.push('raw-pct-cell');
    if (isMainMatrix && (cIdx === 55 || cIdx === 57)) {
      classes.push(pct < 100 ? 'raw-pct-fail' : 'raw-pct-ok');
    }
  } else if (isMainMatrix && cIdx >= 7 && cIdx <= 36 && str !== '') {
    if (str === 'L') classes.push('shift-cell-off');
    else if (str === 'SAKIT' || str === 'ALPHA' || str === 'IZIN') classes.push('shift-cell-absent');
    else if (str === 'CUTI' || str === 'CTD' || str === 'CTSK') classes.push('shift-cell-leave');
    else if (str === 'RESIGN') classes.push('shift-cell-resign');
    else if (str.startsWith('TR')) classes.push('shift-cell-train');
  }

  if (getRawCellFormula(rIdx, cIdx)) {
    classes.push('has-formula-cell');
  }
  return classes;
}

function isStickyCol(cIdx) {
  return activeSheetIsMainMatrix.value && (cIdx === 0 || cIdx === 1);
}

const crossChecks = computed(() => props.researchSummary?.cross_checks || null);
const lateNakers = computed(() => props.researchSummary?.late_nakers || []);
const unmatchedUsers = computed(() => props.researchSummary?.unmatched_users || []);
const circularFormulas = computed(() => props.researchSummary?.circular_formulas || []);
const layananBreakdown = computed(() => props.researchSummary?.layanan_breakdown || []);
const zeroHkNakers = computed(() => props.researchSummary?.zero_hk_nakers || []);

const hasMatrixMetrics = computed(() => {
  return (props.entries || []).some(e => Number(e.total_hari_kerja ?? 0) > 0 || Number(e.rsgn_days ?? 0) > 0);
});
</script>

<template>
  <div class="lwp-wrap">
    <!-- Top Header & Actions -->
    <div class="lwp-head">
      <div class="lwp-head-left">
        <div class="lwp-chips">
          <span v-if="periodLabel || researchSummary?.period_detected?.label" class="lwp-chip is-navy">
            📅 {{ periodLabel || researchSummary?.period_detected?.label }}
          </span>
          <span v-if="researchSummary?.period_detected?.site" class="lwp-chip is-indigo">
            📍 SITE {{ researchSummary.period_detected.site }}
          </span>
          <span v-if="sourceSheet" class="lwp-chip">
            📄 Sheet Utama: <strong>{{ sourceSheet }}</strong>
          </span>
          <span class="lwp-chip">
            📚 {{ sheets.length }} Sheet Terbaca
          </span>
        </div>
        <h4 v-if="title" class="lwp-title">{{ title }}</h4>
      </div>

      <div class="lwp-head-actions">
        <div class="lwp-mode-switch" role="tablist">
          <button
            type="button"
            class="lwp-mode-btn"
            :class="{ active: viewMode === 'summary' }"
            @click="viewMode = 'summary'"
          >
            📋 Ringkasan &amp; Parameter Cuti ({{ entries.length }})
          </button>
          <button
            type="button"
            class="lwp-mode-btn"
            :class="{ active: viewMode === 'sheets' }"
            @click="viewMode = 'sheets'"
          >
            📑 Preview Per Sheet ({{ sheets.length }})
          </button>
          <button
            v-if="layananBreakdown.length > 0"
            type="button"
            class="lwp-mode-btn"
            :class="{ active: viewMode === 'layanan' }"
            @click="viewMode = 'layanan'"
          >
            📊 Per Layanan ({{ layananBreakdown.length }})
          </button>
        </div>

        <button
          v-if="hasFile"
          type="button"
          class="lwp-download-btn"
          :disabled="downloadingFile"
          @click="emit('download-file')"
        >
          {{ downloadingFile ? 'Mengunduh...' : '⬇ Unduh Excel Asli' }}
        </button>
      </div>
    </div>

    <!-- KPI Research Strip -->
    <div class="lwp-kpi-grid">
      <div class="lwp-kpi is-blue" @click="viewMode = 'summary'; filterEligibility = 'all'">
        <span class="kpi-lbl">TOTAL NAKER LABUL</span>
        <strong class="kpi-val">{{ nakerStats.total_nakers }}</strong>
        <small class="kpi-sub">
          {{ nakerStats.active_hk_count }} aktif HK &bull; {{ nakerStats.zero_hk_count }} HK = 0
        </small>
      </div>

      <div class="lwp-kpi is-green" @click="viewMode = 'summary'; filterEligibility = 'eligible'">
        <span class="kpi-lbl">BOLEH CUTI TAHUNAN (100%)</span>
        <strong class="kpi-val">{{ nakerStats.eligible_cuti_count }}</strong>
        <small class="kpi-sub">Kehadiran Tanpa Cuti = 100% &amp; Ketepatan = 100%</small>
      </div>

      <div class="lwp-kpi is-red" @click="viewMode = 'summary'; filterEligibility = 'blocked'">
        <span class="kpi-lbl">TERBLOKIR CUTI (&lt; 100%)</span>
        <strong class="kpi-val">{{ nakerStats.blocked_cuti_count }}</strong>
        <small class="kpi-sub">
          Khd &lt;100%: {{ nakerStats.kehadiran_tanpa_cuti_below_100 }} &bull; Ktptn &lt;100%: {{ nakerStats.ketepatan_hadir_below_100 }}
        </small>
      </div>

      <div class="lwp-kpi is-slate">
        <span class="kpi-lbl">CAPAIAN SITE (TERTIMBANG)</span>
        <strong class="kpi-val">
          {{ nakerStats.weighted_kehadiran_pct !== null ? `${nakerStats.weighted_kehadiran_pct}%` : '-' }}
        </strong>
        <small class="kpi-sub">
          Ketepatan: {{ nakerStats.weighted_ketepatan_pct ?? '-' }}% &bull; Incl Cuti: {{ nakerStats.weighted_kehadiran_cuti_pct ?? '-' }}%
        </small>
      </div>
    </div>

    <!-- Research & Cross-Sheet Reconciliation Drawer -->
    <div v-if="researchSummary" class="lwp-research-card">
      <div class="lwp-research-head" @click="showResearchDetails = !showResearchDetails">
        <div class="lwp-research-title">
          <span>🔬 Hasil Research &amp; Validasi Silang Antar-Sheet</span>
          <span v-if="crossChecks?.kehadiran?.is_matched" class="lwp-mini-pill is-ok">
            ✓ Sheet KEHADIRAN Sinkron ({{ crossChecks.kehadiran.hari_penugasan?.toLocaleString('id-ID') }} HK)
          </span>
          <span v-if="crossChecks?.sdm?.is_matched" class="lwp-mini-pill is-ok">
            ✓ Sheet SDM Sinkron ({{ crossChecks.sdm.sdm_total }} Naker)
          </span>
          <span v-if="circularFormulas.length > 0" class="lwp-mini-pill is-warn">
            ⚠ {{ circularFormulas.length }} Formula Sirkular Ditangani Aman
          </span>
        </div>
        <button type="button" class="lwp-toggle-btn">
          {{ showResearchDetails ? '▲ Sembunyikan' : '▼ Tampilkan Detail Research' }}
        </button>
      </div>

      <div v-if="showResearchDetails" class="lwp-research-body">
        <div class="lwp-research-cols">
          <!-- Validasi Silang Sheet -->
          <div class="lwp-res-box">
            <h5>1. Rekonsiliasi Per Sheet</h5>
            <ul class="lwp-res-list">
              <li v-for="so in researchSummary.sheets_overview" :key="'so-' + so.name">
                <strong>{{ so.name }}</strong>: {{ so.row_count }} baris &times; {{ so.col_count }} kolom
                <span v-if="so.formula_count">({{ so.formula_count }} formula dievaluasi)</span>
              </li>
              <li v-if="crossChecks?.kehadiran">
                <strong>Cross-Check KEHADIRAN ({{ crossChecks.kehadiran.bulan }})</strong>:
                Penugasan {{ crossChecks.kehadiran.hari_penugasan }} vs Labul {{ crossChecks.kehadiran.labul_hari_kerja }}
                &mdash; <span :class="crossChecks.kehadiran.is_matched ? 'text-ok' : 'text-fail'">
                  {{ crossChecks.kehadiran.is_matched ? '✓ Cocok 100%' : '⚠ Ada Selisih' }}
                </span>
              </li>
              <li v-if="crossChecks?.sdm">
                <strong>Cross-Check SDM ({{ crossChecks.sdm.bulan }})</strong>:
                Total SDM {{ crossChecks.sdm.sdm_total }} vs Naker Aktif HK {{ crossChecks.sdm.active_hk_count }}
                &mdash; <span :class="crossChecks.sdm.is_matched ? 'text-ok' : 'text-fail'">
                  {{ crossChecks.sdm.is_matched ? '✓ Cocok 100%' : '⚠ Selisih' }}
                </span>
              </li>
              <li v-if="crossChecks?.turnover">
                <strong>TURN OVER</strong>: {{ crossChecks.turnover.total_events }} riwayat mutasi/resign/new-hire tercatat
                <span v-if="crossChecks.turnover.month_events?.length">
                  (Bulan ini: {{ crossChecks.turnover.month_events.map(ev => `${ev.nama} [${ev.type}]`).join(', ') }})
                </span>
              </li>
            </ul>
          </div>

          <!-- Temuan & Anomali -->
          <div class="lwp-res-box">
            <h5>2. Temuan Data &amp; Anomali</h5>
            <ul class="lwp-res-list">
              <li v-if="nakerStats.sums">
                <strong>Akumulasi Ketidakhadiran</strong>:
                SK {{ nakerStats.sums.sk }} &bull; IZ {{ nakerStats.sums.iz }} &bull; IK {{ nakerStats.sums.ik }} &bull;
                AL {{ nakerStats.sums.al }} &bull; CUTI {{ nakerStats.sums.cuti }} &bull; CTSK {{ nakerStats.sums.ctsk }} &bull;
                CTD {{ nakerStats.sums.ctd }} &bull; Telat {{ nakerStats.sums.telat }}x
              </li>
              <li v-if="lateNakers.length > 0">
                <strong>Terlambat ({{ lateNakers.length }} Naker)</strong>:
                {{ lateNakers.map(l => `${l.nama} (${l.ketepatan_hadir_pct}%)`).join(', ') }}
              </li>
              <li v-if="zeroHkNakers.length > 0">
                <strong>HK = 0 ({{ zeroHkNakers.length }} Naker)</strong>:
                {{ zeroHkNakers.map(z => z.rsgn_days > 0 ? `${z.nama} [RESIGN ${z.rsgn_days} hr]` : `${z.nama} [Jadwal Kosong]`).join(', ') }}
              </li>
              <li v-if="unmatchedUsers.length > 0">
                <strong>Belum Terhubung Akun User ({{ unmatchedUsers.length }})</strong>:
                {{ unmatchedUsers.map(u => `${u.nama} (${u.username_sip || '-'})`).join(', ') }}
              </li>
              <li v-if="circularFormulas.length > 0">
                <strong>Formula Sirkular Excel</strong>:
                {{ circularFormulas.map(cf => `${cf.sheet}!${cf.cell} (${cf.formula})`).join(', ') }}
              </li>
            </ul>
          </div>
        </div>
      </div>
    </div>

    <!-- MODE 1: RINGKASAN NAKER & PARAMETER CUTI -->
    <div v-if="viewMode === 'summary'" class="lwp-panel">
      <div class="lwp-toolbar">
        <input
          v-model="searchNaker"
          type="text"
          placeholder="Cari nama, SIP, layanan, atau catatan telat/sakit..."
          class="lwp-search"
        />
        <select v-model="filterLayanan" class="lwp-select">
          <option value="">Semua Layanan ({{ entries.length }})</option>
          <option v-for="lay in availableLayanans" :key="'fl-' + lay" :value="lay">{{ lay }}</option>
        </select>
        <select v-model="filterEligibility" class="lwp-select">
          <option value="all">Semua Status ({{ entries.length }})</option>
          <option value="blocked">⛔ Terblokir Cuti (&lt; 100%) ({{ nakerStats.blocked_cuti_count }})</option>
          <option value="eligible">✓ Boleh Cuti (100%) ({{ nakerStats.eligible_cuti_count }})</option>
        </select>
        <span class="lwp-count-info">Menampilkan <strong>{{ filteredEntries.length }}</strong> naker</span>
      </div>

      <div class="lwp-table-scroll">
        <table class="lwp-table">
          <thead>
            <tr>
              <th>No</th>
              <th>Nama Pegawai</th>
              <th>SIP</th>
              <th>Layanan / Jabatan</th>
              <template v-if="hasMatrixMetrics">
                <th>HK</th>
                <th>SK</th>
                <th>IZ</th>
                <th>AL</th>
                <th>CUTI</th>
                <th>CTSK</th>
                <th>CTD</th>
                <th>Telat</th>
              </template>
              <th v-else>Telat (Mnt)</th>
              <th>% Khd (Tanpa Cuti)</th>
              <th v-if="hasMatrixMetrics">% Khd (Incl Cuti)</th>
              <th>% Ketepatan Hadir</th>
              <th>Keterangan Telat / Sakit / CTD</th>
              <th>Syarat Cuti Tahunan</th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="filteredEntries.length === 0">
              <td :colspan="hasMatrixMetrics ? 17 : 9" class="lwp-empty-row">
                Tidak ada naker yang sesuai filter.
              </td>
            </tr>
            <tr
              v-for="(row, idx) in filteredEntries"
              :key="'sum-' + idx + '-' + (row.norm_nama || row.nama)"
              :class="{ 'is-blocked-row': !isRowEligibleCuti(row) }"
            >
              <td>{{ idx + 1 }}</td>
              <td class="td-left">
                <strong>{{ row.nama }}</strong>
                <span v-if="row.matched_user === false" class="lwp-badge-new" title="Belum ada akun User di database">Non-Akun</span>
              </td>
              <td class="td-mono">{{ row.username_sip || '-' }}</td>
              <td class="td-left">{{ row.layanan || '-' }}</td>
              <template v-if="hasMatrixMetrics">
                <td>{{ row.total_hari_kerja ?? 0 }}</td>
                <td :class="{ 'text-fail font-bold': (row.sk_days ?? 0) > 0 }">{{ row.sk_days ?? 0 }}</td>
                <td :class="{ 'text-fail font-bold': (row.iz_days ?? 0) > 0 }">{{ row.iz_days ?? 0 }}</td>
                <td :class="{ 'text-fail font-bold': (row.al_days ?? 0) > 0 }">{{ row.al_days ?? 0 }}</td>
                <td>{{ row.cuti_days ?? 0 }}</td>
                <td>{{ row.ctsk_days ?? 0 }}</td>
                <td>{{ row.ctd_days ?? 0 }}</td>
                <td :class="{ 'text-fail font-bold': (row.jumlah_telat ?? 0) > 0 }">{{ row.jumlah_telat ?? 0 }}x</td>
              </template>
              <td v-else>{{ row.total_late_minutes ?? 0 }} mnt</td>
              <td :class="Number(row.kehadiran_pct) >= 100 ? 'text-ok' : 'text-fail'">
                <strong>{{ row.kehadiran_pct }}%</strong>
              </td>
              <td v-if="hasMatrixMetrics" class="text-muted">
                {{ row.kehadiran_dengan_cuti_pct ?? row.kehadiran_pct }}%
              </td>
              <td :class="Number(row.ketepatan_hadir_pct) >= 100 ? 'text-ok' : 'text-fail'">
                <strong>{{ row.ketepatan_hadir_pct }}%</strong>
              </td>
              <td class="td-left td-note" :title="row.catatan || ''">{{ row.catatan || '-' }}</td>
              <td>
                <span v-if="isRowEligibleCuti(row)" class="status-pill is-ok">✓ Boleh Cuti + REQ OFF</span>
                <span v-else class="status-pill is-blocked">⛔ Hanya Request OFF</span>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- MODE 2: PREVIEW PER SHEET (RAW EXCEL WORKBOOK) -->
    <div v-else-if="viewMode === 'sheets'" class="lwp-panel">
      <div class="lwp-sheet-tabs-bar">
        <div class="lwp-sheet-tabs">
          <button
            v-for="(sh, sIdx) in sheets"
            :key="'sh-tab-' + sh.name"
            type="button"
            class="lwp-sheet-tab"
            :class="{ active: activeSheetIdx === sIdx }"
            @click="activeSheetIdx = sIdx"
          >
            <span>📄 {{ sh.name }}</span>
            <small>{{ sh.row_count }}&times;{{ sh.col_count }}</small>
          </button>
        </div>

        <div class="lwp-sheet-tools">
          <input
            v-model="rawSheetSearch"
            type="text"
            placeholder="Filter baris di sheet ini..."
            class="lwp-search-xs"
          />
          <span v-if="activeSheet?.formula_count" class="lwp-formula-badge" title="Arahkan kursor ke sel bertanda fx untuk melihat formula Excel asli">
            fx {{ activeSheet.formula_count }} formula
          </span>
        </div>
      </div>

      <div v-if="!activeSheet" class="lwp-empty-row">Tidak ada data sheet untuk ditampilkan.</div>
      <div v-else class="lwp-raw-scroll">
        <table class="lwp-raw-table" :class="{ 'is-main-matrix': activeSheetIsMainMatrix }">
          <tbody>
            <tr v-for="rowItem in activeSheetRowsWithIndex" :key="'rw-' + activeSheet.name + '-' + rowItem.rIdx">
              <td class="raw-row-num">{{ rowItem.rIdx + 1 }}</td>
              <template v-for="(cellVal, cIdx) in rowItem.cells" :key="'c-' + rowItem.rIdx + '-' + cIdx">
                <td
                  v-if="!isCellCoveredByMerge(rowItem.rIdx, cIdx)"
                  :rowspan="getCellMergeSpan(rowItem.rIdx, cIdx)?.rowspan || 1"
                  :colspan="getCellMergeSpan(rowItem.rIdx, cIdx)?.colspan || 1"
                  :class="[
                    ...getRawCellClass(cellVal, rowItem.rIdx, cIdx),
                    isStickyCol(cIdx) && !(getCellMergeSpan(rowItem.rIdx, cIdx)?.colspan > 1) ? `raw-sticky-col-${cIdx}` : '',
                  ]"
                  :title="getRawCellFormula(rowItem.rIdx, cIdx) ? `Formula: ${getRawCellFormula(rowItem.rIdx, cIdx)}` : undefined"
                >
                  {{ formatRawSheetCell(cellVal, rowItem.rIdx, cIdx) }}
                </td>
              </template>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- MODE 3: REKAP PER LAYANAN -->
    <div v-else class="lwp-panel">
      <div class="lwp-table-scroll">
        <table class="lwp-table">
          <thead>
            <tr>
              <th>No</th>
              <th>Layanan / Jabatan</th>
              <th>Total Naker</th>
              <th>Boleh Cuti (100%)</th>
              <th>Terblokir Cuti (&lt;100%)</th>
              <th>Rata-rata Kehadiran</th>
              <th>Rata-rata Ketepatan</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="(lb, idx) in layananBreakdown" :key="'lb-' + lb.layanan">
              <td>{{ idx + 1 }}</td>
              <td class="td-left"><strong>{{ lb.layanan }}</strong></td>
              <td>{{ lb.total }}</td>
              <td class="text-ok"><strong>{{ lb.eligible }}</strong></td>
              <td :class="lb.blocked > 0 ? 'text-fail font-bold' : ''">{{ lb.blocked }}</td>
              <td :class="lb.avg_kehadiran >= 100 ? 'text-ok' : 'text-fail'"><strong>{{ lb.avg_kehadiran }}%</strong></td>
              <td :class="lb.avg_ketepatan >= 100 ? 'text-ok' : 'text-fail'"><strong>{{ lb.avg_ketepatan }}%</strong></td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</template>

<style scoped>
.lwp-wrap {
  display: flex;
  flex-direction: column;
  gap: 12px;
}
.lwp-head {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  flex-wrap: wrap;
  gap: 10px;
}
.lwp-chips {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}
.lwp-chip {
  font-size: 0.72rem;
  font-weight: 700;
  padding: 3px 9px;
  border-radius: 999px;
  background: #f1f5f9;
  color: #334155;
}
.lwp-chip.is-navy { background: #dbeafe; color: #1e40af; }
.lwp-chip.is-indigo { background: #ede9fe; color: #5b21b6; }
.lwp-title {
  margin: 6px 0 0;
  font-size: 0.98rem;
  font-weight: 800;
  color: #0f172a;
}
.lwp-head-actions {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
}
.lwp-mode-switch {
  display: inline-flex;
  flex-wrap: wrap;
  background: #f1f5f9;
  padding: 3px;
  border-radius: 9px;
  gap: 3px;
}
.lwp-mode-btn {
  padding: 6px 11px;
  border-radius: 7px;
  border: none;
  background: transparent;
  color: #475569;
  font-size: 0.75rem;
  font-weight: 700;
  cursor: pointer;
}
.lwp-mode-btn.active {
  background: #ffffff;
  color: #1d4ed8;
  box-shadow: 0 1px 3px rgba(15, 23, 42, 0.12);
}
.lwp-download-btn {
  padding: 7px 12px;
  border-radius: 8px;
  border: 1px solid #cbd5e1;
  background: #ffffff;
  color: #0f172a;
  font-size: 0.75rem;
  font-weight: 700;
  cursor: pointer;
}
.lwp-download-btn:hover:not(:disabled) {
  background: #f8fafc;
}

.lwp-kpi-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(190px, 1fr));
  gap: 10px;
}
.lwp-kpi {
  padding: 10px 13px;
  border-radius: 11px;
  border: 1px solid #e2e8f0;
  background: #f8fafc;
  display: flex;
  flex-direction: column;
  gap: 2px;
  cursor: pointer;
}
.lwp-kpi.is-blue { border-left: 4px solid #2563eb; background: #eff6ff; }
.lwp-kpi.is-green { border-left: 4px solid #059669; background: #ecfdf5; }
.lwp-kpi.is-red { border-left: 4px solid #dc2626; background: #fef2f2; }
.lwp-kpi.is-slate { border-left: 4px solid #475569; background: #f8fafc; cursor: default; }
.kpi-lbl { font-size: 0.68rem; font-weight: 800; color: #475569; }
.kpi-val { font-size: 1.25rem; font-weight: 800; color: #0f172a; }
.kpi-sub { font-size: 0.7rem; color: #64748b; }

.lwp-research-card {
  border: 1px solid #cbd5e1;
  border-radius: 11px;
  background: #f8fafc;
  overflow: hidden;
}
.lwp-research-head {
  padding: 9px 13px;
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  cursor: pointer;
  background: #f1f5f9;
}
.lwp-research-title {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px;
  font-size: 0.78rem;
  font-weight: 800;
  color: #0f172a;
}
.lwp-mini-pill {
  font-size: 0.68rem;
  padding: 2px 8px;
  border-radius: 999px;
  font-weight: 700;
}
.lwp-mini-pill.is-ok { background: #dcfce7; color: #166534; }
.lwp-mini-pill.is-warn { background: #fef3c7; color: #92400e; }
.lwp-toggle-btn {
  background: transparent;
  border: none;
  color: #1d4ed8;
  font-size: 0.72rem;
  font-weight: 700;
  cursor: pointer;
}
.lwp-research-body {
  padding: 11px 14px;
  border-top: 1px solid #e2e8f0;
}
.lwp-research-cols {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(290px, 1fr));
  gap: 12px;
}
.lwp-res-box h5 {
  margin: 0 0 6px;
  font-size: 0.78rem;
  font-weight: 800;
  color: #1e293b;
}
.lwp-res-list {
  margin: 0;
  padding-left: 16px;
  display: flex;
  flex-direction: column;
  gap: 4px;
  font-size: 0.73rem;
  color: #334155;
}

.lwp-toolbar {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  margin-bottom: 10px;
}
.lwp-search,
.lwp-select,
.lwp-search-xs {
  height: 33px;
  padding: 0 10px;
  border: 1px solid #cbd5e1;
  border-radius: 8px;
  font-size: 0.77rem;
  background: #ffffff;
  color: #0f172a;
}
.lwp-search { min-width: 240px; flex: 1; max-width: 340px; }
.lwp-search-xs { min-width: 190px; }
.lwp-count-info {
  margin-left: auto;
  font-size: 0.75rem;
  color: #64748b;
}

.lwp-table-scroll,
.lwp-raw-scroll {
  max-height: 490px;
  overflow: auto;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
  background: #ffffff;
}
.lwp-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 0.76rem;
}
.lwp-table th,
.lwp-table td {
  padding: 7px 8px;
  border-bottom: 1px solid #e2e8f0;
  text-align: center;
  white-space: nowrap;
}
.lwp-table thead th {
  position: sticky;
  top: 0;
  z-index: 2;
  background: #0f766e;
  color: #ffffff;
  font-weight: 800;
}
.lwp-table td.td-left { text-align: left; white-space: normal; }
.lwp-table td.td-mono { font-family: monospace; font-size: 0.72rem; color: #475569; }
.lwp-table td.td-note { max-width: 240px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.lwp-table tr.is-blocked-row { background: #fff5f5; }
.lwp-empty-row { padding: 20px; text-align: center; color: #64748b; font-size: 0.8rem; }

.lwp-badge-new {
  margin-left: 5px;
  padding: 1px 6px;
  border-radius: 999px;
  font-size: 0.62rem;
  font-weight: 800;
  background: #fef3c7;
  color: #92400e;
}
.text-ok { color: #047857; }
.text-fail { color: #dc2626; }
.text-muted { color: #64748b; }
.font-bold { font-weight: 700; }

.status-pill {
  display: inline-block;
  padding: 2px 8px;
  border-radius: 999px;
  font-size: 0.69rem;
  font-weight: 800;
}
.status-pill.is-ok { background: #ecfdf5; color: #047857; border: 1px solid #a7f3d0; }
.status-pill.is-blocked { background: #fef2f2; color: #b91c1c; border: 1px solid #fecaca; }

.lwp-sheet-tabs-bar {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  margin-bottom: 10px;
}
.lwp-sheet-tabs {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}
.lwp-sheet-tab {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 6px 11px;
  border-radius: 8px;
  border: 1px solid #cbd5e1;
  background: #f8fafc;
  color: #334155;
  font-size: 0.75rem;
  font-weight: 700;
  cursor: pointer;
}
.lwp-sheet-tab.active {
  background: #1d4ed8;
  border-color: #1d4ed8;
  color: #ffffff;
}
.lwp-sheet-tab small {
  font-size: 0.66rem;
  opacity: 0.8;
}
.lwp-sheet-tools {
  display: flex;
  align-items: center;
  gap: 8px;
}
.lwp-formula-badge {
  font-size: 0.7rem;
  font-weight: 700;
  padding: 3px 8px;
  border-radius: 7px;
  background: #eff6ff;
  color: #1d4ed8;
  border: 1px solid #bfdbfe;
}

.lwp-raw-table {
  border-collapse: collapse;
  font-size: 0.72rem;
  width: max-content;
  min-width: 100%;
}
.lwp-raw-table td {
  border: 1px solid #e2e8f0;
  padding: 4px 7px;
  white-space: nowrap;
  text-align: center;
  background: #ffffff;
  color: #0f172a;
}
.lwp-raw-table td.raw-row-num {
  position: sticky;
  left: 0;
  z-index: 3;
  background: #f1f5f9;
  color: #64748b;
  font-weight: 700;
  width: 38px;
  min-width: 38px;
  max-width: 38px;
  box-sizing: border-box;
}
.lwp-raw-table.is-main-matrix td.raw-sticky-col-0 {
  position: sticky;
  left: 38px;
  z-index: 2;
  background: #f8fafc;
  width: 48px;
  min-width: 48px;
  max-width: 48px;
  overflow: hidden;
  text-overflow: ellipsis;
  box-sizing: border-box;
}
.lwp-raw-table.is-main-matrix td.raw-sticky-col-1 {
  position: sticky;
  left: 86px;
  z-index: 2;
  background: #f8fafc;
  text-align: left;
  font-weight: 600;
}
.lwp-raw-table td.raw-hdr-cell {
  background: #0f766e !important;
  color: #ffffff !important;
  font-weight: 800;
}
.lwp-raw-table td.raw-merged-banner {
  text-align: left !important;
  padding-left: 12px !important;
}
.lwp-raw-table td.raw-total-cell {
  background: #e2e8f0 !important;
  font-weight: 800;
}
.lwp-raw-table td.raw-pct-ok {
  background: #ecfdf5;
  color: #047857;
  font-weight: 700;
}
.lwp-raw-table td.raw-pct-fail {
  background: #fef2f2;
  color: #b91c1c;
  font-weight: 800;
}
.lwp-raw-table td.shift-cell-off { background: #f1f5f9; color: #64748b; }
.lwp-raw-table td.shift-cell-absent { background: #fee2e2; color: #b91c1c; font-weight: 800; }
.lwp-raw-table td.shift-cell-leave { background: #ede9fe; color: #5b21b6; font-weight: 700; }
.lwp-raw-table td.shift-cell-resign { background: #fecdd3; color: #9f1239; font-weight: 800; }
.lwp-raw-table td.shift-cell-train { background: #fef3c7; color: #92400e; font-weight: 700; }
.lwp-raw-table td.has-formula-cell {
  text-decoration: underline dotted #2563eb;
  cursor: help;
}
</style>
