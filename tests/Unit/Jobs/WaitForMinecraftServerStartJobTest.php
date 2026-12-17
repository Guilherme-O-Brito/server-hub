<?php

namespace Tests\Unit\Jobs;

use App\enums\MinecraftServerStatus;
use App\Events\MinecraftConsoleSyncRequested;
use App\Events\MinecraftServerStatusChanged;
use App\Jobs\WaitForMinecraftServerStartJob;
use App\Models\ExecutionSlot;
use App\Models\MinecraftServer;
use App\Models\User;
use App\Services\Kubernetes\ProvisioningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WaitForMinecraftServerStartJobTest extends TestCase
{
    use RefreshDatabase;

    public function test_waits_until_ready_and_then_marks_server_running(): void
    {
        $this->travelTo(Carbon::parse('2026-12-14 12:30:00'));
        Queue::fake();
        Event::fake([MinecraftConsoleSyncRequested::class]);
        $server = $this->server();
        $slot = ExecutionSlot::factory()->occupied($server)->create();
        $service = $this->createMock(ProvisioningService::class);
        $service->expects($this->exactly(2))->method('isMinecraftServerStarted')->with($this->callback(fn ($candidate) => $candidate->is($server)), 9)->willReturnOnConsecutiveCalls(false, true);
        $job = new WaitForMinecraftServerStartJob($server->id, $slot->id, $this->operationId(4), 9, now()->addMinute()->timestamp);

        $job->handle($service);
        $this->assertSame(MinecraftServerStatus::Starting, $server->refresh()->status);
        $this->assertNull($server->started_at);
        $this->assertNull($server->last_started_at);
        Queue::assertPushed(WaitForMinecraftServerStartJob::class, fn ($next) => $next->deploymentGeneration === 9 && $next->deadlineTimestamp === $job->deadlineTimestamp && $next->delay !== null);
        Event::assertNotDispatched(MinecraftConsoleSyncRequested::class);

        $job->handle($service);
        $this->assertSame(MinecraftServerStatus::Running, $server->refresh()->status);
        $this->assertInstanceOf(Carbon::class, $server->started_at);
        $this->assertSame('2026-12-14 12:30:00', $server->started_at->format('Y-m-d H:i:s'));
        $this->assertInstanceOf(Carbon::class, $server->last_started_at);
        $this->assertTrue($server->started_at->equalTo($server->last_started_at));
        $this->assertNull($server->last_error);
        $this->assertTrue($slot->refresh()->isAllocatedTo($server));
        Event::assertDispatchedTimes(MinecraftConsoleSyncRequested::class, 1);
        Event::assertDispatched(MinecraftConsoleSyncRequested::class, fn (MinecraftConsoleSyncRequested $event) => $event->serverId === $server->id);
    }

    public function test_timeout_and_polling_failure_keep_slot_allocated(): void
    {
        Queue::fake();
        Event::fake([MinecraftConsoleSyncRequested::class]);
        $server = $this->server();
        $server->update(['last_started_at' => '2026-12-13 10:00:00']);
        $slot = ExecutionSlot::factory()->occupied($server)->create();
        $service = $this->createMock(ProvisioningService::class);
        $service->method('isMinecraftServerStarted')->willReturn(false);
        $job = new WaitForMinecraftServerStartJob($server->id, $slot->id, $this->operationId(4), 9, now()->subSecond()->timestamp);
        $job->handle($service);
        $this->assertSame(MinecraftServerStatus::Failed, $server->refresh()->status);
        $this->assertNull($server->started_at);
        $this->assertSame('2026-12-13 10:00:00', $server->last_started_at->format('Y-m-d H:i:s'));
        $this->assertSame('Timed out waiting for the Minecraft pod to become ready.', $server->last_error);
        $this->assertTrue($slot->refresh()->isAllocatedTo($server));
        Event::assertDispatchedTimes(MinecraftConsoleSyncRequested::class, 1);
        Queue::assertNotPushed(WaitForMinecraftServerStartJob::class);
        Event::assertDispatched(MinecraftConsoleSyncRequested::class, fn ($event) => $event->serverId === $server->id);

        $server->update(['status' => MinecraftServerStatus::Starting]);
        $job->failed(new \RuntimeException('Kubernetes polling failed'));
        $this->assertSame(MinecraftServerStatus::Failed, $server->refresh()->status);
        $this->assertNull($server->started_at);
        $this->assertSame('2026-12-13 10:00:00', $server->last_started_at->format('Y-m-d H:i:s'));
        $this->assertSame('Kubernetes polling failed', $server->last_error);
        $this->assertTrue($slot->refresh()->isAllocatedTo($server));
        Event::assertDispatchedTimes(MinecraftConsoleSyncRequested::class, 2);
    }

    public function test_successful_start_replaces_a_previous_start_timestamp(): void
    {
        $this->travelTo(Carbon::parse('2026-12-14 12:30:00'));
        Event::fake();
        $server = $this->server();
        $server->update(['started_at' => '2026-12-13 10:00:00', 'last_started_at' => '2026-12-13 10:00:00']);
        $slot = ExecutionSlot::factory()->occupied($server)->create();
        $service = $this->mock(ProvisioningService::class);
        $service->shouldReceive('isMinecraftServerStarted')->once()->andReturnTrue();

        (new WaitForMinecraftServerStartJob($server->id, $slot->id, $this->operationId(4), 9, now()->addMinute()->timestamp))->handle($service);

        $server->refresh();
        $this->assertSame(MinecraftServerStatus::Running, $server->status);
        $this->assertSame('2026-12-14 12:30:00', $server->started_at->format('Y-m-d H:i:s'));
        $this->assertTrue($server->started_at->equalTo($server->last_started_at));
    }

    public function test_readiness_result_does_not_overwrite_a_newer_operation(): void
    {
        Event::fake([MinecraftConsoleSyncRequested::class]);
        $server = $this->server();
        $server->update(['last_started_at' => '2026-12-13 10:00:00']);
        $slot = ExecutionSlot::factory()->occupied($server)->create();
        $service = $this->createMock(ProvisioningService::class);
        $service->method('isMinecraftServerStarted')->willReturnCallback(function () use ($server) {
            MinecraftServer::query()->whereKey($server->id)->update([
                'status' => MinecraftServerStatus::Deleting,
                'operation_id' => $this->operationId(5),
            ]);

            return true;
        });

        (new WaitForMinecraftServerStartJob($server->id, $slot->id, $this->operationId(4), 9, now()->addMinute()->timestamp))->handle($service);

        $this->assertSame(MinecraftServerStatus::Deleting, $server->refresh()->status);
        $this->assertNull($server->started_at);
        $this->assertSame('2026-12-13 10:00:00', $server->last_started_at->format('Y-m-d H:i:s'));
        $this->assertSame($this->operationId(5), $server->operation_id);
        $this->assertTrue($slot->refresh()->isAllocatedTo($server));
        Event::assertNotDispatched(MinecraftConsoleSyncRequested::class);
    }

    public function test_failed_callback_ignores_an_outdated_operation(): void
    {
        Event::fake([MinecraftServerStatusChanged::class, MinecraftConsoleSyncRequested::class]);
        $server = $this->server();
        $slot = ExecutionSlot::factory()->occupied($server)->create();

        (new WaitForMinecraftServerStartJob($server->id, $slot->id, $this->operationId(5), 9, now()->addMinute()->timestamp))
            ->failed(new \RuntimeException('outdated error'));

        $this->assertSame(MinecraftServerStatus::Starting, $server->refresh()->status);
        $this->assertSame('previous error', $server->last_error);
        $this->assertTrue($slot->refresh()->isAllocatedTo($server));
        Event::assertNotDispatched(MinecraftServerStatusChanged::class);
        Event::assertNotDispatched(MinecraftConsoleSyncRequested::class);
    }

    public function test_middleware_uses_shared_server_lock(): void
    {
        $job = new WaitForMinecraftServerStartJob(42, 7, $this->operationId(4), 9, now()->addMinute()->timestamp);
        $middleware = $job->middleware();

        $this->assertCount(1, $middleware);
        $this->assertInstanceOf(WithoutOverlapping::class, $middleware[0]);
        $this->assertSame('minecraft-server:42', $middleware[0]->key);
        $this->assertTrue($middleware[0]->shareKey);
    }

    public function test_stale_operation_and_unallocated_slot_do_not_check_or_change_server(): void
    {
        Event::fake([MinecraftConsoleSyncRequested::class]);
        $server = $this->server();
        $slot = ExecutionSlot::factory()->occupied($server)->create();
        $service = $this->createMock(ProvisioningService::class);
        $service->expects($this->never())->method('isMinecraftServerStarted');
        (new WaitForMinecraftServerStartJob($server->id, $slot->id, $this->operationId(5), 9, now()->addMinute()->timestamp))->handle($service);
        $slot->server()->dissociate();
        $slot->save();
        (new WaitForMinecraftServerStartJob($server->id, $slot->id, $this->operationId(4), 9, now()->addMinute()->timestamp))->handle($service);
        $this->assertSame(MinecraftServerStatus::Starting, $server->refresh()->status);
        Event::assertNotDispatched(MinecraftConsoleSyncRequested::class);
    }

    private function server(): MinecraftServer
    {
        return MinecraftServer::factory()->for(User::factory(), 'owner')->create([
            'status' => MinecraftServerStatus::Starting,
            'operation_id' => $this->operationId(4),
            'last_error' => 'previous error',
        ]);
    }
}
