# Newsletter image library

## Overview

Newsletter images are tracked in a database-backed image library.

- **Files** live on the `public` disk under `storage/app/public/images/newsletters/`. **Metadata, folders and usage** live in MySQL:
  - `newsletter_media_folders`
  - `newsletter_media`
  - `newsletter_media_usages`
  - `newsletter_media_settings`
- **Folders exist only in the database.** Moving an image to another folder or renaming it never changes its file path or URL, so emails that were already sent keep working.
- **New uploads** from the newsletter editors go to `images/newsletters/library/{Y-m}/` through the library API (`/api/newsletter/media`, permission `newsletter.manage`). The default folder is "Uploads".
- **Existing files are registered in place** by `newsletter:media-import`. Nothing moves:
  - `logos/` goes into the "Logos" folder (raster images only; SVG is skipped).
  - Each `campaign-{id}/` gets one folder per campaign, named after the campaign.
  - Loose files directly in `images/newsletters/` go into "Earlier uploads".
- **Other newsletter uploads are registered too:**
  - uploads through `image.upload` into a campaign folder or `logos/`
  - logos uploaded through the Directory org chart (`LogoController`)
  - files moved out of `tmp/` when a new campaign is saved
  - files copied when a campaign is duplicated
- **Edited versions** are separate "derived" files under `library/derived/{parentId}/`. The image block options create them: size, focus, crop, darken. The original file is never changed.
  In the image dialog the preview and cropper share one stage: choose **Crop image** to edit, **Done cropping** to keep the rectangle and return to the preview, or **Remove crop** to clear a saved crop. Crop and appearance edits are available only for library images; pasted external image addresses are inserted unchanged.
- The manage page is **Newsletter > Image library** (`/newsletter/media`).

## Deploy order

```bash
php artisan migrate
php artisan newsletter:media-import
```

Run the import once, right after the migration. It is idempotent, so running it again is safe. It only adds rows for files that are not registered yet.

- **Between the two steps:** the campaign image pruner and the campaign-delete file cleanup delete nothing, because the import marker (`import_completed_at`) is missing.
- **Before the migration runs:** the library tables are missing, so the lookups throw, and those cleanups also delete nothing.

Never run the import against a database you don't mean to change. Use `--dry-run` first to see the plan.

## Commands

| Command | What it does |
|---|---|
| `php artisan newsletter:media-import [--dry-run] [--skip-root]` | Registers existing files in place, sets the import marker, then re-syncs usage. `--dry-run` writes nothing. `--skip-root` leaves loose files in `images/newsletters/` alone. It prints a table (folder, imported, existing, skipped, failed), then the skipped files (SVG, HTML, wrong extension, `tmp/`, `library/` and other directories). If any eligible image fails to register (a database error, for example), it lists the failures, does **not** set the import marker and exits with an error; fix the cause and run it again (it is idempotent). |
| `php artisan newsletter:media-resync` | Rebuilds usage rows from every campaign's and template's content. It is not scheduled; run it after a bulk data change. It never removes "sent" rows. |

## Usage tracking and retention

Usage is derived from each campaign's and template's `content` JSON and `html_content`.

- **Matching is by path** (`/storage/images/newsletters/...`), so the host or app subpath doesn't matter.
- **Derived variants count as usage of their original.**
- **Model hooks keep usage current.** Campaign and Template `saved` hooks sync usage; you don't need explicit calls in controllers.
  - The Campaign hook also marks usage as **sent** when a campaign's status, `sent_at` or `sent_count` shows it has been sent. That includes test sends and delivered recurring occurrences (`newsletter_scheduled_sends`).
  - Deliveries bump `sent_count` with `increment()`, which fires `updated` but not `saved`, so an `updated` hook marks usage sent on the first delivery.
  - Once a campaign has been sent, every sync marks **all** of its existing usage rows sent, not only the images in the current content. Rows that exist at that point come from content saved earlier, which a delivery (such as a recurring occurrence) may have used.
- **Sent usage is kept forever.** Images in an email that was ever sent can never be deleted from the library. This holds even after the campaign is edited, archived or permanently deleted. The library UI shows "Used in an email that was sent".
- **An image can't be deleted from the library when:**
  - any usage row exists;
  - any campaign or template still mentions its path, or one of its variants' paths. This is a content search, which catches content saved before the usage rows existed.
  - The delete fails closed. If the checks can't run, nothing is deleted (HTTP 503).
- **Logos** in `logos/` are also offered by the Directory org chart export; they follow the same delete rules as other images (no extra confirmation). `LogoController` deletes registered logos only after the same checks, and it refuses to rename them. Unregistered logos (SVG, or legacy files whose extension doesn't match their content) can be deleted or renamed only when no campaign or template mentions them (409 otherwise, 503 when the check fails).

## What automatic cleanups skip

**Library files are never deleted automatically.** The only ways a library file is removed:

- a manual delete in the library UI;
- a Directory logo delete of an unused registered logo.

**Cleanups that run on their own:**

- `CampaignImagePruner` runs after each campaign save. It removes old files in `campaign-{id}/` that the campaign no longer uses. It skips every registered path and every file another campaign or template references. It prunes nothing when the import has not completed, when the campaign was ever sent (including a recurring campaign with a delivered occurrence), or when any check fails.
- **Campaign delete hook.** It deletes only the campaign folder's unregistered files that no other campaign or template references. It does nothing when:
  - the import has not completed;
  - the campaign was ever sent;
  - any check fails.

  It removes the folder only when it ends up empty.
- **`ImageUploadController`** (`/api/newsletter/image-upload` and `/api/newsletter/image-delete`, legacy; the editors use the library API now) requires `newsletter.manage`. Upload refuses the `library/` tree, including `//` and case variants (422). Delete refuses:
  - registered files (409);
  - files another newsletter references (409);
  - files in a campaign folder before the import has completed, or when that campaign no longer exists or was ever sent (409);
  - traversal attempts (400).

  It deletes nothing when the checks can't run (503).

## Known gaps

- **The campaign and template web routes have no server-side permission check.** The newsletter group in `routes/web.php` has only `auth,verified`, so the navigation is the only gate. The library API and manage page do require `newsletter.manage`. Sent-usage retention means deleting a sent campaign can no longer free its images.
- **The logo routes (`/api/newsletter/logos`) are open to any signed-in user.** The Directory org chart uses them. They sit under `/api/newsletter`, so a permission gate would be checked in the newsletter team and would lock org chart users out.

## Future work

- **Clean up unused edited versions.** Today derived variants are only deleted together with their original. A manual "clean up unused edited versions" action should be added later. Before deleting each variant, it must check that variant's path with `MediaUsageTracker::findReferences` and check for sent usage on the original.
