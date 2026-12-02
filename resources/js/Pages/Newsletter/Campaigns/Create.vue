<script setup>
import { useUnsavedChangesGuard } from '@/composables/useUnsavedChangesGuard';
import { confirmIfWarnings } from '@/Utils/newsletterContentWarnings';
import CampaignActionBar from '@/Components/Newsletter/CampaignActionBar.vue';
import { recipientsLabel } from '@/Utils/newsletterContentWarnings';
import FormErrorSummary from '@/Components/FormErrorSummary.vue';
import CampaignSettingsCard from '@/Components/Newsletter/CampaignSettingsCard.vue';
import { scheduleSummary } from '@/Utils/campaignSchedule';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import EmailBuilder from '@/Components/Newsletter/EmailBuilder.vue';
import TrackingToggle from '@/Components/Newsletter/TrackingToggle.vue';
import RecipientsSelector from '@/Components/Newsletter/RecipientsSelector.vue';
import SendOptions from '@/Components/Newsletter/SendOptions.vue';
import EmailContentSection from '@/Components/Newsletter/EmailContentSection.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { Head, useForm, Link } from '@inertiajs/vue3';
import { ref, computed, onMounted, watch, nextTick } from 'vue';
import axios from 'axios';

import { 
  Dialog, 
  DialogPanel, 
  TransitionChild, 
  TransitionRoot,
  DialogTitle
} from '@headlessui/vue';
import { 
  CalendarIcon, 
  UserGroupIcon, 
  ClockIcon, 
  PaperAirplaneIcon, 
  DocumentTextIcon 
} from '@heroicons/vue/24/outline';
import { 
  XMarkIcon, 
  CheckCircleIcon, 
  ExclamationTriangleIcon 
} from '@heroicons/vue/24/solid';

const props = defineProps({
  templates: Array,
  groups: Array,
  defaultFromName: String,
  defaultFromEmail: String,
});

// Temporary upload key used before campaign ID exists
const tempKey = ref(`nl-${Date.now()}-${Math.random().toString(36).slice(2, 8)}`);

// Reference to EmailBuilder component to access default structure
const emailBuilderRef = ref(null);

// Function to get default content - will be initialized from EmailBuilder or default template
const getDefaultContent = () => {
  // Check if there's a default template
  const defaultTemplate = props.templates?.find(t => t.is_default);
  if (defaultTemplate && defaultTemplate.content) {
    try {
      return typeof defaultTemplate.content === 'string' 
        ? defaultTemplate.content 
        : JSON.stringify(defaultTemplate.content);
    } catch (e) {
      console.warn('Failed to parse default template content:', e);
    }
  }
  
  // Fallback to EmailBuilder's default structure
  if (emailBuilderRef.value?.getDefaultEmailStructure) {
    return JSON.stringify(emailBuilderRef.value.getDefaultEmailStructure());
  }
  
  // Ultimate fallback - basic structure
  return JSON.stringify({
    blocks: [
      {
        id: 'header',
        type: 'header',
        data: {
          title: 'Newsletter Title',
          subtitle: 'Your weekly dose of updates',
          background: '#c8102e',
          textColor: '#ffffff'
        },
        editable: true,
        locked: false
      },
      {
        id: 'content',
        type: 'text',
        data: {
          content: '<p>Start writing your email content here...</p>',
          fontSize: '16px',
          color: '#666666',
          background: 'transparent',
          padding: '15px 50px'
        },
        editable: true,
        locked: false
      },
      {
        id: 'footer',
        type: 'footer',
        data: {
          content: 'Thanks for reading! Forward this to someone who might find it useful.',
          links: [
            { text: 'Unsubscribe', url: '{{unsubscribe_url}}' },
            { text: 'Update preferences', url: '{{preferences_url}}' },
            { text: 'View in browser', url: '{{browser_url}}' }
          ],
          copyright: '2025 UH Population Health. All rights reserved.',
          background: '#c8102e',
          textColor: '#ffffff'
        },
        editable: true,
        locked: true
      }
    ],
    settings: {
      width: '600px',
      backgroundColor: '#ffffff',
      contentBackgroundColor: '#ffffff',
      textColor: '#1f2937',
      fontFamily: 'Arial, sans-serif',
      linkColor: '#3b82f6'
    }
  });
};

// Apply from name/email overrides from a selected template
function applyTemplateOverrides(tpl) {
  if (!tpl) return;
  // Template overrides take precedence over env defaults
  if (tpl.from_name && String(tpl.from_name).trim() !== '') {
    form.from_name = tpl.from_name;
  } else {
    // Fall back to env defaults if template has no override
    form.from_name = props.defaultFromName || 'UHPH News';
  }
  if (tpl.from_email && String(tpl.from_email).trim() !== '') {
    form.from_email = tpl.from_email;
  } else {
    // Fall back to env defaults if template has no override
    form.from_email = props.defaultFromEmail || 'noreply@central.uh.edu';
  }
}

// Handle template selection from EmailContentSection
function handleTemplateSelection(template) {
  if (!template) return;
  
  // Apply template overrides for from_name and from_email
  applyTemplateOverrides(template);
  
  // Set template_id if available
  if (template.id) {
    form.template_id = template.id;
  }
}

const form = useForm({
  name: '',
  subject: '',
  from_name: props.defaultFromName || 'UHPH News',
  from_email: props.defaultFromEmail || 'noreply@central.uh.edu',
  reply_to: props.defaultFromEmail || 'noreply@central.uh.edu',
  preview_text: '',
  content: '', // Will be initialized in onMounted
  html_content: '<p>Draft content</p>',
  template_id: '',
  send_type: 'immediate',
  scheduled_date: '',
  scheduled_time: '12:00',
  scheduled_at: null,
  recurring_config: null,
  target_groups: [],
  send_to_all: false,
  // Tracking options
  enable_tracking: true,
});

// Initialize recurring config only when needed
const initRecurringConfig = () => {
  if (form.send_type === 'recurring' && !form.recurring_config) {
    form.recurring_config = {
      frequency: 'weekly',
      days_of_week: [],
      day_of_month: 1,
      has_end_date: false,
      end_date: '',
      occurrences: null
    };
  } else if (form.send_type !== 'recurring') {
    form.recurring_config = null;
  }
};

// Initialize on component mount
onMounted(() => {
  initRecurringConfig();
  
  // Initialize content with default structure
  form.content = getDefaultContent();

  // If a default template exists, apply its overrides
  const defaultTemplate = props.templates?.find(t => t.is_default);
  if (defaultTemplate) {
    applyTemplateOverrides(defaultTemplate);
  }
  
  // Set default scheduled time to next hour
  if (!form.scheduled_at) {
    const now = new Date();
    now.setHours(now.getHours() + 1, 0, 0, 0);
    form.scheduled_at = now.toISOString().slice(0, 16);
  }
  
  // Log groups data for debugging
  console.log('Groups data:', props.groups);
  if (Array.isArray(props.groups)) {
    props.groups.forEach(group => {
      console.log(`Group: ${group.name} (${group.id}) - Subscribers: ${group.active_subscriber_count}`);
    });
  }
  
  // Initialize recipient count on mount
  updateRecipientCount();
  
  // Watch for send_type changes
  watch(() => form.send_type, (newVal) => {
    if (newVal === 'recurring' && !form.recurring_config) {
      initRecurringConfig();
    } else if (newVal !== 'recurring') {
      form.recurring_config = null;
    }
  });

  // If tracking is toggled off, sanitize current html_content
  watch(() => form.enable_tracking, (enabled) => {
    if (!enabled && form.html_content) {
      form.html_content = stripTrackingFromHtml(form.html_content);
    }
  });
});

const showHtmlView = ref(false);
const showSendConfirmation = ref(false);
const isSending = ref(false);
const sendStatus = ref({ type: null, message: '' });
const sendError = ref(null);
const recipientCount = ref(0);
const isLoadingRecipients = ref(false);
const isDraftSaving = ref(false);

// Client-side validation errors
const clientErrors = ref({
  scheduled_date: null,
  scheduled_time: null,
  target_groups: null
});

// Track if we're currently validating
const isValidating = ref(false);

// Warn before leaving with unsaved changes
const unsavedGuard = useUnsavedChangesGuard(form);

// ---- Error summary (shown and focused after a failed submit)
const ERROR_LABELS = {
  name: 'Campaign name', subject: 'Email subject', from_name: 'From name', from_email: 'From email',
  reply_to: 'Reply-to email', preview_text: 'Preview text', target_groups: 'Recipients',
  scheduled_date: 'Send date', scheduled_time: 'Send time', recurring_days: 'Recurring days',
  content: 'Email content', html_content: 'Email content',
};
// Errors without a field of the same id
const ERROR_TARGETS = { content: '.email-canvas', html_content: '.email-canvas', recurring_days: '#recurring_days' };
const errorSummaryRef = ref(null);
// Client and server errors, shown together in the summary
const summaryErrors = computed(() => {
  const out = {};
  for (const [k, v] of Object.entries(form.errors || {})) if (v) out[k] = v;
  for (const [k, v] of Object.entries(clientErrors.value || {})) if (v && !out[k]) out[k] = v;
  return out;
});
// Shown only after a failed submit (fields are also checked as you type), and
// hidden again once every problem is fixed
const errorSummaryShown = ref(false);
watch(summaryErrors, (errs) => { if (!Object.keys(errs).length) errorSummaryShown.value = false; });
// Form order, so "first problem" means the first one on the page
const FIELD_ORDER = ['name', 'subject', 'from_name', 'from_email', 'preview_text', 'reply_to', 'target_groups',
  'send_type', 'scheduled_date', 'scheduled_time', 'recurring_frequency', 'recurring_days', 'content', 'html_content'];

// After a failed submit: list every problem at the top, expand the settings,
// open the tab holding the first problem and put the cursor in that field.
async function showErrorSummary() {
  errorSummaryShown.value = true;
  const fields = Object.keys(summaryErrors.value);
  const first = FIELD_ORDER.find((f) => fields.includes(f)) || fields[0];
  if (!first) return;
  await revealErrorField(first);
  await nextTick(); // summary rendered by v-if, tab panel visible
  errorSummaryRef.value?.goTo(first);
}

// ---- Campaign settings card (Details | Audience | Schedule tabs)
const settingsCardRef = ref(null);
const FIELD_TAB = {
  name: 'details', subject: 'details', from_name: 'details', from_email: 'details', preview_text: 'details', reply_to: 'details',
  target_groups: 'audience', send_to_all: 'audience',
  send_type: 'schedule', scheduled_date: 'schedule', scheduled_time: 'schedule', scheduled_at: 'schedule',
};
const tabForField = (field) => FIELD_TAB[field] || (String(field).startsWith('recurring') ? 'schedule' : null);
const tabErrorCounts = computed(() => {
  const counts = { details: 0, audience: 0, schedule: 0 };
  for (const field of Object.keys(summaryErrors.value)) {
    const tab = tabForField(field);
    if (tab) counts[tab]++;
  }
  return counts;
});
const settingsSummary = computed(() => [
  form.name || 'Untitled campaign',
  form.from_name ? `From ${form.from_name}` : '',
  recipientCount.value ? recipientsLabel(recipientCount.value) : 'No recipients yet',
  scheduleSummary(form.send_type, form.scheduled_date, form.scheduled_time, form.recurring_config),
]);
const settingsStatus = computed(() => ({
  audience: recipientCount.value ? String(recipientCount.value) : '',
  schedule: form.send_type === 'scheduled' ? 'Later' : form.send_type === 'recurring' ? 'Recurring' : 'Now',
}));
// Error summary links: open the field's tab first
async function revealErrorField(field) {
  const tab = tabForField(field);
  if (tab) await settingsCardRef.value?.reveal(tab);
}


// html_content is only filled by the builder's html-content event, which fires
// after an edit. If the starting content (or a template) was never edited, it
// still holds the placeholder, and that is what would be emailed. Take the
// builder's current HTML instead.
const PLACEHOLDER_HTML = '<p>Draft content</p>';
const syncBuilderHtml = () => {
  const current = (form.html_content || '').trim();
  if (current && current !== PLACEHOLDER_HTML) return;
  const html = emailBuilderRef.value?.getHtml?.();
  if (html) form.html_content = html;
};

// Server errors for recurring_config.* plus the client-side weekday check,
// in the shape SendOptions expects
const recurringErrors = computed(() => ({
  frequency: form.errors['recurring_config.frequency'],
  // The client-side "pick a day" error disappears as soon as a day is picked
  days_of_week: form.errors['recurring_config.days_of_week']
    || ((form.recurring_config?.days_of_week ?? []).length ? null : clientErrors.value.recurring_days),
  day_of_month: form.errors['recurring_config.day_of_month'],
  end_date: form.errors['recurring_config.end_date'],
  occurrences: form.errors['recurring_config.occurrences'],
}));

// Weekly schedules need at least one weekday; returns false (and shows the error) when missing
const checkRecurringDays = () => {
  const rc = form.recurring_config;
  if (form.send_type === 'recurring' && rc?.frequency === 'weekly' && !(rc.days_of_week ?? []).length) {
    clientErrors.value.recurring_days = 'Pick at least one day of the week';
    showErrorSummary(); // opens the Schedule tab and moves to the weekday buttons
    return false;
  }
  delete clientErrors.value.recurring_days;
  return true;
};


// Get unique subscribers across all selected groups
const getUniqueSubscribersCount = async (groupIds) => {
  try {
    if (!groupIds || groupIds.length === 0) {
      return 0;
    }
    
    const url = route('newsletter.groups.unique-subscribers');
    console.log('Making request to:', url);
    
    const token = document.head.querySelector('meta[name="csrf-token"]')?.content;
    
    // Convert all group IDs to strings to match backend validation
    const stringGroupIds = groupIds.map(id => String(id));
    
    const response = await axios.post(url, {
      group_ids: stringGroupIds
    }, {
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        'X-CSRF-TOKEN': token
      },
      withCredentials: true
    });
    
    console.log('[getUniqueSubscribersCount] Response:', response.data);
    
    // Check for the expected response format
    if (response.data && typeof response.data.unique_subscribers_count !== 'undefined') {
      return response.data.unique_subscribers_count;
    }
    
    // Fallback: check if the response is a direct number
    if (typeof response.data === 'number') {
      return response.data;
    }
    
    console.error('[getUniqueSubscribersCount] Unexpected response format:', response.data);
    return 0;
  } catch (error) {
    console.error('Error fetching unique subscribers count:', error);
    return 0;
  }
};

// Get total active subscribers count from the server
const getTotalActiveSubscribers = async () => {
  try {
    const url = route('newsletter.subscribers.count');
    console.log('[getTotalActiveSubscribers] Fetching from:', url);

    const token = document.head.querySelector('meta[name="csrf-token"]')?.content;

    const response = await axios.get(url, {
      headers: {
        'Accept': 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        'X-CSRF-TOKEN': token
      },
      withCredentials: true
    });

    console.log('[getTotalActiveSubscribers] Response:', response.data);

    // Expected response: { total_active_subscribers: number }
    if (response.data && typeof response.data.total_active_subscribers !== 'undefined') {
      return response.data.total_active_subscribers;
    }

    // Fallback: if backend returns a direct number
    if (typeof response.data === 'number') {
      return response.data;
    }

    console.error('[getTotalActiveSubscribers] Unexpected response format:', response.data);
    return 0;
  } catch (error) {
    console.error('Error fetching total active subscribers count:', error);
    return 0;
  }
};

// Update recipient count based on current form state
const updateRecipientCount = async () => {
  console.log('[updateRecipientCount] Starting update, form:', JSON.stringify({
    send_to_all: form.send_to_all,
    target_groups: form.target_groups
  }));
  
  try {
    if (!Array.isArray(props.groups)) {
      console.error('[updateRecipientCount] props.groups is not an array:', props.groups);
      recipientCount.value = 0;
      return;
    }

    isLoadingRecipients.value = true;

    if (form.send_to_all) {
      console.log('[updateRecipientCount] Getting total active subscribers');
      const count = await getTotalActiveSubscribers();
      console.log('[updateRecipientCount] Total active subscribers count:', count);
      recipientCount.value = count;
    } else {
      const selected = Array.isArray(form.target_groups) ? form.target_groups : [];
      console.log('[updateRecipientCount] Selected groups:', selected);
      
      if (selected.length > 0) {
        console.log('[updateRecipientCount] Getting unique subscribers count for groups:', selected);
        const count = await getUniqueSubscribersCount(selected);
        console.log('[updateRecipientCount] Unique subscribers count:', count);
        recipientCount.value = count;
      } else {
        console.log('[updateRecipientCount] No groups selected');
        recipientCount.value = 0;
      }
    }
  } catch (error) {
    console.error('Error updating recipient count:', error);
    recipientCount.value = 0;
  } finally {
    isLoadingRecipients.value = false;
  }
};

// Watch for changes that should update the recipient count
watch([() => form.send_to_all, () => form.target_groups], updateRecipientCount, { deep: true });

// Real-time validation watchers
watch(() => form.name, () => validateField('name'));
watch(() => form.subject, () => validateField('subject'));
watch(() => form.from_email, () => validateField('from_email'));
watch(() => form.reply_to, () => validateField('reply_to'));
watch(() => form.scheduled_date, () => validateField('scheduled_date'));
watch(() => form.scheduled_time, () => validateField('scheduled_time'));
watch(() => form.target_groups, () => validateField('target_groups'), { deep: true });
watch(() => form.send_to_all, () => validateField('target_groups'));

function updateContent(content) {
  try {
    // Ensure content is a string (JSON)
    const contentStr = typeof content === 'string' ? content : JSON.stringify(content);
    form.content = contentStr;
    
    // If we have a valid content object, also update html_content
    if (contentStr && contentStr !== '{}') {
      const contentObj = typeof content === 'object' ? content : JSON.parse(contentStr);
      if (contentObj && contentObj.blocks) {
        // This will be updated by the EmailBuilder's html-content update
        // We just need to ensure the content is valid
      }
    }
  } catch (error) {
    console.error('Error updating content:', error);
    // Ensure we have at least an empty content structure
    form.content = JSON.stringify({
      blocks: [],
      settings: {}
    });
  }
}

function updateHtmlContent(html) {
  // If tracking is disabled, sanitize tracking URLs before saving
  form.html_content = form.enable_tracking ? html : stripTrackingFromHtml(html);
}

function toggleHtmlView() {
  showHtmlView.value = !showHtmlView.value;
}

function confirmSend() {
  // Directly submit without confirmation
  submit();
}

// Helper: Strip newsletter tracking URLs from anchors and attempt to restore original URLs
function stripTrackingFromHtml(html) {
  if (!html) return html;

  const decodeBase64Safe = (b64) => {
    try {
      // Normalize URL-safe base64 and fix padding
      let s = (b64 || '').replace(/-/g, '+').replace(/_/g, '/');
      const pad = s.length % 4;
      if (pad) s += '='.repeat(4 - pad);
      return atob(s);
    } catch (e) {
      return null;
    }
  };

  return html.replace(/href=("|')(.*?)(\1)/gi, (match, quote, url) => {
    if (!url) return match;
    if (!/\/newsletter\/(public\/)?track-click\//i.test(url)) return match;

    try {
      const u = new URL(url, window.location.origin);
      // New format: base64 destination is carried in the ?u= query param.
      const qp = u.searchParams.get('u');
      if (qp !== null) {
        const original = decodeBase64Safe(qp);
        const href = original && /^https?:\/\//i.test(original) ? original : '#';
        return `href=${quote}${href}${quote}`;
      }
      const parts = u.pathname.split('/').filter(Boolean);
      const idx = parts.findIndex((p) => p.toLowerCase() === 'track-click');
      // Legacy format: .../track-click/{campaign}/{subscriber}/{base64}[/{token}]
      const base64Part = (idx !== -1 && parts.length > idx + 3) ? parts[idx + 3] : null;
      const original = base64Part ? decodeBase64Safe(base64Part) : null;
      const href = original && /^https?:\/\//i.test(original) ? original : '#';
      return `href=${quote}${href}${quote}`;
    } catch (e) {
      // If URL constructor fails (relative or malformed), fallback to removing tracking entirely
      return `href=${quote}#${quote}`;
    }
  });
}

const validateField = (fieldName) => {
  const errors = { ...clientErrors.value };
  
  switch (fieldName) {
    case 'name':
      if (!form.name?.trim()) {
        errors.name = 'Campaign name is required';
      } else if (form.name.length < 3) {
        errors.name = 'Campaign name must be at least 3 characters';
      } else {
        delete errors.name;
      }
      break;
      
    case 'subject':
      if (!form.subject?.trim()) {
        errors.subject = 'Email subject is required';
      } else if (form.subject.length < 5) {
        errors.subject = 'Subject should be at least 5 characters for better engagement';
      } else {
        delete errors.subject;
      }
      break;
      
    case 'from_email':
      const emailRegex = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
      if (!form.from_email?.trim()) {
        errors.from_email = 'From email is required';
      } else if (!emailRegex.test(form.from_email)) {
        errors.from_email = 'Please enter a valid email address';
      } else {
        delete errors.from_email;
      }
      break;
      
    case 'reply_to':
      if (form.reply_to?.trim() && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(form.reply_to)) {
        errors.reply_to = 'Please enter a valid reply-to email address';
      } else {
        delete errors.reply_to;
      }
      break;
      
    // Validate scheduled date allowing same-day, using local string comparison
    case 'scheduled_date':
      if (form.send_type === 'scheduled') {
        if (!form.scheduled_date) {
          errors.scheduled_date = 'Please select a date for your scheduled campaign';
        } else {
          const pad2 = (n) => String(n).padStart(2, '0');
          const today = new Date();
          const todayLocalStr = `${today.getFullYear()}-${pad2(today.getMonth() + 1)}-${pad2(today.getDate())}`;
          const selectedStr = String(form.scheduled_date);

          console.log('Selected date (string):', selectedStr);
          console.log('Today (string local):', todayLocalStr);

          if (selectedStr < todayLocalStr) {
            errors.scheduled_date = 'Scheduled date cannot be in the past';
          } else {
            delete errors.scheduled_date;
            // If scheduling for today, proactively require a valid time in the future
            if (selectedStr === todayLocalStr) {
              const bufferMinutes = 2;
              const nowWithBuffer = new Date(Date.now() + bufferMinutes * 60000);
              if (!form.scheduled_time) {
                errors.scheduled_time = 'Please select a time for today';
              } else {
                const [y, m, d] = selectedStr.split('-').map(Number);
                const [hh, mm] = String(form.scheduled_time).split(':').map(Number);
                const scheduledDateTime = new Date(y, (m || 1) - 1, d || 1, hh || 0, mm || 0, 0, 0);
                if (scheduledDateTime <= nowWithBuffer) {
                  errors.scheduled_time = 'Scheduled time must be at least 2 minutes in the future';
                } else {
                  delete errors.scheduled_time;
                }
              }
            }
          }
        }
      } else {
        delete errors.scheduled_date;
      }
      break;
      
    case 'scheduled_time':
      if (form.send_type === 'scheduled' && form.scheduled_date) {
        if (!form.scheduled_time) {
          errors.scheduled_time = 'Please select a time for your scheduled campaign';
        } else {
          // Construct datetime using local components to avoid timezone pitfalls
          const [y, m, d] = String(form.scheduled_date).split('-').map(Number);
          const [hh, mm] = String(form.scheduled_time).split(':').map(Number);
          const scheduledDateTime = new Date(y, (m || 1) - 1, d || 1, hh || 0, mm || 0, 0, 0);
          const now = new Date();
          
          console.log('Scheduled datetime (local):', scheduledDateTime);
          console.log('Current datetime (local):', now);
          
          // Add a 2-minute buffer to account for any timezone or processing delays
          const bufferMinutes = 2;
          const nowWithBuffer = new Date(now.getTime() + bufferMinutes * 60000);
          
          if (scheduledDateTime <= nowWithBuffer) {
            errors.scheduled_time = 'Scheduled time must be at least 2 minutes in the future';
          } else {
            delete errors.scheduled_time;
          }
        }
      } else {
        delete errors.scheduled_time;
      }
      break;
      
    case 'target_groups':
      if (!form.send_to_all && (!form.target_groups || form.target_groups.length === 0)) {
        errors.target_groups = 'Please select at least one group or enable "Send to all subscribers"';
      } else {
        delete errors.target_groups;
      }
      break;
  }
  
  clientErrors.value = errors;
};

const validateAllFields = () => {
  isValidating.value = true;
  
  ['name', 'subject', 'from_email', 'reply_to', 'scheduled_date', 'scheduled_time', 'target_groups'].forEach(field => {
    validateField(field);
  });
  
  // Validate content
  const errors = { ...clientErrors.value };
  if (!form.content || form.content === '{}' || form.content === '') {
    errors.content = 'Please add some content to your email';
  } else {
    try {
      const content = JSON.parse(form.content);
      if (!content.blocks || content.blocks.length === 0) {
        errors.content = 'Please add some content blocks to your email';
      } else {
        delete errors.content;
      }
    } catch (e) {
      errors.content = 'Email content format is invalid';
    }
  }
  
  clientErrors.value = errors;
  isValidating.value = false;
  
  return Object.keys(errors).length === 0;
};

// Smoothly scroll to a field by name or id, and focus it
const scrollToField = (fieldName) => {
  const el = document.querySelector(`[name="${fieldName}"], #${fieldName}`);
  if (el) {
    el.scrollIntoView({ behavior: 'smooth', block: 'center' });
    // Small timeout helps some browsers focus after scroll
    setTimeout(() => el.focus?.(), 50);
  }
};

// Validate subject on blur without auto-scrolling (which blocks other field editing)
const handleSubjectBlur = () => {
  validateField('subject');
};

const submit = async (status = null) => {
  syncBuilderHtml();
  // Identify if this is an explicit "Save Draft" action (via the Save Draft button)
  // vs a "Create Campaign" action (via the primary button) which might default to draft status
  const isExplicitDraftSave = status === 'draft';

  console.log('Form submission started with status:', status);
  console.log('Form data:', JSON.parse(JSON.stringify(form.data())));
  
  // Clear any existing form errors
  form.clearErrors();
  
  // Drop a previous submit's weekday error so validateAllFields() doesn't treat
  // it as still failing; checkRecurringDays() below re-checks it.
  delete clientErrors.value.recurring_days;

  // Validate all fields first
  if (!validateAllFields()) {
    console.log('Validation failed with errors:', clientErrors.value);
    if (isExplicitDraftSave) {
      isDraftSaving.value = false;
    }
    // Summary of every problem, focused, with links to the fields
    showErrorSummary();
    return;
  }

  if (!checkRecurringDays()) {
    if (isExplicitDraftSave) {
      isDraftSaving.value = false;
    }
    return;
  }

  // Scheduling or starting a recurring campaign: warn about builder leftovers
  if (!isExplicitDraftSave && ['scheduled', 'recurring'].includes(form.send_type)
      && !(await confirmIfWarnings(form.html_content, form.send_type === 'recurring' ? 'Start this recurring campaign anyway?' : 'Schedule anyway?'))) {
    return;
  }
  
  // Combine date and time for scheduled sends (construct using local components).
  // For recurring campaigns this is the optional first send.
  if (form.send_type === 'scheduled' || (form.send_type === 'recurring' && form.scheduled_date)) {
    console.log('Processing scheduled campaign with date:', form.scheduled_date, 'time:', form.scheduled_time);
    if (form.scheduled_date && form.scheduled_time) {
      const [y, m, d] = String(form.scheduled_date).split('-').map(Number);
      const [hh, mm] = String(form.scheduled_time).split(':').map(Number);
      const scheduledDateTime = new Date(y, (m || 1) - 1, d || 1, hh || 0, mm || 0, 0, 0);
      console.log('Scheduled datetime (local):', scheduledDateTime);
      
      // Send the local datetime in a format that the backend can interpret correctly
      // Format: YYYY-MM-DD HH:MM:SS (without timezone info, so backend treats it as local)
      const pad2 = (n) => String(n).padStart(2, '0');
      form.scheduled_at = `${y}-${pad2(m)}-${pad2(d)} ${pad2(hh)}:${pad2(mm)}:00`;
      console.log('Local scheduled_at:', form.scheduled_at);
    } else {
      console.error('Missing scheduled date or time');
      form.scheduled_at = null;
    }
  } else {
    form.scheduled_at = null;
  }

  // Ensure html content respects tracking setting at submit time
  if (!form.enable_tracking && form.html_content) {
    form.html_content = stripTrackingFromHtml(form.html_content);
  }

  // Determine the correct status based on send_type if not explicitly provided
  if (!status) {
    if (form.send_type === 'scheduled') {
      status = 'scheduled';
    } else if (form.send_type === 'recurring') {
      status = 'scheduled';
    } else {
      status = 'draft';
    }
  }

  if (isExplicitDraftSave) {
    isDraftSaving.value = true;
  }

  const payload = { ...form.data(), status };
  
  // Pass the explicit draft save flag to the backend to control redirection
  if (isExplicitDraftSave) {
    payload.save_as_draft = true;
  }

  // Include temp_key during creation so backend can move files
  payload.temp_key = tempKey.value;
  // Ensure content is an object (backend expects array/object, not JSON string)
  if (typeof payload.content === 'string') {
    const parsed = safeParseJson(payload.content);
    if (parsed) {
      payload.content = parsed;
    }
  }
  // Ensure recurring_config is an object when recurring
  if (payload.send_type === 'recurring') {
    if (!payload.recurring_config || typeof payload.recurring_config !== 'object') {
      payload.recurring_config = {
        frequency: 'weekly',
        days_of_week: [],
        day_of_month: 1,
        has_end_date: false,
        end_date: '',
        occurrences: null,
      };
    }
  }
  // Only include recurring_config when send_type is recurring
  if (payload.send_type !== 'recurring') {
    delete payload.recurring_config;
  }
  // Only include scheduled_at when scheduled, or for recurring when a first send was picked
  if (payload.send_type === 'scheduled') {
    console.log('Including scheduled_at in payload:', payload.scheduled_at);
  } else if (!(payload.send_type === 'recurring' && payload.scheduled_at)) {
    delete payload.scheduled_at;
  }
  
  // Use transform to ensure JSON payload shape is sent
  form.transform(() => payload).post(route('newsletter.campaigns.store'), {
    preserveState: status === 'draft', // Keep state when saving draft
    only: status === 'draft' ? [] : undefined, // Don't reload props when saving draft
    onSuccess: () => {
      // Clear client errors on success
      clientErrors.value = {};
      unsavedGuard.markSaved();
      if (status === 'draft') isDraftSaving.value = false;
    },
    onError: (errors) => {
      console.error('Error creating campaign:', errors);
      if (status === 'draft') isDraftSaving.value = false;
      // Server-side errors: same summary, focused
      showErrorSummary();
    },
    onFinish: () => {
      // reset transform for other requests
      form.transform((data) => data);
      if (status === 'draft') isDraftSaving.value = false;
    }
  });
};

const saveDraft = () => {
  submit('draft');
};

function safeParseJson(str) {
  if (!str) return null;
  try {
    return JSON.parse(str);
  } catch (e) {
    console.error('Error parsing JSON:', e);
    return null;
  }
}
</script>

<template>
  <Head title="Create Campaign" />
  <AuthenticatedLayout>
    <template #header>
      <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
        <Link :href="route('newsletter.campaigns.index')" class="inline-flex items-center gap-1 text-sm text-gray-600 hover:text-gray-900 dark:text-gray-300 dark:hover:text-white">
          <span aria-hidden="true">←</span> Campaigns
        </Link>
        <h1 class="mt-1 font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">
          New campaign
        </h1>
      </div>
    </template>

    <div class="pt-4 pb-6">
      <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
        <!-- novalidate: the page validates every field itself and shows all errors at once -->
        <form novalidate @submit.prevent="submit()">
          <FormErrorSummary v-if="errorSummaryShown" ref="errorSummaryRef" :errors="summaryErrors" :labels="ERROR_LABELS" :targets="ERROR_TARGETS" :reveal-field="revealErrorField" />
          <!-- Settings: tabs (Details | Audience | Schedule) in one collapsible card -->
          <CampaignSettingsCard
            ref="settingsCardRef"
            :summary="settingsSummary"
            :status="settingsStatus"
            :error-counts="tabErrorCounts"
          >
            <template #details>
                  <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                    <div>
                      <InputLabel for="name" value="Campaign Name" />
                      <TextInput 
                        id="name"
                        :aria-invalid="(form.errors.name || clientErrors.name) ? 'true' : undefined"
                        aria-describedby="name-error"
                        v-model="form.name" 
                        type="text" 
                        name="name"
                        class="mt-1 block w-full" 
                        :class="{ 'border-red-300 focus:border-red-500 focus:ring-red-500': form.errors.name || clientErrors.name }"
                        required 
                        placeholder="Enter campaign name"
                      />
                      <InputError :id="'name-error'" class="mt-2" :message="form.errors.name || clientErrors.name" />
                    </div>
                    <div>
                      <InputLabel for="subject" value="Email Subject" />
                      <TextInput 
                        id="subject"
                        :aria-invalid="(form.errors.subject || clientErrors.subject) ? 'true' : undefined"
                        aria-describedby="subject-error"
                        v-model="form.subject" 
                        type="text" 
                        name="subject"
                        @blur="handleSubjectBlur"
                        class="mt-1 block w-full" 
                        :class="{ 'border-red-300 focus:border-red-500 focus:ring-red-500': form.errors.subject || clientErrors.subject }"
                        required 
                        placeholder="Enter email subject"
                      />
                      <InputError :id="'subject-error'" class="mt-2" :message="form.errors.subject || clientErrors.subject" />
                    </div>
                  </div>
                  <div class="grid grid-cols-1 md:grid-cols-2 gap-6 mt-6">
                    <div>
                      <InputLabel for="from_name" value="From Name" />
                      <TextInput 
                        id="from_name"
                        :aria-invalid="(form.errors.from_name || clientErrors.from_name) ? 'true' : undefined"
                        aria-describedby="from_name-error"
                        v-model="form.from_name" 
                        type="text" 
                        name="from_name"
                        class="mt-1 block w-full" 
                        :class="{ 'border-red-300 focus:border-red-500 focus:ring-red-500': form.errors.from_name || clientErrors.from_name }"
                        required 
                        placeholder="Enter from name"
                      />
                      <InputError :id="'from_name-error'" class="mt-2" :message="form.errors.from_name || clientErrors.from_name" />
                    </div>
                    <div>
                      <InputLabel for="from_email" value="From Email" />
                      <TextInput 
                        id="from_email"
                        :aria-invalid="(form.errors.from_email || clientErrors.from_email) ? 'true' : undefined"
                        aria-describedby="from_email-error"
                        v-model="form.from_email" 
                        type="email" 
                        name="from_email"
                        class="mt-1 block w-full" 
                        :class="{ 'border-red-300 focus:border-red-500 focus:ring-red-500': form.errors.from_email || clientErrors.from_email }"
                        required 
                        placeholder="Enter from email"
                      />
                      <InputError :id="'from_email-error'" class="mt-2" :message="form.errors.from_email || clientErrors.from_email" />
                    </div>
                  </div>
                  <div class="grid grid-cols-1 md:grid-cols-2 gap-6 mt-6">
                    <div>
                      <InputLabel for="preview_text" value="Preview Text" />
                      <TextInput
                        id="preview_text"
                        :aria-invalid="(form.errors.preview_text || clientErrors.preview_text) ? 'true' : undefined"
                        v-model="form.preview_text"
                        type="text"
                        name="preview_text"
                        maxlength="150"
                        class="mt-1 block w-full"
                        :class="{ 'border-red-300 focus:border-red-500 focus:ring-red-500': form.errors.preview_text || clientErrors.preview_text }"
                        placeholder="A short line shown after the subject"
                        aria-describedby="preview_text_help preview_text-error"
                      />
                      <div id="preview_text_help" class="mt-1 flex justify-between gap-3 text-xs text-gray-500 dark:text-gray-400">
                        <span>Optional. Most inboxes show it next to the subject.</span>
                        <span class="tabular-nums">{{ (form.preview_text || '').length }}/150</span>
                      </div>
                      <InputError :id="'preview_text-error'" class="mt-2" :message="form.errors.preview_text || clientErrors.preview_text" />
                    </div>
                    <div>
                      <InputLabel for="reply_to" value="Reply-To Email" />
                      <TextInput
                        id="reply_to"
                        :aria-invalid="(form.errors.reply_to || clientErrors.reply_to) ? 'true' : undefined"
                        v-model="form.reply_to"
                        type="email"
                        name="reply_to"
                        class="mt-1 block w-full"
                        :class="{ 'border-red-300 focus:border-red-500 focus:ring-red-500': form.errors.reply_to || clientErrors.reply_to }"
                        placeholder="Where replies should go"
                        aria-describedby="reply_to_help reply_to-error"
                      />
                      <p id="reply_to_help" class="mt-1 text-xs text-gray-500 dark:text-gray-400">Optional. Replies go here instead of the From email (useful when that's a no-reply address).</p>
                      <InputError :id="'reply_to-error'" class="mt-2" :message="form.errors.reply_to || clientErrors.reply_to" />
                    </div>
                  </div>
            </template>
            <template #audience>
              <RecipientsSelector
                embedded
                :groups="groups"
                :send-to-all="form.send_to_all"
                :selected-group-ids="form.target_groups"
                :estimated-count="recipientCount"
                :loading-estimated="isLoadingRecipients"
                :show-estimate="true"
                :error="form.errors.target_groups || clientErrors.target_groups"
                @update:sendToAll="(v) => {
                  form.clearErrors('target_groups');
                  clientErrors.target_groups = null;
                  form.send_to_all = v;
                }"
                @update:selectedGroupIds="(v) => {
                  form.clearErrors('target_groups');
                  clientErrors.target_groups = null;
                  form.target_groups = v;
                }"
              />
            </template>
            <template #schedule>
              <SendOptions
                embedded
              v-model="form.send_type"
              :scheduled-date="form.scheduled_date"
              :scheduled-time="form.scheduled_time"
              v-model:recurring-config="form.recurring_config"
              :errors="{
                scheduled_date: form.errors.scheduled_date || clientErrors.scheduled_date,
                scheduled_time: form.errors.scheduled_time || clientErrors.scheduled_time,
                recurring: recurringErrors
              }"
              @update:scheduledDate="(v) => {
                form.clearErrors('scheduled_date');
                clientErrors.scheduled_date = null;
                form.scheduled_date = v;
              }"
              @update:scheduledTime="(v) => {
                form.clearErrors('scheduled_time');
                clientErrors.scheduled_time = null;
                form.scheduled_time = v;
              }"
            >
              <TrackingToggle v-model="form.enable_tracking" input-id="enable-tracking" />
            </SendOptions>
            </template>
          </CampaignSettingsCard>

          <!-- Email Content Section - Full Width -->
          <EmailContentSection
            ref="emailBuilderRef"
            :model-value="form.content"
            :templates="templates"
            :initial-html="form.html_content"
            :campaign-id="null"
            :temp-key="tempKey"
            @update:modelValue="form.content = $event"
            @update:html-content="form.html_content = $event"
            @template-selected="handleTemplateSelection"
          />
          <div class="px-6">
            <InputError class="mt-2" :message="form.errors.content || clientErrors.content" />
            <InputError class="mt-2" :message="form.errors.html_content" />
          </div>



          <CampaignActionBar
            :recipient-count="recipientCount"
            :loading-recipients="isLoadingRecipients"
            :send-type="form.send_type"
            :scheduled-date="form.scheduled_date"
            :scheduled-time="form.scheduled_time"
            :recurring-config="form.recurring_config"
            :dirty="unsavedGuard.dirty.value"
            :saved-at="unsavedGuard.savedAt.value"
            :saving="isDraftSaving"
            :submitting="form.processing && !isDraftSaving"
            :validating="isValidating"
            @save="saveDraft"
          />
        </form>
      </div>
    </div>
  </AuthenticatedLayout>
</template>
