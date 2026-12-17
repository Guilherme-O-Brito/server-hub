<?php

namespace Tests\Feature\Servers\Minecraft\Console;

use App\Models\MinecraftServer;
use App\Models\User;
use App\enums\MinecraftServerStatus;
use App\Services\Minecraft\MinecraftConsoleService;
use App\Services\Minecraft\MinecraftRconCredentialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class GetMinecraftServerConsoleHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_get_console_history(): void
    {
        $owner = User::factory()->create();
        $server = MinecraftServer::factory()->for($owner, 'owner')->create(['status' => MinecraftServerStatus::Running]);
        $this->mockHistoryDependencies($server, ['[Server] Ready', '[Server] 2 players online.']);

        $this->actingAs($owner)
            ->getJson("/servers/minecraft/{$server->id}/console/history")
            ->assertOk()
            ->assertExactJson(['[Server] Ready', '[Server] 2 players online.']);
    }

    public function test_empty_console_history_returns_an_empty_json_array(): void
    {
        $owner = User::factory()->create();
        $server = MinecraftServer::factory()->for($owner, 'owner')->create(['status' => MinecraftServerStatus::Running]);
        $this->mockHistoryDependencies($server, []);

        $this->actingAs($owner)
            ->getJson("/servers/minecraft/{$server->id}/console/history")
            ->assertOk()
            ->assertExactJson([]);
    }

    public function test_guest_cannot_get_console_history(): void
    {
        $owner = User::factory()->create();
        $server = MinecraftServer::factory()->for($owner, 'owner')->create();

        $this->getJson("/servers/minecraft/{$server->id}/console/history")
            ->assertUnauthorized();
    }

    public function test_non_running_server_cannot_get_console_history(): void
    {
        $owner = User::factory()->create();
        $server = MinecraftServer::factory()->for($owner, 'owner')->create(['status' => MinecraftServerStatus::Stopped]);
        $console = $this->createMock(MinecraftConsoleService::class);
        $console->expects($this->never())->method('getHistory');
        $credentials = $this->createMock(MinecraftRconCredentialService::class);
        $credentials->expects($this->never())->method('readRconSecret');
        $this->app->instance(MinecraftConsoleService::class, $console);
        $this->app->instance(MinecraftRconCredentialService::class, $credentials);

        $this->actingAs($owner)
            ->getJson("/servers/minecraft/{$server->id}/console/history")
            ->assertStatus(409)
            ->assertExactJson(['message' => 'Minecraft server is not running.']);
    }

    public function test_starting_server_cannot_get_console_history(): void
    {
        $owner = User::factory()->create();
        $server = MinecraftServer::factory()->for($owner, 'owner')->create(['status' => MinecraftServerStatus::Starting]);
        $console = $this->createMock(MinecraftConsoleService::class);
        $console->expects($this->never())->method('getHistory');
        $credentials = $this->createMock(MinecraftRconCredentialService::class);
        $credentials->expects($this->never())->method('readRconSecret');
        $this->app->instance(MinecraftConsoleService::class, $console);
        $this->app->instance(MinecraftRconCredentialService::class, $credentials);

        $this->actingAs($owner)
            ->getJson("/servers/minecraft/{$server->id}/console/history")
            ->assertStatus(409)
            ->assertExactJson(['message' => 'Minecraft server is not running.']);
    }

    public function test_user_without_console_permission_cannot_get_console_history(): void
    {
        $owner = User::factory()->create();
        $user = User::factory()->create();
        $server = MinecraftServer::factory()->for($owner, 'owner')->create(['status' => MinecraftServerStatus::Running]);
        $console = $this->createMock(MinecraftConsoleService::class);
        $console->expects($this->never())->method('getHistory');
        $credentials = $this->createMock(MinecraftRconCredentialService::class);
        $credentials->expects($this->never())->method('readRconSecret');
        $this->app->instance(MinecraftConsoleService::class, $console);
        $this->app->instance(MinecraftRconCredentialService::class, $credentials);

        $this->actingAs($user)
            ->getJson("/servers/minecraft/{$server->id}/console/history")
            ->assertForbidden();
    }

    public function test_console_history_failure_returns_service_unavailable(): void
    {
        $owner = User::factory()->create();
        $server = MinecraftServer::factory()->for($owner, 'owner')->create(['status' => MinecraftServerStatus::Running]);
        $console = $this->createMock(MinecraftConsoleService::class);
        $console->expects($this->once())
            ->method('getHistory')
            ->with("{$server->getServiceName()}.games.svc.cluster.local", 'rcon-password')
            ->willThrowException(new RuntimeException('Console unavailable'));
        $credentials = $this->createMock(MinecraftRconCredentialService::class);
        $credentials->expects($this->once())
            ->method('readRconSecret')
            ->with($this->callback(fn (MinecraftServer $boundServer): bool => $boundServer->is($server)))
            ->willReturn('rcon-password');
        $this->app->instance(MinecraftConsoleService::class, $console);
        $this->app->instance(MinecraftRconCredentialService::class, $credentials);

        $this->actingAs($owner)
            ->getJson("/servers/minecraft/{$server->id}/console/history")
            ->assertServiceUnavailable();
    }

    public function test_unknown_server_returns_not_found(): void
    {
        $owner = User::factory()->create();

        $this->actingAs($owner)
            ->getJson('/servers/minecraft/999999/console/history')
            ->assertNotFound();
    }

    /** @param string[] $history */
    private function mockHistoryDependencies(MinecraftServer $server, array $history): void
    {
        $console = $this->createMock(MinecraftConsoleService::class);
        $console->expects($this->once())
            ->method('getHistory')
            ->with("{$server->getServiceName()}.games.svc.cluster.local", 'rcon-password')
            ->willReturn($history);
        $credentials = $this->createMock(MinecraftRconCredentialService::class);
        $credentials->expects($this->once())
            ->method('readRconSecret')
            ->with($this->callback(fn (MinecraftServer $boundServer): bool => $boundServer->is($server)))
            ->willReturn('rcon-password');

        $this->app->instance(MinecraftConsoleService::class, $console);
        $this->app->instance(MinecraftRconCredentialService::class, $credentials);
    }
}
