<script setup>
// Campaign settings for the Create / Edit pages: tabs (Details | Audience |
// Schedule) inside one card that collapses to a one-line summary.
// - WAI-ARIA tabs: arrow keys / Home / End move between tabs; panels stay in the
//   DOM (v-show) so validation and field ids keep working.
// - Each tab shows a short status and its error count.
// - Collapsed by default on every load; a ?tab= link opens it on that tab.
// - The open tab is kept in the URL (?tab=).
import { computed, nextTick, ref, watch } from 'vue';

const props = defineProps({
  summary: { type: Array, default: () => [] },          // ['Warning check', 'From UHPH News', '3 recipients', 'Sends now']
  status: { type: Object, default: () => ({}) },         // { details: '', audience: '3', schedule: 'Now' }
  errorCounts: { type: Object, default: () => ({}) },    // { details: 2, audience: 0, schedule: 0 }
});

const TABS = [
  { id: 'details', label: 'Details' },
  { id: 'audience', label: 'Audience' },
  { id: 'schedule', label: 'Schedule' },
];

const readTabFromUrl = () => {
  try {
    const t = new URLSearchParams(window.location.search).get('tab');
    return TABS.some((x) => x.id === t) ? t : null;
  } catch { return null; }
};
const active = ref(readTabFromUrl() || 'details');
const collapsed = ref(!readTabFromUrl());
const tabEls = ref({});

watch(active, (tab) => {
  try {
    const url = new URL(window.location.href);
    url.searchParams.set('tab', tab);
    // Keep Inertia's history state; only the address changes
    window.history.replaceState(window.history.state, '', url);
  } catch { /* ignore */ }
});

function select(tab, focus = false) {
  active.value = tab;
  if (focus) nextTick(() => tabEls.value[tab]?.focus());
}

function onTabKeydown(event, index) {
  const last = TABS.length - 1;
  let next = null;
  if (event.key === 'ArrowRight') next = index === last ? 0 : index + 1;
  else if (event.key === 'ArrowLeft') next = index === 0 ? last : index - 1;
  else if (event.key === 'Home') next = 0;
  else if (event.key === 'End') next = last;
  if (next === null) return;
  event.preventDefault();
  select(TABS[next].id, true);
}

// Used by the page: open the tab holding a field with an error
async function reveal(tab) {
  collapsed.value = false;
  if (tab) active.value = tab;
  await nextTick();
}

const summaryText = computed(() => props.summary.filter(Boolean).join(' · '));
const totalErrors = computed(() => Object.values(props.errorCounts || {}).reduce((a, b) => a + (Number(b) || 0), 0));

defineExpose({ reveal, select });
</script>

<template>
  <section class="mb-6 bg-white dark:bg-gray-800 shadow-sm sm:rounded-lg" aria-labelledby="campaign-settings-title" data-campaign-settings>
    <div class="flex items-center gap-3 px-4 sm:px-6 py-3 border-b border-gray-200 dark:border-gray-700">
      <h2 id="campaign-settings-title" class="text-base font-semibold text-gray-900 dark:text-gray-100 whitespace-nowrap">Campaign settings</h2>
      <!-- Collapsed: one-line summary of everything in the tabs -->
      <p v-if="collapsed" class="min-w-0 flex-1 truncate text-sm text-gray-600 dark:text-gray-300" :title="summaryText">
        {{ summaryText }}
        <span v-if="totalErrors" class="ml-2 inline-flex items-center rounded-full bg-red-100 dark:bg-red-900/50 px-2 text-xs font-semibold text-red-700 dark:text-red-200">{{ totalErrors }} to fix</span>
      </p>
      <span v-else class="flex-1"></span>
      <button type="button" @click="collapsed = !collapsed" :aria-expanded="!collapsed" aria-controls="campaign-settings-body"
        class="inline-flex items-center gap-1.5 whitespace-nowrap rounded-md px-2.5 py-1.5 text-sm font-medium text-gray-700 dark:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-uh-red"
        data-action="toggle-settings">
        {{ collapsed ? 'Edit settings' : 'Collapse' }}
        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4 transition-transform" :class="{ 'rotate-180': !collapsed }" aria-hidden="true"><path fill-rule="evenodd" d="M5.22 8.22a.75.75 0 0 1 1.06 0L10 11.94l3.72-3.72a.75.75 0 1 1 1.06 1.06l-4.25 4.25a.75.75 0 0 1-1.06 0L5.22 9.28a.75.75 0 0 1 0-1.06Z" clip-rule="evenodd"/></svg>
      </button>
    </div>

    <div v-show="!collapsed" id="campaign-settings-body">
      <div role="tablist" aria-label="Campaign settings" class="flex gap-1 overflow-x-auto px-4 sm:px-6 border-b border-gray-200 dark:border-gray-700">
        <button v-for="(tab, i) in TABS" :key="tab.id" type="button" role="tab"
          :id="`settings-tab-${tab.id}`" :ref="(el) => { if (el) tabEls[tab.id] = el; }"
          :aria-selected="active === tab.id" :aria-controls="`settings-panel-${tab.id}`" :tabindex="active === tab.id ? 0 : -1"
          @click="select(tab.id)" @keydown="onTabKeydown($event, i)" :data-settings-tab="tab.id"
          class="-mb-px inline-flex items-center gap-2 whitespace-nowrap border-b-2 px-3 py-2.5 text-sm font-medium focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-uh-red"
          :class="active === tab.id
            ? 'border-uh-red text-gray-900 dark:text-white'
            : 'border-transparent text-gray-600 dark:text-gray-300 hover:text-gray-900 dark:hover:text-white hover:border-gray-300 dark:hover:border-gray-500'">
          {{ tab.label }}
          <span v-if="errorCounts[tab.id]" class="inline-flex min-w-[1.25rem] justify-center rounded-full bg-red-600 px-1.5 text-xs font-semibold text-white"
            :aria-label="`${errorCounts[tab.id]} ${errorCounts[tab.id] === 1 ? 'problem' : 'problems'}`">{{ errorCounts[tab.id] }}</span>
          <span v-else-if="status[tab.id]" class="text-xs font-normal text-gray-500 dark:text-gray-400">{{ status[tab.id] }}</span>
        </button>
      </div>

      <div v-for="tab in TABS" :key="tab.id" v-show="active === tab.id" role="tabpanel" :id="`settings-panel-${tab.id}`"
        :aria-labelledby="`settings-tab-${tab.id}`" tabindex="0" class="p-4 sm:p-6 focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-uh-red">
        <slot :name="tab.id" />
      </div>
    </div>
  </section>
</template>
