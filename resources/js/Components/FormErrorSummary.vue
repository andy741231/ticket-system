<script setup>
// Error summary for a failed submit: listed at the top of the form, focused
// after the failed submit, with each item linking to its field. Inline field
// errors stay as they are. Call focus() (via a template ref) after a failed submit.
import { computed, nextTick, ref } from 'vue';

const props = defineProps({
  // { field: message } — empty / null messages are ignored
  errors: { type: Object, default: () => ({}) },
  // { field: 'Human label' }
  labels: { type: Object, default: () => ({}) },
  // { field: 'CSS selector' } for errors whose field has no matching id/name
  targets: { type: Object, default: () => ({}) },
  // async (field) => {}: make the field visible first (e.g. open its tab)
  revealField: { type: Function, default: null },
});

const root = ref(null);
const items = computed(() => Object.entries(props.errors || {})
  .filter(([, msg]) => !!msg && String(msg).trim())
  .map(([field, msg]) => ({ field, label: props.labels[field] || field.replace(/_/g, ' '), message: Array.isArray(msg) ? msg[0] : String(msg) })));

function targetFor(field) {
  const sel = props.targets[field];
  return (sel && document.querySelector(sel))
    || document.getElementById(field)
    || document.querySelector(`[name="${field}"]`);
}

async function goTo(field) {
  if (props.revealField) await props.revealField(field);
  await nextTick();
  const el = targetFor(field);
  if (!el) return;
  el.scrollIntoView({ behavior: 'smooth', block: 'center' });
  const focusable = el.matches('input, select, textarea, button, [tabindex]') ? el : el.querySelector('input, select, textarea, button, [tabindex]');
  (focusable || el).focus?.({ preventScroll: true });
}

async function focus() {
  await nextTick();
  if (!root.value) return;
  root.value.scrollIntoView({ behavior: 'smooth', block: 'start' });
  root.value.focus({ preventScroll: true });
}

defineExpose({ focus, goTo, count: computed(() => items.value.length) });
</script>

<template>
  <div v-if="items.length" ref="root" tabindex="-1" role="alert" aria-labelledby="form-error-summary-title" data-error-summary
    class="mb-6 rounded-lg border border-red-300 dark:border-red-800 bg-red-50 dark:bg-red-950/40 p-4 focus:outline-none focus-visible:ring-2 focus-visible:ring-red-500">
    <h2 id="form-error-summary-title" class="text-sm font-semibold text-red-800 dark:text-red-200">
      {{ items.length === 1 ? 'There is 1 problem to fix' : `There are ${items.length} problems to fix` }}
    </h2>
    <ul class="mt-2 list-disc pl-5 space-y-1 text-sm text-red-800 dark:text-red-200">
      <li v-for="item in items" :key="item.field">
        <a :href="`#${item.field}`" class="underline underline-offset-2 hover:no-underline focus:outline-none focus-visible:ring-2 focus-visible:ring-red-500 rounded-sm"
          @click.prevent="goTo(item.field)">{{ item.message }}</a>
      </li>
    </ul>
  </div>
</template>
