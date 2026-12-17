<?php

namespace Tests\Unit\Services\Minecraft;

use App\Models\MinecraftServer;
use App\Services\Kubernetes\KubernetesClient;
use App\Services\Kubernetes\MinecraftManifestBuilder;
use App\Services\Minecraft\MinecraftRconCredentialService;
use App\Services\RuntimeSecretService;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

class MinecraftRconCredentialServiceTest extends TestCase
{
    public function test_create_secret_generates_a_random_hex_password_and_caches_it(): void
    {
        $server = $this->server();
        $manifest = ['kind' => 'Secret'];
        $builder = $this->createMock(MinecraftManifestBuilder::class);
        $client = $this->createMock(KubernetesClient::class);
        $cache = $this->createMock(RuntimeSecretService::class);

        $builder->expects($this->once())
            ->method('rconSecret')
            ->with($server, $this->callback(fn (string $password): bool => preg_match('/\A[0-9a-f]{64}\z/', $password) === 1))
            ->willReturn($manifest);
        $client->expects($this->once())->method('createSecret')->with($manifest);
        $cache->expects($this->once())
            ->method('store')
            ->with('minecraft:42:password', $this->callback(fn (string $password): bool => preg_match('/\A[0-9a-f]{64}\z/', $password) === 1))
            ->willReturn(true);

        $this->service($builder, $cache, $client)->createRconSecret($server);
    }

    public function test_create_secret_deletes_and_recreates_when_kubernetes_reports_already_exists(): void
    {
        $server = $this->server();
        $manifest = ['kind' => 'Secret'];
        $calls = [];
        $builder = $this->createMock(MinecraftManifestBuilder::class);
        $client = $this->createMock(KubernetesClient::class);
        $cache = $this->createMock(RuntimeSecretService::class);
        $builder->expects($this->once())->method('rconSecret')->with($server, $this->isType('string'))->willReturn($manifest);
        $client->expects($this->exactly(2))
            ->method('createSecret')
            ->with($manifest)
            ->willReturnCallback(function () use (&$calls): array {
                $calls[] = 'create';
                if (count($calls) === 1) {
                    throw new RuntimeException(json_encode([
                        'reason' => 'AlreadyExists',
                        'code' => 409,
                    ], JSON_THROW_ON_ERROR));
                }

                return [];
            });
        $client->expects($this->once())
            ->method('deleteSecret')
            ->with('minecraft-42-rcon')
            ->willReturnCallback(function () use (&$calls): void {
                $calls[] = 'delete';
            });
        $cache->expects($this->once())->method('store')->with('minecraft:42:password', $this->isType('string'))->willReturn(true);

        $this->service($builder, $cache, $client)->createRconSecret($server);

        $this->assertSame(['create', 'delete', 'create'], $calls);
    }

    public function test_create_secret_propagates_non_conflict_kubernetes_errors_without_deleting(): void
    {
        $server = $this->server();
        $builder = $this->createMock(MinecraftManifestBuilder::class);
        $client = $this->createMock(KubernetesClient::class);
        $cache = $this->createMock(RuntimeSecretService::class);
        $builder->method('rconSecret')->willReturn(['kind' => 'Secret']);
        $client->expects($this->once())->method('createSecret')->willThrowException(new RuntimeException('forbidden'));
        $client->expects($this->never())->method('deleteSecret');
        $cache->expects($this->never())->method('store');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('forbidden');
        $this->service($builder, $cache, $client)->createRconSecret($server);
    }

    public function test_create_secret_propagates_a_failed_retry(): void
    {
        $server = $this->server();
        $builder = $this->createMock(MinecraftManifestBuilder::class);
        $client = $this->createMock(KubernetesClient::class);
        $cache = $this->createMock(RuntimeSecretService::class);
        $builder->method('rconSecret')->willReturn(['kind' => 'Secret']);
        $client->expects($this->exactly(2))
            ->method('createSecret')
            ->willReturnCallback(static function (): array {
                static $attempt = 0;
                $attempt++;
                if ($attempt === 1) {
                    throw new RuntimeException('{"reason":"AlreadyExists","code":409}');
                }
                throw new RuntimeException('retry failed');
            });
        $client->expects($this->once())->method('deleteSecret')->with('minecraft-42-rcon');
        $cache->expects($this->never())->method('store');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('retry failed');
        $this->service($builder, $cache, $client)->createRconSecret($server);
    }

    public function test_create_secret_logs_and_continues_when_cache_store_returns_false(): void
    {
        $server = $this->server();
        $builder = $this->createMock(MinecraftManifestBuilder::class);
        $client = $this->createMock(KubernetesClient::class);
        $cache = $this->createMock(RuntimeSecretService::class);
        $builder->method('rconSecret')->willReturn(['kind' => 'Secret']);
        $client->expects($this->once())->method('createSecret');
        $cache->expects($this->once())->method('store')->willReturn(false);
        Log::shouldReceive('warning')->once()->with('Failed to cache Minecraft RCON password.', ['minecraft_server_id' => 42]);

        $this->service($builder, $cache, $client)->createRconSecret($server);
    }

    public function test_create_secret_logs_and_continues_when_cache_store_throws(): void
    {
        $server = $this->server();
        $builder = $this->createMock(MinecraftManifestBuilder::class);
        $client = $this->createMock(KubernetesClient::class);
        $cache = $this->createMock(RuntimeSecretService::class);
        $builder->method('rconSecret')->willReturn(['kind' => 'Secret']);
        $client->expects($this->once())->method('createSecret');
        $cache->expects($this->once())->method('store')->willThrowException(new RuntimeException('redis unavailable'));
        Log::shouldReceive('warning')->once()->with('Failed to cache Minecraft RCON password.', [
            'minecraft_server_id' => 42,
            'exception' => RuntimeException::class,
        ]);

        $this->service($builder, $cache, $client)->createRconSecret($server);
    }

    public function test_read_secret_returns_cached_password_without_calling_kubernetes(): void
    {
        $server = $this->server();
        $client = $this->createMock(KubernetesClient::class);
        $cache = $this->createMock(RuntimeSecretService::class);
        $cache->expects($this->once())->method('get')->with('minecraft:42:password')->willReturn('cached-password');
        $cache->expects($this->never())->method('store');
        $client->expects($this->never())->method('getSecret');

        $password = $this->service($this->createMock(MinecraftManifestBuilder::class), $cache, $client)->readRconSecret($server);

        $this->assertSame('cached-password', $password);
    }

    public function test_read_secret_decodes_kubernetes_password_and_caches_it(): void
    {
        $server = $this->server();
        $client = $this->createMock(KubernetesClient::class);
        $cache = $this->createMock(RuntimeSecretService::class);
        $cache->expects($this->once())->method('get')->with('minecraft:42:password')->willReturn(null);
        $client->expects($this->once())->method('getSecret')->with('minecraft-42-rcon')
            ->willReturn(['data' => ['password' => base64_encode('plain-rcon-password')]]);
        $cache->expects($this->once())->method('store')->with('minecraft:42:password', 'plain-rcon-password')->willReturn(true);

        $password = $this->service($this->createMock(MinecraftManifestBuilder::class), $cache, $client)->readRconSecret($server);

        $this->assertSame('plain-rcon-password', $password);
    }

    public function test_read_secret_still_returns_password_when_cache_store_fails(): void
    {
        $server = $this->server();
        $client = $this->createMock(KubernetesClient::class);
        $cache = $this->createMock(RuntimeSecretService::class);
        $cache->method('get')->willReturn(null);
        $client->method('getSecret')->willReturn(['data' => ['password' => base64_encode('plain-rcon-password')]]);
        $cache->expects($this->once())->method('store')->willThrowException(new RuntimeException('redis unavailable'));
        Log::shouldReceive('warning')->once();

        $this->assertSame(
            'plain-rcon-password',
            $this->service($this->createMock(MinecraftManifestBuilder::class), $cache, $client)->readRconSecret($server)
        );
    }

    public function test_read_secret_throws_when_kubernetes_password_is_missing_or_invalid_base64(): void
    {
        $server = $this->server();
        $cache = $this->createMock(RuntimeSecretService::class);
        $client = $this->createMock(KubernetesClient::class);
        $cache->method('get')->willReturn(null);
        $client->expects($this->exactly(2))->method('getSecret')->willReturnOnConsecutiveCalls(
            ['data' => []],
            ['data' => ['password' => 'not-base64!']]
        );
        $cache->expects($this->never())->method('store');
        $service = $this->service($this->createMock(MinecraftManifestBuilder::class), $cache, $client);

        foreach ([1, 2] as $_) {
            try {
                $service->readRconSecret($server);
                $this->fail('Expected invalid Kubernetes password data to throw.');
            } catch (RuntimeException $exception) {
                $this->assertSame('Invalid RCON password secret.', $exception->getMessage());
            }
        }
    }

    public function test_delete_secret_removes_cache_and_kubernetes_secret(): void
    {
        $server = $this->server();
        $cache = $this->createMock(RuntimeSecretService::class);
        $client = $this->createMock(KubernetesClient::class);
        $cache->expects($this->once())->method('delete')->with('minecraft:42:password')->willReturn(true);
        $client->expects($this->once())->method('deleteSecret')->with('minecraft-42-rcon');

        $this->service($this->createMock(MinecraftManifestBuilder::class), $cache, $client)->deleteRconSecret($server);
    }

    private function service(
        MinecraftManifestBuilder $builder,
        RuntimeSecretService $cache,
        KubernetesClient $client
    ): MinecraftRconCredentialService {
        return new MinecraftRconCredentialService($builder, $cache, $client);
    }

    private function server(): MinecraftServer
    {
        $server = new MinecraftServer();
        $server->id = 42;

        return $server;
    }
}
