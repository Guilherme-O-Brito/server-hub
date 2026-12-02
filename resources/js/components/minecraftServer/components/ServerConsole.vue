<template>
    <section class="overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-sm">
        <header class="flex items-center justify-between gap-4 border-b border-gray-200 px-6 py-5">
            <div>
                <h2 class="text-lg font-bold text-gray-900">Console</h2>
                <p class="mt-1 text-sm text-gray-500">
                    Histórico local de comandos enviados. Respostas e logs em tempo real ainda não estão disponíveis.
                </p>
            </div>
        </header>

        <div class="bg-gray-900 p-5 font-mono text-sm text-gray-200">
            <div ref="consoleOutput" class="h-80 overflow-y-auto rounded-xl border border-gray-700 bg-gray-900 p-4" aria-live="polite" aria-label="Histórico de comandos">
                <div v-if="commandHistory.length" class="space-y-4">
                    <div v-for="(result, index) in commandHistory" :key="index" class="whitespace-pre-wrap break-words">
                        <p class="text-green-400">&gt; {{ result.command }}</p>
                        <p v-if="result.errorMessage" class="mt-1 text-red-300">{{ result.errorMessage }}</p>
                    </div>
                </div>
                <div v-else class="flex h-full items-center justify-center">
                    <div class="max-w-md px-6 text-center">
                        <svg class="mx-auto h-8 w-8 text-gray-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path
                                stroke-linecap="round"
                                stroke-linejoin="round"
                                stroke-width="1.7"
                                d="m8 9 3 3-3 3m5 0h3M5 4h14a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2Z"
                            />
                        </svg>
                        <p class="mt-3 font-sans text-sm text-gray-400">
                            {{ consoleMessage }}
                        </p>
                    </div>
                </div>
            </div>

            <form class="mt-4 flex gap-3" @submit.prevent="submitCommand">
                <div class="flex h-11 flex-1 items-center rounded-xl border border-gray-700 bg-gray-800 px-4">
                    <span class="mr-3 text-green-500" aria-hidden="true">&gt;</span>
                    <input
                        v-model="command"
                        type="text"
                        name="command"
                        autocomplete="off"
                        class="w-full bg-transparent text-sm text-gray-300 outline-none placeholder:text-gray-500 disabled:cursor-not-allowed"
                        :placeholder="commandPlaceholder"
                        :disabled="!isRunning || isSending"
                    />
                </div>
                <button
                    type="submit"
                    class="h-11 rounded-xl bg-purple-700 px-5 font-sans text-sm font-semibold text-white enabled:hover:bg-purple-800 disabled:cursor-not-allowed disabled:opacity-40"
                    :disabled="!isRunning || isSending || !command.trim()"
                >
                    {{ isSending ? 'Enviando…' : 'Enviar' }}
                </button>
            </form>
        </div>
    </section>
</template>

<script setup>
import { computed, nextTick, ref } from 'vue';
import { sendMinecraftServerCommand } from '../services/minecraftServerService';

const props = defineProps({
    serverId: {
        type: Number,
        required: true,
    },
    status: {
        type: String,
        default: null,
    },
});

const command = ref('');
const commandHistory = ref([]);
const isSending = ref(false);
const consoleOutput = ref(null);
const isRunning = computed(() => props.status === 'running');

const scrollConsoleToBottom = async () => {
    await nextTick();

    if (consoleOutput.value) {
        consoleOutput.value.scrollTop = consoleOutput.value.scrollHeight;
    }
};

const consoleMessage = computed(() => (
    props.status === 'running'
        ? 'Os comandos aceitos aparecerão aqui. Respostas e logs em tempo real ainda não estão disponíveis.'
        : 'O console fica disponível quando o servidor está em execução.'
));

const commandPlaceholder = computed(() => (
    isRunning.value
        ? 'Digite um comando Minecraft'
        : 'Servidor fora de execução'
));

const getErrorMessage = (error) => {
    const status = error.response?.status;
    const response = error.response?.data;
    const validationMessage = response?.errors?.command?.[0];

    if (status === 422) {
        return validationMessage ?? response?.message ?? 'O comando enviado é inválido.';
    }

    if (status === 401) {
        return 'Sua sessão expirou. Entre novamente para enviar comandos.';
    }

    if (status === 403) {
        return 'Você não tem permissão para enviar comandos neste servidor.';
    }

    if (status === 409) {
        return response?.message ?? 'O servidor precisa estar em execução para receber comandos.';
    }

    if (status === 429) {
        return 'Limite de comandos atingido. Aguarde um instante e tente novamente.';
    }

    if (status === 404) {
        return 'O servidor não foi encontrado.';
    }

    if (status === 503) {
        return 'Não foi possível enfileirar o comando agora. Tente novamente.';
    }

    return response?.message ?? 'Não foi possível enviar o comando.';
};

const submitCommand = async () => {
    const submittedCommand = command.value;

    if (!submittedCommand.trim() || !isRunning.value || isSending.value) {
        return;
    }

    isSending.value = true;

    try {
        const response = await sendMinecraftServerCommand(props.serverId, submittedCommand);

        if (response.status !== 202) {
            throw new Error('A resposta da requisição não confirmou o recebimento do comando.');
        }

        commandHistory.value.push({
            command: submittedCommand,
            errorMessage: null,
        });
        await scrollConsoleToBottom();
        command.value = '';
    } catch (error) {
        commandHistory.value.push({
            command: submittedCommand,
            errorMessage: getErrorMessage(error),
        });
        await scrollConsoleToBottom();
    } finally {
        isSending.value = false;
    }
};
</script>
