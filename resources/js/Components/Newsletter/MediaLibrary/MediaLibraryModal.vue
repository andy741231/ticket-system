<script>
let instanceCounter = 0;
</script>

<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { confirmDialog, dialogState, promptDialog, toast } from '@/Utils/dialog';
import MediaFolderSelect from '@/Components/Newsletter/MediaLibrary/MediaFolderSelect.vue';
import {
  ACCEPT_ATTR,
  UPLOAD_HINT,
  createFolder,
  deleteFolder,
  deleteMedia,
  errorMessage,
  getLastFolderId,
  getMedia,
  isTopLibraryModal,
  listFolders,
  listMedia,
  mediaPreviewUrl,
  onFoldersChanged,
  pushLibraryModal,
  removeLibraryModal,
  renameFolder,
  updateMedia,
  uploadMedia,
} from '@/Utils/mediaLibrary';

const props = defineProps({
  open: { type: Boolean, default: false },
  mode: {
    type: String,
    default: 'pick',
    validator: (v) => ['pick', 'manage'].includes(v),
  },
  title: { type: String, default: 'Image library' },
  initialFolderId: { type: Number, default: null },
  inline: { type: Boolean, default: false },
});

const emit = defineEmits(['close', 'select']);

const uid = `nl-media-${++instanceCounter}`;
const token = {};
const PER_PAGE = 60;

const isPick = computed(() => props.mode === 'pick');
const active = computed(() => props.inline || props.open);

// ---------------------------------------------------------------- folders
const folders = ref([]);
const totals = ref({ all: 0, unused: 0 });
const foldersLoading = ref(false);
const foldersError = ref('');

const activeFolderId = ref(null); // null = all images
const unusedOnly = ref(false);

const folderById = (id) => folders.value.find((f) => f.id === id) || null;
const defaultFolder = computed(() => folders.value.find((f) => f.is_default) || null);
const activeFolder = computed(() => (activeFolderId.value === null ? null : folderById(activeFolderId.value)));

let folderSeq = 0;
async function loadFolders(force = false) {
  const seq = ++folderSeq;
  foldersLoading.value = true;
  try {
    const res = await listFolders({ force });
    if (seq !== folderSeq) return;
    folders.value = res.folders;
    totals.value = res.totals;
    foldersError.value = '';
    if (activeFolderId.value !== null && !folderById(activeFolderId.value)) {
      activeFolderId.value = null;
    }
  } catch (e) {
    if (seq !== folderSeq) return;
    foldersError.value = errorMessage(e);
  } finally {
    if (seq === folderSeq) foldersLoading.value = false;
  }
}

function chooseFolder(id) {
  if (activeFolderId.value === id) return;
  activeFolderId.value = id;
}

function toggleUnused() {
  unusedOnly.value = !unusedOnly.value;
}

async function newFolder() {
  const name = await promptDialog('Folder name', { title: 'New folder', confirmText: 'Create', required: true });
  if (name === null) return;
  const trimmed = String(name).trim();
  if (!trimmed) return;
  try {
    const folder = await createFolder(trimmed);
    toast(`Folder "${folder.name}" created`);
    activeFolderId.value = folder.id;
  } catch (e) {
    toast(errorMessage(e), { variant: 'error' });
  }
}

async function renameFolderPrompt(folder) {
  const name = await promptDialog('Folder name', {
    title: 'Rename folder',
    defaultValue: folder.name,
    confirmText: 'Rename',
    required: true,
  });
  if (name === null) return;
  const trimmed = String(name).trim();
  if (!trimmed || trimmed === folder.name) return;
  try {
    await renameFolder(folder.id, trimmed);
    toast('Folder renamed');
  } catch (e) {
    toast(errorMessage(e), { variant: 'error' });
  }
}

async function deleteFolderConfirm(folder) {
  const n = folder.image_count || 0;
  const target = defaultFolder.value?.name || 'Uploads';
  const ok = await confirmDialog(
    `Delete folder "${folder.name}"? Its ${n} image${n === 1 ? '' : 's'} move to ${target}. No images are deleted.`,
    { title: 'Delete folder', danger: true, confirmText: 'Delete folder' }
  );
  if (!ok) return;
  try {
    await deleteFolder(folder.id);
    toast('Folder deleted');
    // Its row (and the focused delete button) goes away: keep keyboard users in the folder list
    nextTick(() => allImagesBtn.value?.focus());
    if (activeFolderId.value === folder.id) activeFolderId.value = null;
    if (selected.value && selected.value.folder_id === folder.id) refreshSelected();
    else reloadItems();
  } catch (e) {
    toast(errorMessage(e), { variant: 'error' });
  }
}

// ---------------------------------------------------------------- items
const items = ref([]);
const page = ref(0);
const lastPage = ref(0);
const totalItems = ref(0);
const itemsLoading = ref(false);
const loadingMore = ref(false);
const itemsError = ref('');
const search = ref('');
const searchQuery = ref('');

// Screen-reader announcement of result counts after a search, filter or folder
// change (the visible count is plain text). Always rendered; only the text changes.
const liveMessage = ref('');
function announce(text) {
  liveMessage.value = '';
  nextTick(() => {
    liveMessage.value = text;
  });
}

let itemsSeq = 0;
let lastLoad = Promise.resolve();
function loadItems(opts = {}) {
  lastLoad = fetchItems(opts);
  return lastLoad;
}
async function fetchItems({ append = false, announce: say = false } = {}) {
  const seq = ++itemsSeq;
  const nextPage = append ? page.value + 1 : 1;
  if (append) loadingMore.value = true;
  else itemsLoading.value = true;
  try {
    const res = await listMedia({
      folderId: activeFolderId.value,
      q: searchQuery.value,
      unused: unusedOnly.value,
      page: nextPage,
      perPage: PER_PAGE,
    });
    if (seq !== itemsSeq) return;
    const data = Array.isArray(res?.data) ? res.data : [];
    if (append) {
      const seen = new Set(items.value.map((i) => i.id));
      const before = items.value.length;
      const added = data.filter((i) => !seen.has(i.id));
      items.value = items.value.concat(added);
      if (say) announce(`${added.length} more ${added.length === 1 ? 'image' : 'images'} loaded`);
      // The last page removes the focused 'Load more' button: move focus to the
      // first new tile instead of letting it fall to <body>
      nextTick(() => {
        const ae = document.activeElement;
        if (!ae || ae === document.body || !document.contains(ae)) focusTile(added.length ? before : items.value.length - 1);
      });
    } else {
      items.value = data;
      rovingIndex.value = 0;
    }
    page.value = res?.current_page ?? nextPage;
    lastPage.value = res?.last_page ?? nextPage;
    totalItems.value = res?.total ?? items.value.length;
    itemsError.value = '';
    if (say && !append) {
      const n = totalItems.value;
      announce(n ? `${n} ${n === 1 ? 'image' : 'images'}` : (searchQuery.value || unusedOnly.value ? 'No images match.' : 'No images in this folder.'));
    }
  } catch (e) {
    if (seq !== itemsSeq) return;
    if (append) toast(errorMessage(e), { variant: 'error' });
    else itemsError.value = errorMessage(e); // shown with role=alert
  } finally {
    if (seq === itemsSeq) {
      itemsLoading.value = false;
      loadingMore.value = false;
    }
  }
}

function reloadItems() {
  return loadItems();
}

const hasMore = computed(() => page.value > 0 && page.value < lastPage.value);

let searchTimer = null;
watch(search, (v) => {
  clearTimeout(searchTimer);
  searchTimer = setTimeout(() => {
    searchQuery.value = v;
  }, 250);
});

watch([activeFolderId, unusedOnly, searchQuery], () => {
  if (active.value) loadItems({ announce: true });
});

function replaceItem(media) {
  const i = items.value.findIndex((x) => x.id === media.id);
  if (i !== -1) items.value.splice(i, 1, media);
}

function removeItem(id) {
  const i = items.value.findIndex((x) => x.id === id);
  if (i !== -1) items.value.splice(i, 1);
}

// ---------------------------------------------------------------- selection / detail
const selected = ref(null);
const usages = ref([]);
const variantsCount = ref(0);
const detailLoading = ref(false);
const detailError = ref('');
const editName = ref('');
const savingName = ref(false);
const moving = ref(false);
const deleting = ref(false);

const selectedId = computed(() => selected.value?.id ?? null);

let detailSeq = 0;
async function loadDetail(id) {
  const seq = ++detailSeq;
  detailLoading.value = true;
  detailError.value = '';
  try {
    const res = await getMedia(id);
    if (seq !== detailSeq) return;
    if (res?.media) {
      selected.value = res.media;
      editName.value = res.media.name;
      replaceItem(res.media);
    }
    usages.value = Array.isArray(res?.usages) ? res.usages : [];
    variantsCount.value = res?.variants_count ?? 0;
  } catch (e) {
    if (seq !== detailSeq) return;
    if (e?.response?.status === 404) {
      removeItem(id);
      clearSelection();
      toast('That image is no longer in the library.', { variant: 'error' });
      return;
    }
    detailError.value = errorMessage(e);
  } finally {
    if (seq === detailSeq) detailLoading.value = false;
  }
}

function selectItem(item) {
  if (selected.value?.id === item.id) return;
  selected.value = item;
  editName.value = item.name;
  usages.value = [];
  variantsCount.value = 0;
  loadDetail(item.id);
}

function clearSelection() {
  detailSeq++;
  selected.value = null;
  usages.value = [];
  variantsCount.value = 0;
  detailError.value = '';
  detailLoading.value = false;
}

function refreshSelected() {
  if (selected.value) loadDetail(selected.value.id);
}

// Below lg the panes stack, and the details sit under the whole grid
function isStacked() {
  try {
    return !window.matchMedia('(min-width: 1024px)').matches;
  } catch {
    return false;
  }
}

function revealDetails() {
  if (!isStacked()) return;
  nextTick(() => asideEl.value?.scrollIntoView({ block: 'start' }));
}

function backToTiles() {
  const idx = items.value.findIndex((x) => x.id === selected.value?.id);
  focusTile(idx === -1 ? rovingIndex.value : idx, { scroll: true });
}

function onTileClick(item, index, event) {
  rovingIndex.value = index;
  const wasSelected = selected.value?.id === item.id;
  selectItem(item);
  if (!wasSelected) revealDetails();
  // Enter/Space on the already selected tile uses it (keyboard clicks have detail 0)
  if (isPick.value && wasSelected && event && event.detail === 0) {
    useSelected();
  }
}

function onTileDblClick(item) {
  if (!isPick.value) return;
  selectItem(item);
  emit('select', item);
}

function useSelected() {
  if (!selected.value) return;
  emit('select', selected.value);
}

async function saveName() {
  if (!selected.value) return;
  const name = editName.value.trim();
  if (!name) {
    toast('Enter a name.', { variant: 'error' });
    return;
  }
  if (name === selected.value.name) return;
  savingName.value = true;
  try {
    const media = await updateMedia(selected.value.id, { name });
    selected.value = media;
    editName.value = media.name;
    replaceItem(media);
    toast('Name saved');
  } catch (e) {
    toast(errorMessage(e), { variant: 'error' });
  } finally {
    savingName.value = false;
  }
}

async function moveSelected(event) {
  if (!selected.value) return;
  const raw = event.target.value;
  const folderId = raw === '' ? null : parseInt(raw, 10);
  if (folderId === selected.value.folder_id) return;
  moving.value = true;
  try {
    const media = await updateMedia(selected.value.id, { folderId });
    selected.value = media;
    if (activeFolderId.value !== null && media.folder_id !== activeFolderId.value) {
      removeItem(media.id);
    } else {
      replaceItem(media);
    }
    toast(`Moved to ${folderById(media.folder_id)?.name || 'folder'}`);
  } catch (e) {
    event.target.value = selected.value.folder_id ?? '';
    toast(errorMessage(e), { variant: 'error' });
  } finally {
    moving.value = false;
  }
}

async function copyUrl() {
  if (!selected.value) return;
  try {
    await navigator.clipboard.writeText(selected.value.url);
    toast('URL copied');
  } catch {
    toast("Couldn't copy the URL. Select it and copy it instead.", { variant: 'error' });
  }
}

async function deleteSelected() {
  const media = selected.value;
  if (!media || deleting.value) return;
  if (!media.can_delete) return;
  const message = `Delete "${media.name}"? This can't be undone.`;
  const ok = await confirmDialog(message, { title: 'Delete image', danger: true, confirmText: 'Delete' });
  if (!ok) return;
  deleting.value = true;
  try {
    await deleteMedia(media.id);
    const idx = items.value.findIndex((x) => x.id === media.id);
    removeItem(media.id);
    if (selected.value?.id === media.id) clearSelection();
    toast('Image deleted');
    // The details (and the focused Delete button) are gone: focus the next tile,
    // or the search box when the grid is empty
    nextTick(() => {
      if (items.value.length) focusTile(Math.min(Math.max(idx, 0), items.value.length - 1), { scroll: true });
      else searchInput.value?.focus();
    });
  } catch (e) {
    toast(errorMessage(e), { variant: 'error' });
    if (e?.response?.status === 409 || e?.response?.status === 503) refreshSelected();
  } finally {
    deleting.value = false;
  }
}

// ---------------------------------------------------------------- uploads
const uploadFolderId = ref(null);
const uploads = ref([]);
const dragOver = ref(false);
const fileInput = ref(null);
let uploadSeq = 0;

function defaultUploadFolder() {
  return activeFolderId.value ?? getLastFolderId();
}

watch(activeFolderId, () => {
  uploadFolderId.value = defaultUploadFolder();
});

function openFilePicker() {
  fileInput.value?.click();
}

function onFileInput(e) {
  const files = Array.from(e.target.files || []);
  e.target.value = '';
  uploadFiles(files);
}

function hasFiles(e) {
  return Array.from(e.dataTransfer?.types || []).includes('Files');
}

let dragDepth = 0;
function onDragEnter(e) {
  if (!hasFiles(e)) return;
  e.preventDefault();
  dragDepth++;
  dragOver.value = true;
}
function onDragOver(e) {
  if (!hasFiles(e)) return;
  e.preventDefault();
  if (e.dataTransfer) e.dataTransfer.dropEffect = 'copy';
}
function onDragLeave(e) {
  if (!hasFiles(e)) return;
  dragDepth = Math.max(0, dragDepth - 1);
  if (dragDepth === 0) dragOver.value = false;
}
function onDrop(e) {
  if (!hasFiles(e)) return;
  e.preventDefault();
  e.stopPropagation();
  dragDepth = 0;
  dragOver.value = false;
  uploadFiles(Array.from(e.dataTransfer.files || []));
}

async function uploadFiles(files) {
  if (!files.length) return;
  const created = [];
  const entries = files.map((file) => ({ id: ++uploadSeq, name: file.name, progress: 0, status: 'queued', error: '' }));
  uploads.value = uploads.value.concat(entries);

  for (let i = 0; i < files.length; i++) {
    const entry = uploads.value.find((u) => u.id === entries[i].id);
    if (!entry) continue;
    entry.status = 'uploading';
    try {
      const media = await uploadMedia(files[i], {
        folderId: uploadFolderId.value,
        onProgress: (p) => {
          entry.progress = p;
        },
      });
      entry.status = 'done';
      entry.progress = 100;
      created.push(media);
    } catch (e) {
      entry.status = 'error';
      entry.error = errorMessage(e);
      toast(`${files[i].name}: ${entry.error}`, { variant: 'error' });
    }
  }

  // Finished uploads leave the list; failures stay until dismissed.
  const doneIds = new Set(entries.filter((en) => uploads.value.find((u) => u.id === en.id)?.status === 'done').map((en) => en.id));
  uploads.value = uploads.value.filter((u) => !doneIds.has(u.id));

  if (!created.length) return;
  const first = created[0];
  // Show the folder the upload went to (it may have fallen back to the default folder)
  if (activeFolderId.value !== null && first.folder_id !== activeFolderId.value) {
    activeFolderId.value = first.folder_id;
    uploadFolderId.value = first.folder_id;
    await nextTick(); // the folder watcher starts the reload
    await lastLoad;
  } else {
    await loadItems();
  }
  const fresh = items.value.find((x) => x.id === first.id) || first;
  selected.value = null;
  selectItem(fresh);
  const idx = items.value.findIndex((x) => x.id === first.id);
  if (idx !== -1) rovingIndex.value = idx;
  toast(created.length === 1 ? 'Image uploaded' : `${created.length} images uploaded`);
}

function dismissUpload(id) {
  uploads.value = uploads.value.filter((u) => u.id !== id);
}

// ---------------------------------------------------------------- grid keyboard
const gridEl = ref(null);
const rovingIndex = ref(0);

function tileButtons() {
  return gridEl.value ? Array.from(gridEl.value.querySelectorAll('[data-media-tile]')) : [];
}

function focusTile(index, { scroll = false } = {}) {
  const tiles = tileButtons();
  if (!tiles.length) {
    searchInput.value?.focus();
    return;
  }
  const i = Math.max(0, Math.min(tiles.length - 1, index));
  rovingIndex.value = i;
  tiles[i].focus({ preventScroll: !scroll });
  if (scroll) tiles[i].scrollIntoView({ block: 'nearest' });
}

function gridColumns(tiles) {
  if (tiles.length < 2) return 1;
  const top = tiles[0].getBoundingClientRect().top;
  let cols = 0;
  for (const t of tiles) {
    if (Math.abs(t.getBoundingClientRect().top - top) < 2) cols++;
    else break;
  }
  return Math.max(1, cols);
}

function onGridKeydown(e) {
  const keys = ['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown', 'Home', 'End'];
  if (!keys.includes(e.key)) return;
  const tiles = tileButtons();
  if (!tiles.length) return;
  const current = tiles.indexOf(document.activeElement);
  const from = current === -1 ? rovingIndex.value : current;
  const cols = gridColumns(tiles);
  let next = from;
  if (e.key === 'ArrowLeft') next = from - 1;
  else if (e.key === 'ArrowRight') next = from + 1;
  else if (e.key === 'ArrowUp') next = from - cols;
  else if (e.key === 'ArrowDown') next = from + cols;
  else if (e.key === 'Home') next = 0;
  else if (e.key === 'End') next = tiles.length - 1;
  next = Math.max(0, Math.min(tiles.length - 1, next));
  e.preventDefault();
  rovingIndex.value = next;
  tiles[next].focus();
}

// ---------------------------------------------------------------- modal behaviour
const dialogEl = ref(null);
const searchInput = ref(null);
const asideEl = ref(null);
const allImagesBtn = ref(null);
let previousFocus = null;
let listening = false;

const FOCUSABLE = [
  'a[href]',
  'button:not([disabled])',
  'input:not([disabled]):not([type="hidden"])',
  'select:not([disabled])',
  'textarea:not([disabled])',
  '[tabindex]:not([tabindex="-1"])',
].join(',');

function focusables() {
  if (!dialogEl.value) return [];
  return Array.from(dialogEl.value.querySelectorAll(FOCUSABLE)).filter((el) => {
    if (el.getAttribute('tabindex') === '-1') return false;
    if (el.closest('[hidden]')) return false;
    if (el.type === 'file' && el.classList.contains('sr-only')) return false;
    return el.offsetParent !== null || el.getClientRects().length > 0;
  });
}

function trapTab(e) {
  const list = focusables();
  if (!list.length) {
    dialogEl.value?.focus();
    return;
  }
  const activeEl = document.activeElement;
  const inside = dialogEl.value && dialogEl.value.contains(activeEl);
  let target;
  if (!inside) {
    target = e.shiftKey ? list[list.length - 1] : list[0];
  } else {
    let idx = list.indexOf(activeEl);
    if (idx === -1) {
      // Focus is on something inside that is not in the tab order: find its neighbour.
      const after = list.findIndex((el) => activeEl.compareDocumentPosition(el) & Node.DOCUMENT_POSITION_FOLLOWING);
      if (e.shiftKey) idx = after === -1 ? list.length : after;
      else idx = after === -1 ? -1 : after - 1;
    }
    const next = e.shiftKey ? idx - 1 : idx + 1;
    target = list[(next + list.length) % list.length];
  }
  target?.focus();
}

function onKey(e) {
  if (!props.open || props.inline) return;
  if (!isTopLibraryModal(token)) return;
  if (dialogState.queue.length > 0) return;
  if (e.defaultPrevented) return;

  if (e.key === 'Escape' || e.key === 'Esc') {
    e.preventDefault();
    e.stopPropagation();
    emit('close');
    return;
  }
  if (e.key === 'Tab') {
    trapTab(e);
    e.preventDefault();
    e.stopPropagation();
  }
}

function startModal() {
  if (props.inline || listening) return;
  previousFocus = document.activeElement instanceof HTMLElement ? document.activeElement : null;
  window.addEventListener('keydown', onKey, true);
  pushLibraryModal(token);
  listening = true;
  nextTick(() => {
    (searchInput.value || dialogEl.value)?.focus();
  });
}

function stopModal({ restore = true } = {}) {
  if (!listening) return;
  window.removeEventListener('keydown', onKey, true);
  removeLibraryModal(token);
  listening = false;
  const el = previousFocus;
  previousFocus = null;
  if (restore && el && document.contains(el)) {
    nextTick(() => {
      try {
        el.focus();
      } catch {
        // ignore
      }
    });
  }
}

let overlayPointerDown = false;
function onOverlayPointerDown(e) {
  overlayPointerDown = !props.inline && e.target === e.currentTarget;
}
function onOverlayClick(e) {
  if (!props.inline && overlayPointerDown && e.target === e.currentTarget) emit('close');
  overlayPointerDown = false;
}

// ---------------------------------------------------------------- lifecycle
function initialise() {
  activeFolderId.value = props.initialFolderId ?? null;
  uploadFolderId.value = defaultUploadFolder();
  search.value = '';
  searchQuery.value = '';
  clearTimeout(searchTimer);
  unusedOnly.value = false;
  liveMessage.value = '';
  clearSelection();
  loadFolders(true);
  loadItems();
}

let unsubscribeFolders = null;

watch(
  () => props.open,
  (isOpen, wasOpen) => {
    if (props.inline) return;
    if (isOpen && !wasOpen) {
      initialise();
      startModal();
    } else if (!isOpen && wasOpen) {
      stopModal();
      clearTimeout(searchTimer);
    }
  }
);

onMounted(() => {
  unsubscribeFolders = onFoldersChanged(() => {
    if (active.value) loadFolders();
  });
  if (props.inline) {
    initialise();
  } else if (props.open) {
    initialise();
    startModal();
  }
});

onBeforeUnmount(() => {
  if (unsubscribeFolders) unsubscribeFolders();
  clearTimeout(searchTimer);
  stopModal();
});

// ---------------------------------------------------------------- formatting
function formatBytes(bytes) {
  const n = Number(bytes) || 0;
  if (n < 1024) return `${n} B`;
  if (n < 1024 * 1024) return `${(n / 1024).toFixed(n < 10 * 1024 ? 1 : 0)} KB`;
  return `${(n / (1024 * 1024)).toFixed(1)} MB`;
}

function formatDate(iso) {
  if (!iso) return '';
  const d = new Date(iso);
  return Number.isNaN(d.getTime()) ? '' : d.toLocaleString();
}

function badgeFor(item) {
  if (item.sent_in_email) return { text: 'Sent', cls: 'bg-amber-100 text-amber-900 dark:bg-amber-900/60 dark:text-amber-100' };
  if (item.in_use) return { text: 'In use', cls: 'bg-blue-100 text-blue-900 dark:bg-blue-900/60 dark:text-blue-100' };
  if (item.recent) return { text: 'New', cls: 'bg-green-100 text-green-900 dark:bg-green-900/60 dark:text-green-100' };
  return { text: 'Unused', cls: 'bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-200' };
}

function statusText(u) {
  const parts = [];
  if (u.status) parts.push(String(u.status).replace(/_/g, ' '));
  if (u.time_capsule) parts.push('time capsule');
  return parts.join(', ');
}

const listHeading = computed(() => {
  const base = activeFolder.value ? activeFolder.value.name : 'All images';
  return unusedOnly.value ? `${base} (unused only)` : base;
});

const sidebarBtn = 'flex w-full items-center justify-between gap-2 rounded-md px-2 py-1.5 text-left text-sm focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500';
const sidebarIdle = 'text-gray-700 dark:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-700';
const sidebarActive = 'bg-blue-50 text-blue-900 font-semibold dark:bg-blue-900/50 dark:text-blue-100';
const iconBtn = 'rounded p-1 text-gray-600 hover:bg-gray-100 hover:text-gray-900 dark:text-gray-300 dark:hover:bg-gray-700 dark:hover:text-white focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500';
const secondaryBtn = 'inline-flex items-center justify-center gap-1 rounded-md border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-700 px-3 py-1.5 text-sm font-medium text-gray-700 dark:text-gray-100 hover:bg-gray-50 dark:hover:bg-gray-600 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 disabled:opacity-60';
const primaryBtn = 'inline-flex items-center justify-center gap-1 rounded-md bg-blue-600 px-3 py-1.5 text-sm font-semibold text-white hover:bg-blue-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2 dark:focus-visible:ring-offset-gray-800 disabled:opacity-60';
const inputCls = 'block w-full rounded-md border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-700 px-2 py-1.5 text-sm text-gray-900 dark:text-gray-100 placeholder-gray-500 dark:placeholder-gray-400 shadow-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500';
</script>

<template>
  <!-- Created only while open, so the modal is the last dialog in <body>. Inline renders in place. -->
  <Teleport v-if="inline || open" to="body" :disabled="inline">
    <div
      :class="inline ? '' : 'fixed inset-0 z-[60] flex items-center justify-center bg-black/50 p-2 sm:p-4'"
      @pointerdown="onOverlayPointerDown"
      @click="onOverlayClick"
    >
      <component
        :is="inline ? 'section' : 'div'"
        ref="dialogEl"
        :role="inline ? null : 'dialog'"
        :aria-modal="inline ? null : 'true'"
        :aria-labelledby="`${uid}-title`"
        :data-builder-dialog="inline ? null : ''"
        :data-media-library-dialog="inline ? null : ''"
        :tabindex="inline ? null : -1"
        class="flex w-full flex-col overflow-hidden bg-white text-gray-700 dark:bg-gray-800 dark:text-gray-200"
        :class="inline
          ? 'rounded-lg border border-gray-200 dark:border-gray-700 shadow-sm lg:h-[calc(100vh-11rem)] lg:min-h-[32rem]'
          : 'h-full max-h-[56rem] max-w-7xl rounded-lg shadow-xl focus:outline-none'"
      >
        <!-- Header -->
        <div class="flex items-center justify-between gap-3 border-b border-gray-200 px-4 py-3 dark:border-gray-700">
          <h2 :id="`${uid}-title`" class="text-lg font-semibold text-gray-900 dark:text-gray-100">{{ title }}</h2>
          <button
            v-if="!inline"
            type="button"
            :class="iconBtn"
            aria-label="Close image library"
            @click="emit('close')"
          >
            <svg class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M4.293 4.293a1 1 0 011.414 0L10 8.586l4.293-4.293a1 1 0 111.414 1.414L11.414 10l4.293 4.293a1 1 0 01-1.414 1.414L10 11.414l-4.293 4.293a1 1 0 01-1.414-1.414L8.586 10 4.293 5.707a1 1 0 010-1.414z" clip-rule="evenodd" /></svg>
          </button>
        </div>

        <div class="flex min-h-0 flex-1 flex-col overflow-y-auto lg:flex-row lg:overflow-hidden">
          <!-- Sidebar -->
          <nav
            :aria-label="'Folders'"
            class="shrink-0 border-b border-gray-200 p-3 dark:border-gray-700 lg:w-60 lg:overflow-y-auto lg:border-b-0 lg:border-r"
          >
            <ul class="space-y-1" role="list">
              <li>
                <button
                  ref="allImagesBtn"
                  type="button"
                  :class="[sidebarBtn, activeFolderId === null ? sidebarActive : sidebarIdle]"
                  :aria-current="activeFolderId === null ? 'true' : null"
                  @click="chooseFolder(null)"
                >
                  <span>All images</span>
                  <span class="text-xs text-gray-600 dark:text-gray-300">{{ totals.all }}</span>
                </button>
              </li>
              <li>
                <button
                  type="button"
                  :class="[sidebarBtn, unusedOnly ? sidebarActive : sidebarIdle]"
                  :aria-pressed="unusedOnly ? 'true' : 'false'"
                  @click="toggleUnused"
                >
                  <span>Unused only</span>
                  <span class="text-xs text-gray-600 dark:text-gray-300">{{ totals.unused }}</span>
                </button>
              </li>
            </ul>

            <div class="mt-4 flex items-center justify-between">
              <h3 class="text-xs font-semibold uppercase tracking-wide text-gray-600 dark:text-gray-300">Folders</h3>
              <button type="button" class="text-sm font-medium text-blue-700 hover:underline dark:text-blue-300 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 rounded" @click="newFolder">
                New folder
              </button>
            </div>
            <p v-if="foldersError" class="mt-2 text-sm text-red-700 dark:text-red-300" role="alert">
              {{ foldersError }}
              <button type="button" class="ml-1 underline" @click="loadFolders(true)">Retry</button>
            </p>
            <p v-else-if="foldersLoading && !folders.length" class="mt-2 text-sm text-gray-600 dark:text-gray-300">Loading folders…</p>
            <!-- Below lg the panes stack: keep a long folder list from pushing the images off screen -->
            <ul class="mt-2 max-h-40 space-y-1 overflow-y-auto lg:max-h-none lg:overflow-visible" role="list">
              <li v-for="f in folders" :key="f.id" class="group flex items-center gap-1">
                <button
                  type="button"
                  :class="[sidebarBtn, 'min-w-0 flex-1', activeFolderId === f.id ? sidebarActive : sidebarIdle]"
                  :aria-current="activeFolderId === f.id ? 'true' : null"
                  @click="chooseFolder(f.id)"
                >
                  <span class="truncate">{{ f.name }}</span>
                  <span class="text-xs text-gray-600 dark:text-gray-300">{{ f.image_count }}</span>
                </button>
                <button
                  type="button"
                  :class="iconBtn"
                  :aria-label="`Rename folder ${f.name}`"
                  :title="`Rename ${f.name}`"
                  @click="renameFolderPrompt(f)"
                >
                  <svg class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M13.586 3.586a2 2 0 112.828 2.828l-.793.793-2.828-2.828.793-.793zM11.379 5.793L3 14.172V17h2.828l8.38-8.379-2.83-2.828z" /></svg>
                </button>
                <button
                  v-if="!f.is_default"
                  type="button"
                  :class="iconBtn"
                  :aria-label="`Delete folder ${f.name}`"
                  :title="`Delete ${f.name}`"
                  @click="deleteFolderConfirm(f)"
                >
                  <svg class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M9 2a1 1 0 00-.894.553L7.382 4H4a1 1 0 000 2v10a2 2 0 002 2h8a2 2 0 002-2V6a1 1 0 100-2h-3.382l-.724-1.447A1 1 0 0011 2H9zM7 8a1 1 0 012 0v6a1 1 0 11-2 0V8zm5-1a1 1 0 00-1 1v6a1 1 0 102 0V8a1 1 0 00-1-1z" clip-rule="evenodd" /></svg>
                </button>
              </li>
            </ul>
          </nav>

          <!-- Main column -->
          <div class="flex min-h-0 min-w-0 flex-1 flex-col">
            <!-- Toolbar -->
            <div class="flex flex-wrap items-end gap-3 border-b border-gray-200 p-3 dark:border-gray-700">
              <div class="min-w-[12rem] flex-1">
                <label :for="`${uid}-search`" class="text-xs font-medium text-gray-700 dark:text-gray-200">Search</label>
                <input
                  :id="`${uid}-search`"
                  ref="searchInput"
                  v-model="search"
                  type="search"
                  :class="inputCls"
                  placeholder="Search by name"
                  autocomplete="off"
                />
              </div>
              <div class="w-48">
                <MediaFolderSelect :id="`${uid}-upload-folder`" v-model="uploadFolderId" />
              </div>
              <div>
                <input
                  ref="fileInput"
                  :id="`${uid}-file`"
                  type="file"
                  class="sr-only"
                  tabindex="-1"
                  :accept="ACCEPT_ATTR"
                  multiple
                  :aria-describedby="`${uid}-upload-hint`"
                  @change="onFileInput"
                />
                <button type="button" :class="primaryBtn" :aria-describedby="`${uid}-upload-hint`" @click="openFilePicker">
                  Upload images
                </button>
              </div>
              <p :id="`${uid}-upload-hint`" class="w-full text-xs text-gray-600 dark:text-gray-300">
                {{ UPLOAD_HINT }}. You can also drop files on the images below.
              </p>
            </div>

            <!-- Upload progress -->
            <ul v-if="uploads.length" class="space-y-1 border-b border-gray-200 p-3 dark:border-gray-700" role="list" aria-label="Uploads">
              <li v-for="u in uploads" :key="u.id" class="flex items-center gap-2 text-sm">
                <span class="min-w-0 flex-1 truncate">{{ u.name }}</span>
                <template v-if="u.status === 'error'">
                  <span class="text-red-700 dark:text-red-300">{{ u.error }}</span>
                  <button type="button" :class="iconBtn" :aria-label="`Dismiss ${u.name}`" @click="dismissUpload(u.id)">
                    <svg class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M4.293 4.293a1 1 0 011.414 0L10 8.586l4.293-4.293a1 1 0 111.414 1.414L11.414 10l4.293 4.293a1 1 0 01-1.414 1.414L10 11.414l-4.293 4.293a1 1 0 01-1.414-1.414L8.586 10 4.293 5.707a1 1 0 010-1.414z" clip-rule="evenodd" /></svg>
                  </button>
                </template>
                <template v-else>
                  <progress
                    class="h-2 w-32"
                    max="100"
                    :value="u.progress"
                    :aria-label="`Uploading ${u.name}`"
                  />
                  <span class="w-10 text-right text-xs text-gray-600 dark:text-gray-300">{{ u.status === 'queued' ? 'Waiting' : `${u.progress}%` }}</span>
                </template>
              </li>
            </ul>

            <!-- Grid (drop zone) -->
            <div
              class="relative min-h-[16rem] flex-1 p-3 lg:overflow-y-auto"
              @dragenter="onDragEnter"
              @dragover="onDragOver"
              @dragleave="onDragLeave"
              @drop="onDrop"
            >
              <div
                v-if="dragOver"
                class="pointer-events-none absolute inset-2 z-10 flex items-center justify-center rounded-lg border-2 border-dashed border-blue-500 bg-blue-50/90 text-sm font-semibold text-blue-900 dark:bg-gray-900/90 dark:text-blue-100"
              >
                Drop images to upload
              </div>

              <h3 class="mb-2 text-sm font-semibold text-gray-900 dark:text-gray-100">
                {{ listHeading }}
                <span v-if="!itemsLoading && !itemsError" class="font-normal text-gray-600 dark:text-gray-300">({{ totalItems }})</span>
              </h3>

              <p class="sr-only" aria-live="polite" aria-atomic="true">{{ liveMessage }}</p>
              <p v-if="itemsLoading && !items.length" class="text-sm text-gray-600 dark:text-gray-300" role="status">Loading images…</p>
              <div v-else-if="itemsError" class="text-sm text-red-700 dark:text-red-300" role="alert">
                {{ itemsError }}
                <button type="button" class="ml-1 underline" @click="reloadItems">Retry</button>
              </div>
              <div v-else-if="!items.length" class="rounded-lg border border-dashed border-gray-300 p-8 text-center text-sm text-gray-600 dark:border-gray-600 dark:text-gray-300">
                <template v-if="searchQuery || unusedOnly">No images match.</template>
                <template v-else>No images here yet. Upload one, or drop files here.</template>
              </div>

              <ul
                v-else
                ref="gridEl"
                role="list"
                class="grid grid-cols-2 gap-3 sm:grid-cols-3 md:grid-cols-4 xl:grid-cols-5"
                :aria-label="listHeading"
                @keydown="onGridKeydown"
              >
                <li v-for="(item, index) in items" :key="item.id">
                  <button
                    type="button"
                    data-media-tile
                    :tabindex="index === rovingIndex ? 0 : -1"
                    :aria-pressed="selectedId === item.id ? 'true' : 'false'"
                    class="group flex w-full flex-col overflow-hidden rounded-lg border text-left focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2 dark:focus-visible:ring-offset-gray-800"
                    :class="selectedId === item.id
                      ? 'border-blue-600 ring-2 ring-blue-600 dark:border-blue-400 dark:ring-blue-400'
                      : 'border-gray-200 hover:border-gray-400 dark:border-gray-700 dark:hover:border-gray-500'"
                    @click="onTileClick(item, index, $event)"
                    @dblclick="onTileDblClick(item)"
                  >
                    <span class="flex aspect-square w-full items-center justify-center bg-gray-100 dark:bg-gray-900">
                      <img
                        loading="lazy"
                        :src="mediaPreviewUrl(item)"
                        alt=""
                        class="max-h-full max-w-full object-contain"
                        draggable="false"
                      />
                    </span>
                    <span class="flex items-center gap-1 px-2 py-1.5">
                      <span class="min-w-0 flex-1 truncate text-xs text-gray-700 dark:text-gray-200">{{ item.name }}</span>
                      <span class="shrink-0 rounded px-1.5 py-0.5 text-[0.65rem] font-semibold" :class="badgeFor(item).cls">{{ badgeFor(item).text }}</span>
                    </span>
                  </button>
                </li>
              </ul>

              <div v-if="hasMore && !itemsError" class="mt-4 flex justify-center">
                <button type="button" :class="secondaryBtn" :disabled="loadingMore" @click="loadItems({ append: true, announce: true })">
                  {{ loadingMore ? 'Loading…' : 'Load more' }}
                </button>
              </div>
            </div>
          </div>

          <!-- Detail pane -->
          <aside
            ref="asideEl"
            class="shrink-0 border-t border-gray-200 p-4 dark:border-gray-700 lg:w-80 lg:overflow-y-auto lg:border-l lg:border-t-0"
            :aria-label="selected ? `Details for ${selected.name}` : 'Image details'"
          >
            <p v-if="!selected" class="text-sm text-gray-600 dark:text-gray-300">Select an image to see its details.</p>
            <div v-else class="space-y-4">
              <button type="button" class="text-sm font-medium text-blue-700 underline dark:text-blue-300 lg:hidden focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 rounded" @click="backToTiles">
                Back to the images
              </button>
              <div class="flex items-center justify-center rounded-md bg-gray-100 p-2 dark:bg-gray-900">
                <img :src="mediaPreviewUrl(selected)" :alt="selected.name" class="max-h-48 max-w-full object-contain" />
              </div>

              <form class="space-y-1" @submit.prevent="saveName">
                <label :for="`${uid}-name`" class="text-xs font-medium text-gray-700 dark:text-gray-200">Name</label>
                <div class="flex gap-2">
                  <input :id="`${uid}-name`" v-model="editName" type="text" maxlength="160" :class="inputCls" />
                  <button type="submit" :class="secondaryBtn" :disabled="savingName || !editName.trim() || editName.trim() === selected.name">
                    {{ savingName ? 'Saving…' : 'Save' }}
                  </button>
                </div>
              </form>

              <div class="space-y-1">
                <label :for="`${uid}-move`" class="text-xs font-medium text-gray-700 dark:text-gray-200">Move to folder</label>
                <select
                  :id="`${uid}-move`"
                  :value="selected.folder_id ?? ''"
                  :disabled="moving || !folders.length"
                  :class="inputCls"
                  @change="moveSelected"
                >
                  <option v-for="f in folders" :key="f.id" :value="f.id">{{ f.name }}</option>
                </select>
              </div>

              <dl class="grid grid-cols-[auto,1fr] gap-x-3 gap-y-1 text-sm">
                <dt class="text-gray-600 dark:text-gray-300">Dimensions</dt>
                <dd>{{ selected.width && selected.height ? `${selected.width} × ${selected.height} px` : 'Unknown' }}</dd>
                <dt class="text-gray-600 dark:text-gray-300">Size</dt>
                <dd>{{ formatBytes(selected.size) }}</dd>
                <dt class="text-gray-600 dark:text-gray-300">Uploaded by</dt>
                <dd class="break-words">{{ selected.uploaded_by?.name || 'Unknown' }}</dd>
                <dt class="text-gray-600 dark:text-gray-300">Added</dt>
                <dd>{{ formatDate(selected.created_at) }}</dd>
                <template v-if="variantsCount">
                  <dt class="text-gray-600 dark:text-gray-300">Edited versions</dt>
                  <dd>{{ variantsCount }}</dd>
                </template>
              </dl>

              <button type="button" :class="[secondaryBtn, 'w-full']" @click="copyUrl">Copy URL</button>

              <div>
                <h4 class="text-sm font-semibold text-gray-900 dark:text-gray-100">Used in</h4>
                <p v-if="detailLoading" class="mt-1 text-sm text-gray-600 dark:text-gray-300" role="status">Checking…</p>
                <p v-else-if="detailError" class="mt-1 text-sm text-red-700 dark:text-red-300" role="alert">
                  {{ detailError }}
                  <button type="button" class="ml-1 underline" @click="refreshSelected">Retry</button>
                </p>
                <p v-else-if="!usages.length" class="mt-1 text-sm text-gray-600 dark:text-gray-300">Not used in any campaign or template.</p>
                <ul v-else class="mt-1 space-y-2 text-sm" role="list">
                  <li v-for="u in usages" :key="`${u.type}-${u.id}`">
                    <span class="block text-xs text-gray-600 dark:text-gray-300">{{ u.label }}</span>
                    <a
                      v-if="u.edit_url"
                      :href="u.edit_url"
                      target="_blank"
                      rel="noopener"
                      class="break-words text-blue-700 underline hover:text-blue-900 dark:text-blue-300 dark:hover:text-blue-200"
                    >{{ u.name || `${u.type} ${u.id}` }}<span class="sr-only"> (opens in a new tab)</span></a>
                    <span v-else class="break-words">{{ u.name || `${u.type} ${u.id}` }}<template v-if="u.deleted"> (deleted)</template></span>
                    <span v-if="statusText(u)" class="text-xs text-gray-600 dark:text-gray-300"> · {{ statusText(u) }}</span>
                  </li>
                </ul>
              </div>

              <div class="border-t border-gray-200 pt-3 dark:border-gray-700">
                <button
                  type="button"
                  class="inline-flex w-full items-center justify-center rounded-md border px-3 py-1.5 text-sm font-medium focus:outline-none focus-visible:ring-2 focus-visible:ring-red-500"
                  :class="selected.can_delete && !deleting
                    ? 'border-red-300 text-red-700 hover:bg-red-50 dark:border-red-700 dark:text-red-300 dark:hover:bg-red-900/40'
                    : 'cursor-not-allowed border-gray-300 text-gray-500 dark:border-gray-600 dark:text-gray-400'"
                  :aria-disabled="!selected.can_delete || deleting ? 'true' : null"
                  :aria-describedby="!selected.can_delete && selected.delete_block_reason ? `${uid}-delete-reason` : null"
                  @click="deleteSelected"
                >
                  {{ deleting ? 'Deleting…' : 'Delete image' }}
                </button>
                <p
                  v-if="!selected.can_delete && selected.delete_block_reason"
                  :id="`${uid}-delete-reason`"
                  class="mt-2 text-xs text-gray-600 dark:text-gray-300"
                >
                  {{ selected.delete_block_reason }}
                </p>
              </div>
            </div>
          </aside>
        </div>

        <!-- Footer (pick mode) -->
        <div v-if="!inline" class="flex items-center justify-end gap-2 border-t border-gray-200 px-4 py-3 dark:border-gray-700">
          <button type="button" :class="secondaryBtn" @click="emit('close')">{{ isPick ? 'Cancel' : 'Close' }}</button>
          <button v-if="isPick" type="button" :class="primaryBtn" :disabled="!selected" @click="useSelected">Use image</button>
        </div>
      </component>
    </div>
  </Teleport>
</template>
