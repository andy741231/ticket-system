# Newsletter Email Builder — UI Improvement Plan

Scope: `resources/js/Components/Newsletter/EmailBuilder.vue` and the campaign
Create/Edit pages. Each phase was verified in a browser on a local copy
(Puppeteer checks) plus `composer test` and `vite build`.

## Phase 1 — Fix what's broken ✅ Done

- Dialogs render at page level (`<Teleport to="body">`), with Escape to close and focus kept inside.
- Adding a Footer when one exists selects the existing footer instead of replacing it.
- Divider and Spacer have real edit options (colour, thickness, width, style / height).
- Block controls show on hover, keyboard focus or selection, and sit inside the block on narrow screens.
- Delete shows an Undo notice; Ctrl/Cmd+Z and Shift+Z undo and redo block changes.
- Unsaved-changes warning on Create and Edit (`useUnsavedChangesGuard`).
- The Source dialog title contrast is fixed.

## Phase 2 — Block by block ✅ Done

| Block | Change |
|---|---|
| Block list | Icons, one-line descriptions, grouped into Content / Layout |
| Header | Tabbed dialog, drag-and-drop logo upload, warning on a second header, `{{ current_date }}` subtitle on new headers |
| Heading | Simple form: text, level H1–H3, alignment, colour |
| Text | Clearer Personalize panel, including date tokens |
| Image | Alt text, link, paste URL, alignment, width, drag-and-drop upload |
| Button | Alignment, shape (pill / rounded / square), full width, warning on `#` or empty links |
| Columns | 2 or 3 columns, width ratios, an "Add block" button per column, stack on mobile |
| Table List | An "Add block" button per cell; add and remove rows on the canvas |
| Spacer / Divider | Spacer outlined in the editor only |
| Footer | Warning if the unsubscribe link is missing; `{{ current_year }}` copyright |
| Block Settings | None / S / M / L margin and padding presets plus Custom |

## Phase 3 — Editor-level ✅ Done (except the optional item)

- Drag to reorder by a grip handle; Alt+↑ / Alt+↓ on a focused block.
- Preview renders the full email in a frame, with a Desktop / Mobile (375px) switch so `@media` rules apply.
- The Source editor has syntax highlighting, a Format button, and a line and size count.
- Source → Apply keeps blocks whose HTML was not edited (`blocksFromSource`).
- Date tokens render as real dates on the canvas and in Preview; the stored HTML keeps the tokens.
- **Optional, not started:** replace edit dialogs with a settings panel to the right of the canvas.

## Phase 4 ✅ Done

### App dialog replaces browser alert / confirm / prompt (app-wide)

- `resources/js/Utils/dialog.js` provides `confirmDialog`, `alertDialog`, `promptDialog` (all return Promises) and `toast`. `Components/AppDialogHost.vue` renders them and is mounted next to every page in `app.js`.
- It uses a native `<dialog>` opened with `showModal()`, so it shows above every other modal, including `Modal.vue` and the builder's dialogs. Escape cancels. Destructive confirms start on Cancel and use a red button. Focus returns to where it was.
- All 95 native calls in 34 files are converted. Success-only messages are toasts.
- The one native box left is the browser's own "Leave site?" on tab close or reload. Browsers don't allow a custom one there. In-app navigation away from unsaved changes uses the app dialog.
- Annotation rejection: Cancel in the reason prompt now stops the rejection (it used to reject anyway).
- Imports now use `@/Utils/…` to match the real folder name. `@/utils/…` only worked on case-insensitive disks such as macOS, and would break on a Linux server.

### Source round-trip keeps edited blocks

- The Source dialog marks each block with `<!-- block:ID -->`.
- On Apply:
  - Unchanged blocks are kept as they were.
  - An edited block keeps its type and settings, and the parts its editor controls are read back from the HTML (`readBlockFromHtml`): text, heading level/colour/alignment, button text/link/colours/shape, image src/alt/link, header title/subtitle/logo, footer text/links/copyright, divider and spacer.
  - Inside Columns and Table List, each cell's items are matched the same way.
  - Removing a block's HTML deletes the block; HTML without a marker becomes new blocks.
- The Format button's whitespace is tidied away when settings are read back.

### Block selection

- The hover/selected outline is now drawn inside the block above its content, so the next block (e.g. a red header) can't hide its bottom edge.
- Clicking anywhere outside a block (the empty canvas, around it, or elsewhere on the page) or pressing Escape deselects. Using a block's toolbar doesn't.

## Phase 5 — Settings panel and live preview ✅ Done

- **Panel (screens 1024px and wider):** clicking a block opens its settings in the left sidebar, which widens to 400px and replaces the block list. "← Blocks" or Escape saves and goes back.
  - Covered: Heading, Button, Header, Footer, Divider/Spacer, Columns, Table List, and Block Settings.
  - The panel doesn't trap the keyboard, so the email beside it stays usable.
- **Pop-ups stay for some editors:** the Text editor (the rich-text toolbar needs the room), the Image editor (cropper and upload), Source, Preview and the logo library are always pop-ups. Below 1024px, every editor is a pop-up as before. A single click on a Text or Image block only selects it; Edit, a double-click or Enter opens the editor. (Editing text in place on the canvas was tried and dropped in favour of the pop-up.)
- **Live preview (panel and pop-ups):** changes show on the canvas as you make them.
  - Save keeps the whole edit as one undo step, and Cancel puts the block back.
  - Clicking another block or away from the email saves. Escape saves in the panel and cancels in a pop-up.
  - Undo/redo are disabled while an editor is open.
  - Columns layout is worked out from the block as it was when the editor opened, so switching 3 → 2 → 3 columns never merges content twice.
- **How it's built:**
  - Each editor has a payload function (`headerPayload()`, `buttonEditorData()`, …) that both live preview and Save use.
  - An edit session snapshots the blocks when an editor opens (`startEditSession`, `commitEditSession`, `revertEditSession`).
  - The same editor markup is teleported into the panel, and CSS removes the pop-up overlay (`.builder-panel-target`).
- **Fixed along the way:** the campaign page echoed every builder change back through `v-model`. The builder then rebuilt all its blocks and reset the undo baseline each time, so undo could skip edits. The builder now ignores its own update when it comes back.

## Still open

- **Source edits beyond what a block's editor controls:** e.g. a new inline style on a button wrapper is not kept, because the block is rebuilt from its settings. The block's own text and rich content are kept.

### Other open items

- Directory-group sends create active `Subscriber` rows (review item #8, deliberately deferred).
- Shared-database cleanup: the test user `claude-ui-review`, group 12, subscriber 920, and campaigns 219 and 220.

## Columns and Table List merged

- **One block:** "Columns" is a grid of 1–3 columns and any number of rows. Cells are stored row by row in `data.columns`; `data.cols` and `data.rowCount` give the shape.
  - **Settings:** column widths (equal / wide left / wide right for 2 columns), lines between rows, stack on phones, horizontal and vertical alignment, and the gap between cells.
  - **Canvas, for the selected block:** "+ Add column" (hidden at 3), "Remove column" (its blocks move into the column to the left), "+ Add row" and "Remove row" (asks first if the row has content). Each is its own undoable step, and any open settings save and close first.
- **"Table List" is no longer in the block list.** Add a Columns block and turn on "Lines between rows" for the same look (earlier the list had a "Table List" shortcut that added a 2 × 3 Columns block with lines).
- **Cells are dropzones.** Each cell shows a dashed "Drop a block here" area (a smaller "Add block" once it has content). Drag a block from the block list onto it, or click it (or press Enter) to pick from six tiles shown in its place; Esc or a click elsewhere closes them. Only Heading, Text, Image, Button, Divider and Spacer go into cells; Header, Footer and Columns dragged over a cell are not accepted there. This replaced the "+ Add block" select menu.
- **Moving cell items.** Drag an item in a cell to reorder it, to another cell, into another Columns block, or out between blocks of the email (it becomes its own block). A Heading, Text, Image, Button, Divider or Spacer block of the email can be dragged by its handle into a cell. Text loses its own padding inside a cell and gets it back outside. Each move is one undo step. The item toolbar also has arrows: up/down inside the cell and left/right to the previous/next cell.
- **Old blocks** convert when an email or template loads:
  - Old Columns blocks become 1 row.
  - Old Table List blocks become 2 columns with lines, keeping custom column widths.
  - Their saved HTML is kept until the block is edited, so sent and scheduled emails don't change.
  - When regenerated, empty cells are empty: old Table List HTML put "Cell N" placeholder text into the email.
- **Settings and canvas together:** saving the settings never overwrites blocks added, or grid buttons used, on the canvas meanwhile. The shape is only reapplied when the column or row count was changed in the dialog.

## Images: header background, uploads and cleanup (2026-12-02)

- **Header background image** (Header › Style): upload/drop or paste a URL. Size: Fill header (cover, may crop), Whole image (contain) or Custom width (10–200% of the header). Position: 3×3 grid. Darken image (0–80%; the dark layer always covers the whole header). Header height in px (0 = fit the text) with "Fit to image", which sets the height that shows the image at its own proportions. Rendered as CSS backgrounds with the block's background colour as the fallback, which also fills any gaps; Outlook for Windows shows only the colour.
- **Uploads** (`/api/newsletter/image-upload`, `/api/newsletter/image-delete`, legacy: the editors now use the image library API) require `newsletter.manage`. Only JPG, PNG, GIF and WebP are accepted, the extension comes from the file's contents, and an existing file is never overwritten (`name-2.jpg`, …).
- **Cleanup on save**: the editor no longer deletes files when a block or cell item is deleted. After each campaign save, `CampaignImagePruner` deletes files in `images/newsletters/campaign-{id}` that the saved content no longer uses and that are over an hour old. Undo, duplicates and leaving without saving therefore never break an image, and replaced images don't pile up.
- Unchanged: deleting a campaign removes its folder; duplicating copies it; new-campaign temp folders are purged after 3 days; logos and template-editor uploads (`images/newsletters/`, `…/logos`) are shared and never removed automatically.
