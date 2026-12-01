<?php

namespace Tests\Unit\Services\Minecraft;

use App\Models\MinecraftServer;
use App\Services\Kubernetes\KubernetesClient;
use App\Services\Kubernetes\MinecraftManifestBuilder;
use App\Services\Minecraft\MinecraftRconCredentialService;
use RuntimeException;
use Tests\TestCase;

class MinecraftRconCredentialServiceTest extends TestCase
{
    public function test_create_secret_generates_a_random_hex_password_and_builds_the_secret(): void
    {
        $server = $this->server();
        $builder = $this->createMock(MinecraftManifestBuilder::class);
        $client = $this->createMock(KubernetesClient::class);
        $manifest = ['kind' => 'Secret'];

        $builder->expects($this->once())
            ->method('rconSecret')
            ->with(
                $server,
                $this->callback(fn (string $password) => preg_match('/\A[0-9a-f]{64}\z/', $password) === 1)
            )
            ->willReturn($manifest);
        $client->expects($this->once())
            ->method('createSecret')
            ->with($manifest);

        (new MinecraftRconCredentialService($builder, $client))->createRconSecret($server);
    }

    public function test_read_secret_decodes_the_password_returned_by_kubernetes(): void
    {
        $server = $this->server();
        $builder = $this->createMock(MinecraftManifestBuilder::class);
        $client = $this->createMock(KubernetesClient::class);
        $client->expects($this->once())
            ->method('getSecret')
            ->with('minecraft-42-rcon')
            ->willReturn(['data' => ['password' => base64_encode('plain-rcon-password')]]);

        $password = (new MinecraftRconCredentialService($builder, $client))->readRconSecret($server);

        $this->assertSame('plain-rcon-password', $password);
    }

    public function test_read_secret_throws_when_password_is_missing_or_not_valid_base64(): void
    {
        $server = $this->server();
        $builder = $this->createMock(MinecraftManifestBuilder::class);
        $client = $this->createMock(KubernetesClient::class);
        $client->expects($this->exactly(2))
            ->method('getSecret')
            ->with('minecraft-42-rcon')
            ->willReturnOnConsecutiveCalls(
                ['data' => []],
                ['data' => ['password' => 'not-base64!']]
            );
        $service = new MinecraftRconCredentialService($builder, $client);

        try {
            $service->readRconSecret($server);
            $this->fail('Expected an exception for a missing password.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Invalid RCON password secret.', $exception->getMessage());
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid RCON password secret.');

        $service->readRconSecret($server);
    }

    public function test_delete_secret_uses_the_server_specific_secret_name(): void
    {
        $server = $this->server();
        $builder = $this->createMock(MinecraftManifestBuilder::class);
        $client = $this->createMock(KubernetesClient::class);
        $client->expects($this->once())
            ->method('deleteSecret')
            ->with('minecraft-42-rcon');

        (new MinecraftRconCredentialService($builder, $client))->deleteRconSecret($server);
    }

    private function server(): MinecraftServer
    {
        $server = new MinecraftServer();
        $server->id = 42;

        return $server;
    }
}
