<?php

namespace App\Services\Minecraft;

use App\enums\MinecraftServerStatus;
use App\Events\MinecraftConsoleOutput;
use App\Models\MinecraftServer;
use Amp\CancelledException;
use Amp\DeferredCancellation;
use Amp\Future;
use BackedEnum;
use Illuminate\Support\Facades\Log;
use LogicException;
use Throwable;

use function Amp\async;
use function Amp\delay;
use function Amp\Future\awaitAll;

class MinecraftConsoleConnectionManager
{
    private const ACTIVE_STATUSES = [
        MinecraftServerStatus::Starting,
        MinecraftServerStatus::Running,
    ];

    /**
     * @var array<int, array{
     *     cancellation: DeferredCancellation,
     *     future: Future,
     *     password: string|null,
     *     restart: bool
     * }>
     */
    private array $sessions = [];

    private bool $shuttingDown = false;

    public function __construct(
        private MinecraftConsoleService $console,
        private MinecraftRconCredentialService $minecraftRconCredentialService
    ) {}

    /**
     * Synchronizes a server according to its current state.
     */
    public function sync(int $serverId): void
    {
        $server = MinecraftServer::find($serverId);

        if ($this->shouldConnect($server)) {
            $this->connect($serverId);
        } else {
            $this->disconnect($serverId);
        }
    }

    /**
     * Synchronizes all active servers.
     */
    public function syncAll(): void
    {
        $activeIds = MinecraftServer::query()
            ->whereIn('status', self::ACTIVE_STATUSES)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        foreach ($activeIds as $serverId) {
            $this->connect($serverId);
        }

        foreach (array_keys($this->sessions) as $serverId) {
            if (!in_array($serverId, $activeIds, true)) {
                $this->disconnect($serverId);
            }
        }
    }

    /**
     * Starts an asynchronous monitoring task.
     */
    private function connect(int $serverId): void
    {
        if ($this->shuttingDown) {
            return;
        }

        if (isset($this->sessions[$serverId])) {
            // If the previous session is shutting down,
            // request its recreation after it ends.
            if ($this->sessions[$serverId]['cancellation']->isCancelled()) {
                $this->sessions[$serverId]['restart'] = true;
            }

            return;
        }

        $controller = new DeferredCancellation();

        $future = async(function () use (
            $serverId,
            $controller
        ): void {
            try {
                $this->monitor($serverId, $controller);
            } catch (CancelledException) {
                // Shutdown requested.
            } catch (Throwable $e) {
                Log::error('Minecraft console task failed.', [
                    'server_id' => $serverId,
                    'exception' => $e::class,
                ]);
            } finally {
                $restart = $this->sessions[$serverId]['restart']
                    ?? false;

                unset($this->sessions[$serverId]);

                if ($restart && !$this->shuttingDown) {
                    $this->connect($serverId);
                }
            }
        });

        $this->sessions[$serverId] = [
            'cancellation' => $controller,
            'future' => $future,
            'password' => null,
            'restart' => false,
        ];

        $future->ignore();
    }

    /**
     * Requests that a session be stopped.
     */
    private function disconnect(int $serverId): void
    {
        if (!isset($this->sessions[$serverId])) {
            return;
        }

        $this->sessions[$serverId]['restart'] = false;

        $this->sessions[$serverId]['cancellation']->cancel();
    }

    /**
     * Maintains the WebSocket connection and reconnects when needed.
     */
    private function monitor(int $serverId, DeferredCancellation $controller): void 
    {
        $cancellation = $controller->getCancellation();

        $initialDelay = (float) config('minecraftconsole.reconnect_initial_delay');

        $maxDelay = (float) config('minecraftconsole.reconnect_max_delay');

        $retryDelay = $initialDelay;

        while (!$cancellation->isRequested()) {
            $connection = null;
            $connectedAt = null;

            try {
                $cancellation->throwIfRequested();

                $server = MinecraftServer::find($serverId);

                if (!$this->shouldConnect($server)) {
                    return;
                }

                $host = "{$server->getServiceName()}.games.svc.cluster.local";
                $password = $this->sessions[$serverId]['password'] ??= $this->minecraftRconCredentialService->readRconSecret($server);

                $cancellation->throwIfRequested();

                $connection = $this->console->connect(
                    $host,
                    $password,
                    $cancellation
                );

                $cancellation->throwIfRequested();

                $connectedAt = hrtime(true);

                Log::info('Connected to Minecraft console.', [
                    'server_id' => $serverId,
                ]);

                $this->console->listen(
                    $connection,
                    function (string $type, string $data) use ($serverId, $cancellation): void {
                        $cancellation->throwIfRequested();

                        $this->handleOutput(
                            $serverId,
                            $type,
                            $data
                        );
                    },
                    $cancellation
                );
            } catch (Throwable $e) {
                if ($cancellation->isRequested()) {
                    return;
                }

                Log::warning('Minecraft console error.', [
                    'server_id' => $serverId,
                    'exception' => $e::class,
                    'retry_delay' => $retryDelay,
                ]);
            } finally {
                if ($connection !== null) {
                    try {
                        $this->console->disconnect($connection);
                    } catch (Throwable $e) {
                        Log::warning('Failed to close Minecraft console connection.', [
                            'server_id' => $serverId,
                            'exception' => $e::class,
                        ]);
                    }
                }
            }

            $cancellation->throwIfRequested();

            // Reset the backoff after 30 seconds
            // of a stable connection.
            if ($connectedAt !== null && (hrtime(true) - $connectedAt) / 1e9 >= 30) {
                $retryDelay = $initialDelay;
            }

            delay(
                $retryDelay,
                cancellation: $cancellation
            );

            $retryDelay = min(
                $retryDelay * 2,
                $maxDelay
            );
        }
    }

    /**
     * Checks whether the server should be connected.
     */
    private function shouldConnect(?MinecraftServer $server): bool 
    {
        if ($server === null) {
            return false;
        }

        $status = $server->status;

        return in_array(
            $status,
            self::ACTIVE_STATUSES,
            true
        );
    }

    /**
     * Processes received messages.
     */
    private function handleOutput(int $serverId, string $type, string $data): void 
    {
        try {
            MinecraftConsoleOutput::dispatch($serverId, $type, $data);
        } catch (Throwable $e) {
            Log::warning(
                'Failed to transmit Minecraft console log',
                [
                    'server_id' => $serverId,
                    'exception' => $e::class
                ]    
            );
        }
    }

    /**
     * Shuts down all manager sessions.
     */
    public function shutdown(): void
    {
        $this->shuttingDown = true;

        $futures = [];

        foreach ($this->sessions as $serverId => $session) {
            $futures[$serverId] = $session['future'];

            $this->disconnect($serverId);
        }

        [$errors] = awaitAll($futures);

        foreach ($errors as $serverId => $error) {
            Log::warning('Failed to shut down session.', [
                'server_id' => $serverId,
                'exception' => $error::class,
            ]);
        }
    }
}
