<?php

namespace App\Services\Minecraft;

use App\Models\MinecraftServer;
use Exception;
use League\Config\Exception\InvalidConfigurationException;
use xPaw\SourceQuery\SourceQuery;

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
        } finally {
            $client->Disconnect();
        }
    }
}
