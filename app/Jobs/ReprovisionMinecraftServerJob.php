<?php

namespace App\Jobs;

use App\enums\MinecraftServerStatus;
use App\Events\MinecraftConsoleSyncRequested;
use App\Events\MinecraftServerStatusChanged;
use App\Models\ExecutionSlot;
use App\Models\MinecraftServer;
use App\Services\Kubernetes\ProvisioningService;
use DB;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use RuntimeException;
use Throwable;

class ReprovisionMinecraftServerJob implements ShouldQueue, ShouldBeEncrypted
{
    use Queueable;

    public const POLL_INTERVAL_SECONDS = 3;
    public const TIMEOUT_SECONDS = 120;

    public function __construct(
        public int $serverId,
        public string $operationId,
        public ?string $previousStatus,
        public ?string $previousOperationId,
        public int $deadlineTimestamp,
        public bool $initialCheck = true
    ) {}

    public function middleware(): array
    {
        return [(new WithoutOverlapping("minecraft-server:{$this->serverId}"))->shared()];
    }

    public function handle(ProvisioningService $provisioningService): void
    {
        $server = MinecraftServer::find($this->serverId);

        if (! $server || $server->status !== MinecraftServerStatus::Recovering || $server->operation_id !== $this->operationId) {
            return;
        }

        if ($this->initialCheck && ! $provisioningService->minecraftPvcExists($server)) {
            $this->restorePreviousStatus();
            return;
        }

        if (now()->timestamp >= $this->deadlineTimestamp) {
            throw new RuntimeException('Timed out waiting for Minecraft infrastructure recovery.');
        }

        if (! $provisioningService->reprovisionMinecraftServer($server)) {
            self::dispatch($this->serverId, $this->operationId, $this->previousStatus, $this->previousOperationId, $this->deadlineTimestamp, false)
                ->delay(now()->addSeconds(self::POLL_INTERVAL_SECONDS));
            return;
        }

        DB::transaction(function () use ($provisioningService) {
            $server = MinecraftServer::query()->lockForUpdate()->find($this->serverId);

            if (! $server || $server->status !== MinecraftServerStatus::Recovering || $server->operation_id !== $this->operationId) {
                return;
            }

            $slot = ExecutionSlot::query()
                ->where('server_type', $server->getMorphClass())
                ->where('server_id', $server->id)
                ->lockForUpdate()
                ->first();

            if ($slot) {
                if (! $slot->isAllocatedTo($server)) {
                    throw new RuntimeException('Minecraft execution slot is not allocated to the server.');
                }

                $freeSlot = clone $slot;
                $freeSlot->server()->dissociate();
                $provisioningService->updateExecutionSlotService($freeSlot);
                $slot->release($server);
            }

            $server->fill(['last_error' => null, 'started_at' => null]);
            $server->updateStatus(MinecraftServerStatus::Stopped);
            MinecraftConsoleSyncRequested::dispatch($server->id);
        });
    }

    private function restorePreviousStatus(): void
    {
        DB::transaction(function () {
            $server = MinecraftServer::query()->lockForUpdate()->find($this->serverId);

            if (! $server || $server->status !== MinecraftServerStatus::Recovering || $server->operation_id !== $this->operationId) {
                return;
            }

            $server->operation_id = $this->previousOperationId;

            if ($this->previousStatus === null) {
                $server->status = null;
                $server->save();
                MinecraftServerStatusChanged::dispatch($server);
            } else {
                $server->updateStatus(MinecraftServerStatus::from($this->previousStatus));
            }

            MinecraftConsoleSyncRequested::dispatch($server->id);
        });
    }

    public function failed(Throwable $exception): void
    {
        DB::transaction(function () use ($exception) {
            $server = MinecraftServer::query()->lockForUpdate()->find($this->serverId);

            if (! $server || $server->status !== MinecraftServerStatus::Recovering || $server->operation_id !== $this->operationId) {
                return;
            }

            $server->last_error = $exception->getMessage();
            $server->updateStatus(MinecraftServerStatus::Failed);
            MinecraftConsoleSyncRequested::dispatch($server->id);
        });
    }
}
