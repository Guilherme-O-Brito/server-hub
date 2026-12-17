<template>
    <span v-if="elapsed" class="inline-flex items-center gap-1.5 rounded-full bg-gray-100 px-2.5 py-1 text-xs font-semibold text-gray-600">
        <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6v6l4 2m5-2a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" />
        </svg>
        Em execução há {{ elapsed }}
    </span>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';

const props = defineProps({
    startedAt: {
        type: String,
        default: null,
    },
});

const now = ref(Date.now());
let timer = null;

const elapsed = computed(() => {
    if (!props.startedAt) {
        return null;
    }

    const started = Date.parse(props.startedAt);
    if (Number.isNaN(started)) {
        return null;
    }

    const seconds = Math.max(0, Math.floor((now.value - started) / 1000));
    const days = Math.floor(seconds / 86400);
    const hours = Math.floor(seconds % 86400 / 3600);
    const minutes = Math.floor(seconds % 3600 / 60);
    const remainder = seconds % 60;
    const time = [hours, minutes, remainder].map((value) => String(value).padStart(2, '0')).join(':');

    return days ? `${days}d ${time}` : time;
});

onMounted(() => {
    timer = window.setInterval(() => { now.value = Date.now(); }, 1000);
});

onBeforeUnmount(() => window.clearInterval(timer));
</script>
