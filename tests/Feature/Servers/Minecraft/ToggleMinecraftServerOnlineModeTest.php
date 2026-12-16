<?php

namespace Tests\Feature\Servers\Minecraft;

use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Events\MinecraftServerUpdated;
use App\enums\MinecraftServerStatus;
use App\Jobs\UpdateMinecraftInfrastructureJob;
use App\Models\MinecraftServer;
use App\Models\User;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ToggleMinecraftServerOnlineModeTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('onlineModeValues')]
    public function test_owner_can_toggle_online_mode(bool $initial, bool $expected): void
    {
        Queue::fake();
        $owner = User::factory()->create();
        $server = MinecraftServer::factory()->for($owner, 'owner')->create(['online_mode' => $initial]);
        $otherServer = MinecraftServer::factory()->for($owner, 'owner')->create(['online_mode' => $initial]);
        Event::fake([MinecraftServerUpdated::class]);

        $this->actingAs($owner)->post("/servers/minecraft/{$server->id}/online-mode/toggle")
            ->assertOk()->assertJson(['message' => 'Minecraft server online mode toggled.']);

        $this->assertSame($expected, $server->refresh()->online_mode);
        $this->assertSame(MinecraftServerStatus::Provisioning, $server->status);
        $this->assertValidOperationId($server->operation_id);
        Queue::assertPushed(UpdateMinecraftInfrastructureJob::class, fn ($job) => $job->serverId === $server->id && $job->operationId === $server->operation_id);
        $this->assertSame($initial, $otherServer->refresh()->online_mode);
        Event::assertDispatched(MinecraftServerUpdated::class, fn ($event) => $event->server->is($server) && $event->server->online_mode === $expected);
    }

    public static function onlineModeValues(): array
    {
        return ['enabled to disabled' => [true, false], 'disabled to enabled' => [false, true]];
    }

    public function test_guest_cannot_toggle_online_mode(): void
    {
        $server = MinecraftServer::factory()->create(['online_mode' => true]);

        $this->post("/servers/minecraft/{$server->id}/online-mode/toggle")->assertRedirect('/login');
        $this->assertTrue($server->refresh()->online_mode);
    }

    #[DataProvider('unauthorizedRoles')]
    public function test_non_owner_cannot_toggle_online_mode(string $role): void
    {
        $owner = User::factory()->create();
        $user = User::factory()->create(['is_admin' => $role === 'platform admin']);
        $server = MinecraftServer::factory()->for($owner, 'owner')->create(['online_mode' => true]);
        if ($role === 'server admin') {
            $server->admins()->attach($user);
        }

        $this->actingAs($user)->post("/servers/minecraft/{$server->id}/online-mode/toggle")->assertForbidden();
        $this->assertTrue($server->refresh()->online_mode);
    }

    public static function unauthorizedRoles(): array
    {
        return ['user' => ['user'], 'server admin' => ['server admin'], 'platform admin' => ['platform admin']];
    }

    public function test_nonexistent_server_returns_not_found(): void
    {
        $this->actingAs(User::factory()->create())
            ->post('/servers/minecraft/999999/online-mode/toggle')->assertNotFound();
    }

    public function test_running_server_cannot_toggle_online_mode(): void
    {
        Queue::fake();
        $owner = User::factory()->create();
        $server = MinecraftServer::factory()->for($owner, 'owner')->create([
            'online_mode' => true,
            'status' => MinecraftServerStatus::Running,
        ]);

        $this->actingAs($owner)->post("/servers/minecraft/{$server->id}/online-mode/toggle")
            ->assertStatus(409)->assertJson(['message' => 'Minecraft server is not stopped.']);

        $this->assertTrue($server->refresh()->online_mode);
        $this->assertSame(MinecraftServerStatus::Running, $server->status);
        Queue::assertNothingPushed();
    }
}
