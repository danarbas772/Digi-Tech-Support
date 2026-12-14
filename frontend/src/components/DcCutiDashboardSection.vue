<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import api from '../services/api';

const monthNamesFullId = [
  'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
  'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember',
];
const monthNamesShortId = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];

const nowDate = new Date();
const currentYearDefault = nowDate.getFullYear();
const currentMonthDefault = nowDate.getMonth() + 1;

function getLocalNextMonth() {
  const start = new Date(nowDate.getFullYear(), nowDate.getMonth() + 1, 1);
  return {
    year: start.getFullYear(),
    month: start.getMonth() + 1,
    label: `${monthNamesFullId[start.getMonth()]} ${start.getFullYear()}`,
  };
}

const submissionPeriod = ref(getLocalNextMonth());
const filterMonth = ref(submissionPeriod.value.month);
const filterYear = ref(submissionPeriod.value.year);
const trendYear = ref(currentYearDefault);
const filterLayanan = ref('');
const statusScope = ref('ALL'); // 'ALL' | 'PENDING' | 'APPROVED'

const loading = ref(false);
const errorMsg = ref('');

// Interactive toggles inside cards
const applicantSearch = ref('');
const applicantTypeFilter = ref('ALL'); // 'ALL' | 'CUTI' | 'OFF'
const selectedDayFilter = ref(null); // number | null (from clicking column bar)
const pieViewMode = ref('naker'); // 'naker' | 'days'
const dailyChartMode = ref('spline'); // 'spline' | 'bar'
const showOffInTrend = ref(false);
const showOffInColumn = ref(true);

const dashboardData = ref({
  meta: {
    month: submissionPeriod.value.month,
    year: submissionPeriod.value.year,
    trend_year: currentYearDefault,
    month_name: submissionPeriod.value.label,
    days_in_month: 31,
    layanan: '',
    status_scope: 'ALL',
    submission_period: submissionPeriod.value,
    layanans: [],
  },
  my_kuota: null,
  summary: {
    all: {
      layanan: 'ALL',
      total_naker: 0,
      total_pengajuan: 0,
      cuti_pengajuan: 0,
      cuti_tahunan_pengajuan: 0,
      ctd_pengajuan: 0,
      ctsk_pengajuan: 0,
      off_pengajuan: 0,
      pending_count: 0,
      approved_count: 0,
      days_cuti_tahunan: 0,
      days_ctd: 0,
      days_ctsk: 0,
      days_cuti_all: 0,
      days_off: 0,
      days_total: 0,
      unique_naker_cuti_ctd: 0,
      unique_naker_off: 0,
      unique_naker_any: 0,
      pct_cuti_naker: 0,
    },
    filtered: {
      layanan: 'ALL',
      total_naker: 0,
      total_pengajuan: 0,
      cuti_pengajuan: 0,
      cuti_tahunan_pengajuan: 0,
      ctd_pengajuan: 0,
      ctsk_pengajuan: 0,
      off_pengajuan: 0,
      pending_count: 0,
      approved_count: 0,
      days_cuti_tahunan: 0,
      days_ctd: 0,
      days_ctsk: 0,
      days_cuti_all: 0,
      days_off: 0,
      days_total: 0,
      unique_naker_cuti_ctd: 0,
      unique_naker_off: 0,
      unique_naker_any: 0,
      pct_cuti_naker: 0,
    },
  },
  by_layanan: [],
  daily_requests: [],
  daily_stats: {
    avg_cuti_per_day: 0,
    avg_all_per_day: 0,
    peak_cuti_day: null,
    peak_all_day: null,
  },
  applicant_list: [],
  pie_stats: {
    total_naker: 0,
    naker_cuti_ctd_count: 0,
    pct_cuti_ctd_of_naker: 0,
    naker_cuti_group_count: 0,
    pct_cuti_group: 0,
    naker_ctd_group_count: 0,
    pct_ctd_group: 0,
    naker_off_only_count: 0,
    pct_off_only: 0,
    naker_off_all_count: 0,
    pct_off_all: 0,
    naker_no_request_count: 0,
    pct_no_request: 0,
    days_breakdown: {
      cuti_tahunan: 0,
      ctd: 0,
      ctsk: 0,
      off: 0,
      total: 0,
    },
  },
  monthly_trend: {
    year: currentYearDefault,
    months: [],
    peak_month: null,
    total_year_cuti_days: 0,
    total_year_ctd_days: 0,
    total_year_off_days: 0,
  },
});

const monthOptions = monthNamesFullId.map((label, idx) => ({ value: idx + 1, label }));

const trendYearOptions = computed(() => {
  return Array.from(new Set([currentYearDefault - 1, currentYearDefault, submissionPeriod.value.year, Number(filterYear.value)])).sort((a, b) => a - b);
});

const isCurrentMonth = computed(() => Number(filterMonth.value) === currentMonthDefault && Number(filterYear.value) === currentYearDefault);
const isNextMonth = computed(() => Number(filterMonth.value) === Number(submissionPeriod.value.month) && Number(filterYear.value) === Number(submissionPeriod.value.year));

const filteredApplicants = computed(() => {
  let list = dashboardData.value.applicant_list || [];
  if (selectedDayFilter.value !== null) {
    const dNum = Number(selectedDayFilter.value);
    list = list.filter(item => Array.isArray(item.days) && item.days.includes(dNum));
  }
  if (applicantTypeFilter.value === 'CUTI') {
    list = list.filter(item => item.tag !== 'L');
  } else if (applicantTypeFilter.value === 'OFF') {
    list = list.filter(item => item.tag === 'L');
  }
  const q = applicantSearch.value.trim().toLowerCase();
  if (q) {
    list = list.filter(item =>
      (item.nama || '').toLowerCase().includes(q)
      || (item.layanan || '').toLowerCase().includes(q)
      || (item.type_label || '').toLowerCase().includes(q)
      || (Array.isArray(item.dates) && item.dates.some(d => d.includes(q)))
    );
  }
  return list;
});

const dailyColumnCanvas = ref(null);
const pieChartCanvas = ref(null);
const trendLineCanvas = ref(null);

let dailyColumnInstance = null;
let pieChartInstance = null;
let trendLineInstance = null;

function destroyCharts() {
  if (dailyColumnInstance) { dailyColumnInstance.destroy(); dailyColumnInstance = null; }
  if (pieChartInstance) { pieChartInstance.destroy(); pieChartInstance = null; }
  if (trendLineInstance) { trendLineInstance.destroy(); trendLineInstance = null; }
}

function formatShortDate(dateStr) {
  if (!dateStr) return '-';
  const parts = String(dateStr).split('-');
  if (parts.length !== 3) return dateStr;
  const day = Number(parts[2]);
  const mIdx = Number(parts[1]) - 1;
  return `${day} ${monthNamesShortId[mIdx] || parts[1]}`;
}

function getTagClass(tag) {
  if (tag === 'L') return 'tag-l';
  if (tag === 'CTD') return 'tag-ctd';
  if (tag === 'CTSK') return 'tag-ctsk';
  return 'tag-cuti';
}

function getStatusBadgeClass(st) {
  if (st === 'PENDING') return 'st-pending';
  if (st === 'APPROVED_SWITCH') return 'st-switch';
  return 'st-approved';
}

function getStatusLabel(st) {
  if (st === 'PENDING') return 'Pending';
  if (st === 'APPROVED_SWITCH') return 'Switch ACC';
  return 'ACC DC';
}

async function fetchDcDashboard() {
  loading.value = true;
  errorMsg.value = '';
  try {
    const { data } = await api.get('/cuti/dc-dashboard', {
      params: {
        month: filterMonth.value,
        year: filterYear.value,
        trend_tahun: trendYear.value,
        layanan: filterLayanan.value,
        status_scope: statusScope.value,
      },
    });
    dashboardData.value = data;
    if (data?.meta?.submission_period) {
      submissionPeriod.value = data.meta.submission_period;
    }
    selectedDayFilter.value = null;
    await nextTick();
    renderAllCharts();
  } catch (err) {
    console.error('Failed to fetch DC dashboard:', err);
    errorMsg.value = err.response?.data?.message || 'Gagal memuat data Dashboard Digi DC.';
  } finally {
    loading.value = false;
  }
}

function prevMonth() {
  if (filterMonth.value === 1) {
    filterMonth.value = 12;
    filterYear.value--;
  } else {
    filterMonth.value--;
  }
  fetchDcDashboard();
}

function nextMonth() {
  if (filterMonth.value === 12) {
    filterMonth.value = 1;
    filterYear.value++;
  } else {
    filterMonth.value++;
  }
  fetchDcDashboard();
}

function jumpToCurrentMonth() {
  filterMonth.value = currentMonthDefault;
  filterYear.value = currentYearDefault;
  fetchDcDashboard();
}

function jumpToNextMonth() {
  filterMonth.value = Number(submissionPeriod.value.month);
  filterYear.value = Number(submissionPeriod.value.year);
  fetchDcDashboard();
}

function toggleLayananFilter(lay) {
  filterLayanan.value = filterLayanan.value === lay ? '' : lay;
  fetchDcDashboard();
}

function createVerticalGradient(canvasEl, topColor, bottomColor, heightHint = 300) {
  const ctx = canvasEl?.getContext?.('2d');
  if (!ctx) return topColor;
  const h = canvasEl.clientHeight || heightHint;
  const grad = ctx.createLinearGradient(0, 0, 0, h);
  grad.addColorStop(0, topColor);
  grad.addColorStop(1, bottomColor);
  return grad;
}

function buildFancyTooltip(callbacks = {}) {
  return {
    enabled: true,
    backgroundColor: 'rgba(15, 23, 42, 0.94)',
    titleColor: '#f8fafc',
    bodyColor: '#e2e8f0',
    borderColor: 'rgba(148, 163, 184, 0.28)',
    borderWidth: 1,
    cornerRadius: 12,
    padding: 12,
    boxPadding: 5,
    usePointStyle: true,
    titleFont: { size: 12, weight: 'bold' },
    bodyFont: { size: 11, weight: '600' },
    callbacks,
  };
}

function buildSoftYScale(titleText, maxDataVal = 0, stacked = false) {
  return {
    stacked,
    beginAtZero: true,
    suggestedMax: Math.max(maxDataVal + 1, 3),
    border: { display: false, dash: [4, 4] },
    grid: {
      color: 'rgba(148, 163, 184, 0.22)',
      tickLength: 0,
    },
    ticks: {
      stepSize: 1,
      precision: 0,
      padding: 8,
      color: '#64748b',
      font: { size: 11, weight: '600' },
    },
    title: {
      display: true,
      text: titleText,
      font: { size: 11, weight: 'bold' },
      color: '#64748b',
    },
  };
}

function renderDailyColumnChart() {
  if (!window.Chart || !dailyColumnCanvas.value) return;
  if (dailyColumnInstance) {
    dailyColumnInstance.destroy();
    dailyColumnInstance = null;
  }

  const canvasEl = dailyColumnCanvas.value;
  const daily = dashboardData.value.daily_requests || [];
  const labels = daily.map(d => `${d.day}`);
  const cutiSeries = daily.map(d => d.cuti_count || 0);
  const ctdSeries = daily.map(d => d.ctd_count || 0);
  const offSeries = daily.map(d => d.off_count || 0);
  const isSpline = dailyChartMode.value === 'spline';

  const peakRaw = Math.max(
    0,
    ...daily.map((d) => {
      if (isSpline) {
        return Math.max(d.cuti_count || 0, d.ctd_count || 0, showOffInColumn.value ? (d.off_count || 0) : 0);
      }
      return (d.cuti_count || 0) + (d.ctd_count || 0) + (showOffInColumn.value ? (d.off_count || 0) : 0);
    })
  );

  const makeSplineSet = (label, data, strokeColor, gradTop, gradBottom) => ({
    label,
    data,
    borderColor: strokeColor,
    backgroundColor: createVerticalGradient(canvasEl, gradTop, gradBottom, 340),
    borderWidth: 2.8,
    fill: true,
    tension: 0.42,
    cubicInterpolationMode: 'monotone',
    pointRadius: (ctx) => ((Number(ctx.raw) || 0) > 0 ? 4.5 : 0),
    pointHoverRadius: 7,
    pointHitRadius: 14,
    pointBackgroundColor: '#ffffff',
    pointBorderColor: strokeColor,
    pointBorderWidth: 2.4,
    pointHoverBackgroundColor: strokeColor,
    pointHoverBorderColor: '#ffffff',
    pointHoverBorderWidth: 2,
  });

  const makeBarSet = (label, data, gradTop, gradBottom, borderCol) => ({
    label,
    data,
    backgroundColor: createVerticalGradient(canvasEl, gradTop, gradBottom, 340),
    borderColor: borderCol,
    borderWidth: 1,
    borderRadius: 7,
    borderSkipped: false,
    maxBarThickness: 20,
  });

  const datasets = isSpline
    ? [
        makeSplineSet('Cuti Tahunan & CTSK', cutiSeries, '#7c3aed', 'rgba(124, 58, 237, 0.34)', 'rgba(124, 58, 237, 0.01)'),
        makeSplineSet('CTD (Mendadak)', ctdSeries, '#e11d48', 'rgba(225, 29, 72, 0.25)', 'rgba(225, 29, 72, 0.01)'),
      ]
    : [
        makeBarSet('Cuti Tahunan & CTSK', cutiSeries, 'rgba(124, 58, 237, 0.92)', 'rgba(167, 139, 250, 0.65)', '#6d28d9'),
        makeBarSet('CTD (Mendadak)', ctdSeries, 'rgba(225, 29, 72, 0.92)', 'rgba(251, 113, 133, 0.65)', '#be123c'),
      ];

  if (showOffInColumn.value) {
    datasets.push(
      isSpline
        ? makeSplineSet('Request OFF (L)', offSeries, '#0ea5e9', 'rgba(14, 165, 233, 0.26)', 'rgba(14, 165, 233, 0.01)')
        : makeBarSet('Request OFF (L)', offSeries, 'rgba(14, 165, 233, 0.9)', 'rgba(56, 189, 248, 0.58)', '#0284c7')
    );
  }

  dailyColumnInstance = new window.Chart(canvasEl, {
    type: isSpline ? 'line' : 'bar',
    data: { labels, datasets },
    options: {
      responsive: true,
      maintainAspectRatio: false,
      animation: { duration: 480, easing: 'easeOutQuart' },
      interaction: { mode: 'index', intersect: false },
      onHover: (evt, elements) => {
        if (evt?.native?.target) {
          evt.native.target.style.cursor = elements?.length ? 'pointer' : 'default';
        }
      },
      onClick: (_evt, elements) => {
        if (elements && elements.length > 0) {
          const idx = elements[0].index;
          const clickedDay = daily[idx]?.day ?? null;
          selectedDayFilter.value = (selectedDayFilter.value === clickedDay) ? null : clickedDay;
        }
      },
      scales: {
        x: {
          stacked: !isSpline,
          grid: { display: false },
          border: { color: '#e2e8f0' },
          ticks: {
            maxRotation: 0,
            autoSkip: true,
            maxTicksLimit: 16,
            padding: 6,
            color: '#64748b',
            font: { size: 11, weight: '600' },
          },
          title: {
            display: true,
            text: isSpline ? 'Tanggal (Klik titik grafik untuk filter daftar naker)' : 'Tanggal (Klik batang untuk filter daftar naker)',
            font: { size: 11, weight: 'bold' },
            color: '#64748b',
          },
        },
        y: buildSoftYScale('Jumlah Naker', peakRaw, !isSpline),
      },
      plugins: {
        legend: {
          position: 'top',
          labels: { boxWidth: 10, boxHeight: 10, usePointStyle: true, padding: 14, font: { size: 11, weight: 'bold' }, color: '#334155' },
        },
        tooltip: buildFancyTooltip({
          title: (items) => {
            const idx = items?.[0]?.dataIndex ?? 0;
            const dObj = daily[idx];
            return dObj ? `Tgl ${dObj.day} • ${dObj.day_name} (${dObj.date})` : '';
          },
          afterBody: (items) => {
            const idx = items?.[0]?.dataIndex ?? -1;
            const dObj = daily[idx];
            if (!dObj) return [];
            const tot = (dObj.cuti_count || 0) + (dObj.ctd_count || 0) + (showOffInColumn.value ? (dObj.off_count || 0) : 0);
            return [`Total pada tanggal ini: ${tot} naker`];
          },
        }),
      },
    },
  });
}

function renderPieChart() {
  if (!window.Chart || !pieChartCanvas.value) return;
  if (pieChartInstance) {
    pieChartInstance.destroy();
    pieChartInstance = null;
  }

  const ps = dashboardData.value.pie_stats || {};
  let labels = [];
  let values = [];
  let colors = [];

  if (pieViewMode.value === 'naker') {
    labels = [
      'Cuti Tahunan / CTSK',
      'CTD (Mendadak)',
      'Hanya Request OFF (L)',
      'Aktif / Tidak Mengajukan',
    ];
    values = [
      ps.naker_cuti_group_count || 0,
      ps.naker_ctd_group_count || 0,
      ps.naker_off_only_count || 0,
      ps.naker_no_request_count || 0,
    ];
    colors = ['#7c3aed', '#e11d48', '#0ea5e9', '#cbd5e1'];
  } else {
    const db = ps.days_breakdown || {};
    labels = ['Cuti Tahunan', 'CTD', 'CTSK', 'Request OFF (L)'];
    values = [db.cuti_tahunan || 0, db.ctd || 0, db.ctsk || 0, db.off || 0];
    colors = ['#7c3aed', '#e11d48', '#10b981', '#0ea5e9'];
  }

  const totalSum = values.reduce((a, b) => a + b, 0);
  if (totalSum === 0) {
    labels = ['Belum Ada Data'];
    values = [1];
    colors = ['#e2e8f0'];
  }

  pieChartInstance = new window.Chart(pieChartCanvas.value, {
    type: 'doughnut',
    data: {
      labels,
      datasets: [{
        data: values,
        backgroundColor: colors,
        borderWidth: 2,
        borderColor: '#ffffff',
        borderRadius: totalSum > 0 ? 6 : 0,
        spacing: totalSum > 0 ? 3 : 0,
        hoverOffset: totalSum > 0 ? 10 : 0,
      }],
    },
    options: {
      responsive: true,
      maintainAspectRatio: false,
      cutout: '68%',
      animation: { duration: 500, easing: 'easeOutQuart' },
      plugins: {
        legend: {
          position: 'bottom',
          labels: { boxWidth: 10, boxHeight: 10, usePointStyle: true, padding: 14, font: { size: 11, weight: 'bold' }, color: '#334155' },
        },
        tooltip: buildFancyTooltip({
          label: (ctx) => {
            if (totalSum === 0) return ' Belum ada data pada periode ini';
            const val = ctx.parsed || 0;
            const pct = ((val / totalSum) * 100).toFixed(1);
            const unit = pieViewMode.value === 'naker' ? 'naker' : 'hari';
            return ` ${ctx.label}: ${val} ${unit} (${pct}%)`;
          },
        }),
      },
    },
  });
}

function renderTrendLineChart() {
  if (!window.Chart || !trendLineCanvas.value) return;
  if (trendLineInstance) {
    trendLineInstance.destroy();
    trendLineInstance = null;
  }

  const canvasEl = trendLineCanvas.value;
  const months = dashboardData.value.monthly_trend?.months || [];
  const labels = months.map(m => m.key);
  const cutiDays = months.map(m => m.cuti_days || 0);
  const ctdDays = months.map(m => m.ctd_days || 0);
  const offDays = months.map(m => m.off_days || 0);
  const peakTrendVal = Math.max(0, ...cutiDays, ...ctdDays, ...(showOffInTrend.value ? offDays : [0]));

  const datasets = [
    {
      label: 'Total Pengambilan Cuti (Hari)',
      data: cutiDays,
      borderColor: '#059669',
      backgroundColor: createVerticalGradient(canvasEl, 'rgba(16, 185, 129, 0.34)', 'rgba(16, 185, 129, 0.01)', 310),
      borderWidth: 3,
      pointBackgroundColor: '#ffffff',
      pointBorderColor: '#059669',
      pointBorderWidth: 2.5,
      pointRadius: (ctx) => ((Number(ctx.raw) || 0) > 0 ? 4.5 : 2.5),
      pointHoverRadius: 7,
      pointHitRadius: 12,
      fill: true,
      tension: 0.4,
      cubicInterpolationMode: 'monotone',
    },
    {
      label: 'CTD (Cuti Mendadak)',
      data: ctdDays,
      borderColor: '#e11d48',
      backgroundColor: createVerticalGradient(canvasEl, 'rgba(225, 29, 72, 0.22)', 'rgba(225, 29, 72, 0.01)', 310),
      borderWidth: 2.4,
      pointBackgroundColor: '#ffffff',
      pointBorderColor: '#e11d48',
      pointBorderWidth: 2.2,
      pointRadius: (ctx) => ((Number(ctx.raw) || 0) > 0 ? 4 : 0),
      pointHoverRadius: 6.5,
      fill: true,
      tension: 0.4,
      cubicInterpolationMode: 'monotone',
    },
  ];

  if (showOffInTrend.value) {
    datasets.push({
      label: 'Request OFF / Libur (Hari)',
      data: offDays,
      borderColor: '#0f172a',
      backgroundColor: createVerticalGradient(canvasEl, 'rgba(15, 23, 42, 0.16)', 'rgba(15, 23, 42, 0.01)', 310),
      borderWidth: 2.2,
      borderDash: [5, 4],
      pointBackgroundColor: '#ffffff',
      pointBorderColor: '#0f172a',
      pointBorderWidth: 2,
      pointRadius: (ctx) => ((Number(ctx.raw) || 0) > 0 ? 3.8 : 0),
      pointHoverRadius: 6,
      fill: true,
      tension: 0.4,
      cubicInterpolationMode: 'monotone',
    });
  }

  trendLineInstance = new window.Chart(canvasEl, {
    type: 'line',
    data: { labels, datasets },
    options: {
      responsive: true,
      maintainAspectRatio: false,
      animation: { duration: 480, easing: 'easeOutQuart' },
      interaction: { mode: 'index', intersect: false },
      scales: {
        x: {
          grid: { display: false },
          border: { color: '#e2e8f0' },
          ticks: { color: '#64748b', font: { size: 11, weight: '600' } },
        },
        y: buildSoftYScale('Jumlah Hari', peakTrendVal, false),
      },
      plugins: {
        legend: {
          position: 'top',
          labels: { boxWidth: 10, boxHeight: 10, usePointStyle: true, padding: 14, font: { size: 11, weight: 'bold' }, color: '#334155' },
        },
        tooltip: buildFancyTooltip({
          afterBody: (items) => {
            const idx = items?.[0]?.dataIndex ?? -1;
            const mObj = months[idx];
            if (!mObj) return [];
            return [
              `Naker unik ambil cuti: ${mObj.unique_nakers_cuti} org`,
              `ACC DC: ${mObj.cuti_approved_days} hr | Pending: ${mObj.cuti_pending_days} hr`,
            ];
          },
        }),
      },
    },
  });
}

function renderAllCharts() {
  renderDailyColumnChart();
  renderPieChart();
  renderTrendLineChart();
}

watch(pieViewMode, () => renderPieChart());
watch([showOffInColumn, dailyChartMode], () => renderDailyColumnChart());
watch(showOffInTrend, () => renderTrendLineChart());

onMounted(() => {
  fetchDcDashboard();
});

onBeforeUnmount(() => {
  destroyCharts();
});
</script>

<template>
  <section class="dc-dash-wrap">
    <!-- Top Banner & Global Filters -->
    <div class="dc-dash-hero card">
      <div class="dc-hero-top">
        <div class="dc-hero-title-group">
          <div class="dc-eyebrow-row">
            <span class="dc-eyebrow-badge">📊 DASHBOARD DIGI DC</span>
            <span class="dc-period-pill">
              Periode Pengajuan Aktif: <strong>{{ submissionPeriod.label }}</strong>
            </span>
            <span v-if="dashboardData.my_kuota" class="dc-self-quota-pill">
              Sisa Cuti Anda: <strong>{{ dashboardData.my_kuota.sisa_cuti }} / {{ dashboardData.my_kuota.hak_cuti }} hr</strong>
            </span>
          </div>
          <h3 class="dc-hero-title">Analitik Pengajuan Cuti &amp; Request OFF Naker</h3>
          <p class="dc-hero-subtitle">
            Monitoring jumlah pengajuan cuti per layanan &amp; bulanan, sebaran tanggal pengajuan, persentase dari total naker, dan tren bulanan.
          </p>
        </div>

        <div class="dc-hero-cta">
          <RouterLink to="/digi-dc" class="dc-btn-manage">
            Kelola di Digi DC &rarr;
          </RouterLink>
        </div>
      </div>

      <!-- Filter Strip -->
      <div class="dc-filter-bar">
        <div class="dc-month-nav">
          <button type="button" class="dc-nav-sq" @click="prevMonth" title="Bulan Sebelumnya">&larr;</button>
          <select v-model="filterMonth" @change="fetchDcDashboard" class="dc-select">
            <option v-for="m in monthOptions" :key="m.value" :value="m.value">{{ m.label }}</option>
          </select>
          <input
            v-model.number="filterYear"
            @change="fetchDcDashboard"
            type="number"
            min="2020"
            max="2050"
            class="dc-year-inp"
          />
          <button type="button" class="dc-nav-sq" @click="nextMonth" title="Bulan Berikutnya">&rarr;</button>

          <button type="button" class="dc-quick-chip" :class="{ active: isCurrentMonth }" @click="jumpToCurrentMonth">
            Bulan Ini
          </button>
          <button type="button" class="dc-quick-chip" :class="{ active: isNextMonth }" @click="jumpToNextMonth">
            Bulan Depan
          </button>
        </div>

        <div class="dc-filter-right">
          <div class="dc-layanan-filter">
            <label class="dc-micro-lbl">Layanan:</label>
            <select v-model="filterLayanan" @change="fetchDcDashboard" class="dc-select dc-select-layanan">
              <option value="">Semua Layanan (All)</option>
              <option v-for="lay in dashboardData.meta?.layanans" :key="lay" :value="lay">{{ lay }}</option>
            </select>
          </div>

          <div class="dc-status-seg">
            <button type="button" class="dc-seg-btn" :class="{ active: statusScope === 'ALL' }" @click="statusScope = 'ALL'; fetchDcDashboard();">
              Semua Aktif
            </button>
            <button type="button" class="dc-seg-btn" :class="{ active: statusScope === 'PENDING' }" @click="statusScope = 'PENDING'; fetchDcDashboard();">
              Pending
            </button>
            <button type="button" class="dc-seg-btn" :class="{ active: statusScope === 'APPROVED' }" @click="statusScope = 'APPROVED'; fetchDcDashboard();">
              ACC DC
            </button>
          </div>

          <button type="button" class="dc-btn-refresh" @click="fetchDcDashboard" :disabled="loading">
            ↻ {{ loading ? 'Memuat...' : 'Refresh' }}
          </button>
        </div>
      </div>

      <div v-if="errorMsg" class="dc-error-banner">{{ errorMsg }}</div>
    </div>

    <!-- A. JUMLAH (ANGKA) PENGAJUAN CUTI PER LAYANAN & ALL / BULAN -->
    <div class="dc-kpi-row">
      <div class="dc-metric-card card border-purple">
        <div class="mc-top">
          <span class="mc-lbl">JUMLAH PENGAJUAN CUTI ({{ filterLayanan || 'ALL LAYANAN' }})</span>
          <span class="mc-tag bg-purple">{{ dashboardData.meta?.month_name }}</span>
        </div>
        <div class="mc-val text-purple">
          {{ dashboardData.summary?.filtered?.cuti_pengajuan || 0 }}
          <small>Pengajuan</small>
        </div>
        <div class="mc-sub">
          <strong>{{ dashboardData.summary?.filtered?.days_cuti_all || 0 }}</strong> hari cuti &bull;
          <strong>{{ dashboardData.summary?.filtered?.unique_naker_cuti_ctd || 0 }}</strong> naker
          <span v-if="filterLayanan"> &bull; All Layanan: {{ dashboardData.summary?.all?.cuti_pengajuan || 0 }}</span>
        </div>
      </div>

      <div class="dc-metric-card card border-amber">
        <div class="mc-top">
          <span class="mc-lbl">MENUNGGU VALIDASI DC (PENDING)</span>
          <span class="mc-tag bg-amber">Pending</span>
        </div>
        <div class="mc-val text-amber">
          {{ dashboardData.summary?.filtered?.pending_count || 0 }}
          <small>Pengajuan</small>
        </div>
        <div class="mc-sub">
          Total semua tipe (Cuti + Request OFF) yang belum di-ACC DC
        </div>
      </div>

      <div class="dc-metric-card card border-green">
        <div class="mc-top">
          <span class="mc-lbl">SUDAH DI-ACC DC</span>
          <span class="mc-tag bg-green">Approved</span>
        </div>
        <div class="mc-val text-green">
          {{ dashboardData.summary?.filtered?.approved_count || 0 }}
          <small>Pengajuan</small>
        </div>
        <div class="mc-sub">
          Persentase pengambilan cuti/CTD: <strong>{{ dashboardData.pie_stats?.pct_cuti_ctd_of_naker || 0 }}%</strong> dari {{ dashboardData.pie_stats?.total_naker || 0 }} naker
        </div>
      </div>

      <div class="dc-metric-card card border-sky">
        <div class="mc-top">
          <span class="mc-lbl">REQUEST OFF (L) &amp; CTD</span>
          <span class="mc-tag bg-sky">OFF &amp; CTD</span>
        </div>
        <div class="mc-val text-sky">
          {{ dashboardData.summary?.filtered?.off_pengajuan || 0 }}
          <small>Req OFF</small>
        </div>
        <div class="mc-sub">
          <strong>{{ dashboardData.summary?.filtered?.days_off || 0 }}</strong> hr OFF &bull;
          CTD: <strong>{{ dashboardData.summary?.filtered?.days_ctd || 0 }}</strong> hr &bull;
          CTSK: <strong>{{ dashboardData.summary?.filtered?.days_ctsk || 0 }}</strong> hr
        </div>
      </div>
    </div>

    <!-- Breakdown Per Layanan & All / Bulan -->
    <div class="dc-card card">
      <div class="dc-card-head">
        <div>
          <h4 class="dc-card-title">Jumlah Pengajuan Cuti &amp; OFF Per Layanan &amp; All ({{ dashboardData.meta?.month_name }})</h4>
          <p class="dc-card-desc">Klik salah satu baris layanan untuk memfilter diagram tanggal, diagram bulat, dan tren bulanan.</p>
        </div>
        <button v-if="filterLayanan" type="button" class="dc-clear-chip" @click="filterLayanan = ''; fetchDcDashboard();">
          Filter Layanan: {{ filterLayanan }} &times;
        </button>
      </div>

      <div class="dc-table-scroll">
        <table class="dc-analytics-table">
          <thead>
            <tr>
              <th>LAYANAN</th>
              <th class="text-center">TOTAL NAKER</th>
              <th class="text-center">PENGAJUAN CUTI</th>
              <th class="text-center">CUTI TAHUNAN</th>
              <th class="text-center">CTD</th>
              <th class="text-center">CTSK</th>
              <th class="text-center">REQ OFF (L)</th>
              <th class="text-center">PENDING / ACC</th>
              <th class="text-center">% AMBIL CUTI</th>
            </tr>
          </thead>
          <tbody>
            <!-- Pinned All Layanan Summary Row -->
            <tr
              class="row-all-summary"
              :class="{ 'is-selected': filterLayanan === '' }"
              @click="filterLayanan !== '' && (filterLayanan = '', fetchDcDashboard())"
              title="Tampilkan seluruh layanan"
            >
              <td><strong>ALL LAYANAN (SEMUA)</strong></td>
              <td class="text-center"><strong>{{ dashboardData.summary?.all?.total_naker || 0 }}</strong></td>
              <td class="text-center">
                <span class="num-pill pill-purple">{{ dashboardData.summary?.all?.cuti_pengajuan || 0 }} ({{ dashboardData.summary?.all?.days_cuti_all || 0 }} hr)</span>
              </td>
              <td class="text-center">{{ dashboardData.summary?.all?.cuti_tahunan_pengajuan || 0 }} <small class="muted">({{ dashboardData.summary?.all?.days_cuti_tahunan || 0 }} hr)</small></td>
              <td class="text-center">{{ dashboardData.summary?.all?.ctd_pengajuan || 0 }} <small class="muted">({{ dashboardData.summary?.all?.days_ctd || 0 }} hr)</small></td>
              <td class="text-center">{{ dashboardData.summary?.all?.ctsk_pengajuan || 0 }} <small class="muted">({{ dashboardData.summary?.all?.days_ctsk || 0 }} hr)</small></td>
              <td class="text-center">{{ dashboardData.summary?.all?.off_pengajuan || 0 }} <small class="muted">({{ dashboardData.summary?.all?.days_off || 0 }} hr)</small></td>
              <td class="text-center">
                <span class="mini-st amber">{{ dashboardData.summary?.all?.pending_count || 0 }}</span> /
                <span class="mini-st green">{{ dashboardData.summary?.all?.approved_count || 0 }}</span>
              </td>
              <td class="text-center"><strong>{{ dashboardData.summary?.all?.pct_cuti_naker || 0 }}%</strong></td>
            </tr>

            <tr
              v-for="row in dashboardData.by_layanan"
              :key="'lay-' + row.layanan"
              class="row-clickable"
              :class="{ 'is-selected': filterLayanan === row.layanan }"
              @click="toggleLayananFilter(row.layanan)"
            >
              <td class="lay-name-cell">{{ row.layanan }}</td>
              <td class="text-center">{{ row.total_naker }}</td>
              <td class="text-center">
                <strong class="text-purple">{{ row.cuti_pengajuan }}</strong>
                <small class="muted"> ({{ row.days_cuti_all }} hr)</small>
              </td>
              <td class="text-center">{{ row.cuti_tahunan_pengajuan }} <small class="muted">({{ row.days_cuti_tahunan }} hr)</small></td>
              <td class="text-center">{{ row.ctd_pengajuan }} <small class="muted">({{ row.days_ctd }} hr)</small></td>
              <td class="text-center">{{ row.ctsk_pengajuan }} <small class="muted">({{ row.days_ctsk }} hr)</small></td>
              <td class="text-center">{{ row.off_pengajuan }} <small class="muted">({{ row.days_off }} hr)</small></td>
              <td class="text-center">
                <span class="mini-st amber">{{ row.pending_count }}</span> /
                <span class="mini-st green">{{ row.approved_count }}</span>
              </td>
              <td class="text-center">
                <span class="pct-chip">{{ row.pct_cuti_naker }}%</span>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- C & D ANALYTICS CHARTS ROW -->
    <div class="dc-charts-split">
      <!-- C. Diagram Bulat: Statistik Cuti & OFF + Persentase Cuti/CTD dari Total Naker -->
      <div class="dc-card card">
        <div class="dc-card-head">
          <div>
            <h4 class="dc-card-title">Statistik Cuti &amp; OFF (% dari Total Naker)</h4>
            <p class="dc-card-desc">Persentase naker mengambil Cuti/CTD &amp; Request OFF pada {{ dashboardData.meta?.month_name }}.</p>
          </div>
          <div class="dc-mini-toggle">
            <button type="button" class="m-tog-btn" :class="{ active: pieViewMode === 'naker' }" @click="pieViewMode = 'naker'">
              % Total Naker
            </button>
            <button type="button" class="m-tog-btn" :class="{ active: pieViewMode === 'days' }" @click="pieViewMode = 'days'">
              Komposisi Hari
            </button>
          </div>
        </div>

        <div class="pie-hero-callout">
          <div class="callout-stat">
            <span class="co-lbl">PENGAMBILAN CUTI / CTD</span>
            <strong class="co-val text-purple">{{ dashboardData.pie_stats?.pct_cuti_ctd_of_naker || 0 }}%</strong>
            <span class="co-sub">{{ dashboardData.pie_stats?.naker_cuti_ctd_count || 0 }} dari {{ dashboardData.pie_stats?.total_naker || 0 }} naker</span>
          </div>
          <div class="callout-divider"></div>
          <div class="callout-stat">
            <span class="co-lbl">PENGAMBILAN REQ OFF</span>
            <strong class="co-val text-sky">{{ dashboardData.pie_stats?.pct_off_all || 0 }}%</strong>
            <span class="co-sub">{{ dashboardData.pie_stats?.naker_off_all_count || 0 }} dari {{ dashboardData.pie_stats?.total_naker || 0 }} naker</span>
          </div>
        </div>

        <div class="chart-box-donut">
          <canvas ref="pieChartCanvas"></canvas>
        </div>

        <div class="pie-stats-footer">
          <span>Cuti/CTSK: <strong>{{ dashboardData.pie_stats?.naker_cuti_group_count || 0 }}</strong> ({{ dashboardData.pie_stats?.pct_cuti_group || 0 }}%)</span>
          <span>CTD: <strong>{{ dashboardData.pie_stats?.naker_ctd_group_count || 0 }}</strong> ({{ dashboardData.pie_stats?.pct_ctd_group || 0 }}%)</span>
          <span>OFF saja: <strong>{{ dashboardData.pie_stats?.naker_off_only_count || 0 }}</strong> ({{ dashboardData.pie_stats?.pct_off_only || 0 }}%)</span>
          <span>Aktif penuh: <strong>{{ dashboardData.pie_stats?.naker_no_request_count || 0 }}</strong> ({{ dashboardData.pie_stats?.pct_no_request || 0 }}%)</span>
        </div>
      </div>

      <!-- D. Trend Pengambilan CUTI Bulanan (Diagram Grafik JAN - DES) -->
      <div class="dc-card card">
        <div class="dc-card-head">
          <div>
            <h4 class="dc-card-title">Trend Pengambilan Cuti Bulanan ({{ trendYear }})</h4>
            <p class="dc-card-desc">
              Total {{ trendYear }}: <strong>{{ dashboardData.monthly_trend?.total_year_cuti_days || 0 }}</strong> hr Cuti
              <span v-if="dashboardData.monthly_trend?.peak_month">
                &bull; Puncak: <strong>{{ dashboardData.monthly_trend.peak_month.label }}</strong> ({{ dashboardData.monthly_trend.peak_month.cuti_days }} hr)
              </span>
            </p>
          </div>

          <div class="trend-controls">
            <label class="dc-chk-inline">
              <input type="checkbox" v-model="showOffInTrend" />
              <span>+ Req OFF</span>
            </label>
            <select v-model.number="trendYear" @change="fetchDcDashboard" class="dc-select dc-select-sm">
              <option v-for="yr in trendYearOptions" :key="'ty-' + yr" :value="yr">{{ yr }}</option>
            </select>
          </div>
        </div>

        <div class="chart-box-line">
          <canvas ref="trendLineCanvas"></canvas>
        </div>
      </div>
    </div>

    <!-- B. DIAGRAM COLUMN PER TANGGAL + DAFTAR NAKER & LAYANAN YANG MENGAJUKAN -->
    <div class="dc-daily-split">
      <!-- Diagram Column per Tanggal -->
      <div class="dc-card card">
        <div class="dc-card-head">
          <div>
            <h4 class="dc-card-title">Sebaran Pengajuan Cuti &amp; OFF per Tanggal ({{ dashboardData.meta?.month_name }})</h4>
            <p class="dc-card-desc">
              Rata-rata Cuti/tgl: <strong>{{ dashboardData.daily_stats?.avg_cuti_per_day || 0 }}</strong> naker &bull;
              Rata-rata Total/tgl: <strong>{{ dashboardData.daily_stats?.avg_all_per_day || 0 }}</strong> naker
              <span v-if="dashboardData.daily_stats?.peak_cuti_day">
                &bull; Puncak Cuti: <strong>Tgl {{ dashboardData.daily_stats.peak_cuti_day.day }}</strong> ({{ dashboardData.daily_stats.peak_cuti_day.count }} org)
              </span>
            </p>
          </div>

          <div class="trend-controls">
            <div class="dc-mini-toggle">
              <button type="button" class="m-tog-btn" :class="{ active: dailyChartMode === 'spline' }" @click="dailyChartMode = 'spline'">
                ∿ Kurva Area
              </button>
              <button type="button" class="m-tog-btn" :class="{ active: dailyChartMode === 'bar' }" @click="dailyChartMode = 'bar'">
                ▥ Batang
              </button>
            </div>
            <label class="dc-chk-inline">
              <input type="checkbox" v-model="showOffInColumn" />
              <span>Tampilkan OFF (L)</span>
            </label>
          </div>
        </div>

        <div class="chart-box-column">
          <canvas ref="dailyColumnCanvas"></canvas>
        </div>
      </div>

      <!-- Daftar Naker & Layanan yang Mengajukan (Tanggal) -->
      <div class="dc-card card">
        <div class="dc-card-head">
          <div>
            <h4 class="dc-card-title">Daftar Naker &amp; Layanan yang Mengajukan ({{ filteredApplicants.length }})</h4>
            <p class="dc-card-desc">Rincian tanggal cuti/OFF yang diajukan naker pada {{ dashboardData.meta?.month_name }}.</p>
          </div>

          <button v-if="selectedDayFilter !== null" type="button" class="dc-clear-chip" @click="selectedDayFilter = null">
            Tgl {{ selectedDayFilter }} &times;
          </button>
        </div>

        <div class="applicant-filters">
          <input
            v-model="applicantSearch"
            type="text"
            placeholder="Cari nama naker, layanan, atau tanggal..."
            class="dc-search-inp"
          />
          <div class="dc-mini-toggle">
            <button type="button" class="m-tog-btn" :class="{ active: applicantTypeFilter === 'ALL' }" @click="applicantTypeFilter = 'ALL'">
              Semua
            </button>
            <button type="button" class="m-tog-btn" :class="{ active: applicantTypeFilter === 'CUTI' }" @click="applicantTypeFilter = 'CUTI'">
              Cuti/CTD
            </button>
            <button type="button" class="m-tog-btn" :class="{ active: applicantTypeFilter === 'OFF' }" @click="applicantTypeFilter = 'OFF'">
              OFF
            </button>
          </div>
        </div>

        <div v-if="filteredApplicants.length === 0" class="dc-empty-state">
          Belum ada naker yang mengajukan cuti/OFF sesuai filter ini.
        </div>

        <div v-else class="dc-table-scroll dc-applicant-scroll">
          <table class="dc-analytics-table">
            <thead>
              <tr>
                <th>NO</th>
                <th>NAKER &amp; LAYANAN</th>
                <th>TIPE</th>
                <th>TANGGAL DIAJUKAN</th>
                <th class="text-center">HARI</th>
                <th>STATUS</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="(item, idx) in filteredApplicants" :key="'app-' + item.id">
                <td class="muted">{{ idx + 1 }}</td>
                <td>
                  <div class="app-name">{{ item.nama }}</div>
                  <div class="app-lay">{{ item.layanan }}</div>
                </td>
                <td>
                  <span class="type-pill" :class="getTagClass(item.tag)">{{ item.type_label }}</span>
                </td>
                <td>
                  <div class="date-chip-list">
                    <span v-for="dt in item.dates" :key="item.id + '-' + dt" class="date-chip">{{ formatShortDate(dt) }}</span>
                  </div>
                </td>
                <td class="text-center"><strong>{{ item.total_days_in_month }}</strong></td>
                <td>
                  <span class="status-pill" :class="getStatusBadgeClass(item.status)">{{ getStatusLabel(item.status) }}</span>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </section>
</template>

<style scoped>
.dc-dash-wrap {
  display: flex;
  flex-direction: column;
  gap: 18px;
}

.card {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 16px;
  box-shadow: 0 2px 10px rgba(15, 23, 42, 0.04);
}

.dc-dash-hero {
  padding: 18px 20px;
  display: flex;
  flex-direction: column;
  gap: 14px;
}

.dc-hero-top {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  flex-wrap: wrap;
  gap: 12px;
}

.dc-eyebrow-row {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  margin-bottom: 6px;
}

.dc-eyebrow-badge {
  display: inline-flex;
  align-items: center;
  padding: 3px 10px;
  border-radius: 999px;
  background: #eff6ff;
  color: #1d4ed8;
  font-size: 0.72rem;
  font-weight: 800;
  letter-spacing: 0.04em;
}

.dc-period-pill,
.dc-self-quota-pill {
  font-size: 0.76rem;
  padding: 3px 10px;
  border-radius: 999px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  color: #475569;
}

.dc-self-quota-pill {
  background: #f0fdf4;
  border-color: #bbf7d0;
  color: #166534;
}

.dc-hero-title {
  margin: 0;
  font-size: 1.15rem;
  font-weight: 800;
  color: #0f172a;
}

.dc-hero-subtitle {
  margin: 4px 0 0;
  font-size: 0.84rem;
  color: #64748b;
}

.dc-btn-manage {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 8px 14px;
  border-radius: 10px;
  background: #2563eb;
  color: #ffffff;
  font-size: 0.82rem;
  font-weight: 700;
  text-decoration: none;
  white-space: nowrap;
}
.dc-btn-manage:hover {
  background: #1d4ed8;
}

.dc-filter-bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 10px;
  padding-top: 12px;
  border-top: 1px solid #f1f5f9;
}

.dc-month-nav,
.dc-filter-right {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
}

.dc-nav-sq {
  width: 34px;
  height: 34px;
  padding: 0;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  line-height: 1;
  border: 1px solid #cbd5e1;
  background: #ffffff;
  border-radius: 8px;
  font-weight: 700;
  cursor: pointer;
  color: #334155;
}

.dc-select,
.dc-year-inp {
  height: 34px;
  padding: 0 10px;
  border: 1px solid #cbd5e1;
  border-radius: 8px;
  background: #ffffff;
  font-size: 0.82rem;
  font-weight: 600;
  color: #0f172a;
  margin: 0;
}
.dc-year-inp {
  width: 74px;
  text-align: center;
}
.dc-select-layanan {
  max-width: 230px;
}
.dc-select-sm {
  height: 30px;
  font-size: 0.78rem;
}

.dc-quick-chip {
  height: 34px;
  padding: 0 11px;
  border-radius: 8px;
  border: 1px solid #cbd5e1;
  background: #f8fafc;
  font-size: 0.78rem;
  font-weight: 700;
  color: #475569;
  cursor: pointer;
}
.dc-quick-chip.active {
  background: #2563eb;
  border-color: #2563eb;
  color: #ffffff;
}

.dc-layanan-filter {
  display: flex;
  align-items: center;
  gap: 6px;
}
.dc-micro-lbl {
  font-size: 0.76rem;
  font-weight: 700;
  color: #64748b;
  margin: 0;
  text-transform: none;
}

.dc-status-seg {
  display: inline-flex;
  background: #f1f5f9;
  padding: 3px;
  border-radius: 9px;
  gap: 3px;
}
.dc-seg-btn {
  padding: 5px 10px;
  border: none;
  border-radius: 6px;
  background: transparent;
  font-size: 0.76rem;
  font-weight: 700;
  color: #475569;
  cursor: pointer;
}
.dc-seg-btn.active {
  background: #ffffff;
  color: #0f172a;
  box-shadow: 0 1px 3px rgba(15, 23, 42, 0.08);
}

.dc-btn-refresh {
  height: 34px;
  padding: 0 12px;
  border-radius: 8px;
  border: 1px solid #cbd5e1;
  background: #ffffff;
  font-size: 0.78rem;
  font-weight: 700;
  color: #334155;
  cursor: pointer;
}

.dc-error-banner {
  padding: 10px 12px;
  border-radius: 10px;
  background: #fef2f2;
  border: 1px solid #fecaca;
  color: #b91c1c;
  font-size: 0.82rem;
  font-weight: 600;
}

/* KPI Row */
.dc-kpi-row {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 14px;
}
.dc-metric-card {
  padding: 16px;
  border-top: 3px solid transparent;
  display: flex;
  flex-direction: column;
  gap: 8px;
}
.border-purple { border-top-color: #7c3aed; }
.border-amber { border-top-color: #d97706; }
.border-green { border-top-color: #059669; }
.border-sky { border-top-color: #0284c7; }

.mc-top {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 6px;
}
.mc-lbl {
  font-size: 0.7rem;
  font-weight: 800;
  color: #64748b;
  letter-spacing: 0.03em;
}
.mc-tag {
  font-size: 0.68rem;
  font-weight: 800;
  padding: 2px 8px;
  border-radius: 999px;
  white-space: nowrap;
}
.bg-purple { background: #f5f3ff; color: #6d28d9; }
.bg-amber { background: #fffbeb; color: #b45309; }
.bg-green { background: #ecfdf5; color: #047857; }
.bg-sky { background: #f0f9ff; color: #0369a1; }

.mc-val {
  font-size: 1.75rem;
  font-weight: 800;
  line-height: 1.1;
}
.mc-val small {
  font-size: 0.85rem;
  font-weight: 700;
  color: #64748b;
}
.text-purple { color: #7c3aed; }
.text-amber { color: #d97706; }
.text-green { color: #059669; }
.text-sky { color: #0284c7; }

.mc-sub {
  font-size: 0.77rem;
  color: #64748b;
}

/* Section Card */
.dc-card {
  padding: 18px 20px;
  display: flex;
  flex-direction: column;
  gap: 14px;
}
.dc-card-head {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  flex-wrap: wrap;
  gap: 10px;
}
.dc-card-title {
  margin: 0;
  font-size: 0.96rem;
  font-weight: 800;
  color: #0f172a;
}
.dc-card-desc {
  margin: 3px 0 0;
  font-size: 0.78rem;
  color: #64748b;
}

.dc-clear-chip {
  padding: 4px 10px;
  border-radius: 999px;
  border: 1px solid #bfdbfe;
  background: #eff6ff;
  color: #1d4ed8;
  font-size: 0.75rem;
  font-weight: 700;
  cursor: pointer;
}

.dc-table-scroll {
  overflow-x: auto;
  max-height: 330px;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
}
.dc-applicant-scroll {
  max-height: 360px;
}

.dc-analytics-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 0.79rem;
}
.dc-analytics-table th,
.dc-analytics-table td {
  padding: 9px 10px;
  border-bottom: 1px solid #f1f5f9;
  text-align: left;
  white-space: nowrap;
}
.dc-analytics-table thead th {
  position: sticky;
  top: 0;
  background: #f8fafc;
  color: #475569;
  font-size: 0.7rem;
  font-weight: 800;
  z-index: 2;
  border-bottom: 1px solid #e2e8f0;
}
.text-center { text-align: center !important; }
.muted { color: #64748b; }

.row-all-summary {
  background: #f8fafc;
  cursor: pointer;
}
.row-all-summary.is-selected {
  background: #eff6ff;
}
.row-clickable {
  cursor: pointer;
}
.row-clickable:hover {
  background: #f8fafc;
}
.row-clickable.is-selected {
  background: #eff6ff;
}
.lay-name-cell {
  font-weight: 700;
  color: #0f172a;
}

.num-pill {
  display: inline-block;
  padding: 2px 9px;
  border-radius: 999px;
  font-weight: 800;
  font-size: 0.76rem;
}
.pill-purple { background: #ede9fe; color: #5b21b6; }

.mini-st {
  font-weight: 800;
}
.mini-st.amber { color: #d97706; }
.mini-st.green { color: #059669; }
.pct-chip {
  display: inline-block;
  padding: 2px 8px;
  border-radius: 6px;
  background: #f1f5f9;
  color: #0f172a;
  font-weight: 800;
  font-size: 0.75rem;
}

/* Charts Grids */
.dc-charts-split {
  display: grid;
  grid-template-columns: minmax(320px, 1fr) minmax(380px, 1.45fr);
  gap: 16px;
}
.dc-daily-split {
  display: grid;
  grid-template-columns: minmax(380px, 1.15fr) minmax(360px, 1fr);
  gap: 16px;
}

.dc-mini-toggle {
  display: inline-flex;
  background: #f1f5f9;
  padding: 3px;
  border-radius: 8px;
  gap: 3px;
}
.m-tog-btn {
  border: none;
  background: transparent;
  padding: 4px 9px;
  border-radius: 6px;
  font-size: 0.74rem;
  font-weight: 700;
  color: #64748b;
  cursor: pointer;
}
.m-tog-btn.active {
  background: #ffffff;
  color: #0f172a;
  box-shadow: 0 1px 2px rgba(15, 23, 42, 0.08);
}

.pie-hero-callout {
  display: flex;
  align-items: center;
  justify-content: space-around;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 12px;
  padding: 10px 12px;
  gap: 12px;
}
.callout-stat {
  display: flex;
  flex-direction: column;
  align-items: center;
  text-align: center;
}
.co-lbl {
  font-size: 0.68rem;
  font-weight: 800;
  color: #64748b;
}
.co-val {
  font-size: 1.4rem;
  font-weight: 900;
  line-height: 1.15;
}
.co-sub {
  font-size: 0.72rem;
  color: #64748b;
}
.callout-divider {
  width: 1px;
  height: 40px;
  background: #e2e8f0;
}

.chart-box-donut {
  position: relative;
  height: 235px;
}
.chart-box-line {
  position: relative;
  height: 315px;
}
.chart-box-column {
  position: relative;
  height: 360px;
}

.pie-stats-footer {
  display: flex;
  flex-wrap: wrap;
  justify-content: center;
  gap: 10px;
  font-size: 0.74rem;
  color: #475569;
  padding-top: 8px;
  border-top: 1px solid #f1f5f9;
}

.trend-controls {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-shrink: 0;
}
.dc-chk-inline {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font-size: 0.76rem;
  font-weight: 700;
  color: #475569;
  text-transform: none;
  margin: 0;
  cursor: pointer;
  white-space: nowrap;
  flex-shrink: 0;
}
.dc-chk-inline input {
  width: auto !important;
  margin: 0 !important;
  flex-shrink: 0;
}

.applicant-filters {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 8px;
}
.dc-search-inp {
  flex: 1;
  min-width: 180px;
  height: 34px;
  padding: 0 10px;
  margin: 0;
  border: 1px solid #cbd5e1;
  border-radius: 8px;
  font-size: 0.8rem;
}

.app-name {
  font-weight: 700;
  color: #0f172a;
}
.app-lay {
  font-size: 0.7rem;
  color: #64748b;
}

.type-pill {
  display: inline-block;
  padding: 2px 8px;
  border-radius: 999px;
  font-size: 0.7rem;
  font-weight: 800;
}
.tag-l { background: #000000; color: #ffffff; }
.tag-cuti { background: #ede9fe; color: #6d28d9; }
.tag-ctd { background: #ffe4e6; color: #be123c; }
.tag-ctsk { background: #d1fae5; color: #047857; }

.date-chip-list {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
  max-width: 240px;
  white-space: normal;
}
.date-chip {
  display: inline-block;
  padding: 2px 6px;
  border-radius: 5px;
  background: #f1f5f9;
  color: #334155;
  font-size: 0.7rem;
  font-weight: 700;
}

.status-pill {
  display: inline-block;
  padding: 2px 8px;
  border-radius: 999px;
  font-size: 0.7rem;
  font-weight: 800;
}
.st-pending { background: #fef3c7; color: #b45309; }
.st-switch { background: #dbeafe; color: #1d4ed8; }
.st-approved { background: #d1fae5; color: #047857; }

.dc-empty-state {
  text-align: center;
  padding: 36px 16px;
  color: #94a3b8;
  font-size: 0.85rem;
}

@media (max-width: 1120px) {
  .dc-kpi-row {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
  .dc-charts-split,
  .dc-daily-split {
    grid-template-columns: 1fr;
  }
}

@media (max-width: 640px) {
  .dc-kpi-row {
    grid-template-columns: 1fr;
  }
  .dc-select-layanan {
    max-width: 100%;
    width: 100%;
  }
}
</style>
