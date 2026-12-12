<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';

const props = defineProps({
  modelValue: {
    type: String,
    default: '',
  },
  options: {
    type: Array,
    default: () => [],
  },
  placeholder: {
    type: String,
    default: 'Pilih atau ketik...',
  },
  disabled: {
    type: Boolean,
    default: false,
  },
});

const emit = defineEmits(['update:modelValue']);

const wrapRef = ref(null);
const menuRef = ref(null);
const isOpen = ref(false);
const filterByTyping = ref(false);

const menuStyle = ref({
  top: '0px',
  left: '0px',
  width: '280px',
  maxHeight: '220px',
});

const normalizedOptions = computed(() => {
  const seen = new Set();
  const out = [];
  for (const item of props.options || []) {
    const val = String(item || '').trim();
    if (!val) continue;
    const key = val.toLowerCase();
    if (!seen.has(key)) {
      seen.add(key);
      out.push(val);
    }
  }
  return out;
});

const displayedOptions = computed(() => {
  if (!filterByTyping.value) {
    return normalizedOptions.value;
  }
  const q = String(props.modelValue || '').trim().toLowerCase();
  if (!q) return normalizedOptions.value;
  return normalizedOptions.value.filter(opt => opt.toLowerCase().includes(q));
});

function updatePosition() {
  if (!wrapRef.value || !isOpen.value) return;
  const rect = wrapRef.value.getBoundingClientRect();
  const vw = window.innerWidth;
  const vh = window.innerHeight;

  const width = Math.min(rect.width, vw - 24);
  const left = Math.max(12, Math.min(rect.left, vw - width - 12));

  const spaceBelow = vh - rect.bottom - 12;
  const spaceAbove = rect.top - 12;

  let top = rect.bottom + 4;
  let maxHeight = Math.min(220, Math.max(120, spaceBelow));

  if (spaceBelow < 150 && spaceAbove > spaceBelow) {
    maxHeight = Math.min(220, Math.max(120, spaceAbove));
    top = Math.max(12, rect.top - Math.min(maxHeight, 220) - 4);
  }

  menuStyle.value = {
    position: 'fixed',
    top: `${Math.round(top)}px`,
    left: `${Math.round(left)}px`,
    width: `${Math.round(width)}px`,
    maxHeight: `${Math.round(maxHeight)}px`,
  };
}

function openDropdown(fromToggleBtn = false) {
  if (props.disabled) return;
  filterByTyping.value = !fromToggleBtn;
  isOpen.value = true;
  nextTick(() => updatePosition());
}

function toggleDropdown() {
  if (isOpen.value) {
    isOpen.value = false;
  } else {
    openDropdown(true);
  }
}

function onInput(e) {
  emit('update:modelValue', e.target.value);
  filterByTyping.value = true;
  if (!isOpen.value) {
    isOpen.value = true;
  }
  nextTick(() => updatePosition());
}

function selectOption(opt) {
  emit('update:modelValue', opt);
  isOpen.value = false;
  filterByTyping.value = false;
}

function clearValue() {
  emit('update:modelValue', '');
  filterByTyping.value = false;
  if (!isOpen.value) {
    openDropdown(true);
  } else {
    nextTick(() => updatePosition());
  }
}

function handleDocumentMouseDown(e) {
  if (!isOpen.value) return;
  const inWrap = wrapRef.value && wrapRef.value.contains(e.target);
  const inMenu = menuRef.value && menuRef.value.contains(e.target);
  if (!inWrap && !inMenu) {
    isOpen.value = false;
  }
}

function handleKeyDown(e) {
  if (e.key === 'Escape' && isOpen.value) {
    e.stopPropagation();
    isOpen.value = false;
  }
}

watch(isOpen, (open) => {
  if (open) {
    window.addEventListener('resize', updatePosition);
    window.addEventListener('scroll', updatePosition, true);
  } else {
    window.removeEventListener('resize', updatePosition);
    window.removeEventListener('scroll', updatePosition, true);
  }
});

onMounted(() => {
  document.addEventListener('mousedown', handleDocumentMouseDown);
  document.addEventListener('keydown', handleKeyDown, true);
});

onBeforeUnmount(() => {
  document.removeEventListener('mousedown', handleDocumentMouseDown);
  document.removeEventListener('keydown', handleKeyDown, true);
  window.removeEventListener('resize', updatePosition);
  window.removeEventListener('scroll', updatePosition, true);
});
</script>

<template>
  <div ref="wrapRef" class="scb-wrap" :class="{ 'is-open': isOpen, 'is-disabled': disabled }">
    <input
      :value="modelValue"
      type="text"
      class="scb-input"
      :placeholder="placeholder"
      :disabled="disabled"
      autocomplete="off"
      @focus="openDropdown(false)"
      @input="onInput"
    />

    <div class="scb-controls">
      <button
        v-if="modelValue && !disabled"
        type="button"
        class="scb-clear-btn"
        title="Kosongkan"
        @mousedown.prevent="clearValue"
      >
        &times;
      </button>
      <button
        type="button"
        class="scb-arrow-btn"
        :disabled="disabled"
        title="Tampilkan daftar pilihan"
        @mousedown.prevent="toggleDropdown"
      >
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round">
          <polyline points="6 9 12 15 18 9"></polyline>
        </svg>
      </button>
    </div>

    <Teleport to="body">
      <div
        v-if="isOpen"
        ref="menuRef"
        class="scb-menu"
        :style="menuStyle"
      >
        <div v-if="displayedOptions.length === 0" class="scb-empty">
          Tidak ada pilihan cocok (bisa tetap ketik nama baru).
        </div>
        <button
          v-for="opt in displayedOptions"
          :key="'scb-' + opt"
          type="button"
          class="scb-option"
          :class="{ 'is-selected': String(modelValue || '').trim().toLowerCase() === opt.toLowerCase() }"
          @mousedown.prevent="selectOption(opt)"
        >
          <span class="scb-opt-text">{{ opt }}</span>
          <span v-if="String(modelValue || '').trim().toLowerCase() === opt.toLowerCase()" class="scb-check">✓</span>
        </button>
      </div>
    </Teleport>
  </div>
</template>

<style scoped>
.scb-wrap {
  position: relative;
  display: flex;
  align-items: center;
  width: 100%;
  min-height: 40px;
  background: #ffffff;
  border: 1px solid #cbd5e1;
  border-radius: 10px;
  transition: border-color 0.15s ease, box-shadow 0.15s ease;
}
.scb-wrap.is-open,
.scb-wrap:focus-within {
  border-color: #2563eb;
  box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.12);
}
.scb-input {
  width: 100%;
  flex: 1;
  min-width: 0;
  border: none !important;
  outline: none !important;
  background: transparent !important;
  box-shadow: none !important;
  padding: 9px 10px 9px 12px;
  margin: 0;
  font-size: 0.88rem;
  font-weight: 500;
  color: #0f172a;
}
.scb-input::placeholder {
  color: #94a3b8;
}
.scb-controls {
  display: inline-flex;
  align-items: center;
  gap: 2px;
  padding-right: 6px;
  flex-shrink: 0;
}
.scb-clear-btn,
.scb-arrow-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 26px;
  height: 26px;
  border: none;
  background: transparent;
  color: #64748b;
  border-radius: 6px;
  cursor: pointer;
  padding: 0;
}
.scb-clear-btn {
  font-size: 1rem;
  font-weight: 700;
}
.scb-clear-btn:hover,
.scb-arrow-btn:hover {
  background: #f1f5f9;
  color: #0f172a;
}
.scb-wrap.is-open .scb-arrow-btn svg {
  transform: rotate(180deg);
}
.scb-arrow-btn svg {
  transition: transform 0.15s ease;
}
</style>

<style>
.scb-menu {
  z-index: 3000;
  background: #ffffff;
  border: 1px solid #cbd5e1;
  border-radius: 10px;
  box-shadow: 0 12px 28px rgba(15, 23, 42, 0.16);
  overflow-y: auto;
  padding: 4px;
  display: flex;
  flex-direction: column;
  gap: 2px;
}
.scb-option {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  width: 100%;
  padding: 8px 10px;
  border: none;
  border-radius: 7px;
  background: transparent;
  color: #1e293b;
  font-size: 0.84rem;
  font-weight: 600;
  text-align: left;
  cursor: pointer;
}
.scb-option:hover {
  background: #eff6ff;
  color: #1d4ed8;
}
.scb-option.is-selected {
  background: #dbeafe;
  color: #1e40af;
  font-weight: 800;
}
.scb-opt-text {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.scb-check {
  font-weight: 900;
  color: #2563eb;
  flex-shrink: 0;
}
.scb-empty {
  padding: 10px 12px;
  font-size: 0.78rem;
  color: #64748b;
  text-align: center;
}
</style>
