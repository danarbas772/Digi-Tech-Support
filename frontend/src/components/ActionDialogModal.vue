<script setup>
import { onMounted, onUnmounted, ref, watch } from 'vue';

const props = defineProps({
  open: { type: Boolean, default: false },
  mode: { type: String, default: 'confirm' }, // 'confirm' | 'prompt' | 'alert'
  variant: { type: String, default: 'primary' }, // 'primary' | 'danger' | 'success' | 'warning'
  title: { type: String, default: 'Konfirmasi' },
  message: { type: String, default: '' },
  details: { type: Array, default: () => [] }, // [{ label, value, highlight? }]
  inputLabel: { type: String, default: '' },
  inputPlaceholder: { type: String, default: '' },
  inputRequired: { type: Boolean, default: false },
  initialInput: { type: String, default: '' },
  confirmText: { type: String, default: 'Konfirmasi' },
  cancelText: { type: String, default: 'Batal' },
  loading: { type: Boolean, default: false },
});

const emit = defineEmits(['confirm', 'cancel', 'update:open']);

const localInput = ref(props.initialInput);
const inputError = ref('');

watch(
  () => [props.open, props.initialInput],
  ([isOpen, initVal]) => {
    if (isOpen) {
      localInput.value = initVal || '';
      inputError.value = '';
    }
  }
);

function handleCancel() {
  if (props.loading) return;
  emit('update:open', false);
  emit('cancel');
}

function handleConfirm() {
  if (props.loading) return;
  if (props.mode === 'prompt' && props.inputRequired && !localInput.value.trim()) {
    inputError.value = 'Harap isi keterangan terlebih dahulu.';
    return;
  }
  emit('confirm', localInput.value.trim());
}

function onKeyDown(e) {
  if (!props.open) return;
  if (e.key === 'Escape') {
    e.preventDefault();
    handleCancel();
  }
}

onMounted(() => {
  window.addEventListener('keydown', onKeyDown);
});

onUnmounted(() => {
  window.removeEventListener('keydown', onKeyDown);
});
</script>

<template>
  <Teleport to="body">
    <div v-if="open" class="adm-backdrop" @click.self="handleCancel">
      <div class="adm-card" role="dialog" aria-modal="true">
        <div class="adm-head" :class="{ 'is-compact-head': !message }">
          <div class="adm-icon-wrap" :class="'is-' + variant">
            <!-- Danger / Cancel -->
            <svg v-if="variant === 'danger'" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
              <circle cx="12" cy="12" r="10"></circle>
              <line x1="15" y1="9" x2="9" y2="15"></line>
              <line x1="9" y1="9" x2="15" y2="15"></line>
            </svg>
            <!-- Warning -->
            <svg v-else-if="variant === 'warning'" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"></path>
              <line x1="12" y1="9" x2="12" y2="13"></line>
              <line x1="12" y1="17" x2="12.01" y2="17"></line>
            </svg>
            <!-- Success -->
            <svg v-else-if="variant === 'success'" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path>
              <polyline points="22 4 12 14.01 9 11.01"></polyline>
            </svg>
            <!-- Primary -->
            <svg v-else width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
              <circle cx="12" cy="12" r="10"></circle>
              <line x1="12" y1="16" x2="12" y2="12"></line>
              <line x1="12" y1="8" x2="12.01" y2="8"></line>
            </svg>
          </div>

          <div class="adm-title-wrap">
            <h3 class="adm-title">{{ title }}</h3>
            <p v-if="message" class="adm-message">{{ message }}</p>
          </div>

          <button
            type="button"
            class="adm-close-x"
            :disabled="loading"
            @click="handleCancel"
            aria-label="Tutup popup"
          >
            &times;
          </button>
        </div>

        <div class="adm-body">
          <div v-if="details && details.length > 0" class="adm-details-box">
            <div v-for="(d, idx) in details" :key="'adm-d-' + idx" class="adm-detail-row">
              <span class="adm-detail-lbl">{{ d.label }}</span>
              <strong class="adm-detail-val" :class="d.highlight ? 'is-' + d.highlight : ''">{{ d.value }}</strong>
            </div>
          </div>

          <div v-if="mode === 'prompt'" class="adm-input-group">
            <label v-if="inputLabel" class="adm-input-lbl">
              {{ inputLabel }} <span v-if="inputRequired" class="adm-req">*</span>
            </label>
            <textarea
              v-model="localInput"
              rows="2"
              class="adm-textarea"
              :placeholder="inputPlaceholder || 'Tulis keterangan singkat...'"
            ></textarea>
            <div v-if="inputError" class="adm-input-err">{{ inputError }}</div>
          </div>
        </div>

        <div class="adm-footer">
          <button
            v-if="mode !== 'alert'"
            type="button"
            class="adm-btn adm-btn-cancel"
            :disabled="loading"
            @click="handleCancel"
          >
            {{ cancelText || 'Batal' }}
          </button>
          <button
            type="button"
            class="adm-btn adm-btn-confirm"
            :class="'btn-' + variant"
            :disabled="loading"
            @click="handleConfirm"
          >
            {{ loading ? 'Memproses...' : (confirmText || 'OK') }}
          </button>
        </div>
      </div>
    </div>
  </Teleport>
</template>

<style scoped>
.adm-backdrop {
  position: fixed;
  inset: 0;
  z-index: 9999;
  background: rgba(15, 23, 42, 0.5);
  backdrop-filter: blur(2px);
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 16px;
}

.adm-card {
  width: 100%;
  max-width: 520px;
  max-height: 90vh;
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 16px;
  box-shadow: 0 20px 45px rgba(15, 23, 42, 0.22);
  overflow: hidden;
  display: flex;
  flex-direction: column;
  animation: admPopIn 0.16s ease-out;
}

@keyframes admPopIn {
  from {
    opacity: 0;
    transform: translateY(6px) scale(0.98);
  }
  to {
    opacity: 1;
    transform: translateY(0) scale(1);
  }
}

.adm-head {
  display: flex;
  align-items: flex-start;
  gap: 12px;
  padding: 18px 18px 10px;
  flex-shrink: 0;
}
.adm-head.is-compact-head {
  align-items: center;
  padding-bottom: 12px;
}

.adm-icon-wrap {
  width: 38px;
  height: 38px;
  border-radius: 10px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}
.adm-icon-wrap.is-danger { background: #fef2f2; color: #dc2626; }
.adm-icon-wrap.is-warning { background: #fffbeb; color: #d97706; }
.adm-icon-wrap.is-success { background: #ecfdf5; color: #059669; }
.adm-icon-wrap.is-primary { background: #eff6ff; color: #2563eb; }

.adm-title-wrap {
  flex: 1;
  min-width: 0;
}

.adm-title {
  margin: 0;
  font-size: 1rem;
  font-weight: 800;
  color: #0f172a;
  line-height: 1.35;
  word-break: break-word;
  overflow-wrap: anywhere;
}

.adm-message {
  margin: 4px 0 0;
  font-size: 0.83rem;
  color: #475569;
  line-height: 1.5;
  white-space: pre-wrap;
  word-break: break-word;
  overflow-wrap: anywhere;
}

.adm-close-x {
  width: 28px;
  height: 28px;
  padding: 0;
  margin: 0;
  border: none;
  border-radius: 8px;
  background: transparent;
  color: #64748b;
  font-size: 1.3rem;
  line-height: 1;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  cursor: pointer;
}
.adm-close-x:hover:not(:disabled) {
  background: #f1f5f9;
  color: #0f172a;
}

.adm-body {
  padding: 4px 18px 12px;
  display: flex;
  flex-direction: column;
  gap: 12px;
  overflow-y: auto;
  flex: 1;
}

.adm-details-box {
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 11px;
  padding: 10px 12px;
  display: flex;
  flex-direction: column;
  gap: 7px;
}

.adm-detail-row {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  gap: 12px;
  font-size: 0.8rem;
}

.adm-detail-lbl {
  color: #64748b;
  font-weight: 600;
  flex-shrink: 0;
}

.adm-detail-val {
  color: #0f172a;
  font-weight: 700;
  text-align: right;
  white-space: pre-wrap;
  word-break: break-word;
  overflow-wrap: anywhere;
  max-width: 65%;
}
.adm-detail-val.is-green { color: #059669; }
.adm-detail-val.is-red { color: #dc2626; }
.adm-detail-val.is-blue { color: #1d4ed8; }

.adm-input-group {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.adm-input-lbl {
  font-size: 0.78rem;
  font-weight: 700;
  color: #334155;
  text-transform: none;
  letter-spacing: normal;
  margin: 0;
}

.adm-req {
  color: #dc2626;
}

.adm-textarea {
  width: 100%;
  box-sizing: border-box;
  margin: 0;
  padding: 9px 11px;
  border: 1.5px solid #cbd5e1;
  border-radius: 10px;
  font-size: 0.84rem;
  font-family: inherit;
  color: #0f172a;
  background: #ffffff;
  resize: vertical;
}
.adm-textarea:focus {
  outline: none;
  border-color: #2563eb;
  box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.14);
}

.adm-input-err {
  font-size: 0.76rem;
  font-weight: 600;
  color: #dc2626;
}

.adm-footer {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
  padding: 12px 18px 16px;
  background: #f8fafc;
  border-top: 1px solid #f1f5f9;
  flex-shrink: 0;
}

.adm-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  height: 36px;
  padding: 0 15px;
  border-radius: 9px;
  font-size: 0.82rem;
  font-weight: 700;
  cursor: pointer;
  white-space: nowrap;
}
.adm-btn:disabled {
  opacity: 0.6;
  cursor: not-allowed;
}

.adm-btn-cancel {
  border: 1px solid #cbd5e1;
  background: #ffffff;
  color: #334155;
}
.adm-btn-cancel:hover:not(:disabled) {
  background: #f1f5f9;
}

.adm-btn-confirm {
  border: none;
  color: #ffffff;
}
.adm-btn-confirm.btn-primary { background: #2563eb; }
.adm-btn-confirm.btn-primary:hover:not(:disabled) { background: #1d4ed8; }
.adm-btn-confirm.btn-danger { background: #dc2626; }
.adm-btn-confirm.btn-danger:hover:not(:disabled) { background: #b91c1c; }
.adm-btn-confirm.btn-success { background: #059669; }
.adm-btn-confirm.btn-success:hover:not(:disabled) { background: #047857; }
.adm-btn-confirm.btn-warning { background: #d97706; }
.adm-btn-confirm.btn-warning:hover:not(:disabled) { background: #b45309; }
</style>
