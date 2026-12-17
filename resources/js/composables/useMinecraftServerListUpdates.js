import { onBeforeUnmount, onMounted } from 'vue';
import axios from 'axios';
import { route } from 'ziggy-js';

export const useMinecraftServerListUpdates = (servers, userId) => {
    let channelName = null;
    const revisions = new Map();
    let active = true;

    const handleStatusChanged = ({ id, status } = {}) => {
        if (id == null || typeof status !== 'string') {
            return;
        }

        const server = servers.value.find(
            (item) => String(item.id) === String(id),
        );

        if (server) {
            server.status = status;
            const key = String(id);
            const revision = (revisions.get(key) ?? 0) + 1;
            revisions.set(key, revision);
            server.startedAt = null;

            if (status === 'running') {
                axios.get(route('get.minecraftServer', { minecraftServer: id }))
                    .then(({ data }) => {
                        if (active && revisions.get(key) === revision && servers.value.includes(server) && server.status === 'running') {
                            server.startedAt = data.started_at ?? null;
                        }
                    })
                    .catch(() => {});
            }
        }
    };

    const handleServerDeleted = ({ id } = {}) => {
        if (id == null) {
            return;
        }

        servers.value = servers.value.filter(
            (server) => String(server.id) !== String(id),
        );
    };

    onMounted(() => {
        if (userId == null) {
            return;
        }

        channelName = `users.${userId}.servers`;

        window.Echo
            .private(channelName)
            .listen('.server.status.changed', handleStatusChanged)
            .listen('.server.deleted', handleServerDeleted);
    });

    onBeforeUnmount(() => {
        active = false;
        if (channelName) {
            window.Echo.leave(channelName);
        }
    });
};
