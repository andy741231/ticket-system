<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { listFolders, onFoldersChanged, setLastFolderId } from '@/Utils/mediaLibrary';

const props = defineProps({
  modelValue: { type: Number, default: null },
  label: { type: String, default: 'Upload to' },
  id: { type: String, required: true },
  tone: {
    type: String,
    default: 'auto',
    validator: (v) => ['auto', 'light'].includes(v),
  },
});

const emit = defineEmits(['update:modelValue']);

const folders = ref([]);
const loaded = ref(false);
const loadFailed = ref(false);

const defaultFolder = computed(() => folders.value.find((f) => f.is_default) || null);

// null shows the default folder
const selectValue = computed(() => {
  if (props.modelValue !== null && props.modelValue !== undefined) return props.modelValue;
  return defaultFolder.value ? defaultFolder.value.id : '';
});

const selectClass = computed(() =>
  props.tone === 'light'
    ? 'border-gray-300 bg-white text-gray-900'
    : 'border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-700 text-gray-900 dark:text-gray-100'
);

const labelClass = computed(() =>
  props.tone === 'light' ? 'text-gray-700' : 'text-gray-700 dark:text-gray-200'
);

function clearStaleValue() {
  if (!loaded.value) return;
  const v = props.modelValue;
  if (v === null || v === undefined) return;
  if (!folders.value.some((f) => f.id === v)) {
    setLastFolderId(null);
    emit('update:modelValue', null);
  }
}

let loadSeq = 0;
async function load() {
  const seq = ++loadSeq;
  try {
    const res = await listFolders();
    if (seq !== loadSeq) return;
    folders.value = res.folders;
    loaded.value = true;
    loadFailed.value = false;
    clearStaleValue();
  } catch (e) {
    if (seq !== loadSeq) return;
    loadFailed.value = true;
  }
}

function onChange(e) {
  const raw = e.target.value;
  const id = raw === '' ? null : parseInt(raw, 10);
  const value = Number.isFinite(id) ? id : null;
  setLastFolderId(value);
  emit('update:modelValue', value);
}

let unsubscribe = null;
onMounted(() => {
  load();
  unsubscribe = onFoldersChanged(() => load());
});
onBeforeUnmount(() => {
  if (unsubscribe) unsubscribe();
});

watch(() => props.modelValue, clearStaleValue);
</script>

<template>
  <div class="flex flex-col gap-1">
    <label :for="id" class="text-xs font-medium" :class="labelClass">{{ label }}</label>
    <select
      :id="id"
      :value="selectValue"
      :disabled="!loaded && !loadFailed"
      class="block w-full rounded-md border px-2 py-1.5 text-sm shadow-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500 disabled:opacity-60"
      :class="selectClass"
      @change="onChange"
    >
      <option v-if="!loaded && !loadFailed" value="">Loading folders…</option>
      <option v-else-if="loadFailed && !folders.length" value="">Default folder</option>
      <option v-for="f in folders" :key="f.id" :value="f.id">{{ f.name }}</option>
    </select>
  </div>
</template>
