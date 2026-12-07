<?php

namespace App\Jobs;

use App\enums\MinecraftServerStatus;
use App\Events\MinecraftConsoleSyncRequested;
use App\Events\MinecraftServerDeleted;
use App\Models\ExecutionSlot;
use App\Models\MinecraftServer;
use App\Services\Kubernetes\ProvisioningService;
use DB;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

class DeleteMinecraftinfrastructureJob implements ShouldQueue, ShouldBeEncrypted
{
    use Queueable;

    /**
     * Create a new job instance.
     */
    public function __construct(public int $serverId, public string $operationId)
    {
        //
    }

    public function middleware(): array
    {
        return [
            (new WithoutOverlapping("minecraft-server:{$this->serverId}"))->shared(),
        ];
    }

    /**
     * Execute the job.
     */
    public function handle(ProvisioningService $provisioningService): void
    {
        $server = MinecraftServer::find($this->serverId);

        if (! $server || $server->status !== MinecraftServerStatus::Deleting || $server->operation_id !== $this->operationId) {
            return;
        }

        $provisioningService->deleteMinecraftServer($server);

        DB::transaction(function () {
            $server = MinecraftServer::query()->lockForUpdate()->find($this->serverId);

            if (! $server || $server->status !== MinecraftServerStatus::Deleting || $server->operation_id !== $this->operationId) {
                return;
            }

            $slot = ExecutionSlot::query()
                ->where('server_type', $server->getMorphClass())
                ->where('server_id', $server->id)
                ->first();

            if ($slot) {
                $slot->release($server);
            }
            $serverId = $server->id;
            $userIds = $server->admins()
                ->pluck('users.id')
                ->push($server->owner->id)
                ->unique()
                ->values()
                ->all();

            $server->delete();

            MinecraftConsoleSyncRequested::dispatch($serverId);
            MinecraftServerDeleted::dispatch($serverId, $userIds);
        });
    }

    public function failed(\Throwable $exception): void
    {
        
        DB::transaction(function () use ($exception) {
            $server = MinecraftServer::query()->lockForUpdate()->find($this->serverId);

            if (! $server || $server->status !== MinecraftServerStatus::Deleting || $server->operation_id !== $this->operationId) {
                return;
            }

            $server->last_error = $exception->getMessage();
            $server->updateStatus(MinecraftServerStatus::DeleteFailed);

            MinecraftConsoleSyncRequested::dispatch($server->id);
        });
    }
}
