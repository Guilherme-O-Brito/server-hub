<?php

namespace App\Actions;

use App\enums\MinecraftServerStatus;
use App\Exceptions\MinecraftServerStateException;
use App\Jobs\UpdateMinecraftInfrastructureJob;
use App\Models\MinecraftServer;
use DB;
use Illuminate\Support\Str;

class ToggleMinecraftServerOnlineModeAction
{
    public function execute(MinecraftServer $minecraftServer): void
    {
        DB::transaction(function () use ($minecraftServer) {
            $server = MinecraftServer::query()->lockForUpdate()->findOrFail($minecraftServer->id);

            if ($server->status !== MinecraftServerStatus::Stopped) {
                throw new MinecraftServerStateException('Minecraft server is not stopped.');
            }

            $operationId = (string) Str::uuid();
            $server->fill([
                'online_mode' => ! $server->online_mode,
                'operation_id' => $operationId,
                'last_error' => null,
            ]);
            $server->updateStatus(MinecraftServerStatus::Provisioning);

            DB::afterCommit(function () use ($server, $operationId) {
                UpdateMinecraftInfrastructureJob::dispatch($server->id, $operationId);
            });
        });
    }
}
