// Plain-language descriptions of when a campaign sends (used by the campaign
// action bar). Dates are in the browser's local time, like the form fields.

const DAY_NAMES = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

function localDateTime(date, time) {
  if (!date) return null;
  const [y, m, d] = String(date).split('-').map(Number);
  const [hh, mm] = String(time || '00:00').split(':').map(Number);
  const dt = new Date(y, (m || 1) - 1, d || 1, hh || 0, mm || 0);
  return Number.isNaN(dt.getTime()) ? null : dt;
}

const formatWhen = (dt) => dt.toLocaleString(undefined, { month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit' });

/** e.g. "Weekly on Monday, Thursday" */
export function recurrenceLabel(config) {
  const c = config || {};
  switch (c.frequency) {
    case 'daily': return 'Every day';
    case 'weekly': {
      const days = (c.days_of_week ?? []).map((d) => DAY_NAMES[Number(d)]).filter(Boolean);
      return days.length ? `Weekly on ${days.join(', ')}` : 'Weekly (pick days)';
    }
    case 'monthly': return c.day_of_month ? `Monthly on day ${c.day_of_month}` : 'Monthly';
    case 'quarterly': return 'Every 3 months';
    default: return 'Recurring';
  }
}

/** One line for the action bar: "Sends when you click Send now", "Scheduled for …", "Weekly on Monday · starts …" */
export function scheduleSummary(sendType, date, time, recurringConfig) {
  if (sendType === 'scheduled') {
    const dt = localDateTime(date, time);
    return dt ? `Scheduled for ${formatWhen(dt)}` : 'Scheduled · pick a date and time';
  }
  if (sendType === 'recurring') {
    const dt = localDateTime(date, time);
    return dt ? `${recurrenceLabel(recurringConfig)} · first send ${formatWhen(dt)}` : recurrenceLabel(recurringConfig);
  }
  return 'Sends as soon as you click Send now';
}

/** Label for the main button */
export function primaryActionLabel(sendType) {
  if (sendType === 'scheduled') return 'Schedule';
  if (sendType === 'recurring') return 'Start recurring';
  return 'Send now';
}
