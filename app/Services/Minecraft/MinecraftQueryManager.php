<?php

namespace App\Services\Minecraft;

use Amp\CancelledException;
use Amp\DeferredCancellation;
use App\Events\MinecraftPlayersUpdated;
use Illuminate\Support\Facades\Log;
use Exception;
use Throwable;

use function Amp\async;
use function Amp\delay;

class MinecraftQueryManager
{
    /**
     * @var array<int, DeferredCancellation>
     */
    private array $monitors = [];

    public function __construct(
        private readonly MinecraftQueryService $queryService,
        private readonly MinecraftPlayersCache $playersCache,
        private readonly float $interval = 5.0,
        private readonly float $timeout = 2.0
    ) {}

    public function start(int $serverId, string $host, int $port = 25565): void 
    {
        if ($this->isMonitoring($serverId)) {
            return;
        }

        $controller = new DeferredCancellation();

        $this->monitors[$serverId] = $controller;

        async(function () use ($serverId, $host, $port, $controller): void 
        {
            try {
                $this->monitor(
                    $serverId,
                    $host,
                    $port,
                    $controller
                );
            } catch (CancelledException $exception) {
                if (!$controller->getCancellation()->isRequested()) {
                    report($exception);
                }
            } catch (Throwable $exception) {
                report($exception);
            } finally {
                if ($this->isCurrent($serverId, $controller)) {
                    unset($this->monitors[$serverId]);
                }
            }
        })->ignore();
    }

    private function monitor(int $serverId, string $host, int $port, DeferredCancellation $controller): void 
    {
        $cancellation = $controller->getCancellation();

        $broadcastPending = true;

        while ($this->isCurrent($serverId, $controller)) {
            $cancellation->throwIfRequested();

            $result = null;

            // Minecraft inquiry.
            try {
                $result = $this->queryService->query(
                    host: $host,
                    port: $port,
                    timeout: $this->timeout,
                    cancellation: $cancellation
                );
            } catch (Exception $exception) {
                $cancellation->throwIfRequested();

                Log::debug('Minecraft query failed.', [
                    'server_id' => $serverId,
                    'exception' => $exception->getMessage(),
                ]);
            }

            // Prevents an old execution from updating the cache.
            if (!$this->isCurrent($serverId, $controller)) {
                return;
            }

            $cancellation->throwIfRequested();

            // Updates the cache.
            try {
                $changed = $result !== null
                    ? $this->playersCache->update($serverId, $result)
                    : $this->playersCache->markUnavailable($serverId);

                $broadcastPending = $broadcastPending || $changed;
            } catch (Exception $exception) {
                $broadcastPending = true;

                Log::warning('Minecraft players cache update failed.', [
                    'server_id' => $serverId,
                    'exception' => $exception->getMessage(),
                ]);

                delay(
                    $this->interval,
                    cancellation: $cancellation
                );

                continue;
            }

            // State publication.
            if ($broadcastPending) {
                $broadcastPending = !$this->broadcast($serverId);
            }

            delay(
                $this->interval,
                cancellation: $cancellation
            );
        }
    }

    public function stop(int $serverId, bool $broadcast = true): void 
    {
        $controller = $this->monitors[$serverId] ?? null;

        // Immediately invalidate the current execution.
        unset($this->monitors[$serverId]);

        $controller?->cancel();

        try {
            $this->playersCache->forget($serverId);
        } catch (Exception $exception) {
            Log::warning('Minecraft players cache removal failed.', [
                'server_id' => $serverId,
                'exception' => $exception->getMessage(),
            ]);

            return;
        }

        if ($broadcast) {
            $this->broadcast($serverId);
        }
    }

    public function stopAll(bool $broadcast = false): void
    {
        foreach ($this->getMonitoredServerIds() as $serverId) {
            $this->stop($serverId, $broadcast);
        }
    }

    public function isMonitoring(int $serverId): bool
    {
        return isset($this->monitors[$serverId]);
    }

    /**
     * @return list<int>
     */
    public function getMonitoredServerIds(): array
    {
        return array_keys($this->monitors);
    }

    private function isCurrent(int $serverId, DeferredCancellation $controller): bool 
    {
        return ($this->monitors[$serverId] ?? null) === $controller;
    }

    private function broadcast(int $serverId): bool
    {
        try {
            MinecraftPlayersUpdated::dispatch(
                $serverId,
                $this->playersCache->get($serverId)
            );

            return true;
        } catch (Exception $exception) {
            Log::warning('Minecraft players broadcast failed.', [
                'server_id' => $serverId,
                'exception' => $exception->getMessage(),
            ]);

            return false;
        }
    }
}