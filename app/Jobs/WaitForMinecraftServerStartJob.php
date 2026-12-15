<?php

namespace App\Jobs;

use App\enums\MinecraftServerStatus;
use App\Events\MinecraftConsoleSyncRequested;
use App\Models\ExecutionSlot;
use App\Models\MinecraftServer;
use App\Services\Kubernetes\ProvisioningService;
use DB;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Carbon;
use Throwable;
use function Illuminate\Support\now;

class WaitForMinecraftServerStartJob implements ShouldQueue, ShouldBeEncrypted
{
    use Queueable;

    public const POLL_INTERVAL_SECONDS = 3;
    public const TIMEOUT_SECONDS = 120;

    public function __construct(
        public int $serverId,
        public int $slotId,
        public string $operationId,
        public int $deploymentGeneration,
        public int $deadlineTimestamp
    )
    {}

    public function middleware(): array
    {
        return [(new WithoutOverlapping("minecraft-server:{$this->serverId}"))->shared()];
    }

    private function getCurrentContext(): ?MinecraftServer
    {
        return DB::transaction(function () {
            $server = MinecraftServer::query()->lockForUpdate()->find($this->serverId);

            if (! $server || $server->status !== MinecraftServerStatus::Starting || $server->operation_id !== $this->operationId) {
                return null;
            }

            $slot = ExecutionSlot::query()->lockForUpdate()->find($this->slotId);

            return $slot && $slot->isAllocatedTo($server) ? $server : null;
        });
    }

    public function handle(ProvisioningService $provisioningService): void
    {
        $server = $this->getCurrentContext();

        if (! $server) {
            return;
        }

        if (! $provisioningService->isMinecraftServerStarted($server, $this->deploymentGeneration)) {
            if (now()->timestamp >= $this->deadlineTimestamp) {
                $this->markStartFailed('Timed out waiting for the Minecraft pod to become ready.');

                return;
            }

            self::dispatch(
                $this->serverId,
                $this->slotId,
                $this->operationId,
                $this->deploymentGeneration,
                $this->deadlineTimestamp
            )->delay(now()->addSeconds(self::POLL_INTERVAL_SECONDS));

            return;
        }

        DB::transaction(function () {
            $server = MinecraftServer::query()->lockForUpdate()->find($this->serverId);

            if (! $server || $server->status !== MinecraftServerStatus::Starting || $server->operation_id !== $this->operationId) {
                return;
            }

            $slot = ExecutionSlot::query()->lockForUpdate()->find($this->slotId);

            if (! $slot || ! $slot->isAllocatedTo($server)) {
                return;
            }

            $startedAt = now();

            $server->fill([
                'last_error' => null,
                'started_at' => $startedAt,
                'last_started_at' => $startedAt,
            ]);
            $server->updateStatus(MinecraftServerStatus::Running);

            MinecraftConsoleSyncRequested::dispatch($server->id);
        });
    }

    private function markStartFailed(string $message): void
    {
        DB::transaction(function () use ($message) {
            $server = MinecraftServer::query()->lockForUpdate()->find($this->serverId);

            if (! $server || $server->status !== MinecraftServerStatus::Starting || $server->operation_id !== $this->operationId) {
                return;
            }

            $server->last_error = $message;
            $server->updateStatus(MinecraftServerStatus::Failed);
            MinecraftConsoleSyncRequested::dispatch($server->id);
        });
    }

    public function failed(Throwable $exception): void
    {
        $this->markStartFailed($exception->getMessage());
    }
}
