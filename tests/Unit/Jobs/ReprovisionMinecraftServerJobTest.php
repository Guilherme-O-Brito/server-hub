<?php

namespace Tests\Unit\Jobs;

use App\enums\ExecutionSlotStatus;
use App\enums\MinecraftServerStatus;
use App\Events\MinecraftConsoleSyncRequested;
use App\Jobs\ReprovisionMinecraftServerJob;
use App\Models\ExecutionSlot;
use App\Models\MinecraftServer;
use App\Services\Kubernetes\ProvisioningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class ReprovisionMinecraftServerJobTest extends TestCase
{
    use RefreshDatabase;

    public function test_completed_recovery_releases_slot_and_preserves_last_start(): void
    {
        Event::fake();
        $server = $this->server();
        $slot = ExecutionSlot::factory()->occupied($server)->create();
        $service = $this->mock(ProvisioningService::class);
        $service->shouldReceive('minecraftPvcExists')->once()->andReturnTrue();
        $service->shouldReceive('reprovisionMinecraftServer')->once()->andReturnTrue();
        $service->shouldReceive('updateExecutionSlotService')->once()->withArgs(function ($candidate) use ($slot): bool {
            return $candidate->id === $slot->id && $candidate->server_id === null && $candidate->server_type === null;
        });

        $this->job($server)->handle($service);

        $server->refresh();
        $this->assertSame(MinecraftServerStatus::Stopped, $server->status);
        $this->assertNull($server->last_error);
        $this->assertNull($server->started_at);
        $this->assertSame('2026-12-01 10:00:00', $server->last_started_at->format('Y-m-d H:i:s'));
        $this->assertSame(ExecutionSlotStatus::Free, $slot->refresh()->status);
        $this->assertNull($slot->server_id);
        Event::assertDispatched(MinecraftConsoleSyncRequested::class, fn ($event) => $event->serverId === $server->id);
    }

    public function test_completed_recovery_works_without_a_slot(): void
    {
        Event::fake();
        $server = $this->server();
        $service = $this->mock(ProvisioningService::class);
        $service->shouldReceive('minecraftPvcExists')->once()->andReturnTrue();
        $service->shouldReceive('reprovisionMinecraftServer')->once()->andReturnTrue();
        $service->shouldNotReceive('updateExecutionSlotService');
        $this->job($server)->handle($service);
        $this->assertSame(MinecraftServerStatus::Stopped, $server->refresh()->status);
    }

    #[DataProvider('previousStatuses')]
    public function test_missing_pvc_restores_previous_status_operation_and_error(?string $status): void
    {
        Event::fake();
        Queue::fake();
        $server = $this->server();
        $slot = ExecutionSlot::factory()->occupied($server)->create();
        $service = $this->mock(ProvisioningService::class);
        $service->shouldReceive('minecraftPvcExists')->once()->andReturnFalse();
        $service->shouldNotReceive('reprovisionMinecraftServer');
        $service->shouldNotReceive('updateExecutionSlotService');
        $job = new ReprovisionMinecraftServerJob($server->id, $this->operationId(2), $status, $this->operationId(1), now()->addMinute()->timestamp);

        $job->handle($service);

        $server->refresh();
        $this->assertSame($status, $server->status?->value);
        $this->assertSame($this->operationId(1), $server->operation_id);
        $this->assertSame('Original error', $server->last_error);
        $this->assertTrue($slot->refresh()->isAllocatedTo($server));
        Event::assertDispatched(MinecraftConsoleSyncRequested::class, fn ($event) => $event->serverId === $server->id);
        Queue::assertNothingPushed();
    }

    public static function previousStatuses(): array
    {
        return ['failed' => ['failed'], 'running' => ['running'], 'null' => [null]];
    }

    public function test_incomplete_recovery_reschedules_without_releasing_slot(): void
    {
        Queue::fake();
        $server = $this->server();
        $slot = ExecutionSlot::factory()->occupied($server)->create();
        $service = $this->mock(ProvisioningService::class);
        $service->shouldReceive('minecraftPvcExists')->once()->andReturnTrue();
        $service->shouldReceive('reprovisionMinecraftServer')->once()->andReturnFalse();
        $service->shouldNotReceive('updateExecutionSlotService');
        $job = $this->job($server);
        $job->handle($service);
        $this->assertSame(MinecraftServerStatus::Recovering, $server->refresh()->status);
        $this->assertSame('Original error', $server->last_error);
        $this->assertTrue($slot->refresh()->isAllocatedTo($server));
        Queue::assertPushed(ReprovisionMinecraftServerJob::class, fn ($next) => $next->serverId === $server->id
            && $next->operationId === $job->operationId && $next->previousStatus === $job->previousStatus
            && $next->previousOperationId === $job->previousOperationId && $next->deadlineTimestamp === $job->deadlineTimestamp
            && $next->initialCheck === false && $next->delay !== null);
    }

    public function test_timeout_throws_without_releasing_slot_and_failed_marks_server_failed(): void
    {
        Event::fake();
        $server = $this->server();
        $slot = ExecutionSlot::factory()->occupied($server)->create();
        $service = $this->mock(ProvisioningService::class);
        $service->shouldReceive('minecraftPvcExists')->once()->andReturnTrue();
        $service->shouldNotReceive('reprovisionMinecraftServer');
        $job = new ReprovisionMinecraftServerJob($server->id, $this->operationId(2), 'failed', $this->operationId(1), now()->subSecond()->timestamp);
        try {
            $job->handle($service);
            $this->fail('Expected recovery timeout.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Timed out waiting for Minecraft infrastructure recovery.', $exception->getMessage());
            $job->failed($exception);
        }
        $this->assertSame(MinecraftServerStatus::Failed, $server->refresh()->status);
        $this->assertSame('Timed out waiting for Minecraft infrastructure recovery.', $server->last_error);
        $this->assertTrue($slot->refresh()->isAllocatedTo($server));
    }

    public function test_stale_job_and_failed_callback_do_not_change_server(): void
    {
        Event::fake();
        $server = $this->server(['operation_id' => $this->operationId(3)]);
        $service = $this->mock(ProvisioningService::class);
        $service->shouldNotReceive('minecraftPvcExists');
        $service->shouldNotReceive('reprovisionMinecraftServer');
        $job = $this->job($server);
        $job->handle($service);
        $job->failed(new RuntimeException('Old failure'));
        $this->assertSame(MinecraftServerStatus::Recovering, $server->refresh()->status);
        $this->assertSame('Original error', $server->last_error);
        Event::assertNotDispatched(MinecraftConsoleSyncRequested::class);
    }

    public function test_service_update_failure_rolls_back_slot_and_server(): void
    {
        Event::fake();
        $server = $this->server();
        $slot = ExecutionSlot::factory()->occupied($server)->create();
        $service = $this->mock(ProvisioningService::class);
        $service->shouldReceive('minecraftPvcExists')->once()->andReturnTrue();
        $service->shouldReceive('reprovisionMinecraftServer')->once()->andReturnTrue();
        $service->shouldReceive('updateExecutionSlotService')->once()->andThrow(new RuntimeException('Service update failed'));
        try {
            $this->job($server)->handle($service);
            $this->fail('Expected service failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Service update failed', $exception->getMessage());
        }
        $this->assertSame(MinecraftServerStatus::Recovering, $server->refresh()->status);
        $this->assertTrue($slot->refresh()->isAllocatedTo($server));
    }

    public function test_recovery_does_not_release_a_slot_with_inconsistent_status(): void
    {
        Event::fake();
        $server = $this->server();
        $slot = ExecutionSlot::factory()->occupied($server)->create(['status' => ExecutionSlotStatus::Failed]);
        $service = $this->mock(ProvisioningService::class);
        $service->shouldReceive('minecraftPvcExists')->once()->andReturnTrue();
        $service->shouldReceive('reprovisionMinecraftServer')->once()->andReturnTrue();
        $service->shouldNotReceive('updateExecutionSlotService');

        try {
            $this->job($server)->handle($service);
            $this->fail('Expected the inconsistent slot to be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Minecraft execution slot is not allocated to the server.', $exception->getMessage());
        }
        $this->assertSame(MinecraftServerStatus::Recovering, $server->refresh()->status);
        $this->assertSame(ExecutionSlotStatus::Failed, $slot->refresh()->status);
        $this->assertSame($server->id, $slot->server_id);
    }

    public function test_pvc_disappearing_during_recovery_does_not_restore_previous_status(): void
    {
        Event::fake();
        $server = $this->server();
        $service = $this->mock(ProvisioningService::class);
        $service->shouldNotReceive('minecraftPvcExists');
        $service->shouldReceive('reprovisionMinecraftServer')->once()->andThrow(new RuntimeException('Minecraft PVC no longer exists.'));
        $job = new ReprovisionMinecraftServerJob($server->id, $this->operationId(2), 'running', $this->operationId(1), now()->addMinute()->timestamp, false);
        try {
            $job->handle($service);
            $this->fail('Expected the missing PVC to fail recovery.');
        } catch (RuntimeException $exception) {
            $job->failed($exception);
        }
        $this->assertSame(MinecraftServerStatus::Failed, $server->refresh()->status);
        $this->assertSame($this->operationId(2), $server->operation_id);
        $this->assertSame('Minecraft PVC no longer exists.', $server->last_error);
    }

    public function test_middleware_uses_shared_server_lock(): void
    {
        $middleware = (new ReprovisionMinecraftServerJob(42, $this->operationId(2), 'failed', null, 100))->middleware();
        $this->assertCount(1, $middleware);
        $this->assertInstanceOf(WithoutOverlapping::class, $middleware[0]);
        $this->assertSame('minecraft-server:42', $middleware[0]->key);
        $this->assertTrue($middleware[0]->shareKey);
    }

    private function server(array $attributes = []): MinecraftServer
    {
        return MinecraftServer::factory()->create(array_merge([
            'status' => MinecraftServerStatus::Recovering, 'operation_id' => $this->operationId(2),
            'last_error' => 'Original error', 'started_at' => '2026-12-01 10:00:00',
            'last_started_at' => '2026-12-01 10:00:00',
        ], $attributes));
    }

    private function job(MinecraftServer $server): ReprovisionMinecraftServerJob
    {
        return new ReprovisionMinecraftServerJob($server->id, $this->operationId(2), 'failed', $this->operationId(1), now()->addMinute()->timestamp);
    }
}
