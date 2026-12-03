<?php

namespace App\Services\Minecraft;

use Amp\Cancellation;
use Amp\CompositeCancellation;
use Amp\TimeoutCancellation;
use Amp\Websocket\Client\WebsocketConnection;
use Amp\Websocket\Client\WebsocketHandshake;
use Amp\Websocket\WebsocketMessage;
use App\Models\MinecraftServer;
use InvalidArgumentException;
use RuntimeException;
use UnexpectedValueException;

use function Amp\Websocket\Client\connect;

class MinecraftConsoleService
{
    public function __construct(
        protected MinecraftRconCredentialService $minecraftRconCredentialService
    ) {}

    /**
     * Establishes an authenticated connection to the console.
     */
    public function connect(MinecraftServer $minecraftServer, ?Cancellation $cancellation = null): WebsocketConnection 
    {
        $host = "{$minecraftServer->getServiceName()}.games.svc.cluster.local";
        $password = $this->minecraftRconCredentialService->readRconSecret($minecraftServer);

        if (! preg_match(
            '/\A[!#$%&\'*+\-.^_`|~0-9A-Za-z]+\z/',
            $password
        )) {
            throw new InvalidArgumentException(
                'Password is not compatible with the WebSocket protocol.'
            );
        }

        $port = (int) config('minecraftconsole.console_port',);

        $timeout = new TimeoutCancellation(
            (float) config('minecraftconsole.connect_timeout')
        );

        $handshake = (new WebsocketHandshake(
            "ws://{$host}:{$port}/console"
        ))->withHeader(
            'Sec-WebSocket-Protocol',
            "mc-server-runner-ws-v1, {$password}"
        );

        return connect(
            $handshake,
            $cancellation !== null
                ? new CompositeCancellation(
                    $timeout,
                    $cancellation
                )
                : $timeout
        );
    }

    /**
     * Retrieves the initial console history.
     *
     * @return string[]
     */
    public function getHistory(MinecraftServer $minecraftServer): array 
    {
        $connection = $this->connect($minecraftServer);

        try {
            $timeout = new TimeoutCancellation(
                (float) config('minecraftconsole.history_timeout')
            );

            while (
                ($message = $connection->receive($timeout)) !== null
            ) {
                $payload = $this->decodeMessage(
                    $message,
                    $timeout
                );

                if ($payload['type'] !== 'logHistory') {
                    continue;
                }

                $lines = $payload['lines'] ?? null;

                if (! is_array($lines)) {
                    throw new UnexpectedValueException(
                        'Invalid console history.'
                    );
                }

                return array_values(
                    array_filter($lines, 'is_string')
                );
            }

            throw new RuntimeException(
                'Connection closed before the history was received.'
            );
        } finally {
            $this->disconnect($connection);
        }
    }

    /**
     * Continuously consumes console messages.
     *
     * Callback: function (string $type, string $data): void
     */
    public function listen(
        WebsocketConnection $connection,
        callable $onOutput,
        ?Cancellation $cancellation = null
    ): void {
        while (
            ($message = $connection->receive($cancellation)) !== null
        ) {
            $payload = $this->decodeMessage(
                $message,
                $cancellation
            );

            if (! in_array($payload['type'], ['stdout', 'stderr'], true)) {
                continue;
            }

            if (! is_string($payload['data'] ?? null)) {
                throw new UnexpectedValueException(
                    'Invalid console message.'
                );
            }

            $cancellation?->throwIfRequested();

            $onOutput(
                $payload['type'],
                $payload['data']
            );
        }
    }

    /**
     * Closes a WebSocket connection.
     */
    public function disconnect(WebsocketConnection $connection): void 
    {
        if (! $connection->isClosed()) {
            $connection->close();
        }
    }

    /**
     * Decodes and validates received messages.
     */
    private function decodeMessage(WebsocketMessage $message,?Cancellation $cancellation = null): array 
    {
        $payload = json_decode(
            $message->buffer($cancellation),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        if (
            ! is_array($payload) ||
            ! is_string($payload['type'] ?? null)
        ) {
            throw new UnexpectedValueException(
                'Invalid WebSocket message.'
            );
        }

        if ($payload['type'] === 'authFailure') {
            throw new RuntimeException(
                'WebSocket authentication rejected.'
            );
        }

        return $payload;
    }
}
