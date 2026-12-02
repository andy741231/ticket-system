<script setup>
import { ref, watch, computed } from 'vue';
import InputError from '@/Components/InputError.vue';

const props = defineProps({
  // Inside a tab of CampaignSettingsCard: no card frame or heading (the tab label names it)
  embedded: { type: Boolean, default: false },
  modelValue: { type: String, default: 'immediate' },
  scheduledDate: { type: String, default: '' },
  scheduledTime: { type: String, default: '12:00' },
  // Only used when modelValue === 'recurring'. Shape matches the server's
  // recurring_config: { frequency, days_of_week (0 = Sun), day_of_month,
  // has_end_date, end_date, occurrences }
  recurringConfig: { type: Object, default: null },
  errors: {
    type: Object,
    default: () => ({
      scheduled_date: null,
      scheduled_time: null
    })
  }
});

const emit = defineEmits(['update:modelValue', 'update:scheduledDate', 'update:scheduledTime', 'update:recurringConfig']);

// ----- Recurring -----
const WEEKDAYS = [
  { value: 1, label: 'Mon' }, { value: 2, label: 'Tue' }, { value: 3, label: 'Wed' },
  { value: 4, label: 'Thu' }, { value: 5, label: 'Fri' }, { value: 6, label: 'Sat' },
  { value: 0, label: 'Sun' },
];

const recurring = computed(() => props.recurringConfig ?? {
  frequency: 'weekly', days_of_week: [], day_of_month: 1, has_end_date: false, end_date: '', occurrences: null,
});

const updateRecurring = (changes) => {
  emit('update:recurringConfig', { ...recurring.value, ...changes });
};

const selectedDays = computed(() => (recurring.value.days_of_week ?? []).map(Number));
const toggleDay = (day) => {
  const set = new Set(selectedDays.value);
  set.has(day) ? set.delete(day) : set.add(day);
  updateRecurring({ days_of_week: [...set].sort((a, b) => a - b) });
};

// 'never' | 'date' | 'count', derived from has_end_date / occurrences
const endMode = computed(() => {
  if (recurring.value.has_end_date) return 'date';
  if (recurring.value.occurrences) return 'count';
  return 'never';
});
const setEndMode = (mode) => {
  if (mode === 'date') updateRecurring({ has_end_date: true, occurrences: null });
  else if (mode === 'count') updateRecurring({ has_end_date: false, end_date: '', occurrences: recurring.value.occurrences || 4 });
  else updateRecurring({ has_end_date: false, end_date: '', occurrences: null });
};

const recurringErrors = computed(() => props.errors?.recurring ?? {});

// Local error state
const localErrors = ref({
  scheduled_date: null,
  scheduled_time: null
});

// Watch for external error updates
watch(() => props.errors, (newErrors) => {
  localErrors.value = { ...localErrors.value, ...newErrors };
}, { deep: true });

// Clear error when user interacts with the field
const handleDateChange = (e) => {
  localErrors.value.scheduled_date = null;
  emit('update:scheduledDate', e.target.value);
};

const handleTimeChange = (e) => {
  localErrors.value.scheduled_time = null;
  emit('update:scheduledTime', e.target.value);
};

// Helpers to format local date/time strings
const pad2 = (n) => String(n).padStart(2, '0');
const todayLocal = computed(() => {
  const d = new Date();
  return `${d.getFullYear()}-${pad2(d.getMonth() + 1)}-${pad2(d.getDate())}`;
});
const nowWithBuffer = computed(() => {
  const bufferMinutes = 5;
  const d = new Date(Date.now() + bufferMinutes * 60000);
  return `${pad2(d.getHours())}:${pad2(d.getMinutes())}`;
});
</script>

<template>
  <div :class="embedded ? '' : 'bg-white dark:bg-gray-800 shadow-sm sm:rounded-lg'">
    <div v-if="!embedded" class="px-6 py-4 border-b border-gray-200 dark:border-gray-700">
      <h3 class="text-lg font-medium text-gray-900 dark:text-gray-100 flex items-center">
        <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5 mr-2 text-uh-red" viewBox="0 0 24 24" fill="currentColor"><path d="M6.75 3a.75.75 0 000 1.5h.75V6a.75.75 0 001.5 0V4.5h3V6a.75.75 0 001.5 0V4.5h3V6a.75.75 0 001.5 0V4.5h.75a.75.75 0 000-1.5h-12z"/><path fill-rule="evenodd" d="M3 6.75A2.25 2.25 0 015.25 4.5h13.5A2.25 2.25 0 0121 6.75v10.5A2.25 2.25 0 0118.75 19.5H5.25A2.25 2.25 0 013 17.25V6.75zm2.25 2.25A.75.75 0 016 8.25h12a.75.75 0 010 1.5H6a.75.75 0 01-.75-.75zm0 3.75A.75.75 0 016 12h12a.75.75 0 010 1.5H6A.75.75 0 015.25 12zm0 3.75A.75.75 0 016 15.75h7.5a.75.75 0 010 1.5H6a.75.75 0 01-.75-.75z" clip-rule="evenodd"/></svg>
        Send Options
      </h3>
    </div>
    <div :class="embedded ? 'space-y-6' : 'p-6 space-y-6'">
      <div class="space-y-3">
        <label class="flex items-center p-3 border border-gray-200 dark:border-gray-600 rounded-lg hover:bg-gray-50 dark:hover:bg-gray-700 cursor-pointer transition-colors">
          <input 
            :checked="modelValue === 'immediate'"
            @change="$emit('update:modelValue', 'immediate')"
            type="radio" 
            value="immediate" 
            name="send_type" 
            class="h-4 w-4 text-uh-red focus:ring-uh-red border-gray-300" 
          />
          <div class="ml-3">
            <div class="text-sm font-medium text-gray-900 dark:text-gray-100">Send Immediately</div>
            <div class="text-xs text-gray-500 dark:text-gray-400">Campaign will be sent right away</div>
          </div>
        </label>
        
        <label class="flex items-center p-3 border border-gray-200 dark:border-gray-600 rounded-lg hover:bg-gray-50 dark:hover:bg-gray-700 cursor-pointer transition-colors">
          <input 
            :checked="modelValue === 'scheduled'"
            @change="$emit('update:modelValue', 'scheduled')"
            type="radio" 
            value="scheduled" 
            name="send_type" 
            class="h-4 w-4 text-uh-red focus:ring-uh-red border-gray-300" 
          />
          <div class="ml-3">
            <div class="text-sm font-medium text-gray-900 dark:text-gray-100">Schedule for Later</div>
            <div class="text-xs text-gray-500 dark:text-gray-400">Choose a specific date and time</div>
          </div>
        </label>

        <label class="flex items-center p-3 border border-gray-200 dark:border-gray-600 rounded-lg hover:bg-gray-50 dark:hover:bg-gray-700 cursor-pointer transition-colors">
          <input 
            :checked="modelValue === 'recurring'"
            @change="$emit('update:modelValue', 'recurring')"
            type="radio" 
            value="recurring" 
            name="send_type" 
            class="h-4 w-4 text-uh-red focus:ring-uh-red border-gray-300" 
          />
          <div class="ml-3">
            <div class="text-sm font-medium text-gray-900 dark:text-gray-100">Recurring</div>
            <div class="text-xs text-gray-500 dark:text-gray-400">Send on a repeating schedule (daily, weekly, monthly or quarterly)</div>
          </div>
        </label>
      </div>

      <div v-if="modelValue === 'scheduled' || modelValue === 'recurring'" class="space-y-4 p-4 bg-gray-50 dark:bg-gray-700/50 rounded-lg border border-gray-200 dark:border-gray-600">
        <p v-if="modelValue === 'recurring'" class="text-sm font-medium text-gray-900 dark:text-gray-100">
          First send
          <span class="block text-xs font-normal text-gray-500 dark:text-gray-400">Later sends repeat at the same time of day. Leave the date empty to start now.</span>
        </p>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
          <div>
            <label for="scheduled_date" class="text-sm font-medium">Date</label>
            <div class="mt-1 relative">
              <input 
                id="scheduled_date"
                :value="scheduledDate"
                @input="handleDateChange"
                type="date" 
                :min="todayLocal" 
                :class="{
                  'block w-full pl-3 pr-3 py-2 border rounded-lg focus:ring-2 focus:ring-offset-2': true,
                  'border-red-500 focus:ring-red-500 focus:border-red-500': localErrors.scheduled_date,
                  'border-gray-300 focus:ring-uh-red focus:border-uh-red': !localErrors.scheduled_date
                }"
              />
              <InputError :message="localErrors.scheduled_date" class="mt-1" />
            </div>
          </div>
          
          <div>
            <label for="scheduled_time" class="text-sm font-medium">Time</label>
            <div class="mt-1 relative">
              <input 
                id="scheduled_time"
                :value="scheduledTime"
                @input="handleTimeChange"
                type="time" 
                :min="scheduledDate === todayLocal ? nowWithBuffer : null"
                :class="{
                  'block w-full pl-3 pr-3 py-2 border rounded-lg focus:ring-2 focus:ring-offset-2': true,
                  'border-red-500 focus:ring-red-500 focus:border-red-500': localErrors.scheduled_time,
                  'border-gray-300 focus:ring-uh-red focus:border-uh-red': !localErrors.scheduled_time
                }"
              />
              <InputError :message="localErrors.scheduled_time" class="mt-1" />
              <p v-if="scheduledDate && scheduledTime" class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                Scheduled for: {{ new Date(`${scheduledDate}T${scheduledTime}`).toLocaleString() }}
              </p>
            </div>
          </div>
        </div>

        <template v-if="modelValue === 'recurring'">
          <div>
            <label for="recurring_frequency" class="text-sm font-medium">Repeat</label>
            <select
              id="recurring_frequency"
              :value="recurring.frequency"
              @change="updateRecurring({ frequency: $event.target.value })"
              class="mt-1 block w-full sm:w-64 border-gray-300 rounded-lg focus:ring-uh-red focus:border-uh-red"
            >
              <option value="daily">Daily</option>
              <option value="weekly">Weekly</option>
              <option value="monthly">Monthly</option>
              <option value="quarterly">Every 3 months</option>
            </select>
            <InputError :message="recurringErrors.frequency" class="mt-1" />
          </div>

          <div v-if="recurring.frequency === 'weekly'">
            <span id="recurring_days_label" class="text-sm font-medium">On these days</span>
            <div id="recurring_days" class="mt-2 flex flex-wrap gap-2" role="group" aria-labelledby="recurring_days_label">
              <button
                v-for="day in WEEKDAYS"
                :key="day.value"
                type="button"
                @click="toggleDay(day.value)"
                :aria-pressed="selectedDays.includes(day.value)"
                :class="[
                  'px-3 py-1.5 text-sm rounded-md border transition-colors',
                  selectedDays.includes(day.value)
                    ? 'bg-uh-red text-white border-uh-red'
                    : 'bg-white dark:bg-gray-800 text-gray-700 dark:text-gray-200 border-gray-300 dark:border-gray-600 hover:bg-gray-100 dark:hover:bg-gray-700'
                ]"
              >{{ day.label }}</button>
            </div>
            <InputError :message="recurringErrors.days_of_week" class="mt-1" />
          </div>

          <div v-if="recurring.frequency === 'monthly'">
            <label for="recurring_day_of_month" class="text-sm font-medium">Day of the month</label>
            <input
              id="recurring_day_of_month"
              type="number" min="1" max="31"
              :value="recurring.day_of_month"
              @input="updateRecurring({ day_of_month: $event.target.value ? Number($event.target.value) : null })"
              class="mt-1 block w-28 border-gray-300 rounded-lg focus:ring-uh-red focus:border-uh-red"
            />
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">In shorter months, days past the end of the month send on the last day.</p>
            <InputError :message="recurringErrors.day_of_month" class="mt-1" />
          </div>

          <fieldset>
            <legend class="text-sm font-medium">Ends</legend>
            <div class="mt-2 space-y-2 text-sm">
              <label class="flex items-center gap-2">
                <input type="radio" name="recurring_end" :checked="endMode === 'never'" @change="setEndMode('never')" class="h-4 w-4 text-uh-red focus:ring-uh-red border-gray-300" />
                Never
              </label>
              <label class="flex flex-wrap items-center gap-2">
                <input type="radio" name="recurring_end" :checked="endMode === 'date'" @change="setEndMode('date')" class="h-4 w-4 text-uh-red focus:ring-uh-red border-gray-300" />
                On
                <input
                  id="recurring_end_date"
                  type="date"
                  :min="todayLocal"
                  :disabled="endMode !== 'date'"
                  :value="recurring.end_date || ''"
                  @input="updateRecurring({ end_date: $event.target.value })"
                  class="border-gray-300 rounded-lg focus:ring-uh-red focus:border-uh-red disabled:opacity-50"
                />
              </label>
              <label class="flex flex-wrap items-center gap-2">
                <input type="radio" name="recurring_end" :checked="endMode === 'count'" @change="setEndMode('count')" class="h-4 w-4 text-uh-red focus:ring-uh-red border-gray-300" />
                After
                <input
                  id="recurring_occurrences"
                  type="number" min="1"
                  :disabled="endMode !== 'count'"
                  :value="recurring.occurrences || ''"
                  @input="updateRecurring({ occurrences: $event.target.value ? Number($event.target.value) : null })"
                  class="w-20 border-gray-300 rounded-lg focus:ring-uh-red focus:border-uh-red disabled:opacity-50"
                />
                sends
              </label>
            </div>
            <InputError :message="recurringErrors.end_date || recurringErrors.occurrences" class="mt-1" />
          </fieldset>
        </template>
      </div>

      <!-- Extra delivery settings from the page (e.g. tracking) -->
      <slot />
    </div>
  </div>
</template>
