<?php

namespace App\Services\Minecraft;

use Exception;
use League\Config\Exception\InvalidConfigurationException;
use xPaw\SourceQuery\SourceQuery;

class MinecraftRconService
{
    public function execute(string $host, string $command): string
    {
        $client = new SourceQuery();
        $port = (int) config('minecraftconsole.rcon_port');
        $password = config('minecraftconsole.password');

        try {
            $client->Connect($host, $port, 3);
            $client->SetRconPassword($password);

            return $client->Rcon($command);
        } finally {
            $client->Disconnect();
        }
    }
}
