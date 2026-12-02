# Campaign Edit Page — Layout Improvement Plan

Page: `/newsletter/campaigns/{id}/edit` (`resources/js/Pages/Newsletter/Campaigns/Edit.vue`).
Most points also apply to the Create page (`Create.vue`), which shares the same layout.

Reviewed in a browser at 1440×900, 1280×800 and 390×844 (phone), in light and dark mode, on a local copy with a draft campaign. The code is the same as on the live server.

## What I found

| # | Area | Problem |
|---|------|---------|
| 1 | Page header | Only "Edit Campaign: *name*". There's no status (draft / scheduled / active), no link back to Campaigns, and about 90px of empty space before the first card. |
| 2 | Missing fields | **Preview text** (the line inboxes show after the subject) and **Reply-to** are in the form data and validated, but neither page has an input for them. They can only be set from a template. |
| 3 | Recipients card | With "Send to all" ticked, the card stretches to the height of Send Options beside it, so about half of it is empty. |
| 4 | Email Content | The builder is fixed to the full window height (`md:h-screen`) inside a page that scrolls too, so there are two scroll areas. At 1440×900 the builder toolbar (Source, Preview, undo) scrolls off while you work in the block list, and the canvas leaves a large empty area below short emails. |
| 5 | Email Content | Two titles say the same thing: the card's "Email Content / Design your email using the visual editor below" and the toolbar's "Email Builder". |
| 6 | Action bar | It's sticky and 70px tall, covers the bottom of whatever card is behind it, and still has a gradient background. |
| 7 | Action bar | **Send Draft** is a bright gold button on its own on the far left, so it competes with Send Campaign. The label doesn't say what it does: it emails the **saved** version (unsaved edits are left out) to **all of the campaign's recipients** and keeps the campaign a draft. Only the confirmation dialog explains this. |
| 8 | Action bar | The main button reads "Schedule Campaign" for recurring campaigns too; "Start recurring" would be accurate. |
| 9 | Phone | The action bar wraps to two rows (about 150px of an 844px screen). The builder toolbar is cut off (Redo is off-screen). |
| 10 | Dark mode | The "Estimated recipients" box is teal with a yellow icon in dark mode but pale yellow in light mode. |
| 11 | Page order | Details → Recipients + Send options → Email Content → actions. The longest task (the email) sits between the audience and the Send button, so you scroll past the content to check who it goes to. "Scheduled Deliveries" (scheduled campaigns) appears below the action bar. |

## Plan

### Phase A — Quick fixes ✅ Done

1. **Header:** add a "← Campaigns" link, a status badge, and "Last saved …" after a save, and tighten the spacing above the first card. (#1)
2. **Missing fields:** add Preview text (with a character count, 150 max) and Reply-to to Campaign Details, on both Create and Edit. (#2)
3. **Recipients card:** stop it stretching to match Send Options (`items-start`). (#3)
4. **Duplicate titles:** remove the "Email Content" card title, or the toolbar's "Email Builder" label. (#5)
5. **Action bar:** solid background instead of the gradient, slightly shorter, with page padding so it never covers the last card. (#6)
6. **Main button label:** "Send now", "Schedule" or "Start recurring", matching the send option. (#8)
7. **Estimated recipients box:** the same neutral style in light and dark mode. (#10)
8. **Phone:** the action bar on one row (icon plus short label), and the builder toolbar wraps instead of being cut off. (#9)

### Phase B — Make sending clear ✅ Done

1. **Send Draft → "Send test…".** Opens a small dialog to send the current version to one or more addresses, pre-filled with yours. Save first automatically, so the test matches what's on screen. This needs a small backend change: the send-draft endpoint would accept a list of addresses.
2. **Move it** next to Save Draft as a secondary (outline) button, so the only filled button is the real send.
3. **Status in the action bar:** "3 recipients · Sends now" (or "Scheduled for Dec 5, 9:00 AM", or "Every Monday"), plus "Unsaved changes" or "Saved". You can see who it goes to and when without scrolling up.

### Phase C — Restructure the page ✅ Done (single page, reordered)

1. **New order:** Details → **Email** → **Audience & schedule** → Review. Settings you check just before sending end up next to the Send button. The Phase B status line makes this safe, because the audience summary is always visible.
2. **Builder height:** size the builder to the space left in the window (window minus page header and action bar), with its toolbar always visible. This gives one scroll area per region, no empty canvas, and no hidden toolbar. (#4)
3. **Scheduled Deliveries:** move into its own tab or card above the action bar on scheduled or active campaigns, rather than below it. (#11)

Alternative to C1, if you'd rather: split the page into tabs (**Email** | **Settings** | **Deliveries**), with the action bar shared by all three. This works better on phones, but key settings are a tab away.

## Decisions (made)

1. **Send Draft:** replaced by **Send test…**. It saves first, then emails the saved version to up to 10 addresses you enter (pre-filled with yours).
   - The subject is marked `[Test]`.
   - Tracking is off, and no Subscriber rows are created.
   - It never goes to the campaign's recipients.
   - Endpoint: `POST /newsletter/campaigns/{id}/send-draft` with `emails[]`.
2. **Page structure:** one page, reordered as Details → Email → Audience & schedule → Scheduled Deliveries (scheduled campaigns) → action bar.
3. **Preview text and Reply-to:** on both Create and Edit, and now used in the sent email.
   - Reply-to becomes the `Reply-To` header when it differs from the From address.
   - Preview text is a hidden block at the top of the body (`NewsletterHtmlFormatter::insertPreheader`).

## Also fixed while doing this

- **Save draft left the page:** on the Edit page, Save draft took you to the campaign's summary page, because it never sent `save_as_draft`. It now stays on the page.
- **Block toolbar:** it now shows only for the selected (or keyboard-focused) block, not on hover.
- **Group search box:** it was bright white in dark mode.

## Follow-up: settings in tabs, panel buttons

- **Settings card (replaces Phase C's section order):** Campaign Details, Recipients and Send Options now sit in one `CampaignSettingsCard` above the email, with tabs **Details | Audience | Schedule**.
  - Follows the WAI-ARIA tabs pattern: arrow keys, Home and End; one tab in the Tab order.
  - Each tab shows a status ("Audience 3", "Schedule Now") or a red error count.
  - The card collapses to a one-line summary ("Name · From … · N recipients · when"). The collapsed state is remembered per browser, and `?tab=` opens a given tab.
  - A failed submit expands the card and opens the tab with the first problem. Error-summary links switch tabs before moving focus to the field.
  - Recipients and Send Options take an `embedded` prop to drop their card frame inside a tab.
- **Panel buttons under the sticky bar:**
  - The builder's height is `calc(100vh - 11rem)`, which fits between the app header and the action bar.
  - Opening a block's settings scrolls the builder fully into view when needed.
  - The panel editor's Cancel / Save row is **not** sticky (by request); in long editors it's at the end of the panel's own scroll.
  - Checked across 10 editors at 1440×900, 1280×720 and 1920×1080: always visible and clickable.

- **Action bar not sticky (by request):** the Send now / Save draft bar is now a normal bar at the end of the page. The builder's height is `calc(100vh - 7rem)`, the `scroll-pb-24` on the layout's `<main>` (added for the sticky bar) is gone, and the builder still scrolls into view when a block's settings open.
- **Settings collapsed by default (by request):**
  - Campaign settings start collapsed on every load, on Create and Edit; it no longer remembers the last choice. A `?tab=` link still opens it.
  - A failed submit (Send / Schedule / Save draft, or the recurring "pick a weekday" check) expands it, opens the tab holding the first problem in form order, and puts the cursor in that field.
  - The error summary stays at the top as a list, but no longer takes focus.
- **Email width 640px plus the Outlook fix:**
  - `EMAIL_WIDTH = 640` in `EmailBuilder.vue` drives the container, the Outlook table, image resizing and the "stack on mobile" breakpoint. The editor canvas shows the email at its real 640px.
  - Outlook for Windows ignores `max-width`, so the email is also wrapped in a fixed 640px `<table>` inside `<!--[if mso]>` comments, which only Outlook reads.
  - A unit test checks that the wrapper survives CSS inlining, and a real test send was checked to contain it.
  - Existing campaigns keep their saved 600px HTML until they're edited and saved again.
- **Email width 700px, left panel as a drawer:**
  - `EMAIL_WIDTH = 700`; the editor canvas is 760px (email plus toolbar gutter).
  - The builder's left column (block list or a block's settings) sits beside the canvas only when it fits next to the full-width email. Otherwise it becomes a drawer fixed to the window's left edge, over the app navigation, so the email keeps 700px and stays visible:
    - **Block list:** a drawer below a window width of about 1464px, opened from a "Blocks" button in the builder toolbar. Esc, ×, clicking outside it, or adding a block closes it, and focus returns to the button.
    - **Block settings:** always a drawer, since the page is capped at 1280px.
  - The drawer is teleported to `<body>` because the layout's content wrapper (`z-10`) is a lower stacking context than the app navigation (`z-30`).
  - Checked at 1366×768, 1440×900 (MacBook) and 1920×1080 (external monitor).
