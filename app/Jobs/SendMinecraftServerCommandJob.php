<?php

namespace App\Jobs;

use App\enums\MinecraftServerStatus;
use App\Models\MinecraftServer;
use App\Services\Minecraft\MinecraftRconService;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use DB;

class SendMinecraftServerCommandJob implements ShouldQueue, ShouldBeEncrypted
{
    use Queueable;

    public int $tries = 1;

    public function __construct(
        public int $serverId,
        public string $command
    )
    {
    }

    public function handle(MinecraftRconService $minecraftRconService): void
    {
        DB::transaction(function () use ($minecraftRconService) {
            $server = MinecraftServer::query()->lockForUpdate()->find($this->serverId);

            if (! $server || $server->status !== MinecraftServerStatus::Running) {
                return;
            }

            $minecraftRconService->execute($server, $this->command);
        });
    }
}
