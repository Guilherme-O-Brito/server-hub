<?php

namespace Tests\Unit\Services\Minecraft;

use App\enums\MinecraftServerStatus;
use App\Models\MinecraftServer;
use App\Services\Minecraft\MinecraftQueryLifeCycle;
use App\Services\Minecraft\MinecraftQueryManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class MinecraftQueryLifeCycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_sync_starts_a_running_server_with_its_resolved_host_and_query_port(): void
    {
        $server = MinecraftServer::factory()->create(['status' => MinecraftServerStatus::Running]);
        $manager = $this->mock(MinecraftQueryManager::class);
        $manager->shouldReceive('isMonitoring')->once()->with($server->id)->andReturnFalse();
        $manager->shouldReceive('start')->once()->with($server->id, 'minecraft.internal', 25565);
        $manager->shouldNotReceive('stop');
        $resolved = 0;

        (new MinecraftQueryLifeCycle($manager))->syncServer($server->id, function (MinecraftServer $candidate) use ($server, &$resolved): string {
            $this->assertTrue($candidate->is($server));
            $this->assertSame(MinecraftServerStatus::Running, $candidate->status);
            $resolved++;

            return 'minecraft.internal';
        });

        $this->assertSame(1, $resolved);
    }

    public function test_sync_does_not_resolve_or_restart_an_already_monitored_running_server(): void
    {
        $server = MinecraftServer::factory()->create(['status' => MinecraftServerStatus::Running]);
        $manager = $this->mock(MinecraftQueryManager::class);
        $manager->shouldReceive('isMonitoring')->once()->with($server->id)->andReturnTrue();
        $manager->shouldNotReceive('start');
        $manager->shouldNotReceive('stop');

        (new MinecraftQueryLifeCycle($manager))->syncServer($server->id, fn () => $this->fail('Host must not be resolved.'));
    }

    #[DataProvider('nonRunningStatuses')]
    public function test_sync_stops_a_non_running_server_and_broadcasts_when_it_was_monitored(MinecraftServerStatus $status): void
    {
        $server = MinecraftServer::factory()->create(['status' => $status]);
        $manager = $this->mock(MinecraftQueryManager::class);
        $manager->shouldReceive('isMonitoring')->once()->with($server->id)->andReturnTrue();
        $manager->shouldReceive('stop')->once()->with($server->id, true);
        $manager->shouldNotReceive('start');

        (new MinecraftQueryLifeCycle($manager))->syncServer($server->id, fn () => $this->fail('Host must not be resolved.'));
    }

    public static function nonRunningStatuses(): array
    {
        $cases = [];
        foreach (MinecraftServerStatus::cases() as $status) {
            if ($status !== MinecraftServerStatus::Running) {
                $cases[$status->name] = [$status];
            }
        }

        return $cases;
    }

    public function test_sync_stops_a_non_running_unmonitored_server_without_broadcast(): void
    {
        $server = MinecraftServer::factory()->create(['status' => MinecraftServerStatus::Stopped]);
        $manager = $this->mock(MinecraftQueryManager::class);
        $manager->shouldReceive('isMonitoring')->once()->with($server->id)->andReturnFalse();
        $manager->shouldReceive('stop')->once()->with($server->id, false);
        $manager->shouldNotReceive('start');

        (new MinecraftQueryLifeCycle($manager))->syncServer($server->id, fn () => $this->fail('Host must not be resolved.'));
    }

    #[DataProvider('monitoringStates')]
    public function test_sync_stops_a_missing_server_with_broadcast_matching_its_monitoring_state(bool $monitoring): void
    {
        $manager = $this->mock(MinecraftQueryManager::class);
        $manager->shouldReceive('isMonitoring')->once()->with(999)->andReturn($monitoring);
        $manager->shouldReceive('stop')->once()->with(999, $monitoring);
        $manager->shouldNotReceive('start');

        (new MinecraftQueryLifeCycle($manager))->syncServer(999, fn () => $this->fail('Host must not be resolved.'));
    }

    public static function monitoringStates(): array
    {
        return ['monitored' => [true], 'not monitored' => [false]];
    }

    public function test_reconcile_stops_stale_monitors_and_starts_only_unmonitored_running_servers(): void
    {
        $existing = MinecraftServer::factory()->create(['status' => MinecraftServerStatus::Running]);
        $new = MinecraftServer::factory()->create(['status' => MinecraftServerStatus::Running]);
        $stopped = MinecraftServer::factory()->create(['status' => MinecraftServerStatus::Stopped]);
        $missingId = $stopped->id + 1000;
        $manager = $this->mock(MinecraftQueryManager::class);
        $manager->shouldReceive('getMonitoredServerIds')->once()->andReturn([$existing->id, $stopped->id, $missingId]);
        $manager->shouldReceive('stop')->once()->with($stopped->id)->ordered();
        $manager->shouldReceive('stop')->once()->with($missingId)->ordered();
        $manager->shouldReceive('isMonitoring')->once()->with($existing->id)->andReturnTrue();
        $manager->shouldReceive('isMonitoring')->once()->with($new->id)->andReturnFalse();
        $manager->shouldReceive('start')->once()->with($new->id, 'new.example', 25565)->ordered();
        $resolved = [];

        (new MinecraftQueryLifeCycle($manager))->reconcile(function (MinecraftServer $candidate) use (&$resolved): string {
            $resolved[] = $candidate->id;
            return 'new.example';
        });

        $this->assertSame([$new->id], $resolved);
    }

    public function test_reconcile_with_no_running_servers_stops_all_monitors(): void
    {
        $server = MinecraftServer::factory()->create(['status' => MinecraftServerStatus::Starting]);
        $manager = $this->mock(MinecraftQueryManager::class);
        $manager->shouldReceive('getMonitoredServerIds')->once()->andReturn([$server->id, 999]);
        $manager->shouldReceive('stop')->once()->with($server->id);
        $manager->shouldReceive('stop')->once()->with(999);
        $manager->shouldNotReceive('start');
        $manager->shouldNotReceive('isMonitoring');

        (new MinecraftQueryLifeCycle($manager))->reconcile(fn () => $this->fail('Host must not be resolved.'));
    }

    public function test_reconcile_with_no_running_or_monitored_servers_does_nothing(): void
    {
        $manager = $this->mock(MinecraftQueryManager::class);
        $manager->shouldReceive('getMonitoredServerIds')->once()->andReturn([]);
        $manager->shouldNotReceive('stop');
        $manager->shouldNotReceive('start');
        $manager->shouldNotReceive('isMonitoring');

        (new MinecraftQueryLifeCycle($manager))->reconcile(fn () => $this->fail('Host must not be resolved.'));
    }

    #[DataProvider('synchronizationOperations')]
    public function test_host_resolution_failure_propagates_without_starting_monitor(string $operation): void
    {
        $server = MinecraftServer::factory()->create(['status' => MinecraftServerStatus::Running]);
        $manager = $this->mock(MinecraftQueryManager::class);
        if ($operation === 'reconcile') {
            $manager->shouldReceive('getMonitoredServerIds')->once()->andReturn([]);
        }
        $manager->shouldReceive('isMonitoring')->once()->with($server->id)->andReturnFalse();
        $manager->shouldNotReceive('start');
        $manager->shouldNotReceive('stop');
        $lifecycle = new MinecraftQueryLifeCycle($manager);
        $resolver = fn () => throw new RuntimeException('host resolution failed');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('host resolution failed');
        if ($operation === 'syncServer') {
            $lifecycle->syncServer($server->id, $resolver);
        } else {
            $lifecycle->reconcile($resolver);
        }
    }

    public static function synchronizationOperations(): array
    {
        return ['individual' => ['syncServer'], 'all servers' => ['reconcile']];
    }

    public function test_manager_failure_during_stop_is_propagated(): void
    {
        $manager = $this->mock(MinecraftQueryManager::class);
        $manager->shouldReceive('isMonitoring')->once()->with(999)->andReturnTrue();
        $manager->shouldReceive('stop')->once()->with(999, true)->andThrow(new RuntimeException('stop failed'));
        $manager->shouldNotReceive('start');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('stop failed');
        (new MinecraftQueryLifeCycle($manager))->syncServer(999, fn () => $this->fail('Host must not be resolved.'));
    }

    #[DataProvider('synchronizationOperations')]
    public function test_manager_failure_during_start_is_propagated(string $operation): void
    {
        $server = MinecraftServer::factory()->create(['status' => MinecraftServerStatus::Running]);
        $manager = $this->mock(MinecraftQueryManager::class);
        if ($operation === 'reconcile') {
            $manager->shouldReceive('getMonitoredServerIds')->once()->andReturn([]);
        }
        $manager->shouldReceive('isMonitoring')->once()->with($server->id)->andReturnFalse();
        $manager->shouldReceive('start')->once()->with($server->id, 'minecraft.internal', 25565)
            ->andThrow(new RuntimeException('start failed'));
        $lifecycle = new MinecraftQueryLifeCycle($manager);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('start failed');
        if ($operation === 'syncServer') {
            $lifecycle->syncServer($server->id, fn () => 'minecraft.internal');
        } else {
            $lifecycle->reconcile(fn () => 'minecraft.internal');
        }
    }
}
