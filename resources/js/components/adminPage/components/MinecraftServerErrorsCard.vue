<template>
    <article class="relative overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-sm">
        <div class="absolute inset-y-0 left-0 w-1 bg-red-600" aria-hidden="true"></div>

        <header class="flex flex-col gap-4 border-b border-gray-200 p-6 sm:flex-row sm:items-center sm:justify-between">
            <div class="flex items-center gap-3">
                <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-red-100 text-red-700">
                    <svg class="h-6 w-6" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M12 9v4m0 4h.01M10.3 3.9 2.8 17a2 2 0 0 0 1.7 3h15a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0Z" />
                    </svg>
                </div>
                <div>
                    <h2 class="text-xl font-bold text-gray-900">Servidores com erro</h2>
                    <p class="mt-1 text-sm text-gray-500">Consulte os erros registrados nos servidores Minecraft.</p>
                </div>
            </div>

            <button
                type="button"
                class="flex h-11 cursor-pointer items-center justify-center gap-2 rounded-xl border border-red-200 bg-white px-4 text-sm font-semibold text-red-700 transition hover:bg-red-50 focus:outline-none focus:ring-2 focus:ring-red-600 focus:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-60"
                :disabled="isLoading"
                @click="loadServers"
            >
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="size-6">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M16.023 9.348h4.992v-.001M2.985 19.644v-4.992m0 0h4.992m-4.993 0 3.181 3.183a8.25 8.25 0 0 0 13.803-3.7M4.031 9.865a8.25 8.25 0 0 1 13.803-3.7l3.181 3.182m0-4.991v4.99" />
                </svg>
                {{ isLoading ? 'Atualizando...' : 'Atualizar' }}
            </button>
        </header>

        <div class="p-6">
            <p v-if="recoveryMessage" class="mb-4 rounded-xl border border-green-200 bg-green-50 p-3 text-sm font-medium text-green-700" role="status">
                {{ recoveryMessage }}
            </p>
            <p v-if="loadError" class="mb-4 rounded-xl border border-red-200 bg-red-50 p-3 text-sm font-medium text-red-700" role="alert">
                {{ loadError }}
            </p>

            <div v-if="isLoading && !servers.length" class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3" aria-label="Carregando servidores com erro">
                <div v-for="index in 3" :key="index" class="h-20 animate-pulse rounded-xl bg-gray-100"></div>
            </div>
            <div v-else-if="servers.length" class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                <button
                    v-for="server in servers"
                    :key="server.id"
                    type="button"
                    class="min-w-0 cursor-pointer rounded-xl border border-red-200 bg-red-50/50 p-4 text-left transition hover:border-red-400 hover:bg-red-50 focus:outline-none focus:ring-2 focus:ring-red-600 focus:ring-offset-2"
                    @click="selectedServer = server"
                >
                    <span class="block break-words text-sm font-bold text-gray-900">{{ server.name }}</span>
                    <span class="mt-1 block break-words text-sm text-gray-500">{{ server.owner }}</span>
                </button>
            </div>
            <p v-else-if="!loadError" class="rounded-xl border border-dashed border-gray-200 px-6 py-10 text-center text-sm text-gray-500">
                Nenhum servidor com erro registrado.
            </p>
        </div>
    </article>

    <MinecraftServerErrorModal :server="selectedServer" @close="selectedServer = null" @request-reset="openRecovery" />
    <RecoverMinecraftServerModal
        :server="serverToRecover"
        :submitting="isRecovering"
        :error="recoveryError"
        @close="closeRecovery"
        @confirm="handleRecovery"
    />
</template>

<script setup>
import { nextTick, onMounted, ref } from 'vue';
import { fetchMinecraftServerErrors, recoverMinecraftServer } from '../services/adminPageService';
import MinecraftServerErrorModal from './MinecraftServerErrorModal.vue';
import RecoverMinecraftServerModal from './RecoverMinecraftServerModal.vue';

const servers = ref([]);
const selectedServer = ref(null);
const isLoading = ref(false);
const loadError = ref('');
const serverToRecover = ref(null);
const isRecovering = ref(false);
const recoveryError = ref('');
const recoveryMessage = ref('');

const openRecovery = async (server) => {
    selectedServer.value = null;
    recoveryError.value = '';
    recoveryMessage.value = '';
    await nextTick();
    serverToRecover.value = server;
};

const closeRecovery = async () => {
    if (isRecovering.value) {
        return;
    }

    const server = serverToRecover.value;
    serverToRecover.value = null;
    recoveryError.value = '';
    await nextTick();
    selectedServer.value = server;
};

const handleRecovery = async () => {
    if (!serverToRecover.value || isRecovering.value) {
        return;
    }

    isRecovering.value = true;
    recoveryError.value = '';

    try {
        await recoverMinecraftServer(serverToRecover.value.id);
        serverToRecover.value = null;
        recoveryMessage.value = 'Recuperação solicitada. Atualize a lista para acompanhar o resultado.';
    } catch (error) {
        recoveryError.value = error.response?.data?.message
            ?? 'Não foi possível solicitar a recuperação do servidor.';
    } finally {
        isRecovering.value = false;
    }
};

const loadServers = async () => {
    if (isLoading.value) {
        return;
    }

    isLoading.value = true;
    loadError.value = '';

    try {
        servers.value = await fetchMinecraftServerErrors();
    } catch (error) {
        loadError.value = error.response?.data?.message
            ?? 'Não foi possível carregar os servidores com erro.';
    } finally {
        isLoading.value = false;
    }
};

onMounted(loadServers);
</script>
