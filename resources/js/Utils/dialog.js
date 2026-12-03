import { reactive } from 'vue';

/**
 * App-wide replacements for window.alert / confirm / prompt, plus toasts.
 * Rendered by Components/AppDialogHost.vue, which app.js mounts next to every page.
 *
 *   import { confirmDialog, alertDialog, promptDialog, toast } from '@/Utils/dialog';
 *
 *   if (!(await confirmDialog('Delete this group?', { danger: true, confirmText: 'Delete' }))) return;
 *   await alertDialog('Upload failed: file too large.', { variant: 'error' });
 *   const url = await promptDialog('Link address', { defaultValue: 'https://', inputType: 'url' }); // null if cancelled
 *   toast('Saved');                       // success by default
 *   toast('Could not save', { variant: 'error' });
 *
 * Each dialog returns a Promise. Dialogs opened while one is showing wait their
 * turn. The browser's own "Leave site?" box on tab close (beforeunload) cannot
 * be replaced and stays native.
 */

export const dialogState = reactive({
  queue: [],   // pending dialogs; queue[0] is the one on screen
  toasts: [],
});

let nextId = 1;

function open(kind, message, options = {}) {
  return new Promise((resolve) => {
    dialogState.queue.push({ id: nextId++, kind, message: String(message ?? ''), options, resolve });
  });
}

// Called by the host when the user answers the dialog on screen
export function settleDialog(value) {
  const current = dialogState.queue.shift();
  current?.resolve(value);
}

/** Resolves true (confirmed) or false. Options: title, confirmText, cancelText, danger, details */
export function confirmDialog(message, options = {}) {
  return open('confirm', message, options);
}

/** Resolves when dismissed. Options: title, variant ('info' | 'success' | 'warning' | 'error'), confirmText, details */
export function alertDialog(message, options = {}) {
  return open('alert', message, options);
}

/** Resolves to the entered string, or null if cancelled. Options: title, defaultValue, placeholder, inputType, required, confirmText */
export function promptDialog(message, options = {}) {
  return open('prompt', message, options);
}

/**
 * Brief non-blocking notice. Options: variant ('success' | 'error' | 'info' | 'warning'),
 * timeout (ms; 0 keeps it until dismissed), action ({ label, href, newTab }: a link
 * after the message; following it dismisses the toast)
 */
export function toast(message, options = {}) {
  const id = nextId++;
  const variant = options.variant || 'success';
  const action = options.action?.href && options.action?.label
    ? { label: String(options.action.label), href: String(options.action.href), newTab: !!options.action.newTab }
    : null;
  dialogState.toasts.push({ id, message: String(message ?? ''), variant, action });
  const timeout = options.timeout ?? (variant === 'error' ? 8000 : 4000);
  if (timeout > 0) setTimeout(() => dismissToast(id), timeout);
  return id;
}

export function dismissToast(id) {
  const i = dialogState.toasts.findIndex((t) => t.id === id);
  if (i !== -1) dialogState.toasts.splice(i, 1);
}

/** Composable form of the same API */
export function useDialog() {
  return { confirm: confirmDialog, alert: alertDialog, prompt: promptDialog, toast };
}
