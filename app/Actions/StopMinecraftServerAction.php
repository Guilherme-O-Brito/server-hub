<?php

namespace App\Actions;

use App\Events\MinecraftConsoleSyncRequested;
use App\Exceptions\MinecraftServerStateException;
use App\Jobs\StopMinecraftServerJob;
use App\enums\MinecraftServerStatus;
use App\Models\ExecutionSlot;
use App\Models\MinecraftServer;
use DB;
use Illuminate\Support\Str;

class StopMinecraftServerAction
{
    public function execute(MinecraftServer $minecraftServer)
    {
        DB::transaction(function () use ($minecraftServer){
            $server = MinecraftServer::query()->lockForUpdate()->findOrFail($minecraftServer->id);
            if ($server->status !== MinecraftServerStatus::Running) {
                throw new MinecraftServerStateException(
                    'Minecraft server is not running.'
                );
            }

            $slot = ExecutionSlot::query()
                ->where('server_type', $server->getMorphClass())
                ->where('server_id', $server->id)
                ->lockForUpdate()
                ->first();

            if (! $slot) {
                throw new MinecraftServerStateException(
                    'Minecraft server has no execution slot.'
                );
            }

            $operationId = (string) Str::uuid();

            $server->fill([
                'operation_id' => $operationId,
                'last_error' => null
            ]);
            $server->updateStatus(MinecraftServerStatus::Stopping);

            MinecraftConsoleSyncRequested::dispatch($server->id);

            DB::afterCommit(function () use ($server, $slot, $operationId){
                StopMinecraftServerJob::dispatch($server->id, $slot->id, $operationId);
            });

        });
    }
}