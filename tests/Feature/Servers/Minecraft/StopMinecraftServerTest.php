<?php

namespace Tests\Feature\Servers\Minecraft;

use App\Jobs\StopMinecraftServerJob;
use App\enums\MinecraftServerStatus;
use App\enums\ExecutionSlotStatus;
use App\Models\ExecutionSlot;
use App\Models\MinecraftServer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StopMinecraftServerTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_stop_own_running_minecraft_server(): void
    {
        Queue::fake();

        $owner = User::factory()->create();
        [$minecraftServer, $executionSlot] = $this->createRunningServerWithSlot($owner, [
            'last_error' => 'previous error',
            'operation_id' => $this->operationId(3),
        ]);

        $response = $this->actingAs($owner)->post("/servers/minecraft/{$minecraftServer->id}/stop");

        $response->assertOk();
        $response->assertJson(['message' => 'Minecraft server is stopping']);

        $minecraftServer->refresh();
        $executionSlot->refresh();

        $this->assertSame(MinecraftServerStatus::Stopping, $minecraftServer->status);
        $this->assertValidOperationId($minecraftServer->operation_id);
        $this->assertNotSame($this->operationId(3), $minecraftServer->operation_id);
        $this->assertNull($minecraftServer->last_error);
        $this->assertSame(ExecutionSlotStatus::Allocated, $executionSlot->status);
        $this->assertTrue($executionSlot->server->is($minecraftServer));

        Queue::assertPushed(StopMinecraftServerJob::class, function (StopMinecraftServerJob $job) use ($minecraftServer, $executionSlot) {
            return $job->serverId === $minecraftServer->id
                && $job->slotId === $executionSlot->id
                && $job->operationId === $minecraftServer->operation_id;
        });
    }

    public function test_associated_admin_can_stop_minecraft_server(): void
    {
        Queue::fake();

        $owner = User::factory()->create();
        $admin = User::factory()->create();
        [$minecraftServer, $executionSlot] = $this->createRunningServerWithSlot($owner, [
            'operation_id' => $this->operationId(7),
        ]);
        $minecraftServer->admins()->attach($admin);

        $response = $this->actingAs($admin)->post("/servers/minecraft/{$minecraftServer->id}/stop");

        $response->assertOk();
        $response->assertJson(['message' => 'Minecraft server is stopping']);

        $minecraftServer->refresh();
        $executionSlot->refresh();

        $this->assertSame(MinecraftServerStatus::Stopping, $minecraftServer->status);
        $this->assertValidOperationId($minecraftServer->operation_id);
        $this->assertNotSame($this->operationId(7), $minecraftServer->operation_id);
        $this->assertSame(ExecutionSlotStatus::Allocated, $executionSlot->status);
        $this->assertTrue($executionSlot->server->is($minecraftServer));

        Queue::assertPushed(StopMinecraftServerJob::class, function (StopMinecraftServerJob $job) use ($minecraftServer, $executionSlot) {
            return $job->serverId === $minecraftServer->id
                && $job->slotId === $executionSlot->id
                && $job->operationId === $minecraftServer->operation_id;
        });
    }

    public function test_authenticated_user_without_permission_gets_403(): void
    {
        Queue::fake();

        $owner = User::factory()->create();
        $otherUser = User::factory()->create(['is_admin' => false]);
        [$minecraftServer, $executionSlot] = $this->createRunningServerWithSlot($owner);

        $response = $this->actingAs($otherUser)->post("/servers/minecraft/{$minecraftServer->id}/stop");

        $response->assertStatus(403);

        $minecraftServer->refresh();
        $executionSlot->refresh();

        $this->assertSame(MinecraftServerStatus::Running, $minecraftServer->status);
        $this->assertSame(ExecutionSlotStatus::Allocated, $executionSlot->status);
        $this->assertTrue($executionSlot->server->is($minecraftServer));
        Queue::assertNothingPushed();
    }

    public function test_platform_admin_can_stop_a_server_without_being_owner_or_server_admin(): void
    {
        Queue::fake();

        $owner = User::factory()->create();
        $platformAdmin = User::factory()->create(['is_admin' => true]);
        [$minecraftServer, $executionSlot] = $this->createRunningServerWithSlot($owner, [
            'last_error' => 'previous error',
            'operation_id' => $this->operationId(8),
        ]);

        $this->assertNotSame($platformAdmin->id, $minecraftServer->owner_id);
        $this->assertFalse($minecraftServer->admins()->whereKey($platformAdmin->id)->exists());

        $response = $this->actingAs($platformAdmin)->post("/servers/minecraft/{$minecraftServer->id}/stop");

        $response->assertOk();
        $response->assertJson(['message' => 'Minecraft server is stopping']);

        $minecraftServer->refresh();
        $executionSlot->refresh();

        $this->assertSame(MinecraftServerStatus::Stopping, $minecraftServer->status);
        $this->assertValidOperationId($minecraftServer->operation_id);
        $this->assertNotSame($this->operationId(8), $minecraftServer->operation_id);
        $this->assertNull($minecraftServer->last_error);
        $this->assertSame(ExecutionSlotStatus::Allocated, $executionSlot->status);
        $this->assertTrue($executionSlot->server->is($minecraftServer));
        Queue::assertPushed(StopMinecraftServerJob::class, fn (StopMinecraftServerJob $job) =>
            $job->serverId === $minecraftServer->id
            && $job->slotId === $executionSlot->id
            && $job->operationId === $minecraftServer->operation_id
        );
    }

    #[DataProvider('invalidServerStatuses')]
    public function test_stop_rejects_servers_that_are_not_running(?MinecraftServerStatus $status): void
    {
        Queue::fake();

        $owner = User::factory()->create();
        $minecraftServer = $this->createMinecraftServer($owner, $status);
        $executionSlot = ExecutionSlot::factory()->occupied($minecraftServer)->create([
            'slot_number' => 1,
            'status' => ExecutionSlotStatus::Allocated,
        ]);

        $response = $this->actingAs($owner)->post("/servers/minecraft/{$minecraftServer->id}/stop");

        $response->assertStatus(409);
        $response->assertJson(['message' => 'Minecraft server is not running.']);

        $minecraftServer->refresh();
        $executionSlot->refresh();

        $this->assertSame($status, $minecraftServer->status);
        $this->assertSame(ExecutionSlotStatus::Allocated, $executionSlot->status);
        $this->assertTrue($executionSlot->server->is($minecraftServer));
        Queue::assertNothingPushed();
    }

    public function test_stop_rejects_running_server_without_execution_slot(): void
    {
        Queue::fake();

        $owner = User::factory()->create();
        $minecraftServer = $this->createMinecraftServer($owner, MinecraftServerStatus::Running);

        $response = $this->actingAs($owner)->post("/servers/minecraft/{$minecraftServer->id}/stop");

        $response->assertStatus(409);
        $response->assertJson(['message' => 'Minecraft server has no execution slot.']);

        $minecraftServer->refresh();

        $this->assertSame(MinecraftServerStatus::Running, $minecraftServer->status);
        Queue::assertNothingPushed();
    }

    public function test_second_stop_is_rejected_without_dispatching_another_job_or_releasing_slot(): void
    {
        Queue::fake();

        $owner = User::factory()->create();
        [$minecraftServer, $executionSlot] = $this->createRunningServerWithSlot($owner);

        $firstResponse = $this->actingAs($owner)->post("/servers/minecraft/{$minecraftServer->id}/stop");
        $secondResponse = $this->actingAs($owner)->post("/servers/minecraft/{$minecraftServer->id}/stop");

        $firstResponse->assertOk();
        $secondResponse->assertStatus(409);
        $secondResponse->assertJson(['message' => 'Minecraft server is not running.']);

        $minecraftServer->refresh();
        $executionSlot->refresh();

        $this->assertSame(MinecraftServerStatus::Stopping, $minecraftServer->status);
        $this->assertValidOperationId($minecraftServer->operation_id);
        $this->assertSame(ExecutionSlotStatus::Allocated, $executionSlot->status);
        $this->assertTrue($executionSlot->server->is($minecraftServer));

        Queue::assertPushed(StopMinecraftServerJob::class, function (StopMinecraftServerJob $job) use ($minecraftServer, $executionSlot) {
            return $job->serverId === $minecraftServer->id
                && $job->slotId === $executionSlot->id
                && $job->operationId === $minecraftServer->operation_id;
        });
        Queue::assertPushed(StopMinecraftServerJob::class, 1);
    }

    public static function invalidServerStatuses(): array
    {
        return [
            'stopped' => [MinecraftServerStatus::Stopped],
            'starting' => [MinecraftServerStatus::Starting],
            'failed' => [MinecraftServerStatus::Failed],
            'deleting' => [MinecraftServerStatus::Deleting],
            'provisioning' => [MinecraftServerStatus::Provisioning],
            'restarting' => [MinecraftServerStatus::Restarting],
            'delete failed' => [MinecraftServerStatus::DeleteFailed],
            'null status' => [null],
        ];
    }

    private function createRunningServerWithSlot(User $owner, array $attributes = []): array
    {
        $minecraftServer = $this->createMinecraftServer($owner, MinecraftServerStatus::Running, $attributes);
        $executionSlot = ExecutionSlot::factory()->occupied($minecraftServer)->create([
            'slot_number' => 1,
            'status' => ExecutionSlotStatus::Allocated,
        ]);

        return [$minecraftServer, $executionSlot];
    }

    private function createMinecraftServer(User $owner, ?MinecraftServerStatus $status, array $attributes = []): MinecraftServer
    {
        return MinecraftServer::factory()->for($owner, 'owner')->create(array_merge([
            'server_name' => 'Stop Server',
            'motd' => 'Stop motd',
            'difficulty' => 1,
            'force_gamemode' => true,
            'allow_flight' => false,
            'status' => $status,
        ], $attributes));
    }
}
