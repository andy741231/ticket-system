<script setup>
// Renders the dialogs and toasts requested through utils/dialog.js.
// A native <dialog> opened with showModal() sits in the browser's top layer,
// so it shows above every other modal (Modal.vue, the email builder's dialogs)
// and makes the rest of the page inert while it is open.
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { dialogState, settleDialog, dismissToast } from '@/Utils/dialog';

const dialogEl = ref(null);
const inputEl = ref(null);
const confirmBtn = ref(null);
const cancelBtn = ref(null);
const inputValue = ref('');
const inputError = ref('');
let returnFocusTo = null;

const current = computed(() => dialogState.queue[0] || null);
const opts = computed(() => current.value?.options || {});

const variant = computed(() => {
  if (!current.value) return 'info';
  if (current.value.kind === 'confirm') return opts.value.danger ? 'danger' : 'question';
  return opts.value.variant || 'info';
});

const title = computed(() => {
  if (opts.value.title) return opts.value.title;
  const k = current.value?.kind;
  if (k === 'confirm') return opts.value.danger ? 'Are you sure?' : 'Please confirm';
  if (k === 'prompt') return 'Enter a value';
  return { error: 'Something went wrong', success: 'Done', warning: 'Warning' }[variant.value] || 'Notice';
});

const confirmText = computed(() => opts.value.confirmText || (current.value?.kind === 'alert' ? 'OK' : current.value?.kind === 'prompt' ? 'OK' : 'Confirm'));
const cancelText = computed(() => opts.value.cancelText || 'Cancel');

const ICONS = {
  danger: { bg: 'bg-red-100 dark:bg-red-900/40', fg: 'text-red-600 dark:text-red-400', path: 'M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126ZM12 15.75h.007v.008H12v-.008Z' },
  error: { bg: 'bg-red-100 dark:bg-red-900/40', fg: 'text-red-600 dark:text-red-400', path: 'M12 9v3.75m9-.75a9 9 0 1 1-18 0 9 9 0 0 1 18 0Zm-9 3.75h.008v.008H12v-.008Z' },
  warning: { bg: 'bg-amber-100 dark:bg-amber-900/40', fg: 'text-amber-600 dark:text-amber-400', path: 'M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126ZM12 15.75h.007v.008H12v-.008Z' },
  success: { bg: 'bg-green-100 dark:bg-green-900/40', fg: 'text-green-600 dark:text-green-400', path: 'M9 12.75 11.25 15 15 9.75M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z' },
  question: { bg: 'bg-blue-100 dark:bg-blue-900/40', fg: 'text-blue-600 dark:text-blue-400', path: 'M9.879 7.519c1.171-1.025 3.071-1.025 4.242 0 1.172 1.025 1.172 2.687 0 3.712-.203.179-.43.326-.67.442-.745.361-1.45.999-1.45 1.827v.75M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Zm-9 5.25h.008v.008H12v-.008Z' },
  info: { bg: 'bg-blue-100 dark:bg-blue-900/40', fg: 'text-blue-600 dark:text-blue-400', path: 'm11.25 11.25.041-.02a.75.75 0 0 1 1.063.852l-.708 2.836a.75.75 0 0 0 1.063.853l.041-.021M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Zm-9-3.75h.008v.008H12V8.25Z' },
};
const icon = computed(() => ICONS[variant.value] || ICONS.info);

const confirmClass = computed(() => (variant.value === 'danger' || variant.value === 'error')
  ? 'bg-red-600 hover:bg-red-700 focus-visible:ring-red-500'
  : 'bg-uh-red hover:bg-uh-brick focus-visible:ring-uh-red');

function finish(ok) {
  const c = current.value;
  if (!c) return;
  if (c.kind === 'prompt' && ok) {
    const v = inputValue.value;
    if (opts.value.required && !String(v).trim()) {
      inputError.value = 'Please enter a value.';
      inputEl.value?.focus();
      return;
    }
    settleDialog(v);
  } else if (c.kind === 'prompt') {
    settleDialog(null);
  } else if (c.kind === 'confirm') {
    settleDialog(!!ok);
  } else {
    settleDialog(undefined);
  }
}

// Show / hide the native dialog as the queue changes
watch(current, async (c, prev) => {
  if (c && c !== prev) {
    inputValue.value = c.kind === 'prompt' ? String(c.options?.defaultValue ?? '') : '';
    inputError.value = '';
    if (!prev) returnFocusTo = document.activeElement;
    await nextTick();
    const el = dialogEl.value;
    if (el && !el.open) {
      try { el.showModal(); } catch { el.setAttribute('open', ''); }
    }
    if (c.kind === 'prompt') { inputEl.value?.focus(); inputEl.value?.select(); }
    // For destructive confirms start on Cancel, so Enter does not delete by accident
    else if (c.kind === 'confirm' && c.options?.danger) cancelBtn.value?.focus();
    else confirmBtn.value?.focus();
  } else if (!c) {
    dialogEl.value?.open && dialogEl.value.close();
    const back = returnFocusTo;
    returnFocusTo = null;
    if (back && typeof back.focus === 'function' && document.contains(back)) back.focus();
  }
});

// Capture phase on window: runs before any page or builder key handlers, so
// Escape / Enter / shortcuts reach only this dialog while it is open.
function onKeydown(e) {
  if (!current.value) return;
  if (e.key === 'Escape') {
    e.preventDefault();
    e.stopPropagation();
    finish(current.value.kind === 'alert');
    return;
  }
  if (e.key === 'Enter' && e.target === inputEl.value) {
    e.preventDefault();
    e.stopPropagation();
    finish(true);
    return;
  }
  // Keep other listeners (e.g. editor shortcuts, focus traps) out; typing and
  // Tab still work because their default actions are not prevented.
  e.stopPropagation();
}

function onBackdropClick(e) {
  // Clicks on the <dialog> element itself are on the backdrop area
  if (e.target === dialogEl.value && current.value?.kind !== 'prompt') finish(current.value?.kind === 'alert');
}

onMounted(() => window.addEventListener('keydown', onKeydown, true));

// Toasts live in the topmost open modal <dialog> when there is one. A modal dialog
// makes everything outside it inert and draws it above the page, so toasts
// teleported to <body> would be hidden behind it and impossible to click (e.g. the
// session-expired "Log in" link while an upload modal is open).
const toastTarget = ref('body');
function retargetToasts() {
  const modals = [...document.querySelectorAll('dialog[open]')].filter((d) => {
    try { return d.matches(':modal'); } catch { return false; }
  });
  toastTarget.value = modals[modals.length - 1] || 'body';
}
let toastObserver = null;
watch(() => dialogState.toasts.length, (n) => {
  if (n && !toastObserver && typeof MutationObserver !== 'undefined') {
    toastObserver = new MutationObserver(retargetToasts);
    toastObserver.observe(document.body, { subtree: true, childList: true, attributes: true, attributeFilter: ['open'] });
  } else if (!n && toastObserver) {
    toastObserver.disconnect();
    toastObserver = null;
  }
  if (n) retargetToasts();
  else toastTarget.value = 'body';
});
onBeforeUnmount(() => {
  window.removeEventListener('keydown', onKeydown, true);
  toastObserver?.disconnect();
});

const TOAST_STYLES = {
  success: 'border-green-200 dark:border-green-800 bg-green-50 dark:bg-gray-900 text-green-800 dark:text-green-200',
  error: 'border-red-200 dark:border-red-800 bg-red-50 dark:bg-gray-900 text-red-800 dark:text-red-200',
  warning: 'border-amber-200 dark:border-amber-800 bg-amber-50 dark:bg-gray-900 text-amber-800 dark:text-amber-200',
  info: 'border-blue-200 dark:border-blue-800 bg-blue-50 dark:bg-gray-900 text-blue-800 dark:text-blue-200',
};
</script>

<template>
  <dialog
    ref="dialogEl"
    class="app-dialog m-auto w-[calc(100%-2rem)] max-w-md rounded-lg p-0 bg-white dark:bg-gray-800 text-gray-700 dark:text-gray-200 shadow-xl border border-gray-200 dark:border-gray-700"
    :role="current?.kind === 'prompt' ? 'dialog' : 'alertdialog'"
    aria-labelledby="app-dialog-title"
    aria-describedby="app-dialog-message"
    data-app-dialog
    @click="onBackdropClick"
    @cancel.prevent
  >
    <div v-if="current" class="p-5 sm:p-6">
      <div class="flex items-start gap-4">
        <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full" :class="icon.bg" aria-hidden="true">
          <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="h-6 w-6" :class="icon.fg">
            <path stroke-linecap="round" stroke-linejoin="round" :d="icon.path" />
          </svg>
        </div>
        <div class="min-w-0 flex-1">
          <h2 id="app-dialog-title" class="text-base font-semibold text-gray-900 dark:text-gray-100">{{ title }}</h2>
          <p id="app-dialog-message" class="mt-1 whitespace-pre-line break-words text-sm text-gray-600 dark:text-gray-300">{{ current.message }}</p>
          <pre v-if="opts.details" class="mt-2 max-h-40 overflow-auto whitespace-pre-wrap rounded bg-gray-50 dark:bg-gray-900 p-2 text-xs text-gray-600 dark:text-gray-400">{{ opts.details }}</pre>
          <div v-if="current.kind === 'prompt'" class="mt-3">
            <input
              ref="inputEl"
              v-model="inputValue"
              :type="opts.inputType || 'text'"
              :placeholder="opts.placeholder || ''"
              :aria-label="title"
              :aria-invalid="!!inputError"
              class="w-full rounded-md border-gray-300 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100 text-sm focus:border-uh-red focus:ring-uh-red"
              @input="inputError = ''"
            />
            <p v-if="inputError" class="mt-1 text-xs text-red-600 dark:text-red-400">{{ inputError }}</p>
          </div>
        </div>
      </div>
      <div class="mt-5 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
        <button
          v-if="current.kind !== 'alert'"
          ref="cancelBtn"
          type="button"
          class="inline-flex justify-center rounded-md border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-700 px-4 py-2 text-sm font-medium text-gray-700 dark:text-gray-100 hover:bg-gray-50 dark:hover:bg-gray-600 focus:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:ring-gray-400 dark:focus-visible:ring-offset-gray-800"
          @click="finish(false)"
        >{{ cancelText }}</button>
        <button
          ref="confirmBtn"
          type="button"
          class="inline-flex justify-center rounded-md px-4 py-2 text-sm font-medium text-white focus:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 dark:focus-visible:ring-offset-gray-800"
          :class="confirmClass"
          @click="finish(true)"
        >{{ confirmText }}</button>
      </div>
    </div>
  </dialog>

  <Teleport :to="toastTarget">
    <div class="pointer-events-none fixed top-4 right-4 z-[110] flex w-[calc(100%-2rem)] max-w-sm flex-col gap-2" aria-live="polite" role="status">
      <TransitionGroup
        enter-active-class="transition duration-200 ease-out" enter-from-class="opacity-0 translate-y-1"
        leave-active-class="transition duration-150 ease-in" leave-to-class="opacity-0">
        <div v-for="t in dialogState.toasts" :key="t.id" data-app-toast
          class="pointer-events-auto flex items-start gap-3 rounded-lg border px-4 py-3 text-sm shadow-lg" :class="TOAST_STYLES[t.variant] || TOAST_STYLES.info">
          <span class="flex-1 break-words">
            {{ t.message }}
            <a v-if="t.action" :href="t.action.href" :target="t.action.newTab ? '_blank' : undefined" :rel="t.action.newTab ? 'noopener' : undefined"
              data-app-toast-action
              class="ml-1 font-semibold underline underline-offset-2 hover:no-underline focus:outline-none focus-visible:ring-2 focus-visible:ring-current rounded-sm"
              @click="dismissToast(t.id)">{{ t.action.label }}<span v-if="t.action.newTab" class="sr-only"> (opens in a new tab)</span></a>
          </span>
          <button type="button" class="shrink-0 opacity-60 hover:opacity-100" aria-label="Dismiss" @click="dismissToast(t.id)">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="h-4 w-4" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12"/></svg>
          </button>
        </div>
      </TransitionGroup>
    </div>
  </Teleport>
</template>

<style>
.app-dialog::backdrop { background: rgba(17, 24, 39, 0.55); }
</style>
