import { onBeforeUnmount, onMounted, watch } from 'vue';
import axios from 'axios';
import { route } from 'ziggy-js';

const minecraftGame = {
    key: 'minecraft',
    name: 'Minecraft',
    icon: '/imgs/icons/minecraft.png',
};

const gameForServerType = (serverType) => (
    serverType === minecraftGame.key || serverType?.endsWith('MinecraftServer')
        ? minecraftGame
        : { key: 'unknown', name: 'Não informado', icon: '' }
);

export const useExecutionSlotStatusUpdates = (executionSlots) => {
    const pendingUpdates = new Map();
    let refreshTimer = null;
    let isRefreshing = false;
    let active = true;

    const updateLoadedSlot = (slotId, update) => {
        const slot = executionSlots.value.find(
            (executionSlot) => String(executionSlot.id) === String(slotId),
        );

        if (!slot) {
            return false;
        }

        slot.status = update.status;

        if (Object.prototype.hasOwnProperty.call(update, 'server')) {
            if (!update.server) {
                slot.server = null;
                slot.serverName = null;
                slot.gameName = null;
            } else {
                const server = { ...slot.server };
                const game = Object.prototype.hasOwnProperty.call(update, 'server_type')
                    ? gameForServerType(update.server_type)
                    : server.game ?? gameForServerType(null);

                Object.assign(server, {
                    id: update.server.id ?? server.id ?? null,
                    name: update.server.server_name ?? update.server.name ?? server.name,
                    startedAt: Object.prototype.hasOwnProperty.call(update.server, 'started_at')
                        ? update.server.started_at : server.startedAt ?? null,
                    game,
                    owner: update.server.owner?.name ?? server.owner ?? 'Não informado',
                    status: server.status ?? 'stopped',
                    access: server.access ?? 'owner',
                    players: server.players ?? { online: 0, limit: 10 },
                    executionSlotId: server.executionSlotId ?? slot.id,
                });

                slot.server = server;
                slot.serverName = server.name;
                slot.gameName = game.name;
            }
        }

        return true;
    };

    const refreshStartingSlots = async () => {
        const waiting = executionSlots.value.filter((slot) => slot.status === 'allocated' && slot.server && !slot.server.startedAt);
        if (!waiting.length || isRefreshing) {
            return;
        }

        const snapshots = new Map(waiting.map((slot) => [String(slot.id), slot.server]));
        isRefreshing = true;
        try {
            const response = await axios.get(route('index.execution_slot'));
            if (!active || !Array.isArray(response.data)) {
                return;
            }

            response.data.forEach((updated) => {
                const slot = executionSlots.value.find((item) => String(item.id) === String(updated.id));
                if (slot && slot.status === 'allocated' && slot.server === snapshots.get(String(updated.id)) && updated.status === 'allocated' && updated.server?.started_at) {
                    slot.server.startedAt = updated.server.started_at;
                }
            });
        } catch {
            // The next refresh can recover a missing start time.
        } finally {
            isRefreshing = false;
        }
    };

    const handleStatusChanged = (update = {}) => {
        const { id, status } = update;

        if (id == null || typeof status !== 'string') {
            return;
        }

        if (!updateLoadedSlot(id, update)) {
            pendingUpdates.set(String(id), update);
        }
    };

    const handleSlotDeleted = ({ id } = {}) => {
        if (id == null) {
            return;
        }

        executionSlots.value = executionSlots.value.filter(
            (slot) => String(slot.id) !== String(id),
        );
        pendingUpdates.delete(String(id));
    };

    const stopWatchingSlots = watch(executionSlots, (slots) => {
        slots.forEach((slot) => {
            const slotId = String(slot.id);

            if (pendingUpdates.has(slotId)) {
                updateLoadedSlot(slot.id, pendingUpdates.get(slotId));
                pendingUpdates.delete(slotId);
            }
        });
    });

    onMounted(() => {
        refreshTimer = window.setInterval(refreshStartingSlots, 5000);
        window.Echo
            .private('execution-slots')
            .listen('.slot.status.changed', handleStatusChanged)
            .listen('.slot.deleted', handleSlotDeleted);
    });

    onBeforeUnmount(() => {
        active = false;
        window.clearInterval(refreshTimer);
        stopWatchingSlots();
        window.Echo.leave('execution-slots');
    });
};
