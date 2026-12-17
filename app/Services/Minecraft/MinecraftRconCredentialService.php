<?php

namespace App\Services\Minecraft;

use App\Models\MinecraftServer;
use App\Services\Kubernetes\KubernetesClient;
use App\Services\Kubernetes\MinecraftManifestBuilder;
use App\Services\RuntimeSecretService;
use Illuminate\Support\Facades\Log;
use Throwable;

class MinecraftRconCredentialService
{
    public function __construct(protected MinecraftManifestBuilder $minecraftBuilder, protected RuntimeSecretService $secretService, protected KubernetesClient $client)
    {}

    public function createRconSecret(MinecraftServer $server): void
    {   
        $password = bin2hex(random_bytes(32));
        $manifest = $this->minecraftBuilder->rconSecret($server, $password);

        try {
            $this->client->createSecret($manifest);
        } catch (\RuntimeException $exception) {
            if (! $this->isAlreadyExistingSecretError($exception)) {
                throw $exception;
            }

            $this->client->deleteSecret($server->getRconSecretName());
            $this->client->createSecret($manifest);
        }
    
        $this->storePassword($server, $password);
    }

    public function readRconSecret(MinecraftServer $server): string
    {

        $password = $this->secretService->get($this->key($server));

        if ($password !== null) {
            return $password;
        }

        $response = $this->client->getSecret($server->getRconSecretName());

        $password = $response['data']['password'] ?? null;
        if (! is_string($password) || ($decoded = base64_decode($password, true)) === false) {
            throw new \RuntimeException('Invalid RCON password secret.');
        }

        $this->storePassword($server, $decoded);

        return $decoded;
    }

    public function deleteRconSecret(MinecraftServer $server): void
    {
        $this->secretService->delete($this->key($server));
        $this->client->deleteSecret($server->getRconSecretName());
    }

    private function key(MinecraftServer $server): string
    {
        return "minecraft:{$server->id}:password";
    }

    private function isAlreadyExistingSecretError(\RuntimeException $exception): bool
    {
        $error = json_decode($exception->getMessage(), true);

        return is_array($error)
            && ($error['reason'] ?? null) === 'AlreadyExists'
            && (int) ($error['code'] ?? 0) === 409;
    }

    private function storePassword(MinecraftServer $server, string $password): void
    {
        try {
            if ($this->secretService->store($this->key($server), $password)) {
                return;
            }
        } catch (Throwable $exception) {
            Log::warning('Failed to cache Minecraft RCON password.', [
                'minecraft_server_id' => $server->id,
                'exception' => $exception::class,
            ]);

            return;
        }

        Log::warning('Failed to cache Minecraft RCON password.', [
            'minecraft_server_id' => $server->id,
        ]);
    }
}
