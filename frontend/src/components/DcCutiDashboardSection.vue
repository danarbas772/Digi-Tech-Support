<script setup>
import { computed, onMounted, ref } from 'vue';
import VueApexCharts from 'vue3-apexcharts';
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
const dailyChartMode = ref('bar'); // 'bar' | 'spline'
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

function escapeHtml(str) {
  return String(str ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');
}

function buildNonZeroDiscreteMarkers(seriesList, colors) {
  const points = [];
  seriesList.forEach((s, sIdx) => {
    const type = String(s.type || '');
    if (type === 'column') return;
    (s.data || []).forEach((val, dIdx) => {
      if (Number(val) > 0) {
        points.push({
          seriesIndex: sIdx,
          dataPointIndex: dIdx,
          fillColor: '#ffffff',
          strokeColor: colors[sIdx] || '#2563eb',
          size: 4.5,
        });
      }
    });
  });
  return points;
}

// ─── APEXCHARTS: 1. RADIAL BAR / DONUT STATISTIK CUTI & OFF ───────
const pieComputedData = computed(() => {
  const ps = dashboardData.value.pie_stats || {};

  if (pieViewMode.value === 'naker') {
    const totalNaker = Number(ps.total_naker || 0);
    const counts = [
      Number(ps.naker_cuti_group_count || 0),
      Number(ps.naker_ctd_group_count || 0),
      Number(ps.naker_off_only_count || 0),
      Number(ps.naker_no_request_count || 0),
    ];
    const pcts = [
      Number(ps.pct_cuti_group || 0),
      Number(ps.pct_ctd_group || 0),
      Number(ps.pct_off_only || 0),
      Number(ps.pct_no_request || 0),
    ];
    return {
      isRadial: true,
      labels: ['Cuti / CTSK', 'CTD', 'OFF Saja', 'Aktif Penuh'],
      values: pcts,
      counts,
      colors: ['#7c3aed', '#e11d48', '#0ea5e9', '#10b981'],
      totalSum: totalNaker,
    };
  }

  const db = ps.days_breakdown || {};
  const labels = ['Cuti Tahunan', 'CTD', 'CTSK', 'Request OFF (L)'];
  const values = [
    Number(db.cuti_tahunan || 0),
    Number(db.ctd || 0),
    Number(db.ctsk || 0),
    Number(db.off || 0),
  ];
  const colors = ['#7c3aed', '#e11d48', '#10b981', '#0ea5e9'];
  const totalSum = values.reduce((a, b) => a + b, 0);

  if (totalSum === 0) {
    return {
      isRadial: false,
      labels: ['Belum Ada Data'],
      values: [1],
      counts: [0],
      colors: ['#e2e8f0'],
      totalSum: 0,
    };
  }
  return { isRadial: false, labels, values, counts: values, colors, totalSum };
});

const pieChartSeries = computed(() => pieComputedData.value.values);

const pieChartOptions = computed(() => {
  const cfg = pieComputedData.value;
  if (cfg.isRadial) {
    return {
      chart: {
        type: 'radialBar',
        toolbar: { show: false },
        fontFamily: 'inherit',
        animations: { speed: 450 },
      },
      labels: cfg.labels,
      colors: cfg.colors,
      stroke: { lineCap: 'round' },
      plotOptions: {
        radialBar: {
          offsetY: 0,
          hollow: { size: '38%', background: 'transparent' },
          track: {
            background: '#f1f5f9',
            strokeWidth: '100%',
            margin: 5,
          },
          dataLabels: {
            show: true,
            name: { show: true, fontSize: '12px', fontWeight: 700, color: '#475569', offsetY: -4 },
            value: {
              show: true,
              fontSize: '18px',
              fontWeight: 900,
              color: '#0f172a',
              offsetY: 4,
              formatter: (val) => `${Number(val).toFixed(1)}%`,
            },
            total: {
              show: true,
              label: 'Total Naker',
              color: '#64748b',
              fontSize: '11px',
              fontWeight: 700,
              formatter: () => `${cfg.totalSum}`,
            },
          },
        },
      },
      legend: {
        show: true,
        position: 'bottom',
        fontSize: '11px',
        fontWeight: 700,
        labels: { colors: '#334155' },
        markers: { size: 5, shape: 'circle' },
        itemMargin: { horizontal: 8, vertical: 3 },
        formatter: (name, opts) => {
          const idx = opts.seriesIndex;
          const cnt = cfg.counts?.[idx] ?? 0;
          const pct = cfg.values?.[idx] ?? 0;
          return `${name}: ${cnt} (${pct}%)`;
        },
      },
      tooltip: {
        enabled: true,
        theme: 'dark',
        y: {
          formatter: (val, { seriesIndex }) => `${cfg.counts?.[seriesIndex] ?? 0} naker (${val}%)`,
        },
      },
    };
  }

  return {
    chart: {
      type: 'donut',
      toolbar: { show: false },
      fontFamily: 'inherit',
      animations: { speed: 450 },
    },
    labels: cfg.labels,
    colors: cfg.colors,
    stroke: { show: true, width: 2, colors: ['#ffffff'] },
    dataLabels: { enabled: false },
    plotOptions: {
      pie: {
        expandOnClick: cfg.totalSum > 0,
        donut: {
          size: '68%',
          labels: {
            show: true,
            name: { show: true, fontSize: '11px', fontWeight: 700, color: '#64748b' },
            value: { show: true, fontSize: '18px', fontWeight: 800, color: '#0f172a' },
            total: {
              show: true,
              label: 'Total Hari',
              color: '#64748b',
              fontSize: '11px',
              fontWeight: 700,
              formatter: () => `${cfg.totalSum}`,
            },
          },
        },
      },
    },
    legend: {
      position: 'bottom',
      fontSize: '11px',
      fontWeight: 700,
      labels: { colors: '#334155' },
      markers: { size: 5, shape: 'circle' },
      itemMargin: { horizontal: 8, vertical: 4 },
    },
    tooltip: {
      theme: 'dark',
      y: {
        formatter: (val) => {
          if (cfg.totalSum === 0) return 'Belum ada data pada periode ini';
          const pct = ((val / cfg.totalSum) * 100).toFixed(1);
          return `${val} hari (${pct}%)`;
        },
      },
    },
  };
});

// ─── APEXCHARTS: 2. TREND PENGAMBILAN CUTI BULANAN (COMBO AREA + BAR) ───
const trendMonthsList = computed(() => dashboardData.value.monthly_trend?.months || []);

const trendChartSeries = computed(() => {
  const months = trendMonthsList.value;
  const list = [
    {
      name: 'Total Pengambilan Cuti (Hari)',
      type: 'area',
      data: months.map(m => Number(m.cuti_days || 0)),
    },
    {
      name: 'CTD (Cuti Mendadak)',
      type: 'column',
      data: months.map(m => Number(m.ctd_days || 0)),
    },
  ];
  if (showOffInTrend.value) {
    list.push({
      name: 'Request OFF / Libur (Hari)',
      type: 'line',
      data: months.map(m => Number(m.off_days || 0)),
    });
  }
  return list;
});

const trendChartOptions = computed(() => {
  const months = trendMonthsList.value;
  const series = trendChartSeries.value;
  const peakVal = Math.max(
    0,
    ...months.map(m => Math.max(Number(m.cuti_days || 0), Number(m.ctd_days || 0), showOffInTrend.value ? Number(m.off_days || 0) : 0))
  );
  const colors = showOffInTrend.value ? ['#059669', '#e11d48', '#0ea5e9'] : ['#059669', '#e11d48'];

  return {
    chart: {
      type: 'line',
      toolbar: { show: false },
      zoom: { enabled: false },
      fontFamily: 'inherit',
      animations: { speed: 450 },
    },
    colors,
    stroke: {
      curve: 'smooth',
      width: showOffInTrend.value ? [3, 0, 2.5] : [3, 0],
      dashArray: showOffInTrend.value ? [0, 0, 5] : [0, 0],
    },
    fill: {
      type: showOffInTrend.value ? ['gradient', 'solid', 'solid'] : ['gradient', 'solid'],
      opacity: showOffInTrend.value ? [0.32, 0.9, 1] : [0.32, 0.9],
      gradient: {
        shadeIntensity: 1,
        opacityFrom: 0.34,
        opacityTo: 0.03,
        stops: [0, 95, 100],
      },
    },
    plotOptions: {
      bar: {
        columnWidth: '34%',
        borderRadius: 5,
        borderRadiusApplication: 'end',
      },
    },
    dataLabels: { enabled: false },
    markers: {
      size: 0,
      strokeWidth: 2.2,
      discrete: buildNonZeroDiscreteMarkers(series, colors),
      hover: { size: 6 },
    },
    grid: {
      borderColor: 'rgba(148, 163, 184, 0.25)',
      strokeDashArray: 4,
    },
    xaxis: {
      categories: months.map(m => m.key),
      axisBorder: { color: '#e2e8f0' },
      axisTicks: { show: false },
      labels: { style: { colors: '#64748b', fontSize: '11px', fontWeight: 600 } },
    },
    yaxis: {
      min: 0,
      max: Math.max(peakVal + 1, 3),
      tickAmount: Math.min(Math.max(peakVal + 1, 3), 6),
      decimalsInFloat: 0,
      labels: {
        style: { colors: '#64748b', fontSize: '11px', fontWeight: 600 },
        formatter: (val) => `${Math.round(val)}`,
      },
      title: {
        text: 'Jumlah Hari',
        style: { color: '#64748b', fontSize: '11px', fontWeight: 700 },
      },
    },
    legend: {
      position: 'top',
      horizontalAlign: 'center',
      fontSize: '11px',
      fontWeight: 700,
      labels: { colors: '#334155' },
      markers: { size: 5, shape: 'circle' },
    },
    tooltip: {
      theme: 'dark',
      shared: true,
      intersect: false,
      custom: ({ series, dataPointIndex, w }) => {
        const mObj = months[dataPointIndex];
        const title = escapeHtml(mObj?.label || mObj?.key || w.globals.labels?.[dataPointIndex] || '');
        const rows = series.map((sVals, sIdx) => {
          const val = sVals?.[dataPointIndex] ?? 0;
          const col = w.globals.colors?.[sIdx] || '#10b981';
          const name = escapeHtml(w.globals.seriesNames?.[sIdx] || '');
          return `<div style="display:flex;align-items:center;gap:6px;margin-top:4px;">
            <span style="width:8px;height:8px;border-radius:50%;background:${col};display:inline-block;"></span>
            <span>${name}: <strong>${val}</strong></span>
          </div>`;
        }).join('');
        const extra = mObj
          ? `<div style="margin-top:6px;padding-top:6px;border-top:1px solid rgba(148,163,184,0.28);font-size:11px;color:#cbd5e1;">
              <div>Naker unik ambil cuti: <strong>${mObj.unique_nakers_cuti} org</strong></div>
              <div>ACC DC: <strong>${mObj.cuti_approved_days} hr</strong> | Pending: <strong>${mObj.cuti_pending_days} hr</strong></div>
            </div>`
          : '';
        return `<div style="background:rgba(15,23,42,0.95);color:#f8fafc;padding:10px 12px;border-radius:10px;font-size:12px;border:1px solid rgba(148,163,184,0.28);">
          <div style="font-weight:800;margin-bottom:2px;">${title}</div>
          ${rows}
          ${extra}
        </div>`;
      },
    },
  };
});

// ─── APEXCHARTS: 3. SEBARAN PENGAJUAN PER TANGGAL ─────────────────
const dailyList = computed(() => dashboardData.value.daily_requests || []);

const dailyChartSeries = computed(() => {
  const daily = dailyList.value;
  const list = [
    {
      name: 'Cuti Tahunan & CTSK',
      data: daily.map(d => Number(d.cuti_count || 0)),
    },
    {
      name: 'CTD (Mendadak)',
      data: daily.map(d => Number(d.ctd_count || 0)),
    },
  ];
  if (showOffInColumn.value) {
    list.push({
      name: 'Request OFF (L)',
      data: daily.map(d => Number(d.off_count || 0)),
    });
  }
  return list;
});

const dailyChartOptions = computed(() => {
  const daily = dailyList.value;
  const series = dailyChartSeries.value;
  const isSpline = dailyChartMode.value === 'spline';
  const colors = showOffInColumn.value ? ['#7c3aed', '#e11d48', '#0ea5e9'] : ['#7c3aed', '#e11d48'];
  const peakRaw = Math.max(
    0,
    ...daily.map((d) => {
      if (isSpline) {
        return Math.max(Number(d.cuti_count || 0), Number(d.ctd_count || 0), showOffInColumn.value ? Number(d.off_count || 0) : 0);
      }
      return Number(d.cuti_count || 0) + Number(d.ctd_count || 0) + (showOffInColumn.value ? Number(d.off_count || 0) : 0);
    })
  );

  return {
    chart: {
      type: isSpline ? 'area' : 'bar',
      stacked: !isSpline,
      toolbar: { show: false },
      zoom: { enabled: false },
      fontFamily: 'inherit',
      animations: { speed: 450 },
      events: {
        click: (_event, _chartContext, config) => {
          const idx = config?.dataPointIndex;
          if (typeof idx === 'number' && idx >= 0 && daily[idx]) {
            const clickedDay = daily[idx].day ?? null;
            selectedDayFilter.value = (selectedDayFilter.value === clickedDay) ? null : clickedDay;
          }
        },
      },
    },
    colors,
    stroke: isSpline
      ? { curve: 'monotoneCubic', width: 2.8 }
      : { show: true, width: 1.5, colors: ['#ffffff'] },
    fill: isSpline
      ? {
          type: 'gradient',
          gradient: { shadeIntensity: 1, opacityFrom: 0.32, opacityTo: 0.02, stops: [0, 95, 100] },
        }
      : { opacity: 0.94 },
    plotOptions: {
      bar: {
        borderRadius: 5,
        borderRadiusApplication: 'end',
        columnWidth: '62%',
      },
    },
    dataLabels: isSpline
      ? { enabled: false }
      : {
          enabled: true,
          formatter: (val) => (Number(val) > 0 ? `${val}` : ''),
          style: { fontSize: '10px', fontWeight: 800, colors: ['#ffffff'] },
        },
    markers: isSpline
      ? {
          size: 0,
          strokeWidth: 2.4,
          discrete: buildNonZeroDiscreteMarkers(series, colors),
          hover: { size: 6.5 },
        }
      : { size: 0 },
    grid: {
      borderColor: 'rgba(148, 163, 184, 0.25)',
      strokeDashArray: 4,
    },
    xaxis: {
      categories: daily.map(d => `${d.day}`),
      tickAmount: 15,
      axisBorder: { color: '#e2e8f0' },
      axisTicks: { show: false },
      labels: {
        rotate: 0,
        hideOverlappingLabels: true,
        style: { colors: '#64748b', fontSize: '11px', fontWeight: 600 },
      },
      title: {
        text: isSpline ? 'Tanggal (Klik titik grafik untuk filter daftar naker)' : 'Tanggal (Klik batang untuk filter daftar naker)',
        style: { color: '#64748b', fontSize: '11px', fontWeight: 700 },
      },
    },
    yaxis: {
      min: 0,
      max: Math.max(peakRaw + 1, 3),
      tickAmount: Math.min(Math.max(peakRaw + 1, 3), 6),
      decimalsInFloat: 0,
      labels: {
        style: { colors: '#64748b', fontSize: '11px', fontWeight: 600 },
        formatter: (val) => `${Math.round(val)}`,
      },
      title: {
        text: 'Jumlah Naker',
        style: { color: '#64748b', fontSize: '11px', fontWeight: 700 },
      },
    },
    legend: {
      position: 'top',
      horizontalAlign: 'center',
      fontSize: '11px',
      fontWeight: 700,
      labels: { colors: '#334155' },
      markers: { size: 5, shape: 'circle' },
    },
    tooltip: {
      theme: 'dark',
      shared: true,
      intersect: false,
      custom: ({ series, dataPointIndex, w }) => {
        const dObj = daily[dataPointIndex];
        const title = dObj ? `Tgl ${dObj.day} &bull; ${escapeHtml(dObj.day_name)} (${escapeHtml(dObj.date)})` : '';
        const rows = series.map((sVals, sIdx) => {
          const val = sVals?.[dataPointIndex] ?? 0;
          const col = w.globals.colors?.[sIdx] || '#7c3aed';
          const name = escapeHtml(w.globals.seriesNames?.[sIdx] || '');
          return `<div style="display:flex;align-items:center;gap:6px;margin-top:4px;">
            <span style="width:8px;height:8px;border-radius:50%;background:${col};display:inline-block;"></span>
            <span>${name}: <strong>${val}</strong></span>
          </div>`;
        }).join('');
        const tot = dObj
          ? Number(dObj.cuti_count || 0) + Number(dObj.ctd_count || 0) + (showOffInColumn.value ? Number(dObj.off_count || 0) : 0)
          : 0;
        return `<div style="background:rgba(15,23,42,0.95);color:#f8fafc;padding:10px 12px;border-radius:10px;font-size:12px;border:1px solid rgba(148,163,184,0.28);">
          <div style="font-weight:800;margin-bottom:2px;">${title}</div>
          ${rows}
          <div style="margin-top:6px;padding-top:6px;border-top:1px solid rgba(148,163,184,0.28);font-size:11px;color:#cbd5e1;">
            Total pada tanggal ini: <strong>${tot} naker</strong>
          </div>
        </div>`;
      },
    },
  };
});

onMounted(() => {
  fetchDcDashboard();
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
          <VueApexCharts
            :key="'radial-donut-' + pieViewMode + '-' + (pieComputedData.totalSum > 0)"
            :type="pieComputedData.isRadial ? 'radialBar' : 'donut'"
            height="275"
            :options="pieChartOptions"
            :series="pieChartSeries"
          />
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
          <VueApexCharts
            :key="'trend-' + showOffInTrend"
            type="line"
            height="340"
            :options="trendChartOptions"
            :series="trendChartSeries"
          />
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
              <button type="button" class="m-tog-btn" :class="{ active: dailyChartMode === 'bar' }" @click="dailyChartMode = 'bar'">
                ▥ Batang
              </button>
              <button type="button" class="m-tog-btn" :class="{ active: dailyChartMode === 'spline' }" @click="dailyChartMode = 'spline'">
                ∿ Kurva Area
              </button>
            </div>
            <label class="dc-chk-inline">
              <input type="checkbox" v-model="showOffInColumn" />
              <span>Tampilkan OFF (L)</span>
            </label>
          </div>
        </div>

        <div class="chart-box-column">
          <VueApexCharts
            :key="dailyChartMode + '-' + showOffInColumn"
            :type="dailyChartMode === 'spline' ? 'area' : 'bar'"
            height="350"
            :options="dailyChartOptions"
            :series="dailyChartSeries"
          />
        </div>
      </div>

      <!-- Daftar Naker & Layanan yang Mengajukan (Tanggal) -->
      <div class="dc-card card">
        <div class="dc-card-head">
          <div>
            <h4 class="dc-card-title">Daftar Naker &amp; Layanan yang Mengajukan ({{ filteredApplicants.length }})</h4>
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
  min-height: 275px;
  width: 100%;
}
.chart-box-line {
  position: relative;
  min-height: 340px;
  width: 100%;
}
.chart-box-column {
  position: relative;
  min-height: 355px;
  width: 100%;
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
