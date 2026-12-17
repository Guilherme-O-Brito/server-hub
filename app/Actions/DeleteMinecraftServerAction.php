<?php

namespace App\Actions;

use App\Events\MinecraftConsoleSyncRequested;
use App\Exceptions\MinecraftServerStateException;
use App\Jobs\DeleteMinecraftinfrastructureJob;
use App\enums\MinecraftServerStatus;
use App\Models\ExecutionSlot;
use App\Models\MinecraftServer;
use DB;
use Illuminate\Support\Str;

class DeleteMinecraftServerAction
{
    public function execute(MinecraftServer $minecraftServer)
    {   
        DB::transaction(function () use ($minecraftServer) {
            $server = MinecraftServer::query()->lockForUpdate()->findOrFail($minecraftServer->id);

            if (in_array($server->status, [MinecraftServerStatus::Deleting, MinecraftServerStatus::Recovering], true)) {
                throw new MinecraftServerStateException(
                    $server->status === MinecraftServerStatus::Recovering
                        ? 'Minecraft server recovery is in progress.'
                        : 'Minecraft server is already being deleted.'
                );
            }

            $operationId = (string) Str::uuid();

            $server->fill([
                'operation_id' => $operationId,
                'last_error' => null
            ]);
            $server->updateStatus(MinecraftServerStatus::Deleting);

            MinecraftConsoleSyncRequested::dispatch($server->id);

            DB::afterCommit(function () use ($server, $operationId) {
                DeleteMinecraftinfrastructureJob::dispatch($server->id, $operationId);
            });
        });
    }
}
