<?php

namespace App\Actions;

use App\enums\MinecraftServerStatus;
use App\Events\MinecraftConsoleSyncRequested;
use App\Exceptions\MinecraftServerStateException;
use App\Jobs\ReprovisionMinecraftServerJob;
use App\Models\MinecraftServer;
use DB;
use Illuminate\Support\Str;

class RecoverMinecraftServerAction
{
    public function execute(MinecraftServer $minecraftServer): void
    {
        DB::transaction(function () use ($minecraftServer) {
            $server = MinecraftServer::query()->lockForUpdate()->findOrFail($minecraftServer->id);

            if (in_array($server->status, [MinecraftServerStatus::Recovering, MinecraftServerStatus::Deleting], true)) {
                throw new MinecraftServerStateException('Minecraft server cannot be recovered while recovery or deletion is in progress.');
            }

            $previousStatus = $server->status?->value;
            $previousOperationId = $server->operation_id;
            $operationId = (string) Str::uuid();
            $server->operation_id = $operationId;
            $server->updateStatus(MinecraftServerStatus::Recovering);

            MinecraftConsoleSyncRequested::dispatch($server->id);

            DB::afterCommit(function () use ($server, $operationId, $previousStatus, $previousOperationId) {
                ReprovisionMinecraftServerJob::dispatch(
                    $server->id,
                    $operationId,
                    $previousStatus,
                    $previousOperationId,
                    now()->addSeconds(ReprovisionMinecraftServerJob::TIMEOUT_SECONDS)->timestamp
                );
            });
        });
    }
}
