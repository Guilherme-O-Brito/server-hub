<?php

namespace Tests\Feature\Servers\Minecraft;

use App\enums\MinecraftServerStatus;
use App\Events\MinecraftConsoleSyncRequested;
use App\Jobs\ReprovisionMinecraftServerJob;
use App\Models\MinecraftServer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RecoverMinecraftServerTest extends TestCase
{
    use RefreshDatabase;

    public function test_platform_admin_can_request_recovery_of_an_unrelated_server(): void
    {
        Queue::fake();
        Event::fake([MinecraftConsoleSyncRequested::class]);
        $admin = User::factory()->create(['is_admin' => true]);
        $owner = User::factory()->create(['is_admin' => false]);
        $server = MinecraftServer::factory()->for($owner, 'owner')->create([
            'status' => MinecraftServerStatus::Failed,
            'operation_id' => $this->operationId(1),
            'last_error' => 'Original error',
        ]);

        $this->actingAs($admin)->postJson("/admin/servers/minecraft/{$server->id}/recover")
            ->assertStatus(202)->assertExactJson(['message' => 'Minecraft server recovery has started']);

        $server->refresh();
        $this->assertSame(MinecraftServerStatus::Recovering, $server->status);
        $this->assertSame('Original error', $server->last_error);
        $this->assertValidOperationId($server->operation_id);
        $this->assertNotSame($this->operationId(1), $server->operation_id);
        Queue::assertPushed(ReprovisionMinecraftServerJob::class, fn ($job) => $job->serverId === $server->id
            && $job->operationId === $server->operation_id
            && $job->previousStatus === MinecraftServerStatus::Failed->value
            && $job->previousOperationId === $this->operationId(1)
            && $job->initialCheck === true);
        Event::assertDispatched(MinecraftConsoleSyncRequested::class, fn ($event) => $event->serverId === $server->id);
    }

    #[DataProvider('unauthorizedRoles')]
    public function test_non_platform_admins_cannot_request_recovery(string $role): void
    {
        Queue::fake();
        $owner = User::factory()->create(['is_admin' => false]);
        $user = $role === 'owner' ? $owner : User::factory()->create(['is_admin' => false]);
        $server = MinecraftServer::factory()->for($owner, 'owner')->create(['status' => MinecraftServerStatus::Failed]);
        if ($role === 'server admin') {
            $server->admins()->attach($user);
        }

        $this->actingAs($user)->postJson("/admin/servers/minecraft/{$server->id}/recover")->assertForbidden();
        $this->assertSame(MinecraftServerStatus::Failed, $server->refresh()->status);
        Queue::assertNothingPushed();
    }

    public static function unauthorizedRoles(): array
    {
        return ['owner' => ['owner'], 'server admin' => ['server admin'], 'unrelated user' => ['unrelated']];
    }

    public function test_guest_cannot_request_recovery(): void
    {
        Queue::fake();
        $server = MinecraftServer::factory()->create();
        $this->postJson("/admin/servers/minecraft/{$server->id}/recover")->assertUnauthorized();
        Queue::assertNothingPushed();
    }

    #[DataProvider('blockedStatuses')]
    public function test_recovery_rejects_deleting_or_already_recovering_servers(MinecraftServerStatus $status): void
    {
        Queue::fake();
        $admin = User::factory()->create(['is_admin' => true]);
        $server = MinecraftServer::factory()->create(['status' => $status, 'last_error' => 'Original error']);
        $this->actingAs($admin)->postJson("/admin/servers/minecraft/{$server->id}/recover")->assertStatus(409);
        $this->assertSame($status, $server->refresh()->status);
        $this->assertSame('Original error', $server->last_error);
        Queue::assertNothingPushed();
    }

    public static function blockedStatuses(): array
    {
        return ['deleting' => [MinecraftServerStatus::Deleting], 'recovering' => [MinecraftServerStatus::Recovering]];
    }

    public function test_missing_and_non_numeric_server_ids_are_rejected(): void
    {
        Queue::fake();
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin)->postJson('/admin/servers/minecraft/999999/recover')->assertNotFound();
        $this->actingAs($admin)->postJson('/admin/servers/minecraft/abc/recover')->assertNotFound();
        Queue::assertNothingPushed();
    }
}
