<?php

namespace App\Services\Minecraft;

use App\Models\MinecraftServer;
use App\Services\Kubernetes\KubernetesClient;
use App\Services\Kubernetes\MinecraftManifestBuilder;

class MinecraftRconCredentialService
{
    public function __construct(protected MinecraftManifestBuilder $minecraftBuilder, protected KubernetesClient $client)
    {}

    public function createRconSecret(MinecraftServer $server): void
    {   
        $password = bin2hex(random_bytes(32));
        
        $this->client->createSecret($this->minecraftBuilder->rconSecret($server, $password));
    }

    public function readRconSecret(MinecraftServer $server): string
    {
        $response = $this->client->getSecret($server->getRconSecretName());

        $password = $response['data']['password'] ?? null;

        if (! is_string($password) || ($decoded = base64_decode($password, true)) === false) {
            throw new \RuntimeException('Invalid RCON password secret.');
        }

        return $decoded;

    }

    public function deleteRconSecret(MinecraftServer $server): void
    {
        $this->client->deleteSecret($server->getRconSecretName());
    }
}