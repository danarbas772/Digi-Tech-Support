<script setup>
import { ref, onMounted, onUnmounted, computed, watch } from 'vue';
import { useRouter, useRoute } from 'vue-router';
import { useAuthStore } from '../stores/auth';
import { useBmkgTime } from '../composables/useBmkgTime';

const router = useRouter();
const route = useRoute();
const auth = useAuthStore();
const bmkgTime = useBmkgTime();

const isFullscreen = ref(false);
const currentTheme = ref(localStorage.getItem('clock_theme') || 'light');

// Mode: Apakah cuman jam nya saja (tanpa telemetri drift dll)
const isClockOnly = ref(route.query.only === '1' || route.query.only === 'true' || route.query.mode === 'only' || route.path === '/jam');

watch(() => route.query.only, (val) => {
  if (val === '1' || val === 'true') {
    isClockOnly.value = true;
  }
});

function toggleClockOnly() {
  isClockOnly.value = !isClockOnly.value;
}

function toggleTheme() {
  currentTheme.value = currentTheme.value === 'light' ? 'dark' : 'light';
  localStorage.setItem('clock_theme', currentTheme.value);
}

// Mulai jam realtime BMKG & PC
onMounted(() => {
  bmkgTime.startBmkgClock();
  document.addEventListener('fullscreenchange', handleFullscreenChange);
});

onUnmounted(() => {
  document.removeEventListener('fullscreenchange', handleFullscreenChange);
});

function handleFullscreenChange() {
  isFullscreen.value = Boolean(document.fullscreenElement);
}

function toggleFullscreen() {
  if (!document.fullscreenElement) {
    document.documentElement.requestFullscreen().catch(() => {});
  } else {
    if (document.exitFullscreen) {
      document.exitFullscreen().catch(() => {});
    }
  }
}

function handleLoginNavigation() {
  if (auth.isAuthenticated) {
    if (auth.hasRole('Agent') || auth.hasRole('Management') || auth.hasRole('Non-CSO')) {
      router.push({ name: 'agent-dashboard' });
    } else if (auth.hasRole('TS')) {
      router.push({ name: 'gangguan-list' });
    } else {
      router.push({ name: 'dashboard' });
    }
  } else {
    router.push({ name: 'login' });
  }
}

// Format tanggal lokal PC
const pcDateString = computed(() => {
  const d = bmkgTime.pcTime.value;
  const options = { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' };
  return d.toLocaleDateString('id-ID', options);
});
</script>

<template>
  <div class="clock-landing-wrapper" :class="'theme-' + currentTheme">
    <!-- Ambient glowing backgrounds -->
    <div class="ambient-glow glow-top"></div>
    <div class="ambient-glow glow-center"></div>
    <div class="ambient-grid"></div>

    <!-- ─── Top Bar ─── -->
    <header class="clock-top-bar">
      <!-- Brand & Title (Kiri Atas) -->
      <div class="clock-brand">
        <img
          :src="'/logo.png'"
          alt="Logo"
          class="brand-logo-img"
          @error="$event.target.style.display='none'; $event.target.nextElementSibling.style.display='inline-flex';"
        />
        <div class="brand-logo-fallback">
          <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2.2">
            <path d="M12 2L2 7l10 5 10-5-10-5z"/><path d="M2 17l10 5 10-5"/><path d="M2 12l10 5 10-5"/>
          </svg>
        </div>
        <div class="brand-meta">
          <h1 class="brand-name">WORKHUB</h1>
          <span class="brand-badge">ICONNET Contact Center Platform &bull; Waktu Standar Operasional</span>
        </div>
      </div>

      <!-- Action Buttons (Kanan Atas) -->
      <div class="clock-top-actions">
        <!-- Toggle Tema (Terang / Gelap) -->
        <button
          type="button"
          class="btn-icon-top"
          @click="toggleTheme"
          :title="currentTheme === 'light' ? 'Beralih ke Tema Gelap' : 'Beralih ke Tema Terang'"
        >
          <svg v-if="currentTheme === 'light'" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"></path>
          </svg>
          <svg v-else width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <circle cx="12" cy="12" r="5"></circle>
            <line x1="12" y1="1" x2="12" y2="3"></line>
            <line x1="12" y1="21" x2="12" y2="23"></line>
            <line x1="4.22" y1="4.22" x2="5.64" y2="5.64"></line>
            <line x1="18.36" y1="18.36" x2="19.78" y2="19.78"></line>
            <line x1="1" y1="12" x2="3" y2="12"></line>
            <line x1="21" y1="12" x2="23" y2="12"></line>
            <line x1="4.22" y1="19.78" x2="5.64" y2="18.36"></line>
            <line x1="18.36" y1="5.64" x2="19.78" y2="4.22"></line>
          </svg>
          <span class="btn-top-text">{{ currentTheme === 'light' ? 'Mode Gelap' : 'Mode Terang' }}</span>
        </button>

        <!-- Toggle Fullscreen Button -->
        <button
          type="button"
          class="btn-icon-top"
          @click="toggleFullscreen"
          :title="isFullscreen ? 'Keluar Layar Penuh' : 'Mode Layar Penuh'"
        >
          <svg v-if="!isFullscreen" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <path d="M8 3H5a2 2 0 0 0-2 2v3m18 0V5a2 2 0 0 0-2-2h-3m0 18h3a2 2 0 0 0 2-2v-3M3 16v3a2 2 0 0 0 2 2h3"></path>
          </svg>
          <svg v-else width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <path d="M8 3v3a2 2 0 0 1-2 2H3m18 0h-3a2 2 0 0 1-2-2V3m0 18v-3a2 2 0 0 1 2-2h3M3 16h3a2 2 0 0 1 2 2v3"></path>
          </svg>
          <span class="btn-top-text">{{ isFullscreen ? 'Kecilkan' : 'Layar Penuh' }}</span>
        </button>

        <!-- Tombol Login di Atas Sebelah Kanan -->
        <button
          v-if="!isClockOnly || auth.isAuthenticated"
          type="button"
          class="btn-top-login"
          @click="handleLoginNavigation"
          :title="auth.isAuthenticated ? 'Menuju ke Dashboard' : 'Masuk ke Sistem'"
        >
          <span class="login-btn-icon">
            <svg v-if="!auth.isAuthenticated" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"></path>
              <polyline points="10 17 15 12 10 7"></polyline>
              <line x1="15" y1="12" x2="3" y2="12"></line>
            </svg>
            <svg v-else width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
              <rect x="3" y="3" width="7" height="9"></rect>
              <rect x="14" y="3" width="7" height="5"></rect>
              <rect x="14" y="12" width="7" height="9"></rect>
              <rect x="3" y="16" width="7" height="5"></rect>
            </svg>
          </span>
          <span class="login-btn-label">
            {{ auth.isAuthenticated ? 'Buka Dashboard' : 'Login' }}
          </span>
        </button>
      </div>
    </header>

    <!-- ─── Main Content Hero: Jam Besar Layar Penuh ─── -->
    <main :class="['clock-hero-content', { 'is-clock-only-hero': isClockOnly }]">
      <!-- Tag / Header Badge -->
      <div class="clock-badge-container">
        <span class="clock-live-pill">
          <span class="live-dot"></span>
          REAL-TIME CLOCK &bull; STANDAR RESMI OPERASIONAL
        </span>
      </div>

      <!-- Jam Digital Raksasa Full Layar -->
      <div class="clock-digits-wrap" :class="{ 'is-drift-warn': Math.abs(bmkgTime.driftSeconds.value) > 2 }">
        <div class="time-digit-block">
          <span class="digit-num">{{ bmkgTime.hours.value }}</span>
          <span class="digit-label">JAM</span>
        </div>
        <span class="time-separator">:</span>
        <div class="time-digit-block">
          <span class="digit-num">{{ bmkgTime.minutes.value }}</span>
          <span class="digit-label">MENIT</span>
        </div>
        <span class="time-separator">:</span>
        <div class="time-digit-block">
          <span class="digit-num digit-seconds">{{ bmkgTime.seconds.value }}</span>
          <span class="digit-label">DETIK</span>
        </div>
        <div class="timezone-vertical">
          <span class="tz-badge">{{ bmkgTime.timezone.value }}</span>
        </div>
      </div>

      <!-- Hari & Tanggal Lengkap -->
      <div class="clock-date-banner">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
          <rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect>
          <line x1="16" y1="2" x2="16" y2="6"></line>
          <line x1="8" y1="2" x2="8" y2="6"></line>
          <line x1="3" y1="10" x2="21" y2="10"></line>
        </svg>
        <span class="full-date-text">{{ bmkgTime.dateString.value }}</span>
      </div>

      <!-- ─── Panel Telemetri: Kesesuaian dengan Jam PC & BMKG ─── -->
      <section v-if="!isClockOnly" class="telemetry-panel">
        <div class="telemetry-header">
          <div class="telemetry-title-group">
            <div class="telemetry-icon-wrap" :class="{ 'ok': Math.abs(bmkgTime.driftSeconds.value) <= 2, 'warn': Math.abs(bmkgTime.driftSeconds.value) > 2 }">
              <svg v-if="Math.abs(bmkgTime.driftSeconds.value) <= 2" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                <polyline points="20 6 9 17 4 12"></polyline>
              </svg>
              <svg v-else width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                <circle cx="12" cy="12" r="10"></circle>
                <line x1="12" y1="8" x2="12" y2="12"></line>
                <line x1="12" y1="16" x2="12.01" y2="16"></line>
              </svg>
            </div>
            <div>
              <h3 class="telemetry-heading">Kesesuaian Jam PC dengan Tanda Waktu Resmi</h3>
              <p class="telemetry-subheading">
                Memastikan presisi catatan pelaporan gangguan, SLA penanganan, dan durasi downtime.
              </p>
            </div>
          </div>

          <!-- Re-sync button -->
          <button
            type="button"
            class="btn-resync"
            @click="bmkgTime.syncWithBmkg()"
            :disabled="bmkgTime.isSyncing.value"
            title="Perbarui sinkronisasi sekarang"
          >
            <svg
              width="15"
              height="15"
              viewBox="0 0 24 24"
              fill="none"
              stroke="currentColor"
              stroke-width="2.2"
              :class="{ 'animate-spin': bmkgTime.isSyncing.value }"
            >
              <polyline points="23 4 23 10 17 10"></polyline>
              <polyline points="1 20 1 14 7 14"></polyline>
              <path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"></path>
            </svg>
            <span>{{ bmkgTime.isSyncing.value ? 'Sinkronisasi...' : 'Sinkronkan Ulang' }}</span>
          </button>
        </div>

        <!-- 3 Cards: Jam PC vs Status vs Jam BMKG -->
        <div class="telemetry-grid">
          <!-- Card 1: Jam PC / Perangkat Klien -->
          <div class="telemetry-card card-pc">
            <div class="t-card-header">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <rect x="2" y="3" width="20" height="14" rx="2" ry="2"></rect>
                <line x1="8" y1="21" x2="16" y2="21"></line>
                <line x1="12" y1="17" x2="12" y2="21"></line>
              </svg>
              <span>JAM PC / PERANGKAT ANDA</span>
            </div>
            <div class="t-card-value">
              {{ bmkgTime.pcTimeString.value }}
            </div>
            <div class="t-card-sub">
              <span>Waktu Lokal Device</span>
              <span class="t-bullet">&bull;</span>
              <span>{{ pcDateString }}</span>
            </div>
          </div>

          <!-- Card 2: Kesesuaian & Selisih Waktu -->
          <div class="telemetry-card card-status" :class="bmkgTime.driftDiagnosis.value.badgeClass">
            <div class="t-card-header">
              <span class="status-indicator-dot"></span>
              <span>STATUS KESESUAIAN</span>
            </div>
            <div class="status-badge-highlight">
              <span class="status-badge-text">{{ bmkgTime.driftDiagnosis.value.badge }}</span>
              <span class="status-diff-text">
                {{ bmkgTime.driftSeconds.value === 0 
                  ? '(Selisih 0 Detik - Tepat)' 
                  : (bmkgTime.driftSeconds.value > 0 
                      ? `(+${bmkgTime.driftSeconds.value} dtk tertinggal)` 
                      : `(${bmkgTime.driftSeconds.value} dtk mendahului)`) 
                }}
              </span>
            </div>
            <div class="t-card-sub status-explanation">
              {{ bmkgTime.driftDiagnosis.value.desc }}
            </div>
          </div>

          <!-- Card 3: Jam Standar BMKG RI -->
          <div class="telemetry-card card-bmkg">
            <div class="t-card-header">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <circle cx="12" cy="12" r="10"></circle>
                <polyline points="12 6 12 12 16 14"></polyline>
              </svg>
              <span>JAM RESMI BMKG RI</span>
            </div>
            <div class="t-card-value highlight-bmkg">
              {{ bmkgTime.timeString.value }} <small class="t-tz">{{ bmkgTime.timezone.value }}</small>
            </div>
            <div class="t-card-sub">
              <span>{{ bmkgTime.sourceName.value }}</span>
              <span class="t-bullet">&bull;</span>
              <span>Latency: {{ bmkgTime.latencyMs.value }} ms</span>
            </div>
          </div>
        </div>
      </section>
    </main>

    <!-- ─── Footer ─── -->
    <footer class="clock-footer">
      <div class="footer-links">
        <a :href="bmkgTime.bmkgUrl.value" target="_blank" rel="noopener noreferrer" class="footer-ref-link">
          <span>Tanda Waktu Indonesia BMKG (jam.bmkg.go.id)</span>
          <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"></path>
            <polyline points="15 3 21 3 21 9"></polyline>
            <line x1="10" y1="14" x2="21" y2="3"></line>
          </svg>
        </a>
        <span class="footer-bullet">&bull;</span>
        <span>ICONNET Contact Center Platform &mdash; WORKHUB</span>
      </div>
    </footer>
  </div>
</template>

<style scoped>
.clock-landing-wrapper {
  position: relative;
  min-height: 100vh;
  width: 100%;
  background-color: #090e17;
  color: #f8fafc;
  display: flex;
  flex-direction: column;
  justify-content: space-between;
  overflow-x: hidden;
  box-sizing: border-box;
  font-family: 'Inter', system-ui, -apple-system, sans-serif;
}

/* Ambient glow & cyber grid */
.ambient-glow {
  position: absolute;
  pointer-events: none;
  border-radius: 50%;
  filter: blur(120px);
  z-index: 0;
}

.glow-top {
  top: -100px;
  left: 50%;
  transform: translateX(-50%);
  width: 600px;
  height: 350px;
  background: radial-gradient(circle, rgba(37, 99, 235, 0.28) 0%, rgba(37, 99, 235, 0) 70%);
}

.glow-center {
  top: 35%;
  left: 50%;
  transform: translate(-50%, -50%);
  width: 750px;
  height: 450px;
  background: radial-gradient(circle, rgba(14, 165, 233, 0.15) 0%, rgba(99, 102, 241, 0.05) 60%, transparent 80%);
}

.ambient-grid {
  position: absolute;
  inset: 0;
  background-image: 
    linear-gradient(to right, rgba(255, 255, 255, 0.03) 1px, transparent 1px),
    linear-gradient(to bottom, rgba(255, 255, 255, 0.03) 1px, transparent 1px);
  background-size: 48px 48px;
  pointer-events: none;
  z-index: 0;
  mask-image: radial-gradient(circle at center, black 40%, transparent 95%);
  -webkit-mask-image: radial-gradient(circle at center, black 40%, transparent 95%);
}

/* ─── Top Bar ─── */
.clock-top-bar {
  position: relative;
  z-index: 10;
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: 20px 32px;
  backdrop-filter: blur(10px);
  border-bottom: 1px solid rgba(255, 255, 255, 0.07);
}

.clock-brand {
  display: flex;
  align-items: center;
  gap: 14px;
}

.brand-logo-img {
  width: 44px;
  height: 44px;
  object-fit: contain;
  filter: drop-shadow(0 4px 12px rgba(37, 99, 235, 0.4));
}

.brand-logo-fallback {
  width: 44px;
  height: 44px;
  border-radius: 12px;
  background: linear-gradient(135deg, #2563eb, #1d4ed8);
  display: none;
  align-items: center;
  justify-content: center;
  box-shadow: 0 4px 12px rgba(37, 99, 235, 0.4);
}

.brand-name {
  margin: 0;
  font-size: 1.25rem;
  font-weight: 800;
  letter-spacing: -0.02em;
  color: #ffffff;
}

.brand-badge {
  display: block;
  font-size: 0.75rem;
  color: #94a3b8;
  font-weight: 500;
  margin-top: 2px;
}

.clock-top-actions {
  display: flex;
  align-items: center;
  gap: 14px;
}

.btn-icon-top {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  background: rgba(255, 255, 255, 0.06);
  border: 1px solid rgba(255, 255, 255, 0.12);
  color: #cbd5e1;
  padding: 9px 16px;
  border-radius: 10px;
  font-size: 0.85rem;
  font-weight: 600;
  cursor: pointer;
  transition: all 0.2s ease;
}

.btn-icon-top:hover {
  background: rgba(255, 255, 255, 0.12);
  color: #ffffff;
  border-color: rgba(255, 255, 255, 0.2);
}

.btn-top-text {
  display: inline-block;
}

.btn-top-login {
  display: inline-flex;
  align-items: center;
  gap: 9px;
  background: linear-gradient(135deg, #2563eb 0%, #1d4ed8 100%);
  color: #ffffff;
  border: 1px solid rgba(255, 255, 255, 0.2);
  padding: 10px 22px;
  border-radius: 12px;
  font-size: 0.92rem;
  font-weight: 700;
  cursor: pointer;
  box-shadow: 0 4px 20px rgba(37, 99, 235, 0.4), inset 0 1px 0 rgba(255, 255, 255, 0.2);
  transition: all 0.2s ease;
  user-select: none;
}

.btn-top-login:hover {
  transform: translateY(-1.5px);
  box-shadow: 0 8px 25px rgba(37, 99, 235, 0.55), inset 0 1px 0 rgba(255, 255, 255, 0.3);
  filter: brightness(1.08);
}

.btn-top-login:active {
  transform: translateY(0);
}

/* ─── Hero Content ─── */
.clock-hero-content.is-clock-only-hero {
  justify-content: center;
  min-height: calc(100vh - 140px);
  padding: 30px 20px 40px;
}

.is-clock-only-hero .clock-digits-wrap {
  margin: 16px 0 28px;
}

.is-clock-only-hero .digit-num {
  font-size: clamp(5.6rem, 15vw, 12.5rem);
}

.is-clock-only-hero .time-separator {
  font-size: clamp(4.5rem, 12vw, 9.5rem);
}

.is-clock-only-hero .clock-date-banner {
  margin-bottom: 0;
}

.clock-hero-content {
  position: relative;
  z-index: 5;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  padding: 24px 20px;
  flex: 1;
  max-width: 1200px;
  margin: 0 auto;
  width: 100%;
  box-sizing: border-box;
}

.clock-badge-container {
  margin-bottom: 12px;
}

.clock-live-pill {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  background: rgba(16, 185, 129, 0.12);
  color: #34d399;
  border: 1px solid rgba(16, 185, 129, 0.28);
  padding: 5px 14px;
  border-radius: 999px;
  font-size: 0.78rem;
  font-weight: 800;
  letter-spacing: 0.06em;
  text-transform: uppercase;
  box-shadow: 0 0 15px rgba(16, 185, 129, 0.15);
}

.live-dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  background: #10b981;
  box-shadow: 0 0 8px #10b981;
  animation: pulse-live 1.8s infinite;
}

@keyframes pulse-live {
  0% { transform: scale(0.9); opacity: 0.8; }
  50% { transform: scale(1.3); opacity: 1; }
  100% { transform: scale(0.9); opacity: 0.8; }
}

/* Jam Digital Raksasa Full Layar */
.clock-digits-wrap {
  display: flex;
  align-items: baseline;
  justify-content: center;
  gap: 12px;
  margin: 8px 0 16px;
  user-select: none;
}

.time-digit-block {
  display: flex;
  flex-direction: column;
  align-items: center;
}

.digit-num {
  font-family: 'JetBrains Mono', 'Segoe UI Mono', monospace, sans-serif;
  font-size: clamp(4.5rem, 12vw, 9.8rem);
  font-weight: 800;
  line-height: 0.95;
  letter-spacing: -0.04em;
  color: #ffffff;
  text-shadow: 
    0 0 35px rgba(59, 130, 246, 0.4),
    0 4px 18px rgba(0, 0, 0, 0.5);
  font-variant-numeric: tabular-nums;
}

.digit-seconds {
  color: #60a5fa;
  text-shadow: 
    0 0 35px rgba(96, 165, 250, 0.5),
    0 4px 18px rgba(0, 0, 0, 0.5);
}

.time-separator {
  font-family: 'JetBrains Mono', monospace;
  font-size: clamp(3.5rem, 10vw, 7.5rem);
  font-weight: 700;
  color: #94a3b8;
  opacity: 0.7;
  line-height: 0.95;
  animation: blink-sep 1.5s ease-in-out infinite alternate;
}

@keyframes blink-sep {
  0% { opacity: 0.3; }
  100% { opacity: 0.95; }
}

.digit-label {
  font-size: 0.75rem;
  font-weight: 700;
  letter-spacing: 0.12em;
  color: #64748b;
  margin-top: 6px;
}

.timezone-vertical {
  margin-left: 6px;
  align-self: flex-start;
  padding-top: clamp(8px, 2vw, 24px);
}

.tz-badge {
  display: inline-block;
  padding: 4px 10px;
  border-radius: 8px;
  background: rgba(37, 99, 235, 0.2);
  color: #93c5fd;
  border: 1px solid rgba(59, 130, 246, 0.3);
  font-size: 0.82rem;
  font-weight: 800;
  letter-spacing: 0.05em;
}

/* Hari & Tanggal Lengkap */
.clock-date-banner {
  display: inline-flex;
  align-items: center;
  gap: 10px;
  background: rgba(255, 255, 255, 0.05);
  border: 1px solid rgba(255, 255, 255, 0.1);
  padding: 8px 20px;
  border-radius: 999px;
  color: #e2e8f0;
  font-size: 1.05rem;
  font-weight: 600;
  margin-bottom: 28px;
  backdrop-filter: blur(8px);
}

/* ─── Telemetry Section: Kesesuaian Jam PC ─── */
.telemetry-panel {
  width: 100%;
  background: rgba(15, 23, 42, 0.75);
  backdrop-filter: blur(16px);
  -webkit-backdrop-filter: blur(16px);
  border: 1px solid rgba(255, 255, 255, 0.1);
  border-radius: 20px;
  padding: 22px 24px;
  box-shadow: 0 16px 40px rgba(0, 0, 0, 0.4);
}

.telemetry-header {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 16px;
  margin-bottom: 18px;
  flex-wrap: wrap;
}

.telemetry-title-group {
  display: flex;
  align-items: center;
  gap: 14px;
}

.telemetry-icon-wrap {
  width: 40px;
  height: 40px;
  border-radius: 12px;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}

.telemetry-icon-wrap.ok {
  background: rgba(16, 185, 129, 0.15);
  color: #10b981;
  border: 1px solid rgba(16, 185, 129, 0.3);
}

.telemetry-icon-wrap.warn {
  background: rgba(245, 158, 11, 0.15);
  color: #f59e0b;
  border: 1px solid rgba(245, 158, 11, 0.3);
}

.telemetry-heading {
  margin: 0;
  font-size: 1.05rem;
  font-weight: 800;
  color: #ffffff;
}

.telemetry-subheading {
  margin: 2px 0 0;
  font-size: 0.8rem;
  color: #94a3b8;
}

.btn-resync {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  background: rgba(255, 255, 255, 0.08);
  border: 1px solid rgba(255, 255, 255, 0.15);
  color: #e2e8f0;
  padding: 8px 16px;
  border-radius: 10px;
  font-size: 0.82rem;
  font-weight: 600;
  cursor: pointer;
  transition: all 0.2s ease;
}

.btn-resync:hover:not(:disabled) {
  background: rgba(255, 255, 255, 0.15);
  color: #ffffff;
}

.btn-resync:disabled {
  opacity: 0.6;
  cursor: not-allowed;
}

.animate-spin {
  animation: spin 1s linear infinite;
}

@keyframes spin {
  from { transform: rotate(0deg); }
  to { transform: rotate(360deg); }
}

/* 3 Cards Telemetry */
.telemetry-grid {
  display: grid;
  grid-template-columns: repeat(3, 1fr);
  gap: 16px;
}

.telemetry-card {
  background: rgba(30, 41, 59, 0.6);
  border: 1px solid rgba(255, 255, 255, 0.08);
  border-radius: 16px;
  padding: 16px 18px;
  display: flex;
  flex-direction: column;
  gap: 6px;
  transition: transform 0.2s ease;
}

.telemetry-card:hover {
  transform: translateY(-2px);
  border-color: rgba(255, 255, 255, 0.15);
}

.t-card-header {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 0.72rem;
  font-weight: 700;
  letter-spacing: 0.06em;
  color: #94a3b8;
  text-transform: uppercase;
}

.t-card-value {
  font-family: 'JetBrains Mono', monospace;
  font-size: 1.65rem;
  font-weight: 800;
  color: #ffffff;
  line-height: 1.2;
}

.highlight-bmkg {
  color: #60a5fa;
}

.t-tz {
  font-size: 0.82rem;
  color: #93c5fd;
  font-weight: 700;
  font-family: 'Inter', sans-serif;
}

.t-card-sub {
  font-size: 0.78rem;
  color: #94a3b8;
  display: flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
}

.t-bullet {
  color: #475569;
}

/* Status card styles */
.status-indicator-dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  background: currentColor;
}

.status-badge-highlight {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.status-badge-text {
  font-size: 1.15rem;
  font-weight: 800;
  letter-spacing: 0.02em;
}

.status-diff-text {
  font-size: 0.82rem;
  font-weight: 700;
}

.badge-drift-ok {
  border-color: rgba(16, 185, 129, 0.3) !important;
  background: rgba(16, 185, 129, 0.08) !important;
}

.badge-drift-ok .status-indicator-dot {
  background: #10b981;
}

.badge-drift-ok .status-badge-text {
  color: #10b981;
}

.badge-drift-ok .status-diff-text {
  color: #34d399;
}

.badge-drift-warning {
  border-color: rgba(245, 158, 11, 0.3) !important;
  background: rgba(245, 158, 11, 0.08) !important;
}

.badge-drift-warning .status-indicator-dot {
  background: #f59e0b;
}

.badge-drift-warning .status-badge-text {
  color: #f59e0b;
}

.badge-drift-warning .status-diff-text {
  color: #fbbf24;
}

.status-explanation {
  font-size: 0.75rem;
  line-height: 1.35;
  color: #cbd5e1;
}

/* ─── Footer ─── */
.clock-footer {
  position: relative;
  z-index: 10;
  padding: 16px 24px;
  text-align: center;
  border-top: 1px solid rgba(255, 255, 255, 0.06);
  font-size: 0.78rem;
  color: #64748b;
}

.footer-links {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 10px;
  flex-wrap: wrap;
}

.footer-ref-link {
  color: #94a3b8;
  display: inline-flex;
  align-items: center;
  gap: 4px;
  transition: color 0.15s ease;
}

.footer-ref-link:hover {
  color: #60a5fa;
  text-decoration: underline;
}

.footer-bullet {
  color: #334155;
}

/* ==================== THEME LIGHT STYLES ==================== */
.clock-landing-wrapper.theme-light {
  background-color: #f4f7f8;
  color: #0f172a;
}

.theme-light .ambient-glow.glow-top {
  background: radial-gradient(circle, rgba(37, 99, 235, 0.12) 0%, rgba(37, 99, 235, 0) 70%);
}

.theme-light .ambient-glow.glow-center {
  background: radial-gradient(circle, rgba(14, 165, 233, 0.08) 0%, transparent 70%);
}

.theme-light .ambient-grid {
  background-image: 
    linear-gradient(to right, rgba(15, 23, 42, 0.04) 1px, transparent 1px),
    linear-gradient(to bottom, rgba(15, 23, 42, 0.04) 1px, transparent 1px);
}

.theme-light .clock-top-bar {
  background: #ffffff;
  border-bottom: 1px solid #e2e8f0;
  box-shadow: 0 1px 4px rgba(0, 0, 0, 0.03);
}

.theme-light .brand-name {
  color: #0f172a;
}

.theme-light .brand-badge {
  color: #64748b;
}

.theme-light .btn-icon-top {
  background: #f8fafc;
  border-color: #cbd5e1;
  color: #334155;
}

.theme-light .btn-icon-top:hover {
  background: #f1f5f9;
  color: #0f172a;
  border-color: #94a3b8;
}

.theme-light .clock-live-pill {
  background: #eff6ff;
  color: #1d4ed8;
  border-color: #bfdbfe;
  box-shadow: 0 1px 6px rgba(37, 99, 235, 0.1);
}

.theme-light .digit-num {
  color: #0f172a;
  text-shadow: none;
}

.theme-light .digit-seconds {
  color: #2563eb;
  text-shadow: 0 4px 14px rgba(37, 99, 235, 0.2);
}

.theme-light .time-separator {
  color: #94a3b8;
}

.theme-light .digit-label {
  color: #64748b;
}

.theme-light .tz-badge {
  background: #dbeafe;
  color: #1e40af;
  border-color: #bfdbfe;
}

.theme-light .clock-date-banner {
  background: #ffffff;
  border-color: #e2e8f0;
  color: #1e293b;
  box-shadow: 0 4px 12px rgba(15, 23, 42, 0.04);
}

.theme-light .telemetry-panel {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  box-shadow: 0 4px 20px -2px rgba(15, 23, 42, 0.05);
}

.theme-light .telemetry-heading {
  color: #0f172a;
}

.theme-light .telemetry-subheading {
  color: #64748b;
}

.theme-light .btn-resync {
  background: #f8fafc;
  border-color: #cbd5e1;
  color: #1e293b;
}

.theme-light .btn-resync:hover:not(:disabled) {
  background: #f1f5f9;
  border-color: #94a3b8;
}

.theme-light .telemetry-card {
  background: #f8fafc;
  border-color: #e2e8f0;
}

.theme-light .t-card-header {
  color: #64748b;
}

.theme-light .t-card-value {
  color: #0f172a;
}

.theme-light .highlight-bmkg {
  color: #1d4ed8;
}

.theme-light .t-tz {
  color: #2563eb;
}

.theme-light .t-card-sub {
  color: #64748b;
}

.theme-light .t-bullet {
  color: #cbd5e1;
}

.theme-light .badge-drift-ok {
  background: #ecfdf5 !important;
  border-color: #a7f3d0 !important;
}

.theme-light .badge-drift-ok .status-badge-text {
  color: #059669;
}

.theme-light .badge-drift-ok .status-diff-text {
  color: #047857;
}

.theme-light .badge-drift-warning {
  background: #fffbeb !important;
  border-color: #fde68a !important;
}

.theme-light .badge-drift-warning .status-badge-text {
  color: #d97706;
}

.theme-light .badge-drift-warning .status-diff-text {
  color: #b45309;
}

.theme-light .status-explanation {
  color: #475569;
}

.theme-light .clock-footer {
  border-top-color: #e2e8f0;
  color: #64748b;
}

.theme-light .footer-ref-link {
  color: #2563eb;
}

.theme-light .footer-ref-link:hover {
  color: #1d4ed8;
}

.theme-light .footer-bullet {
  color: #cbd5e1;
}

/* ─── Mobile Responsiveness (<= 768px) ─── */
@media (max-width: 768px) {
  .clock-top-bar {
    padding: 14px 16px;
  }

  .brand-logo-img, .brand-logo-fallback {
    width: 36px;
    height: 36px;
  }

  .brand-name {
    font-size: 1.05rem;
  }

  .brand-badge {
    font-size: 0.68rem;
  }

  .btn-top-text {
    display: none;
  }

  .btn-icon-top {
    padding: 8px 10px;
  }

  .btn-top-login {
    padding: 8px 16px;
    font-size: 0.85rem;
    border-radius: 10px;
  }

  .clock-hero-content {
    padding: 16px 14px 24px;
  }

  .clock-badge-container {
    margin-bottom: 8px;
  }

  .clock-live-pill {
    font-size: 0.7rem;
    padding: 4px 10px;
  }

  /* Digital clock digits on mobile */
  .clock-digits-wrap {
    gap: 6px;
    margin: 6px 0 12px;
  }

  .digit-num {
    font-size: clamp(2.4rem, 11vw, 3.8rem);
  }

  .time-separator {
    font-size: clamp(2rem, 9vw, 3.2rem);
  }

  .digit-label {
    font-size: 0.65rem;
    margin-top: 4px;
  }

  .tz-badge {
    font-size: 0.7rem;
    padding: 3px 6px;
  }

  .clock-date-banner {
    font-size: 0.84rem;
    padding: 6px 14px;
    margin-bottom: 20px;
  }

  /* Telemetry on mobile */
  .telemetry-panel {
    padding: 16px 14px;
    border-radius: 16px;
  }

  .telemetry-header {
    flex-direction: column;
    align-items: flex-start;
    gap: 12px;
  }

  .telemetry-heading {
    font-size: 0.95rem;
  }

  .telemetry-subheading {
    font-size: 0.74rem;
  }

  .btn-resync {
    width: 100%;
    justify-content: center;
    padding: 9px;
  }

  .telemetry-grid {
    grid-template-columns: 1fr;
    gap: 12px;
  }

  .telemetry-card {
    padding: 14px 14px;
  }

  .t-card-value {
    font-size: 1.4rem;
  }

  .status-badge-text {
    font-size: 1rem;
  }

  .clock-footer {
    padding: 12px 14px;
    font-size: 0.72rem;
  }
}
</style>

