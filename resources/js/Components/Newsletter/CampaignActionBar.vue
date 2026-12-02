<script setup>
// Action bar at the end of the campaign Create / Edit pages: a one-line summary
// (who, when, saved state) and the actions. The main button submits the
// surrounding <form>.
import { computed } from 'vue';
import { PaperAirplaneIcon, DocumentTextIcon, BeakerIcon } from '@heroicons/vue/24/outline';
import { recipientsLabel } from '@/Utils/newsletterContentWarnings';
import { scheduleSummary, primaryActionLabel } from '@/Utils/campaignSchedule';

const props = defineProps({
  recipientCount: { type: Number, default: null },
  loadingRecipients: { type: Boolean, default: false },
  sendType: { type: String, default: 'immediate' },
  scheduledDate: { type: String, default: '' },
  scheduledTime: { type: String, default: '' },
  recurringConfig: { type: Object, default: null },
  dirty: { type: Boolean, default: false },
  savedAt: { type: Date, default: null },
  saving: { type: Boolean, default: false },
  submitting: { type: Boolean, default: false },
  validating: { type: Boolean, default: false },
  showSendTest: { type: Boolean, default: false },
  sendingTest: { type: Boolean, default: false },
});
const emit = defineEmits(['save', 'send-test']);

const who = computed(() => {
  if (props.loadingRecipients) return 'Counting recipients…';
  if (!props.recipientCount) return 'No recipients selected';
  return recipientsLabel(props.recipientCount);
});
const when = computed(() => scheduleSummary(props.sendType, props.scheduledDate, props.scheduledTime, props.recurringConfig));
const saveState = computed(() => {
  if (props.saving) return { text: 'Saving…', tone: 'muted' };
  if (props.dirty) return { text: 'Unsaved changes', tone: 'warn' };
  if (props.savedAt) return { text: `Saved ${props.savedAt.toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit' })}`, tone: 'ok' };
  return { text: 'No changes', tone: 'muted' };
});
const primaryLabel = computed(() => {
  if (props.validating) return 'Checking…';
  if (props.submitting) return props.sendType === 'immediate' ? 'Sending…' : 'Saving…';
  return primaryActionLabel(props.sendType);
});

const secondaryBtn = 'inline-flex items-center justify-center gap-1.5 whitespace-nowrap rounded-lg border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-700 min-w-[2.5rem] min-h-[2.5rem] px-3 sm:px-4 py-2 text-sm font-semibold text-gray-700 dark:text-gray-100 hover:bg-gray-50 dark:hover:bg-gray-600 disabled:opacity-50 disabled:cursor-not-allowed focus:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:ring-gray-400 dark:focus-visible:ring-offset-gray-800';
</script>

<template>
  <div class="mt-6 bg-white dark:bg-gray-800 shadow-sm sm:rounded-xl border border-gray-200 dark:border-gray-700" data-campaign-action-bar>
    <div class="flex items-center gap-3 px-3 sm:px-5 py-2.5">
      <!-- Summary: hidden on phones, where the buttons need the row -->
      <p class="hidden md:flex min-w-0 flex-1 items-center gap-2 text-sm text-gray-600 dark:text-gray-300" aria-live="polite">
        <span class="font-medium text-gray-900 dark:text-gray-100 whitespace-nowrap">{{ who }}</span>
        <span aria-hidden="true" class="text-gray-300 dark:text-gray-600">·</span>
        <span class="truncate" :title="when">{{ when }}</span>
        <span aria-hidden="true" class="text-gray-300 dark:text-gray-600">·</span>
        <span class="inline-flex items-center gap-1.5 whitespace-nowrap"
          :class="{ 'text-amber-700 dark:text-amber-400': saveState.tone === 'warn', 'text-green-700 dark:text-green-400': saveState.tone === 'ok' }">
          <span v-if="saveState.tone === 'warn'" class="h-1.5 w-1.5 rounded-full bg-amber-500" aria-hidden="true"></span>
          {{ saveState.text }}
        </span>
      </p>

      <div class="flex flex-1 md:flex-none items-center justify-end gap-2">
        <button v-if="showSendTest" type="button" :class="secondaryBtn" :disabled="sendingTest || saving || submitting"
          title="Save, then email this version to addresses you choose" @click="emit('send-test')" data-action="send-test"
          :aria-label="sendingTest ? 'Sending test' : 'Send test'">
          <BeakerIcon class="h-4 w-4" aria-hidden="true" />
          <!-- Phones: icon only (the bar must fit 375px); the name stays in aria-label -->
          <span class="hidden sm:inline" aria-hidden="true">{{ sendingTest ? 'Sending test…' : 'Send test…' }}</span>
        </button>
        <button type="button" :class="secondaryBtn" :disabled="saving || submitting" @click="emit('save')" data-action="save-draft"
          :aria-label="saving ? 'Saving draft' : 'Save draft'" title="Save draft">
          <DocumentTextIcon class="h-4 w-4" aria-hidden="true" />
          <span class="hidden sm:inline" aria-hidden="true">{{ saving ? 'Saving…' : 'Save draft' }}</span>
        </button>
        <button type="submit" :disabled="submitting || validating || saving" data-action="primary"
          class="inline-flex items-center justify-center gap-1.5 whitespace-nowrap rounded-lg border border-uh-red bg-uh-red px-4 sm:px-5 py-2 text-sm font-semibold text-white hover:bg-uh-brick hover:border-uh-brick disabled:opacity-50 disabled:cursor-not-allowed focus:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:ring-uh-red dark:focus-visible:ring-offset-gray-800">
          <PaperAirplaneIcon class="h-4 w-4" aria-hidden="true" />
          <span>{{ primaryLabel }}</span>
        </button>
      </div>
    </div>
  </div>
</template>
