import { confirmDialog } from '@/Utils/dialog';

// Checks a campaign's email HTML for leftovers from the builder before it is sent.
// These are warnings, not errors: the sender can still go ahead.

const IMAGE_PLACEHOLDER = /Image Placeholder \(Click to upload\)/g;
// <a href="#"> - the default button/link target that goes nowhere
const EMPTY_LINK = /<a\b[^>]*\bhref\s*=\s*(["'])#\1/gi;

export function contentWarnings(html) {
  const source = String(html || '');
  const warnings = [];

  const images = (source.match(IMAGE_PLACEHOLDER) || []).length;
  if (images) {
    warnings.push(images === 1
      ? '1 image block has no image. It will be left out of the email.'
      : `${images} image blocks have no image. They will be left out of the email.`);
  }

  const links = (source.match(EMPTY_LINK) || []).length;
  if (links) {
    warnings.push(links === 1
      ? '1 button or link has no destination (its link is "#").'
      : `${links} buttons or links have no destination (their link is "#").`);
  }

  // The mailer links any "Unsubscribe" text, so the word itself is enough
  if (source.trim() && !/unsubscribe/i.test(source)) {
    warnings.push('There is no unsubscribe link. Add a Footer block (it includes one) or restore its links.');
  }

  return warnings;
}

export function recipientsLabel(count) {
  const n = Number(count) || 0;
  return `${n.toLocaleString()} ${n === 1 ? 'recipient' : 'recipients'}`;
}

/**
 * One confirm dialog for an action that sends or schedules email: lists any
 * content warnings above the question. Resolves true to go ahead.
 * Options: confirmText (default "Send"), title.
 */
export function confirmSend(question, html, options = {}) {
  const warnings = contentWarnings(html);
  if (!warnings.length) {
    return confirmDialog(question, { title: options.title || 'Send campaign?', confirmText: options.confirmText || 'Send' });
  }
  return confirmDialog(`• ${warnings.join('\n• ')}\n\n${question}`, {
    title: 'Check before sending',
    confirmText: options.warningConfirmText || 'Send anyway',
    danger: true,
  });
}

/**
 * For actions that already have their own flow (e.g. scheduling from the
 * editor): only asks when there is something to warn about. Resolves true to go ahead.
 */
export async function confirmIfWarnings(html, question = 'Continue anyway?', confirmText = 'Continue anyway') {
  const warnings = contentWarnings(html);
  if (!warnings.length) return true;
  return confirmDialog(`• ${warnings.join('\n• ')}\n\n${question}`, {
    title: 'Check before sending',
    confirmText,
    danger: true,
  });
}
