<script setup>
import { Head, Link, useForm, router } from '@inertiajs/vue3';
import { watch, ref, onMounted, onUnmounted, computed } from 'vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import TicketEditor from '@/Components/WYSIWYG/TicketEditor.vue';
import FileUploader from '@/Components/FileUploader.vue';
import MultiSelectCheckbox from '@/Components/MultiSelectCheckbox.vue';
import AnnotationInterface from '@/Components/Annotation/AnnotationInterface.vue';
import TagSelector from '@/Components/TagSelector.vue';
import ProofUploadModal from '@/Components/ProofUploadModal.vue';
import Datepicker from '@vuepic/vue-datepicker';
import '@vuepic/vue-datepicker/dist/main.css';
import { useHasAny } from '@/Extensions/useAuthz';
import axios from 'axios';
import { confirmDialog, alertDialog } from '@/Utils/dialog';

const props = defineProps({
    ticket: {
        type: Object,
        required: true,
    },
    statuses: {
        type: Array,
        default: () => ['Received', 'Rejected', 'Completed'],
    },
    users: {
        type: Array,
        required: true,
    },
    allTags: {
        type: Array,
        default: () => [],
    },
    can: {
        type: Object,
        default: () => ({
            update: false,
            delete: false,
            changeStatus: false,
            changeStatusAll: false,
        }),
    },
});

// Normalize date for <input type="date"> as YYYY-MM-DD in local time
const formatDateForInput = (dateString) => {
    if (!dateString) return '';
    const d = new Date(dateString);
    if (isNaN(d)) return '';
    const year = d.getFullYear();
    const month = String(d.getMonth() + 1).padStart(2, '0');
    const day = String(d.getDate()).padStart(2, '0');
    return `${year}-${month}-${day}`;
};

// Proof images data
const proofImages = ref([]);
const showProofModal = ref(false);

// Load proof images for this ticket
const loadProofImages = async () => {
    try {
        const response = await axios.get(window.asset(`api/tickets/${props.ticket.id}/images`));
        proofImages.value = response.data.data || [];
    } catch (error) {
        console.error('Error loading proof images:', error);
    }
};

// Get annotation count for an image
const getAnnotationCount = (imageId) => {
    const image = proofImages.value.find(img => img.id === imageId);
    return image?.annotations_count || 0;
};

// Open annotation page (uses existing route /annotations/{image})
const openAnnotationPage = (image) => {
    window.open(window.asset(`annotations/${image.id}`), '_blank');
};

// Track per-image deleting state
const deletingProof = ref({});

// Delete a proof image
const deleteProofImage = async (image) => {
    if (!image || !image.id) return;
    const confirmed = await confirmDialog(`Delete proof "${image.original_name || 'Untitled'}"? This action cannot be undone.`, { title: 'Delete proof', danger: true, confirmText: 'Delete' });
    if (!confirmed) return;

    deletingProof.value = { ...deletingProof.value, [image.id]: true };
    try {
        await axios.delete(window.asset(`api/tickets/${props.ticket.id}/images/${image.id}`));
        await loadProofImages();
    } catch (e) {
        console.error('Failed to delete proof image:', e);
        await alertDialog(e?.response?.data?.message || 'Failed to delete proof image.', { variant: 'error', title: 'Delete failed' });
    } finally {
        deletingProof.value = { ...deletingProof.value, [image.id]: false };
    }
};

// Load proof images when component mounts
onMounted(() => {
    loadProofImages();
});

// Format file size helper (mirrors implementation in Show.vue)
const formatFileSize = (bytes) => {
    if (bytes === 0) return '0 Bytes';
    const k = 1024;
    const sizes = ['Bytes', 'KB', 'MB', 'GB', 'TB'];
    const i = Math.floor(Math.log(bytes) / Math.log(k));
    return parseFloat((bytes / Math.pow(k, i)).toFixed(2)) + ' ' + sizes[i];
};

const form = useForm({
    title: props.ticket.title,
    description: props.ticket.description,
    status: props.ticket.status,
    due_date: formatDateForInput(props.ticket.due_date) || '',
    assigned_user_ids: (props.ticket.assignees || []).map(u => u.id),
    tags: (props.ticket.tags || []).map(t => t.name),
    _method: 'PUT',
});

// Track Tailwind dark mode to sync with the datepicker theme
const isDark = ref(false);
let darkObserver;

onMounted(() => {
    const updateDark = () => {
        isDark.value = document.documentElement.classList.contains('dark');
    };
    updateDark();
    darkObserver = new MutationObserver(updateDark);
    darkObserver.observe(document.documentElement, { attributes: true, attributeFilter: ['class'] });
});

onUnmounted(() => {
    if (darkObserver) darkObserver.disconnect();
});

// Store the existing files for the ticket
const existingFiles = ref(props.ticket.files || []);

// Handle when files are successfully uploaded
const handleFilesUploaded = (files) => {
    console.log('Files uploaded:', files);
    // Add the new files to the existing files array
    const newFiles = [...existingFiles.value, ...files];
    console.log('New files array:', newFiles);
    existingFiles.value = newFiles;
};

// Handle when a file is removed
const handleFileRemoved = (file) => {
    console.log('Removing file:', file);
    // Remove the file from the existing files array
    const filteredFiles = existingFiles.value.filter(f => f.id !== file.id);
    console.log('Files after removal:', filteredFiles);
    existingFiles.value = filteredFiles;
};

// Debug log for initial props and existingFiles
console.log('Initial ticket files:', props.ticket.files);
console.log('Initial existingFiles ref:', existingFiles.value);
// Add a watcher to track changes to existingFiles
watch(existingFiles, (newVal) => {
    console.log('existingFiles changed:', newVal);
    form.files = newVal;
}, { deep: true });


// Update form when ticket prop changes
watch(() => props.ticket, (newTicket) => {
    if (newTicket) {
        form.title = newTicket.title;
        form.status = newTicket.status;
        form.description = newTicket.description;
        form.due_date = formatDateForInput(newTicket.due_date) || '';
        form.assigned_user_ids = (newTicket.assignees || []).map(u => u.id);
        form.tags = (newTicket.tags || []).map(t => t.name);
    }
}, { deep: true });

// Permission-based UI gating for status field
const canChangeStatus = useHasAny(['tickets.ticket.manage', 'tickets.ticket.update']);

const submit = () => {
    form.put(route('tickets.update', props.ticket.id), {
        onSuccess: () => {
            // Redirect to the ticket show page after successful update
            router.visit(route('tickets.show', props.ticket.id), {
                preserveScroll: true,
                onSuccess: () => {
                    // Clear any form state if needed
                    form.reset();
                },
            });
        },
        preserveScroll: true,
        preserveState: true,
    });
};

// Cancel and go back to the ticket view
const cancel = () => {
    router.visit(route('tickets.show', props.ticket.id), {
        preserveScroll: true,
        preserveState: true
    });
};


</script>

<template>
    <Head :title="`Edit Ticket #${props.ticket.id}`" />

    <AuthenticatedLayout>
        <template #header>
            
        </template>

        <div class="py-8">
            <div class="max-w-4xl mx-auto sm:px-6 lg:px-8">
                <div class="bg-white dark:bg-gray-800 overflow-hidden shadow-sm sm:rounded-lg">
                    <div class="p-8">
                        <!-- Page Header -->
                        <div class="mb-8">
                            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">Edit Ticket #{{ props.ticket.id }}</h1>
                            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Update the fields below and save your changes.</p>
                        </div>

                        <form @submit.prevent="submit" class="space-y-8">
                            <!-- Basic Information Section -->
                            <div class="space-y-6">
                                <div class="border-b border-gray-200 dark:border-gray-700 pb-4">
                                    <h2 class="text-lg font-semibold text-gray-900 dark:text-white">Basic Information</h2>
                                </div>

                                <!-- Title -->
                                <div>
                                    <InputLabel class="text-sm font-medium text-gray-700 dark:text-gray-300" for="title" value="Title *" />
                                    <TextInput
                                        id="title"
                                        type="text"
                                        class="mt-2 block w-full bg-white dark:bg-gray-900 border border-gray-300 dark:border-gray-600 text-gray-900 dark:text-gray-100 focus:border-uh-teal focus:ring-uh-teal rounded-md shadow-sm"
                                        v-model="form.title"
                                        required
                                        autofocus
                                    />
                                    <InputError class="mt-2" :message="form.errors.title" />
                                </div>

                                <!-- Description (Tiptap Editor) -->
                                <div>
                                    <TicketEditor
                                        v-model="form.description"
                                        :error="form.errors.description"
                                        label="Description"
                                    />
                                    <InputError class="mt-2" :message="form.errors.description" />
                                </div>
                            </div>

                            <!-- Status (requires manage or update permission) -->
                            <!-- Assignment & Organization Section -->
                            <div class="space-y-6">
                                <div class="border-b border-gray-200 dark:border-gray-700 pb-4">
                                    <h2 class="text-lg font-semibold text-gray-900 dark:text-white">Assignment & Organization</h2>
                                </div>

                                <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                                    <div class="space-y-4">
                                        <!-- Status (requires manage or update permission) -->
                                        <div v-if="canChangeStatus">
                                            <InputLabel class="text-sm font-medium text-gray-700 dark:text-gray-300" for="status" value="Status" />
                                            <select
                                                id="status"
                                                v-model="form.status"
                                                class="mt-2 block w-full border border-gray-300 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 focus:border-uh-teal dark:focus:border-uh-teal focus:ring-uh-teal dark:focus:ring-uh-teal rounded-md shadow-sm text-sm"
                                            >
                                                <option v-for="status in statuses" :key="status" :value="status">
                                                    {{ status }}
                                                </option>
                                            </select>
                                            <InputError class="mt-2" :message="form.errors.status" />
                                        </div>

                                        <!-- Due Date -->
                                        <div>
                                            <InputLabel class="text-sm font-medium text-gray-700 dark:text-gray-300" for="due_date" value="Due Date" />
                                            <div class="mt-2">
                                                <Datepicker
                                                    id="due_date"
                                                    v-model="form.due_date"
                                                    model-type="yyyy-MM-dd"
                                                    :enable-time-picker="false"
                                                    :dark="isDark"
                                                    :teleport="true"
                                                    :auto-apply="true"
                                                    :hide-input-icon="false"
                                                    input-class-name="w-full px-3 py-2 bg-white dark:bg-gray-900 border border-gray-300 dark:border-gray-600 text-gray-900 dark:text-gray-100 text-sm focus:border-uh-teal focus:ring-uh-teal focus:ring-2 focus:outline-none rounded-md shadow-sm"
                                                    placeholder="Select a due date"
                                                />
                                            </div>
                                            <InputError class="mt-2" :message="form.errors.due_date" />
                                        </div>
                                    </div>

                                    <!-- Labels -->
                                    <div>
                                        <InputLabel class="text-sm font-medium text-gray-700 dark:text-gray-300" for="tags" value="Labels" />
                                        <div class="mt-2">
                                            <TagSelector
                                                v-model="form.tags"
                                                :suggestions="allTags"
                                                placeholder="Search labels"
                                            />
                                        </div>
                                        <InputError class="mt-2" :message="form.errors.tags" />
                                    </div>
                                </div>

                                <!-- Assign User -->
                                <div>
                                    <InputLabel class="text-sm font-medium text-gray-700 dark:text-gray-300" for="assigned_user_ids" value="Assign To" />
                                    <div class="mt-2">
                                        <MultiSelectCheckbox
                                            id="assigned_user_ids"
                                            v-model="form.assigned_user_ids"
                                            :options="props.users"
                                            label-key="name"
                                            value-key="id"
                                            placeholder="Select assignees"
                                        />
                                    </div>
                                    <InputError class="mt-2" :message="form.errors.assigned_user_ids" />
                                </div>
                            </div>

                            <!-- File Uploader and Add Proof Button -->
                            <div class="mt-6">
                                <div class="flex items-center justify-start mb-2">
                                    <FileUploader
                                    :ticket-id="props.ticket.id"
                                    :existing-files="existingFiles"
                                    @uploaded="handleFilesUploaded"
                                    @removed="handleFileRemoved"
                                    class="mb-4 mr-2"
                                />
                                <InputError :message="form.errors.files" class="mt-2" />
                                
                                </div>
                                <PrimaryButton
                                    v-if="can.update"
                                    type="button"
                                    @click="showProofModal = true"
                                >
                                    <i class="fas fa-plus mr-2"></i>
                                    Add Proof
                                </PrimaryButton>
                                <!-- Empty state attachments block (ported from Show.vue) -->
                                <div v-if="existingFiles.length === 0" class="mt-4">
                                    <div v-if="can.update" class="mt-4">
                                       
                                    </div>
                                    <p v-else class="text-sm text-gray-500 dark:text-gray-400">

                                    </p>
                                </div>
                                <div v-else>
                                   
                                </div>
                            </div>


                            <!-- Proofs Section -->
                            <div class="mt-8">
                                
                                <div v-if="proofImages.length > 0" class="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 gap-4">
                                    <div 
                                        v-for="image in proofImages" 
                                        :key="image.id" 
                                        class="relative group cursor-pointer bg-gray-50 dark:bg-gray-700/50 rounded-lg border border-gray-200 dark:border-gray-600 hover:border-blue-300 dark:hover:border-blue-500 transition-colors"
                                        @click="openAnnotationPage(image)"
                                    >
                                        <div class="aspect-square p-2">
                                            <img 
                                                :src="image.image_url" 
                                                :alt="image.original_name || 'Proof image'" 
                                                class="w-full h-full object-cover rounded"
                                        />
                                    </div>
                                    <div class="p-2">
                                        <p class="text-xs font-medium text-gray-900 dark:text-gray-100 truncate" :title="image.name || image.original_name">
                                            {{ image.name || image.original_name || 'Untitled' }}
                                        </p>
                                        <p class="text-xs text-gray-500 dark:text-gray-400">
                                            {{ getAnnotationCount(image.id) }} annotations
                                        </p>
                                    </div>
                                    
                                    <!-- Delete button -->
                                    <div v-if="can.update" class="absolute top-2 left-2 opacity-0 group-hover:opacity-100 transition-opacity">
                                        <button
                                            type="button"
                                            class="inline-flex items-center justify-center w-7 h-7 rounded-md bg-red-600/90 hover:bg-red-600 text-white shadow focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-red-500 focus:ring-offset-white dark:focus:ring-offset-gray-800"
                                            :title="deletingProof[image.id] ? 'Deleting…' : 'Delete proof'"
                                            :disabled="deletingProof[image.id]"
                                            @click.stop="deleteProofImage(image)"
                                        >
                                            <span v-if="!deletingProof[image.id]" aria-hidden="true">
                                                <font-awesome-icon icon="trash" class="text-xs" />
                                            </span>
                                            <span v-else class="inline-block w-4 h-4 border-2 border-white border-t-transparent rounded-full animate-spin" aria-hidden="true"></span>
                                            <span class="sr-only">Delete</span>
                                        </button>
                                    </div>
                                </div>
                            </div>
                                
                            </div>

                            <!-- Proof Upload Modal -->
                            <ProofUploadModal
                                :show="showProofModal"
                                :ticket-id="props.ticket.id"
                                :temp-mode="false"
                                @close="showProofModal = false"
                                @uploaded="loadProofImages"
                            />

                            <!-- Submit Button -->
                            <div class="flex items-center justify-end mt-6 space-x-4">
                                <SecondaryButton type="button" @click="cancel" :disabled="form.processing">
                                    Cancel
                                </SecondaryButton>
                                <PrimaryButton 
                                    type="submit"
                                    :class="{ 'opacity-25': form.processing }" 
                                    :disabled="form.processing"
                                >
                                    Update Ticket
                                </PrimaryButton>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>

<style scoped>
.ProseMirror {
    outline: none;
}

:deep(.ProseMirror) {
    min-height: 300px;
    padding: 0.75rem;
    border-radius: 0 0 0.375rem 0.375rem;
    background-color: white;
    color: #1f2937;
}

.dark :deep(.ProseMirror) {
    background-color: #111827;
    color: #f9fafb;
}


:deep(.ProseMirror:focus) {
    outline: none;
}

/* Basic Typography */
:deep(.ProseMirror p) {
    margin-bottom: 1rem;
}

:deep(.ProseMirror h1),
:deep(.ProseMirror h2),
:deep(.ProseMirror h3),
:deep(.ProseMirror h4),
:deep(.ProseMirror h5),
:deep(.ProseMirror h6) {
    line-height: 1.2;
    margin-top: 1.5rem;
    margin-bottom: 0.5rem;
    font-weight: 600;
}

:deep(.ProseMirror h1) { font-size: 2.25rem; }
:deep(.ProseMirror h2) { font-size: 1.875rem; }
:deep(.ProseMirror h3) { font-size: 1.5rem; }
:deep(.ProseMirror h4) { font-size: 1.25rem; }
:deep(.ProseMirror h5) { font-size: 1.125rem; }
:deep(.ProseMirror h6) { font-size: 1rem; }

/* Lists */
:deep(.ProseMirror ul),
:deep(.ProseMirror ol) {
    padding-left: 1.5rem;
    margin-bottom: 1rem;
}
:deep(.ProseMirror ul) {
    list-style-type: disc;
}
:deep(.ProseMirror ol) {
    list-style-type: decimal;
}

/* Basic editor styles */
.ProseMirror {
    outline: none;
    min-height: 150px;
}

.ProseMirror a {
    color: #007BFF;
    text-decoration: underline;
}

.ProseMirror p {
    margin: 0.5em 0;
}

.ProseMirror ul,
.ProseMirror ol {
    padding: 0 1rem;
    margin: 0.5em 0;
}

.ProseMirror h1,
.ProseMirror h2,
.ProseMirror h3,
.ProseMirror h4,
.ProseMirror h5,
.ProseMirror h6 {
    line-height: 1.1;
    margin: 1em 0 0.5em 0;
}

.ProseMirror h1 { font-size: 2em; }
.ProseMirror h2 { font-size: 1.5em; }
.ProseMirror h3 { font-size: 1.17em; }
.ProseMirror h4 { font-size: 1em; }
.ProseMirror h5 { font-size: 0.83em; }
.ProseMirror h6 { font-size: 0.67em; }

.ProseMirror code {
    background-color: rgba(97, 97, 97, 0.1);
    border-radius: 0.25em;
    box-decoration-break: clone;
    color: #616161;
    font-size: 0.9rem;
    padding: 0.25em;
}

.dark .ProseMirror code {
    background-color: rgba(255, 255, 255, 0.1);
    color: #e0e0e0;
}

.ProseMirror pre {
    background: #0d0d0d;
    border-radius: 0.5rem;
    color: #fff;
    font-family: 'JetBrainsMono', monospace;
    padding: 0.75rem 1rem;
    margin: 0.5em 0;
}

.ProseMirror pre code {
    background: none;
    color: inherit;
    font-size: 0.8rem;
    padding: 0;
}

.ProseMirror blockquote {
    border-left: 3px solid #999;
    padding-left: 1rem;
    margin: 0.5em 0;
    font-style: italic;
}

.ProseMirror hr {
    border: none;
    border-top: 2px solid #999;
    margin: 1rem 0;
}

/* Code Blocks */
:deep(.ProseMirror pre) {
    background: #1f2937; /* bg-gray-800 */
    color: #f9fafb;
    font-family: 'JetBrainsMono', monospace;
    padding: 1rem;
    border-radius: 0.5rem;
    margin: 1rem 0;
    white-space: pre-wrap;
}
.dark :deep(.ProseMirror pre) {
    background: #111827; /* dark:bg-gray-900 */
}
:deep(.ProseMirror pre code) {
    background: none;
    color: inherit;
    padding: 0;
    font-size: 0.85em;
}

/* Horizontal Rule */
:deep(.ProseMirror hr) {
    border: none;
    border-top: 1px solid #d1d5db; /* border-gray-300 */
    margin: 2rem 0;
}
.dark :deep(.ProseMirror hr) {
    border-top-color: #4b5563; /* dark:border-gray-600 */
}

/* Tables */
:deep(.ProseMirror table) {
    width: 100%;
    border-collapse: collapse;
    margin: 1rem 0;
}
:deep(.ProseMirror th),
:deep(.ProseMirror td) {
    border: 1px solid #d1d5db; /* border-gray-300 */
    padding: 0.5rem 0.75rem;
    vertical-align: top;
}
.dark :deep(.ProseMirror th),
.dark :deep(.ProseMirror td) {
    border-color: #4b5563; /* dark:border-gray-600 */
}
:deep(.ProseMirror th) {
    font-weight: bold;
    background-color: #f9fafb; /* bg-gray-50 */
}
.dark :deep(.ProseMirror th) {
    background-color: #374151; /* dark:bg-gray-700 */
}

/* Task Lists */
:deep(ul[data-type="taskList"]) {
    list-style: none;
    padding: 0;
}

:deep(li[data-type="taskItem"]) {
    display: flex;
    align-items: center;
    gap: 0.5rem;
}

:deep(li[data-type="taskItem"] > label) {
    flex: 0 0 auto;
    display: flex;
    align-items: center;
}

:deep(li[data-type="taskItem"] > div) {
    flex: 1 1 auto;
}

:deep(li[data-type="taskItem"] input[type="checkbox"]) {
    cursor: pointer;
    width: 1rem;
    height: 1rem;
}

:deep(li[data-type="taskItem"][data-checked="true"]) > div > p {
    text-decoration: line-through;
    color: #9ca3af;
}
.dark :deep(li[data-type="taskItem"][data-checked="true"]) > div > p {
    color: #6b7280;
}
</style>
