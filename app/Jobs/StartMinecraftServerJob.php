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

class StartMinecraftServerJob implements ShouldQueue, ShouldBeEncrypted
{
    use Queueable;

    /**
     * Create a new job instance.
     */
    public function __construct(
        public int $serverId,
        public int $slotId,
        public string $operationId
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

            if (! $server || $server->status !== MinecraftServerStatus::Starting || $server->operation_id !== $this->operationId) {
                return null;
            }

            $slot = ExecutionSlot::query()->lockForUpdate()->find($this->slotId);

            if (! $slot || ! $slot->isAllocatedTo($server)) {
                return null;
            }

            return [$server, $slot];
        });
    }

    /**
     * Execute the job.
     */
    public function handle(ProvisioningService $provisioningService): void
    {   
        $context = $this->getCurrentContext();

        if (! $context) {
            return;
        }
        
        [$server, $slot] = $context;

        $provisioningService->updateExecutionSlotService($slot);
        $provisioningService->startMinecraftServer($server);
        MinecraftConsoleSyncRequested::dispatch($server->id);

        DB::transaction(function () {
            $server = MinecraftServer::query()->lockForUpdate()->find($this->serverId);

            if (! $server) {
                return;
            }

            if ($server->status !== MinecraftServerStatus::Starting || $server->operation_id !== $this->operationId) {
                return;
            }

            $slot = ExecutionSlot::query()->lockForUpdate()->find($this->slotId);

            if (! $slot || ! $slot->isAllocatedTo($server)) {
                return;
            }

            $server->fill([
                'last_error' => null
            ]);
            $server->updateStatus(MinecraftServerStatus::Running);
        });
    }

    public function failed(\Throwable $exception): void
    {
        DB::transaction(function () use ($exception){
            $server = MinecraftServer::query()->lockForUpdate()->find($this->serverId);

            if (! $server) {
                return;
            }

            if ($server->status !== MinecraftServerStatus::Starting || $server->operation_id !== $this->operationId) {
                return;
            }

            $slot = ExecutionSlot::query()->lockForUpdate()->find($this->slotId);

            if ($slot) {
                $slot->release($server);
            }

            $server->last_error = $exception->getMessage();
            $server->updateStatus(MinecraftServerStatus::Failed);

            MinecraftConsoleSyncRequested::dispatch($server->id);
        });
    }
}
