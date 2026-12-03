<script setup>
import { ref, computed, onMounted, onBeforeUnmount, watch, nextTick } from 'vue';
import { Editor, EditorContent } from '@tiptap/vue-3';
import StarterKit from '@tiptap/starter-kit';
import Image from '@tiptap/extension-image';
import Link from '@tiptap/extension-link';
import TextAlign from '@tiptap/extension-text-align';
import { TextStyle } from '@tiptap/extension-text-style';
import { Color } from '@tiptap/extension-color';
import EmailEditor from '@/Components/WYSIWYG/EmailEditor.vue';
import ColorPicker from '@/Components/Newsletter/ColorPicker.vue';
import VueCropper from 'vue-cropperjs';
import 'cropperjs/dist/cropper.css';
import MediaLibraryModal from '@/Components/Newsletter/MediaLibrary/MediaLibraryModal.vue';
import MediaFolderSelect from '@/Components/Newsletter/MediaLibrary/MediaFolderSelect.vue';
import {
  uploadMedia,
  deriveMedia,
  resolveMediaByUrl,
  getMedia,
  getLastFolderId,
  errorMessage,
  mediaPreviewUrl,
  cssUrl,
  FOCUS_GRID,
  FOCUS_LABELS,
  ALLOWED_TYPES,
  ACCEPT_ATTR,
  MAX_UPLOAD_BYTES,
  UPLOAD_HINT,
} from '@/Utils/mediaLibrary';
import { confirmDialog, promptDialog, toast } from '@/Utils/dialog';

// FontAwesome icons
import { library } from '@fortawesome/fontawesome-svg-core';
import {
  faPen,
  faCopy,
  faTrash,
  faArrowUp,
  faArrowDown,
  faThLarge,
  faFile,
  faGear,
  faEye,
  faCode,
  faImage,
  faHeading,
  faAlignLeft,
  faTableColumns,
  faMinus,
  faLink as faLinkIcon,
  faFlag,
  faSquare,
  faRulerHorizontal,
  faInbox,
  faList,
  faRotateLeft,
  faRotateRight,
  faUpload,
  faCrop,
  faCheck,
  faWindowMaximize,
  faGripVertical,
  faDesktop,
  faMobileScreen,
  faWandMagicSparkles,
} from '@fortawesome/free-solid-svg-icons';

library.add(
  faRotateLeft,
  faRotateRight,
  faUpload,
  faCrop,
  faCheck,
  faPen,
  faCopy,
  faTrash,
  faArrowUp,
  faArrowDown,
  faThLarge,
  faFile,
  faGear,
  faEye,
  faCode,
  faImage,
  faHeading,
  faAlignLeft,
  faTableColumns,
  faMinus,
  faLinkIcon,
  faFlag,
  faSquare,
  faRulerHorizontal,
  faInbox,
  faList,
  faWindowMaximize,
  faGripVertical,
  faDesktop,
  faMobileScreen,
  faWandMagicSparkles,
);

const props = defineProps({
  modelValue: {
    type: [String, Object, Array],
    default: '',
  },
  initialHtml: {
    type: String,
    default: '',
  },
  templates: {
    type: Array,
    default: () => [],
  },
  campaignName: {
    type: String,
    default: '',
  },
  campaignId: {
    type: [Number, String],
    default: null,
  },
  tempKey: {
    type: String,
    default: null,
  },
});

// Helpers to load initial modelValue (v-model) into builder
function safeParseJson(val) {
  if (val == null) return null;
  if (typeof val !== 'string') return val;
  try {
    return JSON.parse(val);
  } catch (e) {
    return null;
  }
}

// Canvas Columns DnD handlers
// removed misplaced duplicate canvas handlers

// Prevent navigation for header logo links inside the canvas while editing
// Links in the email never navigate from the editor (a click selects or edits
// the block instead). Bubble phase, so block click handlers still run.
function preventCanvasLinkNavigation(event) {
  const anchor = event.target instanceof Element ? event.target.closest('a[href]') : null;
  if (anchor && event.currentTarget.contains(anchor)) event.preventDefault();
}

function handleCanvasClick(event, block) {
  try {
    if (!block || block.type !== 'header') return;
    const target = event.target;
    if (!target) return;
    // Check if an anchor was clicked inside the header block
    const anchor = target.closest && target.closest('a');
    if (anchor) {
      event.preventDefault();
      event.stopPropagation();
      return false;
    }
  } catch (e) {
    // no-op
  }
}

// Older button blocks stored the button's colour as blockBackground, which the
// renderer now uses for the whole row behind the button: any edit turned that
// row into a coloured bar. Move it to buttonBackground (the HTML is unchanged).
function normalizeButtonData(data) {
  if (!data || data.buttonBackground || !data.blockBackground) return data;
  const { blockBackground, ...rest } = data;
  return { ...rest, buttonBackground: blockBackground };
}
function normalizeLegacyBlock(block) {
  if (!block || typeof block !== 'object') return block;
  if (block.type === 'button') return { ...block, data: normalizeButtonData(block.data || {}) };
  if (block.type === 'columns' && Array.isArray(block.data?.columns)) {
    const { cols, rows } = gridShape(block.data);
    return { ...block, data: { ...block.data, cols, rowCount: rows, columns: block.data.columns.map((c) => ({ ...c, items: Array.isArray(c?.items) ? c.items.map(normalizeLegacyBlock) : c?.items })) } };
  }
  if (block.type === 'tablelist') return tableListToColumns(block);
  return block;
}

// Settings that make a Columns block look like the old Table List
const TABLE_LIST_LOOK = { rowLines: true, stackOnMobile: false, align: 'left', valign: 'middle' };

// Old Table List block -> Columns block (2 columns, rows with lines). Its saved
// HTML (`content`) is kept as-is, so sent / scheduled emails don't change until
// the block is edited.
function tableListToColumns(block) {
  const d = block.data || {};
  const rowCount = Math.max(1, Number(d.rowCount) || 3);
  const src = Array.isArray(d.rows) ? d.rows : [];
  const columns = Array.from({ length: rowCount * 2 }, (_, i) => ({
    items: (Array.isArray(src[i]?.items) ? src[i].items : []).map(normalizeLegacyBlock),
  }));
  const w1 = d.col1Width || '50%';
  const w2 = d.col2Width || '50%';
  const { rows, col1Width, col2Width, maxHeight, gap, ...rest } = d;
  return {
    ...block,
    type: 'columns',
    data: {
      ...rest,
      ...TABLE_LIST_LOOK,
      cols: 2,
      rowCount,
      columns,
      gap: '20px',
      ratio: '50-50',
      padding: d.padding || '10px 35px',
      ...(w1 === '50%' && w2 === '50%' ? {} : { widths: [w1, w2] }),
    },
  };
}

function applyStructure(struct) {
  if (!struct) return false;
  // Support both { blocks: [...] } and legacy plain array of blocks
  const blocksIn = Array.isArray(struct) ? struct : (Array.isArray(struct.blocks) ? struct.blocks : null);
  if (!Array.isArray(blocksIn) || blocksIn.length === 0) return false;
  isApplying.value = true;
  emailBlocks.value = blocksIn.map(normalizeLegacyBlock).map((b) => {
    const id = b.id || generateBlockId();
    const type = b.type || 'text';
    const data = b.data || {};
    const content = b.content || getBlockHtml(type, data);
    return { id, type, data, content, editable: b.editable ?? true, locked: b.locked ?? (type === 'footer') };
  });
  // Ensure only one footer and position it at the end
  dedupeAndNormalizeFooter();
  const changed = normalizeAllPaddings();
  isApplying.value = false; markBaseline();
  if (changed) {
    updateContent();
  }
  return true;
}

const emit = defineEmits(['update:modelValue', 'update:html-content', 'toggle-html-view', 'template-selected']);

// Export the default structure function for external use
defineExpose({
  getDefaultEmailStructure,
  // Current email HTML. html-content is only emitted after an edit, so pages
  // read this at submit time when the starting content was never touched.
  getHtml: () => finalHtmlContent.value,
});
// Guard to prevent recursive update loops when applying external props
const isApplying = ref(false);

// UI State
const editor = ref(null);
// Spacing for newly added text and heading blocks (no gap below; the next
// block's top padding spaces them). Existing blocks keep their own padding.
const DEFAULT_CONTENT_PADDING = '15px 35px 0';

// New headings are bold; older headings without a saved weight render at 600
const DEFAULT_HEADING_WEIGHT = '700';

const showPreview = ref(false);
const showSourceEditor = ref(false);
const sourceContent = ref('');
const showTemplates = ref(false);
const showColorPicker = ref(false);
const selectedColor = ref('#000000');
const previewMode = ref('desktop'); // 'desktop' | 'mobile'
const activePanel = ref('blocks'); // 'blocks' | 'templates' | 'settings'
const selectedBlockId = ref(null);
const draggedBlock = ref(null);
const dragOverIndex = ref(null);
// Id of an existing block being dragged by its handle to a new position
const movingBlockId = ref(null);
const isDraggingBlock = computed(() => !!(draggedBlock.value || movingBlockId.value || nestedDragging.value));
const columnDragOverIndex = ref(null);
const canvasColumnHover = ref({ blockId: null, colIdx: null });
const editingBlock = ref(null);
const showImageUpload = ref(false);
const imageFileInput = ref(null);
const imageCropper = ref(null);
// What the cropper shows: a same-origin preview URL for library images, or the
// address as entered for other images
const imageCropSrc = ref(null);
const imageFullWidth = ref(false);
// Image details (alt text, link, alignment, width) and paste-a-URL
const imageAlt = ref('');
const imageLink = ref('');
const imageAlign = ref('center');
const imageWidthPct = ref(100);
const imageUrlInput = ref('');
const imageDragOver = ref(false);
const imageSaving = ref(false);
const imageError = ref('');
const IMAGE_WIDTHS = [25, 50, 75, 100];

// ---- Image library -----------------------------------------------------------
// One library modal serves the image block, the header background and the
// header logo. New uploads go to the library folder picked here (remembered).
const showMediaLibrary = ref(false);
const mediaPickTarget = ref(null); // 'image' | 'headerBg' | 'headerLogo'
const uploadFolderId = ref(getLastFolderId());

// Image block options. They work only for library images (imageMediaId set):
// the server makes an edited copy (derive) from the original when saving.
const imageMediaId = ref(null); // root library id, or null for other images
const imageOriginalSrc = ref(null); // the original's absolute URL (stored in the block)
const imagePreviewSrc = ref(null); // same-origin URL for the cropper and preview
const imageSizeMode = ref('original'); // 'original' | 'fill'
const imageFillHeight = ref(240);
const imageFocus = ref('center');
const imageDarken = ref(0);
const imageCrop = ref(null); // {x, y, width, height} in natural px of the original, or null
const imageNatural = ref(null); // {w, h} of the original, when known
const imageUploading = ref(false);
const imageResolving = ref(false);
const imageLoadedKey = ref(null); // settingsKey() when the dialog loaded; saving unchanged skips derive
const headerLogoError = ref('');
const headerLogoHint = ref('');
const headerLogoUploading = ref(false);
// Bumped whenever the image dialog closes or its image changes, so late
// responses (resolve, upload) for an earlier state are ignored. Not reactive.
let imageEditorSeq = 0;
const cropperReady = ref(false);

const IMAGE_OPTION_KEYS = ['mediaId', 'originalSrc', 'derivedId', 'sizeMode', 'fillHeight', 'focus', 'darken', 'crop', 'displayWidth'];
const IMAGE_FOCUS_CSS = {
  'top-left': 'left top', top: 'center top', 'top-right': 'right top',
  left: 'left center', center: 'center center', right: 'right center',
  'bottom-left': 'left bottom', bottom: 'center bottom', 'bottom-right': 'right bottom',
};
const LOGO_ACCEPT_HINT = "JPG, PNG, GIF or WebP. SVG isn't supported in emails.";

function clampInt(v, min, max, fallback) {
  const n = Math.round(Number(v));
  if (!Number.isFinite(n)) return fallback;
  return Math.min(max, Math.max(min, n));
}

function validCrop(c) {
  if (!c || typeof c !== 'object') return null;
  const out = {};
  for (const k of ['x', 'y', 'width', 'height']) {
    const n = Math.round(Number(c[k]));
    if (!Number.isFinite(n) || n < 0) return null;
    out[k] = n;
  }
  return out.width >= 10 && out.height >= 10 ? out : null;
}

// Size / position / darken / crop, from a block's data or from resolve's
// variant settings ({mode, height, focus, darken, crop}); null = defaults
function applyImageOptions(opts) {
  const o = opts || {};
  const mode = o.sizeMode ?? o.mode;
  imageSizeMode.value = mode === 'fill' ? 'fill' : 'original';
  imageFillHeight.value = clampInt(o.fillHeight ?? o.height, 40, 1600, 240);
  imageFocus.value = FOCUS_GRID.includes(o.focus) ? o.focus : 'center';
  imageDarken.value = clampInt(o.darken ?? 0, 0, 80, 0);
  imageCrop.value = validCrop(o.crop);
}

function loadImageSettings(data = {}) {
  data = data || {};
  // The old default alt text was a placeholder, not a description
  imageAlt.value = data.alt && data.alt !== 'Image description' ? data.alt : '';
  imageLink.value = data.link || '';
  imageAlign.value = data.align || 'center';
  const m = /^(\d{1,3})%$/.exec(String(data.width ?? '').trim());
  const pct = m ? parseInt(m[1], 10) : NaN;
  imageWidthPct.value = pct >= 10 && pct <= 100 ? pct : 100;
  imageFullWidth.value = !!data.fullWidth;
  imageUrlInput.value = '';
  imageError.value = '';
  imageUploading.value = false;

  // The width the stored file was made for. The loaded key uses it, not the
  // slot width now, so Save re-derives when the slot changed since (moved into
  // a column, padding changed) or the width was changed during the lookup.
  // Without a stored width (never derived), use the width when the dialog opened.
  const widthAtOpen = currentDisplayWidth();
  const storedWidth = (s) => {
    const n = Math.round(Number(s?.display_width ?? s?.displayWidth));
    return Number.isFinite(n) && n > 0 ? n : null;
  };

  // Until the image is found in the library, treat it as an external image
  const seq = ++imageEditorSeq;
  imageMediaId.value = null;
  imageOriginalSrc.value = data.originalSrc || data.src || null;
  imageCropSrc.value = imageOriginalSrc.value;
  imagePreviewSrc.value = imageCropSrc.value;
  imageNatural.value = null;
  applyImageOptions(data);
  enableCropTool.value = false;
  cropperReady.value = false;
  imageLoadedKey.value = null;
  imageResolving.value = false;
  if (!data.mediaId && !data.src) return;

  imageResolving.value = true;
  (async () => {
    let media = null;
    let settings = null;
    if (data.mediaId) {
      try {
        media = (await getMedia(data.mediaId))?.media || null;
        settings = data;
      } catch (e) {
        if (e?.response?.status !== 404) throw e;
        media = null; // deleted from the library: an external image now
      }
    } else {
      const res = await resolveMediaByUrl(data.src);
      media = res.media;
      settings = res.settings ? res.settings : data;
    }
    if (seq !== imageEditorSeq || !showImageUpload.value) return;
    if (media) {
      setImageSource(media, settings);
    } else if (data.mediaId && data.src) {
      // No longer in the library: keep the image the email shows now
      imageOriginalSrc.value = data.src;
      imagePreviewSrc.value = data.src;
      imageCropSrc.value = data.src;
    }
    imageLoadedKey.value = media ? settingsKey(storedWidth(settings) ?? storedWidth(data) ?? widthAtOpen) : null;
  })()
    .catch((e) => {
      if (seq !== imageEditorSeq) return;
      // Could not reach the library: keep the stored values, so saving
      // without changes keeps the image as it is
      if (data.mediaId) {
        imageMediaId.value = data.mediaId;
        imageLoadedKey.value = settingsKey(storedWidth(data) ?? widthAtOpen);
      }
      console.warn('Could not look up the image in the library', e);
    })
    .finally(() => {
      if (seq === imageEditorSeq) imageResolving.value = false;
    });
}

// Show a library image in the dialog. settings: see applyImageOptions (null = defaults)
function setImageSource(media, settings = null) {
  imageMediaId.value = media.id;
  imageOriginalSrc.value = media.url;
  imagePreviewSrc.value = mediaPreviewUrl(media) || media.url;
  imageNatural.value = media.width && media.height ? { w: media.width, h: media.height } : null;
  applyImageOptions(settings);
  // Existing crops open in the preview; crop editing is an explicit action.
  enableCropTool.value = false;
  imageCropSrc.value = imagePreviewSrc.value;
  imageError.value = '';
  cropperReady.value = false;
}

// Ignore results of uploads / lookups that are still running
function cancelPendingImageWork() {
  imageEditorSeq++;
  imageResolving.value = false;
  imageUploading.value = false;
}

function imageSettingsData() {
  const lib = !!imageMediaId.value;
  return {
    alt: imageAlt.value.trim(),
    link: imageLink.value.trim(),
    align: imageAlign.value,
    width: imageFullWidth.value ? '100%' : `${imageWidthPct.value}%`,
    height: 'auto',
    fullWidth: imageFullWidth.value,
    mediaId: lib ? imageMediaId.value : null,
    originalSrc: lib ? imageOriginalSrc.value : null,
    sizeMode: lib ? imageSizeMode.value : null,
    fillHeight: lib ? imageFillHeight.value : null,
    focus: lib ? imageFocus.value : null,
    darken: lib ? imageDarken.value : null,
    crop: lib ? imageCrop.value : null,
  };
}

// Compares what the dialog would derive now with what it loaded.
// width: the display width to key on (default: the width it would derive for now)
function settingsKey(width = currentDisplayWidth()) {
  const fill = imageSizeMode.value === 'fill';
  return JSON.stringify({
    m: imageMediaId.value,
    s: imageSizeMode.value,
    h: fill ? imageFillHeight.value : null,
    f: fill ? imageFocus.value : null,
    d: imageDarken.value,
    c: imageCrop.value,
    w: width,
  });
}
const imageCropModified = ref(false);
const enableCropTool = ref(false);
const cropEventHandler = ref(null);
const showButtonEditor = ref(false);
const showColumnEditor = ref(false);
const showTextEditor = ref(false);
const textEditor = ref(null);
// Nested columns state
const editingNested = ref(null); // { blockId, colIdx, itemIndex }
const nestedDragging = ref(null); // { blockId, colIdx, index }
const nestedDragOver = ref(null); // { blockId, colIdx, index }

// Table list editor state
const lastDroppedByBlock = ref({}); // { [blockId]: { colIdx, itemIndex } }
// Temporary model for the heading editor modal
const textModalContent = ref('');
// Text block additional settings (background, padding)
const textBackground = ref('transparent');
const textPadding = ref('15px 50px');
const textColor = ref('#666666');
// Per-text-block TipTap editors
const blockEditors = ref({});
// Header/Footer editor state
const showHeaderEditor = ref(false);
const headerTitle = ref('');
const headerSubtitle = ref('');
const headerTitleSize = ref('28px');
const headerSubtitleSize = ref('14px');
const headerTitleBold = ref(false);
const headerBackground = ref('');
const headerTextColor = ref('');
const headerLogo = ref('');
const headerLogoAlt = ref('');
const headerLogoUrl = ref('');
const headerLogoAlignment = ref('center');
const headerLogoSize = ref('150px');
const headerLogoPadding = ref('10px');
// Background image (behind the title and logo)
const headerBgImage = ref('');
const headerBgPosition = ref('center'); // vertical: top | center | bottom
const headerBgPosX = ref('center'); // horizontal: left | center | right
const headerBgSize = ref('cover'); // cover (fill, may crop) | contain (whole image) | custom
const headerBgWidth = ref(100); // % of the header width when headerBgSize is custom
const headerBgHeight = ref(0); // minimum header height in px; 0 = as tall as its content
const headerBgOverlay = ref(0); // % black over the image so white text stays readable
const headerBgUploading = ref(false);
// Header editor session token: an upload that finishes after the editor was
// saved, cancelled or reopened must not change the header it was not meant for
let headerEditSeq = 0;
function newHeaderEditSession() {
  headerEditSeq++;
  headerBgUploading.value = false;
  headerLogoUploading.value = false;
}
// Any other way the header editor closes (outside click, another editor) ends the session too
watch(showHeaderEditor, (open) => { if (!open) newHeaderEditSession(); });
const headerBgError = ref('');
const headerBgDragOver = ref(false);
const showFooterEditor = ref(false);
const emailCanvasRef = ref(null);
// Currently editing block (computed helper)
const currentEditingBlock = computed(() => emailBlocks.value.find(b => b.id === editingBlock.value) || null);
const footerContent = ref('');
const footerBackground = ref('');
const footerCopyright = ref('');
const footerTextColor = ref('#ffffff');
const showTokensDropdown = ref(null);

// Block styling controls
const showBlockSettings = ref(false);
const blockMargin = ref('0');
const blockPadding = ref('15px 35px');
const blockBackground = ref('transparent');
const blockBorder = ref('none');
const blockBorderColor = ref('#e5e7eb');
const blockBorderWidth = ref('1px');
const blockBorderStyle = ref('solid');

// Columns editor state
const columnCount = ref(2);
const columnGap = ref('20px');
const columnItemGap = ref('10px');
// Space between blocks stacked in the same cell (Columns setting "itemGap")
const DEFAULT_CELL_ITEM_GAP = '10px';
function cellItemGapPx(data) {
  const m = String(data?.itemGap ?? DEFAULT_CELL_ITEM_GAP).trim().match(/^(\d+)(px)?$/);
  return m ? Math.min(200, parseInt(m[1], 10)) : 10;
}
// Text and headings in a cell have no padding of their own: the cell and the
// space between blocks do the spacing, so they line up with each other
function cellItemHtml(it) {
  if (!it) return '';
  if ((it.type === 'text' || it.type === 'heading') && it.data) return getBlockHtml(it.type, { ...it.data, padding: '0' });
  return it.content || getBlockHtml(it.type || 'text', it.data || {});
}
const columnsContent = ref([]); // array of strings

// Table list nested state

// Email structure and content
const emailBlocks = ref([
  {
    id: 'header',
    type: 'header',
    data: {
      title: 'Newsletter Title',
      subtitle: 'Your weekly dose of updates',
      titleSize: '28px',
      subtitleSize: '14px',
      titleBold: false,
      textColor: '#ffffff',
      padding: '30px 12px',
      fullWidth: false,
      logo: '',
      logoAlt: '',
      logoUrl: '',
      logoAlignment: 'center',
      logoSize: '150px',
      logoPadding: '10px',
      blockBackground: '#c8102e'
    },
    content: getBlockHtml('header', {
      title: 'Newsletter Title',
      subtitle: 'Your weekly dose of updates',
      titleSize: '28px',
      subtitleSize: '14px',
      titleBold: false,
      textColor: '#ffffff',
      padding: '30px 12px',
      fullWidth: false,
      logo: '',
      logoAlt: '',
      logoUrl: '',
      logoAlignment: 'center',
      logoSize: '150px',
      logoPadding: '10px',
      blockBackground: '#c8102e'
    }),
    editable: true,
    locked: false,
  },
  {
    id: 'content',
    type: 'text',
    data: {
      content: '<p>Click to edit this text...</p>',
      fontSize: '16px',
      lineHeight: '1.6',
      padding: DEFAULT_CONTENT_PADDING,
      fullWidth: false
    },
    content: getBlockHtml('text', {
      content: '<p>Click to edit this text...</p>',
      fontSize: '16px',
      lineHeight: '1.6',
      padding: DEFAULT_CONTENT_PADDING,
      fullWidth: false
    }),
    editable: true,
    locked: false,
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
      copyright: '{{ current_year }} UH Population Health. All rights reserved.',
      textColor: '#ffffff',
      blockBackground: '#c8102e'
    },
    content: getBlockHtml('footer', {
      content: 'Thanks for reading! Forward this to someone who might find it useful.',
      links: [
        { text: 'Unsubscribe', url: '{{unsubscribe_url}}' },
        { text: 'Update preferences', url: '{{preferences_url}}' },
        { text: 'View in browser', url: '{{browser_url}}' }
      ],
      copyright: '{{ current_year }} UH Population Health. All rights reserved.',
      textColor: '#ffffff',
      blockBackground: '#c8102e'
    }),
    editable: true,
    locked: true,
  },
]);

const htmlContent = computed(() => {
  return editor.value ? editor.value.getHTML() : '';
});

const jsonContent = computed(() => {
  return editor.value ? editor.value.getJSON() : null;
});

// Draggable Block Types with improved FontAwesome icons
const blockTypes = [
  { type: 'heading', label: 'Heading', icon: ['fas', 'heading'], group: 'Content', description: 'Section title' },
  { type: 'text', label: 'Text', icon: ['fas', 'align-left'], group: 'Content', description: 'Paragraphs, lists, links' },
  { type: 'image', label: 'Image', icon: ['fas', 'image'], group: 'Content', description: 'Photo or graphic' },
  { type: 'button', label: 'Button', icon: ['fas', 'square'], group: 'Content', description: 'Call-to-action link' },
  { type: 'header', label: 'Header', icon: ['fas', 'window-maximize'], group: 'Layout', description: 'Logo and newsletter title' },
  { type: 'columns', label: 'Columns', icon: ['fas', 'table-columns'], group: 'Layout', description: 'Up to 3 columns, any number of rows' },
  { type: 'divider', label: 'Divider', icon: ['fas', 'minus'], group: 'Layout', description: 'Horizontal line' },
  { type: 'spacer', label: 'Spacer', icon: ['fas', 'ruler-horizontal'], group: 'Layout', description: 'Empty vertical space' },
  { type: 'footer', label: 'Footer', icon: ['fas', 'flag'], group: 'Layout', description: 'Unsubscribe links, copyright' },
];
const blockGroups = ['Content', 'Layout'].map((name) => ({ name, items: blockTypes.filter((t) => t.group === name) }));

// Email width in px. One setting drives the email container, the Outlook table,
// image resizing and the mobile breakpoint. 600-640px fits Outlook's reading pane
// and most webmail panes without sideways scrolling; 700px is the practical upper
// limit. If you change it, also change the canvas width (max-w-[…] = width + 60px)
// and the drop-cap breakpoints in this file's <style> and emails/newsletter.blade.php.
const EMAIL_WIDTH = 700;

// Computed properties for email structure
const emailStructure = computed(() => {
  return {
    blocks: emailBlocks.value,
    settings: {
      backgroundColor: '#f4f4f4',
      contentWidth: `${EMAIL_WIDTH}px`,
      fontFamily: "'Source Sans 3', Roboto, Helvetica, Arial, sans-serif",
    },
  };
});


const finalHtmlContent = computed(() => buildEmailDocument());

// The email's full HTML. With markers, each block starts with <!-- block:ID -->
// (Source dialog only) so edited HTML can be matched back to its block.
function buildEmailDocument(markers = false) {
  // Add "View in browser" link at the top - outside newsletter container
  const viewInBrowserLink = '<div style="text-align: center; padding: 10px 20px; font-size: 12px; color: #666; font-family: Arial, sans-serif;">' +
                            '<a href="{{browser_url}}" style="color: #007bff; text-decoration: underline;">View in browser</a>' +
                            '</div>';
  
  return `
    <!DOCTYPE html>
    <html lang="en">
    <head>
      <meta charset="UTF-8">
      <meta name="viewport" content="width=device-width, initial-scale=1.0">
      <title>Newsletter</title>
      <link rel="preconnect" href="https://fonts.googleapis.com">
      <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
      <link href="https://fonts.googleapis.com/css2?family=Source+Sans+3:ital,wght@0,200..900;1,200..900&display=swap" rel="stylesheet">
      <style>
        body {
          margin: 0;
          padding: 0;
          font-family: ${emailStructure.value.settings.fontFamily};
          line-height: 1.6;
          background-color: ${emailStructure.value.settings.backgroundColor};
        }
        .newsletter-container {
          max-width: ${emailStructure.value.settings.contentWidth};
          margin: 0 auto;
          background-color: #ffffff;
          border-radius: 8px;
          box-shadow: 0 4px 6px rgba(0, 0, 0, 0.1);
          overflow: hidden;
        }
        /* Drop cap - only for paragraphs explicitly marked with has-dropcap */
        p.has-dropcap:first-letter {
          float: left;
          font-size: 3.5em;
          line-height: 0.8;
          margin: 0.1em 0.2em 0 0;
          color: #333;
          font-weight: bold;
          text-transform: uppercase;
        }
        p.has-dropcap {
          overflow: hidden;
        }
        /* Columns blocks with "stack on mobile": narrower than the email itself */
        @media only screen and (max-width: ${EMAIL_WIDTH}px) {
          .nl-col { display: block !important; width: 100% !important; padding-left: 0 !important; padding-right: 0 !important; }
        }
      </style>
    </head>
    <body>
      ${viewInBrowserLink}
      <!--[if mso]>
      <table role="presentation" width="${EMAIL_WIDTH}" align="center" cellpadding="0" cellspacing="0" border="0" style="width:${EMAIL_WIDTH}px;"><tr><td>
      <![endif]-->
      <div class="newsletter-container" style="max-width: ${EMAIL_WIDTH}px; margin: 0 auto;">
        ${emailBlocks.value.map(block => (markers ? `\n<!-- block:${block.id} -->\n` : '') + block.content).join('')}
      </div>
      <!--[if mso]>
      </td></tr></table>
      <![endif]-->
    </body>
    </html>
  `;
}

// Display only: show {{ current_date }} / {{ current_year }} the way they will
// be sent. The stored HTML keeps the tokens; the server fills them in at send
// time (NewsletterHtmlFormatter::fillDateTokens, format "F j, Y").
const DATE_TOKEN_RE = /(?:\{\{|&#123;&#123;)\s*(current_date|current_year)\s*(?:\}\}|&#125;&#125;)/gi;
function renderDateTokens(html) {
  if (!html || !/current_(date|year)/i.test(html)) return html;
  const now = new Date();
  const values = {
    current_date: now.toLocaleDateString('en-US', { month: 'long', day: 'numeric', year: 'numeric' }),
    current_year: String(now.getFullYear()),
  };
  return html.replace(DATE_TOKEN_RE, (_, token) => values[token.toLowerCase()]);
}

// Full email document for the preview frame. A real document (not v-html) so
// the email's own stylesheet and @media rules apply, e.g. stacked columns on mobile.
const previewDocument = computed(() =>
  renderDateTokens(finalHtmlContent.value)
    // Links open in a new tab instead of navigating the frame
    .replace(/<head>/i, '<head><base target="_blank">')
);
const previewFrameRef = ref(null);
const previewFrameHeight = ref(600);
let previewResizeObserver = null;
function fitPreviewFrame() {
  const frame = previewFrameRef.value;
  const body = frame?.contentDocument?.body;
  if (!body) return;
  previewFrameHeight.value = Math.max(200, Math.ceil(body.getBoundingClientRect().height) + 4);
}
function onPreviewFrameLoad() {
  fitPreviewFrame();
  previewResizeObserver?.disconnect();
  const body = previewFrameRef.value?.contentDocument?.body;
  if (body && typeof ResizeObserver !== 'undefined') {
    previewResizeObserver = new ResizeObserver(() => fitPreviewFrame());
    previewResizeObserver.observe(body);
  }
}

// ---- Source editor: syntax highlighting and formatting ----
const escapeSource = (s) => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
const hl = (cls, text) => `<span class="${cls}">${escapeSource(text)}</span>`;

// Runs `re` over `str`, rendering matches with `fn` and escaping the gaps.
function mapMatches(str, re, fn) {
  let out = '';
  let last = 0;
  for (const m of str.matchAll(re)) {
    out += escapeSource(str.slice(last, m.index));
    out += fn(m);
    last = m.index + m[0].length;
  }
  return out + escapeSource(str.slice(last));
}

function highlightTag(tag) {
  const m = tag.match(/^(<\/?!?)([^\s>/]*)([\s\S]*?)(\/?>)?$/);
  if (!m) return escapeSource(tag);
  const attrs = mapMatches(m[3], /([^\s=/"']+)(?:(\s*=\s*)("[^"]*"?|'[^']*'?|[^\s"'>]+))?/g, (a) =>
    hl('hl-attr', a[1]) + (a[2] ? escapeSource(a[2]) + hl('hl-value', a[3] || '') : ''));
  return hl('hl-punct', m[1]) + hl('hl-tag', m[2]) + attrs + (m[4] ? hl('hl-punct', m[4]) : '');
}

function highlightHtml(src) {
  const out = mapMatches(src || '', /<!--[\s\S]*?(?:-->|$)|<\/?!?[A-Za-z][^>]*>?|\{\{[\s\S]*?\}\}/g, (m) => {
    const t = m[0];
    if (t.startsWith('<!--')) return hl('hl-comment', t);
    if (t.startsWith('{{')) return hl('hl-token', t);
    return highlightTag(t);
  });
  // A trailing newline in a textarea still takes a line; keep the overlay the same height
  return out + '\n';
}
const highlightedSource = computed(() => highlightHtml(sourceContent.value));
const sourceStats = computed(() => {
  const text = sourceContent.value || '';
  const lines = text ? text.split('\n').length : 0;
  const kb = new Blob([text]).size / 1024;
  return `${lines} line${lines === 1 ? '' : 's'} · ${kb < 10 ? kb.toFixed(1) : Math.round(kb)} KB`;
});
const sourceHighlightRef = ref(null);
function syncSourceScroll(event) {
  if (!sourceHighlightRef.value) return;
  sourceHighlightRef.value.scrollTop = event.target.scrollTop;
  sourceHighlightRef.value.scrollLeft = event.target.scrollLeft;
}

const INLINE_TAGS = new Set(['title', 'a', 'abbr', 'b', 'br', 'code', 'em', 'font', 'i', 'img', 'small', 'span', 'strong', 'sub', 'sup', 'u', 's', 'strike', 'mark']);
const VOID_TAGS = new Set(['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr']);
const RAW_TAGS = new Set(['style', 'script', 'pre', 'textarea']);

// Puts each block-level tag on its own indented line; inline tags and text stay
// together on one line. Whitespace runs in text collapse to one space (as the
// browser renders them anyway); <style>/<pre> contents are kept as they are.
function formatHtml(src) {
  const tokens = String(src || '').split(/(<!--[\s\S]*?-->|<[^>]+>)/);
  const lines = [];
  let depth = 0;
  let line = '';
  const indent = () => '  '.repeat(Math.max(0, depth));
  const flush = () => {
    if (line.trim()) lines.push(indent() + line.trim());
    line = '';
  };
  for (let i = 0; i < tokens.length; i++) {
    const tok = tokens[i];
    if (!tok) continue;
    if (tok.startsWith('<!--') || /^<!/i.test(tok)) { flush(); lines.push(indent() + tok); continue; }
    if (!tok.startsWith('<')) {
      line += line ? tok.replace(/\s+/g, ' ') : tok.replace(/\s+/g, ' ').trimStart();
      continue;
    }
    const m = tok.match(/^<(\/?)([A-Za-z][\w:-]*)/);
    if (!m) { line += tok; continue; }
    const closing = m[1] === '/';
    const name = m[2].toLowerCase();
    if (INLINE_TAGS.has(name)) { line += tok; continue; }
    flush();
    if (closing) {
      depth--;
      lines.push(indent() + tok);
      continue;
    }
    lines.push(indent() + tok);
    if (VOID_TAGS.has(name) || tok.endsWith('/>')) continue;
    if (RAW_TAGS.has(name)) {
      // Copy everything up to the matching close tag unchanged
      let raw = '';
      while (i + 1 < tokens.length && !new RegExp(`^</${name}\\s*>$`, 'i').test(tokens[i + 1] || '')) {
        raw += tokens[++i];
      }
      if (raw.trim()) lines.push(raw.replace(/^\n+|\s+$/g, ''));
      if (i + 1 < tokens.length) lines.push(indent() + tokens[++i]);
      continue;
    }
    depth++;
  }
  flush();
  return lines.join('\n');
}
function formatSource() {
  sourceContent.value = formatHtml(sourceContent.value);
}

// Export default email structure for use in other components
function getDefaultEmailStructure() {
  return {
    blocks: [
      {
        id: 'header',
        type: 'header',
        data: {
          title: 'Newsletter Title',
          subtitle: 'Your weekly dose of updates',
          titleSize: '28px',
          subtitleSize: '14px',
          titleBold: false,
          textColor: '#ffffff',
          padding: '30px 12px',
          fullWidth: false,
          logo: '',
          logoAlt: '',
          logoUrl: '',
          logoAlignment: 'center',
          logoSize: '150px',
          logoPadding: '10px',
          blockBackground: '#c8102e'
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
          lineHeight: '1.6',
          padding: DEFAULT_CONTENT_PADDING,
          fullWidth: false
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
          copyright: '{{ current_year }} UH Population Health. All rights reserved.',
          textColor: '#ffffff',
          blockBackground: '#c8102e'
        },
        editable: true,
        locked: true
      }
    ],
    settings: {
      width: `${EMAIL_WIDTH}px`,
      backgroundColor: '#ffffff',
      contentBackgroundColor: '#ffffff',
      textColor: '#1f2937',
      fontFamily: 'Arial, sans-serif',
      linkColor: '#3b82f6'
    }
  };
}

// Block Management Functions
function generateBlockId() {
  return 'block-' + Date.now() + '-' + Math.random().toString(36).substr(2, 9);
}

function addBlock(blockType, insertIndex = null) {
  if (paletteDrawerOpen.value) closePaletteDrawer({ restoreFocus: false });
  if (blockType === 'footer') {
    // Only one footer is allowed. Adding another used to replace the existing
    // one (losing its content); point the user at it instead.
    const existing = emailBlocks.value.find(b => b.type === 'footer');
    if (existing) {
      selectBlock(existing.id);
      showNotice('This email already has a footer. Use its Edit button to change it.');
      nextTick(() => document.querySelector(`[data-block-id="${existing.id}"]`)?.scrollIntoView({ behavior: 'smooth', block: 'center' }));
      return;
    }
  }
  if (blockType === 'header' && emailBlocks.value.some(b => b.type === 'header')) {
    showNotice('This email already has a header. A second one was added above the footer; delete it if that was a mistake.', 'Undo', undo);
  }
  const newBlock = createBlock(blockType);
  if (blockType === 'footer') {
    // Ensure only one footer exists: remove existing footers, then append the new one at the end
    for (let i = emailBlocks.value.length - 1; i >= 0; i--) {
      if (emailBlocks.value[i].type === 'footer') {
        emailBlocks.value.splice(i, 1);
      }
    }
    emailBlocks.value.push(newBlock);
  } else if (insertIndex !== null) {
    emailBlocks.value.splice(insertIndex, 0, newBlock);
  } else {
    // Insert before footer if it exists (for non-footer blocks)
    const footerIndex = emailBlocks.value.findIndex(b => b.type === 'footer');
    if (footerIndex > -1) {
      emailBlocks.value.splice(footerIndex, 0, newBlock);
    } else {
      emailBlocks.value.push(newBlock);
    }
  }
  
  updateContent();
}

async function removeBlock(blockId) {
  const index = emailBlocks.value.findIndex(b => b.id === blockId);
  if (index > -1) {
    const block = emailBlocks.value[index];
    const label = blockTypes.find(t => t.type === block.type)?.label || 'Block';

    emailBlocks.value.splice(index, 1);
    // Clean up any editor instance tied to this block
    if (blockEditors.value[blockId]) {
      try { blockEditors.value[blockId].destroy(); } catch (e) {}
      delete blockEditors.value[blockId];
    }
    updateContent();
    showNotice(`${label} deleted.`, 'Undo', undo);
    // Uploaded images are cleaned up by the server on save (CampaignImagePruner)
  }
}

// Ensure a single footer exists, prefer the last one, and move it to the end
function dedupeAndNormalizeFooter() {
  const footerIndexes = emailBlocks.value
    .map((b, idx) => ({ type: b.type, idx }))
    .filter(x => x.type === 'footer')
    .map(x => x.idx);
  if (footerIndexes.length <= 1) return; // nothing to do

  // Keep the last footer; remove earlier ones
  const lastIdx = footerIndexes[footerIndexes.length - 1];
  for (let i = footerIndexes.length - 2; i >= 0; i--) {
    emailBlocks.value.splice(footerIndexes[i], 1);
  }
  // After removals, re-find the last footer and move it to the end if needed
  const currentFooterIdx = emailBlocks.value.findIndex(b => b.type === 'footer');
  if (currentFooterIdx > -1 && currentFooterIdx !== emailBlocks.value.length - 1) {
    const [footer] = emailBlocks.value.splice(currentFooterIdx, 1);
    emailBlocks.value.push(footer);
  }
}

function moveBlock(blockId, direction) {
  const index = emailBlocks.value.findIndex(b => b.id === blockId);
  if (index === -1) return;

  const newIndex = direction === 'up' ? index - 1 : index + 1;
  if (newIndex < 0 || newIndex >= emailBlocks.value.length) return;

  const [block] = emailBlocks.value.splice(index, 1);
  emailBlocks.value.splice(newIndex, 0, block);
  updateContent();
}

function updateBlockContent(blockId, content) {
  const block = emailBlocks.value.find(b => b.id === blockId);
  if (block) {
    block.content = content;
    updateContent();
  }
}

// ---- Undo / redo -------------------------------------------------------
// Snapshots of the block list. updateContent() runs after every change, so it
// records the previous state; content applied from outside (load, template)
// only resets the baseline.
const HISTORY_LIMIT = 50;
const undoStack = ref([]);
const redoStack = ref([]);
let lastSnapshot = null;
let restoringHistory = false;
// Open editor's live-preview session: { before: snapshot, lastPayload } (see startEditSession)
let editSession = null;
// What this builder last sent to v-model; the parent echoes it straight back
let lastEmittedStructure = null;
const editSessionActive = ref(false);
const snapshotBlocks = () => JSON.stringify(emailBlocks.value);

function markBaseline() {
  lastSnapshot = snapshotBlocks();
}

function recordHistory() {
  const snap = snapshotBlocks();
  if (!restoringHistory && lastSnapshot !== null && snap !== lastSnapshot) {
    undoStack.value.push(lastSnapshot);
    if (undoStack.value.length > HISTORY_LIMIT) undoStack.value.shift();
    redoStack.value = [];
  }
  lastSnapshot = snap;
}

function restoreSnapshot(snap) {
  restoringHistory = true;
  try {
    emailBlocks.value = JSON.parse(snap);
    selectedBlockId.value = null;
    updateContent();
  } finally {
    restoringHistory = false;
  }
}

function undo() {
  if (!undoStack.value.length) return;
  redoStack.value.push(snapshotBlocks());
  restoreSnapshot(undoStack.value.pop());
  hideNotice();
}

function redo() {
  if (!redoStack.value.length) return;
  undoStack.value.push(snapshotBlocks());
  restoreSnapshot(redoStack.value.pop());
}

// ---- Notice bar (short messages, optional action such as Undo) ------------
const notice = ref(null); // { text, actionLabel, action }
let noticeTimer = null;
function showNotice(text, actionLabel = null, action = null, ms = 8000) {
  clearTimeout(noticeTimer);
  notice.value = { text, actionLabel, action };
  noticeTimer = setTimeout(() => { notice.value = null; }, ms);
}
function hideNotice() {
  clearTimeout(noticeTimer);
  notice.value = null;
}

function updateContent() {
  if (isApplying.value) return;
  // While an editor previews changes live, the whole edit becomes one undo step
  // when it is saved (commitEditSession)
  if (!editSession) recordHistory();
  const structure = JSON.stringify(emailStructure.value);
  lastEmittedStructure = structure;
  emit('update:modelValue', structure);
  emit('update:html-content', finalHtmlContent.value);
}

// Drag and Drop Functions
function onDragStart(event, blockType) {
  draggedBlock.value = blockType;
  event.dataTransfer.effectAllowed = 'copy';
}

function onDragEnd() {
  // Clear any visual placeholder and dragged state
  dragOverIndex.value = null;
  draggedBlock.value = null;
  movingBlockId.value = null;
  columnDragOverIndex.value = null;
  canvasColumnHover.value = { blockId: null, colIdx: null };
}

function onDragOver(event, insertIndex = null) {
  event.preventDefault();
  event.dataTransfer.dropEffect = movingBlockId.value ? 'move' : 'copy';
  if (isDraggingBlock.value && insertIndex !== null) {
    dragOverIndex.value = insertIndex;
  }
}

function onDragEnter(insertIndex) {
  if (isDraggingBlock.value) {
    dragOverIndex.value = insertIndex;
  }
}

// Reorder: drag a block by its handle
function onBlockHandleDragStart(event, blockId) {
  movingBlockId.value = blockId;
  selectedBlockId.value = blockId;
  event.dataTransfer.effectAllowed = 'move';
  event.dataTransfer.setData('text/plain', blockId); // Firefox needs data to start a drag
  const el = event.target.closest?.('[data-block-id]');
  if (el) event.dataTransfer.setDragImage(el, 24, 16);
}

// Drop zones right before or after the block being moved would not move it
function isDropZoneShown(insertIndex) {
  if (draggedBlock.value || nestedDragging.value) return true;
  if (!movingBlockId.value) return false;
  const from = emailBlocks.value.findIndex(b => b.id === movingBlockId.value);
  return insertIndex !== from && insertIndex !== from + 1;
}

// insertIndex counts positions in the list before the block is taken out
function moveBlockTo(blockId, insertIndex) {
  const from = emailBlocks.value.findIndex(b => b.id === blockId);
  if (from < 0) return;
  const to = insertIndex > from ? insertIndex - 1 : insertIndex;
  if (to === from) return;
  const [block] = emailBlocks.value.splice(from, 1);
  emailBlocks.value.splice(to, 0, block);
  selectedBlockId.value = blockId;
  updateContent();
}

// Alt+Arrow on a focused block; keeps keyboard focus on the moved block
function moveBlockByKey(blockId, direction) {
  if (direction < 0) moveBlockUp(blockId); else moveBlockDown(blockId);
  nextTick(() => {
    emailCanvasRef.value?.querySelector(`[data-block-id="${blockId}"]`)?.focus();
  });
}

function onDragLeave(insertIndex) {
  // Only clear if we're leaving the currently highlighted zone
  if (dragOverIndex.value === insertIndex) {
    dragOverIndex.value = null;
  }
}

function onDrop(event, insertIndex = null) {
  event.preventDefault();
  if (nestedDragging.value) {
    const target = insertIndex !== null ? insertIndex : dragOverIndex.value;
    if (target !== null && target !== undefined) moveNestedOut(nestedDragging.value, target);
    nestedDragging.value = null;
    nestedDragOver.value = null;
    dragOverIndex.value = null;
    return;
  }
  if (movingBlockId.value) {
    const target = insertIndex !== null ? insertIndex : dragOverIndex.value;
    // Dropped somewhere other than a drop zone: leave the order alone
    if (target !== null && target !== undefined) moveBlockTo(movingBlockId.value, target);
    movingBlockId.value = null;
    dragOverIndex.value = null;
    return;
  }
  if (draggedBlock.value) {
    const targetIndex = insertIndex !== null ? insertIndex : (dragOverIndex.value ?? emailBlocks.value.length);
    addBlock(draggedBlock.value, targetIndex);
    draggedBlock.value = null;
    dragOverIndex.value = null;
  }
}

function onDropAt(event, insertIndex) {
  onDrop(event, insertIndex);
}

function clearDragOver() {
  dragOverIndex.value = null;
}

// Column drop zone handlers (for Columns Editor modal)
function onColumnDragOver(event, colIdx) {
  event.preventDefault();
  columnDragOverIndex.value = colIdx;
}

function onColumnDragLeave(colIdx) {
  if (columnDragOverIndex.value === colIdx) {
    columnDragOverIndex.value = null;
  }
}

function onColumnDrop(event, colIdx) {
  event.preventDefault();
  try {
    if (!draggedBlock.value) return;
    // Create a new block from the dragged type and take its rendered HTML
    const newBlock = createBlock(draggedBlock.value);
    // Remove padding for text blocks in columns
    if (newBlock.type === 'text' && newBlock.data) {
      newBlock.data.padding = '0';
      newBlock.content = getBlockHtml(newBlock.type, newBlock.data);
    }
    const html = newBlock?.content || '';
    const existing = columnsContent.value[colIdx] || '';
    // Append if existing content present, otherwise set
    columnsContent.value[colIdx] = existing ? existing + html : html;
  } finally {
    draggedBlock.value = null;
    columnDragOverIndex.value = null;
  }
}

// Canvas Columns DnD handlers (for drop zones on the email canvas)
// Only content blocks go inside a cell; Header, Footer and Columns dragged over a
// cell fall through to the canvas drop zones instead.
const canDropInCell = () => !!nestedDragging.value || NESTABLE_TYPES.includes(draggedBlock.value) || !!movingNestableBlock();
function onCanvasColumnDragOver(event, blockId, colIdx) {
  if (!canDropInCell()) return;
  event.preventDefault();
  canvasColumnHover.value = { blockId, colIdx };
}

function onCanvasColumnDragLeave(blockId, colIdx) {
  const cur = canvasColumnHover.value || {};
  if (cur.blockId === blockId && cur.colIdx === colIdx) {
    canvasColumnHover.value = { blockId: null, colIdx: null };
  }
}

function onCanvasColumnDrop(event, blockId, colIdx) {
  event.preventDefault();
  event.stopPropagation();
  try {
    const end = normalizeCells(emailBlocks.value.find(b => b.id === blockId)?.data).at(colIdx)?.items.length ?? 0;
    if (nestedDragging.value) moveNestedTo(nestedDragging.value, { blockId, colIdx, index: end });
    else if (movingNestableBlock()) moveBlockIntoCell(movingBlockId.value, { blockId, colIdx, index: end });
    else if (NESTABLE_TYPES.includes(draggedBlock.value)) insertIntoColumn(blockId, colIdx, draggedBlock.value);
    cellPicker.value = null;
  } finally {
    draggedBlock.value = null;
    nestedDragging.value = null;
    nestedDragOver.value = null;
    movingBlockId.value = null;
    dragOverIndex.value = null;
    canvasColumnHover.value = { blockId: null, colIdx: null };
  }
}

// ---- Columns block (merged with the old Table List) --------------------------
// One grid: `cols` columns (1-3) x `rowCount` rows. `columns` holds the cells row
// by row: cell i is row floor(i / cols), column i % cols. Old Columns data is a
// single row; old Table List blocks are converted when an email loads
// (tableListToColumns). Nested-item helpers below take a cell index.
const MAX_COLS = 3;
function gridShape(data = {}) {
  const cells = Array.isArray(data?.columns) ? data.columns : [];
  const cols = Math.min(MAX_COLS, Math.max(1, Number(data?.cols) || Number(data?.count) || cells.length || 2));
  const rows = Math.max(1, Number(data?.rowCount) || Math.ceil(cells.length / cols) || 1);
  return { cols, rows };
}
function normalizeCells(data = {}) {
  const { cols, rows } = gridShape(data);
  const src = Array.isArray(data?.columns) ? data.columns : [];
  return Array.from({ length: cols * rows }, (_, i) => {
    const c = src[i] || {};
    const items = Array.isArray(c.items) ? c.items : [];
    // If legacy content string exists and no items, convert to a single text item
    if (!items.length && typeof c.content === 'string' && c.content.trim() !== '') {
      return {
        items: [{ id: generateBlockId(), type: 'text', data: { content: c.content, background: 'transparent', padding: '15px 12px', fullWidth: false }, content: c.content }],
      };
    }
    return { items };
  });
}

function getNestedItem(blockId, colIdx, itemIndex) {
  const blk = emailBlocks.value.find(b => b.id === blockId);
  if (!blk) return null;
  const cols = normalizeCells(blk.data);
  return (cols[colIdx]?.items || [])[itemIndex] || null;
}

function updateNestedItem(blockId, colIdx, itemIndex, newDataPartial) {
  const blkIdx = emailBlocks.value.findIndex(b => b.id === blockId);
  if (blkIdx === -1) return;
  const blk = emailBlocks.value[blkIdx];
  const cols = normalizeCells(blk.data);
  const items = cols[colIdx].items;
  if (!items || !items[itemIndex]) return;
  const item = items[itemIndex];
  item.data = { ...(item.data || {}), ...(newDataPartial || {}) };
  item.content = getBlockHtml(item.type, item.data, item.type === 'image' ? { slotWidth: columnCellWidth(blk.data, colIdx) } : {});
  updateBlockData(blockId, { columns: cols });
}

// Uploaded image files are not deleted here: the server removes files the saved
// campaign no longer uses when it is saved (CampaignImagePruner), so undo, a
// duplicate, or leaving without saving never ends up with a broken image.
function removeNestedItem(blockId, colIdx, itemIndex) {
  const blkIdx = emailBlocks.value.findIndex(b => b.id === blockId);
  if (blkIdx === -1) return;
  const blk = emailBlocks.value[blkIdx];
  const cols = normalizeCells(blk.data);
  const item = cols[colIdx].items[itemIndex];
  if (!item) return;
  cols[colIdx].items.splice(itemIndex, 1);
  updateBlockData(blockId, { columns: cols });
  const label = blockTypes.find(t => t.type === item.type)?.label || 'Item';
  showNotice(`${label} deleted.`, 'Undo', undo);
}

// ---- Moving items between cells, Columns blocks and the email itself -------
// Items in a cell and top-level blocks have the same shape ({ id, type, data,
// content}); only Text changes, since in a cell it has no padding of its own.
function setCellsQuiet(blk, cols) {
  blk.data = { ...(blk.data || {}), columns: cols };
  blk.content = getBlockHtml(blk.type, blk.data);
}
function asCellItem(b) {
  const data = { ...(b.data || {}) };
  if (b.type === 'text') data.padding = '0';
  return { id: b.id, type: b.type, data, content: getBlockHtml(b.type, data) };
}
function asTopLevelBlock(it) {
  const data = { ...(it.data || {}) };
  if (it.type === 'text') data.padding = createBlock('text').data.padding;
  // A heading read back from a cell's HTML has no padding of its own
  if (it.type === 'heading' && (!data.padding || data.padding === '0')) data.padding = createBlock('heading').data.padding;
  return { id: it.id, type: it.type, data, content: getBlockHtml(it.type, data) };
}
// The top-level block being dragged, when it is one that can go in a cell
function movingNestableBlock() {
  const b = movingBlockId.value && emailBlocks.value.find(x => x.id === movingBlockId.value);
  return b && NESTABLE_TYPES.includes(b.type) ? b : null;
}
// src { blockId, colIdx, index } -> dst { blockId, colIdx, index }; dst.index
// counts positions before the item is taken out. One undo step.
function moveNestedTo(src, dst) {
  const sBlk = emailBlocks.value.find(b => b.id === src.blockId);
  const dBlk = emailBlocks.value.find(b => b.id === dst.blockId);
  if (!sBlk || !dBlk) return;
  const sCols = normalizeCells(sBlk.data);
  const sItems = sCols[src.colIdx]?.items;
  if (!sItems?.[src.index]) return;
  let to = dst.index;
  if (src.blockId === dst.blockId && src.colIdx === dst.colIdx) {
    if (to > src.index) to -= 1;
    if (to === src.index) return;
  }
  const [it] = sItems.splice(src.index, 1);
  const dCols = src.blockId === dst.blockId ? sCols : normalizeCells(dBlk.data);
  const dItems = dCols[dst.colIdx]?.items;
  if (!dItems) { sItems.splice(src.index, 0, it); return; }
  to = Math.max(0, Math.min(to, dItems.length));
  dItems.splice(to, 0, it);
  setCellsQuiet(sBlk, sCols);
  if (dBlk !== sBlk) setCellsQuiet(dBlk, dCols);
  lastDroppedByBlock.value[dst.blockId] = { colIdx: dst.colIdx, itemIndex: to };
  selectedBlockId.value = dst.blockId;
  updateContent();
}
// A cell item becomes a block of the email at insertIndex
function moveNestedOut(src, insertIndex) {
  const sBlk = emailBlocks.value.find(b => b.id === src.blockId);
  if (!sBlk) return;
  const sCols = normalizeCells(sBlk.data);
  const sItems = sCols[src.colIdx]?.items;
  if (!sItems?.[src.index]) return;
  const [it] = sItems.splice(src.index, 1);
  setCellsQuiet(sBlk, sCols);
  const at = Math.max(0, Math.min(insertIndex, emailBlocks.value.length));
  emailBlocks.value.splice(at, 0, asTopLevelBlock(it));
  selectedBlockId.value = it.id;
  updateContent();
}
// A block of the email goes into a cell
function moveBlockIntoCell(blockId, dst) {
  const from = emailBlocks.value.findIndex(b => b.id === blockId);
  const dBlk = emailBlocks.value.find(b => b.id === dst.blockId);
  if (from < 0 || !dBlk || blockId === dst.blockId) return;
  const block = emailBlocks.value[from];
  if (!NESTABLE_TYPES.includes(block.type)) return;
  const dCols = normalizeCells(dBlk.data);
  const dItems = dCols[dst.colIdx]?.items;
  if (!dItems) return;
  emailBlocks.value.splice(from, 1);
  const to = Math.max(0, Math.min(dst.index, dItems.length));
  dItems.splice(to, 0, asCellItem(block));
  setCellsQuiet(dBlk, dCols);
  lastDroppedByBlock.value[dst.blockId] = { colIdx: dst.colIdx, itemIndex: to };
  selectedBlockId.value = dst.blockId;
  updateContent();
}

// Item toolbar arrows: up/down inside the cell, prev/next to the end of the
// neighbouring cell. Focus follows the item so the arrows can be pressed again.
function moveNestedByStep(blockId, colIdx, index, dir) {
  const blk = emailBlocks.value.find(b => b.id === blockId);
  if (!blk) return;
  const cells = normalizeCells(blk.data);
  const id = cells[colIdx]?.items[index]?.id;
  let dst;
  if (dir === 'up') dst = { blockId, colIdx, index: index - 1 };
  else if (dir === 'down') dst = { blockId, colIdx, index: index + 2 };
  else {
    const c = colIdx + (dir === 'prev' ? -1 : 1);
    if (c < 0 || c >= cells.length) return;
    dst = { blockId, colIdx: c, index: cells[c].items.length };
  }
  moveNestedTo({ blockId, colIdx, index }, dst);
  nextTick(() => document.querySelector(`[data-nested-id="${id}"] [data-nested-move="${dir}"]`)?.focus()
    || document.querySelector(`[data-nested-id="${id}"] [data-nested-move]`)?.focus());
}
// Nested drag handlers
function onNestedDragStart(event, blockId, colIdx, index) {
  event.stopPropagation();
  nestedDragging.value = { blockId, colIdx, index };
  event.dataTransfer.effectAllowed = 'move';
  event.dataTransfer.setData('text/plain', 'nested'); // Firefox needs data to start a drag
}

function onNestedDragOver(event, blockId, colIdx, index) {
  if (!canDropInCell()) return;
  event.preventDefault();
  event.stopPropagation();
  nestedDragOver.value = { blockId, colIdx, index };
}

function onNestedDrop(event, blockId, colIdx, index) {
  event.preventDefault();
  event.stopPropagation();
  // Move an existing item here (same cell, another cell or another Columns block)
  if (nestedDragging.value) {
    moveNestedTo(nestedDragging.value, { blockId, colIdx, index });
    nestedDragging.value = null;
    nestedDragOver.value = null;
    dragOverIndex.value = null;
    canvasColumnHover.value = { blockId: null, colIdx: null };
    return;
  }
  // Move a block of the email into the cell
  if (movingNestableBlock()) {
    moveBlockIntoCell(movingBlockId.value, { blockId, colIdx, index });
    movingBlockId.value = null;
    nestedDragOver.value = null;
    dragOverIndex.value = null;
    canvasColumnHover.value = { blockId: null, colIdx: null };
    return;
  }
  // Insert a new block at this position
  if (NESTABLE_TYPES.includes(draggedBlock.value)) {
    const newBlock = createBlock(draggedBlock.value);
    const blkIdx = emailBlocks.value.findIndex(b => b.id === blockId);
    if (blkIdx !== -1) {
      const blk = emailBlocks.value[blkIdx];
      const cols = normalizeCells(blk.data);
      const arr = cols[colIdx].items;
      const item = { id: generateBlockId(), type: newBlock.type, data: newBlock.data, content: newBlock.content };
      const safeIndex = Math.max(0, Math.min(index, arr.length));
      arr.splice(safeIndex, 0, item);
      lastDroppedByBlock.value[blockId] = { colIdx, itemIndex: safeIndex };
      updateBlockData(blockId, { columns: cols });
    }
    draggedBlock.value = null;
  }
}

function onNestedDragEnd() {
  nestedDragging.value = null;
  nestedDragOver.value = null;
  dragOverIndex.value = null;
  canvasColumnHover.value = { blockId: null, colIdx: null };
}

// Open nested item editor
function openNestedEditor(blockId, colIdx, itemIndex) {
  const item = getNestedItem(blockId, colIdx, itemIndex);
  if (!item) return;
  finishActiveEdit();
  editingNested.value = { blockId, colIdx, itemIndex };
  if (item.type === 'text' || item.type === 'heading') {
    textModalContent.value = item.data?.content || '';
    showTextEditor.value = true;
  } else if (item.type === 'image') {
    imageCropModified.value = false;
    showImageUpload.value = true;
    loadImageSettings(item.data); // also loads the image (and finds it in the library)
  } else if (item.type === 'button') {
    loadButtonEditor(item.data);
    showButtonEditor.value = true;
  } else {
    // Fallback: treat as text content
    textModalContent.value = item.data?.content || item.content || '';
    showTextEditor.value = true;
  }
}

// Helper: get normalized items for a block's column index (0-based)
function columnsItems(block, zeroBasedColIdx) {
  try {
    const cols = normalizeCells(block?.data);
    const arr = cols[zeroBasedColIdx]?.items;
    return Array.isArray(arr) ? arr : [];
  } catch (e) {
    return [];
  }
}

// Open last nested item in a specific column, or open Columns modal if none
function openLastNestedOrColumns(block, colIdx) {
  try {
    const items = columnsItems(block, colIdx);
    if (items.length > 0) {
      openNestedEditor(block.id, colIdx, items.length - 1);
    } else {
      openColumnsEditor(block);
    }
  } catch (e) {}
}

// Open last nested item across both columns; fallback to Columns modal
function openLastNestedAcross(block) {
  try {
    // Prefer the last dropped item if available
    const last = lastDroppedByBlock.value?.[block.id];
    if (last) {
      const items = columnsItems(block, last.colIdx);
      if (items && items[last.itemIndex]) {
        openNestedEditor(block.id, last.colIdx, last.itemIndex);
        return;
      }
    }
    // Last item of the right-most column that has content
    const count = normalizeCells(block.data).length;
    for (let c = count - 1; c >= 0; c--) {
      const items = columnsItems(block, c);
      if (items.length > 0) {
        openNestedEditor(block.id, c, items.length - 1);
        return;
      }
    }
    openColumnsEditor(block);
  } catch (e) {}
}

const columnLayout = ref('50-50');
const columnStack = ref(true);
const gridRowCount = ref(1);
const gridRowLines = ref(false);
const gridAlign = ref('center');
const gridValign = ref('top');
const COLUMN_LAYOUTS = [
  { value: '50-50', label: 'Equal' },
  { value: '67-33', label: 'Wide left' },
  { value: '33-67', label: 'Wide right' },
];
// Block types that can go inside a column or table cell
const NESTABLE_TYPES = ['heading', 'text', 'image', 'button', 'divider', 'spacer'];

function openColumnsEditor(block) {
  if (activeEditorKey.value !== null && activeEditorKey.value !== 'columns') finishActiveEdit();
  editingBlock.value = block.id;
  columnGap.value = block.data?.gap || '20px';
  columnItemGap.value = block.data?.itemGap ?? DEFAULT_CELL_ITEM_GAP;
  const shape = gridShape(block.data);
  columnCount.value = shape.cols;
  gridRowCount.value = shape.rows;
  columnLayout.value = block.data?.ratio || '50-50';
  columnStack.value = block.data?.stackOnMobile ?? true;
  gridRowLines.value = !!block.data?.rowLines;
  gridAlign.value = block.data?.align || 'center';
  gridValign.value = block.data?.valign || 'top';
  showColumnEditor.value = true;
}

// Column widths (as CSS widths) for a columns block
function gridWidths(data = {}) {
  const { cols } = gridShape(data);
  if (Array.isArray(data.widths) && data.widths.length === cols) return data.widths;
  if (cols === 1) return ['100%'];
  if (cols === 3) return ['33.33%', '33.33%', '33.34%'];
  return data.ratio === '67-33' ? ['67%', '33%'] : data.ratio === '33-67' ? ['33%', '67%'] : ['50%', '50%'];
}
// ---- Real pixel widths (for Outlook's width attribute and image derives) ------
// These mirror getBlockHtml's paddings and column math.
// Horizontal padding (px) of a padding shorthand; non-px values count as 0
function hPadding(css) {
  const px = (t) => {
    if (t === '0') return 0;
    const m = /^(\d+(?:\.\d+)?)px$/i.exec(t || '');
    return m ? parseFloat(m[1]) : 0;
  };
  const v = String(css ?? '').trim().split(/\s+/).filter(Boolean).map(px);
  if (v.length === 1) return 2 * v[0];
  if (v.length === 2 || v.length === 3) return 2 * v[1];
  if (v.length >= 4) return v[1] + v[3];
  return 0;
}
// Content width (px) of one cell of a Columns block
function columnCellWidth(blockData, cellIdx, slot = EMAIL_WIDTH) {
  const data = blockData || {};
  const { cols } = gridShape(data);
  const inner = slot - (data.fullWidth ? 0 : hPadding(data.padding || '15px 12px'));
  const c = (Number(cellIdx) || 0) % cols;
  let w = inner * (parseFloat(gridWidths(data)[c]) || 100 / cols) / 100;
  let gapPx = 20;
  const gm = String(data.gap || '20px').match(/^(\d+)px$/);
  if (gm) gapPx = Math.max(0, parseInt(gm[1], 10));
  const halfGap = Math.round(gapPx / 2);
  w -= data.rowLines ? 24 : (c > 0 ? halfGap : 0) + (c < cols - 1 ? halfGap : 0);
  return Math.max(1, Math.floor(w));
}
// Rendered width (px) of an image block whose width is a %, else null
function imagePixelWidth(data, slot = EMAIL_WIDTH) {
  const d = data || {};
  const inner = slot - (d.fullWidth ? 0 : hPadding(d.padding || '0 35px'));
  const m = /^(\d{1,3})%$/.exec(String(d.width ?? '').trim());
  if (!m) return null;
  return Math.max(1, Math.round(inner * parseInt(m[1], 10) / 100));
}

// Grid template for the canvas preview of a columns block
function columnsGridTemplate(block) {
  return gridWidths(block.data || {}).map((w) => `minmax(0, ${parseFloat(w) || 1}fr)`).join(' ');
}

// Rebuild the cells for a new shape. Removed columns' blocks move into the last
// remaining column of the same row; removed rows are dropped (Cancel / Undo restore them).
function reshapeCells(data, newCols, newRows) {
  const { cols, rows } = gridShape(data);
  const cells = JSON.parse(JSON.stringify(normalizeCells(data)));
  const out = [];
  for (let r = 0; r < newRows; r++) {
    for (let c = 0; c < newCols; c++) out.push(r < rows && c < cols ? cells[r * cols + c] : { items: [] });
  }
  if (newCols < cols) {
    for (let r = 0; r < Math.min(rows, newRows); r++) {
      for (let c = newCols; c < cols; c++) out[r * newCols + newCols - 1].items.push(...cells[r * cols + c].items);
    }
  }
  return out;
}
function setGridShape(blockId, newCols, newRows) {
  // A grid button on the canvas is its own step: save and close any open
  // settings first, so the change gets its own Undo (undo is off mid-edit)
  if (activeEditorKey.value) finishActiveEdit();
  const blk = emailBlocks.value.find((b) => b.id === blockId);
  if (!blk) return;
  const cols = Math.min(MAX_COLS, Math.max(1, newCols));
  const rows = Math.max(1, newRows);
  // This block's settings are open: keep their column / row counts in step
  if (showColumnEditor.value && editingBlock.value === blockId) {
    columnCount.value = cols;
    gridRowCount.value = rows;
  }
  updateBlockData(blockId, { cols, rowCount: rows, columns: reshapeCells(blk.data || {}, cols, rows) });
}
function addGridColumn(blockId) {
  const blk = emailBlocks.value.find((b) => b.id === blockId);
  const { cols, rows } = gridShape(blk?.data);
  if (cols < MAX_COLS) setGridShape(blockId, cols + 1, rows);
}
function removeGridColumn(blockId) {
  const blk = emailBlocks.value.find((b) => b.id === blockId);
  const { cols, rows } = gridShape(blk?.data);
  if (cols <= 1) return;
  const moved = normalizeCells(blk.data).filter((_, i) => i % cols === cols - 1).reduce((n, cell) => n + cell.items.length, 0);
  setGridShape(blockId, cols - 1, rows);
  showNotice(moved ? 'Column removed; its blocks moved into the column to its left.' : 'Column removed.', 'Undo', undo);
}
function addGridRow(blockId) {
  const blk = emailBlocks.value.find((b) => b.id === blockId);
  const { cols, rows } = gridShape(blk?.data);
  setGridShape(blockId, cols, rows + 1);
}
async function removeGridRow(blockId) {
  const blk = emailBlocks.value.find((b) => b.id === blockId);
  const { cols, rows } = gridShape(blk?.data);
  if (rows <= 1) return;
  const count = normalizeCells(blk.data).slice((rows - 1) * cols).reduce((n, cell) => n + cell.items.length, 0);
  if (count && !(await confirmDialog(`The last row has ${count} ${count === 1 ? 'block' : 'blocks'}. Remove the row and ${count === 1 ? 'it' : 'them'}?`, { danger: true, title: 'Remove row', confirmText: 'Remove row' }))) return;
  setGridShape(blockId, cols, rows - 1);
  showNotice('Row removed.', 'Undo', undo);
}

// Add a block to a column (used by drag-and-drop and the cell dropzone picker)
function insertIntoColumn(blockId, colIdx, type) {
  const blk = emailBlocks.value.find(b => b.id === blockId);
  if (!blk || !type) return -1;
  const newBlock = createBlock(type);
  const cols = normalizeCells(blk.data);
  // Remove padding for text blocks in columns
  if (newBlock.type === 'text' && newBlock.data) {
    newBlock.data.padding = '0';
    newBlock.content = getBlockHtml(newBlock.type, newBlock.data);
  }
  cols[colIdx].items.push({ id: generateBlockId(), type: newBlock.type, data: newBlock.data, content: newBlock.content });
  const itemIndex = cols[colIdx].items.length - 1;
  lastDroppedByBlock.value[blockId] = { colIdx, itemIndex };
  updateBlockData(blockId, { columns: cols });
  return itemIndex;
}

// Each cell's dropzone: drop a block from the block list on it, or click it to
// pick a block from tiles shown in its place (keyboard, touch, drawer layout).
const cellPicker = ref(null); // { blockId, cellIdx }
const isCellPickerOpen = (blockId, cellIdx) => cellPicker.value?.blockId === blockId && cellPicker.value?.cellIdx === cellIdx;
function openCellPicker(blockId, cellIdx) {
  cellPicker.value = { blockId, cellIdx };
  nextTick(() => document.querySelector(`[data-cell-picker="${blockId}-${cellIdx}"] button`)?.focus());
}
function closeCellPicker({ restoreFocus = false } = {}) {
  const cur = cellPicker.value;
  if (!cur) return;
  cellPicker.value = null;
  if (restoreFocus) nextTick(() => document.querySelector(`[data-cell-dropzone="${cur.blockId}-${cur.cellIdx}"]`)?.focus());
}
function addToCellFromPicker(blockId, colIdx, type) {
  cellPicker.value = null;
  const itemIndex = insertIntoColumn(blockId, colIdx, type);
  // Content blocks open their editor straight away
  if (itemIndex > -1 && ['heading', 'text', 'image', 'button'].includes(type)) {
    nextTick(() => openNestedEditor(blockId, colIdx, itemIndex));
  }
}

// --- Padding Normalization Utilities ---
const OLD_TEXT_PADDINGS = new Set(['15px 12px', '15px 50px']);
const OLD_HEADING_PADDINGS = new Set(['15px 12px']);
const OLD_IMAGE_PADDINGS = new Set(['15px 12px', '20px 12px']);

function normalizePaddingForBlockType(type, data) {
  if (!data) return data;
  const out = { ...data };
  if (type === 'text') {
    if (!out.padding || OLD_TEXT_PADDINGS.has(String(out.padding))) {
      out.padding = '15px 35px';
    }
  } else if (type === 'heading') {
    if (!out.padding || OLD_HEADING_PADDINGS.has(String(out.padding))) {
      out.padding = '15px 35px';
    }
  } else if (type === 'image') {
    const isFull = !!out.fullWidth;
    const target = isFull ? '0' : '0 35px';
    if (!out.padding || OLD_IMAGE_PADDINGS.has(String(out.padding))) {
      out.padding = target;
    }
  }
  return out;
}

// Returns true if any change was made. Also regenerates block/item content if changed.
function normalizeAllPaddings() {
  let changed = false;
  const blocks = emailBlocks.value || [];
  for (let i = 0; i < blocks.length; i++) {
    const b = blocks[i];
    if (!b) continue;
    // Normalize top-level
    const newData = normalizePaddingForBlockType(b.type, b.data || {});
    if (JSON.stringify(newData) !== JSON.stringify(b.data || {})) {
      b.data = newData;
      b.content = getBlockHtml(b.type, b.data || {});
      changed = true;
    }
    // Normalize nested items inside columns
    if (b.type === 'columns') {
      const cols = normalizeCells(b.data);
      let nestedChanged = false;
      for (let c = 0; c < cols.length; c++) {
        const items = cols[c]?.items || [];
        for (let j = 0; j < items.length; j++) {
          const it = items[j];
          const nd = normalizePaddingForBlockType(it.type, it.data || {});
          if (JSON.stringify(nd) !== JSON.stringify(it.data || {})) {
            it.data = nd;
            it.content = getBlockHtml(it.type, it.data);
            nestedChanged = true;
          }
        }
      }
      if (nestedChanged) {
        b.data = { ...(b.data || {}), columns: cols };
        b.content = getBlockHtml(b.type, b.data || {});
        changed = true;
      }
    }
  }
  return changed;
}

// Template Functions
function loadTemplate(template) {
  console.log('Loading template:', template);
  
  if (template.content) {
    console.log('Template content type:', typeof template.content);
    console.log('Template content:', template.content);
    
    try {
      let parsed;
      if (typeof template.content === 'string') {
        parsed = JSON.parse(template.content);
      } else {
        parsed = template.content;
      }
      
      console.log('Parsed content:', parsed);
      
      if (parsed.blocks && Array.isArray(parsed.blocks)) {
        console.log('Found blocks structure, loading', parsed.blocks.length, 'blocks');
        // Ensure each block has proper structure and regenerate IDs
        emailBlocks.value = parsed.blocks.map(normalizeLegacyBlock).map((block) => {
          const newId = generateBlockId();
          return {
            id: newId,
            type: block.type || 'text',
            content: block.content || getBlockHtml(block.type || 'text', block.data || {}),
            data: block.data || {},
            editable: block.editable !== false,
            locked: block.locked || false
          };
        });
        // Normalize duplicate footers and move footer to the end
        dedupeAndNormalizeFooter();
      } else {
        console.log('No blocks structure found, parsing HTML content');
        // Parse HTML content and try to split into meaningful blocks
        const htmlContent = template.html_content || parsed || template.content;
        console.log('HTML content to parse:', htmlContent);
        emailBlocks.value = parseHtmlIntoBlocks(htmlContent);
        // Normalize duplicate footers and move footer to the end
        dedupeAndNormalizeFooter();
      }
    } catch (e) {
      console.log('JSON parse failed:', e);
      // Parse HTML content and try to split into meaningful blocks
      const htmlContent = template.html_content || template.content;
      console.log('Fallback HTML content:', htmlContent);
      emailBlocks.value = parseHtmlIntoBlocks(htmlContent);
      // Normalize duplicate footers and move footer to the end
      dedupeAndNormalizeFooter();
    }
  }
  
  console.log('Final emailBlocks:', emailBlocks.value);
  // Emit selected template to allow parent to react (e.g., override from name/email)
  try { emit('template-selected', template); } catch (e) {}
  showTemplates.value = false;
  updateContent();
}

// Helper function to parse HTML content into individual blocks
function parseHtmlIntoBlocks(htmlContent) {
  
  if (!htmlContent) return [];
  
  const blocks = [];
  const tempDiv = document.createElement('div');
  if (/<(html|head|body)[\s>]/i.test(htmlContent)) {
    // innerHTML on a <div> drops <html>/<head>/<body> and would turn <meta>,
    // <title>, <style> into blocks; only the body is email content
    tempDiv.innerHTML = new DOMParser().parseFromString(htmlContent, 'text/html').body.innerHTML;
  } else {
    tempDiv.innerHTML = htmlContent;
  }


  // Helper: safe style reads without throwing
  const safeStyle = (el, prop, fallback) => {
    try {
      const s = (el && typeof getComputedStyle === 'function') ? getComputedStyle(el) : null;
      return (s && s[prop]) ? s[prop] : (fallback ?? undefined);
    } catch (e) {
      return fallback;
    }
  };

  // --- Content detection helpers (element itself counts, not only descendants) ---
  const WRAPPER_TAGS = ['div', 'section', 'main', 'table', 'tbody', 'tr', 'td'];
  const TABLE_TAGS = ['table', 'tbody', 'tr', 'td'];
  const IGNORED_LAYOUT_TAGS = ['div', 'p', 'span', 'a', 'br'];
  const MEANINGFUL_SELECTOR =
    'hr,table,ul,ol,iframe,video,svg,object,embed,form,button,select,textarea,input,img';
  const isImgElement = (el) => el?.tagName?.toLowerCase() === 'img';
  const imageCount = (el) =>
    (isImgElement(el) ? 1 : 0) +
    (el.querySelectorAll ? el.querySelectorAll('img').length : 0);
  const firstImg = (el) => (isImgElement(el) ? el : el.querySelector?.('img') || null);
  const hasVisibleText = (el) =>
    ((el?.textContent || '').replace(/\u00a0/g, ' ').trim().length > 0);
  // Pure container-of-containers that are safe to unwrap. Newsletter containers
  // and table layout chains always qualify; other wrappers must carry no text
  // or images at any depth (descendant content counts, not only direct text).
  const isStructuralWrapper = (el) => {
    const t = el?.tagName?.toLowerCase();
    if (!WRAPPER_TAGS.includes(t)) return false;
    if (el.classList?.contains('header-block')) return false;
    if (el.classList?.contains('newsletter-container')) return true;
    const kids = Array.from(el.children || []);
    if (TABLE_TAGS.includes(t))
      return kids.every((k) => TABLE_TAGS.includes(k.tagName?.toLowerCase()));
    if (hasVisibleText(el) || imageCount(el) > 0) return false;
    return kids.every((k) => WRAPPER_TAGS.includes(k.tagName?.toLowerCase()));
  };
  // Meaningful content other than the given img; empty layout wrappers are
  // transparent and a wrapper that contains the img is recursed into so
  // siblings of the img (e.g. <hr>) are still seen.
  const hasContentBesides = (node, imgEl) =>
    Array.from(node.children || []).some((k) => {
      if (k === imgEl) return false;
      const t = k.tagName?.toLowerCase();
      if (!IGNORED_LAYOUT_TAGS.includes(t)) return true;
      if (imgEl && k.contains?.(imgEl)) return hasContentBesides(k, imgEl);
      return hasVisibleText(k) || !!k.querySelector?.(MEANINGFUL_SELECTOR);
    });
  const isImageOnly = (el) =>
    imageCount(el) === 1 && !hasVisibleText(el) && !hasContentBesides(el, firstImg(el));

  // Unwrap common wrappers (html/body/single container/table wrappers)
  let root = tempDiv;
  // html -> body
  if (root.children.length === 1 && root.children[0].tagName?.toLowerCase() === 'html') {
    root = root.children[0];
    const body = root.querySelector('body');
    if (body) root = body;
  }
  // Iteratively unwrap single-child containers to reach meaningful children.
  // Content-bearing wrappers (text, images, mixed content, header-block) are
  // kept whole so their layout (padding/background) and inner markup survive.
  let unwraps = 0;
  while (unwraps < 5 && root.children && root.children.length === 1) {
    const only = root.children[0];
    const t = only.tagName?.toLowerCase();
    if (WRAPPER_TAGS.includes(t) && isStructuralWrapper(only)) {
      root = only;
      unwraps++;
    } else {
      break;
    }
  }

  // Build candidate elements depending on wrapper type
  let candidates = [];
  const tag = root.tagName?.toLowerCase();
  if (tag === 'table') {
    // Prefer rows as units
    candidates = Array.from(root.querySelectorAll(':scope > tbody > tr, :scope > tr'));
  } else if (tag === 'tbody') {
    candidates = Array.from(root.querySelectorAll(':scope > tr'));
  } else if (tag === 'tr') {
    candidates = Array.from(root.querySelectorAll(':scope > td'));
  } else if (tag === 'td') {
    candidates = Array.from(root.children);
  } else {
    candidates = Array.from(root.children);
  }


  if (candidates.length === 0) {
    // As a fallback, treat full HTML as a single text block
    return [{
      id: generateBlockId(),
      type: 'text',
      content: htmlContent,
      data: { content: htmlContent },
      editable: true,
      locked: false
    }];
  }

  // If still a single giant wrapper, try one level deeper split by significant nodes (e.g., sections within a div).
  // Never split content-bearing elements (paragraphs, headings, mixed divs, header-block).
  if (candidates.length === 1) {
    const deeper = candidates[0];
    const deepTag = deeper.tagName?.toLowerCase();
    let deepChildren = [];
    if (deepTag === 'table') {
      deepChildren = Array.from(deeper.querySelectorAll(':scope > tbody > tr, :scope > tr'));
    } else if (deepTag === 'tbody') {
      deepChildren = Array.from(deeper.querySelectorAll(':scope > tr'));
    } else if (deepTag === 'tr') {
      deepChildren = Array.from(deeper.querySelectorAll(':scope > td'));
    } else {
      deepChildren = Array.from(deeper.children);
    }
    if (deepChildren.length > 1 && isStructuralWrapper(deeper)) {
      candidates = deepChildren;
    }
  }

  // Special handling for newsletter containers - look for direct children that are content blocks
  if (candidates.length <= 8 && candidates.length > 0) {
    
    // Check each candidate for newsletter container
    for (let i = 0; i < candidates.length; i++) {
      const candidate = candidates[i];
      
      if (candidate.classList?.contains('newsletter-container')) {
        if (candidate.children.length > 1) {
          candidates = Array.from(candidate.children);
          break;
        }
      }
      
      // Also check if this candidate contains a newsletter container
      const nestedContainer = candidate.querySelector('.newsletter-container');
      if (nestedContainer) {
        if (nestedContainer.children.length > 1) {
          candidates = Array.from(nestedContainer.children);
          break;
        }
      }
    }
  }

  // Detection helpers
  const isButtonLike = (el) => {
    const link = el.querySelector('a');
    if (!link) return false;
    const cls = (link.getAttribute('class') || '').toLowerCase();
    const style = (link.getAttribute('style') || '').toLowerCase();
    const role = (link.getAttribute('role') || '').toLowerCase();
    return (
      role === 'button' ||
      cls.includes('btn') || cls.includes('button') ||
      style.includes('inline-block') || style.includes('padding') || style.includes('background')
    );
  };

  candidates.forEach((element) => {
    const tagName = element.tagName?.toLowerCase() || 'div';
    const innerHTML = element.innerHTML || '';
    const outerHTML = element.outerHTML || innerHTML || '';
    const explicitHeader = !!element.classList?.contains('header-block');
    const imageOnly = isImageOnly(element);
    // Elements that bear images but are not pure image blocks fall through to
    // text so embedded images are never dropped by the heuristics below.
    const imageBearing = imageCount(element) > 0 && !imageOnly;

    const onlyHeading = !explicitHeader && !imageBearing ? element.querySelector('h1, h2, h3, h4, h5, h6') : null;
    if (onlyHeading && (element.textContent || '').trim() === (onlyHeading.textContent || '').trim()) {
      // A lone h1-h6 (what a Heading block renders) is a heading, not a header
      const level = Math.min(3, Number(onlyHeading.tagName[1]) || 2);
      const align = (element.style?.textAlign || onlyHeading.style?.textAlign || '').trim();
      blocks.push({
        id: generateBlockId(),
        type: 'heading',
        content: outerHTML,
        data: {
          content: onlyHeading.innerHTML,
          level,
          fontSize: onlyHeading.style?.fontSize || ({ 1: '28px', 2: '22px', 3: '18px' })[level],
          ...(element.style?.padding ? { padding: element.style.padding } : {}),
          ...(['left', 'center', 'right'].includes(align) ? { align } : {}),
          ...((onlyHeading.style?.color || element.style?.color) ? { color: onlyHeading.style.color || element.style.color } : {}),
        },
        editable: true,
        locked: false
      });
    } else if (explicitHeader || (!imageBearing && element.querySelector('h1, h2, h3, h4, h5, h6'))) {
      // Header-like (explicit .header-block always wins, incl. logo images)
      const heading = element.querySelector('h1, h2, h3, h4, h5, h6');
      const title = heading?.textContent?.trim() || '';
      const subtitle = (element.textContent || '').replace(title, '').trim();
      blocks.push({
        id: generateBlockId(),
        type: 'header',
        content: outerHTML,
        data: {
          title,
          subtitle,
          background: safeStyle(element, 'backgroundColor', '#c8102e'),
          textColor: safeStyle(element, 'color', '#ffffff')
        },
        editable: true,
        locked: false
      });
    } else if (imageOnly) {
      const img = firstImg(element);
      const imgStyle = img?.style || {};
      blocks.push({
        id: generateBlockId(),
        type: 'image',
        content: outerHTML,
        data: {
          src: img?.getAttribute('src') || '',
          alt: img?.getAttribute('alt') || 'Image',
          width: img?.getAttribute('width') || imgStyle.width || '100%',
          height: img?.getAttribute('height') || imgStyle.height || 'auto',
          class: img?.getAttribute('class') || '',
          style: img?.getAttribute('style') || '',
          // Keep authored wrapper padding (e.g. <div style="padding:..">),
          // not the img's own padding.
          ...(!isImgElement(element) && element.style?.padding
            ? { padding: element.style.padding }
            : {})
        },
        editable: true,
        locked: false
      });
    } else if (!imageBearing && tagName === 'hr') {
      blocks.push({
        id: generateBlockId(),
        type: 'divider',
        content: outerHTML,
        data: { style: 'solid', color: '#e5e7eb', margin: '20px 0' },
        editable: true,
        locked: false
      });
    } else if (!imageBearing && isButtonLike(element)) {
      const link = element.querySelector('a');
      blocks.push({
        id: generateBlockId(),
        type: 'button',
        content: outerHTML,
        data: {
          text: (link?.textContent || '').trim(),
          url: link?.getAttribute('href') || '#',
          background: safeStyle(link, 'backgroundColor', '#c8102e'),
          color: safeStyle(link, 'color', '#ffffff')
        },
        editable: true,
        locked: false
      });
    } else if (!imageBearing && /(unsubscribe|copyright|&copy;|all rights reserved)/i.test(innerHTML)) {
      blocks.push({
        id: generateBlockId(),
        type: 'footer',
        content: outerHTML,
        data: {
          content: innerHTML,
          background: safeStyle(element, 'backgroundColor', '#c8102e'),
          textColor: safeStyle(element, 'color', '#ffffff')
        },
        editable: true,
        locked: false
      });
    } else if (!imageBearing && /Image Placeholder/i.test(innerHTML)) {
      // Recognize our image placeholder markup as an image block (no src yet)
      blocks.push({
        id: generateBlockId(),
        type: 'image',
        content: outerHTML,
        data: {
          src: '',
          alt: 'Image',
          width: '100%',
          height: 'auto'
        },
        editable: true,
        locked: false
      });
    } else {
      // Text (incl. mixed text+image containers, paragraphs, headings, lists).
      // Content elements keep their outerHTML so <p>/heading boundaries stay
      // intact in the editor; layout containers contribute innerHTML plus
      // inline layout styles mapped onto supported block data keys.
      const isLayoutContainer = WRAPPER_TAGS.includes(tagName);
      const inline = element.style || {};
      const inlineBg = inline.backgroundColor || inline.background;
      blocks.push({
        id: generateBlockId(),
        type: 'text',
        content: outerHTML,
        data: {
          content: isLayoutContainer ? innerHTML : outerHTML,
          background: safeStyle(element, 'backgroundColor', 'transparent'),
          padding: inline.padding || '15px 12px',
          ...(inline.margin ? { margin: inline.margin } : {}),
          ...(inline.color ? { color: inline.color } : {}),
          ...(inlineBg ? { blockBackground: inlineBg } : {})
        },
        editable: true,
        locked: false
      });
    }
  });

  return blocks.length > 0 ? blocks : [{
    id: generateBlockId(),
    type: 'text',
    content: htmlContent,
    data: { content: htmlContent },
    editable: true,
    locked: false
  }];
}

function createBlock(type) {
  const id = `block_${Date.now()}_${Math.random().toString(36).substr(2, 9)}`;
  
  const blockDefaults = {
    header: { 
      title: 'Newsletter Title', 
      subtitle: '{{ current_date }}',
      textColor: '#ffffff',
      padding: '30px 12px',
      fullWidth: false,
      logo: '',
      logoAlt: '',
      logoUrl: '',
      logoAlignment: 'center',
      logoSize: '250px',
      logoPadding: '10px',
      blockBackground: '#c8102e'
    },
    text: { 
      content: '<p>Click to edit this text...</p>',
      fontSize: '16px',
      lineHeight: '1.6',
      padding: DEFAULT_CONTENT_PADDING,
      margin: '0',
      fullWidth: false
    },
    heading: { 
      content: 'Your Heading Here', 
      level: 2,
      fontSize: '22px',
      fontWeight: DEFAULT_HEADING_WEIGHT,
      // UH Red, the first preset in the colour picker
      color: '#c8102e',
      padding: DEFAULT_CONTENT_PADDING,
      margin: '0',
      fullWidth: false
    },
    image: { 
      src: '', 
      alt: '', 
      width: '100%',
      height: '200px',
      borderRadius: '8px',
      padding: '20px 12px',
      fullWidth: false
    },
    button: { 
      text: 'Click Here', 
      url: '#', 
      color: '#ffffff',
      borderRadius: '25px',
      padding: '12px 25px',
      buttonBackground: '#c8102e',
      align: 'center',
      fullWidth: false
    },
    columns: {
      cols: 2,
      rowCount: 1,
      gap: '20px',
      padding: '20px 12px',
      fullWidth: false,
      ratio: '50-50',
      stackOnMobile: true,
      rowLines: false,
      align: 'center',
      valign: 'top',
      // Empty cells: content is dropped or picked in each cell's dropzone
      columns: [{ items: [] }, { items: [] }]
    },
    divider: { style: 'solid', color: '#e5e7eb', margin: '20px 0' },
    footer: {
      content: '<p>Thanks for reading! Forward this to someone who might find it useful.</p>',
      links: [
        { text: 'Unsubscribe', url: '{{unsubscribe_url}}' },
        { text: 'Update preferences', url: '{{preferences_url}}' },
        { text: 'View in browser', url: '{{browser_url}}' }
      ],
      copyright: '{{ current_year }} UH Population Health. All rights reserved.',
      textColor: '#ffffff',
      blockBackground: '#c8102e'
    },
    spacer: { height: '20px' }
  };
  
  const realType = type;
  return {
    id,
    type: realType,
    content: getBlockHtml(realType, blockDefaults[type] || {}),
    data: blockDefaults[type] || {}
  };
}

// Header background image. Comes after the block's background colour, which
// stays as the fallback (Outlook for Windows ignores CSS background images).
// The plain url() line is for clients that drop the gradient line.
// Sizes: cover fills the header (cropping the image), contain shows the whole
// image, custom is a width in % of the header. Areas the image doesn't cover
// show the background colour.
const HEADER_BG_POSITIONS = ['top', 'center', 'bottom'];
const HEADER_BG_POSITIONS_X = ['left', 'center', 'right'];
const clampNum = (v, min, max, dflt) => { const n = Math.round(Number(v)); return Number.isFinite(n) ? Math.min(max, Math.max(min, n)) : dflt; };
function headerBgSizeCss(data) {
  if (data.bgSize === 'contain') return 'contain';
  if (data.bgSize === 'custom') return `${clampNum(data.bgWidth, 10, 200, 100)}% auto`;
  return 'cover';
}
function headerBackgroundCss(data) {
  const src = String(data?.bgImage || '').trim();
  if (!src || /["'()\\<>]/.test(src)) return '';
  const y = HEADER_BG_POSITIONS.includes(data.bgPosition) ? data.bgPosition : 'center';
  const x = HEADER_BG_POSITIONS_X.includes(data.bgPosX) ? data.bgPosX : 'center';
  const a = Math.min(80, Math.max(0, Number(data.bgOverlay) || 0)) / 100;
  const layers = a > 0 ? `linear-gradient(rgba(0,0,0,${a}), rgba(0,0,0,${a})), url('${src}')` : `url('${src}')`;
  const h = clampNum(data.bgHeight, 0, 1200, 0);
  // The overlay layer always covers the whole header; the size applies to the image
  const size = headerBgSizeCss(data);
  const sizes = a > 0 ? `100% 100%, ${size}` : size;
  const positions = a > 0 ? `center center, ${x} ${y}` : `${x} ${y}`;
  return `; background-image: url('${src}'); background-image: ${layers}; background-size: ${size}; background-size: ${sizes}; background-position: ${x} ${y}; background-position: ${positions}; background-repeat: no-repeat${h ? `; min-height: ${h}px; box-sizing: border-box` : ''}`;
}

// ctx.slotWidth: px width of the space the block sits in (default: the email
// width; a column cell's width for items inside Columns)
function getBlockHtml(type, data, ctx = {}) {
  // Read lazily: the default blocks are rendered before EMAIL_WIDTH is defined
  const slotWidth = () => (Number(ctx?.slotWidth) > 0 ? Number(ctx.slotWidth) : EMAIL_WIDTH);
  const escAttr = (v) => String(v ?? '')
    .replace(/&/g, '&amp;')
    .replace(/"/g, '&quot;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;');
  const getPadding = (blockData) => {
    if (blockData.fullWidth) return '0';
    return blockData.padding || '15px 12px';
  };
  
  const formatPlainText = (value) => String(value)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#039;')
    .replace(/\r\n|\r|\n/g, '<br>');

  const getBlockStyles = (blockData) => {
    try {
      const styles = [];
      
      
      if (blockData?.blockBackground) {
        styles.push(`background: ${blockData.blockBackground}`);
      }
      if (blockData?.margin) styles.push(`margin: ${blockData.margin}`);
      if (blockData?.border && blockData.border !== 'none') {
        if (blockData.border === 'custom') {
          const width = blockData.borderWidth || '1px';
          const style = blockData.borderStyle || 'solid';
          const color = blockData.borderColor || '#e5e7eb';
          styles.push(`border: ${width} ${style} ${color}`);
        } else {
          styles.push(`border: ${blockData.border}`);
        }
      }
      
      const result = styles.length > 0 ? styles.join('; ') + ';' : '';
      return result;
    } catch (error) {
      console.error('[EmailBuilder] Error in getBlockStyles:', error, 'blockData:', blockData);
      return '';
    }
  };
  
  // Helper to add margin reset to all elements in content for email compatibility
  const addMarginResets = (htmlContent) => {
    if (!htmlContent) return htmlContent;
    
    // Parse the HTML to find all top-level elements
    const tempDiv = typeof document !== 'undefined' ? document.createElement('div') : null;
    if (!tempDiv) return htmlContent; // Server-side, skip processing
    
    tempDiv.innerHTML = htmlContent;
    const children = Array.from(tempDiv.children);
    
    if (children.length === 0) return htmlContent;
    
    // Reset ALL children's margins to 0 for consistent email rendering
    children.forEach((child, index) => {
      if (child && child.style !== undefined) {
        // Build styles using style object properties instead of string manipulation
        const tagName = child.tagName.toLowerCase();

        // Never rewrite authored margins on top-level images (e.g. floated imgs)
        if (tagName === 'img') return;

        // Preserve existing styles except margins
        const existingStyles = {};
        const currentStyle = child.getAttribute('style') || '';
        if (currentStyle) {
          currentStyle.split(';').forEach(rule => {
            const [prop, val] = rule.split(':').map(s => s.trim());
            if (prop && val && !prop.match(/^margin/i)) {
              existingStyles[prop] = val;
            }
          });
        }
        
        // Add proper font-size and font-weight for heading tags
        if (tagName === 'h1') {
          existingStyles['font-size'] = '2em';
          existingStyles['font-weight'] = 'bold';
        } else if (tagName === 'h2') {
          existingStyles['font-size'] = '1.5em';
          existingStyles['font-weight'] = 'bold';
        } else if (tagName === 'h3') {
          existingStyles['font-size'] = '1.17em';
          existingStyles['font-weight'] = 'bold';
        } else if (tagName === 'h4') {
          existingStyles['font-size'] = '1em';
          existingStyles['font-weight'] = 'bold';
        } else if (tagName === 'h5') {
          existingStyles['font-size'] = '0.83em';
          existingStyles['font-weight'] = 'bold';
        } else if (tagName === 'h6') {
          existingStyles['font-size'] = '0.67em';
          existingStyles['font-weight'] = 'bold';
        }
        
        // Add margin based on position
        if (children.length === 1) {
          existingStyles['margin'] = '0';
        } else if (index === 0) {
          existingStyles['margin'] = '0 0 0.75em 0';
        } else if (index === children.length - 1) {
          existingStyles['margin'] = '0.75em 0 0 0';
        } else {
          existingStyles['margin'] = '0.75em 0';
        }
        
        // Build final style string
        const newStyle = Object.entries(existingStyles)
          .map(([prop, val]) => `${prop}: ${val}`)
          .join('; ');
        
        child.setAttribute('style', newStyle);
      }
    });
    
    return tempDiv.innerHTML;
  };

  switch (type) {
    case 'header':
      data = data || {};
      let logoHtml = '';
      if (data.logo) {
        const logoImg = `<img src="${escAttr(data.logo)}" alt="${escAttr(data.logoAlt || 'Logo')}" style="max-width: ${data.logoSize || '150px'}; height: auto; padding: ${data.logoPadding || '10px'}; display: block; margin-left: ${data.logoAlignment === 'left' ? '0' : data.logoAlignment === 'right' ? 'auto' : 'auto'}; margin-right: ${data.logoAlignment === 'left' ? 'auto' : data.logoAlignment === 'right' ? '0' : 'auto'};" />`;
        logoHtml = data.logoUrl ? `<a href="${escAttr(data.logoUrl)}" style="display: block; text-align: ${data.logoAlignment || 'center'}; margin: 0 0 20px 0;">${logoImg}</a>` : `<div style="margin: 0 0 20px 0; text-align: ${data.logoAlignment || 'center'};">${logoImg}</div>`;
      }
      const titleHtml = data.title ? `<h1 style="margin: 0; font-size: ${data.titleSize || '28px'}; font-weight: ${data.titleBold ? '700' : '300'}; line-height: 1.2;">${formatPlainText(data.title)}</h1>` : '';
      const subtitleHtml = data.subtitle ? `<p style="margin: 10px 0 0 0; opacity: 0.9; font-size: ${data.subtitleSize || '14px'};">${formatPlainText(data.subtitle)}</p>` : '';
      const headerStyles = getBlockStyles(data);
      return `<div class="header-block" style="color: ${data.textColor || '#ffffff'}; padding: ${getPadding(data)}; text-align: center; border-radius: 8px 8px 0 0; ${headerStyles}${headerBackgroundCss(data)}">${logoHtml}${titleHtml}${subtitleHtml}</div>`;
    case 'text':
      data = data || {};
      const textStyles = getBlockStyles(data);
      const textMargin = data.margin || '0';
      const textColor = data.color || '#666666';
      const textContent = addMarginResets(data.content || '<p>Click to edit this text...</p>');
      const textPadding = data.padding !== undefined ? data.padding : '15px 35px';
      return `<div style="display: flow-root; margin: ${textMargin}; padding: ${textPadding}; font-size: ${data.fontSize || '16px'}; line-height: ${data.lineHeight || '1.6'}; color: ${textColor}; ${textStyles}">${textContent}</div>`;
    case 'heading':
      data = data || {};
      const headingStyles = getBlockStyles(data);
      let headingContent = data.content || 'Your Heading Here';
      
      // Explicit alignment (heading editor) wins; otherwise take it from a
      // wrapping <p style="text-align"> (TipTap output)
      let textAlign = ['left', 'center', 'right'].includes(data.align) ? data.align : 'left';
      const pTagMatch = headingContent.match(/^<p[^>]*style=["']([^"']*)["'][^>]*>/i);
      if (pTagMatch) {
        const styleAttr = pTagMatch[1];
        const alignMatch = styleAttr.match(/text-align\s*:\s*([^;]+)/i);
        if (alignMatch && !data.align) {
          textAlign = alignMatch[1].trim();
        }
      }
      
      // Check if content contains heading tags (h1-h6)
      const hasHeadingTags = /<h[1-6][^>]*>/i.test(headingContent);
      
      if (hasHeadingTags) {
        // If content has heading tags, process it with addMarginResets
        headingContent = addMarginResets(headingContent);
        const headingColor = data.color || '#333333';
        return `<div style="padding: ${data.padding || '15px 35px'}; text-align: ${textAlign}; color: ${headingColor}; ${headingStyles}">${headingContent}</div>`;
      } else {
        // Original behavior for simple text content
        // Remove wrapping <p> tags from heading content
        headingContent = headingContent.replace(/^<p[^>]*>(.*)<\/p>$/is, '$1');
        
        // Remove underlines from links in headings
        headingContent = headingContent.replace(/<a\s+([^>]*?)>/gi, (match, attrs) => {
          if (!/style\s*=/i.test(attrs)) {
            return `<a ${attrs} style="text-decoration: none;">`;
          } else {
            return match.replace(/style\s*=\s*["']([^"']*)["']/i, (m, styles) => {
              const hasTextDecoration = /text-decoration\s*:/i.test(styles);
              if (hasTextDecoration) {
                return `style="${styles.replace(/text-decoration\s*:[^;]+;?/gi, 'text-decoration: none;')}"`;
              } else {
                return `style="${styles}${styles.endsWith(';') ? '' : ';'} text-decoration: none;"`;
              }
            });
          }
        });
        const headingColor = data.color || '#333333';
        return `<div style="padding: ${data.padding || '15px 35px'}; text-align: ${textAlign}; ${headingStyles}"><h${data.level || 2} style="margin: 0; font-size: ${data.fontSize || '22px'}; font-weight: ${data.fontWeight || '600'}; line-height: 1.3; color: ${headingColor};">${headingContent}</h${data.level || 2}></div>`;
      }
    case 'image':
      data = data || {};
      const borderRadius = data.fullWidth ? '0' : (data.borderRadius || '8px');
      const imgPadding = data.fullWidth ? '0' : (data.padding || '0 35px');
      const imageStyles = getBlockStyles(data);
      // Rebuild <img> from preserved authored attributes: numeric dimensions
      // become px CSS + HTML attrs; %/auto keep their units; authored inline
      // styles are appended last so author CSS wins over the defaults.
      const cssDim = (v) => {
        const s = String(v ?? '').trim();
        if (!s) return '';
        return /^\d+$/.test(s) ? `${s}px` : s;
      };
      const imgWidthCss = cssDim(data.width) || '100%';
      const imgHeightCss = cssDim(data.height) || 'auto';
      let imgWidthAttr = /^\d+$/.test(String(data.width ?? '').trim())
        ? ` width="${escAttr(String(data.width).trim())}"` : '';
      // Outlook for Windows ignores CSS % widths: give it the real pixel width
      // (the CSS % stays for every other client)
      if (data.src && !imgWidthAttr) {
        const px = imagePixelWidth(data, slotWidth());
        if (px) imgWidthAttr = ` width="${px}"`;
      }
      const imgHeightAttr = /^\d+$/.test(String(data.height ?? '').trim())
        ? ` height="${escAttr(String(data.height).trim())}"` : '';
      const imgClassAttr = data.class ? ` class="${escAttr(data.class)}"` : '';
      const authorImgStyle = String(data.style || '').trim();
      const imgAlignCss = data.align === 'left'
        ? ' margin-left: 0; margin-right: auto;'
        : data.align === 'right' ? ' margin-left: auto; margin-right: 0;'
        : data.align === 'center' ? ' margin-left: auto; margin-right: auto;' : '';
      const imgStyleAttr = `width: ${imgWidthCss}; max-width: 100%; height: ${imgHeightCss}; border-radius: ${borderRadius}; display: block;${imgAlignCss}${authorImgStyle ? ` ${authorImgStyle}` : ''}`;
      const imgTag = `<img src="${escAttr(data.src)}" alt="${escAttr(data.alt ?? '')}"${imgWidthAttr}${imgHeightAttr}${imgClassAttr} style="${escAttr(imgStyleAttr)}" />`;
      const imgLinked = data.link ? `<a href="${escAttr(data.link)}" style="display: block; text-decoration: none;">${imgTag}</a>` : imgTag;
      return data.src ?
        `<div style="display: flow-root; padding: ${imgPadding}; ${imageStyles}">${imgLinked}</div>` :
        `<div style="display: flow-root; padding: ${imgPadding}; ${imageStyles}"><div style="width: 100%; height: ${data.height || '200px'}; background: linear-gradient(45deg, #e8f2ff 0%, #f0f8ff 100%); border: 2px dashed #cce7ff; border-radius: ${borderRadius}; display: flex; align-items: center; justify-content: center; color: #667eea; font-size: 14px; cursor: pointer;">Image Placeholder (Click to upload)</div></div>`;
    case 'button': {
      data = data || {};
      const escBtn = (v) => String(v ?? '')
        .replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
      const buttonBg = data.buttonBackground || '#c8102e';
      const buttonWrapperStyles = getBlockStyles(data);
      const buttonAlignCss = ['left', 'right', 'center'].includes(data.align) ? data.align : 'center';
      const buttonDisplay = data.fullWidth ? 'block' : 'inline-block';
      return `<div style="text-align: ${buttonAlignCss}; margin: 20px 0; ${buttonWrapperStyles}"><a href="${escBtn(data.url || '#')}" style="display: ${buttonDisplay}; padding: ${data.padding || '12px 25px'}; background: ${buttonBg}; color: ${data.color || '#ffffff'}; text-decoration: none; border-radius: ${data.borderRadius ?? '25px'}; font-weight: 600; text-align: center;">${escBtn(data.text || 'Click Here')}</a></div>`;
    }
    case 'columns':
      try {
        data = data || {};
        const { cols, rows: rowCount } = gridShape(data);
        const cells = normalizeCells(data);
        const slot = slotWidth();
        const itemGap = cellItemGapPx(data);
        const getInner = (cell, c) => (Array.isArray(cell?.items) ? cell.items : []).filter(Boolean).map((it, i) => {
          // Images are always rebuilt for this cell's width (Outlook width attribute),
          // so moved items and older cached HTML get the right size
          const html = it.type === 'image'
            ? getBlockHtml('image', it.data || {}, { slotWidth: columnCellWidth(data, c, slot) })
            : cellItemHtml(it);
          // Blocks after the first get the space between blocks as top padding
          // (padding, not margin: Outlook ignores margins on divs)
          return i > 0 && itemGap > 0 ? `<div data-cell-gap style="padding-top: ${itemGap}px;">${html}</div>` : html;
        }).join('');
        let gapPx = 20;
        const gm = String(data.gap || '20px').match(/^(\d+)px$/);
        if (gm) gapPx = Math.max(0, parseInt(gm[1], 10));
        const halfGap = Math.round(gapPx / 2);
        const widths = gridWidths(data);
        const align = ['left', 'center', 'right'].includes(data.align) ? data.align : 'center';
        const valign = data.valign === 'middle' ? 'middle' : 'top';
        const lines = !!data.rowLines;
        // nl-col: lets the stylesheet stack columns on narrow screens (see finalHtmlContent)
        const colClass = data.stackOnMobile !== false && cols > 1 ? ' class="nl-col"' : '';
        const trs = [];
        for (let r = 0; r < rowCount; r++) {
          const tds = [];
          for (let c = 0; c < cols; c++) {
            const pad = lines
              ? 'padding: 8px 12px; border-bottom: 1px solid #e5e7eb;'
              : [
                  c > 0 ? `padding-left: ${halfGap}px;` : '',
                  c < cols - 1 ? `padding-right: ${halfGap}px;` : '',
                  r < rowCount - 1 ? `padding-bottom: ${gapPx}px;` : '',
                ].join(' ');
            tds.push(`<td${colClass} align="${align}" valign="${valign}" width="${widths[c]}" style="width: ${widths[c]}; text-align: ${align}; vertical-align: ${valign}; ${pad}">${getInner(cells[r * cols + c], c)}</td>`);
          }
          trs.push(`<tr>${tds.join('')}</tr>`);
        }
        return [
          `<div style="padding: ${getPadding(data)}; text-align: ${align}; ${getBlockStyles(data)}">`,
          `<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="border-collapse: collapse; mso-table-lspace: 0pt; mso-table-rspace: 0pt;">`,
          trs.join(''),
          `</table>`,
          `</div>`,
        ].join('');
      } catch (error) {
        console.error('[EmailBuilder] Error rendering columns block:', error);
        return `<div style="padding: 10px; background: #fee; border: 1px solid #f00; color: #c00;">Error rendering columns: ${error.message}</div>`;
      }
    case 'divider':
      data = data || {};
      // width < 100% is centred; margin-left/right follow the margin shorthand on purpose
      return `<hr style="border: none; border-top: ${data.thickness || '1px'} ${data.style || 'solid'} ${data.color || '#e5e7eb'}; margin: ${data.margin || '20px 0'}; width: ${data.width || '100%'}; margin-left: auto; margin-right: auto;" />`;
    case 'footer':
      const linksArr = Array.isArray(data.links) ? data.links : [];
      const footerLinks = linksArr.map(link => 
        `<a href="${(link && link.url) || '#'}" style="color: ${(data && data.textColor) || '#ffffff'}; text-decoration: none;">${(link && link.text) || ''}</a>`
      ).join(' | ');
      const footerStyles = getBlockStyles(data);
      return `<div style="color: ${(data && data.textColor) || '#ffffff'}; padding: 25px 30px; text-align: center; border-top: 1px solid #eee; ${footerStyles}"><div>${(data && data.content) || ''}</div><p style="margin: 5px 0; color: ${(data && data.textColor) || '#ffffff'}; font-size: 14px;">${footerLinks}</p><p style="margin: 5px 0; color: ${(data && data.textColor) || '#ffffff'}; font-size: 14px;">&copy; ${(data && data.copyright) || ''}</p></div>`;
    case 'spacer':
      const spacerStyles = getBlockStyles(data);
      return `<div style="height: ${data.height}; ${spacerStyles}"></div>`;
    default:
      return `<div style="padding: 10px; background: #f9fafb; border: 1px dashed #d1d5db; text-align: center; color: #6b7280;">Unknown block type: ${type}</div>`;
  }
}

// Block editing functions
// Open block settings modal
function openBlockSettings(blockId) {
  finishActiveEdit();
  editingBlock.value = blockId;
  const block = emailBlocks.value.find(b => b.id === blockId);
  if (block) {
    // Load current styling values
    blockMargin.value = block.data?.margin || '0';
    blockPadding.value = block.data?.padding || '15px 35px';
    blockBackground.value = block.data?.blockBackground || 'transparent';
    blockBorder.value = block.data?.border || 'none';
    blockBorderColor.value = block.data?.borderColor || '#e5e7eb';
    blockBorderWidth.value = block.data?.borderWidth || '1px';
    blockBorderStyle.value = block.data?.borderStyle || 'solid';
    showBlockSettings.value = true;
  }
}

function blockSettingsPayload() {
  return {
    margin: blockMargin.value,
    padding: blockPadding.value,
    blockBackground: blockBackground.value,
    border: blockBorder.value,
    borderColor: blockBorderColor.value,
    borderWidth: blockBorderWidth.value,
    borderStyle: blockBorderStyle.value,
  };
}

function saveBlockSettings() {
  updateBlockData(editingBlock.value, blockSettingsPayload());
  commitEditSession();
  showBlockSettings.value = false;
  editingBlock.value = null;
}

function cancelBlockSettings() {
  revertEditSession();
  showBlockSettings.value = false;
  editingBlock.value = null;
}

function editBlock(blockId) {
  finishActiveEdit();
  editingBlock.value = blockId;
  const block = emailBlocks.value.find(b => b.id === blockId);
  if (block) {
    if (block.type === 'image') {
      // Load the image and its settings (and find it in the library)
      imageCropModified.value = false;
      showImageUpload.value = true;
      loadImageSettings(block.data);
    } else if (block.type === 'button') {
      // Pre-populate button editor with current values
      loadButtonEditor(block.data);
      showButtonEditor.value = true;
    } else if (block.type === 'columns') {
      openColumnsEditor(block);
    } else if (block.type === 'text') {
      // Use EmailEditor in a modal for text blocks
      textModalContent.value = block.data?.content || block.content || '';
      showTextEditor.value = true;
    } else if (block.type === 'heading') {
      openHeadingEditor(block);
    } else if (block.type === 'header') {
      headerTab.value = 'content';
      headerTitle.value = block.data?.title || '';
      headerSubtitle.value = block.data?.subtitle || '';
      headerTitleSize.value = block.data?.titleSize || '28px';
      headerSubtitleSize.value = block.data?.subtitleSize || '14px';
      headerTitleBold.value = block.data?.titleBold ?? false;
      headerTextColor.value = block.data?.textColor || '#ffffff';
      headerLogo.value = block.data?.logo || '';
      headerLogoAlt.value = block.data?.logoAlt || '';
      headerLogoUrl.value = block.data?.logoUrl || '';
      headerLogoAlignment.value = block.data?.logoAlignment || 'center';
      headerLogoSize.value = block.data?.logoSize || '150px';
      headerLogoPadding.value = block.data?.logoPadding || '10px';
      headerBgImage.value = block.data?.bgImage || '';
      headerBgPosition.value = block.data?.bgPosition || 'center';
      headerBgPosX.value = block.data?.bgPosX || 'center';
      headerBgSize.value = block.data?.bgSize || 'cover';
      headerBgWidth.value = Number(block.data?.bgWidth) || 100;
      headerBgHeight.value = Number(block.data?.bgHeight) || 0;
      headerBgOverlay.value = Number(block.data?.bgOverlay) || 0;
      headerBgError.value = '';
      newHeaderEditSession();
      showHeaderEditor.value = true;
    } else if (block.type === 'footer') {
      footerContent.value = block.data?.content || 'Thanks for reading! Forward this to someone who might find it useful.';
      footerCopyright.value = block.data?.copyright || '{{ current_year }} UH Population Health. All rights reserved.';
      footerTextColor.value = block.data?.textColor || '#ffffff';
      showFooterEditor.value = true;
    } else if (block.type === 'divider') {
      dividerStyle.value = block.data?.style || 'solid';
      dividerColor.value = block.data?.color || '#e5e7eb';
      dividerThickness.value = parseInt(block.data?.thickness, 10) || 1;
      dividerWidth.value = parseInt(block.data?.width, 10) || 100;
      showLineEditor.value = 'divider';
    } else if (block.type === 'spacer') {
      spacerHeight.value = parseInt(block.data?.height, 10) || 20;
      showLineEditor.value = 'spacer';
    }
  }
}

// Block Settings spacing presets. Values are CSS shorthand (vertical horizontal).
const marginCustom = ref(false);
const paddingCustom = ref(false);
const spacingFields = [
  {
    key: 'margin', label: 'Space outside the block', model: blockMargin, custom: marginCustom,
    placeholder: 'e.g. 0, 10px, 10px 20px', help: 'CSS margin: top right bottom left',
    presets: [{ label: 'None', value: '0' }, { label: 'S', value: '8px 0' }, { label: 'M', value: '16px 0' }, { label: 'L', value: '32px 0' }],
  },
  {
    key: 'padding', label: 'Space inside the block', model: blockPadding, custom: paddingCustom,
    placeholder: 'e.g. 15px 35px', help: 'CSS padding: top right bottom left',
    presets: [{ label: 'None', value: '0' }, { label: 'S', value: '8px 16px' }, { label: 'M', value: '15px 35px' }, { label: 'L', value: '30px 50px' }],
  },
];

// ---- Heading editor: plain text, level, alignment, colour ------------------
const showHeadingEditor = ref(false);
const headingText = ref('');
const headingLevel = ref(2);
const headingAlign = ref('left');
const headingColor = ref('#333333');
const headingHasFormatting = ref(false);
const HEADING_SIZES = { 1: '28px', 2: '22px', 3: '18px' };
const headingWeight = ref(DEFAULT_HEADING_WEIGHT);
const HEADING_WEIGHTS = [{ value: '400', label: 'Regular' }, { value: '600', label: 'Semibold' }, { value: '700', label: 'Bold' }];

function openHeadingEditor(block) {
  const raw = String(block.data?.content || '');
  const tmp = document.createElement('div');
  tmp.innerHTML = raw;
  headingText.value = (tmp.textContent || '').trim();
  // Formatting the plain form would drop (links, bold, line breaks...)
  headingHasFormatting.value = /<(a|strong|b|em|i|u|s|span|br|sub|sup|mark)\b/i.test(raw);
  const tagLevel = raw.match(/<h([1-6])\b/i)?.[1];
  headingLevel.value = Math.min(3, Number(block.data?.level || tagLevel || 2));
  headingAlign.value = block.data?.align || raw.match(/text-align\s*:\s*(left|center|right)/i)?.[1] || 'left';
  headingColor.value = block.data?.color || '#333333';
  // Older headings have no weight saved and render at 600
  headingWeight.value = String(block.data?.fontWeight || '600');
  showHeadingEditor.value = true;
}

function cancelHeadingEdit() {
  revertEditSession();
  showHeadingEditor.value = false;
  editingBlock.value = null;
}

function headingPayload() {
  // Compare with the block as it was when the editor opened (live preview may have changed it)
  const blk = editSessionOriginal(editingBlock.value) || emailBlocks.value.find(b => b.id === editingBlock.value);
  const levelChanged = Number(blk?.data?.level || 2) !== Number(headingLevel.value);
  const escaped = headingText.value
    .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
  return {
    content: escaped || 'Heading',
    level: Number(headingLevel.value),
    align: headingAlign.value,
    color: headingColor.value,
    fontWeight: headingWeight.value,
    // keep a custom size unless the level changed
    ...(levelChanged || !blk?.data?.fontSize ? { fontSize: HEADING_SIZES[headingLevel.value] } : { fontSize: blk.data.fontSize }),
  };
}

function saveHeadingChanges() {
  updateBlockData(editingBlock.value, headingPayload());
  commitEditSession();
  showHeadingEditor.value = false;
  editingBlock.value = null;
}

// Headings with links/bold: open the full rich-text editor instead
function editHeadingWithFormatting() {
  const blk = emailBlocks.value.find(b => b.id === editingBlock.value);
  showHeadingEditor.value = false;
  textModalContent.value = blk?.data?.content || blk?.content || '';
  showTextEditor.value = true;
}

// Header editor tabs and logo drop
const headerTab = ref('content');
const headerLogoDragOver = ref(false);
function onHeaderLogoDrop(event) {
  headerLogoDragOver.value = false;
  const file = event.dataTransfer?.files?.[0];
  if (file) handleHeaderLogoUpload({ target: { files: [file] } });
}

// Divider / Spacer editor state ('divider' | 'spacer' | null)
const showLineEditor = ref(null);
const dividerStyle = ref('solid');
const dividerColor = ref('#e5e7eb');
const dividerThickness = ref(1);
const dividerWidth = ref(100);
const spacerHeight = ref(20);

function cancelLineEdit() {
  revertEditSession();
  showLineEditor.value = null;
  editingBlock.value = null;
}

function linePayload() {
  if (showLineEditor.value === 'divider') {
    return {
      style: dividerStyle.value,
      color: dividerColor.value,
      thickness: `${Math.min(Math.max(Number(dividerThickness.value) || 1, 1), 10)}px`,
      width: `${Math.min(Math.max(Number(dividerWidth.value) || 100, 10), 100)}%`,
    };
  }
  if (showLineEditor.value === 'spacer') {
    return { height: `${Math.min(Math.max(Number(spacerHeight.value) || 20, 4), 200)}px` };
  }
  return null;
}

function saveLineChanges() {
  const payload = linePayload();
  if (payload) updateBlockData(editingBlock.value, payload);
  commitEditSession();
  showLineEditor.value = null;
  editingBlock.value = null;
}

function updateBlockData(blockId, newData) {
  const block = emailBlocks.value.find(b => b.id === blockId);
  if (block) {
    block.data = { ...(block.data || {}), ...newData };
    block.content = getBlockHtml(block.type, block.data);
    updateContent();
  }
}

// ---- Image dialog: uploads, library, crop and save ---------------------------

// After an upload: follow the folder it actually landed in (a stale remembered
// folder falls back to Uploads on the server)
function followUploadFolder(media) {
  if (media && media.folder_id != null && media.folder_id !== uploadFolderId.value) {
    uploadFolderId.value = media.folder_id;
  }
}

async function handleImageUpload(event) {
  const input = event?.target;
  const file = input?.files?.[0];
  if (!file) return;
  // A save in progress would be silently discarded (its result is ignored once
  // the dialog's sequence moves on), so the source can't change meanwhile.
  if (imageSaving.value) {
    if (input && 'value' in input) input.value = '';
    return;
  }
  imageError.value = '';
  cancelPendingImageWork();
  const seq = imageEditorSeq;
  imageUploading.value = true;
  try {
    const media = await uploadMedia(file, { folderId: uploadFolderId.value });
    followUploadFolder(media);
    if (seq === imageEditorSeq && showImageUpload.value) {
      setImageSource(media);
      imageLoadedKey.value = null;
    }
  } catch (e) {
    if (seq === imageEditorSeq) imageError.value = errorMessage(e);
  } finally {
    if (seq === imageEditorSeq) imageUploading.value = false;
    if (input && 'value' in input) input.value = '';
  }
}

// Setup crop event listeners
function setupCropEventListeners() {
  if (imageCropper.value) {
    const cropperEl = imageCropper.value.$el;
    if (cropperEl) {
      // Remove existing listeners to avoid duplicates
      if (cropEventHandler.value) {
        ['crop', 'zoom', 'cropmove'].forEach(eventName => {
          cropperEl.removeEventListener(eventName, cropEventHandler.value);
        });
      }

      // Create and store new handler
      cropEventHandler.value = () => {
        if (enableCropTool.value) {
          imageCropModified.value = true;
        }
      };

      // Add event listeners
      ['crop', 'zoom', 'cropmove'].forEach(eventName => {
        cropperEl.addEventListener(eventName, cropEventHandler.value);
      });
    }
  }
}

// Called when the cropper has loaded an image. auto-crop starts a full-image
// box; a saved crop box is put back over it here.
function onCropperReady() {
  setupCropEventListeners();
  cropperReady.value = true;
  const c = imageCropper.value;
  if (!c) return;
  try {
    const d = c.getImageData?.();
    if (d?.naturalWidth && d?.naturalHeight) {
      imageNatural.value = { w: Math.round(d.naturalWidth), h: Math.round(d.naturalHeight) };
    }
    if (imageCrop.value) {
      c.setData({ ...imageCrop.value });
    }
  } catch (e) {
    console.warn('Could not restore the crop box', e);
  }
}

// Enter crop editing, or finish it and keep the crop box. enableCropTool is
// only the editing mode now: the saved rectangle lives in imageCrop either way.
function toggleCropTool() {
  if (!enableCropTool.value && !imageMediaId.value) return;
  if (enableCropTool.value && cropperReady.value) imageCrop.value = readCropRect();
  enableCropTool.value = !enableCropTool.value;
  cropperReady.value = false;
}

// Leave crop editing without replacing the saved rectangle.
function cancelCropEditing() {
  enableCropTool.value = false;
  cropperReady.value = false;
}

function resetImageCrop() {
  imageCrop.value = null;
  imageCropModified.value = false;
  cancelCropEditing();
}

// The crop box in natural px of the original. Outside crop editing this is the
// stored rectangle; while editing it is read from the live cropper when loaded.
function readCropRect() {
  if (!enableCropTool.value) return imageCrop.value;
  const c = imageCropper.value;
  if (!cropperReady.value || !c) return imageCrop.value; // not loaded yet: keep what was there
  let d;
  try {
    d = c.getData(true);
  } catch (e) {
    return imageCrop.value;
  }
  if (!d || !(d.width >= 10 && d.height >= 10)) return null;
  const rect = {
    x: Math.max(0, Math.round(d.x)),
    y: Math.max(0, Math.round(d.y)),
    width: Math.round(d.width),
    height: Math.round(d.height),
  };
  // Restoring a crop box can move it by a pixel: keep the saved one then
  const old = imageCrop.value;
  if (old && ['x', 'y', 'width', 'height'].every((k) => Math.abs(old[k] - rect[k]) <= 1)) return old;
  return rect;
}

// Slot width (px) of what the image dialog edits: the email, or a column cell
function editTargetSlotWidth() {
  const n = editingNested.value;
  if (n) {
    const blk = emailBlocks.value.find((b) => b.id === n.blockId);
    if (blk) return columnCellWidth(blk.data, n.colIdx);
  }
  return EMAIL_WIDTH;
}

// The block / column item data the image dialog edits, as stored
function currentBlockData(target) {
  if (target?.nested) {
    const { blockId, colIdx, itemIndex } = target.nested;
    return getNestedItem(blockId, colIdx, itemIndex)?.data || null;
  }
  const id = target ? target.blockId : editingBlock.value;
  return emailBlocks.value.find((b) => b.id === id)?.data || null;
}

// Pixel width the image will be shown at (the edited copy is made at 2x this)
function currentDisplayWidth() {
  const target = editingNested.value ? { nested: editingNested.value } : { blockId: editingBlock.value };
  const stored = currentBlockData(target) || {};
  const px = imagePixelWidth({
    padding: stored.padding,
    fullWidth: imageFullWidth.value,
    width: `${imageFullWidth.value ? 100 : imageWidthPct.value}%`,
  }, editTargetSlotWidth());
  return Math.min(1400, Math.max(10, px || EMAIL_WIDTH));
}
const imageOptionsHintShown = computed(() => !imageMediaId.value && !!imageCropSrc.value && !imageResolving.value);
const imageOptionsDisabled = computed(() => !imageMediaId.value || imageResolving.value || imageSaving.value || imageUploading.value);
const imageCropNotReady = computed(() => enableCropTool.value && !cropperReady.value);
const imageDisplayWidthPx = computed(() => (showImageUpload.value ? currentDisplayWidth() : null));

// Live preview box (decorative; the email gets the server-made image)
const imagePreviewStyle = computed(() => {
  if (!imagePreviewSrc.value) return null;
  const a = Math.min(80, Math.max(0, Number(imageDarken.value) || 0)) / 100;
  const nat = imageNatural.value;
  const crop = imageMediaId.value ? imageCrop.value : null;
  const fill = imageMediaId.value && imageSizeMode.value === 'fill';
  let ratio = null;
  let size = 'cover';
  let position = IMAGE_FOCUS_CSS[fill ? imageFocus.value : 'center'] || 'center center';
  if (fill) {
    ratio = `${imageDisplayWidthPx.value || 600} / ${imageFillHeight.value || 240}`;
  } else if (crop) {
    ratio = `${crop.width} / ${crop.height}`;
    if (nat?.w && nat?.h) {
      size = `${(nat.w / crop.width) * 100}% ${(nat.h / crop.height) * 100}%`;
      const px = nat.w > crop.width ? (crop.x / (nat.w - crop.width)) * 100 : 0;
      const py = nat.h > crop.height ? (crop.y / (nat.h - crop.height)) * 100 : 0;
      position = `${px}% ${py}%`;
    }
  } else if (nat?.w && nat?.h) {
    ratio = `${nat.w} / ${nat.h}`;
  }
  const marginLeft = imageAlign.value === 'left' ? '0' : 'auto';
  const marginRight = imageAlign.value === 'right' ? '0' : 'auto';
  return {
    width: `${imageFullWidth.value ? 100 : imageWidthPct.value}%`,
    aspectRatio: ratio || '3 / 2',
    marginLeft,
    marginRight,
    display: 'block',
    maxWidth: '100%',
    backgroundImage: `linear-gradient(rgba(0,0,0,${a}), rgba(0,0,0,${a})), ${cssUrl(imagePreviewSrc.value)}`,
    backgroundSize: `100% 100%, ${size}`,
    backgroundPosition: `center center, ${position}`,
    backgroundRepeat: 'no-repeat',
  };
});

// Natural dimensions drive the preview aspect ratio. External images have no
// cropper by default, so measure them with a detached image; late loads for a
// source that has since been replaced are ignored.
let imageNaturalLoadSeq = 0;
watch(imagePreviewSrc, (src) => {
  const seq = ++imageNaturalLoadSeq;
  if (!src || typeof window === 'undefined' || typeof window.Image === 'undefined') return;
  const img = new window.Image();
  const finish = () => {
    if (seq !== imageNaturalLoadSeq || imagePreviewSrc.value !== src) return;
    const w = Math.round(img.naturalWidth);
    const h = Math.round(img.naturalHeight);
    if (w > 0 && h > 0) imageNatural.value = { w, h };
  };
  img.onload = finish;
  img.src = src;
  if (img.complete && img.naturalWidth) finish();
});

// Edge to edge always fills the width
watch(imageFullWidth, (on) => { if (on) imageWidthPct.value = 100; });

async function cropAndSaveImage() {
  if (!imageCropSrc.value || imageSaving.value) return;
  const target = editingNested.value ? { nested: { ...editingNested.value } } : { blockId: editingBlock.value };
  const seq = imageEditorSeq;
  imageSaving.value = true;
  imageError.value = '';
  try {
    imageCrop.value = imageMediaId.value ? readCropRect() : null;
    let patch;
    if (imageMediaId.value) {
      const displayWidth = currentDisplayWidth();
      const current = currentBlockData(target);
      if (imageLoadedKey.value && settingsKey() === imageLoadedKey.value && current?.src) {
        // Nothing that changes the picture: keep the image as it is
        patch = { src: current.src, ...imageSettingsData(), displayWidth: current.displayWidth ?? displayWidth };
      } else {
        const fill = imageSizeMode.value === 'fill';
        const res = await deriveMedia(imageMediaId.value, {
          mode: imageSizeMode.value,
          display_width: displayWidth,
          height: fill ? imageFillHeight.value : undefined,
          focus: fill ? imageFocus.value : undefined,
          darken: imageDarken.value,
          crop: imageCrop.value,
        });
        patch = { src: res.url, derivedId: res.derived ? res.id : null, ...imageSettingsData(), displayWidth };
      }
    } else {
      // Not a library image: saved as entered (the server never fetches it)
      const current = currentBlockData(target);
      const src = imageOriginalSrc.value || imageCropSrc.value || current?.src;
      patch = { src, derivedId: null, displayWidth: null, ...imageSettingsData() };
    }
    if (seq !== imageEditorSeq) return; // the dialog was closed meanwhile
    applyToTarget(target, patch);
    closeImageEditorAfterSave();
  } catch (e) {
    if (seq === imageEditorSeq) imageError.value = errorMessage(e);
  } finally {
    imageSaving.value = false;
  }
}

// Write data to the block (or nested column item) captured when saving started
function applyToTarget(target, data) {
  if (target?.nested) {
    const { blockId, colIdx, itemIndex } = target.nested;
    updateNestedItem(blockId, colIdx, itemIndex, data);
  } else if (target?.blockId) {
    updateBlockData(target.blockId, data);
  }
}
// Write data to the block (or nested column / table-list item) being edited
function applyToEditTarget(data) {
  if (editingNested.value) {
    const { blockId, colIdx, itemIndex } = editingNested.value;
    updateNestedItem(blockId, colIdx, itemIndex, data);
  } else {
    updateBlockData(editingBlock.value, data);
  }
}

function resetImageEditorState() {
  imageEditorSeq++;
  showImageUpload.value = false;
  imageCropSrc.value = null;
  imageCropModified.value = false;
  enableCropTool.value = false;
  cropperReady.value = false;
  imageMediaId.value = null;
  imageOriginalSrc.value = null;
  imagePreviewSrc.value = null;
  imageNatural.value = null;
  applyImageOptions(null);
  imageUploading.value = false;
  imageResolving.value = false;
  imageLoadedKey.value = null;
  imageDragOver.value = false;
  if (imageFileInput.value) imageFileInput.value.value = '';
}

function closeImageEditorAfterSave() {
  try {
    resetImageEditorState();
    editingNested.value = null;
  } catch (e) {
    // ignore
  }
}

function closeImageEditor() {
  if (imageSaving.value) return;
  resetImageEditorState();
  editingBlock.value = null;
  editingNested.value = null;
}

// Drag-and-drop / pasted URL for the image dialog
function onImageDrop(event) {
  imageDragOver.value = false;
  if (imageSaving.value) return;
  const file = event.dataTransfer?.files?.[0];
  if (!file) return;
  if (!ALLOWED_TYPES.includes(file.type)) {
    imageError.value = 'Use a JPG, PNG, GIF or WebP image.';
    return;
  }
  handleImageUpload({ target: { files: [file] } });
}

function useImageUrl() {
  if (imageSaving.value) return;
  const url = imageUrlInput.value.trim();
  if (!/^https?:\/\//i.test(url)) {
    imageError.value = 'Enter an image address starting with https://';
    return;
  }
  imageError.value = '';
  cancelPendingImageWork();
  imageCropModified.value = false;
  enableCropTool.value = false;
  cropperReady.value = false;
  imageMediaId.value = null; // options stay off for images from other sites
  imageOriginalSrc.value = url;
  imagePreviewSrc.value = url;
  imageNatural.value = null;
  applyImageOptions(null);
  imageLoadedKey.value = null;
  imageCropSrc.value = url;
}

// ---- Library modal ----------------------------------------------------------
function openMediaLibrary(target) {
  mediaPickTarget.value = target;
  showMediaLibrary.value = true;
}
function closeMediaLibrary() {
  showMediaLibrary.value = false;
  mediaPickTarget.value = null;
}
function onMediaSelected(media) {
  if (!media) return;
  const target = mediaPickTarget.value;
  if (target === 'image' && showImageUpload.value) {
    cancelPendingImageWork();
    setImageSource(media);
    imageLoadedKey.value = null;
  } else if (target === 'headerBg') {
    headerBgImage.value = media.url;
    headerBgError.value = '';
    if (!Number(headerBgOverlay.value)) headerBgOverlay.value = 30;
  } else if (target === 'headerLogo') {
    headerLogo.value = media.url;
    headerLogoError.value = '';
    if (!String(headerLogoAlt.value || '').trim()) headerLogoAlt.value = media.name || '';
  }
  closeMediaLibrary();
}

async function handleHeaderBgUpload(event) {
  const file = event?.target?.files?.[0];
  if (event?.target && 'value' in event.target) event.target.value = '';
  if (!file) return;
  headerBgError.value = '';
  if (!ALLOWED_TYPES.includes(file.type)) {
    headerBgError.value = 'Use a JPG, PNG, GIF or WebP image.';
    return;
  }
  if (file.size > MAX_UPLOAD_BYTES) {
    headerBgError.value = 'That image is over 15 MB. Use a smaller one (about 1400px wide is plenty).';
    return;
  }
  const seq = headerEditSeq;
  headerBgUploading.value = true;
  try {
    const media = await uploadMedia(file, { folderId: uploadFolderId.value });
    followUploadFolder(media);
    if (seq !== headerEditSeq || !showHeaderEditor.value) return; // editor closed or reopened meanwhile
    headerBgImage.value = media.url;
    if (!headerBgOverlay.value) headerBgOverlay.value = 30;
  } catch (e) {
    if (seq === headerEditSeq) headerBgError.value = errorMessage(e);
  } finally {
    if (seq === headerEditSeq) headerBgUploading.value = false;
  }
}
// Header height that shows the image at its own proportions across the email
// width (or the chosen custom width)
const headerBgFitError = ref('');
function fitHeaderHeightToImage() {
  headerBgFitError.value = '';
  const img = new window.Image(); // "Image" here is the TipTap extension
  img.onload = () => {
    const widthPct = headerBgSize.value === 'custom' ? clampNum(headerBgWidth.value, 10, 200, 100) : 100;
    headerBgHeight.value = Math.round(EMAIL_WIDTH * (widthPct / 100) * img.naturalHeight / img.naturalWidth);
  };
  img.onerror = () => { headerBgFitError.value = 'Could not read the image size.'; };
  img.src = headerBgImage.value;
}
const HEADER_BG_GRID = ['top', 'center', 'bottom'].flatMap((y) => ['left', 'center', 'right'].map((x) => ({ x, y })));

function onHeaderBgDrop(event) {
  headerBgDragOver.value = false;
  const file = event.dataTransfer?.files?.[0];
  if (file) handleHeaderBgUpload({ target: { files: [file] } });
}

// Header logo upload (into the image library). The new logo reaches the
// header through the editor's live preview (headerPayload).
async function handleHeaderLogoUpload(event) {
  const input = event?.target;
  const file = input?.files?.[0];
  if (input && 'value' in input) input.value = '';
  if (!file) return;
  headerLogoError.value = '';
  headerLogoHint.value = '';
  const fail = (msg) => {
    headerLogoError.value = msg;
    toast(msg, { variant: 'error' });
  };
  if (!ALLOWED_TYPES.includes(file.type)) {
    fail("Use a JPG, PNG, GIF or WebP image. SVG isn't supported in emails.");
    return;
  }
  if (file.size > MAX_UPLOAD_BYTES) {
    fail('That image is over 15 MB.');
    return;
  }
  if (file.size > 100 * 1024) {
    headerLogoHint.value = `This logo is ${Math.round(file.size / 1024)} KB. Logos over 100 KB load slowly in email; a smaller file works better.`;
  }
  const seq = headerEditSeq;
  headerLogoUploading.value = true;
  try {
    const media = await uploadMedia(file, { folderId: uploadFolderId.value });
    followUploadFolder(media);
    if (seq !== headerEditSeq || !showHeaderEditor.value) return; // editor closed or reopened meanwhile
    headerLogo.value = media.url;
    if (!String(headerLogoAlt.value || '').trim()) headerLogoAlt.value = media.name || '';
  } catch (e) {
    if (seq === headerEditSeq) fail(errorMessage(e));
  } finally {
    if (seq === headerEditSeq) headerLogoUploading.value = false;
  }
}

// WYSIWYG Editor for text blocks
function createTextEditor(blockId, initialContent = '') {
  return new Editor({
    extensions: [
      StarterKit,
      Image.configure({
        HTMLAttributes: {
          style: 'max-width: 100%; height: auto;',
        },
      }),
      Link.configure({
        openOnClick: false,
        HTMLAttributes: {
          style: 'color: #3b82f6; text-decoration: underline;',
        },
      }),
      TextAlign.configure({
        types: ['heading', 'paragraph'],
      }),
      TextStyle,
      Color,
    ],
    content: initialContent,
    editorProps: {
      attributes: {
        class: 'prose prose-sm focus:outline-none min-h-[100px] p-3',
      },
    },
    onUpdate: ({ editor }) => {
      updateBlockData(blockId, { content: editor.getHTML() });
    },
  });
}

// Get or create an editor instance for a text block
function getTextEditor(block) {
  const id = block.id;
  const desired = (block.data && block.data.content) ? block.data.content : (block.content || '');
  if (!blockEditors.value[id]) {
    blockEditors.value[id] = createTextEditor(id, desired);
  } else {
    // Keep editor content in sync with block data when changed externally
    try {
      if (blockEditors.value[id].getHTML() !== desired) {
        blockEditors.value[id].commands.setContent(desired, false);
      }
    } catch (e) {}
  }
  return blockEditors.value[id];
}

// Execute simple formatting commands on a block's editor
function execTextCmd(blockId, command) {
  const ed = blockEditors.value[blockId];
  if (!ed) return;
  const chain = ed.chain().focus();
  switch (command) {
    case 'bold':
      chain.toggleBold().run();
      break;
    case 'italic':
      chain.toggleItalic().run();
      break;
    case 'bullet':
      chain.toggleBulletList().run();
      break;
    case 'ordered':
      chain.toggleOrderedList().run();
      break;
    case 'paragraph':
      chain.setParagraph().run();
      break;
    case 'h2':
      chain.toggleHeading({ level: 2 }).run();
      break;
    case 'h3':
      chain.toggleHeading({ level: 3 }).run();
      break;
    default:
      break;
  }
}

async function setTextLink(blockId) {
  const ed = blockEditors.value[blockId];
  if (!ed) return;
  const url = await promptDialog('Link address', { title: 'Insert link', inputType: 'url', placeholder: 'https://' });
  if (url) {
    ed.chain().focus().extendMarkRange('link').setLink({ href: url }).run();
  }
}

// Toggle HTML view
function toggleHtmlView() {
  emit('toggle-html-view');
}

// Preview overlay controls
function openPreview() {
  showPreview.value = true;
}
function closePreview() {
  showPreview.value = false;
  previewResizeObserver?.disconnect();
  previewResizeObserver = null;
}
function handlePreviewBackdropClick(event) {
  if (event.target === event.currentTarget) {
    closePreview();
  }
}

// Button editor data
const buttonText = ref('');
const buttonUrl = ref('');
const buttonTextColor = ref('#ffffff');
const buttonBackground = ref('#c8102e');
const buttonAlign = ref('center');
const buttonRadius = ref('25px');
const buttonFullWidth = ref(false);
const BUTTON_SHAPES = [
  { label: 'Pill', value: '25px' },
  { label: 'Rounded', value: '6px' },
  { label: 'Square', value: '0' },
];

function loadButtonEditor(data = {}) {
  data = normalizeButtonData(data || {});
  buttonText.value = data?.text || 'Click Here';
  buttonUrl.value = data?.url || '#';
  buttonTextColor.value = data?.color || '#ffffff';
  buttonBackground.value = data?.buttonBackground || data?.background || '#c8102e';
  buttonAlign.value = data?.align || 'center';
  buttonRadius.value = data?.borderRadius ?? '25px';
  buttonFullWidth.value = !!data?.fullWidth;
}

function buttonEditorData() {
  return {
    text: buttonText.value,
    url: buttonUrl.value.trim(),
    color: buttonTextColor.value,
    buttonBackground: buttonBackground.value,
    align: buttonAlign.value,
    borderRadius: buttonRadius.value,
    fullWidth: buttonFullWidth.value,
  };
}

// Shown under the link field; a warning, not a block on saving
const buttonUrlWarning = computed(() => {
  const url = (buttonUrl.value || '').trim();
  if (!url || url === '#') return "This button doesn't link anywhere yet.";
  if (!/^(https?:\/\/|mailto:|tel:|\{\{)/i.test(url)) return 'Links usually start with https:// (or mailto: for email).';
  return '';
});

function cancelButtonEdit() {
  revertEditSession();
  showButtonEditor.value = false;
  editingBlock.value = null;
  editingNested.value = null;
}

function saveButtonChanges() {
  applyToEditTarget(buttonEditorData());
  commitEditSession();
  if (editingNested.value) {
    showButtonEditor.value = false;
    editingNested.value = null;
  } else {
    showButtonEditor.value = false;
    editingBlock.value = null;
  }
}

// Columns editor handlers
function adjustColumnsLength(newCount) {
  const n = Math.max(1, Math.min(4, parseInt(newCount || 1, 10)));
  columnCount.value = n;
  if (columnsContent.value.length < n) {
    for (let i = columnsContent.value.length; i < n; i++) {
      columnsContent.value.push(`<p>Column ${i + 1} content</p>`);
    }
  } else if (columnsContent.value.length > n) {
    columnsContent.value = columnsContent.value.slice(0, n);
  }
}

function columnsPayload() {
  // The grid's look, plus its shape when the dialog's column / row count differs
  // from the block's current shape. Cells are reshaped from the block as it is
  // NOW: blocks added and grid buttons used on the canvas while the settings are
  // open must not be overwritten when the settings save.
  const blk = emailBlocks.value.find(b => b.id === editingBlock.value);
  const cols = Math.min(MAX_COLS, Math.max(1, Number(columnCount.value) || 1));
  const rows = Math.min(30, Math.max(1, parseInt(gridRowCount.value, 10) || 1));
  const current = gridShape(blk?.data || {});
  const shape = current.cols === cols && current.rows === rows
    ? {}
    : { cols, rowCount: rows, columns: reshapeCells(blk?.data || {}, cols, rows) };
  const keepWidths = Array.isArray(blk?.data?.widths) && blk.data.widths.length === cols;
  return {
    ...shape,
    gap: columnGap.value,
    itemGap: `${cellItemGapPx({ itemGap: columnItemGap.value })}px`,
    ratio: cols === 2 ? columnLayout.value : 'equal',
    widths: keepWidths && cols === 2 && columnLayout.value === (blk.data.ratio || '50-50') ? blk.data.widths : undefined,
    stackOnMobile: columnStack.value,
    rowLines: gridRowLines.value,
    align: gridAlign.value,
    valign: gridValign.value,
  };
}

function saveColumnChanges() {
  updateBlockData(editingBlock.value, columnsPayload());
  commitEditSession();
  showColumnEditor.value = false;
  editingBlock.value = null;
}

function cancelColumnEdit() {
  revertEditSession();
  showColumnEditor.value = false;
  editingBlock.value = null;
}

// Text editor save/cancel handlers
function saveTextChanges() {
  // Save EmailEditor modal content. If text block, also save background and padding.
  // (commitEditSession runs below, after the content is written)
  saveTextChangesInner();
  commitEditSession();
  showTextEditor.value = false;
  editingBlock.value = null;
  editingNested.value = null;
}

function saveTextChangesInner() {
  if (editingNested.value) {
    const { blockId, colIdx, itemIndex } = editingNested.value;
    const nested = getNestedItem(blockId, colIdx, itemIndex);
    const isText = nested?.type === 'text';
    const payload = {
      content: textModalContent.value,
    };
    if (isText) {
      payload.padding = '15px 35px';
    }
    updateNestedItem(blockId, colIdx, itemIndex, payload);
    showTextEditor.value = false;
    editingNested.value = null;
  } else {
    const blk = emailBlocks.value.find(b => b.id === editingBlock.value);
    if (blk && blk.type === 'text') {
      updateBlockData(editingBlock.value, {
        content: textModalContent.value,
        padding: blk.data?.padding || '15px 35px',
      });
    } else if (blk && blk.type === 'heading') {
      updateBlockData(editingBlock.value, {
        content: textModalContent.value,
      });
    } else {
      updateBlockData(editingBlock.value, { content: textModalContent.value });
    }
    showTextEditor.value = false;
    editingBlock.value = null;
  }
}

function cancelTextEdit() {
  revertEditSession();
  showTextEditor.value = false;
  editingBlock.value = null;
  editingNested.value = null;
}

// Modal backdrop click handler
function handleModalBackdropClick(event) {
  if (event.target === event.currentTarget) {
    cancelTextEdit();
  }
}

// Add keyboard event listener for ESC key
// Dialogs in stacking order (topmost first) with the action that cancels each.
// Escape cancels only the topmost one, so the image library closes before the
// header or image editor underneath it. (The library handles Escape itself in
// a capture listener; this entry is for anyDialogOpen and the focus handling.)
const dialogStack = [
  [showMediaLibrary, () => closeMediaLibrary()],
  [showImageUpload, () => { if (!imageSaving.value) closeImageEditor(); }],
  [showHeaderEditor, () => cancelHeaderEdit()],
  [showFooterEditor, () => cancelFooterEdit()],
  [showButtonEditor, () => cancelButtonEdit()],
  [showLineEditor, () => cancelLineEdit()],
  [showHeadingEditor, () => cancelHeadingEdit()],
  [showBlockSettings, () => cancelBlockSettings()],
  [showColumnEditor, () => cancelColumnEdit()],
  [showTextEditor, () => cancelTextEdit()],
  [showSourceEditor, () => cancelSourceEdit()],
  [showPreview, () => closePreview()],
];
// ---- Settings panel + live preview -------------------------------------------
// From 1024px wide, block editors open in the left sidebar (the "panel") instead
// of a modal, so the email stays visible. In both modes an editor previews its
// changes on the canvas as you make them: Save keeps them as one undo step,
// Cancel puts the block back as it was. The image editor (cropper, upload) and
// the Source / Preview / logo library dialogs always stay modal.
const panelMode = ref(false);
const panelEl = ref(null);
const panelTarget = computed(() => (panelMode.value && panelEl.value ? panelEl.value : 'body'));
const PANEL_EDITORS = {
  text: { open: showTextEditor, save: () => saveTextChanges(), payload: () => ({ content: textModalContent.value }) },
  heading: { open: showHeadingEditor, save: () => saveHeadingChanges(), payload: () => headingPayload() },
  button: { open: showButtonEditor, save: () => saveButtonChanges(), payload: () => buttonEditorData() },
  header: { open: showHeaderEditor, save: () => saveHeaderChanges(), payload: () => headerPayload() },
  footer: { open: showFooterEditor, save: () => saveFooterChanges(), payload: () => footerPayload() },
  line: { open: showLineEditor, save: () => saveLineChanges(), payload: () => linePayload() },
  settings: { open: showBlockSettings, save: () => saveBlockSettings(), payload: () => blockSettingsPayload() },
  columns: { open: showColumnEditor, save: () => saveColumnChanges(), payload: () => columnsPayload() },
};
const PANEL_TITLES = { text: 'Text', heading: 'Heading', button: 'Button', header: 'Header', footer: 'Footer', line: 'Divider / Spacer', settings: 'Block settings', columns: 'Columns' };
// Editors that stay modal even in panel mode (they still preview live)
const MODAL_EDITORS = ['text'];
const activeEditorKey = computed(() => Object.keys(PANEL_EDITORS).find((k) => !!PANEL_EDITORS[k].open.value) || null);
const panelOpen = computed(() => panelMode.value && !!activeEditorKey.value && !MODAL_EDITORS.includes(activeEditorKey.value));
const panelTitle = computed(() => {
  const k = activeEditorKey.value;
  if (k === 'line') return showLineEditor.value === 'spacer' ? 'Spacer' : 'Divider';
  return PANEL_TITLES[k] || '';
});
// ---- Drawer mode for the left panel ----------------------------------------
// The left panel (block list, or a block's settings) sits beside the canvas only
// when there is room for it AND the email at full width. Otherwise it becomes a
// drawer that slides in from the left edge of the window, over the app's
// navigation, so the email keeps its real width and stays visible while editing.
const CANVAS_NEEDS = EMAIL_WIDTH + 60 + 48; // email + toolbar gutter + canvas padding
const builderWidth = ref(0);
const mdUp = ref(false);
const paletteDrawerOpen = ref(false);
const paletteToggleEl = ref(null);
const drawerMode = computed(() => {
  if (!mdUp.value || !builderWidth.value) return false;
  const leftWidth = panelOpen.value ? 400 : 240;
  return builderWidth.value < leftWidth + CANVAS_NEEDS;
});
// The left column is shown as a drawer right now
const drawerVisible = computed(() => drawerMode.value && (panelOpen.value || paletteDrawerOpen.value));
function openPaletteDrawer() {
  paletteDrawerOpen.value = true;
  nextTick(() => document.querySelector('[data-builder-sidebar] button[data-block-type]')?.focus());
}
function closePaletteDrawer({ restoreFocus = true } = {}) {
  if (!paletteDrawerOpen.value) return;
  paletteDrawerOpen.value = false;
  if (restoreFocus) nextTick(() => paletteToggleEl.value?.focus());
}
let builderResizeObserver = null;
let mdMedia = null;
const onMdChange = () => { mdUp.value = !!mdMedia?.matches; };
onMounted(() => {
  mdMedia = window.matchMedia('(min-width: 768px)');
  onMdChange();
  mdMedia.addEventListener?.('change', onMdChange);
  if (builderRootEl.value && typeof ResizeObserver !== 'undefined') {
    builderResizeObserver = new ResizeObserver(([entry]) => { builderWidth.value = Math.round(entry.contentRect.width); });
    builderResizeObserver.observe(builderRootEl.value);
  }
});
onBeforeUnmount(() => {
  builderResizeObserver?.disconnect();
  mdMedia?.removeEventListener?.('change', onMdChange);
});
// Leaving drawer mode (window got wider) closes the block-list drawer
watch(drawerMode, (on) => { if (!on) paletteDrawerOpen.value = false; });

const isPanelDialog = (openRef) => panelMode.value
  && Object.entries(PANEL_EDITORS).some(([key, e]) => e.open === openRef && !MODAL_EDITORS.includes(key));

// Top-level block the open editor works on (nested items belong to their block)
function editTargetBlockId() {
  return editingNested.value?.blockId || editingBlock.value || null;
}

// The block as it was when the editor opened
function editSessionOriginal(blockId) {
  if (!editSession || !blockId) return null;
  return JSON.parse(editSession.before).find((b) => b.id === blockId) || null;
}

function startEditSession() {
  editSession = { before: snapshotBlocks(), lastPayload: undefined };
  editSessionActive.value = true;
}

// Keep the live changes: one undo step for the whole edit
function commitEditSession() {
  if (!editSession) return;
  editSession = null;
  editSessionActive.value = false;
  updateContent();
}

// Put the blocks back as they were when the editor opened
function revertEditSession() {
  if (!editSession) return;
  const before = editSession.before;
  editSession = null;
  editSessionActive.value = false;
  if (before === snapshotBlocks()) return;
  restoringHistory = true;
  try {
    emailBlocks.value = JSON.parse(before);
    updateContent();
  } finally {
    restoringHistory = false;
    lastSnapshot = before;
  }
}

// Save whatever editor is open (used before opening another one)
function finishActiveEdit() {
  const key = activeEditorKey.value;
  if (key) PANEL_EDITORS[key].save();
}

// Editor opened / closed. Sync, so the session exists before any change.
watch(activeEditorKey, (key, prev) => {
  if (key && !prev) startEditSession();
  else if (!key && prev) commitEditSession(); // closed some other way: keep the changes
}, { flush: 'sync' });

// Live preview: apply the open editor's values whenever they change
const livePayload = computed(() => {
  const key = activeEditorKey.value;
  if (!key) return null;
  try {
    const p = PANEL_EDITORS[key].payload();
    return p ? JSON.stringify(p) : null;
  } catch (e) {
    return null;
  }
});
watch(livePayload, (json) => {
  if (!json || !editSession) return;
  // The first value is what the editor loaded: nothing to apply yet
  if (editSession.lastPayload === undefined) { editSession.lastPayload = json; return; }
  if (json === editSession.lastPayload) return;
  editSession.lastPayload = json;
  applyToEditTarget(JSON.parse(json));
});

// When a block's settings open in the panel, make sure the whole builder is on
// screen: otherwise the panel's lower part (its Save / Apply buttons) can sit
// below the window (or under a sticky bar, if a page has one).
const builderRootEl = ref(null);
function revealBuilder() {
  const el = builderRootEl.value;
  if (!el) return;
  const r = el.getBoundingClientRect();
  const bar = document.querySelector('[data-campaign-action-bar]')?.getBoundingClientRect();
  const bottomLimit = bar && bar.top < window.innerHeight ? bar.top - 8 : window.innerHeight - 8;
  const scroller = el.closest('main') || document.scrollingElement;
  const topLimit = scroller === document.scrollingElement ? 0 : scroller.getBoundingClientRect().top;
  if (r.top < topLimit || r.bottom > bottomLimit) {
    el.scrollIntoView({ block: 'start', behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
  }
}

// In panel mode, focus the panel's first field when an editor opens
watch(activeEditorKey, async (key, prev) => {
  if (!key || key === prev || !panelMode.value) return;
  await nextTick();
  if (!MODAL_EDITORS.includes(key)) revealBuilder();
  const panel = panelEl.value;
  if (!panel || panel.contains(document.activeElement)) return;
  const field = focusableIn(panel).find((x) => /^(INPUT|TEXTAREA|SELECT)$/.test(x.tagName) && x.type !== 'file' && x.type !== 'color');
  field?.focus({ preventScroll: true });
});

let panelMedia = null;
const onPanelMediaChange = () => { panelMode.value = !!panelMedia?.matches; };
onMounted(() => {
  panelMedia = window.matchMedia('(min-width: 1024px)');
  onPanelMediaChange();
  panelMedia.addEventListener?.('change', onPanelMediaChange);
});
onBeforeUnmount(() => panelMedia?.removeEventListener?.('change', onPanelMediaChange));

// Clicking a block in panel mode opens its settings (controls inside it keep
// their own behaviour)
function onBlockClick(event, block) {
  selectBlock(block.id);
  // Images and text edit in a modal: open it with Edit, a double-click or Enter
  if (!panelMode.value || block.type === 'image' || block.type === 'text') return;
  const t = event.target;
  if (t instanceof Element && t.closest('button, select, input, textarea, label, [role="toolbar"], [data-drag-handle]')) return;
  if (activeEditorKey.value && editTargetBlockId() === block.id && !editingNested.value) return;
  editBlock(block.id);
}

// Modal dialogs only: panel editors don't trap focus or block the canvas
const anyDialogOpen = computed(() => dialogStack.some(([open]) => open.value && !isPanelDialog(open)));

function topDialogElement() {
  if (showMediaLibrary.value) {
    const lib = document.querySelector('[data-media-library-dialog]');
    if (lib) return lib;
  }
  const all = [...document.querySelectorAll('[data-builder-dialog]')].filter((d) => !panelEl.value?.contains(d));
  return all.length ? all[all.length - 1] : null;
}

function focusableIn(el) {
  return [...el.querySelectorAll('a[href], button:not([disabled]), input:not([disabled]):not([type=hidden]), select:not([disabled]), textarea:not([disabled]), [contenteditable="true"], [tabindex]:not([tabindex="-1"])')]
    .filter((x) => x.offsetParent !== null || x.getClientRects().length);
}

function handleKeydown(event) {
  if (event.key === 'Escape') {
    // The rich-text editor's own link/image dialogs handle their Escape first
    if (event.defaultPrevented) return;
    const top = dialogStack.find(([open]) => open.value);
    if (top && isPanelDialog(top[0])) {
      event.preventDefault();
      finishActiveEdit();
    } else if (top) {
      event.preventDefault();
      top[1]();
    } else if (cellPicker.value) {
      event.preventDefault();
      closeCellPicker({ restoreFocus: true });
    } else if (paletteDrawerOpen.value) {
      event.preventDefault();
      closePaletteDrawer();
    } else if (selectedBlockId.value && !event.target?.closest?.('input, textarea, select, [contenteditable="true"]')) {
      clearSelection();
    }
    return;
  }
  // Undo / redo, unless the user is typing in a field (which has its own undo)
  const mod = event.metaKey || event.ctrlKey;
  if (mod && !anyDialogOpen.value && !editSessionActive.value && /^[zy]$/i.test(event.key)) {
    const t = event.target;
    const typing = t && (t.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(t.tagName));
    if (!typing) {
      event.preventDefault();
      if (event.key.toLowerCase() === 'y' || event.shiftKey) redo(); else undo();
      return;
    }
  }
  // Keep Tab focus inside the open dialog
  if (event.key === 'Tab' && anyDialogOpen.value) {
    const dialog = topDialogElement();
    if (!dialog) return;
    const items = focusableIn(dialog);
    if (!items.length) return;
    const first = items[0];
    const last = items[items.length - 1];
    if (!dialog.contains(document.activeElement)) {
      event.preventDefault();
      first.focus();
    } else if (event.shiftKey && document.activeElement === first) {
      event.preventDefault();
      last.focus();
    } else if (!event.shiftKey && document.activeElement === last) {
      event.preventDefault();
      first.focus();
    }
  }
}

// Move focus into a dialog when it opens, and back to where it was when it closes
let focusBeforeDialog = null;
watch(anyDialogOpen, async (open) => {
  if (open) {
    focusBeforeDialog = document.activeElement;
    await nextTick();
    const dialog = topDialogElement();
    if (dialog && !dialog.contains(document.activeElement)) {
      const items = focusableIn(dialog);
      const preferred = dialog.querySelector('[data-dialog-focus]');
      if (preferred) {
        preferred.focus({ preventScroll: true });
      } else {
        const field = items.find((x) => /^(INPUT|TEXTAREA|SELECT)$/.test(x.tagName) && x.type !== 'file') || items[0];
        field?.focus();
      }
    }
  } else if (focusBeforeDialog && document.contains(focusBeforeDialog)) {
    focusBeforeDialog.focus();
    focusBeforeDialog = null;
  }
});

// Add event listeners when component mounts
onMounted(() => {
  document.addEventListener('keydown', handleKeydown);
  document.addEventListener('pointerdown', onDocumentPointerDown, true);
});

// Remove event listeners when component unmounts
onBeforeUnmount(() => {
  document.removeEventListener('keydown', handleKeydown);
  document.removeEventListener('pointerdown', onDocumentPointerDown, true);
});

// Source editor overlay helpers
function openSourceEditor() {
  sourceContent.value = buildEmailDocument(true);
  showSourceEditor.value = true;
}

function handleSourceBackdropClick(event) {
  if (event.target === event.currentTarget) {
    cancelSourceEdit();
  }
}

// Source editor functions
function toggleSourceEditor() {
  if (showSourceEditor.value) {
    showSourceEditor.value = false;
  } else {
    sourceContent.value = buildEmailDocument(true);
    showSourceEditor.value = true;
  }
}

function applySourceChanges() {
  try {
    const html = (sourceContent.value || '').trim();
    if (!html) {
      // No content provided; just close the editor without changes
      showSourceEditor.value = false;
      return;
    }
    const blocks = blocksFromSource(html) || parseHtmlIntoBlocks(html);
    if (Array.isArray(blocks) && blocks.length > 0) {
      emailBlocks.value = blocks;
      updateContent();
    }
  } catch (e) {
    console.error('Could not apply HTML source', e);
    showNotice('Could not apply the HTML. Nothing was changed.');
  } finally {
    showSourceEditor.value = false;
  }
}

// Same markup, ignoring formatting whitespace between tags and attribute quoting
function normalizeMarkup(html) {
  const t = document.createElement('template');
  t.innerHTML = html || '';
  return t.innerHTML.replace(/>\s+</g, '><').replace(/\s+/g, ' ').trim();
}

// ---- Source -> blocks ----
// Each block's HTML in the Source dialog follows a <!-- block:ID --> marker.
//  - unchanged HTML: the block is kept exactly as it was;
//  - edited HTML: the block keeps its type and settings, and the parts its
//    editor controls (text, links, images, colours...) are read back from the
//    edited HTML (readBlockFromHtml);
//  - HTML without a marker (pasted, or a marker was deleted) is parsed into
//    new blocks by parseHtmlIntoBlocks.
// Returns null when the HTML is not built like this editor's email.
function blocksFromSource(html) {
  const doc = new DOMParser().parseFromString(html, 'text/html');
  const container = doc.querySelector('.newsletter-container');
  if (!container) return null;

  const byId = new Map(emailBlocks.value.map((b) => [b.id, b]));
  const used = new Set();
  const segments = [];
  let current = { id: null, nodes: [] };
  for (const node of container.childNodes) {
    const marker = node.nodeType === Node.COMMENT_NODE && node.textContent.match(/^\s*block:(\S+)\s*$/);
    if (marker) {
      segments.push(current);
      current = { id: marker[1], nodes: [] };
    } else if (node.nodeType === Node.ELEMENT_NODE || (node.nodeType === Node.TEXT_NODE && node.textContent.trim())) {
      current.nodes.push(node);
    }
  }
  segments.push(current);

  const nodeHtml = (n) => (n.nodeType === Node.ELEMENT_NODE ? n.outerHTML : `<p>${escapeSource(n.textContent.trim())}</p>`);
  const result = [];
  for (const seg of segments) {
    if (!seg.nodes.length) continue; // marker with its HTML removed: the block was deleted
    const original = seg.id && !used.has(seg.id) ? byId.get(seg.id) : null;
    if (!original) {
      result.push(...matchOrParse(seg.nodes.map(nodeHtml)));
      continue;
    }
    used.add(seg.id);
    // The block owns as many top-level elements as its own HTML has; anything
    // after that (e.g. a marker was deleted) is treated as new content
    const own = Math.max(1, elementCount(original.content));
    const mine = seg.nodes.slice(0, own);
    const extra = seg.nodes.slice(own);
    const html = mine.map(nodeHtml).join('');
    if (normalizeMarkup(html) === normalizeMarkup(original.content)) {
      result.push(original);
    } else {
      result.push(readBlockFromHtml(original, html));
    }
    if (extra.length) result.push(...matchOrParse(extra.map(nodeHtml)));
  }
  return result;
}

function elementCount(html) {
  const t = document.createElement('template');
  t.innerHTML = html || '';
  return t.content.children.length;
}

// Marker-less HTML: reuse any block whose HTML matches exactly, parse the rest
function matchOrParse(htmlParts) {
  const known = new Map();
  for (const block of emailBlocks.value) {
    const key = normalizeMarkup(block.content);
    if (!known.has(key)) known.set(key, []);
    known.get(key).push(block);
  }
  const out = [];
  let changed = [];
  const flush = () => { if (changed.length) out.push(...parseHtmlIntoBlocks(changed.join(''))); changed = []; };
  for (const part of htmlParts) {
    const match = known.get(normalizeMarkup(part));
    if (match?.length) { flush(); out.push(match.shift()); } else changed.push(part);
  }
  flush();
  return out;
}

// Header background image settings back from its style attribute
function readHeaderBackground(root) {
  const style = root?.getAttribute?.('style') || '';
  const url = style.match(/background-image\s*:[^;]*url\(\s*['"]?([^'")]+)['"]?\s*\)/i);
  if (!url) return { bgImage: '', bgOverlay: 0 };
  const alpha = style.match(/linear-gradient\(\s*rgba\(\s*0\s*,\s*0\s*,\s*0\s*,\s*([\d.]+)/i);
  // Last background-position / background-size: with an overlay its last item is the image's
  const last = (prop) => { const all = [...style.matchAll(new RegExp(`(?:^|;)\\s*${prop}\\s*:\\s*([^;]+)`, 'gi'))]; return all.length ? all[all.length - 1][1].split(',').pop().trim().toLowerCase() : ''; };
  const pos = last('background-position').match(/^(left|center|right)\s+(top|center|bottom)$/);
  const size = last('background-size');
  const pct = size.match(/^(\d+)%\s+auto$/);
  const minH = style.match(/(?:^|;)\s*min-height\s*:\s*(\d+)px/i);
  return {
    bgImage: url[1].trim(),
    bgOverlay: alpha ? Math.round(parseFloat(alpha[1]) * 100) : 0,
    bgPosX: pos ? pos[1] : 'center',
    bgPosition: pos ? pos[2] : 'center',
    bgSize: size === 'contain' ? 'contain' : (pct ? 'custom' : 'cover'),
    bgWidth: pct ? Number(pct[1]) : 100,
    bgHeight: minH ? Number(minH[1]) : 0,
  };
}

// One property from an element's style attribute, as written (colours stay hex)
function styleOf(el, prop) {
  const m = (el?.getAttribute?.('style') || '').match(new RegExp(`(?:^|;)\\s*${prop}\\s*:\\s*([^;]+)`, 'i'));
  return m ? m[1].trim() : undefined;
}
// Undo the Format button's line breaks and indentation in read-back HTML
const tidyHtml = (html) => String(html ?? '').replace(/\s*\n\s*/g, ' ').trim();
const pick = (obj) => Object.fromEntries(Object.entries(obj).filter(([, v]) => v !== undefined && v !== null));

// Reads the editor-controlled parts of a block back from its edited HTML.
// Unknown or unreadable markup keeps the block's type with the HTML as written.
function readBlockFromHtml(block, html) {
  const t = document.createElement('template');
  t.innerHTML = html;
  const root = t.content.firstElementChild;
  if (!root) return { ...block, content: html };
  try {
    const data = { ...(block.data || {}), ...readBlockData(block, root) };
    // A new image address makes it a plain image: the library settings belonged
    // to the old one (reopening it finds the new one in the library, if it's there)
    if (block.type === 'image' && data.src !== (block.data || {}).src) {
      for (const k of IMAGE_OPTION_KEYS) delete data[k];
    }
    return { ...block, data, content: getBlockHtml(block.type, data) };
  } catch (e) {
    console.warn('Kept edited HTML as written for block', block.id, e);
    return { ...block, content: html };
  }
}

function readBlockData(block, root) {
  const old = block.data || {};
  const wrapperBg = styleOf(root, 'background');
  const common = pick({ blockBackground: wrapperBg !== undefined && (old.blockBackground || wrapperBg !== 'transparent') ? wrapperBg : undefined });
  switch (block.type) {
    case 'text':
      return pick({
        ...common,
        content: tidyHtml(root.innerHTML),
        padding: old.fullWidth ? undefined : styleOf(root, 'padding'),
        fontSize: styleOf(root, 'font-size'),
        lineHeight: styleOf(root, 'line-height'),
        color: styleOf(root, 'color'),
      });
    case 'heading': {
      const h = root.querySelector('h1, h2, h3, h4, h5, h6');
      if (!h) return { ...common, content: tidyHtml(root.innerHTML) };
      const align = styleOf(root, 'text-align');
      return pick({
        ...common,
        content: tidyHtml(h.innerHTML),
        level: Math.min(3, Number(h.tagName[1]) || old.level || 2),
        fontSize: styleOf(h, 'font-size'),
        color: styleOf(h, 'color'),
        align: ['left', 'center', 'right'].includes(align) ? align : undefined,
        padding: styleOf(root, 'padding'),
      });
    }
    case 'button': {
      const a = root.querySelector('a');
      const align = styleOf(root, 'text-align');
      return pick({
        ...common,
        text: a ? a.textContent.replace(/\s+/g, ' ').trim() : undefined,
        url: a?.getAttribute('href') ?? undefined,
        buttonBackground: a ? styleOf(a, 'background') : undefined,
        color: a ? styleOf(a, 'color') : undefined,
        borderRadius: a ? styleOf(a, 'border-radius') : undefined,
        padding: a ? styleOf(a, 'padding') : undefined,
        align: ['left', 'center', 'right'].includes(align) ? align : undefined,
        fullWidth: a ? styleOf(a, 'display') === 'block' : undefined,
      });
    }
    case 'image': {
      const img = root.querySelector('img');
      if (!img) return common; // still a placeholder
      const link = img.closest('a');
      // The width attribute is derived (Outlook) and not read back
      const cssWidth = styleOf(img, 'width');
      return pick({
        ...common,
        src: img.getAttribute('src') || old.src,
        alt: img.getAttribute('alt') ?? '',
        link: link ? link.getAttribute('href') : '',
        width: /^\d{1,3}%$/.test(cssWidth || '') ? cssWidth : undefined,
      });
    }
    case 'header': {
      const h1 = root.querySelector('h1');
      const sub = h1 ? h1.nextElementSibling : root.querySelector('p');
      const img = root.querySelector('img');
      const logoLink = img?.closest('a');
      return pick({
        ...common,
        title: h1 ? h1.textContent.replace(/\s+/g, ' ').trim() : '',
        subtitle: sub && sub.tagName === 'P' ? sub.innerText?.trim() ?? sub.textContent.trim() : '',
        textColor: styleOf(root, 'color'),
        logo: img ? img.getAttribute('src') : '',
        logoAlt: img ? img.getAttribute('alt') || '' : old.logoAlt,
        logoUrl: logoLink ? logoLink.getAttribute('href') : (img ? '' : old.logoUrl),
        ...readHeaderBackground(root),
      });
    }
    case 'footer': {
      const paras = [...root.children].filter((c) => c.tagName === 'P');
      const linksP = paras.find((p) => p.querySelector('a'));
      const copyP = paras.filter((p) => p !== linksP).pop();
      const first = root.firstElementChild && root.firstElementChild.tagName === 'DIV' ? root.firstElementChild : null;
      return pick({
        ...common,
        content: first ? tidyHtml(first.innerHTML) : old.content,
        links: linksP ? [...linksP.querySelectorAll('a')].map((a) => ({ text: a.textContent.replace(/\s+/g, ' ').trim(), url: a.getAttribute('href') || '' })) : [],
        copyright: copyP ? copyP.textContent.replace(/\s+/g, ' ').replace(/^\s*©\s*/, '').trim() : old.copyright,
        textColor: styleOf(root, 'color'),
      });
    }
    case 'divider': {
      const border = styleOf(root, 'border-top') || '';
      const [thickness, style, ...color] = border.split(/\s+/);
      return pick({
        thickness: /^\d/.test(thickness || '') ? thickness : undefined,
        style: ['solid', 'dashed', 'dotted', 'double'].includes(style) ? style : undefined,
        color: color.length ? color.join(' ') : undefined,
        width: styleOf(root, 'width'),
      });
    }
    case 'spacer':
      return pick({ ...common, height: styleOf(root, 'height') });
    case 'columns': {
      const cells = normalizeCells(old);
      // Cells in row order, from this block's own table (not nested tables)
      const tds = [...root.querySelectorAll('table tr > td')].filter((td) => td.closest('table')?.parentElement === root);
      return pick({
        ...common,
        padding: old.fullWidth ? undefined : styleOf(root, 'padding'),
        // Old Table List HTML has "Cell N" placeholders in empty cells
        columns: cells.map((cell, i) => ({ ...cell, items: readCellItems(cell.items, tds[i], /^Cell \d+$/) })),
      });
    }
    default:
      return {};
  }
}

// A Columns / Table List cell: items whose HTML is unchanged are kept; when the
// cell still has one element per item, each edited item keeps its type and is
// read back like a block; otherwise the cell's HTML becomes text items.
function readCellItems(items, cell, placeholderText = null) {
  const list = Array.isArray(items) ? items : [];
  if (!cell) return list;
  // Unwrap the "space between blocks" wrappers so each child is one item again
  const children = [...cell.children].map((el) => (el.hasAttribute('data-cell-gap') && el.children.length === 1 ? el.firstElementChild : el));
  if (!children.length || (placeholderText && !list.length && placeholderText.test(cell.textContent.trim()))) return [];
  const rendered = (it) => cellItemHtml(it);
  if (children.length === list.length) {
    return list.map((it, i) => {
      const html = children[i].outerHTML;
      if (normalizeMarkup(html) === normalizeMarkup(rendered(it))) return it;
      const read = readBlockFromHtml(it, html);
      if (it.type === 'text' || it.type === 'heading') read.data = { ...read.data, padding: it.data?.padding ?? '0' };
      return { ...read, content: getBlockHtml(read.type, read.data) };
    });
  }
  return children.map((el) => ({
    id: generateBlockId(),
    type: 'text',
    data: { content: el.outerHTML, padding: '0', fullWidth: false },
    content: el.outerHTML,
  }));
}

function cancelSourceEdit() {
  showSourceEditor.value = false;
}

onBeforeUnmount(() => {
  // Remove event listener
  document.removeEventListener('keydown', handleKeydown);
  
  if (textEditor.value) {
    textEditor.value.destroy();
    textEditor.value = null;
  }
  // Destroy all per-block editors
  Object.values(blockEditors.value).forEach((ed) => {
    try { ed.destroy(); } catch (e) {}
  });
  blockEditors.value = {};
});

// Emit initial content so parent has html on first render
onMounted(() => {
  const parsed = safeParseJson(props.modelValue);
  if (applyStructure(parsed)) {
    return;
  }
  // Prefer initialHtml if provided
  if (typeof props.initialHtml === 'string' && props.initialHtml.trim() !== '') {
    try {
      const blocks = parseHtmlIntoBlocks(props.initialHtml);
      if (Array.isArray(blocks) && blocks.length) {
        isApplying.value = true;
        emailBlocks.value = blocks;
        dedupeAndNormalizeFooter();
        isApplying.value = false; markBaseline();
        return;
      }
    } catch (e) {
      // ignore and fall through
    }
  }
  // Fallback: if modelValue is a non-empty string, try to treat it as HTML
  if (typeof props.modelValue === 'string' && props.modelValue.trim() !== '') {
    try {
      const blocks = parseHtmlIntoBlocks(props.modelValue);
      if (Array.isArray(blocks) && blocks.length) {
        isApplying.value = true;
        emailBlocks.value = blocks;
        dedupeAndNormalizeFooter();
        isApplying.value = false; markBaseline();
        return;
      }
    } catch (e) {
      // ignore and fall through to defaults
    }
  }
  // No valid incoming structure; emit defaults
  updateContent();
});

// Keep builder in sync if parent provides a different structure
watch(
  () => props.modelValue,
  (newVal) => {
    // Our own update coming back: the blocks already match. Re-applying would
    // rebuild every block and reset the undo baseline mid-edit.
    if (typeof newVal === 'string' && newVal === lastEmittedStructure) return;
    const parsed = safeParseJson(newVal);
    if (applyStructure(parsed)) return;
    if (typeof props.initialHtml === 'string' && props.initialHtml.trim() !== '') {
      try {
        const blocks = parseHtmlIntoBlocks(props.initialHtml);
        if (Array.isArray(blocks) && blocks.length) {
          isApplying.value = true;
          emailBlocks.value = blocks;
          dedupeAndNormalizeFooter();
          isApplying.value = false; markBaseline();
          return;
        }
      } catch (e) {
        // ignore
      }
    }
    if (typeof newVal === 'string' && newVal.trim() !== '') {
      try {
        const blocks = parseHtmlIntoBlocks(newVal);
        if (Array.isArray(blocks) && blocks.length) {
          isApplying.value = true;
          emailBlocks.value = blocks;
          dedupeAndNormalizeFooter();
          isApplying.value = false; markBaseline();
        }
      } catch (e) {
        // ignore
      }
    }
  }
);

// React if initialHtml changes
watch(
  () => props.initialHtml,
  (newHtml) => {
    if (typeof newHtml === 'string' && newHtml.trim() !== '') {
      // Guard: if the incoming HTML matches what this builder just emitted,
      // ignore to prevent a parse/apply feedback loop (notably in campaigns page wrapper)
      if (newHtml === finalHtmlContent.value) {
        return;
      }
      try {
        const blocks = parseHtmlIntoBlocks(newHtml);
        if (Array.isArray(blocks) && blocks.length) {
          isApplying.value = true;
          emailBlocks.value = blocks;
          dedupeAndNormalizeFooter();
          isApplying.value = false; markBaseline();
        }
      } catch (e) {
        // ignore
      }
    }
  }
);

// Header editor save/cancel
function stepHeaderFontSize(current, delta, min, max) {
  const n = parseInt(String(current), 10);
  const base = Number.isFinite(n) ? n : (delta > 0 ? min : max);
  return Math.min(max, Math.max(min, base + delta)) + 'px';
}

function headerPayload() {
  return {
    title: headerTitle.value,
    subtitle: headerSubtitle.value,
    titleSize: headerTitleSize.value,
    subtitleSize: headerSubtitleSize.value,
    titleBold: headerTitleBold.value,
    textColor: headerTextColor.value,
    logo: headerLogo.value,
    logoAlt: headerLogoAlt.value,
    logoUrl: headerLogoUrl.value,
    logoAlignment: headerLogoAlignment.value,
    logoSize: headerLogoSize.value,
    logoPadding: headerLogoPadding.value,
    bgImage: headerBgImage.value,
    bgPosition: headerBgPosition.value,
    bgPosX: headerBgPosX.value,
    bgSize: headerBgSize.value,
    bgWidth: headerBgWidth.value,
    bgHeight: headerBgImage.value ? headerBgHeight.value : 0,
    bgOverlay: headerBgImage.value ? headerBgOverlay.value : 0,
  };
}

function saveHeaderChanges() {
  newHeaderEditSession();
  updateBlockData(editingBlock.value, headerPayload());
  commitEditSession();
  showHeaderEditor.value = false;
  editingBlock.value = null;
}

// Footer editor save/cancel
function footerPayload() {
  return {
    content: footerContent.value,
    textColor: footerTextColor.value,
    copyright: footerCopyright.value,
  };
}

function saveFooterChanges() {
  updateBlockData(editingBlock.value, footerPayload());
  commitEditSession();
  showFooterEditor.value = false;
  editingBlock.value = null;
}

function cancelHeaderEdit() {
  newHeaderEditSession();
  revertEditSession();
  showHeaderEditor.value = false;
  editingBlock.value = null;
}

function cancelFooterEdit() {
  revertEditSession();
  showFooterEditor.value = false;
  editingBlock.value = null;
}

// Block movement functions
function moveBlockUp(blockId) {
  const index = emailBlocks.value.findIndex(b => b.id === blockId);
  if (index > 0) {
    const block = emailBlocks.value.splice(index, 1)[0];
    emailBlocks.value.splice(index - 1, 0, block);
    updateContent();
  }
}

function moveBlockDown(blockId) {
  const index = emailBlocks.value.findIndex(b => b.id === blockId);
  if (index < emailBlocks.value.length - 1) {
    const block = emailBlocks.value.splice(index, 1)[0];
    emailBlocks.value.splice(index + 1, 0, block);
    updateContent();
  }
}
// Selection handler for blocks
function selectBlock(blockId) {
  selectedBlockId.value = blockId;
}

// Deselect, and move keyboard focus off the block so its toolbar hides too
function clearSelection() {
  selectedBlockId.value = null;
  const active = document.activeElement;
  if (active && emailCanvasRef.value?.contains(active)) active.blur();
}

// A press anywhere that isn't a block (empty canvas, the area around it, the
// rest of the page) ends the selection. Dialogs, the app dialog/toasts and the
// notice bar don't count, since they act on the selected block.
function onDocumentPointerDown(event) {
  const t = event.target;
  if (!(t instanceof Element)) return;
  if (cellPicker.value && !t.closest('[data-cell-picker], [data-cell-dropzone]')) cellPicker.value = null;
  if (paletteDrawerOpen.value && !t.closest('[data-builder-sidebar], [data-palette-toggle], [data-builder-dialog], [data-app-dialog]')) {
    closePaletteDrawer({ restoreFocus: false });
  }
  if (panelOpen.value && !anyDialogOpen.value
      && !t.closest('[data-builder-panel], [data-builder-popover], [data-builder-dialog], [data-app-dialog], [data-app-toast], [role="status"]')) {
    // A press on the block being edited keeps editing; anywhere else saves it
    const blockEl = t.closest('[data-block-id]');
    const topBlock = blockEl && [...document.querySelectorAll('.email-canvas [data-block-id]')]
      .find((b) => b.contains(blockEl) && !b.parentElement.closest('[data-block-id]'));
    const editingInside = editingNested.value;
    if (!(topBlock && topBlock.getAttribute('data-block-id') === editTargetBlockId() && !editingInside)) finishActiveEdit();
  }
  if (!selectedBlockId.value || anyDialogOpen.value) return;
  if (t.closest('[data-block-id], [data-builder-dialog], [data-builder-panel], [data-builder-popover], [data-app-dialog], [data-app-toast], [role="status"]')) return;
  clearSelection();
}

// Duplicate a block by id, inserting the clone after the original
function duplicateBlock(blockId) {
  const index = emailBlocks.value.findIndex(b => b.id === blockId);
  if (index === -1) return;
  const original = emailBlocks.value[index];
  const clone = JSON.parse(JSON.stringify(original));
  clone.id = generateBlockId();
  emailBlocks.value.splice(index + 1, 0, clone);
  updateContent();
}

// Alias for removing a block
function deleteBlock(blockId) {
  if (activeEditorKey.value && editTargetBlockId() === blockId) finishActiveEdit();
  removeBlock(blockId);
}

// Drop handler for between blocks
function onDropBetween(event, insertIndex) {
  onDrop(event, insertIndex);
}

// Settings: personalization tokens support
const personalizationTokens = [
  'first_name',
  'last_name',
  'email',
  'organization',
  'current_date',
  'current_year',
];

function insertPersonalizationToken(token) {
  const blockId = showTokensDropdown.value;
  const block = emailBlocks.value.find(b => b.id === blockId);
  if (!block) return;

  const placeholder = `{{ ${token} }}`;

  if (block.type === 'text') {
    const content = (block.data?.content || '') + placeholder;
    updateBlockData(block.id, { content });
  } else if (block.type === 'heading') {
    const content = (block.data?.content || '') + placeholder;
    updateBlockData(block.id, { content });
  } else {
    // For other blocks, append a small text paragraph below
    const appended = (block.content || '') + `<p>${placeholder}</p>`;
    updateBlockContent(block.id, appended);
  }
}

// Insert token directly into the WYSIWYG editor
function insertTokenIntoEditor(token) {
  const placeholder = `{{ ${token} }}`;
  textModalContent.value += placeholder;
}
</script>

<template>
  <!-- Below md the block list sits above the canvas (as a scrolling row) so the
       canvas gets the full width; from md up it is the side-by-side editor. -->
  <!-- From md up the builder fills the window below the app header and above the
       page's action bar, so its toolbar and block list stay in view -->
  <!-- 7rem = app header (5rem) + gaps: the whole builder fits in the window when
       scrolled into view (see the panel watcher), so its toolbar and panel buttons stay reachable -->
  <div ref="builderRootEl" class="flex flex-col md:flex-row md:h-[calc(100vh-7rem)] md:min-h-[34rem] scroll-mt-2 bg-gray-50 dark:bg-gray-900 dark:text-gray-100">
    <!-- Left Sidebar - Blocks & Templates -->
    <!-- Drawer mode: fixed to the window's left edge (over the app navigation) so
         the email keeps its full width; hidden until opened. Teleported to <body>
         because the page content sits in a lower stacking context (z-10) than the
         app's navigation (z-30), which would otherwise cover the drawer. -->
    <Teleport to="body" :disabled="!drawerMode">
    <div data-builder-sidebar
      class="w-full shrink-0 bg-white border-b md:border-b-0 md:border-r border-gray-200 flex flex-col dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100"
      :class="[
        panelOpen ? 'md:w-[25rem]' : 'md:w-60',
        drawerMode ? 'md:fixed md:inset-y-0 md:left-0 md:z-40 md:shadow-2xl md:border-r' : 'transition-[width] duration-200',
        drawerMode && !drawerVisible ? 'md:hidden' : '',
      ]"
      :role="drawerMode && drawerVisible ? 'dialog' : undefined"
      :aria-label="drawerMode && drawerVisible ? (panelOpen ? `${panelTitle} settings` : 'Add a block') : undefined">
      <!-- Settings panel (panel mode): the open block editor is teleported into
           panelEl; the block list comes back when it closes -->
      <section v-show="panelOpen" data-builder-panel :aria-label="`${panelTitle} settings`" class="flex flex-col min-h-0 flex-1">
        <div class="flex items-center gap-2 px-3 py-2.5 border-b border-gray-200 dark:border-gray-600">
          <button type="button" @click="finishActiveEdit"
            class="inline-flex items-center gap-1.5 rounded-md px-2 py-1 text-sm text-gray-600 hover:bg-gray-100 hover:text-gray-900 dark:text-gray-300 dark:hover:bg-gray-700 dark:hover:text-white"
            title="Save and go back to the block list (Esc)">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" class="w-4 h-4" aria-hidden="true"><path fill-rule="evenodd" d="M12.79 5.23a.75.75 0 0 1-.02 1.06L8.832 10l3.938 3.71a.75.75 0 1 1-1.04 1.08l-4.5-4.25a.75.75 0 0 1 0-1.08l4.5-4.25a.75.75 0 0 1 1.06.02Z" clip-rule="evenodd"/></svg>
            Blocks
          </button>
          <span class="ml-auto text-xs text-gray-500 dark:text-gray-400">Changes show live</span>
        </div>
        <div ref="panelEl" class="builder-panel-target flex-1 min-h-0 overflow-y-auto"></div>
      </section>
      <div v-if="drawerMode && paletteDrawerOpen && !panelOpen" class="hidden md:flex items-center justify-between px-4 pt-3">
        <span class="text-sm font-semibold text-gray-900 dark:text-gray-100">Add a block</span>
        <button type="button" @click="closePaletteDrawer()" aria-label="Close block list" title="Close (Esc)"
          class="rounded-md p-1.5 text-gray-500 hover:bg-gray-100 hover:text-gray-800 dark:text-gray-300 dark:hover:bg-gray-700 dark:hover:text-white focus:outline-none focus-visible:ring-2 focus-visible:ring-uh-red">
          <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="w-5 h-5" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12"/></svg>
        </button>
      </div>
      <!-- Sidebar Header -->
      <div v-show="!panelOpen" class="p-3 md:p-4 border-b border-gray-200 dark:border-gray-600 ">
        <div class="flex items-center gap-2 md:mb-4">
          <button type="button"
            @click="activePanel = 'blocks'"
            :class="`px-3 py-2 text-sm font-medium rounded-md transition-colors ${
              activePanel === 'blocks'
                ? 'bg-gray-100 dark:bg-gray-600 text-gray-700 dark:text-gray-100'
                : 'text-gray-600 dark:text-gray-100 hover:bg-gray-100 dark:hover:bg-gray-600 hover:text-gray-900 dark:hover:text-gray-100'
            }`"
          >
            <span>Blocks</span>
          </button>
          <button type="button"
            @click="activePanel = 'templates'"
            :class="`px-3 py-2 text-sm font-medium rounded-md transition-colors ${
              activePanel === 'templates'
                ? 'bg-gray-100 dark:bg-gray-600 text-gray-700 dark:text-gray-100'
                : 'text-gray-600 dark:text-gray-100 hover:bg-gray-100 dark:hover:bg-gray-600 hover:text-gray-900 dark:hover:text-gray-100'
            }`"
          >
            <span>Templates</span>
          </button>
        </div>
      </div>

      <!-- Sidebar Content -->
      <div v-show="!panelOpen" class="flex-1 overflow-x-auto md:overflow-x-visible md:overflow-y-auto p-3 md:p-4">
        <!-- Blocks Panel -->
        <div v-if="activePanel === 'blocks'" class="flex gap-2 md:block md:space-y-5">
          <div v-for="group in blockGroups" :key="group.name" class="contents md:block">
            <h4 class="hidden md:block mb-2 text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ group.name }}</h4>
            <div class="contents md:block md:space-y-1.5">
              <button
                v-for="blockType in group.items"
                :key="blockType.type"
                type="button"
                draggable="true"
                :data-block-type="blockType.type"
                :title="`Add ${blockType.label}: ${blockType.description} (click, or drag onto the email)`"
                @dragstart="onDragStart($event, blockType.type)"
                @dragend="onDragEnd"
                @click="addBlock(blockType.type)"
                class="shrink-0 md:w-full flex items-center gap-3 px-3 py-2 md:px-3 md:py-2 text-left bg-gray-50 rounded-lg cursor-pointer transition-colors dark:bg-gray-900 hover:bg-gray-100 dark:hover:bg-gray-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500"
              >
                <font-awesome-icon :icon="blockType.icon" class="w-4 h-4 shrink-0 text-uh-red dark:text-red-400" aria-hidden="true" />
                <span class="flex flex-col min-w-0">
                  <span class="text-sm font-medium whitespace-nowrap text-gray-900 dark:text-gray-100">{{ blockType.label }}</span>
                  <span class="hidden md:block text-xs text-gray-500 dark:text-gray-400 truncate">{{ blockType.description }}</span>
                </span>
              </button>
            </div>
          </div>
          <p class="hidden md:block text-xs text-gray-600 dark:text-gray-400">Click to add above the footer, or drag to a spot in the email.</p>
        </div>

        <!-- Templates Panel -->
        <div v-else-if="activePanel === 'templates'" class="space-y-3">
          <h3 class="text-sm font-medium text-gray-900 dark:text-gray-100 mb-3">Load Template</h3>
          <div
            v-for="template in templates"
            :key="template.id"
            @click="loadTemplate(template)"
            class="flex justify-center items-center p-3 bg-gray-50 dark:bg-gray-700 rounded-lg cursor-pointer hover:bg-gray-100 dark:hover:bg-gray-600 transition-colors"
          >
            <div class="text-sm font-medium text-gray-900 dark:text-gray-100">{{ template.name }}</div>
            <div class="text-xs text-gray-500 dark:text-gray-400 mt-1">{{ template.description }}</div>
          </div>
          <div v-if="templates.length === 0" class="text-sm text-gray-500 dark:text-gray-400 text-center py-8">
            No templates available
          </div>
        </div>

      </div>
    </div>
    </Teleport>

    <!-- Main Editor Area -->
    <div class="flex-1 min-w-0 flex flex-col">
      <!-- Top Toolbar -->
      <div class="bg-white/80 backdrop-blur border-b border-gray-200 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100">
        <div class="px-3 md:px-6 py-3 flex items-center justify-end gap-2">
          <!-- Drawer mode: the block list opens from here -->
          <button v-if="drawerMode" ref="paletteToggleEl" type="button" data-palette-toggle
            @click="paletteDrawerOpen ? closePaletteDrawer() : openPaletteDrawer()"
            :aria-expanded="paletteDrawerOpen" aria-haspopup="dialog"
            class="mr-auto inline-flex items-center gap-1.5 px-3 py-1.5 text-sm font-medium rounded-md border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-700 text-gray-800 dark:text-gray-100 hover:bg-gray-50 dark:hover:bg-gray-600 focus:outline-none focus-visible:ring-2 focus-visible:ring-uh-red">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" class="w-4 h-4" aria-hidden="true"><path d="M10.75 4.75a.75.75 0 0 0-1.5 0v4.5h-4.5a.75.75 0 0 0 0 1.5h4.5v4.5a.75.75 0 0 0 1.5 0v-4.5h4.5a.75.75 0 0 0 0-1.5h-4.5v-4.5Z"/></svg>
            Blocks
          </button>
          <div class="flex flex-wrap items-center justify-end gap-2">
            <button type="button"
              @click="openSourceEditor"
              class="px-3 py-1.5 text-sm font-medium rounded-md bg-blue-600 text-white hover:bg-blue-700 transition-colors">
              <span class="inline-flex items-center gap-2">
                <font-awesome-icon :icon="['fas','code']" class="w-4 h-4" />
                <span>Source</span>
              </span>
            </button>
            <button type="button"
              @click="openPreview"
              class="px-3 py-1.5 text-sm font-medium rounded-md bg-blue-600 text-white hover:bg-blue-700 transition-colors">
              <span class="inline-flex items-center gap-2">
                <font-awesome-icon :icon="['fas','eye']" class="w-4 h-4" />
                <span>Preview</span>
              </span>
            </button>
            <button type="button" @click="undo" :disabled="!undoStack.length || editSessionActive"
              class="px-2 py-1.5 text-sm rounded-md text-gray-600 dark:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-700 disabled:opacity-40 disabled:cursor-not-allowed"
              title="Undo (Ctrl/Cmd+Z)" aria-label="Undo">
              <font-awesome-icon :icon="['fas','rotate-left']" class="w-4 h-4" />
            </button>
            <button type="button" @click="redo" :disabled="!redoStack.length || editSessionActive"
              class="px-2 py-1.5 text-sm rounded-md text-gray-600 dark:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-700 disabled:opacity-40 disabled:cursor-not-allowed"
              title="Redo (Ctrl/Cmd+Shift+Z)" aria-label="Redo">
              <font-awesome-icon :icon="['fas','rotate-right']" class="w-4 h-4" />
            </button>
          </div>
        </div>
      </div>
      
      

      <!-- Email Canvas -->
      <div class="flex-1 overflow-auto p-2 md:p-6 bg-gray-50 dark:bg-gray-800">
        <!-- md:pr-[60px] leaves room for the block action buttons beside the canvas -->
        <div
          class="mx-auto max-w-[760px] md:pr-[60px]"
        >
          <div
            class="bg-white shadow-lg rounded-lg overflow-visible relative email-canvas"
            role="region"
            aria-label="Email preview"
            ref="emailCanvasRef"
            @click="preventCanvasLinkNavigation"
            @drop="onDrop($event)"
            @dragover="onDragOver($event)"
            @dragleave="clearDragOver"
            style="font-family: 'Source Sans 3', Tahoma, Geneva, Verdana, sans-serif; line-height: 1.6;"
          >
            <!-- Email Content -->
            <div class="min-h-96">
              <!-- Top Drop Zone (index 0) -->
              <div
                v-if="isDropZoneShown(0)"
                class="transition-all duration-150 rounded mx-2"
                :class="dragOverIndex === 0 ? 'h-3 bg-blue-400/60 opacity-100' : 'h-2 bg-blue-200 opacity-60'"
                @dragenter="onDragEnter(0)"
                @dragleave="onDragLeave(0)"
                data-drop-index="0"
                @dragover="onDragOver($event, 0)"
                @drop="onDropAt($event, 0)"
              ></div>
              <div
                v-for="(block, index) in emailBlocks"
                :key="block.id"
                :data-block-id="block.id"
                class="group relative focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500"
                :class="{ 'py-4': block.type === 'divider', 'opacity-40': movingBlockId === block.id }"
                tabindex="0"
                :aria-label="`${blockTypes.find(t => t.type === block.type)?.label || 'Block'} block. Press Enter to edit, Alt+Up or Alt+Down to move.`"
                @click="onBlockClick($event, block)"
                @focus="selectBlock(block.id)"
                @keydown.enter.self.prevent="editBlock(block.id)"
                @keydown.alt.up.self.prevent="moveBlockByKey(block.id, -1)"
                @keydown.alt.down.self.prevent="moveBlockByKey(block.id, 1)"
              >
                <!-- Block Content (static render; dblclick to edit) -->
                <div
                  v-if="block.type !== 'columns' && block.type !== 'tablelist'"
                  class="cursor-pointer"
                  style="display: flow-root;"
                  v-html="renderDateTokens(block.content)"
                  @click.capture="handleCanvasClick($event, block)"
                  @dblclick="editBlock(block.id)"
                ></div>
                <!-- Interactive Columns block: cells in a grid -->
                <div
                  v-else-if="block.type === 'columns'"
                  class="cursor-pointer"
                  @dblclick="openLastNestedAcross(block)"
                >
                  <div
                    class="w-full"
                    :style="{ 
                      padding: (block.data && block.data.fullWidth) ? '0' : (block.data?.padding || '20px 12px'),
                      background: block.data?.blockBackground || 'transparent',
                      margin: block.data?.margin || '0',
                      border: block.data?.border && block.data.border !== 'none' ? (block.data.border === 'custom' ? `${block.data.borderWidth || '1px'} ${block.data.borderStyle || 'solid'} ${block.data.borderColor || '#e5e7eb'}` : block.data.border) : 'none'
                    }"
                  >
                    <div class="grid"
                         :data-grid-cols="gridShape(block.data).cols"
                         :data-grid-rows="gridShape(block.data).rows"
                         :style="{ columnGap: block.data?.rowLines ? '0' : (block.data?.gap || '20px'), rowGap: block.data?.rowLines ? '0' : (block.data?.gap || '20px'), gridTemplateColumns: columnsGridTemplate(block) }">
                      <div
                        v-for="(cell, cellIdx) in normalizeCells(block.data)"
                        :key="`${block.id}-cell-${cellIdx}`"
                        data-grid-cell
                        class="min-h-[64px] p-0"
                        :class="[
                          block.data?.rowLines ? 'border-b border-gray-200 px-3 py-2' : 'border border-dashed border-gray-200 rounded',
                          (block.data?.align || 'center') === 'left' ? 'text-left' : (block.data?.align === 'right' ? 'text-right' : 'text-center'),
                          block.data?.valign === 'middle' ? 'flex flex-col justify-center' : '',
                          { 'ring-2 ring-blue-400': canvasColumnHover?.blockId === block.id && canvasColumnHover?.colIdx === cellIdx }
                        ]"
                        @dragover="onCanvasColumnDragOver($event, block.id, cellIdx)"
                        @dragleave="onCanvasColumnDragLeave(block.id, cellIdx)"
                        @drop="onCanvasColumnDrop($event, block.id, cellIdx)"
                        @dblclick.stop="openLastNestedOrColumns(block, cellIdx)"
                      >
                        <!-- Top insertion drop zone -->
                        <div
                          v-if="(draggedBlock && NESTABLE_TYPES.includes(draggedBlock)) || nestedDragging || movingNestableBlock()"
                          class="h-2 my-1 rounded transition-all"
                          :class="nestedDragOver?.blockId === block.id && nestedDragOver?.colIdx === cellIdx && nestedDragOver?.index === 0 ? 'bg-blue-400' : 'bg-transparent'"
                          data-nested-zone="0"
                          @dragover="onNestedDragOver($event, block.id, cellIdx, 0)"
                          @drop="onNestedDrop($event, block.id, cellIdx, 0)"
                        ></div>

                        <!-- Nested items with controls -->
                        <div v-for="(it, idx) in cell.items" :key="it.id" :data-nested-id="it.id" class="group/item relative"
                             :style="idx > 0 ? { paddingTop: cellItemGapPx(block.data) + 'px' } : null">
                          <div class="max-w-full cursor-grab active:cursor-grabbing"
                               :class="(block.data?.align || 'center') === 'center' ? 'inline-block text-left' : ''"
                               title="Drag to move: within the cell, to another cell, or out into the email"
                               draggable="true"
                               @dragstart="onNestedDragStart($event, block.id, cellIdx, idx)"
                               @dragend="onNestedDragEnd"
                               @dblclick.stop="openNestedEditor(block.id, cellIdx, idx)"
                          >
                            <div v-html="renderDateTokens(cellItemHtml(it))"></div>
                          </div>
                          <div class="absolute top-1 right-1 z-10 flex gap-1 bg-white/90 dark:bg-gray-800/90 shadow rounded px-1 py-0.5 opacity-0 group-hover/item:opacity-100 group-focus-within/item:opacity-100 pointer-events-none group-hover/item:pointer-events-auto group-focus-within/item:pointer-events-auto">
                            <button v-if="idx > 0" type="button" data-nested-move="up" @click.stop="moveNestedByStep(block.id, cellIdx, idx, 'up')" title="Move up" aria-label="Move up in this cell" class="px-1 py-0.5 text-[11px] text-gray-600 dark:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-700 rounded focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500"><font-awesome-icon :icon="['fas', 'arrow-up']" class="w-3 h-3" /></button>
                            <button v-if="idx < cell.items.length - 1" type="button" data-nested-move="down" @click.stop="moveNestedByStep(block.id, cellIdx, idx, 'down')" title="Move down" aria-label="Move down in this cell" class="px-1 py-0.5 text-[11px] text-gray-600 dark:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-700 rounded focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500"><font-awesome-icon :icon="['fas', 'arrow-down']" class="w-3 h-3" /></button>
                            <button v-if="cellIdx > 0" type="button" data-nested-move="prev" @click.stop="moveNestedByStep(block.id, cellIdx, idx, 'prev')" title="Move to previous cell" aria-label="Move to previous cell" class="px-1 py-0.5 text-[11px] text-gray-600 dark:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-700 rounded focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500"><font-awesome-icon :icon="['fas', 'arrow-left']" class="w-3 h-3" /></button>
                            <button v-if="cellIdx < normalizeCells(block.data).length - 1" type="button" data-nested-move="next" @click.stop="moveNestedByStep(block.id, cellIdx, idx, 'next')" title="Move to next cell" aria-label="Move to next cell" class="px-1 py-0.5 text-[11px] text-gray-600 dark:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-700 rounded focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500"><font-awesome-icon :icon="['fas', 'arrow-right']" class="w-3 h-3" /></button>
                            <button type="button" @click.stop="openNestedEditor(block.id, cellIdx, idx)" class="px-1 py-0.5 text-[11px] text-blue-600 dark:text-blue-300 hover:bg-blue-50 dark:hover:bg-gray-700 rounded focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500">Edit</button>
                            <button type="button" @click.stop="removeNestedItem(block.id, cellIdx, idx)" class="px-1 py-0.5 text-[11px] text-red-600 dark:text-red-300 hover:bg-red-50 dark:hover:bg-gray-700 rounded focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500">Delete</button>
                          </div>
                          <div
                            v-if="(draggedBlock && NESTABLE_TYPES.includes(draggedBlock)) || nestedDragging || movingNestableBlock()"
                            class="h-2 my-1 rounded transition-all"
                            :class="nestedDragOver?.blockId === block.id && nestedDragOver?.colIdx === cellIdx && nestedDragOver?.index === (idx + 1) ? 'bg-blue-400' : 'bg-transparent'"
                            :data-nested-zone="idx + 1"
                            @dragover="onNestedDragOver($event, block.id, cellIdx, idx + 1)"
                            @drop="onNestedDrop($event, block.id, cellIdx, idx + 1)"
                          ></div>
                        </div>

                        <!-- Dropzone: drop a block here, or click to pick one -->
                        <div v-if="isCellPickerOpen(block.id, cellIdx)"
                          :data-cell-picker="`${block.id}-${cellIdx}`"
                          role="group"
                          :aria-label="`Add a block to row ${Math.floor(cellIdx / gridShape(block.data).cols) + 1}, column ${cellIdx % gridShape(block.data).cols + 1}`"
                          class="my-1 p-1.5 rounded-md border-2 border-dashed border-blue-400 bg-blue-50 grid grid-cols-3 gap-1 text-left"
                          @click.stop @dblclick.stop>
                          <button v-for="t in NESTABLE_TYPES" :key="t" type="button" :data-cell-add="t"
                            @click.stop="addToCellFromPicker(block.id, cellIdx, t)"
                            class="flex flex-col items-center gap-1 px-1 py-1.5 rounded bg-white text-[11px] text-gray-700 hover:bg-blue-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500">
                            <font-awesome-icon :icon="blockTypes.find(b => b.type === t)?.icon" class="w-3.5 h-3.5 text-uh-red" aria-hidden="true" />
                            {{ blockTypes.find(b => b.type === t)?.label }}
                          </button>
                        </div>
                        <button v-else type="button"
                          :data-cell-dropzone="`${block.id}-${cellIdx}`"
                          :aria-label="`Add a block to row ${Math.floor(cellIdx / gridShape(block.data).cols) + 1}, column ${cellIdx % gridShape(block.data).cols + 1}`"
                          :title="'Drop a block here, or click to choose one'"
                          @click.stop="openCellPicker(block.id, cellIdx)"
                          @dblclick.stop
                          class="w-full my-1 flex items-center justify-center gap-1.5 rounded-md border-2 border-dashed text-xs transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500"
                          :class="[
                            cell.items.length ? 'py-1' : 'py-4',
                            canvasColumnHover?.blockId === block.id && canvasColumnHover?.colIdx === cellIdx
                              ? 'border-blue-500 bg-blue-50 text-blue-700'
                              : (draggedBlock && NESTABLE_TYPES.includes(draggedBlock)) || nestedDragging || movingNestableBlock()
                                ? 'border-blue-300 bg-blue-50/50 text-blue-600'
                                : 'border-gray-300 text-gray-500 hover:border-blue-400 hover:bg-blue-50/50 hover:text-blue-700'
                          ]">
                          <font-awesome-icon :icon="['fas', 'plus']" class="w-3 h-3" aria-hidden="true" />
                          <span>{{ cell.items.length ? 'Add block' : 'Drop a block here' }}</span>
                        </button>
                      </div>
                    </div>
                    <!-- Grid shape controls: shown for the selected block -->
                    <div v-if="selectedBlockId === block.id" class="flex flex-wrap justify-center gap-2 pt-3" data-grid-controls @click.stop>
                      <button v-if="gridShape(block.data).cols < MAX_COLS" type="button" @click.stop="addGridColumn(block.id)" data-action="add-column"
                        class="px-2 py-1 text-xs rounded border border-gray-300 text-gray-700 bg-white hover:bg-gray-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500">+ Add column</button>
                      <button v-if="gridShape(block.data).cols > 1" type="button" @click.stop="removeGridColumn(block.id)" data-action="remove-column"
                        class="px-2 py-1 text-xs rounded border border-gray-300 text-gray-700 bg-white hover:bg-gray-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500">Remove column</button>
                      <button type="button" @click.stop="addGridRow(block.id)" data-action="add-row"
                        class="px-2 py-1 text-xs rounded border border-gray-300 text-gray-700 bg-white hover:bg-gray-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500">+ Add row</button>
                      <button v-if="gridShape(block.data).rows > 1" type="button" @click.stop="removeGridRow(block.id)" data-action="remove-row"
                        class="px-2 py-1 text-xs rounded border border-gray-300 text-gray-700 bg-white hover:bg-gray-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500">Remove row</button>
                    </div>
                  </div>
                </div>
                
                <!-- Editor-only outline so an empty spacer can be seen and selected -->
                <div v-if="block.type === 'spacer'" aria-hidden="true"
                  class="pointer-events-none absolute inset-0 flex items-center justify-center border border-dashed border-gray-300 dark:border-gray-500">
                  <span class="px-1 rounded bg-white/80 text-[10px] uppercase tracking-wide text-gray-500">Spacer · {{ block.data?.height || '20px' }}</span>
                </div>

                <!-- Hover / selection outline. Drawn inside the block and above its
                     content, so the next block can't paint over its bottom edge. -->
                <div aria-hidden="true" data-block-outline
                  class="pointer-events-none absolute inset-0 z-10 transition-shadow duration-150"
                  :class="selectedBlockId === block.id
                    ? 'ring-2 ring-inset ring-blue-500'
                    : 'group-hover:ring-1 group-hover:ring-inset group-hover:ring-gray-300'"
                ></div>

                <!-- Block Controls: beside the canvas from md up; inside the block's
                     top-right corner on narrow screens. Shown while the block is
                     selected or has keyboard focus (not on hover). From md up the
                     column spans the block's height and the toolbar sticks to the
                     top of the canvas while a tall block scrolls, stopping at the
                     block's bottom edge. -->
                <div data-block-controls-rail class="absolute top-1 right-1 md:top-0 md:bottom-0 md:right-auto md:left-[calc(100%+8px)] z-20 pointer-events-none">
                <div
                  data-block-controls
                  class="md:sticky md:top-2 flex flex-row md:flex-col gap-1 bg-white dark:bg-gray-600 shadow-lg rounded-md p-1 opacity-0 group-focus-within:opacity-100 pointer-events-none group-focus-within:pointer-events-auto transition-opacity"
                  :class="{ '!opacity-100 !pointer-events-auto': selectedBlockId === block.id }"
                  role="toolbar"
                  :aria-label="`${blockTypes.find(t => t.type === block.type)?.label || 'Block'} actions`"
                >
                  <!-- Invisible bridge to maintain hover state -->
                  <div class="hidden md:block absolute right-full w-2 h-full" style="right: 100%; width: 8px;"></div>
                  <span
                    draggable="true"
                    @dragstart.stop="onBlockHandleDragStart($event, block.id)"
                    @dragend="onDragEnd"
                    @click.stop
                    class="p-1.5 text-xs text-gray-500 dark:text-gray-300 hover:bg-gray-100 dark:hover:bg-gray-700 rounded cursor-grab active:cursor-grabbing flex items-center justify-center"
                    title="Drag to move (or Alt+Up / Alt+Down)"
                    aria-hidden="true"
                    data-drag-handle
                  >
                    <font-awesome-icon :icon="['fas', 'grip-vertical']" class="w-4 h-4" />
                  </span>
                  <div class="border-l md:border-l-0 md:border-t border-gray-200 dark:border-gray-600 mx-0.5 md:mx-0 md:my-0.5"></div>
                  <button type="button"
                    @click.stop="openBlockSettings(block.id)"
                    class="p-1.5 text-xs text-purple-600 dark:text-purple-400 hover:bg-purple-50 dark:hover:bg-purple-900/30 rounded transition-colors"
                    title="Block Settings"
                    aria-label="Block Settings"
                  >
                    <font-awesome-icon :icon="['fas', 'gear']" class="w-4 h-4" />
                  </button>
                  <button type="button"
                    @click.stop="editBlock(block.id)"
                    class="p-1.5 text-xs text-blue-600 dark:text-blue-400 hover:bg-blue-50 dark:hover:bg-blue-900/30 rounded transition-colors"
                    title="Edit"
                    aria-label="Edit"
                  >
                    <font-awesome-icon :icon="['fas', 'pen']" class="w-4 h-4" />
                  </button>
                  <button type="button"
                    @click.stop="duplicateBlock(block.id)"
                    class="p-1.5 text-xs text-green-600 dark:text-green-400 hover:bg-green-50 dark:hover:bg-green-900/30 rounded transition-colors"
                    title="Duplicate"
                    aria-label="Duplicate"
                  >
                    <font-awesome-icon :icon="['fas', 'copy']" class="w-4 h-4" />
                  </button>
                  <div class="border-l md:border-l-0 md:border-t border-gray-200 dark:border-gray-600 mx-0.5 md:mx-0 md:my-0.5"></div>
                  <button type="button"
                    @click.stop="moveBlockUp(block.id)"
                    class="p-1.5 text-xs text-gray-600 dark:text-gray-400 hover:bg-gray-50 dark:hover:bg-gray-700 rounded transition-colors"
                    title="Move Up"
                    aria-label="Move Up"
                  >
                    <font-awesome-icon :icon="['fas', 'arrow-up']" class="w-4 h-4" />
                  </button>
                  <button type="button"
                    @click.stop="moveBlockDown(block.id)"
                    class="p-1.5 text-xs text-gray-600 dark:text-gray-400 hover:bg-gray-50 dark:hover:bg-gray-700 rounded transition-colors"
                    title="Move Down"
                    aria-label="Move Down"
                  >
                    <font-awesome-icon :icon="['fas', 'arrow-down']" class="w-4 h-4" />
                  </button>
                  <div class="border-l md:border-l-0 md:border-t border-gray-200 dark:border-gray-600 mx-0.5 md:mx-0 md:my-0.5"></div>
                  <button type="button"
                    @click.stop="deleteBlock(block.id)"
                    class="p-1.5 text-xs text-red-600 dark:text-red-400 hover:bg-red-50 dark:hover:bg-red-900/30 rounded transition-colors"
                    title="Delete"
                    aria-label="Delete"
                  >
                    <font-awesome-icon :icon="['fas', 'trash']" class="w-4 h-4" />
                  </button>
                </div>
                </div>
                
                <!-- Between Drop Zone (after each block) -->
                <div
                  v-if="index + 1 < emailBlocks.length && isDropZoneShown(index + 1)"
                  class="transition-all duration-150 rounded mx-2"
                  :class="dragOverIndex === (index + 1) ? 'h-3 bg-blue-400/60 opacity-100' : 'h-2 bg-blue-200 opacity-60'"
                  @dragenter="onDragEnter(index + 1)"
                  @dragleave="onDragLeave(index + 1)"
                  :data-drop-index="index + 1"
                  @dragover="onDragOver($event, index + 1)"
                  @drop="onDropAt($event, index + 1)"
                ></div>
              </div>

              <!-- Bottom Drop Zone (after last block) -->
              <div
                v-if="isDropZoneShown(emailBlocks.length)"
                class="transition-all duration-150 rounded mx-2"
                :class="dragOverIndex === emailBlocks.length ? 'h-3 bg-blue-400/60 opacity-100' : 'h-2 bg-blue-200 opacity-60'"
                @dragenter="onDragEnter(emailBlocks.length)"
                @dragleave="onDragLeave(emailBlocks.length)"
                @dragover="onDragOver($event, emailBlocks.length)"
                @drop="onDropAt($event, emailBlocks.length)"
              ></div>
            
              <!-- Empty State -->
              <div
                v-if="emailBlocks.length === 0"
                class="flex items-center justify-center h-96 text-gray-500"
              >
                <div class="text-center">
                  <div class="text-4xl mb-4">
                    <font-awesome-icon :icon="['fas','inbox']" class="w-10 h-10 text-gray-400" />
                  </div>
                  <p class="text-lg font-medium mb-2">Start building your email</p>
                  <p class="text-sm">Drag blocks from the sidebar or click to add them</p>
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>

    <!-- Dialogs render at <body> level: inside the builder they were clipped and
         positioned relative to the editor instead of the window. -->
    <Teleport to="body">
    <!-- Preview Overlay -->
    <div v-if="showPreview" data-builder-dialog role="dialog" aria-modal="true" class="fixed inset-0 bg-black bg-opacity-60 z-50 flex items-center justify-center p-4" @click="handlePreviewBackdropClick" @keydown.esc="closePreview">
      <div class="bg-white dark:bg-gray-800 text-gray-700 dark:text-gray-200 rounded-lg shadow-xl max-w-3xl w-full max-h-full overflow-auto" @click.stop>
        <div class="sticky top-0 z-10 bg-white dark:bg-gray-800 flex items-center justify-between gap-3 p-3 border-b border-gray-200 dark:border-gray-700">
          <h3 class="text-sm font-medium text-gray-900 dark:text-gray-100">Preview</h3>
          <div class="inline-flex rounded-md border border-gray-300 dark:border-gray-600 p-0.5" role="group" aria-label="Preview size">
            <button v-for="mode in [{ id: 'desktop', label: 'Desktop', icon: 'desktop' }, { id: 'mobile', label: 'Mobile', icon: 'mobile-screen' }]"
              :key="mode.id" type="button"
              @click="previewMode = mode.id"
              :aria-pressed="previewMode === mode.id"
              :data-preview-mode="mode.id"
              class="inline-flex items-center gap-1.5 px-2.5 py-1 text-xs font-medium rounded focus:outline-none focus-visible:ring-2 focus-visible:ring-uh-red"
              :class="previewMode === mode.id ? 'bg-gray-800 text-white dark:bg-gray-100 dark:text-gray-900' : 'text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-gray-700'">
              <font-awesome-icon :icon="['fas', mode.icon]" class="w-3.5 h-3.5" aria-hidden="true" />
              {{ mode.label }}
            </button>
          </div>
          <button
            type="button"
            @click="closePreview"
            class="rounded-md p-1.5 text-gray-500 hover:bg-gray-100 hover:text-gray-800 dark:text-gray-300 dark:hover:bg-gray-700 dark:hover:text-gray-100 focus:outline-none focus:ring-2 focus:ring-uh-red"
            aria-label="Close preview"
            title="Close (Esc)"
          >
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="w-5 h-5" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12"/></svg>
          </button>
        </div>
        <div class="p-4 bg-gray-100 dark:bg-gray-900 flex justify-center">
          <!-- No scripts run in the frame (sandbox without allow-scripts); same
               origin only so its height can be read to fit the content. -->
          <iframe
            ref="previewFrameRef"
            :srcdoc="previewDocument"
            title="Email preview"
            sandbox="allow-same-origin allow-popups allow-popups-to-escape-sandbox"
            class="block bg-white border-0 shadow-sm transition-[width] duration-200"
            :style="{ width: previewMode === 'mobile' ? '375px' : '100%', height: previewFrameHeight + 'px' }"
            @load="onPreviewFrameLoad"
          ></iframe>
        </div>
        <p class="px-4 pb-3 bg-gray-100 text-xs text-gray-500 text-center">
          {{ previewMode === 'mobile' ? 'Phone width (375px).' : 'Desktop width.' }} Email apps differ a little; send a test to check the real thing.
        </p>
      </div>
    </div>

    <!-- Source Editor Overlay -->
    <div v-if="showSourceEditor" data-builder-dialog role="dialog" aria-modal="true" class="fixed inset-0 bg-black bg-opacity-60 z-50 flex items-center justify-center p-4" @click="handleSourceBackdropClick" @keydown.esc="cancelSourceEdit">
      <div class="bg-white text-gray-800 dark:bg-gray-800 dark:text-gray-100 rounded-lg shadow-xl max-w-3xl w-full max-h-full overflow-auto" @click.stop>
        <div class="flex items-center justify-between p-3 border-b border-gray-200 dark:border-gray-700">
          <h3 class="text-base font-medium">HTML Source</h3>
          <button type="button" @click="cancelSourceEdit" aria-label="Close source editor" title="Close (Esc)"
            class="rounded-md p-1.5 text-gray-500 hover:bg-gray-100 hover:text-gray-800 dark:hover:bg-gray-700 dark:hover:text-gray-100">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="w-5 h-5" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12"/></svg>
          </button>
        </div>
        <div class="p-4">
          <div class="flex items-end justify-between gap-3 mb-2">
            <div>
              <label for="builder-source" class="block text-sm font-medium text-gray-700 dark:text-gray-200 mb-1">HTML source code</label>
              <p class="text-xs text-gray-500 dark:text-gray-400">Each block starts with a <code class="text-[11px]">&lt;!-- block:… --&gt;</code> line. Keep those lines and edited blocks keep their type and settings. You can undo Apply afterwards.</p>
            </div>
            <button type="button" @click="formatSource" title="Put each tag on its own indented line"
              class="shrink-0 inline-flex items-center gap-1.5 px-3 py-1.5 text-sm rounded border border-gray-300 dark:border-gray-600 hover:bg-gray-100 dark:hover:bg-gray-700">
              <font-awesome-icon :icon="['fas', 'wand-magic-sparkles']" class="w-3.5 h-3.5" aria-hidden="true" />
              Format
            </button>
          </div>
          <!-- Highlighted copy under a transparent textarea; both must wrap and scroll identically -->
          <div class="source-editor relative h-[60vh] rounded border border-gray-300 dark:border-gray-600 bg-gray-50 dark:bg-gray-900 overflow-hidden focus-within:ring-2 focus-within:ring-blue-500">
            <pre ref="sourceHighlightRef" aria-hidden="true" class="source-editor-layer pointer-events-none" v-html="highlightedSource"></pre>
            <textarea
              id="builder-source"
              v-model="sourceContent"
              @scroll="syncSourceScroll"
              spellcheck="false"
              autocomplete="off"
              autocapitalize="off"
              class="source-editor-layer source-editor-input"
              placeholder="Edit the HTML source code directly..."
            ></textarea>
          </div>
          <div class="mt-4 flex items-center gap-2 justify-end">
            <span class="mr-auto text-xs text-gray-500 dark:text-gray-400 tabular-nums">{{ sourceStats }}</span>
            <button type="button" @click="cancelSourceEdit" class="px-4 py-2 rounded bg-gray-200 text-gray-800 hover:bg-gray-300 dark:bg-gray-700 dark:text-gray-100 dark:hover:bg-gray-600">Cancel</button>
            <button type="button" @click="applySourceChanges" class="px-4 py-2 bg-blue-600 text-white rounded hover:bg-blue-700">Apply Changes</button>
          </div>
        </div>
      </div>
    </div>

    <!-- Block Editors -->
    <!-- Image Upload / Crop Modal -->
    <div v-if="showImageUpload" data-builder-dialog role="dialog" aria-modal="true" aria-labelledby="eb-image-dialog-title" class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-3 sm:p-4">
      <div data-dialog-focus tabindex="-1" class="flex max-h-[94dvh] w-full max-w-5xl flex-col overflow-hidden rounded-xl border border-gray-200 bg-white text-gray-700 shadow-2xl focus:outline-none dark:border-gray-700 dark:bg-gray-800 dark:text-gray-200">
        <header class="shrink-0 border-b border-gray-200 px-4 py-3 dark:border-gray-700 sm:px-5">
          <p class="text-[11px] font-semibold uppercase tracking-[0.14em] text-gray-500 dark:text-gray-400">Newsletter editor</p>
          <h3 id="eb-image-dialog-title" class="mt-0.5 text-lg font-medium text-gray-900 dark:text-gray-100">Image</h3>
        </header>

        <div class="min-h-0 overflow-y-auto flex-1 lg:grid lg:grid-cols-[minmax(0,1fr)_22rem]">
          <!-- Workspace: one stage, with the source controls below it -->
          <div class="min-w-0 space-y-4 p-4 sm:p-5">
            <section aria-labelledby="eb-image-stage-title" class="space-y-3">
              <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                <h4 id="eb-image-stage-title" class="text-sm font-semibold text-gray-900 dark:text-gray-100">
                  {{ enableCropTool ? 'Crop image' : 'Email preview' }}
                </h4>
                <div class="ml-auto flex flex-wrap items-center gap-2">
                  <button
                    v-if="!enableCropTool"
                    type="button"
                    @click="toggleCropTool"
                    :disabled="!imageCropSrc || imageOptionsDisabled"
                    :aria-describedby="imageOptionsHintShown ? 'eb-image-options-hint' : undefined"
                    class="rounded-md border border-blue-600 bg-blue-600 px-3 py-1.5 text-sm font-medium text-white transition-colors hover:bg-blue-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:border-gray-300 disabled:bg-gray-200 disabled:text-gray-500 dark:disabled:border-gray-600 dark:disabled:bg-gray-700 dark:disabled:text-gray-400 dark:focus-visible:ring-offset-gray-800"
                  >Crop image</button>
                  <template v-else>
                    <button
                      type="button"
                      @click="toggleCropTool"
                      :disabled="imageCropNotReady"
                      class="rounded-md border border-blue-600 bg-blue-600 px-3 py-1.5 text-sm font-medium text-white transition-colors hover:bg-blue-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:border-gray-300 disabled:bg-gray-200 disabled:text-gray-500 dark:disabled:border-gray-600 dark:disabled:bg-gray-700 dark:disabled:text-gray-400 dark:focus-visible:ring-offset-gray-800"
                    >Done cropping</button>
                    <button
                      type="button"
                      @click="cancelCropEditing"
                      class="rounded-md border border-gray-300 bg-white px-3 py-1.5 text-sm font-medium text-gray-700 transition-colors hover:bg-gray-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 dark:hover:bg-gray-600 dark:focus-visible:ring-offset-gray-800"
                    >Cancel crop</button>
                  </template>
                  <button
                    v-if="imageCrop"
                    type="button"
                    @click="resetImageCrop"
                    :disabled="imageSaving || imageResolving"
                    class="rounded-md border border-gray-300 bg-white px-3 py-1.5 text-sm font-medium text-red-700 transition-colors hover:bg-red-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-red-500 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-60 dark:border-gray-600 dark:bg-gray-700 dark:text-red-300 dark:hover:bg-gray-600 dark:focus-visible:ring-offset-gray-800"
                  >Remove crop</button>
                </div>
              </div>

              <div class="rounded-lg border border-gray-200 bg-slate-100 p-2 dark:border-gray-700 dark:bg-gray-900 sm:p-4">
                <div class="mx-auto w-full max-w-[700px] overflow-hidden rounded-sm bg-white text-gray-900 shadow-sm ring-1 ring-black/5">
                  <VueCropper
                    v-if="enableCropTool && imageCropSrc"
                    :key="imageCropSrc"
                    ref="imageCropper"
                    :src="imageCropSrc"
                    :view-mode="2"
                    :background="false"
                    :auto-crop="true"
                    :auto-crop-area="1"
                    :check-orientation="false"
                    @ready="onCropperReady"
                    class="block h-[min(52dvh,30rem)] min-h-72 w-full max-w-full overflow-hidden"
                  />
                  <div
                    v-else-if="imagePreviewStyle"
                    data-image-preview
                    aria-hidden="true"
                    class="max-h-[30rem] overflow-y-auto overflow-x-hidden py-5"
                    :class="imageFullWidth ? 'px-0' : 'px-4 sm:px-8'"
                  >
                    <div :style="imagePreviewStyle" class="max-w-full overflow-hidden"></div>
                  </div>
                  <div v-else class="flex h-64 items-center justify-center px-4 text-center">
                    <div>
                      <font-awesome-icon :icon="['fas', 'image']" class="mx-auto mb-2 h-8 w-8 text-gray-300" aria-hidden="true" />
                      <p class="text-sm font-medium text-gray-500">Choose or paste an image to preview it here.</p>
                    </div>
                  </div>
                </div>
              </div>
              <p v-if="!enableCropTool && imageMediaId && imageCrop" class="text-xs text-gray-600 dark:text-gray-300">The crop is applied when you save.</p>
            </section>

            <!-- Source: upload (click or drop), the library, or an address -->
            <section aria-label="Image source" class="space-y-3">
              <label
                class="flex w-full flex-col items-center justify-center gap-1 rounded-lg border-2 border-dashed text-center transition-colors focus-within:ring-2 focus-within:ring-blue-500"
                :class="[
                  imageCropSrc ? 'py-3' : 'py-8',
                  imageSaving ? 'cursor-not-allowed opacity-60' : 'cursor-pointer',
                  imageDragOver ? 'border-blue-500 bg-blue-50 dark:bg-blue-950' : 'border-gray-300 dark:border-gray-600',
                  imageDragOver || imageSaving ? '' : 'hover:border-blue-400 hover:bg-gray-50 dark:hover:bg-gray-700/50'
                ]"
                @dragover.prevent="imageDragOver = !imageSaving"
                @dragleave="imageDragOver = false"
                @drop.prevent="onImageDrop"
              >
                <font-awesome-icon :icon="['fas', 'upload']" class="h-5 w-5 text-gray-400" aria-hidden="true" />
                <span class="text-sm font-medium">{{ imageUploading ? 'Uploading…' : (imageCropSrc ? 'Replace image' : 'Drop an image here, or click to choose') }}</span>
                <span class="text-xs text-gray-600 dark:text-gray-300">{{ UPLOAD_HINT }}</span>
                <input ref="imageFileInput" type="file" :accept="ACCEPT_ATTR" class="sr-only" :disabled="imageUploading || imageSaving" @change="handleImageUpload" />
              </label>
              <div class="flex flex-col gap-2 sm:flex-row sm:items-end">
                <button type="button" @click="openMediaLibrary('image')" :disabled="imageSaving"
                  class="rounded border border-gray-300 bg-white px-3 py-2 text-sm text-gray-700 transition-colors hover:bg-gray-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 disabled:cursor-not-allowed disabled:opacity-50 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 dark:hover:bg-gray-600">Choose from library</button>
                <div class="min-w-0 sm:ml-auto sm:w-56">
                  <MediaFolderSelect id="eb-image-upload-folder" v-model="uploadFolderId" />
                </div>
              </div>
              <div v-if="!imageCropSrc" class="flex min-w-0 flex-col gap-2 sm:flex-row">
                <input v-model="imageUrlInput" type="url" aria-label="Image address" placeholder="…or paste an image address (https://…)"
                  @keydown.enter.prevent="useImageUrl"
                  class="min-w-0 flex-1 rounded border border-gray-300 p-2 text-sm focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100" />
                <button type="button" @click="useImageUrl" class="rounded bg-gray-200 px-3 py-2 text-sm text-gray-800 transition-colors hover:bg-gray-300 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 dark:bg-gray-700 dark:text-gray-100 dark:hover:bg-gray-600">Use address</button>
              </div>
              <p v-if="imageResolving" role="status" class="text-sm text-gray-600 dark:text-gray-300">Looking for this image in the library…</p>
            </section>
          </div>

          <!-- Settings -->
          <aside class="min-w-0 border-t border-gray-200 bg-gray-50 p-4 dark:border-gray-700 dark:bg-gray-900/60 sm:p-5 lg:border-l lg:border-t-0">
            <div class="space-y-4">
              <section class="rounded-lg border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-800" aria-labelledby="eb-image-layout-title">
                <h4 id="eb-image-layout-title" class="text-sm font-semibold text-gray-900 dark:text-gray-100">Layout</h4>
                <div class="mt-3 space-y-4">
                  <div>
                    <span id="image-align-label" class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-300">Alignment</span>
                    <div class="grid grid-cols-3 gap-1.5" role="group" aria-labelledby="image-align-label">
                      <button v-for="a in ['left', 'center', 'right']" :key="a" type="button" @click="imageAlign = a" :aria-pressed="imageAlign === a"
                        :class="['min-w-0 rounded-md border px-2 py-1.5 text-sm capitalize transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500', imageAlign === a ? 'border-blue-600 bg-blue-600 text-white' : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-100 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-200 dark:hover:bg-gray-600']">{{ a }}</button>
                    </div>
                  </div>
                  <div>
                    <div class="mb-1 flex items-baseline justify-between gap-2">
                      <label for="image-width" class="block text-sm font-medium text-gray-700 dark:text-gray-300">Width: {{ imageFullWidth ? 100 : imageWidthPct }}%</label>
                      <span v-if="imageDisplayWidthPx" class="text-xs tabular-nums text-gray-600 dark:text-gray-300">≈ {{ imageDisplayWidthPx }} px</span>
                    </div>
                    <input id="image-width" v-model.number="imageWidthPct" type="range" min="10" max="100" step="1"
                      :disabled="imageFullWidth" :aria-valuetext="`${imageWidthPct}%`"
                      class="w-full accent-blue-600 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 disabled:opacity-50" />
                    <div class="mt-1 grid grid-cols-4 gap-1.5" role="group" aria-label="Width presets">
                      <button v-for="w in IMAGE_WIDTHS" :key="w" type="button" @click="imageWidthPct = w" :aria-pressed="imageWidthPct === w" :disabled="imageFullWidth"
                        :class="['rounded-md border px-2 py-1 text-xs transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 disabled:cursor-not-allowed disabled:opacity-50', imageWidthPct === w ? 'border-blue-600 bg-blue-600 text-white' : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-100 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-200 dark:hover:bg-gray-600']">{{ w }}%</button>
                    </div>
                  </div>
                  <label class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-200">
                    <input type="checkbox" v-model="imageFullWidth" class="rounded border-gray-300 text-blue-600 focus:ring-blue-500 dark:border-gray-600" />
                    Edge to edge (no side padding)
                  </label>
                </div>
              </section>

              <section class="rounded-lg border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-800" aria-labelledby="eb-image-appearance-title">
                <h4 id="eb-image-appearance-title" class="text-sm font-semibold text-gray-900 dark:text-gray-100">Appearance</h4>
                <p v-if="imageOptionsHintShown" id="eb-image-options-hint" class="mt-2 rounded-md border border-blue-200 bg-blue-50 p-2 text-sm text-gray-700 dark:border-blue-800 dark:bg-gray-900 dark:text-gray-200">
                  Crop, size, position and darken work with images from the library. Upload the image or choose it from the library.
                </p>
                <div class="mt-3 space-y-4" :aria-describedby="imageOptionsHintShown ? 'eb-image-options-hint' : undefined">
                  <div>
                    <span id="eb-image-size-label" class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-300">Size</span>
                    <div role="radiogroup" aria-labelledby="eb-image-size-label" class="space-y-1">
                      <label class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-200">
                        <input type="radio" name="eb-image-size" value="original" v-model="imageSizeMode" :disabled="imageOptionsDisabled" class="text-blue-600 focus:ring-blue-500 disabled:opacity-60" />
                        Original proportions
                      </label>
                      <label class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-200">
                        <input type="radio" name="eb-image-size" value="fill" v-model="imageSizeMode" :disabled="imageOptionsDisabled" class="text-blue-600 focus:ring-blue-500 disabled:opacity-60" />
                        Fill a fixed height (crops)
                      </label>
                    </div>
                  </div>

                  <div v-if="imageSizeMode === 'fill'" class="grid grid-cols-1 gap-4">
                    <div>
                      <label for="eb-image-fill-height" class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-300">Height (px)</label>
                      <input id="eb-image-fill-height" v-model.number="imageFillHeight" type="number" min="40" max="1600" step="10"
                        :disabled="imageOptionsDisabled"
                        @change="imageFillHeight = clampInt(imageFillHeight, 40, 1600, 240)"
                        class="w-28 rounded border border-gray-300 p-1.5 text-sm focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 disabled:opacity-60 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100" />
                    </div>
                    <div>
                      <span id="eb-image-focus-label" class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-300">Position</span>
                      <div class="grid w-24 grid-cols-3 gap-1" role="group" aria-labelledby="eb-image-focus-label">
                        <button v-for="f in FOCUS_GRID" :key="f" type="button"
                          :aria-pressed="imageFocus === f"
                          :aria-label="`Focus: ${FOCUS_LABELS[f]}`" :title="FOCUS_LABELS[f]"
                          :disabled="imageOptionsDisabled"
                          @click="imageFocus = f"
                          :class="['flex h-7 items-center justify-center rounded border focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 disabled:cursor-not-allowed disabled:opacity-50', imageFocus === f ? 'border-blue-600 bg-blue-600' : 'border-gray-300 bg-white hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:hover:bg-gray-700']">
                          <span class="h-1.5 w-1.5 rounded-full" :class="imageFocus === f ? 'bg-white' : 'bg-gray-400'"></span>
                        </button>
                      </div>
                      <p class="mt-1 text-xs text-gray-600 dark:text-gray-300">Which part stays in view when the image is cropped to the height.</p>
                    </div>
                  </div>

                  <div>
                    <label for="eb-image-darken" class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-300">Darken: {{ imageDarken }}%</label>
                    <input id="eb-image-darken" v-model.number="imageDarken" type="range" min="0" max="80" step="5"
                      :disabled="imageOptionsDisabled"
                      :aria-valuetext="`${imageDarken}%`" class="w-full accent-blue-600 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 disabled:opacity-60" />
                  </div>
                </div>
              </section>

              <section class="rounded-lg border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-800" aria-labelledby="eb-image-details-title">
                <h4 id="eb-image-details-title" class="text-sm font-semibold text-gray-900 dark:text-gray-100">Image details</h4>
                <div class="mt-3 space-y-4">
                  <div>
                    <label for="image-alt" class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-300">Description (alt text)</label>
                    <input id="image-alt" v-model="imageAlt" type="text" placeholder="e.g. Students at the spring health fair"
                      class="w-full min-w-0 rounded border border-gray-300 p-2 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100" />
                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Read aloud by screen readers and shown when images are blocked. Leave empty only for purely decorative images.</p>
                  </div>
                  <div>
                    <label for="image-link" class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-300">Link (optional)</label>
                    <input id="image-link" v-model="imageLink" type="url" placeholder="https://…"
                      class="w-full min-w-0 rounded border border-gray-300 p-2 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100" />
                  </div>
                </div>
              </section>
            </div>
          </aside>
        </div>

        <footer class="shrink-0 border-t border-gray-200 px-4 py-3 dark:border-gray-700 sm:px-5">
          <div class="flex flex-col gap-3 sm:flex-row sm:items-center">
            <p v-if="imageError" role="alert" class="min-w-0 flex-1 text-sm text-red-700 dark:text-red-300">{{ imageError }}</p>
            <div class="flex flex-col-reverse gap-2 sm:ml-auto sm:flex-row sm:justify-end">
              <button type="button"
                @click="closeImageEditor"
                :disabled="imageSaving"
                class="rounded bg-gray-200 px-4 py-2 text-gray-800 transition-colors hover:bg-gray-300 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 disabled:cursor-not-allowed disabled:opacity-50 dark:bg-gray-700 dark:text-gray-100 dark:hover:bg-gray-600"
              >
                Cancel
              </button>
              <button type="button"
                @click="cropAndSaveImage"
                class="flex items-center justify-center gap-2 rounded bg-blue-600 px-4 py-2 text-white transition-colors hover:bg-blue-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50 dark:focus-visible:ring-offset-gray-800"
                :disabled="!imageCropSrc || imageSaving || imageUploading || imageResolving || imageCropNotReady"
              >
                <font-awesome-icon :icon="['fas', 'check']" class="h-4 w-4" aria-hidden="true" />
                <span>{{ imageSaving ? 'Saving…' : 'Save image' }}</span>
              </button>
            </div>
          </div>
        </footer>
      </div>
    </div>
    <!-- Button Editor Modal -->
    <Teleport defer :to="panelTarget">
    <div v-if="showButtonEditor" data-builder-dialog role="dialog" :aria-modal="panelMode ? undefined : 'true'" class="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50">
      <div class="bg-white dark:bg-gray-800 rounded-lg p-6 w-96 max-w-full">
        <h3 class="text-lg font-medium mb-4 text-gray-900 dark:text-gray-100">Edit Button</h3>
        <div class="space-y-4">
          <div>
            <label for="button-text" class="block text-sm font-medium mb-1 text-gray-700 dark:text-gray-300">Button Text</label>
            <input
              id="button-text"
              v-model="buttonText"
              type="text"
              class="w-full p-2 border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded"
              placeholder="Click Here"
            />
          </div>
          <div>
            <label for="button-url" class="block text-sm font-medium mb-1 text-gray-700 dark:text-gray-300">Link URL</label>
            <input
              id="button-url"
              v-model="buttonUrl"
              type="url"
              class="w-full p-2 border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded"
              placeholder="https://example.com"
              :aria-describedby="buttonUrlWarning ? 'button-url-warning' : undefined"
            />
            <p v-if="buttonUrlWarning" id="button-url-warning" class="mt-1 text-xs text-amber-700 dark:text-amber-400">{{ buttonUrlWarning }}</p>
          </div>
          <div>
            <span id="button-align-label" class="block text-sm font-medium mb-1 text-gray-700 dark:text-gray-300">Alignment</span>
            <div class="flex gap-1.5" role="group" aria-labelledby="button-align-label">
              <button v-for="a in ['left', 'center', 'right']" :key="a" type="button" @click="buttonAlign = a" :aria-pressed="buttonAlign === a"
                :class="['px-3 py-1.5 text-sm rounded-md border capitalize transition-colors', buttonAlign === a ? 'bg-blue-600 border-blue-600 text-white' : 'bg-white dark:bg-gray-700 border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-600']">{{ a }}</button>
            </div>
          </div>
          <div>
            <span id="button-shape-label" class="block text-sm font-medium mb-1 text-gray-700 dark:text-gray-300">Shape</span>
            <div class="flex gap-1.5" role="group" aria-labelledby="button-shape-label">
              <button v-for="shape in BUTTON_SHAPES" :key="shape.label" type="button" @click="buttonRadius = shape.value" :aria-pressed="buttonRadius === shape.value"
                :class="['px-3 py-1.5 text-sm rounded-md border transition-colors', buttonRadius === shape.value ? 'bg-blue-600 border-blue-600 text-white' : 'bg-white dark:bg-gray-700 border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-600']">{{ shape.label }}</button>
            </div>
          </div>
          <label class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
            <input v-model="buttonFullWidth" type="checkbox" class="rounded border-gray-300 text-blue-600 focus:ring-blue-500" />
            Full width
          </label>
          <div>
            <label class="block text-sm font-medium mb-2 text-gray-700 dark:text-gray-300">Text Color</label>
            <ColorPicker v-model="buttonTextColor" :showAlpha="false" />
          </div>
          <div>
            <label class="block text-sm font-medium mb-2 text-gray-700 dark:text-gray-300">Button Background Color</label>
            <ColorPicker v-model="buttonBackground" :showAlpha="false" />
          </div>
        </div>
        <div class="flex gap-2 mt-4 justify-end">
          <button type="button"
            @click="cancelButtonEdit"
            class="px-4 py-2 rounded bg-gray-200 text-gray-800 hover:bg-gray-300 dark:bg-gray-700 dark:text-gray-100 dark:hover:bg-gray-600"
          >
            Cancel
          </button>
          <button type="button"
            @click="saveButtonChanges"
            class="px-4 py-2 bg-blue-600 text-white rounded hover:bg-blue-700"
          >
            Save
          </button>
        </div>
      </div>
    </div>
    </Teleport>

    <!-- Block Settings Modal -->
    <Teleport defer :to="panelTarget">
    <div v-if="showBlockSettings" data-builder-dialog role="dialog" :aria-modal="panelMode ? undefined : 'true'" class="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50">
      <div class="bg-white dark:bg-gray-800 rounded-lg p-6 w-[32rem] max-w-full">
        <h3 class="text-lg font-medium mb-4 text-gray-900 dark:text-gray-100">Block Settings</h3>
        <div class="space-y-4">
          <!-- Spacing presets (custom CSS value still available) -->
          <div v-for="field in spacingFields" :key="field.key">
            <span :id="`spacing-${field.key}`" class="block text-sm font-medium mb-1 text-gray-700 dark:text-gray-300">{{ field.label }}</span>
            <div class="flex flex-wrap gap-1.5" role="group" :aria-labelledby="`spacing-${field.key}`">
              <button
                v-for="preset in field.presets"
                :key="preset.label"
                type="button"
                @click="field.model.value = preset.value; field.custom.value = false"
                :aria-pressed="!field.custom.value && field.model.value === preset.value"
                :class="[
                  'px-3 py-1.5 text-sm rounded-md border transition-colors',
                  !field.custom.value && field.model.value === preset.value
                    ? 'bg-blue-600 border-blue-600 text-white'
                    : 'bg-white dark:bg-gray-700 border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-600'
                ]"
              >{{ preset.label }}</button>
              <button
                type="button"
                @click="field.custom.value = true"
                :aria-pressed="field.custom.value || !field.presets.some(p => p.value === field.model.value)"
                :class="[
                  'px-3 py-1.5 text-sm rounded-md border transition-colors',
                  field.custom.value || !field.presets.some(p => p.value === field.model.value)
                    ? 'bg-blue-600 border-blue-600 text-white'
                    : 'bg-white dark:bg-gray-700 border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-600'
                ]"
              >Custom</button>
            </div>
            <div v-if="field.custom.value || !field.presets.some(p => p.value === field.model.value)" class="mt-2">
              <input
                v-model="field.model.value"
                type="text"
                :aria-label="`${field.label} (CSS value)`"
                class="w-full p-2 border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded"
                :placeholder="field.placeholder"
              />
              <p class="text-xs text-gray-500 dark:text-gray-400 mt-1">{{ field.help }}</p>
            </div>
          </div>

          <!-- Background Color -->
          <div>
            <label class="block text-sm font-medium mb-1 text-gray-700 dark:text-gray-300">Background Color</label>
            <div class="flex gap-3 items-center">
              <div class="flex-shrink-0">
                <ColorPicker v-model="blockBackground" :showAlpha="true" />
              </div>
              <div class="flex-1">
                <input
                  v-model="blockBackground"
                  type="text"
                  class="w-full p-2 border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded font-mono text-sm"
                  placeholder="transparent"
                />
              </div>
            </div>
            <p class="text-xs text-gray-500 dark:text-gray-400 mt-1">Background color for the entire block</p>
          </div>

          <!-- Border Type -->
          <div>
            <label class="block text-sm font-medium mb-1 text-gray-700 dark:text-gray-300">Border</label>
            <select
              v-model="blockBorder"
              class="w-full p-2 border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded"
            >
              <option value="none">None</option>
              <option value="custom">Custom</option>
              <option value="1px solid #e5e7eb">1px Solid Gray</option>
              <option value="2px solid #e5e7eb">2px Solid Gray</option>
              <option value="1px dashed #e5e7eb">1px Dashed Gray</option>
              <option value="1px solid #000000">1px Solid Black</option>
            </select>
          </div>

          <!-- Custom Border Settings (shown when 'custom' is selected) -->
          <div v-if="blockBorder === 'custom'" class="space-y-3 pl-4 border-l-2 border-purple-300">
            <div>
              <label class="block text-sm font-medium mb-1 text-gray-700 dark:text-gray-300">Border Width</label>
              <input
                v-model="blockBorderWidth"
                type="text"
                class="w-full p-2 border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded"
                placeholder="e.g., 1px, 2px"
              />
            </div>

            <div>
              <label class="block text-sm font-medium mb-1 text-gray-700 dark:text-gray-300">Border Style</label>
              <select
                v-model="blockBorderStyle"
                class="w-full p-2 border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded"
              >
                <option value="solid">Solid</option>
                <option value="dashed">Dashed</option>
                <option value="dotted">Dotted</option>
                <option value="double">Double</option>
              </select>
            </div>

            <div>
              <label class="block text-sm font-medium mb-1 text-gray-700 dark:text-gray-300">Border Color</label>
              <div class="flex gap-3">
                <div class="flex-shrink-0">
                  <ColorPicker v-model="blockBorderColor" :showAlpha="false" />
                </div>
                <div class="flex-1">
                  <input
                    v-model="blockBorderColor"
                    type="text"
                    class="w-full p-2 border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded font-mono text-sm"
                    placeholder="#e5e7eb"
                  />
                </div>
              </div>
            </div>
          </div>

          <!-- Preview -->
          <div class="border-t pt-4">
            <label class="block text-sm font-medium mb-2 text-gray-700 dark:text-gray-300">Preview</label>
            <div 
              class="bg-gray-50 dark:bg-gray-900 p-4 rounded"
              :style="{
                margin: blockMargin,
                padding: blockPadding,
                background: blockBackground,
                border: blockBorder === 'custom' 
                  ? `${blockBorderWidth} ${blockBorderStyle} ${blockBorderColor}`
                  : (blockBorder !== 'none' ? blockBorder : 'none')
              }"
            >
              <div class="text-sm text-gray-600 dark:text-gray-400">Sample block content</div>
            </div>
          </div>
        </div>

        <div class="flex gap-2 mt-6 justify-end">
          <button type="button"
            @click="cancelBlockSettings"
            class="px-4 py-2 rounded bg-gray-200 text-gray-800 hover:bg-gray-300 dark:bg-gray-700 dark:text-gray-100 dark:hover:bg-gray-600"
          >
            Cancel
          </button>
          <button type="button"
            @click="saveBlockSettings"
            class="px-4 py-2 bg-blue-600 text-white rounded hover:bg-blue-700"
          >
            Apply Settings
          </button>
        </div>
      </div>
    </div>
    </Teleport>

    <!-- Text/Heading Editor Modal (always a modal: the rich-text editor needs the room) -->
    <Teleport to="body">
    <div v-if="showTextEditor" data-builder-dialog role="dialog" aria-modal="true" class="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50 p-4" @click="handleModalBackdropClick" @keydown.esc="cancelTextEdit">
      <div class="bg-white dark:bg-gray-800 text-gray-700 dark:text-gray-200 rounded-lg p-6 w-[64rem] max-w-full max-h-full overflow-y-auto" @click.stop>
        <h3 class="text-lg font-medium mb-4 text-gray-900 dark:text-gray-100">{{ currentEditingBlock?.type === 'text' ? 'Edit Text' : currentEditingBlock?.type === 'heading' ? 'Edit Heading' : 'Edit Content' }}</h3>
        <!-- Personalization Tokens for Text block only -->
        <div v-if="currentEditingBlock && currentEditingBlock.type === 'text'" class="mb-4 rounded-lg border border-amber-200 dark:border-amber-800 bg-amber-50 dark:bg-amber-900/20 p-3">
          <div class="text-sm font-medium text-gray-800 dark:text-gray-100">Personalize</div>
          <p class="text-xs text-gray-600 dark:text-gray-300 mb-2">Inserts a placeholder that is replaced with each subscriber's details, or the send date, when the email is sent.</p>
          <div class="flex flex-wrap gap-2">
            <button type="button"
              v-for="token in personalizationTokens"
              :key="token"
              @click="insertTokenIntoEditor(token)"
              :title="`Insert {{ ${token} }}`"
              class="inline-flex items-center gap-1.5 px-2.5 py-1 text-xs bg-white dark:bg-gray-800 border border-amber-300 dark:border-amber-700 text-gray-800 dark:text-gray-100 rounded-full hover:bg-amber-100 dark:hover:bg-amber-900/40 transition-colors"
            >
              <span aria-hidden="true" class="font-mono text-amber-700 dark:text-amber-400">+</span>
              {{ token.replace('_', ' ').replace(/\b\w/g, l => l.toUpperCase()) }}
            </button>
          </div>
        </div>
        <div class="border border-gray-300 dark:border-gray-600 rounded p-2 bg-white dark:bg-gray-900 min-h-[200px] max-h-[400px] overflow-y-auto">
          <EmailEditor v-model="textModalContent" label="" :campaign-id="campaignId" :temp-key="tempKey" />
        </div>
        <div class="flex gap-2 mt-4 justify-end">
          <button type="button"
            @click="cancelTextEdit"
            class="px-4 py-2 rounded bg-gray-200 text-gray-800 hover:bg-gray-300 dark:bg-gray-700 dark:text-gray-100 dark:hover:bg-gray-600"
          >
            Cancel
          </button>
          <button type="button"
            @click="saveTextChanges"
            class="px-4 py-2 bg-blue-600 dark:bg-blue-700 text-white rounded hover:bg-blue-700"
          >
            Save
          </button>
        </div>
      </div>
    </div>
    </Teleport>

    <!-- Columns Editor Modal -->
    <Teleport defer :to="panelTarget">
    <div v-if="showColumnEditor" data-builder-dialog role="dialog" :aria-modal="panelMode ? undefined : 'true'" class="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50">
      <div class="bg-white dark:bg-gray-800 text-gray-700 dark:text-gray-200 rounded-lg p-6 w-[32rem] max-w-full">
        <h3 class="text-lg font-medium mb-4 text-gray-900 dark:text-gray-100">Edit Columns</h3>
        <div class="space-y-4">
          <div class="flex flex-wrap gap-6">
            <div>
              <span id="columns-count-label" class="block text-sm font-medium mb-1">Columns</span>
              <div class="flex gap-1.5" role="group" aria-labelledby="columns-count-label">
                <button v-for="n in [1, 2, 3]" :key="n" type="button" @click="columnCount = n" :aria-pressed="columnCount === n" :data-columns-count="n"
                  :class="['px-3 py-1.5 text-sm rounded-md border transition-colors', columnCount === n ? 'bg-blue-600 border-blue-600 text-white' : 'bg-white dark:bg-gray-700 border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-600']">{{ n }}</button>
              </div>
            </div>
            <div>
              <label for="grid-rows" class="block text-sm font-medium mb-1">Rows</label>
              <input id="grid-rows" type="number" min="1" max="30" v-model.number="gridRowCount" class="w-20 p-2 border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded" />
            </div>
          </div>
          <p class="-mt-2 text-xs text-gray-500 dark:text-gray-400">Fewer columns moves the removed columns' blocks into the last remaining column. Fewer rows removes the last rows (Cancel puts them back).</p>
          <div v-if="columnCount === 2">
            <span id="columns-layout-label" class="block text-sm font-medium mb-1">Widths</span>
            <div class="flex gap-1.5" role="group" aria-labelledby="columns-layout-label">
              <button v-for="l in COLUMN_LAYOUTS" :key="l.value" type="button" @click="columnLayout = l.value" :aria-pressed="columnLayout === l.value"
                :class="['px-3 py-1.5 text-sm rounded-md border transition-colors', columnLayout === l.value ? 'bg-blue-600 border-blue-600 text-white' : 'bg-white dark:bg-gray-700 border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-600']">{{ l.label }}</button>
            </div>
          </div>
          <div class="flex flex-wrap gap-6">
            <div>
              <span id="grid-align-label" class="block text-sm font-medium mb-1">Align content</span>
              <div class="flex gap-1.5" role="group" aria-labelledby="grid-align-label">
                <button v-for="a in ['left', 'center']" :key="a" type="button" @click="gridAlign = a" :aria-pressed="gridAlign === a"
                  :class="[...['px-3 py-1.5 text-sm rounded-md border transition-colors', gridAlign === a ? 'bg-blue-600 border-blue-600 text-white' : 'bg-white dark:bg-gray-700 border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-600'], 'capitalize']">{{ a }}</button>
              </div>
            </div>
            <div>
              <span id="grid-valign-label" class="block text-sm font-medium mb-1">Vertical</span>
              <div class="flex gap-1.5" role="group" aria-labelledby="grid-valign-label">
                <button v-for="v in [{ value: 'top', label: 'Top' }, { value: 'middle', label: 'Middle' }]" :key="v.value" type="button" @click="gridValign = v.value" :aria-pressed="gridValign === v.value"
                  :class="['px-3 py-1.5 text-sm rounded-md border transition-colors', gridValign === v.value ? 'bg-blue-600 border-blue-600 text-white' : 'bg-white dark:bg-gray-700 border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-600']">{{ v.label }}</button>
              </div>
            </div>
          </div>
          <label class="flex items-center gap-2 text-sm">
            <input v-model="gridRowLines" type="checkbox" data-setting="row-lines" class="rounded border-gray-300 text-blue-600 focus:ring-blue-500" />
            Lines between rows
          </label>
          <label class="flex items-center gap-2 text-sm" :class="{ 'opacity-50': columnCount === 1 }">
            <input v-model="columnStack" type="checkbox" :disabled="columnCount === 1" class="rounded border-gray-300 text-blue-600 focus:ring-blue-500" />
            Stack columns on phones
          </label>
          <div v-if="!gridRowLines">
            <label for="columns-gap" class="block text-sm font-medium mb-1">Space between cells</label>
            <input id="columns-gap" type="text" v-model="columnGap" placeholder="20px" class="w-32 p-2 border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded" />
          </div>
          <div>
            <label for="columns-item-gap" class="block text-sm font-medium mb-1">Space between blocks in a cell</label>
            <input id="columns-item-gap" type="text" v-model="columnItemGap" placeholder="10px" class="w-32 p-2 border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded" />
          </div>
          <p class="text-xs text-gray-500 dark:text-gray-400">Drag blocks from the block list into a cell, or click a cell's dropzone to choose one. Columns and rows can also be added or removed under the grid.</p>
        </div>
        <div class="flex gap-2 mt-5 justify-end">
          <button type="button" @click="cancelColumnEdit" class="px-4 py-2 rounded bg-gray-200 text-gray-800 hover:bg-gray-300 dark:bg-gray-700 dark:text-gray-100 dark:hover:bg-gray-600">Cancel</button>
          <button type="button" @click="saveColumnChanges" class="px-4 py-2 bg-blue-600 text-white rounded hover:bg-blue-700">Save</button>
        </div>
      </div>
    </div>
    </Teleport>

    <!-- Header Editor Modal -->
    <Teleport defer :to="panelTarget">
    <div v-if="showHeaderEditor" data-builder-dialog role="dialog" :aria-modal="panelMode ? undefined : 'true'" class="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50 p-2 sm:p-4">
      <div role="dialog" aria-modal="true" aria-labelledby="header-editor-title" class="bg-white dark:bg-gray-800 text-gray-700 dark:text-gray-100 rounded-lg shadow-xl w-[40rem] max-w-full max-h-[calc(100vh-1rem)] sm:max-h-[90vh] flex flex-col">
        <!-- Modal header -->
        <div class="flex items-center justify-between px-4 sm:px-6 py-4 border-b border-gray-200 dark:border-gray-700">
          <h3 id="header-editor-title" class="text-lg font-medium">Edit Header</h3>
          <button type="button" @click="cancelHeaderEdit" class="-mr-2 p-2 rounded text-gray-400 hover:text-gray-600 hover:bg-gray-100 dark:hover:text-gray-200 dark:hover:bg-gray-700 transition-colors focus:outline-none focus:ring-2 focus:ring-blue-500" aria-label="Close header editor">
            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" /></svg>
          </button>
        </div>

        <!-- Tabs: the three sections made this dialog about 900px tall -->
        <div class="px-4 sm:px-6 border-b border-gray-200 dark:border-gray-700 flex gap-4" role="tablist" aria-label="Header settings">
          <button v-for="tab in ['content', 'logo', 'style']" :key="tab" type="button" role="tab"
            :id="`header-tab-${tab}`" :aria-selected="headerTab === tab" :aria-controls="`header-panel-${tab}`"
            @click="headerTab = tab"
            :class="['py-2.5 -mb-px border-b-2 text-sm font-medium capitalize transition-colors', headerTab === tab ? 'border-blue-600 text-blue-600 dark:text-blue-400 dark:border-blue-400' : 'border-transparent text-gray-500 dark:text-gray-400 hover:text-gray-700 dark:hover:text-gray-200']">{{ tab }}</button>
        </div>
        <!-- Modal body -->
        <div class="p-4 sm:p-6 space-y-6 overflow-y-auto">
          <!-- Content -->
          <section v-show="headerTab === 'content'" id="header-panel-content" role="tabpanel" aria-labelledby="header-tab-content">
            <h4 id="header-editor-content-heading" class="sr-only">Content</h4>
            <div class="space-y-5">
              <div>
                <label for="header-title-input" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Title</label>
                <textarea
                  id="header-title-input"
                  v-model="headerTitle"
                  rows="3"
                  aria-describedby="header-title-help"
                  class="w-full min-h-[5.5rem] resize-y p-2 border border-gray-300 dark:border-gray-600 dark:text-gray-300 dark:bg-gray-800 rounded focus:border-blue-500 focus:ring-blue-500"
                  placeholder="Newsletter Title (optional)"
                ></textarea>
                <p id="header-title-help" class="mt-1 text-xs text-gray-500 dark:text-gray-400">Press Enter to start a new line.</p>
                <div class="mt-2 flex flex-wrap items-center gap-2 rounded-md border border-gray-200 dark:border-gray-700 bg-gray-50 dark:bg-gray-900/50 p-2" role="group" aria-label="Title formatting">
                  <button
                    type="button"
                    @click="headerTitleBold = !headerTitleBold"
                    :aria-pressed="headerTitleBold"
                    aria-label="Toggle bold title"
                    title="Bold"
                    :class="headerTitleBold
                      ? 'w-8 h-8 flex items-center justify-center text-sm font-bold bg-blue-600 hover:bg-blue-700 border border-blue-600 rounded text-white transition-colors'
                      : 'w-8 h-8 flex items-center justify-center text-sm font-bold bg-white dark:bg-gray-800 hover:bg-gray-100 dark:hover:bg-gray-700 border border-gray-300 dark:border-gray-600 rounded text-gray-700 dark:text-gray-200 transition-colors'"
                  >B</button>
                  <div class="h-5 w-px bg-gray-300 dark:bg-gray-600" aria-hidden="true"></div>
                  <span class="text-xs font-medium text-gray-600 dark:text-gray-300">Font size</span>
                  <div class="flex items-center gap-1" role="group" aria-label="Title font size">
                    <button type="button" @click="headerTitleSize = stepHeaderFontSize(headerTitleSize, -2, 16, 60)" class="w-8 h-8 flex items-center justify-center text-xs font-semibold bg-white dark:bg-gray-800 hover:bg-gray-100 dark:hover:bg-gray-700 border border-gray-300 dark:border-gray-600 rounded text-gray-700 dark:text-gray-200 transition-colors" aria-label="Decrease title font size">A-</button>
                    <output class="text-xs font-medium w-10 text-center text-gray-600 dark:text-gray-300 tabular-nums" aria-live="polite">{{ headerTitleSize }}</output>
                    <button type="button" @click="headerTitleSize = stepHeaderFontSize(headerTitleSize, 2, 16, 60)" class="w-8 h-8 flex items-center justify-center text-xs font-semibold bg-white dark:bg-gray-800 hover:bg-gray-100 dark:hover:bg-gray-700 border border-gray-300 dark:border-gray-600 rounded text-gray-700 dark:text-gray-200 transition-colors" aria-label="Increase title font size">A+</button>
                  </div>
                </div>
              </div>
              <div>
                <label for="header-subtitle-input" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Subtitle</label>
                <input id="header-subtitle-input" v-model="headerSubtitle" type="text" class="w-full p-2 border border-gray-300 dark:border-gray-600 dark:text-gray-300 dark:bg-gray-800 rounded focus:border-blue-500 focus:ring-blue-500" placeholder="Your weekly dose of updates (optional)" />
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400" v-pre>Tip: <code>{{ current_date }}</code> and <code>{{ current_year }}</code> become the send date.</p>
                <div class="mt-2 flex flex-wrap items-center gap-2 rounded-md border border-gray-200 dark:border-gray-700 bg-gray-50 dark:bg-gray-900/50 p-2" role="group" aria-label="Subtitle formatting">
                  <span class="text-xs font-medium text-gray-600 dark:text-gray-300">Font size</span>
                  <div class="flex items-center gap-1" role="group" aria-label="Subtitle font size">
                    <button type="button" @click="headerSubtitleSize = stepHeaderFontSize(headerSubtitleSize, -2, 10, 32)" class="w-8 h-8 flex items-center justify-center text-xs font-semibold bg-white dark:bg-gray-800 hover:bg-gray-100 dark:hover:bg-gray-700 border border-gray-300 dark:border-gray-600 rounded text-gray-700 dark:text-gray-200 transition-colors" aria-label="Decrease subtitle font size">A-</button>
                    <output class="text-xs font-medium w-10 text-center text-gray-600 dark:text-gray-300 tabular-nums" aria-live="polite">{{ headerSubtitleSize }}</output>
                    <button type="button" @click="headerSubtitleSize = stepHeaderFontSize(headerSubtitleSize, 2, 10, 32)" class="w-8 h-8 flex items-center justify-center text-xs font-semibold bg-white dark:bg-gray-800 hover:bg-gray-100 dark:hover:bg-gray-700 border border-gray-300 dark:border-gray-600 rounded text-gray-700 dark:text-gray-200 transition-colors" aria-label="Increase subtitle font size">A+</button>
                  </div>
                </div>
              </div>
            </div>
          </section>

          <!-- Logo -->
          <section v-show="headerTab === 'logo'" id="header-panel-logo" role="tabpanel" aria-labelledby="header-tab-logo">
            <h4 id="header-editor-logo-heading" class="sr-only">Logo</h4>
            <div class="space-y-3">
              <div class="flex flex-col sm:flex-row gap-2">
                <label
                  class="flex-1 flex flex-col items-center justify-center gap-1 py-4 rounded-lg border-2 border-dashed cursor-pointer text-sm font-medium transition-colors focus-within:ring-2 focus-within:ring-blue-500"
                  :class="headerLogoDragOver ? 'border-blue-500 bg-blue-50 dark:bg-blue-900/20' : 'border-gray-300 dark:border-gray-600 hover:border-blue-400 hover:bg-gray-50 dark:hover:bg-gray-700/50'"
                  @dragover.prevent="headerLogoDragOver = true"
                  @dragleave="headerLogoDragOver = false"
                  @drop.prevent="onHeaderLogoDrop"
                >
                  <span class="flex items-center gap-2">
                    <font-awesome-icon :icon="['fas', 'upload']" class="w-4 h-4 text-gray-400" aria-hidden="true" />
                    {{ headerLogoUploading ? 'Uploading…' : (headerLogo ? 'Replace logo' : 'Upload a logo (or drop it here)') }}
                  </span>
                  <span class="text-xs font-normal text-gray-600 dark:text-gray-300">{{ LOGO_ACCEPT_HINT }}</span>
                  <input type="file" :accept="ACCEPT_ATTR" class="sr-only" :disabled="headerLogoUploading" @change="handleHeaderLogoUpload" />
                </label>
                <button type="button" @click="openMediaLibrary('headerLogo')" class="px-4 py-2 text-sm bg-gray-100 dark:bg-gray-700 hover:bg-gray-200 dark:hover:bg-gray-600 rounded-lg border border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-200 transition-colors">Choose from library</button>
              </div>
              <MediaFolderSelect id="eb-logo-upload-folder" v-model="uploadFolderId" />
              <p v-if="headerLogoError" role="alert" class="text-sm text-red-600 dark:text-red-400">{{ headerLogoError }}</p>
              <p v-else-if="headerLogoHint" class="text-xs text-amber-700 dark:text-amber-300">{{ headerLogoHint }}</p>
              <div class="flex items-center gap-2">
                <input
                  v-model="headerLogo"
                  type="text"
                  class="flex-1 p-2 border border-gray-300 dark:border-gray-600 dark:text-gray-300 dark:bg-gray-800 rounded text-sm"
                  placeholder="Logo URL or upload an image"
                />
                <button v-if="headerLogo" type="button" @click="headerLogo = ''" class="text-red-600 hover:text-red-800 dark:text-red-400 dark:hover:text-red-300 text-sm">Clear</button>
              </div>
              <div v-if="headerLogo" class="flex items-center gap-3">
                <img :src="headerLogo" :alt="headerLogoAlt || 'Logo preview'" class="w-16 h-16 object-contain border border-gray-300 dark:border-gray-600 rounded" />
                <button type="button" @click="headerLogo = ''" class="text-red-600 hover:text-red-800 dark:text-red-400 dark:hover:text-red-300 text-sm">Remove</button>
              </div>
              <div>
                <label for="header-logo-alt" class="block text-xs text-gray-600 dark:text-gray-300 mb-1">Logo Alt Text</label>
                <input id="header-logo-alt" v-model="headerLogoAlt" type="text" class="w-full p-1 border border-gray-300 dark:border-gray-600 dark:text-gray-300 dark:bg-gray-800 rounded text-sm" placeholder="Logo description" />
              </div>
              <div>
                <label for="header-logo-url" class="block text-xs text-gray-600 dark:text-gray-300 mb-1">Logo Click URL</label>
                <input id="header-logo-url" v-model="headerLogoUrl" type="text" class="w-full p-1 border border-gray-300 dark:border-gray-600 dark:text-gray-300 dark:bg-gray-800 rounded text-sm" placeholder="https://example.com" />
              </div>
              <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                <div>
                  <label for="header-logo-alignment" class="block text-xs text-gray-600 dark:text-gray-300 mb-1">Alignment</label>
                  <select id="header-logo-alignment" v-model="headerLogoAlignment" class="w-full p-1 border border-gray-300 dark:border-gray-600 dark:text-gray-300 dark:bg-gray-800 rounded text-sm">
                    <option value="left">Left</option>
                    <option value="center">Center</option>
                    <option value="right">Right</option>
                  </select>
                </div>
                <div>
                  <label for="header-logo-size" class="block text-xs text-gray-600 dark:text-gray-300 mb-1">Size</label>
                  <input id="header-logo-size" v-model="headerLogoSize" type="text" class="w-full p-1 border border-gray-300 dark:border-gray-600 dark:text-gray-300 dark:bg-gray-800 rounded text-sm" placeholder="150px" />
                </div>
                <div>
                  <label for="header-logo-padding" class="block text-xs text-gray-600 dark:text-gray-300 mb-1">Padding</label>
                  <input id="header-logo-padding" v-model="headerLogoPadding" type="text" class="w-full p-1 border border-gray-300 dark:border-gray-600 dark:text-gray-300 dark:bg-gray-800 rounded text-sm" placeholder="10px" />
                </div>
              </div>
            </div>
          </section>

          <!-- Style -->
          <section v-show="headerTab === 'style'" id="header-panel-style" role="tabpanel" aria-labelledby="header-tab-style">
            <h4 id="header-editor-style-heading" class="sr-only">Style</h4>
            <div class="space-y-6">
            <div>
              <label class="block text-sm font-medium mb-2 text-gray-700 dark:text-gray-300">Text Color</label>
              <ColorPicker v-model="headerTextColor" :showAlpha="false" />
            </div>

            <fieldset class="space-y-3" data-header-bg>
              <legend class="text-sm font-medium text-gray-700 dark:text-gray-300">Background image</legend>
              <label
                class="flex items-center justify-center gap-2 py-4 rounded-lg border-2 border-dashed cursor-pointer text-sm font-medium transition-colors focus-within:ring-2 focus-within:ring-blue-500"
                :class="headerBgDragOver ? 'border-blue-500 bg-blue-50 dark:bg-blue-900/20' : 'border-gray-300 dark:border-gray-600 hover:border-blue-400 hover:bg-gray-50 dark:hover:bg-gray-700/50'"
                @dragover.prevent="headerBgDragOver = true"
                @dragleave="headerBgDragOver = false"
                @drop.prevent="onHeaderBgDrop"
              >
                <font-awesome-icon :icon="['fas', 'upload']" class="w-4 h-4 text-gray-400" aria-hidden="true" />
                <span>{{ headerBgUploading ? 'Uploading…' : (headerBgImage ? 'Replace background image' : 'Upload a background image (or drop it here)') }}</span>
                <input type="file" :accept="ACCEPT_ATTR" class="sr-only" :disabled="headerBgUploading" data-header-bg-file @change="handleHeaderBgUpload" />
              </label>
              <div class="flex flex-col sm:flex-row sm:items-end gap-2">
                <button type="button" data-header-bg-library @click="openMediaLibrary('headerBg')" class="px-3 py-2 text-sm bg-gray-100 dark:bg-gray-700 hover:bg-gray-200 dark:hover:bg-gray-600 rounded-lg border border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-200 transition-colors">Choose from library</button>
                <div class="sm:ml-auto sm:w-56">
                  <MediaFolderSelect id="eb-headerbg-upload-folder" v-model="uploadFolderId" />
                </div>
              </div>
              <p class="text-xs text-gray-600 dark:text-gray-300">{{ UPLOAD_HINT }}</p>
              <p v-if="headerBgError" role="alert" class="text-sm text-red-600 dark:text-red-400">{{ headerBgError }}</p>
              <div v-if="headerBgImage" class="flex items-center gap-3">
                <img :src="headerBgImage" alt="Background image" class="w-28 h-16 object-contain rounded border border-gray-300 dark:border-gray-600 bg-gray-100 dark:bg-gray-900" />
                <button type="button" data-header-bg-remove @click="headerBgImage = ''" class="text-sm text-red-600 hover:text-red-800 dark:text-red-400 dark:hover:text-red-300">Remove</button>
              </div>
              <div>
                <label for="header-bg-url" class="block text-xs text-gray-600 dark:text-gray-300 mb-1">Image URL</label>
                <input id="header-bg-url" v-model.trim="headerBgImage" type="url" class="w-full p-1.5 border border-gray-300 dark:border-gray-600 dark:text-gray-300 dark:bg-gray-800 rounded text-sm" placeholder="https://… (or upload above)" />
              </div>
              <template v-if="headerBgImage">
                <div>
                  <span id="header-bg-size-label" class="block text-xs text-gray-600 dark:text-gray-300 mb-1">Size</span>
                  <div class="inline-flex rounded-md border border-gray-300 dark:border-gray-600 overflow-hidden" role="radiogroup" aria-labelledby="header-bg-size-label">
                    <button v-for="opt in [{ v: 'cover', l: 'Fill header', t: 'Covers the whole header; edges of the image may be cut off' }, { v: 'contain', l: 'Whole image', t: 'Shows all of the image; the background colour fills any gap' }, { v: 'custom', l: 'Custom width', t: 'Set the image width yourself' }]"
                      :key="opt.v" type="button" role="radio" :aria-checked="headerBgSize === opt.v" :title="opt.t" :data-bg-size="opt.v"
                      @click="headerBgSize = opt.v"
                      :class="['px-3 py-1.5 text-xs font-medium border-r last:border-r-0 border-gray-300 dark:border-gray-600 focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-blue-500', headerBgSize === opt.v ? 'bg-blue-600 text-white' : 'bg-white dark:bg-gray-800 text-gray-700 dark:text-gray-200 hover:bg-gray-50 dark:hover:bg-gray-700']">{{ opt.l }}</button>
                  </div>
                  <div v-if="headerBgSize === 'custom'" class="mt-2">
                    <label for="header-bg-width" class="block text-xs text-gray-600 dark:text-gray-300 mb-1">Image width: {{ headerBgWidth }}% of the header</label>
                    <input id="header-bg-width" v-model.number="headerBgWidth" type="range" min="10" max="200" step="5" class="w-full accent-blue-600" />
                  </div>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                  <div>
                    <span id="header-bg-pos-label" class="block text-xs text-gray-600 dark:text-gray-300 mb-1">Position</span>
                    <div class="grid grid-cols-3 gap-1 w-24" role="radiogroup" aria-labelledby="header-bg-pos-label">
                      <button v-for="cell in HEADER_BG_GRID" :key="cell.x + cell.y" type="button" role="radio"
                        :aria-checked="headerBgPosX === cell.x && headerBgPosition === cell.y"
                        :aria-label="`${cell.y} ${cell.x}`" :title="`${cell.y} ${cell.x}`" :data-bg-pos="`${cell.x} ${cell.y}`"
                        @click="headerBgPosX = cell.x; headerBgPosition = cell.y"
                        :class="['h-7 rounded border flex items-center justify-center focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500', headerBgPosX === cell.x && headerBgPosition === cell.y ? 'bg-blue-600 border-blue-600' : 'bg-white dark:bg-gray-800 border-gray-300 dark:border-gray-600 hover:bg-gray-50 dark:hover:bg-gray-700']">
                        <span class="w-1.5 h-1.5 rounded-full" :class="headerBgPosX === cell.x && headerBgPosition === cell.y ? 'bg-white' : 'bg-gray-400'"></span>
                      </button>
                    </div>
                  </div>
                  <div class="space-y-3">
                    <div>
                      <label for="header-bg-overlay" class="block text-xs text-gray-600 dark:text-gray-300 mb-1">Darken image: {{ headerBgOverlay }}%</label>
                      <input id="header-bg-overlay" v-model.number="headerBgOverlay" type="range" min="0" max="80" step="5" class="w-full accent-blue-600" />
                    </div>
                    <div>
                      <label for="header-bg-height" class="block text-xs text-gray-600 dark:text-gray-300 mb-1">Header height (px, 0 = fit the text)</label>
                      <div class="flex items-center gap-2">
                        <input id="header-bg-height" v-model.number="headerBgHeight" type="number" min="0" max="1200" step="10" class="w-24 p-1.5 border border-gray-300 dark:border-gray-600 dark:text-gray-300 dark:bg-gray-800 rounded text-sm" />
                        <button type="button" data-bg-fit @click="fitHeaderHeightToImage" class="px-2 py-1.5 text-xs rounded border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-800 text-gray-700 dark:text-gray-200 hover:bg-gray-50 dark:hover:bg-gray-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500" title="Make the header as tall as the image at this width">Fit to image</button>
                      </div>
                      <p v-if="headerBgFitError" role="alert" class="mt-1 text-xs text-red-600 dark:text-red-400">{{ headerBgFitError }}</p>
                    </div>
                  </div>
                </div>
              </template>
              <p class="text-xs text-gray-500 dark:text-gray-400">The image sits behind the title and logo. "Whole image" and "Custom width" can leave gaps, which show the background colour. Darken it so white text stays readable. Outlook for Windows doesn't show background images, so it shows the header's background colour (Block Settings) instead; pick one that works with your text.</p>
            </fieldset>
            </div>
          </section>
        </div>

        <!-- Modal footer -->
        <div class="flex gap-2 justify-end px-4 sm:px-6 py-4 border-t border-gray-200 dark:border-gray-700">
          <button type="button" @click="cancelHeaderEdit" class="px-4 py-2 bg-gray-100 dark:bg-gray-700 text-gray-700 dark:text-gray-200 rounded hover:bg-gray-200 dark:hover:bg-gray-600 transition-colors focus:outline-none focus:ring-2 focus:ring-gray-400 focus:ring-offset-2 dark:focus:ring-offset-gray-800">Cancel</button>
          <button type="button" @click="saveHeaderChanges" class="px-4 py-2 bg-blue-600 text-white rounded hover:bg-blue-700 transition-colors focus:outline-none focus:ring-2 focus:ring-blue-500 focus:ring-offset-2 dark:focus:ring-offset-gray-800">Save</button>
        </div>
      </div>
    </div>
    </Teleport>

    <!-- Footer Editor Modal -->
    <Teleport defer :to="panelTarget">
    <div v-if="showFooterEditor" data-builder-dialog role="dialog" :aria-modal="panelMode ? undefined : 'true'" class="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50">
      <div class="bg-white dark:bg-gray-800 text-gray-700 dark:text-gray-100 rounded-lg p-6 w-[32rem] max-w-full max-h-[90vh] overflow-y-auto">
        <h3 class="text-lg font-medium mb-4">Edit Footer</h3>
        <div class="space-y-4">
          <!-- Text Color at top -->
          <div>
            <label class="block text-sm font-medium mb-2 text-gray-700 dark:text-gray-300">Text Color</label>
            <ColorPicker v-model="footerTextColor" :showAlpha="false" />
          </div>
          
          <div>
            <label class="block text-sm font-medium mb-1 dark:text-gray-300 text-gray-600">Content</label>
            <textarea v-model="footerContent" rows="3" class="w-full p-2 border border-gray-300 dark:text-gray-300 dark:bg-gray-800 rounded"></textarea>
          </div>
          <div>
            <label class="block text-sm font-medium mb-1 dark:text-gray-300 text-gray-600">Copyright</label>
            <input v-model="footerCopyright" type="text" class="w-full p-2 border border-gray-300 dark:text-gray-300 dark:bg-gray-800 rounded" />
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400" v-pre><code>{{ current_year }}</code> and <code>{{ current_date }}</code> become the send date.</p>
          </div>
        </div>
        <div class="flex gap-2 mt-4 justify-end">
          <button type="button" @click="cancelFooterEdit" class="px-4 py-2 rounded bg-gray-200 text-gray-800 hover:bg-gray-300 dark:bg-gray-700 dark:text-gray-100 dark:hover:bg-gray-600">Cancel</button>
          <button type="button" @click="saveFooterChanges" class="px-4 py-2 bg-blue-600 text-white rounded hover:bg-blue-700">Save</button>
        </div>
      </div>
    </div>
    </Teleport>
    <!-- Notice bar (z-40: under open dialogs so it never covers their buttons) -->
    <div v-if="notice" role="status" aria-live="polite"
      class="fixed bottom-28 left-1/2 -translate-x-1/2 z-40 flex items-center gap-4 rounded-lg bg-gray-900 text-white text-sm px-4 py-3 shadow-xl max-w-[calc(100vw-2rem)]">
      <span>{{ notice.text }}</span>
      <button v-if="notice.actionLabel" type="button" @click="notice.action && notice.action()"
        class="font-semibold text-blue-300 hover:text-blue-200 underline-offset-2 hover:underline">{{ notice.actionLabel }}</button>
      <button type="button" @click="hideNotice" class="text-gray-400 hover:text-white" aria-label="Dismiss">×</button>
    </div>

    <!-- Heading Editor -->
    <Teleport defer :to="panelTarget">
    <div v-if="showHeadingEditor" data-builder-dialog role="dialog" :aria-modal="panelMode ? undefined : 'true'" class="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50 p-4">
      <div class="bg-white dark:bg-gray-800 text-gray-700 dark:text-gray-200 rounded-lg p-6 w-[32rem] max-w-full" @click.stop>
        <h3 class="text-lg font-medium mb-4 text-gray-900 dark:text-gray-100">Edit Heading</h3>
        <div class="space-y-4">
          <div>
            <label for="heading-text" class="block text-sm font-medium mb-1">Text</label>
            <input id="heading-text" v-model="headingText" type="text" @keydown.enter.prevent="saveHeadingChanges"
              class="w-full p-2 border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded" />
            <p v-if="headingHasFormatting" class="mt-1 text-xs text-amber-700 dark:text-amber-400">
              This heading has formatting (such as a link or bold text) that saving here removes.
              <button type="button" class="underline font-medium" @click="editHeadingWithFormatting">Edit with formatting</button>
            </p>
          </div>
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div>
              <span id="heading-level-label" class="block text-sm font-medium mb-1">Level</span>
              <div class="flex gap-1.5" role="group" aria-labelledby="heading-level-label">
                <button v-for="lvl in [1, 2, 3]" :key="lvl" type="button" @click="headingLevel = lvl" :aria-pressed="headingLevel === lvl"
                  :class="['px-3 py-1.5 text-sm rounded-md border font-semibold transition-colors', headingLevel === lvl ? 'bg-blue-600 border-blue-600 text-white' : 'bg-white dark:bg-gray-700 border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-600']">H{{ lvl }}</button>
              </div>
            </div>
            <div>
              <span id="heading-align-label" class="block text-sm font-medium mb-1">Alignment</span>
              <div class="flex gap-1.5" role="group" aria-labelledby="heading-align-label">
                <button v-for="a in ['left', 'center', 'right']" :key="a" type="button" @click="headingAlign = a" :aria-pressed="headingAlign === a"
                  :class="['px-3 py-1.5 text-sm rounded-md border capitalize transition-colors', headingAlign === a ? 'bg-blue-600 border-blue-600 text-white' : 'bg-white dark:bg-gray-700 border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-600']">{{ a }}</button>
              </div>
            </div>
          </div>
          <div>
            <span id="heading-weight-label" class="block text-sm font-medium mb-1">Weight</span>
            <div class="flex gap-1.5" role="group" aria-labelledby="heading-weight-label">
              <button v-for="w in HEADING_WEIGHTS" :key="w.value" type="button" @click="headingWeight = w.value" :aria-pressed="headingWeight === w.value"
                :style="{ fontWeight: w.value }"
                :class="['px-3 py-1.5 text-sm rounded-md border transition-colors', headingWeight === w.value ? 'bg-blue-600 border-blue-600 text-white' : 'bg-white dark:bg-gray-700 border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-600']">{{ w.label }}</button>
            </div>
          </div>
          <div>
            <span class="block text-sm font-medium mb-1">Color</span>
            <ColorPicker v-model="headingColor" :showAlpha="false" />
          </div>
          <div class="rounded border border-gray-200 dark:border-gray-600 bg-white p-4" aria-hidden="true">
            <div :style="{ textAlign: headingAlign, color: headingColor, fontSize: HEADING_SIZES[headingLevel], fontWeight: headingWeight, lineHeight: 1.3 }">{{ headingText || 'Heading' }}</div>
          </div>
        </div>
        <div class="flex gap-2 mt-5 justify-end">
          <button type="button" @click="cancelHeadingEdit" class="px-4 py-2 rounded bg-gray-200 text-gray-800 hover:bg-gray-300 dark:bg-gray-700 dark:text-gray-100 dark:hover:bg-gray-600">Cancel</button>
          <button type="button" @click="saveHeadingChanges" class="px-4 py-2 bg-blue-600 text-white rounded hover:bg-blue-700">Save</button>
        </div>
      </div>
    </div>
    </Teleport>

    <!-- Divider / Spacer Editor -->
    <Teleport defer :to="panelTarget">
    <div v-if="showLineEditor" data-builder-dialog role="dialog" :aria-modal="panelMode ? undefined : 'true'" class="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50 p-4">
      <div class="bg-white dark:bg-gray-800 text-gray-700 dark:text-gray-200 rounded-lg p-6 w-96 max-w-full" @click.stop>
        <h3 class="text-lg font-medium mb-4 text-gray-900 dark:text-gray-100">{{ showLineEditor === 'divider' ? 'Edit Divider' : 'Edit Spacer' }}</h3>
        <div v-if="showLineEditor === 'divider'" class="space-y-4">
          <div>
            <label for="divider-style" class="block text-sm font-medium mb-1">Style</label>
            <select id="divider-style" v-model="dividerStyle" class="w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 rounded px-3 py-2">
              <option value="solid">Solid</option>
              <option value="dashed">Dashed</option>
              <option value="dotted">Dotted</option>
            </select>
          </div>
          <div>
            <label for="divider-thickness" class="block text-sm font-medium mb-1">Thickness: {{ dividerThickness }}px</label>
            <input id="divider-thickness" v-model.number="dividerThickness" type="range" min="1" max="10" class="w-full" />
          </div>
          <div>
            <label for="divider-width" class="block text-sm font-medium mb-1">Width: {{ dividerWidth }}%</label>
            <input id="divider-width" v-model.number="dividerWidth" type="range" min="10" max="100" step="5" class="w-full" />
          </div>
          <div>
            <span class="block text-sm font-medium mb-1">Color</span>
            <ColorPicker v-model="dividerColor" :showAlpha="false" />
          </div>
          <div class="rounded border border-gray-200 dark:border-gray-600 bg-white p-3" aria-hidden="true">
            <hr :style="{ border: 'none', borderTop: `${dividerThickness}px ${dividerStyle} ${dividerColor}`, width: `${dividerWidth}%`, margin: '8px auto' }" />
          </div>
        </div>
        <div v-else>
          <label for="spacer-height" class="block text-sm font-medium mb-1">Height: {{ spacerHeight }}px</label>
          <input id="spacer-height" v-model.number="spacerHeight" type="range" min="4" max="200" step="4" class="w-full" />
        </div>
        <div class="flex gap-2 mt-5 justify-end">
          <button type="button" @click="cancelLineEdit" class="px-4 py-2 rounded bg-gray-200 text-gray-800 hover:bg-gray-300 dark:bg-gray-700 dark:text-gray-100 dark:hover:bg-gray-600">Cancel</button>
          <button type="button" @click="saveLineChanges" class="px-4 py-2 bg-blue-600 text-white rounded hover:bg-blue-700">Save</button>
        </div>
      </div>
    </div>
    </Teleport>
    </Teleport>

    <!-- Image library (teleports itself to <body> while open) -->
    <MediaLibraryModal :open="showMediaLibrary" mode="pick" @select="onMediaSelected" @close="closeMediaLibrary" />
  </div>



</template>
<style>
.ProseMirror {
  outline: none;
}

/* Reset child element margins/paddings to respect block-level padding settings */
/* This prevents element default margins from showing when block padding is smaller */

/* Reset all direct children of blocks */
.email-canvas > div > div > *,
.email-preview > div > div > * {
  margin: 0 !important;
}

/* Reset nested elements inside headings */
.email-canvas h1 > *,
.email-canvas h2 > *,
.email-canvas h3 > *,
.email-canvas h4 > *,
.email-canvas h5 > *,
.email-canvas h6 > *,
.email-preview h1 > *,
.email-preview h2 > *,
.email-preview h3 > *,
.email-preview h4 > *,
.email-preview h5 > *,
.email-preview h6 > * {
  margin: 0 !important;
}

/* Consistent line-height for headings */
.email-canvas h1,
.email-canvas h2,
.email-canvas h3,
.email-canvas h4,
.email-canvas h5,
.email-canvas h6,
.email-preview h1,
.email-preview h2,
.email-preview h3,
.email-preview h4,
.email-preview h5,
.email-preview h6 {
  line-height: 1.3 !important;
}

/* Remove underlines from links in headings */
.email-canvas h1 a,
.email-canvas h2 a,
.email-canvas h3 a,
.email-canvas h4 a,
.email-canvas h5 a,
.email-canvas h6 a,
.email-preview h1 a,
.email-preview h2 a,
.email-preview h3 a,
.email-preview h4 a,
.email-preview h5 a,
.email-preview h6 a {
  text-decoration: none !important;
}

/* Ensure paragraphs have spacing between each other */
.email-canvas p + p,
.email-preview p + p {
  margin-top: 0.75em !important;
}

/* But first/last paragraphs have no outer margins */
.email-canvas > div > div > p:first-child,
.email-preview > div > div > p:first-child {
  margin-top: 0 !important;
}

.email-canvas > div > div > p:last-child,
.email-preview > div > div > p:last-child {
  margin-bottom: 0 !important;
}

/* Disable clicks on header logo links inside the editing canvas to prevent misclicks */
.email-canvas .header-block a {
  pointer-events: none;
  cursor: default;
}

/* Drop cap styling (only when explicitly applied via class) */
.email-canvas p.has-dropcap:first-letter,
.email-preview p.has-dropcap:first-letter {
  float: left;
  font-size: 3.5em;
  line-height: 0.8;
  margin: 0.1em 0.2em 0 0;
  color: #333;
  font-weight: bold;
  text-transform: uppercase;
}

.email-canvas p.has-dropcap,
.email-preview p.has-dropcap {
  overflow: hidden; /* Contains the floated drop cap */
}

@media screen and (max-width: 700px) {
  .email-canvas p.has-dropcap:first-letter,
  .email-preview p.has-dropcap:first-letter {
    font-size: 2.5em;
    line-height: 1;
  }
}


/* Optional: reduce margin for consecutive paragraphs inside headings or footers if needed */
.email-canvas h1 + p,
.email-canvas h2 + p,
.email-canvas h3 + p,
.email-preview h1 + p,
.email-preview h2 + p,
.email-preview h3 + p {
  margin-top: 0.5em;
}

.ProseMirror table {
  border-collapse: collapse;
  margin: 0;
  overflow: hidden;
  table-layout: fixed;
  width: 100%;
}

.ProseMirror table td,
.ProseMirror table th {
  border: 1px solid #ced4da;
  box-sizing: border-box;
  min-width: 1em;
  padding: 3px 5px;
  position: relative;
  vertical-align: top;
}

.ProseMirror table th {
  background-color: #f1f3f4;
  font-weight: bold;
  text-align: left;
}

.ProseMirror table .selectedCell:after {
  background: rgba(200, 200, 255, 0.4);
  content: "";
  left: 0;
  right: 0;
  top: 0;
  bottom: 0;
  pointer-events: none;
  position: absolute;
  z-index: 2;
}
/* Source editor: highlighted <pre> under a transparent textarea. Every metric
   that affects wrapping (font, padding, wrap, scrollbar) must match. */
.source-editor-layer {
  position: absolute;
  inset: 0;
  margin: 0;
  padding: 12px 14px;
  border: 0;
  width: 100%;
  height: 100%;
  box-sizing: border-box;
  font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
  font-size: 13px;
  line-height: 1.55;
  letter-spacing: 0;
  tab-size: 2;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
  word-break: normal;
  overflow-x: hidden;
  overflow-y: scroll;
  color: #1f2937;
  background: transparent;
}
.source-editor-input {
  resize: none;
  color: transparent;
  caret-color: #111827;
  outline: none;
  box-shadow: none;
}
.source-editor-input:focus { outline: none; box-shadow: none; }
.source-editor-input::placeholder { color: #9ca3af; }
.source-editor-input::selection { background: rgba(59, 130, 246, 0.3); }
.source-editor .hl-tag { color: #b91c1c; }
.source-editor .hl-punct { color: #6b7280; }
.source-editor .hl-attr { color: #92400e; }
.source-editor .hl-value { color: #047857; }
.source-editor .hl-comment { color: #6b7280; font-style: italic; }
.source-editor .hl-token { color: #6d28d9; background: rgba(109, 40, 217, 0.08); border-radius: 2px; }
.dark .source-editor-layer { color: #e5e7eb; }
.dark .source-editor-input { caret-color: #f9fafb; color: transparent; }
.dark .source-editor .hl-tag { color: #f87171; }
.dark .source-editor .hl-punct { color: #9ca3af; }
.dark .source-editor .hl-attr { color: #fbbf24; }
.dark .source-editor .hl-value { color: #6ee7b7; }
.dark .source-editor .hl-comment { color: #9ca3af; }
.dark .source-editor .hl-token { color: #c4b5fd; background: rgba(196, 181, 253, 0.12); }
/* Block editors rendered in the settings panel (panel mode): same markup as the
   modal, minus the overlay and the floating box. */
.builder-panel-target > [data-builder-dialog] {
  position: static !important;
  inset: auto !important;
  display: block !important;
  background: transparent !important;
  padding: 0 !important;
  z-index: auto !important;
}
.builder-panel-target > [data-builder-dialog] > div {
  width: 100% !important;
  max-width: none !important;
  max-height: none !important;
  border-radius: 0 !important;
  box-shadow: none !important;
  padding: 16px !important;
  overflow: visible !important;
}
.builder-panel-target > [data-builder-dialog] > div > h3:first-child {
  font-size: 1rem;
  margin-bottom: 0.75rem;
}
</style>
