<template>
    <Teleport to="body">
        <div
            v-if="server"
            class="fixed inset-0 z-50 flex items-center justify-center bg-gray-900/60 p-4"
            @mousedown.self="requestClose"
        >
            <section
                role="alertdialog"
                aria-modal="true"
                aria-labelledby="recover-server-title"
                aria-describedby="recover-server-description"
                class="relative w-full max-w-md overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-2xl"
            >
                <div class="absolute inset-x-0 top-0 h-1 bg-red-700" aria-hidden="true"></div>

                <div class="p-6">
                    <div class="flex items-start gap-4">
                        <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-red-200 text-red-700">
                            <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M12 9v4m0 4h.01M10.3 3.9 2.8 17a2 2 0 0 0 1.7 3h15a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0Z" />
                            </svg>
                        </div>
                        <div>
                            <h2 id="recover-server-title" class="text-xl font-black text-gray-900">Resetar servidor?</h2>
                            <p id="recover-server-description" class="mt-1 text-sm text-gray-500">
                                O servidor será desligado e sua infraestrutura será reconstruída. O volume de dados será mantido.
                            </p>
                        </div>
                    </div>

                    <dl class="mt-5 rounded-xl border border-gray-200 bg-gray-100 p-4">
                        <dt class="text-xs font-semibold uppercase tracking-wide text-gray-500">Servidor</dt>
                        <dd class="mt-1 wrap-break-word text-sm font-bold text-gray-900">{{ server.name }}</dd>
                        <dt class="mt-3 border-t border-gray-200 pt-3 text-xs font-semibold uppercase tracking-wide text-gray-500">Dono</dt>
                        <dd class="mt-1 text-sm text-gray-700">{{ server.owner }}</dd>
                    </dl>

                    <p v-if="error" class="mt-4 text-sm font-medium text-red-600" role="alert">{{ error }}</p>
                </div>

                <footer class="flex flex-col-reverse gap-3 border-t border-gray-200 bg-gray-100 px-6 py-4 sm:flex-row sm:justify-end">
                    <button
                        type="button"
                        class="h-11 cursor-pointer rounded-xl border border-gray-200 bg-white px-5 text-sm font-semibold text-gray-700 transition hover:bg-gray-200 disabled:cursor-not-allowed disabled:opacity-60"
                        :disabled="submitting"
                        @click="requestClose"
                    >
                        Cancelar
                    </button>
                    <button
                        ref="confirmButton"
                        type="button"
                        class="h-11 cursor-pointer rounded-xl bg-red-700 px-5 text-sm font-semibold text-white transition hover:bg-red-800 focus:outline-none focus:ring-2 focus:ring-red-600 focus:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-60"
                        :disabled="submitting"
                        @click="$emit('confirm')"
                    >
                        {{ submitting ? 'Solicitando...' : 'Confirmar reset' }}
                    </button>
                </footer>
            </section>
        </div>
    </Teleport>
</template>

<script setup>
import { nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';

const props = defineProps({
    server: {
        type: Object,
        default: null,
    },
    submitting: {
        type: Boolean,
        default: false,
    },
    error: {
        type: String,
        default: '',
    },
});

const emit = defineEmits(['close', 'confirm']);
const confirmButton = ref(null);
let previousBodyOverflow = '';
let previousFocus = null;

const requestClose = () => {
    if (!props.submitting) {
        emit('close');
    }
};

const handleKeydown = (event) => {
    if (props.server && event.key === 'Escape') {
        requestClose();
    }
};

watch(() => props.server, async (server, previousServer) => {
    if (server && !previousServer) {
        previousBodyOverflow = document.body.style.overflow;
        previousFocus = document.activeElement;
        document.body.style.overflow = 'hidden';
        await nextTick();
        confirmButton.value?.focus();
    } else if (!server && previousServer) {
        document.body.style.overflow = previousBodyOverflow;
        previousFocus?.focus();
        previousFocus = null;
    }
});

onMounted(() => window.addEventListener('keydown', handleKeydown));
onBeforeUnmount(() => {
    window.removeEventListener('keydown', handleKeydown);
    if (props.server) {
        document.body.style.overflow = previousBodyOverflow;
    }
});
</script>
