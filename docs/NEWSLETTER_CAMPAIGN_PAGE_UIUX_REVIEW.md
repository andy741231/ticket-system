# Campaign Edit Page — UI/UX Review (ui-ux-pro-max v2.15.0)

Page: `/newsletter/campaigns/{id}/edit`. Most findings also apply to Create.

## How this was reviewed

- **Workflow:** the skill's "Review existing UI" route, using the global Windsurf/Devin install, updated from about v2.11 (July) to **v2.15.0** before the review.
- **Searches:** one search per concern, as the skill now requires, across the `ux` and `icons` domains, plus the `vue`, `laravel` and `html-tailwind` stacks.
- **Measurements:** made in a browser on a local copy at 1440×900 and 375×812, in light and dark mode. Contrast was calculated per text element, focus was checked by tabbing through all 73 stops, and a form submission was made to fail on purpose.
- **Design system not adopted:** the skill's suggested design system (violet/cyan palette, serif fonts, newsletter landing-page pattern) suits a public sign-up page, not this internal tool with UH branding. Only its flat-style rules were kept: no gradients or heavy shadows, short colour/opacity transitions, and visible focus.

## Passed

| Check (skill rule) | Result |
|---|---|
| Every control has an accessible name | 0 unnamed controls |
| Form labels, no placeholder-only fields | 0 placeholder-only fields |
| Decorative icons beside text hidden (`aria-hidden`) | 0 exposed |
| Target size (web: at least 24×24px) | 0 too small |
| Dragging has a non-drag alternative | Move up/down buttons and Alt+↑/↓ |
| Focus never *fully* covered by sticky UI (WCAG 2.4.11 AA) | 0 fully covered |
| Confirmation before destructive or irreversible actions | App dialog on send, delete and test |
| Dark mode via the `class` strategy, with a user toggle | Yes |
| No horizontal page scroll at 1440px | Yes |

## Findings (most severe first)

| # | Severity | Finding | Skill rule | Fix |
|---|---|---|---|---|
| 1 | **High** | **Phone (375px): the action bar overflows.** "Send now" is cut off and the page area scrolls sideways. It fits at 390px, which is why the earlier check missed it. | Responsive 375px; Layout | On narrow screens show icon-only Send test and Save draft (with accessible names), keeping the text label on the main button. |
| 2 | **High** | **A failed submit has no error summary, and errors aren't tied to their fields.** Focus does move to the first invalid field (good), but there's no summary, no `aria-invalid`, no `aria-describedby`, and messages aren't announced. | Focusable Error Summary; Error Messages announced | Add an error summary at the top of the form listing each error as a link to its field, and move focus to it after a failed submit. Mark fields `aria-invalid` and link their messages. |
| 3 | Medium | **Low-contrast text** (light mode, which needs 4.5:1): "← Campaigns" 4.39:1, "Audience & schedule" 4.39:1, and the block-list hint "Click to add above the footer…" 2.54:1 (3.04:1 in dark mode). | Color Contrast (4.5:1 normal text) | `text-gray-600` for the first two; `text-gray-500 dark:text-gray-400` for the hint. |
| 4 | Medium | **Two sidebar menu toggles have no visible keyboard focus**: Newsletter and User Management, in `AuthenticatedLayout`. | Focus States / Focus visible | Add `focus-visible:ring-2` to the toggle buttons. |
| 5 | Medium | **Later success messages never auto-close.** `FlashMessages` starts its 5s timer only on mount, so messages from actions on the same page ("Test email sent", "Draft saved") stay until closed. | Toast Notifications (auto-dismiss 3–5s) | Watch the flash props and start a timer for each new message. |
| 6 | Medium | **Reduced motion isn't honoured app-wide.** 96 elements still animate with "reduce motion" on; only a few components check the setting. | Reduced Motion | Add an app-wide `prefers-reduced-motion: reduce` rule in `app.css` that turns transitions and animations off. |
| 7 | Low | **Keyboard focus can sit partly under the sticky action bar**: block-list items and block toolbar buttons when tabbing near the bottom. This is allowed at AA (only full coverage fails) but fails the AAA "fully visible" rule. | Focus Not Obscured (Minimum / Enhanced) | Add `scroll-padding-bottom` equal to the bar height on the page's scroll container. |
| 8 | Low | **Page outline:** the page title is an `<h2>`, and the only `<h1>` comes from the email's own header block in the canvas ("Legacy test"). Screen-reader heading navigation lands on email content first. | Accessibility (heading structure) | Make the page title the `<h1>` (same styling), and mark the canvas as a labelled region ("Email preview"). |

## Not applicable (mobile-app rules)

Safe areas, haptics, Dynamic Type, bottom navigation and 44pt/48dp touch targets apply to native apps. The skill itself scopes these out for desktop web.

## Fix status

Re-measured after the fixes with the same audit (local copy, 1440px and 375px, light and dark).

| # | Status | What changed | Re-measured |
|---|---|---|---|
| 1 | ✅ Fixed | `CampaignActionBar`: on phones, Send test and Save draft are icon-only (named with `aria-label`, at least 40px) | Fits at 375px; no sideways scroll |
| 2 | ✅ Fixed | New `FormErrorSummary`: shown after a failed submit, in-browser or from the server, and focused, with `role="alert"` and links to each field. It hides once everything is fixed and isn't shown while typing. Fields get `aria-invalid` and `aria-describedby` pointing at their message; `InputError` is `aria-live`. Create and Edit. | Summary focused; links move focus to the field; fields marked invalid |
| 3 | ✅ Fixed | "← Campaigns" and "Audience & schedule" use gray-600 (gray-300 in dark mode); the block-list hint uses gray-600 (gray-400 in dark mode) | No failing text left (the "AU" avatar is a false positive: its gradient background can't be measured) |
| 4 | ✅ Fixed | Focus ring on all sidebar menu toggles and, through `NavLink`, on every sidebar link | 73 of 73 keyboard stops show focus |
| 5 | ❌ Withdrawn | The review measured `FlashMessages.vue`, which no page uses. The layout's `vue3-toastify` toasts already close after 4s. No change. | — |
| 6 | ✅ Fixed | App-wide `prefers-reduced-motion: reduce` rule in `app.css` | Longest transition: 300ms normally, 0.01ms with reduce |
| 7 | ✅ Fixed | `scroll-pb-24` on the layout's `<main>` | No focus stop partly hidden by the sticky bar |
| 8 | ✅ Fixed | The page title is the `<h1>`, and the email canvas is a region labelled "Email preview" | First `<h1>` is the campaign name |

> Later change: the action bar is no longer sticky, so finding 7 no longer applies and its `scroll-pb-24` was removed.
> Later change (by request): after a failed submit, focus goes to the first invalid field (opening its settings tab) rather than to the error summary. The summary is still shown at the top, with links to each field.
