<?php

namespace App\Services\Minecraft;

use App\Models\MinecraftServer;
use Illuminate\Support\Facades\Log;
use xPaw\SourceQuery\SourceQuery;
use Throwable;

class MinecraftRconService
{   
    public function __construct(protected MinecraftRconCredentialService $minecraftRconCredentialService)
    {}

    public function execute(MinecraftServer $minecraftServer, string $command): string
    {
        $client = new SourceQuery();
        $host = "{$minecraftServer->getServiceName()}.games.svc.cluster.local";
        $port = (int) config('minecraftconsole.rcon_port');
        $password = $this->minecraftRconCredentialService->readRconSecret($minecraftServer);

        try {
            $client->Connect($host, $port, 3);
            $client->SetRconPassword($password);

            return $client->Rcon($command);
        } catch (Throwable $exception) {
            Log::error('Minecraft RCON command failed.', [
                'minecraft_server_id' => $minecraftServer->id,
                'exception' => $exception->getMessage(),
            ]);

            throw $exception;
        } finally {
            $client->Disconnect();
        }
    }
}
