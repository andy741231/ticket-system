import axios from 'axios';

/**
 * Client for the newsletter image library API (/api/newsletter/media/...).
 *
 * Requests go through axios with the defaults from bootstrap.js (session cookie
 * and XSRF-TOKEN cookie), and URLs come from named routes via Ziggy's route().
 *
 *   import { listMedia, uploadMedia, errorMessage } from '@/Utils/mediaLibrary';
 *
 * Every function returns a Promise and throws the axios error on failure; pass
 * it to errorMessage(e) for text a person can read.
 */

export const ALLOWED_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
export const ACCEPT_ATTR = ALLOWED_TYPES.join(',');
export const MAX_UPLOAD_BYTES = 15 * 1024 * 1024;
export const UPLOAD_HINT = 'JPG, PNG, GIF or WebP, up to 15 MB';

/** The 9 focus positions in row order; values match the server's derive `focus`. */
export const FOCUS_GRID = [
  'top-left', 'top', 'top-right',
  'left', 'center', 'right',
  'bottom-left', 'bottom', 'bottom-right',
];

export const FOCUS_LABELS = {
  'top-left': 'Top left',
  top: 'Top',
  'top-right': 'Top right',
  left: 'Left',
  center: 'Center',
  right: 'Right',
  'bottom-left': 'Bottom left',
  bottom: 'Bottom',
  'bottom-right': 'Bottom right',
};

const GENERIC_INVALID = 'The provided data is invalid.';
const LAST_FOLDER_KEY = 'nlMediaLastFolder';

function r(name, params) {
  return params === undefined ? route(name) : route(name, params);
}

// ---------------------------------------------------------------------------
// Folders (cached in module scope, shared by every component on the page)
// ---------------------------------------------------------------------------

let foldersPromise = null;
const folderSubscribers = new Set();

/** Resolves {folders: [{id, name, is_default, image_count}], totals: {all, unused}}. */
export function listFolders({ force = false } = {}) {
  if (!foldersPromise || force) {
    const p = axios.get(r('newsletter.media.folders.index')).then((res) => ({
      folders: Array.isArray(res.data?.folders) ? res.data.folders : [],
      totals: res.data?.totals || { all: 0, unused: 0 },
    }));
    foldersPromise = p;
    // A failed load is not cached, so the next call retries.
    p.catch(() => {
      if (foldersPromise === p) foldersPromise = null;
    });
  }
  return foldersPromise;
}

/** Drops the cached folder list and tells subscribers to reload. */
export function invalidateFolders() {
  foldersPromise = null;
  for (const cb of [...folderSubscribers]) {
    try {
      cb();
    } catch (e) {
      console.error(e);
    }
  }
}

/** Calls cb whenever the folder list or its counts may have changed. Returns an unsubscribe function. */
export function onFoldersChanged(cb) {
  folderSubscribers.add(cb);
  return () => folderSubscribers.delete(cb);
}

export async function createFolder(name) {
  const res = await axios.post(r('newsletter.media.folders.store'), { name });
  invalidateFolders();
  return res.data.folder;
}

export async function renameFolder(id, name) {
  const res = await axios.put(r('newsletter.media.folders.update', id), { name });
  invalidateFolders();
  return res.data.folder;
}

/** Deletes a folder; its images move to the default folder. Resolves {moved}. */
export async function deleteFolder(id) {
  const res = await axios.delete(r('newsletter.media.folders.destroy', id));
  invalidateFolders();
  return res.data;
}

// ---------------------------------------------------------------------------
// Media
// ---------------------------------------------------------------------------

/** Resolves the Laravel paginator JSON: {data: [media...], current_page, last_page, total, ...}. */
export async function listMedia({ folderId = null, q = '', unused = false, page = 1, perPage = 60 } = {}) {
  const params = { page, per_page: perPage };
  if (folderId !== null && folderId !== undefined) params.folder_id = folderId;
  if (q && String(q).trim()) params.q = String(q).trim();
  if (unused) params.unused = 1;
  const res = await axios.get(r('newsletter.media.index'), { params });
  return res.data;
}

/** Throws an Error with a readable message when the file can't be uploaded. */
export function checkUploadFile(file) {
  if (!file || !ALLOWED_TYPES.includes(file.type)) {
    throw new Error('Use a JPG, PNG, GIF or WebP image.');
  }
  if (file.size > MAX_UPLOAD_BYTES) {
    throw new Error('That image is over 15 MB.');
  }
}

/**
 * Uploads one image into the library. Resolves the media item.
 * onProgress receives a number from 0 to 100.
 */
export async function uploadMedia(file, { folderId = null, name = null, onProgress = null } = {}) {
  checkUploadFile(file);

  const form = new FormData();
  form.append('file', file);
  if (folderId !== null && folderId !== undefined) form.append('folder_id', String(folderId));
  if (name) form.append('name', name);

  try {
    const res = await axios.post(r('newsletter.media.store'), form, {
      onUploadProgress: (ev) => {
        if (typeof onProgress === 'function' && ev.total) {
          onProgress(Math.min(100, Math.round((ev.loaded / ev.total) * 100)));
        }
      },
    });
    const media = res.data.media;
    // The server puts uploads for a folder that no longer exists into the
    // default folder; remember where it actually landed.
    if (media && media.folder_id !== folderId) {
      setLastFolderId(media.folder_id ?? null);
    }
    return media;
  } finally {
    // Counts change after every upload (and after a failed one we may be stale too).
    invalidateFolders();
  }
}

/** Resolves {media, usages: [...], variants_count}. */
export async function getMedia(id) {
  const res = await axios.get(r('newsletter.media.show', id));
  return res.data;
}

/** Renames and/or moves an image. Pass folderId null for the default folder; omit it to leave the folder. */
export async function updateMedia(id, { name, folderId } = {}) {
  const body = {};
  if (name !== undefined) body.name = name;
  if (folderId !== undefined) body.folder_id = folderId;
  const res = await axios.patch(r('newsletter.media.update', id), body);
  if (folderId !== undefined) invalidateFolders();
  return res.data.media;
}

/**
 * Deletes an image and its edited versions. A 409 (in use) is rethrown; read
 * e.response.data ({message, usages?}), also available as e.data.
 */
export async function deleteMedia(id) {
  try {
    const res = await axios.delete(r('newsletter.media.destroy', id));
    invalidateFolders();
    return res.data;
  } catch (e) {
    if (e && e.response) e.data = e.response.data;
    throw e;
  }
}

/**
 * Makes (or reuses) an edited version of a library image.
 * settings: {mode, display_width, height?, focus?, darken?, crop?}
 * Resolves {id, url, path, width, height, derived, parent_id, display_width}.
 */
export async function deriveMedia(id, settings = {}) {
  const body = {};
  for (const [k, v] of Object.entries(settings || {})) {
    if (v !== undefined) body[k] = v;
  }
  const res = await axios.post(r('newsletter.media.derive', id), body);
  return res.data;
}

function originOf(url) {
  try {
    return new URL(url, window.location.href).origin;
  } catch {
    return null;
  }
}

function isRelativeUrl(url) {
  return !/^[a-z][a-z0-9+.-]*:/i.test(url) && !url.startsWith('//');
}

/**
 * Finds the library image behind an image URL (the original or one of its
 * edited versions). Resolves {media, settings}; both null when the URL is not
 * a library file on this site. Foreign URLs never reach the server.
 */
export async function resolveMediaByUrl(url) {
  const none = { media: null, settings: null };
  if (!url || typeof url !== 'string' || !url.includes('/storage/images/newsletters/')) return none;

  if (!isRelativeUrl(url)) {
    const origin = originOf(url);
    const allowed = new Set([window.location.origin]);
    try {
      if (typeof window.asset === 'function') {
        const assetOrigin = originOf(window.asset(''));
        if (assetOrigin) allowed.add(assetOrigin);
      }
    } catch {
      // ignore
    }
    if (!origin || !allowed.has(origin)) return none;
  }

  const res = await axios.post(r('newsletter.media.resolve'), { url });
  return { media: res.data?.media ?? null, settings: res.data?.settings ?? null };
}

/**
 * Same-origin URL for showing a library file in the editor (previews, the
 * cropper). Accepts a media item or a disk path. Works under a subpath.
 */
export function mediaPreviewUrl(mediaOrPath) {
  const path = typeof mediaOrPath === 'string' ? mediaOrPath : mediaOrPath?.path;
  if (!path) return '';
  const encoded = String(path).split('/').map(encodeURIComponent).join('/');
  const rel = 'storage/' + encoded;
  return typeof window.asset === 'function' ? window.asset(rel) : '/' + rel;
}

/**
 * A CSS url(...) value that is safe to put inside a style attribute or property.
 * Only the characters that could end or break url("...") are percent-encoded
 * (quotes, parentheses, backslash, whitespace, control characters). Existing
 * %XX escapes are left alone: encodeURI would turn %20 into %2520 and the
 * browser would request a file that doesn't exist.
 */
export function cssUrl(u) {
  const escaped = String(u ?? '').replace(
    /["'()\\\s\u0000-\u001f\u007f]/g,
    (c) => (c.charCodeAt(0) < 128 ? '%' + c.charCodeAt(0).toString(16).toUpperCase().padStart(2, '0') : encodeURIComponent(c)),
  );
  return `url("${escaped}")`;
}

// ---------------------------------------------------------------------------
// Remembered upload folder
// ---------------------------------------------------------------------------

export function getLastFolderId() {
  try {
    const v = window.localStorage.getItem(LAST_FOLDER_KEY);
    if (v === null || v === '') return null;
    const n = parseInt(v, 10);
    return Number.isFinite(n) && n > 0 ? n : null;
  } catch {
    return null;
  }
}

export function setLastFolderId(id) {
  try {
    if (id === null || id === undefined || id === '') {
      window.localStorage.removeItem(LAST_FOLDER_KEY);
    } else {
      window.localStorage.setItem(LAST_FOLDER_KEY, String(id));
    }
  } catch {
    // Storage blocked (private mode, policy): the default folder is used.
  }
}

// ---------------------------------------------------------------------------
// Errors
// ---------------------------------------------------------------------------

/** A readable message for a failed request or a thrown Error. */
export function errorMessage(e) {
  const d = e?.response?.data;
  if (d && typeof d === 'object') {
    if (d.message && d.message !== GENERIC_INVALID) return String(d.message);
    for (const bag of [d.errors, d.details]) {
      if (bag && typeof bag === 'object') {
        const first = Object.values(bag).flat()[0];
        if (first) return String(first);
      }
    }
  }
  if (e?.message) return String(e.message);
  return 'Something went wrong. Try again.';
}

// ---------------------------------------------------------------------------
// Open library modals (only the topmost handles Escape and Tab)
// ---------------------------------------------------------------------------

const onLibraryKeydownStack = [];

export function pushLibraryModal(token) {
  removeLibraryModal(token);
  onLibraryKeydownStack.push(token);
}

export function removeLibraryModal(token) {
  const i = onLibraryKeydownStack.indexOf(token);
  if (i !== -1) onLibraryKeydownStack.splice(i, 1);
}

export function isTopLibraryModal(token) {
  return onLibraryKeydownStack.length > 0 && onLibraryKeydownStack[onLibraryKeydownStack.length - 1] === token;
}
