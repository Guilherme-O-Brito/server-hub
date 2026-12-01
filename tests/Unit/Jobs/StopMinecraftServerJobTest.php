<?php

namespace Tests\Unit\Jobs;

use App\Events\ExecutionSlotStatusChanged;
use App\Events\MinecraftServerUpdated;
use App\Jobs\StopMinecraftServerJob;
use App\Jobs\WaitForMinecraftServerStopJob;
use App\enums\MinecraftServerStatus;
use App\enums\ExecutionSlotStatus;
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

class StopMinecraftServerJobTest extends TestCase
{
    use RefreshDatabase;

    public function test_handle_scales_server_down_and_schedules_pod_termination_check(): void
    {
        Event::fake([MinecraftServerUpdated::class, ExecutionSlotStatusChanged::class, \App\Events\MinecraftServerStatusChanged::class]);
        Queue::fake();

        $minecraftServer = $this->createMinecraftServer([
            'operation_id' => $this->operationId(4),
        ]);
        $executionSlot = ExecutionSlot::factory()->occupied($minecraftServer)->create();

        $service = $this->createMock(ProvisioningService::class);
        $service->expects($this->once())
            ->method('stopMinecraftServer')
            ->with($this->callback(fn (MinecraftServer $server) => $server->is($minecraftServer)))
            ->willReturn(12);

        (new StopMinecraftServerJob($minecraftServer->id, $executionSlot->id, $this->operationId(4)))
            ->handle($service);

        $minecraftServer->refresh();
        $executionSlot->refresh();

        $this->assertSame(MinecraftServerStatus::Stopping, $minecraftServer->status);
        $this->assertSame($this->operationId(4), $minecraftServer->operation_id);
        $this->assertNull($minecraftServer->last_error);
        $this->assertSame(ExecutionSlotStatus::Allocated, $executionSlot->status);
        $this->assertTrue($executionSlot->isAllocatedTo($minecraftServer));
        Queue::assertPushed(WaitForMinecraftServerStopJob::class, function (WaitForMinecraftServerStopJob $job) use ($minecraftServer, $executionSlot) {
            return $job->serverId === $minecraftServer->id
                && $job->slotId === $executionSlot->id
                && $job->operationId === $this->operationId(4)
                && $job->deploymentGeneration === 12
                && $job->deadlineTimestamp > now()->timestamp;
        });
        Event::assertNotDispatched(ExecutionSlotStatusChanged::class);
        Event::assertNotDispatched(MinecraftServerUpdated::class);
    }

    public function test_handle_keeps_current_server_and_slot_unchanged_if_service_throws(): void
    {
        $minecraftServer = $this->createMinecraftServer();
        $executionSlot = ExecutionSlot::factory()->occupied($minecraftServer)->create();
        $service = $this->createMock(ProvisioningService::class);
        $service->expects($this->once())
            ->method('stopMinecraftServer')
            ->willThrowException(new RuntimeException('Kubernetes stop failed'));

        try {
            (new StopMinecraftServerJob($minecraftServer->id, $executionSlot->id, $this->operationId(4)))
                ->handle($service);
            $this->fail('Expected RuntimeException to be thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Kubernetes stop failed', $exception->getMessage());
        }

        $minecraftServer->refresh();
        $executionSlot->refresh();

        $this->assertSame(MinecraftServerStatus::Stopping, $minecraftServer->status);
        $this->assertNull($minecraftServer->last_error);
        $this->assertTrue($executionSlot->isAllocatedTo($minecraftServer));
    }

    public function test_handle_ignores_stale_operation_id_without_calling_service_or_releasing_slot(): void
    {
        Event::fake([MinecraftServerUpdated::class, \App\Events\MinecraftServerStatusChanged::class]);

        $minecraftServer = $this->createMinecraftServer(['operation_id' => $this->operationId(8)]);
        $executionSlot = ExecutionSlot::factory()->occupied($minecraftServer)->create();
        $service = $this->createMock(ProvisioningService::class);
        $service->expects($this->never())->method('stopMinecraftServer');

        (new StopMinecraftServerJob($minecraftServer->id, $executionSlot->id, $this->operationId(7)))
            ->handle($service);

        $this->assertSame(MinecraftServerStatus::Stopping, $minecraftServer->refresh()->status);
        $this->assertTrue($executionSlot->refresh()->isAllocatedTo($minecraftServer));
        Event::assertNotDispatched(MinecraftServerUpdated::class);
    }

    public function test_handle_ignores_job_when_server_status_no_longer_matches(): void
    {
        $minecraftServer = $this->createMinecraftServer([
            'status' => MinecraftServerStatus::Deleting,
        ]);
        $executionSlot = ExecutionSlot::factory()->occupied($minecraftServer)->create();
        $service = $this->createMock(ProvisioningService::class);
        $service->expects($this->never())->method('stopMinecraftServer');

        (new StopMinecraftServerJob($minecraftServer->id, $executionSlot->id, $this->operationId(4)))
            ->handle($service);

        $this->assertSame(MinecraftServerStatus::Deleting, $minecraftServer->refresh()->status);
        $this->assertTrue($executionSlot->refresh()->isAllocatedTo($minecraftServer));
    }

    public function test_handle_ignores_job_when_slot_is_not_allocated_to_server(): void
    {
        $minecraftServer = $this->createMinecraftServer();
        $otherServer = $this->createMinecraftServer(['status' => MinecraftServerStatus::Running]);
        $executionSlot = ExecutionSlot::factory()->occupied($otherServer)->create();
        $service = $this->createMock(ProvisioningService::class);
        $service->expects($this->never())->method('stopMinecraftServer');

        (new StopMinecraftServerJob($minecraftServer->id, $executionSlot->id, $this->operationId(4)))
            ->handle($service);

        $this->assertSame(MinecraftServerStatus::Stopping, $minecraftServer->refresh()->status);
        $this->assertTrue($executionSlot->refresh()->isAllocatedTo($otherServer));
    }

    public function test_handle_does_not_finalize_when_operation_is_superseded_during_stop(): void
    {
        Queue::fake();

        $minecraftServer = $this->createMinecraftServer();
        $executionSlot = ExecutionSlot::factory()->occupied($minecraftServer)->create();
        $service = $this->createMock(ProvisioningService::class);
        $service->expects($this->once())
            ->method('stopMinecraftServer')
            ->willReturnCallback(function () use ($minecraftServer) {
                MinecraftServer::query()->whereKey($minecraftServer->id)->update([
                    'status' => MinecraftServerStatus::Deleting,
                    'operation_id' => $this->operationId(5),
                ]);

                return 12;
            });

        (new StopMinecraftServerJob($minecraftServer->id, $executionSlot->id, $this->operationId(4)))
            ->handle($service);

        $minecraftServer->refresh();
        $executionSlot->refresh();

        $this->assertSame(MinecraftServerStatus::Deleting, $minecraftServer->status);
        $this->assertSame($this->operationId(5), $minecraftServer->operation_id);
        $this->assertTrue($executionSlot->isAllocatedTo($minecraftServer));
    }

    public function test_handle_ignores_missing_server(): void
    {
        $executionSlot = ExecutionSlot::factory()->create();
        $service = $this->createMock(ProvisioningService::class);
        $service->expects($this->never())->method('stopMinecraftServer');

        (new StopMinecraftServerJob(999, $executionSlot->id, $this->operationId(1)))->handle($service);

        $this->assertSame(ExecutionSlotStatus::Free, $executionSlot->refresh()->status);
    }

    public function test_failed_marks_current_stop_failed_records_error_and_keeps_slot_allocated(): void
    {
        Event::fake([MinecraftServerUpdated::class, \App\Events\MinecraftServerStatusChanged::class]);

        $minecraftServer = $this->createMinecraftServer();
        $executionSlot = ExecutionSlot::factory()->occupied($minecraftServer)->create();

        (new StopMinecraftServerJob($minecraftServer->id, $executionSlot->id, $this->operationId(4)))
            ->failed(new RuntimeException('Stop failed'));

        $minecraftServer->refresh();
        $executionSlot->refresh();

        $this->assertSame(MinecraftServerStatus::Failed, $minecraftServer->status);
        $this->assertSame('Stop failed', $minecraftServer->last_error);
        $this->assertTrue($executionSlot->isAllocatedTo($minecraftServer));
        Event::assertDispatched(MinecraftServerUpdated::class, fn (MinecraftServerUpdated $event) => $event->server->is($minecraftServer));
    }

    public function test_failed_ignores_stale_job(): void
    {
        Event::fake();

        $minecraftServer = $this->createMinecraftServer([
            'last_error' => 'newer error',
            'operation_id' => $this->operationId(5),
        ]);
        $executionSlot = ExecutionSlot::factory()->occupied($minecraftServer)->create();

        (new StopMinecraftServerJob($minecraftServer->id, $executionSlot->id, $this->operationId(4)))
            ->failed(new RuntimeException('stale error'));

        $minecraftServer->refresh();
        $executionSlot->refresh();

        $this->assertSame(MinecraftServerStatus::Stopping, $minecraftServer->status);
        $this->assertSame('newer error', $minecraftServer->last_error);
        $this->assertTrue($executionSlot->isAllocatedTo($minecraftServer));
        Event::assertNotDispatched(MinecraftServerUpdated::class);
    }

    public function test_failed_does_not_change_slot_when_server_no_longer_exists(): void
    {
        $minecraftServer = $this->createMinecraftServer();
        $executionSlot = ExecutionSlot::factory()->occupied($minecraftServer)->create();
        $serverId = $minecraftServer->id;
        $minecraftServer->delete();

        (new StopMinecraftServerJob($serverId, $executionSlot->id, $this->operationId(4)))
            ->failed(new RuntimeException('Server disappeared'));

        $executionSlot->refresh();

        $this->assertDatabaseMissing('minecraft_servers', ['id' => $serverId]);
        $this->assertSame(ExecutionSlotStatus::Allocated, $executionSlot->status);
        $this->assertSame($serverId, $executionSlot->server_id);
        $this->assertNull($executionSlot->server);
    }

    public function test_middleware_uses_shared_server_lock(): void
    {
        $job = new StopMinecraftServerJob(42, 7, $this->operationId(3));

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
        ], $attributes));
    }
}
