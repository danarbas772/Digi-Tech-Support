<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import api from '../services/api';
import { useAuthStore } from '../stores/auth';
import {
  buildMonthWeeksFallback,
  computeWeeklyDailySummary,
  computeWeeklyRowCounts,
  getFinalShiftBadgeClass,
  getFinalShiftLabel,
} from '../utils/finalScheduleHelper';

const props = defineProps({
  embedded: {
    type: Boolean,
    default: false,
  },
  showPersonalStrip: {
    type: Boolean,
    default: true,
  },
  submissionPeriod: {
    type: Object,
    default: null,
  },
});

const emit = defineEmits(['state-change']);

const auth = useAuthStore();

const monthNamesFullId = [
  'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
  'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember',
];
const monthOptions = monthNamesFullId.map((label, idx) => ({ value: idx + 1, label }));

const nowDate = new Date();
const currentYearDefault = nowDate.getFullYear();
const currentMonthDefault = nowDate.getMonth() + 1;

function getDefaultNextPeriod() {
  const start = new Date(nowDate.getFullYear(), nowDate.getMonth() + 1, 1);
  return {
    year: start.getFullYear(),
    month: start.getMonth() + 1,
    label: `${monthNamesFullId[start.getMonth()]} ${start.getFullYear()}`,
  };
}

const nextPeriod = computed(() => props.submissionPeriod || getDefaultNextPeriod());

const finalMonth = ref(currentMonthDefault);
const finalYear = ref(currentYearDefault);
const finalWeekIndex = ref(1);
const finalSearch = ref('');
const finalTlFilter = ref('');
const finalLoading = ref(false);
const finalLoadedOnce = ref(false);

const initialFallback = buildMonthWeeksFallback(currentYearDefault, currentMonthDefault);
const finalData = ref({
  has_schedule: false,
  schedule: null,
  available_periods: [],
  month: currentMonthDefault,
  year: currentYearDefault,
  month_name: `${monthNamesFullId[currentMonthDefault - 1]} ${currentYearDefault}`,
  days_in_month: initialFallback.dates.length,
  dates: initialFallback.dates,
  weeks: initialFallback.weeks,
  default_week_index: initialFallback.defaultWeekIndex,
  user_layanan: auth.userLayanan || '',
  total_in_layanan: 0,
  is_layanan_locked: true,
  my_entry: null,
  layanans: [],
  team_leaders: [],
  shift_codes: [],
  nakers: [],
});

const isFinalCurrentMonth = computed(
  () => Number(finalMonth.value) === currentMonthDefault && Number(finalYear.value) === currentYearDefault
);
const isFinalNextMonth = computed(
  () => Number(finalMonth.value) === Number(nextPeriod.value.month) && Number(finalYear.value) === Number(nextPeriod.value.year)
);

const activeFinalWeek = computed(() => {
  const weeks = finalData.value?.weeks || [];
  return weeks.find(w => w.week_index === finalWeekIndex.value) || weeks[0] || null;
});

const activeFinalWeekDates = computed(() => {
  const dates = finalData.value?.dates || [];
  const days = activeFinalWeek.value?.days || [];
  if (!days.length) return [];
  const daySet = new Set(days);
  return dates.filter(d => daySet.has(d.day));
});

const filteredFinalNakers = computed(() => {
  let list = finalData.value?.nakers || [];
  if (finalTlFilter.value) {
    const tlTarget = finalTlFilter.value.trim().toLowerCase();
    list = list.filter(nk => (nk.team_leader || '').trim().toLowerCase() === tlTarget);
  }
  const q = finalSearch.value.trim().toLowerCase();
  if (q) {
    list = list.filter(nk =>
      (nk.nama || '').toLowerCase().includes(q)
      || (nk.username_sip || '').toLowerCase().includes(q)
      || (nk.team_leader || '').toLowerCase().includes(q)
    );
  }
  const meRows = [];
  const otherRows = [];
  for (const nk of list) {
    if (nk.is_me) {
      meRows.push(nk);
    } else {
      otherRows.push(nk);
    }
  }
  return [...meRows, ...otherRows];
});

const finalWeeklyDailySummary = computed(() => {
  return computeWeeklyDailySummary(filteredFinalNakers.value, activeFinalWeekDates.value);
});

const myFinalWeekSummary = computed(() => {
  const me = finalData.value?.my_entry;
  if (!me || !activeFinalWeek.value) return null;
  return computeWeeklyRowCounts(me.days || {}, activeFinalWeek.value.days || []);
});

async function fetchFinalTeamMatrix({ auto = false, weekMode = 'default' } = {}) {
  finalLoading.value = true;
  try {
    const params = {
      month: finalMonth.value,
      year: finalYear.value,
      auto: auto ? 1 : 0,
    };
    const { data } = await api.get('/cuti/final-schedules/matrix', { params });
    if (data) {
      finalData.value = data;
      finalLoadedOnce.value = true;
      if (data.month) finalMonth.value = Number(data.month);
      if (data.year) finalYear.value = Number(data.year);

      const weeks = data.weeks || [];
      if (weekMode === 'last' && weeks.length > 0) {
        finalWeekIndex.value = weeks[weeks.length - 1].week_index;
      } else if (weekMode === 'first') {
        finalWeekIndex.value = 1;
      } else {
        finalWeekIndex.value = Number(data.default_week_index) || 1;
      }
      finalTlFilter.value = '';
    }
  } catch (err) {
    console.error('Failed to load weekly final schedule matrix:', err);
  } finally {
    finalLoading.value = false;
  }
}

function onFinalPeriodChanged() {
  fetchFinalTeamMatrix({ auto: false, weekMode: 'default' });
}

function jumpToFinalCurrentMonth() {
  finalMonth.value = currentMonthDefault;
  finalYear.value = currentYearDefault;
  fetchFinalTeamMatrix({ auto: false, weekMode: 'default' });
}

function jumpToFinalNextMonth() {
  finalMonth.value = Number(nextPeriod.value.month);
  finalYear.value = Number(nextPeriod.value.year);
  fetchFinalTeamMatrix({ auto: false, weekMode: 'first' });
}

function jumpToUploadedPeriod(period) {
  if (!period) return;
  finalMonth.value = Number(period.bulan);
  finalYear.value = Number(period.tahun);
  fetchFinalTeamMatrix({ auto: false, weekMode: 'default' });
}

function jumpToCurrentWeek() {
  jumpToFinalCurrentMonth();
}

defineExpose({
  refresh: () => fetchFinalTeamMatrix({ auto: !finalLoadedOnce.value, weekMode: 'default' }),
});

watch(
  [finalLoading, finalLoadedOnce, finalData, activeFinalWeek, activeFinalWeekDates, myFinalWeekSummary, finalMonth, finalYear],
  () => {
    emit('state-change', {
      loading: finalLoading.value,
      loadedOnce: finalLoadedOnce.value,
      hasSchedule: Boolean(finalData.value?.has_schedule),
      monthName: finalData.value?.month_name || `${monthNamesFullId[finalMonth.value - 1]} ${finalYear.value}`,
      activeWeek: activeFinalWeek.value
        ? {
            week_index: activeFinalWeek.value.week_index,
            label: activeFinalWeek.value.label,
            range_label: activeFinalWeek.value.range_label,
          }
        : null,
      activeWeekDates: activeFinalWeekDates.value || [],
      myEntryDays: finalData.value?.my_entry?.days || null,
      myWeekSummary: myFinalWeekSummary.value,
    });
  },
  { immediate: true, deep: true }
);

onMounted(() => {
  fetchFinalTeamMatrix({ auto: true, weekMode: 'default' });
});
</script>

<template>
  <section :class="embedded ? 'awsp-embedded' : 'awsp-card'">
    <!-- Header Utama (jika di layer utama dashboard agent) -->
    <div class="awsp-head">
      <div class="awsp-head-left">
        <div class="awsp-title-row">
          <span class="awsp-badge">📅 JADWAL MINGGUAN</span>
          <span class="awsp-layanan-chip">
            Layanan: <strong>{{ finalData.user_layanan || auth.userLayanan || '-' }}</strong>
            <template v-if="finalData.has_schedule"> ({{ finalData.total_in_layanan || 0 }} Naker)</template>
          </span>
        </div>
        <p v-if="!embedded" class="awsp-sub">
          <template v-if="showPersonalStrip">Jadwal kerja mingguan Anda &amp; rekan satu layanan</template>
          <template v-else>Jadwal kerja mingguan tim satu layanan</template>
          dari <strong>Jadwal Final DC</strong>
          <template v-if="finalData.schedule"> &bull; {{ finalData.schedule.title }}</template>
        </p>
      </div>

      <div class="awsp-month-controls">
        <select v-model="finalMonth" @change="onFinalPeriodChanged" class="awsp-select-sm">
          <option v-for="m in monthOptions" :key="'awm-' + m.value" :value="m.value">{{ m.label }}</option>
        </select>
        <input
          v-model.number="finalYear"
          @change="onFinalPeriodChanged"
          type="number"
          min="2020"
          max="2050"
          class="awsp-year-input"
        />
        <button
          type="button"
          class="awsp-quick-btn"
          :class="{ active: isFinalCurrentMonth }"
          @click="jumpToFinalCurrentMonth"
        >
          Bulan Ini
        </button>
        <button
          type="button"
          class="awsp-quick-btn"
          :class="{ active: isFinalNextMonth }"
          @click="jumpToFinalNextMonth"
        >
          Bulan Depan
        </button>
        <button
          type="button"
          class="awsp-nav-btn awsp-refresh-sq"
          @click="fetchFinalTeamMatrix({ auto: false, weekMode: 'default' })"
          :disabled="finalLoading"
          title="Muat ulang jadwal mingguan"
        >
          ↻
        </button>
      </div>
    </div>

    <div class="awsp-body">
      <div v-if="finalLoading" class="awsp-loading-box">
        Memuat jadwal mingguan layanan {{ finalData.user_layanan || auth.userLayanan || '' }}...
      </div>

      <div v-else-if="!finalData.has_schedule" class="awsp-empty-box">
        <div>
          <strong>Belum ada Jadwal Final yang diunggah Desk Control untuk {{ finalData.month_name || `${monthNamesFullId[finalMonth - 1]} ${finalYear}` }}.</strong>
          <p class="awsp-empty-sub">
            Setelah DC mengunggah Jadwal Final, jadwal mingguan Anda dan rekan satu layanan akan tampil langsung di sini.
          </p>
        </div>
        <div v-if="finalData.available_periods?.length" class="awsp-period-jump-row">
          <span>Periode tersedia:</span>
          <button
            v-for="ap in finalData.available_periods"
            :key="'ap-' + ap.tahun + '-' + ap.bulan"
            type="button"
            class="awsp-jump-period-btn"
            @click="jumpToUploadedPeriod(ap)"
          >
            📅 Buka {{ ap.label }}
          </button>
        </div>
      </div>

      <template v-else>
        <!-- Ringkasan Jadwal Pribadi Minggu Aktif (opsional jika belum tampil di panel atas) -->
        <div v-if="showPersonalStrip && finalData.my_entry && activeFinalWeek" class="awsp-my-week-strip">
          <div class="mws-head">
            <span class="mws-title">👤 Jadwal Anda — {{ activeFinalWeek.label }} ({{ activeFinalWeek.range_label }})</span>
            <span v-if="myFinalWeekSummary" class="mws-stats">
              Shift: <strong>{{ myFinalWeekSummary.shift }}</strong> &bull;
              OFF (L): <strong>{{ myFinalWeekSummary.off }}</strong>
              <template v-if="myFinalWeekSummary.cuti > 0"> &bull; Cuti: <strong>{{ myFinalWeekSummary.cuti }}</strong></template>
            </span>
          </div>
          <div class="mws-days">
            <div
              v-for="d in activeFinalWeekDates"
              :key="'mws-' + d.day"
              class="mws-day-chip"
              :class="{ 'is-today': d.is_today, 'is-wknd': d.is_weekend }"
            >
              <span class="mws-d-lbl">{{ d.day_name }} {{ d.day }}</span>
              <span
                v-if="finalData.my_entry.days?.[d.day] || finalData.my_entry.days?.[String(d.day)]"
                class="fs-badge"
                :class="getFinalShiftBadgeClass(finalData.my_entry.days?.[d.day] || finalData.my_entry.days?.[String(d.day)])"
              >
                {{ finalData.my_entry.days?.[d.day] || finalData.my_entry.days?.[String(d.day)] }}
              </span>
              <span v-else class="mws-dash">-</span>
            </div>
          </div>
        </div>

        <!-- Bar Pilihan Minggu + Legenda -->
        <div class="awsp-week-bar">
          <div class="awsp-week-pills">
            <button
              v-for="wk in finalData.weeks"
              :key="'wk-' + wk.week_index"
              type="button"
              class="awsp-week-btn"
              :class="{ active: activeFinalWeek?.week_index === wk.week_index, 'is-current': wk.is_current_week }"
              @click="finalWeekIndex = wk.week_index"
            >
              <span v-if="wk.is_current_week" class="wk-now-dot" title="Minggu Ini"></span>
              <span>{{ wk.label }}</span>
              <small>({{ wk.range_label }})</small>
            </button>
          </div>

          <div class="awsp-week-right">
            <div class="awsp-legend-mini">
              <span class="leg-chip fs-badge-po">P/O</span>
              <span class="leg-chip fs-badge-fg">F/G</span>
              <span class="leg-chip fs-badge-ai">A/I</span>
              <span class="leg-chip fs-badge-off">L: OFF</span>
              <span class="leg-chip fs-badge-cuti">CUTI</span>
              <span class="leg-chip fs-badge-ctd">CTD</span>
            </div>
            <button
              type="button"
              class="awsp-quick-btn"
              :class="{ active: isFinalCurrentMonth && activeFinalWeek?.is_current_week }"
              @click="jumpToCurrentWeek"
            >
              Minggu Ini
            </button>
          </div>
        </div>

        <!-- Filter Pencarian & Team Leader -->
        <div class="awsp-matrix-filters">
          <input
            v-model="finalSearch"
            type="text"
            placeholder="Cari nama rekan satu layanan / TL..."
            class="awsp-search-input"
          />
          <select
            v-if="finalData.team_leaders && finalData.team_leaders.length > 1"
            v-model="finalTlFilter"
            class="awsp-select-sm awsp-select-layanan"
          >
            <option value="">Semua Team Leader ({{ finalData.total_in_layanan || 0 }})</option>
            <option v-for="tl in finalData.team_leaders" :key="'ftl-' + tl" :value="tl">TL: {{ tl }}</option>
          </select>
          <span class="awsp-team-counter">
            Menampilkan <strong>{{ filteredFinalNakers.length }}</strong> dari <strong>{{ finalData.total_in_layanan || filteredFinalNakers.length }}</strong> naker ({{ finalData.user_layanan || '-' }})
          </span>
        </div>

        <div v-if="filteredFinalNakers.length === 0" class="awsp-empty-box">
          <template v-if="!finalData.user_layanan">
            Layanan akun Anda belum terhubung dengan data Jadwal Final ini. Hubungi Desk Control untuk sinkronisasi profil layanan.
          </template>
          <template v-else>
            Tidak ada rekan kerja di layanan <strong>{{ finalData.user_layanan }}</strong> yang cocok dengan pencarian Anda.
          </template>
        </div>

        <div v-else class="awsp-table-scroll" :class="{ 'is-compact': !embedded }">
          <table class="awsp-matrix-table">
            <thead>
              <tr>
                <th class="sticky-no">NO</th>
                <th class="sticky-nama">NAMA &amp; TEAM LEADER</th>
                <th
                  v-for="d in activeFinalWeekDates"
                  :key="'mh-' + d.day"
                  class="th-day th-week-day"
                  :class="{ 'is-wknd': d.is_weekend, 'is-today-col': d.is_today }"
                >
                  <div class="th-d-num">
                    {{ d.day }}
                    <span v-if="d.is_today" class="th-today-tag">HARI INI</span>
                  </div>
                  <div class="th-d-name">{{ d.day_name }}</div>
                </th>
                <th class="th-sum sum-shift">SHIFT</th>
                <th class="th-sum sum-l">L</th>
                <th class="th-sum sum-cuti">CUTI</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="(nk, idx) in filteredFinalNakers"
                :key="'mr-' + nk.id"
                :class="{ 'is-me': nk.is_me }"
              >
                <td class="sticky-no">{{ idx + 1 }}</td>
                <td class="sticky-nama">
                  <div class="mn-name-row">
                    <span class="mn-name">{{ nk.nama }}</span>
                    <span v-if="nk.is_me" class="mn-me-badge">★ ANDA</span>
                  </div>
                  <div class="mn-lay">
                    {{ nk.layanan || '-' }}
                    <span v-if="nk.team_leader"> &bull; TL: {{ nk.team_leader }}</span>
                  </div>
                </td>
                <td
                  v-for="d in activeFinalWeekDates"
                  :key="'mc-' + nk.id + '-' + d.day"
                  class="td-day td-week-day"
                  :class="{ 'is-wknd': d.is_weekend, 'is-today-col': d.is_today }"
                  :title="`${nk.nama} • ${d.date} • ${getFinalShiftLabel(nk.days?.[d.day] || nk.days?.[String(d.day)])}`"
                >
                  <span
                    v-if="nk.days?.[d.day] || nk.days?.[String(d.day)]"
                    class="fs-badge"
                    :class="getFinalShiftBadgeClass(nk.days?.[d.day] || nk.days?.[String(d.day)])"
                  >
                    {{ nk.days?.[d.day] || nk.days?.[String(d.day)] }}
                  </span>
                  <span v-else class="td-dash">-</span>
                </td>
                <td class="td-sum text-emerald">
                  {{ computeWeeklyRowCounts(nk.days, activeFinalWeek?.days || []).shift }}
                </td>
                <td class="td-sum text-off-dark">
                  {{ computeWeeklyRowCounts(nk.days, activeFinalWeek?.days || []).off }}
                </td>
                <td class="td-sum text-purple">
                  {{ computeWeeklyRowCounts(nk.days, activeFinalWeek?.days || []).cuti }}
                </td>
              </tr>
            </tbody>
            <tfoot>
              <tr class="awsp-wk-foot">
                <td class="sticky-no"></td>
                <td class="sticky-nama"><strong>ON DUTY / OFF (L) / CUTI</strong></td>
                <td
                  v-for="d in activeFinalWeekDates"
                  :key="'wf-' + d.day"
                  class="td-wk-foot"
                  :class="{ 'is-wknd': d.is_weekend, 'is-today-col': d.is_today }"
                >
                  <span class="text-emerald">{{ finalWeeklyDailySummary[d.day]?.onDuty || 0 }}</span> /
                  <span class="text-off-dark">{{ finalWeeklyDailySummary[d.day]?.off || 0 }}</span> /
                  <span class="text-purple">{{ finalWeeklyDailySummary[d.day]?.leave || 0 }}</span>
                </td>
                <td colspan="3" class="td-wk-foot">Total: {{ filteredFinalNakers.length }} Org</td>
              </tr>
            </tfoot>
          </table>
        </div>
      </template>
    </div>
  </section>
</template>

<style scoped>
.awsp-card {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 16px;
  box-shadow: 0 2px 10px rgba(15, 23, 42, 0.04);
  display: flex;
  flex-direction: column;
  overflow: hidden;
  min-width: 0;
}
.awsp-embedded {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.awsp-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 10px 16px;
  padding: 12px 18px;
  background: #f8fafc;
  border-bottom: 1px solid #e2e8f0;
}
.awsp-embedded .awsp-head {
  padding: 8px 12px;
  border-radius: 10px;
  border: 1px solid #e2e8f0;
}
.awsp-head-left {
  display: flex;
  flex-direction: column;
  gap: 3px;
  min-width: 220px;
  flex: 1 1 280px;
}
.awsp-title-row {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
}
.awsp-badge {
  display: inline-flex;
  align-items: center;
  padding: 3px 9px;
  border-radius: 999px;
  background: #ecfdf5;
  border: 1px solid #a7f3d0;
  color: #047857;
  font-size: 0.72rem;
  font-weight: 800;
}
.awsp-layanan-chip {
  font-size: 0.76rem;
  font-weight: 600;
  color: #1e3a8a;
  background: #eff6ff;
  border: 1px solid #bfdbfe;
  border-radius: 8px;
  padding: 3px 9px;
}
.awsp-sub {
  margin: 0;
  font-size: 0.76rem;
  color: #64748b;
}

.awsp-month-controls {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 5px;
  flex-shrink: 0;
  margin-left: auto;
}
.awsp-nav-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 30px;
  height: 30px;
  padding: 0;
  margin: 0;
  border-radius: 8px;
  border: 1px solid #cbd5e1;
  background: #ffffff;
  color: #334155;
  font-weight: 800;
  cursor: pointer;
  flex-shrink: 0;
}
.awsp-refresh-sq {
  font-size: 0.95rem;
}
.awsp-nav-btn:hover:not(:disabled) {
  background: #f1f5f9;
}
.awsp-select-sm,
.awsp-year-input,
.awsp-search-input {
  width: auto;
  height: 30px;
  margin: 0;
  padding: 0 9px;
  border-radius: 8px;
  border: 1px solid #cbd5e1;
  font-size: 0.78rem;
  font-weight: 700;
  color: #0f172a;
  background: #ffffff;
}
.awsp-select-sm {
  min-width: 112px;
}
.awsp-year-input {
  width: 68px;
  min-width: 68px;
  text-align: center;
}
.awsp-select-layanan {
  width: auto;
  max-width: 240px;
  text-overflow: ellipsis;
}
.awsp-search-input {
  width: 220px;
  font-weight: 600;
}
.awsp-quick-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  height: 30px;
  margin: 0;
  padding: 0 10px;
  border-radius: 8px;
  border: 1px solid #cbd5e1;
  background: #ffffff;
  color: #475569;
  font-size: 0.74rem;
  font-weight: 700;
  cursor: pointer;
  white-space: nowrap;
}
.awsp-quick-btn.active {
  background: #2563eb;
  border-color: #2563eb;
  color: #ffffff;
}

.awsp-body {
  padding: 14px 16px;
  display: flex;
  flex-direction: column;
  gap: 10px;
}
.awsp-embedded .awsp-body {
  padding: 0;
}

.awsp-loading-box,
.awsp-empty-box {
  padding: 20px 14px;
  text-align: center;
  color: #64748b;
  background: #f8fafc;
  border-radius: 10px;
  border: 1px dashed #cbd5e1;
  font-size: 0.8rem;
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 8px;
}
.awsp-empty-sub {
  margin: 4px 0 0;
  font-size: 0.75rem;
  color: #64748b;
}
.awsp-period-jump-row {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  justify-content: center;
  gap: 8px;
  font-size: 0.74rem;
}
.awsp-jump-period-btn {
  border: 1px solid #93c5fd;
  background: #eff6ff;
  color: #1d4ed8;
  padding: 5px 11px;
  border-radius: 8px;
  font-size: 0.74rem;
  font-weight: 800;
  cursor: pointer;
}
.awsp-jump-period-btn:hover { background: #dbeafe; }

.awsp-my-week-strip {
  border: 1px solid #bfdbfe;
  background: #f0f7ff;
  border-radius: 10px;
  padding: 9px 12px;
  display: flex;
  flex-direction: column;
  gap: 7px;
}
.mws-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px;
  font-size: 0.76rem;
}
.mws-title {
  font-weight: 800;
  color: #1e3a8a;
}
.mws-stats {
  color: #334155;
  font-size: 0.73rem;
}
.mws-days {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(72px, 1fr));
  gap: 6px;
}
.mws-day-chip {
  background: #ffffff;
  border: 1px solid #dbeafe;
  border-radius: 8px;
  padding: 5px 6px;
  display: flex;
  flex-direction: column;
  align-items: center;
  text-align: center;
  gap: 3px;
}
.mws-day-chip.is-wknd {
  background: #fff8f8;
  border-color: #fecdd3;
}
.mws-day-chip.is-today {
  border-color: #2563eb;
  box-shadow: inset 0 0 0 1px #2563eb;
}
.mws-d-lbl {
  font-size: 0.66rem;
  font-weight: 700;
  color: #64748b;
}
.mws-dash {
  color: #94a3b8;
  font-size: 0.72rem;
}

.awsp-week-bar {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
}
.awsp-week-pills {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 4px;
}
.awsp-week-btn {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  border: 1px solid #cbd5e1;
  background: #ffffff;
  color: #334155;
  padding: 4px 9px;
  border-radius: 7px;
  font-size: 0.72rem;
  font-weight: 700;
  cursor: pointer;
}
.awsp-week-btn small {
  font-weight: 600;
  opacity: 0.8;
}
.awsp-week-btn.is-current:not(.active) {
  border-color: #6ee7b7;
  background: #ecfdf5;
  color: #065f46;
}
.awsp-week-btn.active {
  background: #1d4ed8;
  border-color: #1d4ed8;
  color: #ffffff;
}
.wk-now-dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: #10b981;
  display: inline-block;
}
.awsp-week-btn.active .wk-now-dot {
  background: #a7f3d0;
}
.awsp-week-right {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  margin-left: auto;
}
.awsp-legend-mini {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
}
.leg-chip {
  font-size: 0.64rem;
  font-weight: 800;
  padding: 2px 6px;
  border-radius: 5px;
}

.awsp-matrix-filters {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
}
.awsp-team-counter {
  margin-left: auto;
  font-size: 0.73rem;
  color: #64748b;
}

.awsp-table-scroll {
  overflow: auto;
  max-height: 580px;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
}
.awsp-table-scroll.is-compact {
  max-height: 580px;
}

.awsp-matrix-table {
  width: 100%;
  border-collapse: separate;
  border-spacing: 0;
  font-size: 0.77rem;
}
.awsp-matrix-table th,
.awsp-matrix-table td {
  border-right: 1px solid #e2e8f0;
  border-bottom: 1px solid #e2e8f0;
  padding: 6px 5px;
  text-align: center;
  white-space: nowrap;
}
.awsp-matrix-table thead th {
  position: sticky;
  top: 0;
  z-index: 3;
  background: #0f766e;
  color: #ffffff;
  font-weight: 800;
  padding: 6px 5px;
}
.awsp-matrix-table thead th.is-wknd {
  background: #be123c;
}
.awsp-matrix-table th.is-today-col {
  background: #1d4ed8 !important;
}
.awsp-matrix-table td.is-today-col {
  background: #eff6ff;
}
.th-week-day {
  min-width: 58px;
}
.th-d-num {
  font-size: 0.76rem;
}
.th-d-name {
  font-size: 0.62rem;
  opacity: 0.9;
}
.th-today-tag {
  display: inline-block;
  margin-left: 3px;
  padding: 1px 4px;
  border-radius: 4px;
  background: #fef08a;
  color: #854d0e;
  font-size: 0.55rem;
  font-weight: 900;
  vertical-align: middle;
}

.sticky-no {
  position: sticky;
  left: 0;
  z-index: 2;
  background: #ffffff;
  width: 34px;
  min-width: 34px;
}
.sticky-nama {
  position: sticky;
  left: 34px;
  z-index: 2;
  background: #ffffff;
  text-align: left !important;
  min-width: 215px;
  padding: 6px 10px !important;
}
.awsp-matrix-table thead .sticky-no,
.awsp-matrix-table thead .sticky-nama {
  z-index: 5;
  background: #0f766e;
}
.awsp-matrix-table tr.is-me td {
  background: #eff6ff;
  border-bottom: 2px solid #93c5fd;
}
.awsp-matrix-table tr.is-me td.is-wknd {
  background: #eef2ff;
}
.awsp-matrix-table tr.is-me td.is-today-col {
  background: #dbeafe;
}
.awsp-matrix-table tr.is-me .sticky-no {
  background: #dbeafe;
  color: #1d4ed8;
  font-weight: 900;
  border-left: 4px solid #2563eb;
}
.awsp-matrix-table tr.is-me .sticky-nama {
  background: #dbeafe;
}
.awsp-matrix-table tr.is-me .mn-name {
  color: #1e3a8a;
}
.mn-name-row {
  display: flex;
  align-items: center;
  gap: 6px;
}
.mn-name {
  font-weight: 800;
  color: #0f172a;
  line-height: 1.3;
}
.mn-me-badge {
  padding: 2px 7px;
  border-radius: 999px;
  background: #1d4ed8;
  color: #ffffff;
  font-size: 0.6rem;
  font-weight: 900;
  letter-spacing: 0.02em;
  flex-shrink: 0;
}
.mn-lay {
  font-size: 0.67rem;
  line-height: 1.3;
  color: #64748b;
  max-width: 360px;
  overflow: hidden;
  text-overflow: ellipsis;
}
.td-day.is-wknd {
  background: #fff5f5;
}
.td-dash {
  color: #cbd5e1;
}

.th-sum.sum-shift { background: #047857; }
.th-sum.sum-l { background: #000000; }
.th-sum.sum-cuti { background: #7030a0; }
.td-sum {
  font-weight: 800;
  background: #f8fafc;
}
.text-emerald { color: #047857; }
.text-off-dark { color: #0f172a; }
.text-purple { color: #7030a0; }

.awsp-wk-foot td {
  position: sticky;
  bottom: 0;
  z-index: 4;
  background: #f1f5f9 !important;
  font-size: 0.72rem;
  font-weight: 800;
  padding: 7px 5px;
  border-top: 2px solid #cbd5e1;
}
.awsp-matrix-table tfoot .sticky-no,
.awsp-matrix-table tfoot .sticky-nama {
  z-index: 6;
  background: #f1f5f9 !important;
}

.fs-badge {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  text-align: center;
  min-width: 31px;
  padding: 3px 8px;
  border-radius: 6px;
  font-size: 0.72rem;
  font-weight: 800;
  line-height: 1.25;
}
.fs-badge-shift {
  background: #ecfdf5;
  color: #065f46;
  border: 1px solid #a7f3d0;
}
.fs-badge-po {
  background: #f97316;
  color: #000000;
  border: 1px solid #ea580c;
}
.fs-badge-fg {
  background: #fde047;
  color: #000000;
  border: 1px solid #eab308;
}
.fs-badge-ai {
  background: #ffffff;
  color: #0f172a;
  border: 1px solid #94a3b8;
}
.fs-badge-tr {
  background: #dbeafe;
  color: #1e40af;
  border: 1px solid #93c5fd;
}
.fs-badge-off {
  background: #000000;
  color: #ffffff;
  border: 1px solid #000000;
}
.fs-badge-cuti {
  background: #7030a0;
  color: #ffffff;
}
.fs-badge-ctd {
  background: #e11d48;
  color: #ffffff;
}
.fs-badge-ctsk {
  background: #ecfccb;
  color: #3f6212;
  border: 1px solid #bef264;
}
.fs-badge-resign {
  background: #f1f5f9;
  color: #64748b;
  text-decoration: line-through;
}

@media (max-width: 768px) {
  .awsp-head {
    padding: 12px 14px;
    gap: 10px;
  }
  .awsp-head-left {
    min-width: 0;
    flex: 1 1 100%;
  }
  .awsp-month-controls {
    width: 100%;
    margin-left: 0;
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
  }
  .awsp-month-controls .awsp-select-sm {
    order: 1;
    flex: 1 1 calc(100% - 116px);
    min-width: 0;
  }
  .awsp-month-controls .awsp-year-input {
    order: 2;
    width: 72px;
    min-width: 72px;
  }
  .awsp-month-controls .awsp-refresh-sq {
    order: 3;
    width: 32px;
    flex: 0 0 32px;
  }
  .awsp-month-controls .awsp-quick-btn {
    order: 4;
    flex: 1 1 calc(50% - 3px);
  }
  .awsp-body {
    padding: 12px 14px;
    gap: 10px;
  }
  .awsp-week-bar {
    gap: 8px;
  }
  .awsp-week-pills {
    width: 100%;
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 6px;
  }
  .awsp-week-btn {
    width: 100%;
    justify-content: center;
    padding: 6px 6px;
    font-size: 0.7rem;
  }
  .awsp-week-btn:last-child:nth-child(odd) {
    grid-column: 1 / -1;
  }
  .awsp-week-right {
    width: 100%;
    margin-left: 0;
    justify-content: space-between;
    gap: 6px;
  }
  .awsp-legend-mini {
    gap: 3px;
  }
  .leg-chip {
    font-size: 0.61rem;
    padding: 2px 5px;
  }
  .awsp-matrix-filters {
    flex-direction: column;
    align-items: stretch;
    gap: 7px;
  }
  .awsp-search-input,
  .awsp-matrix-filters .awsp-select-layanan {
    order: initial;
    width: 100%;
    max-width: 100%;
    height: 34px;
  }
  .awsp-team-counter {
    margin-left: 0;
    font-size: 0.7rem;
    line-height: 1.35;
  }
  .awsp-table-scroll.is-compact {
    max-height: 430px;
  }
  .sticky-no,
  .sticky-nama,
  .awsp-matrix-table tfoot .sticky-no,
  .awsp-matrix-table tfoot .sticky-nama {
    position: static;
    left: auto;
    z-index: auto;
  }
  .awsp-matrix-table thead .sticky-no,
  .awsp-matrix-table thead .sticky-nama {
    position: sticky;
    top: 0;
    left: auto;
    z-index: 3;
  }
  .sticky-no {
    width: 30px;
    min-width: 30px;
    padding: 6px 4px;
  }
  .sticky-nama {
    min-width: 155px;
    max-width: 175px;
    padding: 6px 8px !important;
  }
  .mn-name {
    max-width: 112px;
    overflow: hidden;
    text-overflow: ellipsis;
  }
  .mn-lay {
    max-width: 155px;
  }
  .th-week-day {
    min-width: 48px;
  }
}
</style>
