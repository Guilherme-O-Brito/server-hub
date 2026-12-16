<template>
    <main class="mx-auto w-full max-w-7xl px-4 py-10 sm:px-6 lg:px-8">
        <div v-if="isLoading" class="space-y-6" aria-label="Carregando servidor">
            <div class="h-24 animate-pulse rounded-2xl bg-gray-200"></div>
            <div class="grid grid-cols-1 gap-5 lg:grid-cols-3">
                <div class="h-48 animate-pulse rounded-2xl bg-gray-200"></div>
                <div class="h-48 animate-pulse rounded-2xl bg-gray-200"></div>
                <div class="h-48 animate-pulse rounded-2xl bg-gray-200"></div>
            </div>
            <div class="h-96 animate-pulse rounded-2xl bg-gray-200"></div>
        </div>

        <section
            v-else-if="pageError"
            class="rounded-2xl border border-red-200 bg-white px-6 py-16 text-center shadow-sm"
        >
            <div class="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-red-200 text-red-600">
                <svg class="h-6 w-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M12 9v4m0 4h.01M10.3 3.7 2.7 17a2 2 0 0 0 1.7 3h15.2a2 2 0 0 0 1.7-3L13.7 3.7a2 2 0 0 0-3.4 0Z" />
                </svg>
            </div>
            <h1 class="mt-4 text-xl font-black text-gray-900">{{ pageError.title }}</h1>
            <p class="mt-2 text-sm text-gray-500">{{ pageError.message }}</p>
        </section>

        <template v-else-if="server">
            <header class="mb-8 flex flex-col gap-5 sm:flex-row sm:items-center sm:justify-between">
                <div class="flex items-start gap-4">
                    <div class="flex h-14 w-14 shrink-0 items-center justify-center rounded-2xl bg-purple-100 p-2">
                        <img
                            :src="'/imgs/icons/minecraft.png'"
                            alt="Ícone do Minecraft"
                            class="h-full w-full object-contain"
                        />
                    </div>
                    <div>
                        <div class="flex flex-wrap items-center gap-3">
                            <h1 class="text-3xl font-black tracking-tight text-gray-900 sm:text-4xl">
                                {{ server.name }}
                            </h1>
                            <StatusBadge :status="server.status ?? 'unknown'" />
                        </div>
                        <p class="mt-2 text-sm text-gray-500">
                            Minecraft
                            <span v-if="server.version?.version">
                                · versão {{ server.version.version }}
                            </span>
                        </p>
                    </div>
                </div>

                <ConnectedUserCard :user="auth.user"/>
            </header>

            <section class="grid grid-cols-1 gap-5 lg:grid-cols-3" aria-label="Resumo do servidor">
                <PlayersSummaryCard :players="server.status === 'running' ? playerCounts : null" />
                <ResourcesSummaryCard :resources="server.resources" />
                <ServerControlsCard
                    :status="server.status"
                    :busy="isControlBusy"
                    :error="controlError"
                    @start="handleStart"
                    @stop="handleStop"
                    @settings="isSettingsOpen = true"
                />
            </section>

            <section class="mt-8 rounded-2xl border border-gray-200 bg-white p-6 shadow-sm" aria-label="Acesso de jogadores">
                <div class="flex items-center justify-between gap-4">
                    <div>
                        <h2 id="offline-players-label" class="text-sm font-semibold text-gray-900">Permitir jogadores sem conta oficial</h2>
                        <p class="mt-1 text-sm text-gray-500">
                            {{ server.onlineMode === null ? 'Estado indisponível' : (server.onlineMode ? 'Desativado' : 'Ativado') }}
                        </p>
                        <p v-if="server.accessRole !== 'owner'" id="offline-players-reason" class="mt-1 text-xs text-gray-500">Apenas o dono pode alterar esta opção.</p>
                        <p v-else-if="server.status !== 'stopped'" id="offline-players-reason" class="mt-1 text-xs text-gray-500">O servidor deve estar parado para alterar esta opção.</p>
                    </div>
                    <button
                        type="button"
                        role="switch"
                        aria-labelledby="offline-players-label"
                        :aria-describedby="server.accessRole !== 'owner' || server.status !== 'stopped' ? 'offline-players-reason' : undefined"
                        :aria-checked="server.onlineMode === false"
                        :disabled="server.accessRole !== 'owner' || server.status !== 'stopped' || server.onlineMode === null || isTogglingOnlineMode"
                        class="relative h-7 w-12 shrink-0 cursor-pointer rounded-full transition focus:outline-none focus:ring-2 focus:ring-purple-600 focus:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50"
                        :class="server.onlineMode === false ? 'bg-purple-600' : 'bg-gray-300'"
                        @click="handleToggleOnlineMode"
                    >
                        <span class="absolute top-1 h-5 w-5 rounded-full bg-white shadow-sm transition-transform" :class="server.onlineMode === false ? 'left-1 translate-x-5' : 'left-1'"></span>
                    </button>
                </div>
                <p v-if="onlineModeError" class="mt-3 text-sm font-medium text-red-600" role="alert">{{ onlineModeError }}</p>
            </section>

            <section class="mt-8 grid grid-cols-1 gap-5 lg:grid-cols-3" aria-label="Permissões do servidor">
                <AccessListCard
                    title="Whitelist"
                    description="Nicknames autorizados a entrar no servidor."
                    :entries="whitelist"
                    :can-add="server.status === 'stopped'"
                    :can-delete="server.status === 'stopped'"
                    :loading="isWhitelistLoading"
                    :error="whitelistError"
                    @add="openNicknameModal('whitelist')"
                    @delete-entry="openAccessDeletion('whitelist', $event)"
                />
                <AccessListCard
                    title="Operators"
                    description="Nicknames com permissões de operator."
                    :entries="operators"
                    :can-add="server.status === 'stopped' && server.accessRole === 'owner'"
                    :can-delete="server.status === 'stopped' && server.accessRole === 'owner'"
                    :disabled-reason="server.accessRole !== 'owner'
                        ? 'Apenas o dono pode gerenciar operators'
                        : 'O servidor deve estar parado'"
                    :loading="isOperatorsLoading"
                    :error="operatorsError"
                    @add="openNicknameModal('operators')"
                    @delete-entry="openAccessDeletion('operators', $event)"
                />
                <AccessListCard
                    title="Administradores"
                    description="Usuários com acesso administrativo ao servidor."
                    :entries="admins"
                    entry-label-key="name"
                    empty-message="Nenhum administrador cadastrado."
                    :can-add="server.accessRole === 'owner'"
                    :can-delete="server.accessRole === 'owner'"
                    disabled-reason="Apenas o dono pode gerenciar administradores"
                    :loading="isAdminsLoading"
                    :error="adminsError"
                    @add="openAdminModal"
                    @delete-entry="openAccessDeletion('admins', $event)"
                />
            </section>

            <ServerHostnameCard
                v-if="server.executionSlot"
                class="mt-8"
                :hostname="server.executionSlot.hostname ?? ''"
            />

        </template>

        <ServerConsole
            v-show="server"
            class="mt-8"
            :server-id="serverId"
            :status="server?.status"
        />
    </main>

    <ServerSettingsModal
        :open="isSettingsOpen"
        :server="server"
        @close="isSettingsOpen = false"
        @updated="handleSettingsUpdated"
        @request-delete="openServerDeletion"
    />

    <NicknameModal
        :open="Boolean(nicknameTarget)"
        :target="nicknameTarget ?? 'whitelist'"
        :submitting="isAddingNickname"
        :error="nicknameError"
        @close="closeNicknameModal"
        @submit="handleNicknameSubmit"
    />

    <AdminUserSearchModal
        :open="isAdminModalOpen"
        :server-id="serverId"
        :owner-id="server?.ownerId ?? null"
        :admins="admins"
        @close="isAdminModalOpen = false"
        @admin-added="loadAdmins"
    />

    <DeleteConfirmationModal
        :open="Boolean(deletionTarget)"
        :resource-label="deletionTarget?.resourceLabel ?? 'recurso'"
        :resource-name="deletionTarget?.resourceName ?? ''"
        :detail="deletionTarget?.detail ?? ''"
        :submitting="isDeleting"
        :error="deletionError"
        @close="closeDeletionModal"
        @confirm="handleDelete"
    />
</template>

<script setup>
import {
    inject,
    nextTick,
    ref,
    watch,
} from 'vue';
import { useRouter } from 'vue-router';
import ConnectedUserCard from '../ConnectedUserCard.vue';
import StatusBadge from '../servers/components/StatusBadge.vue';
import AccessListCard from './components/AccessListCard.vue';
import AdminUserSearchModal from './components/AdminUserSearchModal.vue';
import DeleteConfirmationModal from './components/DeleteConfirmationModal.vue';
import NicknameModal from './components/NicknameModal.vue';
import PlayersSummaryCard from './components/PlayersSummaryCard.vue';
import ResourcesSummaryCard from './components/ResourcesSummaryCard.vue';
import ServerConsole from './components/ServerConsole.vue';
import ServerControlsCard from './components/ServerControlsCard.vue';
import ServerHostnameCard from './components/ServerHostnameCard.vue';
import ServerSettingsModal from './components/ServerSettingsModal.vue';
import {
    addOperatorNickname,
    addWhitelistNickname,
    deleteMinecraftServerAdmin,
    deleteMinecraftServer,
    deleteOperatorNickname,
    deleteWhitelistNickname,
    fetchMinecraftServer,
    fetchMinecraftServerPlayers,
    fetchMinecraftServerAdmins,
    fetchOperators,
    fetchWhitelist,
    mergeMinecraftServerUpdate,
    startMinecraftServer,
    stopMinecraftServer,
    toggleMinecraftServerOnlineMode,
    unwrapMinecraftServerUpdate,
} from './services/minecraftServerService';
import { useMinecraftServerUpdates } from '../../composables/useMinecraftServerUpdates';

const props = defineProps({
    serverId: {
        type: Number,
        required: true,
    },
});

const router = useRouter();
const auth = inject('auth');

const server = ref(null);
const playerCounts = ref(null);
let playersRevision = 0;
const whitelist = ref([]);
const operators = ref([]);
const admins = ref([]);
const isLoading = ref(true);
const pageError = ref(null);
const isWhitelistLoading = ref(false);
const isOperatorsLoading = ref(false);
const isAdminsLoading = ref(false);
const whitelistError = ref('');
const operatorsError = ref('');
const adminsError = ref('');
const isControlBusy = ref(false);
const controlError = ref('');
const isTogglingOnlineMode = ref(false);
const onlineModeError = ref('');
const isSettingsOpen = ref(false);
const nicknameTarget = ref(null);
const nicknameError = ref('');
const isAddingNickname = ref(false);
const isAdminModalOpen = ref(false);
const deletionTarget = ref(null);
const deletionError = ref('');
const isDeleting = ref(false);

const errorMessage = (error, fallback) => (
    error.response?.data?.errors?.nickname?.[0]
    ?? error.response?.data?.message
    ?? fallback
);

const loadWhitelist = async () => {
    isWhitelistLoading.value = true;
    whitelistError.value = '';

    try {
        whitelist.value = await fetchWhitelist(props.serverId);
    } catch (error) {
        whitelistError.value = errorMessage(
            error,
            'Não foi possível carregar a whitelist.',
        );
    } finally {
        isWhitelistLoading.value = false;
    }
};

const loadOperators = async () => {
    isOperatorsLoading.value = true;
    operatorsError.value = '';

    try {
        operators.value = await fetchOperators(props.serverId);
    } catch (error) {
        operatorsError.value = errorMessage(
            error,
            'Não foi possível carregar os operators.',
        );
    } finally {
        isOperatorsLoading.value = false;
    }
};

const loadAdmins = async () => {
    isAdminsLoading.value = true;
    adminsError.value = '';

    try {
        admins.value = await fetchMinecraftServerAdmins(props.serverId);
    } catch (error) {
        adminsError.value = errorMessage(
            error,
            'Não foi possível carregar os administradores.',
        );
    } finally {
        isAdminsLoading.value = false;
    }
};

const refreshServer = async () => {
    server.value = await fetchMinecraftServer(props.serverId);
};

const handleServerUpdated = (payload) => {
    const serverData = unwrapMinecraftServerUpdate(payload);

    if (
        !serverData
        || Number(serverData.id) !== Number(props.serverId)
        || !server.value
    ) {
        return;
    }

    const updatedServer = mergeMinecraftServerUpdate(
        serverData,
        server.value,
        auth?.user?.id,
    );

    if (!updatedServer) {
        return;
    }

    server.value = updatedServer;

    if (Array.isArray(serverData.whitelist)) {
        whitelist.value = serverData.whitelist;
    }

    if (Array.isArray(serverData.operators)) {
        operators.value = serverData.operators;
    }

    if (Array.isArray(serverData.admins)) {
        admins.value = serverData.admins;
    }
};

const handleServerDeleted = ({ id } = {}) => {
    if (id == null || Number(id) !== Number(props.serverId)) {
        return;
    }

    void router.replace({ name: 'servers.index' });
};

const handlePlayersUpdated = (payload) => {
    const { server_id, online, max } = payload ?? {};

    if (
        server_id == null
        || Number(server_id) !== Number(props.serverId)
        || (server.value && !['running', 'starting'].includes(server.value.status))
        || (online == null && max == null)
    ) {
        return;
    }

    playerCounts.value = {
        online: online ?? playerCounts.value?.online ?? null,
        max: max ?? playerCounts.value?.max ?? null,
    };
};

watch(() => props.serverId, () => {
    playersRevision++;
    playerCounts.value = null;
    onlineModeError.value = '';
}, { flush: 'sync' });

watch(() => server.value?.status, (status) => {
    if (status && status !== 'running') {
        playersRevision++;
        playerCounts.value = null;
    }
}, { flush: 'sync' });

useMinecraftServerUpdates(() => props.serverId, {
    onUpdated: handleServerUpdated,
    onDeleted: handleServerDeleted,
    onPlayersUpdated: (payload) => {
        if (payload?.server_id != null && Number(payload.server_id) === Number(props.serverId)) {
            playersRevision++;
        }

        handlePlayersUpdated(payload);
    },
});

const loadInitialPlayers = async (serverId) => {
    const revision = playersRevision;

    try {
        const players = await fetchMinecraftServerPlayers(serverId);

        if (
            Number(props.serverId) === Number(serverId)
            && Number(server.value?.id) === Number(serverId)
            && server.value?.status === 'running'
            && playersRevision === revision
        ) {
            handlePlayersUpdated(players);
        }
    } catch {
        // Player updates can still arrive through the server channel.
    }
};

const loadDashboard = async () => {
    const serverId = props.serverId;
    isLoading.value = true;
    pageError.value = null;
    server.value = null;

    try {
        await refreshServer();
        if (
            Number(props.serverId) === Number(serverId)
            && Number(server.value?.id) === Number(serverId)
            && server.value?.status === 'running'
        ) {
            void loadInitialPlayers(serverId);
        }
        await Promise.all([loadWhitelist(), loadOperators(), loadAdmins()]);
    } catch (error) {
        if (error.response?.status === 403) {
            pageError.value = {
                title: 'Acesso não autorizado',
                message: 'Você não possui acesso a este servidor.',
            };
        } else if (error.response?.status === 404) {
            pageError.value = {
                title: 'Servidor não encontrado',
                message: 'O servidor solicitado não existe.',
            };
        } else {
            pageError.value = {
                title: 'Não foi possível carregar o servidor',
                message: 'Tente novamente mais tarde.',
            };
        }
    } finally {
        isLoading.value = false;
    }
};

const refreshAfterControl = async () => {
    try {
        await refreshServer();
    } catch {
        controlError.value = 'Não foi possível atualizar o status do servidor.';
    }
};

const handleStart = async () => {
    isControlBusy.value = true;
    controlError.value = '';

    try {
        await startMinecraftServer(props.serverId);
        await refreshAfterControl();
    } catch (error) {
        controlError.value = errorMessage(
            error,
            'Não foi possível iniciar o servidor.',
        );
    } finally {
        isControlBusy.value = false;
    }
};

const handleStop = async () => {
    isControlBusy.value = true;
    controlError.value = '';

    try {
        await stopMinecraftServer(props.serverId);
        await refreshAfterControl();
    } catch (error) {
        controlError.value = errorMessage(
            error,
            'Não foi possível parar o servidor.',
        );
    } finally {
        isControlBusy.value = false;
    }
};

const handleSettingsUpdated = async () => {
    isSettingsOpen.value = false;
    await refreshAfterControl();
};

const handleToggleOnlineMode = async () => {
    if (isTogglingOnlineMode.value || server.value?.accessRole !== 'owner' || server.value?.status !== 'stopped' || server.value?.onlineMode == null) {
        return;
    }

    const serverId = props.serverId;
    isTogglingOnlineMode.value = true;
    onlineModeError.value = '';

    try {
        await toggleMinecraftServerOnlineMode(serverId);
        const updatedServer = await fetchMinecraftServer(serverId);
        if (props.serverId === serverId) {
            server.value = updatedServer;
        }
    } catch (error) {
        if (props.serverId === serverId) {
            onlineModeError.value = error.response?.status === 409
                ? 'O servidor deve estar parado para alterar esta opção.'
                : 'Não foi possível atualizar esta opção. Tente novamente.';
        }
    } finally {
        isTogglingOnlineMode.value = false;
    }
};

const openServerDeletion = async () => {
    if (!server.value) {
        return;
    }

    isSettingsOpen.value = false;
    await nextTick();
    deletionError.value = '';
    deletionTarget.value = {
        type: 'server',
        id: server.value.id,
        resourceLabel: 'servidor',
        resourceName: server.value.name,
        detail: `Minecraft ${server.value.version?.version ?? ''}`.trim(),
    };
};

const openAccessDeletion = (type, entry) => {
    if (!server.value) {
        return;
    }

    if (type === 'admins') {
        if (server.value.accessRole !== 'owner') {
            return;
        }

        deletionError.value = '';
        deletionTarget.value = {
            type,
            id: entry.id,
            resourceLabel: 'administrador',
            resourceName: entry.name,
            detail: `Servidor: ${server.value.name}`,
        };
        return;
    }

    if (server.value.status !== 'stopped') {
        return;
    }

    deletionError.value = '';
    deletionTarget.value = {
        type,
        id: entry.id,
        resourceLabel: type === 'operators' ? 'operator' : 'nickname da whitelist',
        resourceName: entry.nickname,
        detail: `Servidor: ${server.value.name}`,
    };
};

const closeDeletionModal = () => {
    if (!isDeleting.value) {
        deletionTarget.value = null;
        deletionError.value = '';
    }
};

const handleDelete = async () => {
    const target = deletionTarget.value;

    if (!target || isDeleting.value) {
        return;
    }

    isDeleting.value = true;
    deletionError.value = '';

    try {
        if (target.type === 'server') {
            await deleteMinecraftServer(props.serverId);
            deletionTarget.value = null;
            await router.push({ name: 'servers.index' });
            return;
        }

        if (target.type === 'admins') {
            await deleteMinecraftServerAdmin(props.serverId, target.id);
            await loadAdmins();
        } else if (target.type === 'operators') {
            await deleteOperatorNickname(props.serverId, target.id);
            await loadOperators();
        } else {
            await deleteWhitelistNickname(props.serverId, target.id);
            await loadWhitelist();
        }

        deletionTarget.value = null;
    } catch (error) {
        deletionError.value = errorMessage(
            error,
            'Não foi possível excluir o recurso.',
        );
    } finally {
        isDeleting.value = false;
    }
};

const openAdminModal = () => {
    if (server.value?.accessRole === 'owner') {
        isAdminModalOpen.value = true;
    }
};

const openNicknameModal = (target) => {
    nicknameError.value = '';
    nicknameTarget.value = target;
};

const closeNicknameModal = () => {
    if (!isAddingNickname.value) {
        nicknameTarget.value = null;
        nicknameError.value = '';
    }
};

const handleNicknameSubmit = async (nickname) => {
    if (!nicknameTarget.value || isAddingNickname.value) {
        return;
    }

    isAddingNickname.value = true;
    nicknameError.value = '';

    try {
        if (nicknameTarget.value === 'operators') {
            await addOperatorNickname(props.serverId, nickname);
            await loadOperators();
        } else {
            await addWhitelistNickname(props.serverId, nickname);
            await loadWhitelist();
        }

        nicknameTarget.value = null;
    } catch (error) {
        nicknameError.value = error.response?.status === 404
            ? 'Nickname não encontrado no Minecraft. Verifique se ele está correto e tente novamente.'
            : errorMessage(error, 'Não foi possível adicionar o nickname.');
    } finally {
        isAddingNickname.value = false;
    }
};

watch(
    () => props.serverId,
    loadDashboard,
    { immediate: true },
);
</script>
