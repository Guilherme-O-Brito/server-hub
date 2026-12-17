<template>
    <Teleport to="body">
        <div
            v-if="server"
            class="fixed inset-0 z-50 flex items-center justify-center bg-gray-900/60 p-4"
            @mousedown.self="$emit('close')"
        >
            <section
                role="dialog"
                aria-modal="true"
                aria-labelledby="minecraft-server-error-title"
                class="relative flex max-h-[90vh] w-full max-w-2xl flex-col overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-2xl"
            >
                <div class="absolute inset-x-0 top-0 h-1 bg-red-600" aria-hidden="true"></div>
                <header class="border-b border-gray-200 px-6 py-5">
                    <h2 id="minecraft-server-error-title" class="text-xl font-black text-gray-900">Erro do servidor</h2>
                    <p class="mt-1 text-sm text-gray-500">Detalhes do último erro registrado.</p>
                </header>

                <div class="space-y-5 overflow-y-auto p-6">
                    <dl class="grid gap-4 rounded-xl border border-gray-200 bg-gray-50 p-4 sm:grid-cols-2">
                        <div>
                            <dt class="text-xs font-semibold uppercase tracking-wide text-gray-500">Servidor</dt>
                            <dd class="mt-1 break-words text-sm font-bold text-gray-900">{{ server.name }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs font-semibold uppercase tracking-wide text-gray-500">Dono</dt>
                            <dd class="mt-1 break-words text-sm font-bold text-gray-900">{{ server.owner }}</dd>
                        </div>
                    </dl>

                    <div>
                        <h3 class="text-sm font-bold text-red-700">Erro registrado</h3>
                        <pre class="mt-2 max-h-96 overflow-auto whitespace-pre-wrap break-words rounded-xl border border-red-200 bg-red-50 p-4 font-mono text-xs leading-relaxed text-gray-800">{{ formattedError }}</pre>
                    </div>
                </div>

                <footer class="flex justify-end gap-3 border-t border-gray-200 bg-gray-50 px-6 py-4">
                    <button
                        ref="closeButton"
                        type="button"
                        class="h-11 cursor-pointer rounded-xl border border-gray-200 bg-white px-5 text-sm font-semibold text-gray-700 transition hover:bg-gray-100 focus:outline-none focus:ring-2 focus:ring-red-600 focus:ring-offset-2"
                        @click="$emit('close')"
                    >
                        Fechar
                    </button>
                    <button
                        type="button"
                        class="h-11 cursor-pointer rounded-xl bg-red-700 px-5 text-sm font-semibold text-white transition hover:bg-red-800 focus:outline-none focus:ring-2 focus:ring-red-600 focus:ring-offset-2"
                        @click="$emit('request-reset', server)"
                    >
                        Resetar
                    </button>
                </footer>
            </section>
        </div>
    </Teleport>
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';

const props = defineProps({
    server: {
        type: Object,
        default: null,
    },
});

const emit = defineEmits(['close', 'request-reset']);
const closeButton = ref(null);
let previousBodyOverflow = '';
let previousFocus = null;

const formattedError = computed(() => {
    const error = props.server?.error ?? '';

    try {
        return JSON.stringify(JSON.parse(error), null, 2);
    } catch {
        return error;
    }
});

const handleKeydown = (event) => {
    if (props.server && event.key === 'Escape') {
        emit('close');
    }
};

watch(() => props.server, async (server, previousServer) => {
    if (server && !previousServer) {
        previousBodyOverflow = document.body.style.overflow;
        previousFocus = document.activeElement;
        document.body.style.overflow = 'hidden';
        await nextTick();
        closeButton.value?.focus();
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
