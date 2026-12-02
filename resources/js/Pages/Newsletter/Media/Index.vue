<script setup>
import { Head } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import MediaLibraryModal from '@/Components/Newsletter/MediaLibrary/MediaLibraryModal.vue';
</script>

<template>
  <Head title="Image library" />
  <AuthenticatedLayout>
    <template #header>
      <h1 class="text-xl font-semibold leading-tight text-gray-900 dark:text-gray-100">Image library</h1>
    </template>

    <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
      <p class="mb-4 text-sm text-gray-600 dark:text-gray-300">
        Images for newsletters, campaigns and templates. Images used in a newsletter, or in an email that was sent, can't be deleted.
      </p>
      <MediaLibraryModal inline mode="manage" :open="true" title="All images and folders" />
    </div>
  </AuthenticatedLayout>
</template>
