<script setup>
defineProps({
    message: {
        type: String,
    },
});
</script>

<template>
    <!-- aria-live: screen readers announce the message when it appears -->
    <div v-show="message" aria-live="polite">
        <p class="text-sm text-red-600 dark:text-red-400">
            {{ message }}
        </p>
    </div>
</template>
