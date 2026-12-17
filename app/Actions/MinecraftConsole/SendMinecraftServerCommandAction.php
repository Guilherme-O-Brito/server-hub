<?php

namespace App\Actions\MinecraftConsole;

use App\enums\MinecraftServerStatus;
use App\Exceptions\MinecraftServerStateException;
use App\Jobs\SendMinecraftServerCommandJob;
use App\Models\MinecraftServer;

class SendMinecraftServerCommandAction {

    public function execute(MinecraftServer $server, string $command): void
    {   
        $server->refresh();
        if ($server->status !== MinecraftServerStatus::Running) {
            throw new MinecraftServerStateException(
                'Minecraft server is not running.'
            );
        }

        SendMinecraftServerCommandJob::dispatch($server->id, $command);
    }
}
