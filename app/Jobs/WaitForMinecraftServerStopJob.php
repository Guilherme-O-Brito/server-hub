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
use Throwable;

class WaitForMinecraftServerStopJob implements ShouldQueue, ShouldBeEncrypted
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
        return [
            (new WithoutOverlapping("minecraft-server:{$this->serverId}"))->shared(),
        ];
    }

    private function getCurrentContext(): ?array
    {
        return DB::transaction(function () {
            $server = MinecraftServer::query()->lockForUpdate()->find($this->serverId);

            if (! $server || $server->status !== MinecraftServerStatus::Stopping || $server->operation_id !== $this->operationId) {
                return null;
            }

            $slot = ExecutionSlot::query()->lockForUpdate()->find($this->slotId);

            if (! $slot || ! $slot->isAllocatedTo($server)) {
                return null;
            }

            return [$server];
        });
    }

    public function handle(ProvisioningService $provisioningService): void
    {
        $context = $this->getCurrentContext();

        if (! $context) {
            return;
        }

        [$server] = $context;

        if (! $provisioningService->isMinecraftServerStopped($server, $this->deploymentGeneration)) {
            if (now()->timestamp >= $this->deadlineTimestamp) {
                $this->markStopFailed('Timed out waiting for the Minecraft pod to terminate.');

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

        $provisioningService->deleteMinecraftRconSecret($server);

        DB::transaction(function () use ($provisioningService){
            $server = MinecraftServer::query()->lockForUpdate()->find($this->serverId);

            if (! $server || $server->status !== MinecraftServerStatus::Stopping || $server->operation_id !== $this->operationId) {
                return;
            }

            $slot = ExecutionSlot::query()->lockForUpdate()->find($this->slotId);

            if (! $slot || ! $slot->isAllocatedTo($server)) {
                return;
            }

            $slot->release($server);
            $server->fill([
                'last_error' => null,
                'started_at' => null
            ]);
            $server->updateStatus(MinecraftServerStatus::Stopped);
            
            MinecraftConsoleSyncRequested::dispatch($server->id);

            DB::afterCommit(function () use ($provisioningService, $slot) {
                $provisioningService->updateExecutionSlotService($slot);
            });
        });
    }

    private function markStopFailed(string $message): void
    {
        DB::transaction(function () use ($message) {
            $server = MinecraftServer::query()->lockForUpdate()->find($this->serverId);

            if (! $server || $server->status !== MinecraftServerStatus::Stopping || $server->operation_id !== $this->operationId) {
                return;
            }

            $server->last_error = $message;
            $server->updateStatus(MinecraftServerStatus::Failed);
            MinecraftConsoleSyncRequested::dispatch($server->id);
        });
    }

    public function failed(Throwable $exception): void
    {
        $this->markStopFailed($exception->getMessage());
    }
}
