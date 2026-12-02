import { onMounted, onBeforeUnmount, ref, computed } from 'vue';
import { router } from '@inertiajs/vue3';
import { confirmDialog } from '@/Utils/dialog';

/**
 * Warns before leaving a page with unsaved form changes: on browser close/reload
 * (the browser's own box; it cannot be replaced) and on in-app (Inertia)
 * navigation (the app dialog). Save requests (non-GET visits) are never
 * blocked.
 *
 * The baseline is taken after `settleMs`, because the email builder fills in
 * content and HTML just after mount. Call markSaved() after a successful save
 * that keeps the user on the page.
 */
export function useUnsavedChangesGuard(form, {
  settleMs = 1500,
  message = 'You have unsaved changes. Leave this page and lose them?',
} = {}) {
  // Reactive so the page can show "Unsaved changes" / "Saved"
  const baseline = ref(null);
  const savedAt = ref(null); // last successful save on this page
  let leaving = false; // set while repeating a visit the user agreed to
  let timer = null;

  const snapshot = () => JSON.stringify(form.data());
  const isDirty = () => baseline.value !== null && snapshot() !== baseline.value;
  const dirty = computed(() => baseline.value !== null && snapshot() !== baseline.value);
  const setBaseline = () => { baseline.value = snapshot(); };
  const markSaved = () => { setBaseline(); savedAt.value = new Date(); };

  // A save (any non-GET Inertia visit) is in flight. If the page fully reloads
  // during it, the save already reached the server: e.g. after a deploy the
  // redirect back gets a 409 "assets changed" and Inertia reloads the page.
  // Don't warn about losing changes in that case.
  let saving = false;
  const visitMethod = (event) => String(event.detail?.visit?.method || 'get').toLowerCase();

  const onBeforeUnload = (event) => {
    if (saving || !isDirty()) return;
    event.preventDefault();
    event.returnValue = '';
  };

  let removeRouterListener = () => {};
  let removeStartListener = () => {};
  let removeFinishListener = () => {};

  onMounted(() => {
    timer = setTimeout(setBaseline, settleMs);
    window.addEventListener('beforeunload', onBeforeUnload);
    removeStartListener = router.on('start', (event) => { if (visitMethod(event) !== 'get') saving = true; });
    removeFinishListener = router.on('finish', (event) => { if (visitMethod(event) !== 'get') saving = false; });
    removeRouterListener = router.on('before', (event) => {
      const visit = event.detail?.visit;
      const method = String(visit?.method || 'get').toLowerCase();
      if (method !== 'get') return; // saving or sending
      if (leaving || !isDirty()) return;
      // Inertia needs an answer now, so stop this visit, ask, and repeat it if confirmed
      event.preventDefault();
      confirmDialog(message, { title: 'Unsaved changes', confirmText: 'Leave page', cancelText: 'Stay', danger: true })
        .then((ok) => {
          if (!ok) return;
          leaving = true;
          router.visit(visit.url, {
            method: visit.method,
            data: visit.data,
            replace: visit.replace,
            preserveScroll: visit.preserveScroll,
            preserveState: visit.preserveState,
            only: visit.only,
            headers: visit.headers,
            onFinish: () => { leaving = false; },
          });
        });
    });
  });

  onBeforeUnmount(() => {
    clearTimeout(timer);
    window.removeEventListener('beforeunload', onBeforeUnload);
    removeRouterListener();
    removeStartListener();
    removeFinishListener();
  });

  return { isDirty, dirty, savedAt, markSaved };
}
