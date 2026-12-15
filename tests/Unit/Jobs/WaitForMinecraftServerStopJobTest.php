<?php

namespace Tests\Unit\Jobs;

use App\Events\ExecutionSlotStatusChanged;
use App\Events\MinecraftServerUpdated;
use App\Events\MinecraftConsoleSyncRequested;
use App\Events\MinecraftServerStatusChanged;
use App\Jobs\WaitForMinecraftServerStopJob;
use App\enums\ExecutionSlotStatus;
use App\enums\MinecraftServerStatus;
use App\Models\ExecutionSlot;
use App\Models\MinecraftServer;
use App\Models\User;
use App\Services\Kubernetes\ProvisioningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

class WaitForMinecraftServerStopJobTest extends TestCase
{
    use RefreshDatabase;

    public function test_handle_reschedules_check_while_pods_are_still_present(): void
    {
        Queue::fake();

        $server = $this->createMinecraftServer();
        $slot = ExecutionSlot::factory()->occupied($server)->create();
        $service = $this->createMock(ProvisioningService::class);
        $service->expects($this->once())
            ->method('isMinecraftServerStopped')
            ->with($this->callback(fn (MinecraftServer $candidate) => $candidate->is($server)), 17)
            ->willReturn(false);
        $service->expects($this->never())->method('deleteMinecraftRconSecret');
        $service->expects($this->never())->method('updateExecutionSlotService');

        (new WaitForMinecraftServerStopJob(
            $server->id,
            $slot->id,
            $this->operationId(4),
            17,
            now()->addMinute()->timestamp
        ))->handle($service);

        Queue::assertPushed(WaitForMinecraftServerStopJob::class, function (WaitForMinecraftServerStopJob $job) use ($server, $slot) {
            return $job->serverId === $server->id
                && $job->slotId === $slot->id
                && $job->operationId === $this->operationId(4)
                && $job->deploymentGeneration === 17
                && $job->deadlineTimestamp > now()->timestamp
                && $job->delay !== null;
        });

        $this->assertSame(MinecraftServerStatus::Stopping, $server->refresh()->status);
        $this->assertSame('2026-12-14 10:00:00', $server->started_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-14 10:00:00', $server->last_started_at->format('Y-m-d H:i:s'));
        $this->assertTrue($slot->refresh()->isAllocatedTo($server));
    }

    public function test_handle_deletes_secret_and_finalizes_stop_after_pods_are_gone(): void
    {
        Event::fake([MinecraftServerUpdated::class, ExecutionSlotStatusChanged::class, MinecraftServerStatusChanged::class, MinecraftConsoleSyncRequested::class]);

        $server = $this->createMinecraftServer(['last_error' => 'old error']);
        $slot = ExecutionSlot::factory()->occupied($server)->create();
        $service = $this->createMock(ProvisioningService::class);
        $service->expects($this->once())
            ->method('isMinecraftServerStopped')
            ->with($this->callback(fn (MinecraftServer $candidate) => $candidate->is($server)), 23)
            ->willReturn(true);
        $service->expects($this->once())
            ->method('deleteMinecraftRconSecret')
            ->with($this->callback(fn (MinecraftServer $candidate) => $candidate->is($server)));
        $service->expects($this->once())
            ->method('updateExecutionSlotService')
            ->with($this->callback(function (ExecutionSlot $updatedSlot) use ($slot): bool {
                $this->assertTrue($updatedSlot->is($slot));
                $this->assertSame(ExecutionSlotStatus::Free, $updatedSlot->status);
                $this->assertNull($updatedSlot->server_id);
                $this->assertNull($updatedSlot->server_type);

                return true;
            }));

        (new WaitForMinecraftServerStopJob(
            $server->id,
            $slot->id,
            $this->operationId(4),
            23,
            now()->addMinute()->timestamp
        ))->handle($service);

        $server->refresh();
        $slot->refresh();

        $this->assertSame(MinecraftServerStatus::Stopped, $server->status);
        $this->assertNull($server->started_at);
        $this->assertSame('2026-12-14 10:00:00', $server->last_started_at->format('Y-m-d H:i:s'));
        $this->assertNull($server->last_error);
        $this->assertSame(ExecutionSlotStatus::Free, $slot->status);
        $this->assertNull($slot->server_id);
        $this->assertNull($slot->server_type);
        Event::assertDispatched(ExecutionSlotStatusChanged::class, fn (ExecutionSlotStatusChanged $event) => $event->slot->is($slot) && $event->slot->status === ExecutionSlotStatus::Free);
        Event::assertDispatched(MinecraftServerUpdated::class, fn (MinecraftServerUpdated $event) => $event->server->is($server));
        Event::assertDispatched(MinecraftConsoleSyncRequested::class, fn (MinecraftConsoleSyncRequested $event) => $event->serverId === $server->id);
    }

    public function test_handle_marks_stop_failed_after_timeout_and_keeps_secret_and_slot(): void
    {
        Event::fake([MinecraftServerUpdated::class, MinecraftServerStatusChanged::class, MinecraftConsoleSyncRequested::class]);
        Queue::fake();

        $server = $this->createMinecraftServer();
        $slot = ExecutionSlot::factory()->occupied($server)->create();
        $service = $this->createMock(ProvisioningService::class);
        $service->expects($this->once())
            ->method('isMinecraftServerStopped')
            ->willReturn(false);
        $service->expects($this->never())->method('deleteMinecraftRconSecret');
        $service->expects($this->never())->method('updateExecutionSlotService');

        (new WaitForMinecraftServerStopJob(
            $server->id,
            $slot->id,
            $this->operationId(4),
            23,
            now()->subSecond()->timestamp
        ))->handle($service);

        $server->refresh();
        $slot->refresh();

        $this->assertSame(MinecraftServerStatus::Failed, $server->status);
        $this->assertSame('2026-12-14 10:00:00', $server->started_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-14 10:00:00', $server->last_started_at->format('Y-m-d H:i:s'));
        $this->assertSame('Timed out waiting for the Minecraft pod to terminate.', $server->last_error);
        $this->assertTrue($slot->isAllocatedTo($server));
        Event::assertDispatched(MinecraftConsoleSyncRequested::class, fn (MinecraftConsoleSyncRequested $event) => $event->serverId === $server->id);
        Queue::assertNothingPushed();
    }

    public function test_handle_ignores_stale_operation_without_checking_kubernetes(): void
    {
        Queue::fake();

        $server = $this->createMinecraftServer(['operation_id' => $this->operationId(8)]);
        $slot = ExecutionSlot::factory()->occupied($server)->create();
        $service = $this->createMock(ProvisioningService::class);
        $service->expects($this->never())->method('isMinecraftServerStopped');
        $service->expects($this->never())->method('deleteMinecraftRconSecret');
        $service->expects($this->never())->method('updateExecutionSlotService');

        (new WaitForMinecraftServerStopJob(
            $server->id,
            $slot->id,
            $this->operationId(7),
            23,
            now()->addMinute()->timestamp
        ))->handle($service);

        $this->assertSame(MinecraftServerStatus::Stopping, $server->refresh()->status);
        $this->assertSame('2026-12-14 10:00:00', $server->started_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-14 10:00:00', $server->last_started_at->format('Y-m-d H:i:s'));
        $this->assertTrue($slot->refresh()->isAllocatedTo($server));
        Queue::assertNothingPushed();
    }

    public function test_failed_marks_current_operation_failed_and_keeps_slot_allocated(): void
    {
        Event::fake([MinecraftServerUpdated::class, MinecraftServerStatusChanged::class, MinecraftConsoleSyncRequested::class]);

        $server = $this->createMinecraftServer();
        $slot = ExecutionSlot::factory()->occupied($server)->create();

        (new WaitForMinecraftServerStopJob(
            $server->id,
            $slot->id,
            $this->operationId(4),
            23,
            now()->addMinute()->timestamp
        ))->failed(new RuntimeException('Kubernetes polling failed'));

        $server->refresh();
        $this->assertSame(MinecraftServerStatus::Failed, $server->status);
        $this->assertSame('2026-12-14 10:00:00', $server->started_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-14 10:00:00', $server->last_started_at->format('Y-m-d H:i:s'));
        $this->assertSame('Kubernetes polling failed', $server->last_error);
        $this->assertTrue($slot->refresh()->isAllocatedTo($server));
        Event::assertDispatched(MinecraftConsoleSyncRequested::class, fn (MinecraftConsoleSyncRequested $event) => $event->serverId === $server->id);
    }

    public function test_stale_failed_callback_does_not_clear_the_start_timestamp(): void
    {
        Event::fake([MinecraftServerUpdated::class, MinecraftServerStatusChanged::class, MinecraftConsoleSyncRequested::class]);
        $server = $this->createMinecraftServer(['operation_id' => $this->operationId(8)]);
        $slot = ExecutionSlot::factory()->occupied($server)->create();

        (new WaitForMinecraftServerStopJob(
            $server->id,
            $slot->id,
            $this->operationId(7),
            23,
            now()->addMinute()->timestamp
        ))->failed(new RuntimeException('outdated error'));

        $server->refresh();
        $this->assertSame(MinecraftServerStatus::Stopping, $server->status);
        $this->assertSame('2026-12-14 10:00:00', $server->started_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-14 10:00:00', $server->last_started_at->format('Y-m-d H:i:s'));
        Event::assertNotDispatched(MinecraftConsoleSyncRequested::class);
    }

    public function test_middleware_uses_shared_lock_for_the_server(): void
    {
        $job = new WaitForMinecraftServerStopJob(42, 7, $this->operationId(3), 5, now()->addMinute()->timestamp);

        $middleware = $job->middleware();

        $this->assertCount(1, $middleware);
        $this->assertInstanceOf(WithoutOverlapping::class, $middleware[0]);
        $this->assertSame('minecraft-server:42', $middleware[0]->key);
        $this->assertTrue($middleware[0]->shareKey);
    }

    private function createMinecraftServer(array $attributes = []): MinecraftServer
    {
        $owner = User::factory()->create();

        return MinecraftServer::factory()->for($owner, 'owner')->create(array_merge([
            'status' => MinecraftServerStatus::Stopping,
            'last_error' => null,
            'operation_id' => $this->operationId(4),
            'started_at' => '2026-12-14 10:00:00',
            'last_started_at' => '2026-12-14 10:00:00',
        ], $attributes));
    }
}
