<?php

namespace Tests\Unit\Services\Minecraft;

use Amp\Cancellation;
use App\Events\MinecraftPlayersUpdated;
use App\Services\Minecraft\MinecraftPlayersCache;
use App\Services\Minecraft\MinecraftQueryManager;
use App\Services\Minecraft\MinecraftQueryService;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Contracts\Debug\ExceptionHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

use function Amp\delay;

class MinecraftQueryManagerTest extends TestCase
{
    private const RESULT = ['online' => 1, 'max' => 20, 'players' => ['Alex']];

    private const STATE = [
        'available' => true, 'online' => 1, 'max' => 20,
        'players' => ['Alex'], 'updated_at' => '2026-01-01T00:00:00+00:00',
    ];

    public function test_start_is_idempotent_tracks_servers_and_stop_all_cancels_them(): void
    {
        Event::fake();
        $query = $this->mock(MinecraftQueryService::class);
        $query->shouldReceive('query')->never();
        $cache = $this->mock(MinecraftPlayersCache::class);
        $cache->shouldReceive('forget')->once()->with(1);
        $cache->shouldReceive('forget')->once()->with(2);
        $cache->shouldNotReceive('get');
        $manager = new MinecraftQueryManager($query, $cache);

        $manager->start(1, 'first');
        $manager->start(1, 'duplicate');
        $manager->start(2, 'second');
        $this->assertTrue($manager->isMonitoring(1));
        $this->assertSame([1, 2], $manager->getMonitoredServerIds());

        $manager->stopAll();
        delay(0.001);
        $this->assertFalse($manager->isMonitoring(1));
        $this->assertSame([], $manager->getMonitoredServerIds());
        Event::assertNotDispatched(MinecraftPlayersUpdated::class);
    }

    public function test_successful_queries_publish_initial_and_changed_states_only(): void
    {
        Event::fake();
        $query = $this->mock(MinecraftQueryService::class);
        $cache = $this->mock(MinecraftPlayersCache::class);
        $manager = new MinecraftQueryManager($query, $cache, 0.001, 3.5);
        $calls = 0;
        $query->shouldReceive('query')->times(4)->withArgs(
            fn ($host, $port, $timeout, $cancellation) => $host === 'example.test'
                && $port === 25570 && $timeout === 3.5 && $cancellation instanceof Cancellation
        )
            ->andReturnUsing(function () use (&$calls, $manager): array {
                if (++$calls === 4) {
                    $manager->stop(7, false);
                }
                return self::RESULT;
            });
        $cache->shouldReceive('update')->times(3)->with(7, self::RESULT)->andReturn(false, false, true);
        $cache->shouldReceive('get')->twice()->with(7)->andReturn(self::STATE);
        $cache->shouldReceive('forget')->once()->with(7);

        $manager->start(7, 'example.test', 25570);
        delay(0.03);

        $this->assertFalse($manager->isMonitoring(7));
        Event::assertDispatchedTimes(MinecraftPlayersUpdated::class, 2);
        Event::assertDispatched(MinecraftPlayersUpdated::class, fn ($event) => $event->broadcastWith() === ['server_id' => 7, ...self::STATE]);
    }

    public function test_failed_query_marks_unavailable_and_publishes_it(): void
    {
        Event::fake();
        $query = $this->mock(MinecraftQueryService::class);
        $cache = $this->mock(MinecraftPlayersCache::class);
        $manager = new MinecraftQueryManager($query, $cache, 0.001);
        $calls = 0;
        $query->shouldReceive('query')->twice()->andReturnUsing(function () use (&$calls, $manager): array {
            if (++$calls === 2) {
                $manager->stop(7, false);
                return self::RESULT;
            }
            throw new RuntimeException('query failed');
        });
        $unavailable = ['available' => false, 'online' => null, 'max' => null, 'players' => null, 'updated_at' => null];
        $cache->shouldReceive('markUnavailable')->once()->with(7)->andReturnTrue();
        $cache->shouldReceive('get')->once()->with(7)->andReturn($unavailable);
        $cache->shouldReceive('forget')->once()->with(7);
        Log::shouldReceive('debug')->once()->with('Minecraft query failed.', ['server_id' => 7, 'exception' => 'query failed']);

        $manager->start(7, 'example.test');
        delay(0.02);

        Event::assertDispatched(MinecraftPlayersUpdated::class, fn ($event) => $event->broadcastWith() === ['server_id' => 7, ...$unavailable]);
    }

    public function test_query_recovery_publishes_available_state_after_an_unavailable_result(): void
    {
        Event::fake();
        $query = $this->mock(MinecraftQueryService::class);
        $cache = $this->mock(MinecraftPlayersCache::class);
        $manager = new MinecraftQueryManager($query, $cache, 0.001);
        $calls = 0;
        $query->shouldReceive('query')->times(3)->andReturnUsing(function () use (&$calls, $manager): array {
            if (++$calls === 1) {
                throw new RuntimeException('offline');
            }
            if ($calls === 3) {
                $manager->stop(7, false);
            }
            return self::RESULT;
        });
        $unavailable = ['available' => false, 'online' => null, 'max' => null, 'players' => null, 'updated_at' => null];
        $cache->shouldReceive('markUnavailable')->once()->with(7)->andReturnTrue();
        $cache->shouldReceive('update')->once()->with(7, self::RESULT)->andReturnTrue();
        $cache->shouldReceive('get')->twice()->with(7)->andReturn($unavailable, self::STATE);
        $cache->shouldReceive('forget')->once()->with(7);
        Log::shouldReceive('debug')->once()->with('Minecraft query failed.', ['server_id' => 7, 'exception' => 'offline']);

        $manager->start(7, 'example.test');
        delay(0.02);

        Event::assertDispatchedTimes(MinecraftPlayersUpdated::class, 2);
        Event::assertDispatched(MinecraftPlayersUpdated::class, fn ($event) => $event->broadcastWith() === ['server_id' => 7, ...$unavailable]);
        Event::assertDispatched(MinecraftPlayersUpdated::class, fn ($event) => $event->broadcastWith() === ['server_id' => 7, ...self::STATE]);
    }

    #[DataProvider('cacheOperations')]
    public function test_cache_failure_retries_and_keeps_broadcast_pending(string $operation): void
    {
        Event::fake();
        $query = $this->mock(MinecraftQueryService::class);
        $cache = $this->mock(MinecraftPlayersCache::class);
        $manager = new MinecraftQueryManager($query, $cache, 0.001);
        $calls = 0;
        $query->shouldReceive('query')->times(3)->andReturnUsing(function () use (&$calls, $manager, $operation): array {
            if (++$calls === 3) {
                $manager->stop(7, false);
                return self::RESULT;
            }
            if ($operation === 'markUnavailable') {
                throw new RuntimeException('offline');
            }
            return self::RESULT;
        });
        if ($operation === 'markUnavailable') {
            Log::shouldReceive('debug')->twice();
        }
        $cache->shouldReceive($operation)->twice()->andReturnUsing(function () use (&$attempt): bool {
            if (($attempt = ($attempt ?? 0) + 1) === 1) {
                throw new RuntimeException('cache failed');
            }
            return false;
        });
        $cache->shouldReceive('get')->once()->with(7)->andReturn(self::STATE);
        $cache->shouldReceive('forget')->once()->with(7);
        Log::shouldReceive('warning')->once()->with('Minecraft players cache update failed.', ['server_id' => 7, 'exception' => 'cache failed']);

        $manager->start(7, 'example.test');
        delay(0.02);

        Event::assertDispatchedTimes(MinecraftPlayersUpdated::class, 1);
    }

    public static function cacheOperations(): array
    {
        return ['update' => ['update'], 'unavailable' => ['markUnavailable']];
    }

    public function test_failed_broadcast_is_retried_even_when_state_does_not_change(): void
    {
        Event::fake();
        $query = $this->mock(MinecraftQueryService::class);
        $cache = $this->mock(MinecraftPlayersCache::class);
        $manager = new MinecraftQueryManager($query, $cache, 0.001);
        $calls = 0;
        $query->shouldReceive('query')->times(3)->andReturnUsing(function () use (&$calls, $manager): array {
            if (++$calls === 3) {
                $manager->stop(7, false);
            }
            return self::RESULT;
        });
        $cache->shouldReceive('update')->twice()->andReturnFalse();
        $cache->shouldReceive('get')->twice()->andReturnUsing(function () use (&$reads): array {
            if (($reads = ($reads ?? 0) + 1) === 1) {
                throw new RuntimeException('read failed');
            }
            return self::STATE;
        });
        $cache->shouldReceive('forget')->once()->with(7);
        Log::shouldReceive('warning')->once()->with('Minecraft players broadcast failed.', ['server_id' => 7, 'exception' => 'read failed']);

        $manager->start(7, 'example.test');
        delay(0.02);

        Event::assertDispatchedTimes(MinecraftPlayersUpdated::class, 1);
    }

    #[DataProvider('broadcastOptions')]
    public function test_stop_forgets_cache_and_optionally_broadcasts_even_when_not_monitoring(bool $broadcast): void
    {
        Event::fake();
        $query = $this->mock(MinecraftQueryService::class);
        $cache = $this->mock(MinecraftPlayersCache::class);
        $cache->shouldReceive('forget')->once()->with(7);
        $cache->shouldReceive('get')->times($broadcast ? 1 : 0)->with(7)->andReturn(self::STATE);
        $manager = new MinecraftQueryManager($query, $cache);

        $manager->stop(7, $broadcast);

        Event::assertDispatchedTimes(MinecraftPlayersUpdated::class, $broadcast ? 1 : 0);
        $this->assertFalse($manager->isMonitoring(7));
    }

    public static function broadcastOptions(): array
    {
        return ['broadcast' => [true], 'silent' => [false]];
    }

    public function test_stop_does_not_broadcast_when_forgetting_cache_fails(): void
    {
        Event::fake();
        $query = $this->mock(MinecraftQueryService::class);
        $cache = $this->mock(MinecraftPlayersCache::class);
        $cache->shouldReceive('forget')->once()->with(7)->andThrow(new RuntimeException('delete failed'));
        $cache->shouldNotReceive('get');
        Log::shouldReceive('warning')->once()->with('Minecraft players cache removal failed.', ['server_id' => 7, 'exception' => 'delete failed']);
        $manager = new MinecraftQueryManager($query, $cache);
        $manager->start(7, 'example.test');

        $manager->stop(7);
        delay(0.001);

        $this->assertFalse($manager->isMonitoring(7));
        Event::assertNotDispatched(MinecraftPlayersUpdated::class);
    }

    public function test_stop_all_can_broadcast_for_each_server(): void
    {
        Event::fake();
        $query = $this->mock(MinecraftQueryService::class);
        $cache = $this->mock(MinecraftPlayersCache::class);
        $cache->shouldReceive('forget')->once()->with(1);
        $cache->shouldReceive('forget')->once()->with(2);
        $cache->shouldReceive('get')->once()->with(1)->andReturn(self::STATE);
        $cache->shouldReceive('get')->once()->with(2)->andReturn(self::STATE);
        $manager = new MinecraftQueryManager($query, $cache);
        $manager->start(1, 'first');
        $manager->start(2, 'second');

        $manager->stopAll(true);
        delay(0.001);

        $this->assertSame([], $manager->getMonitoredServerIds());
        Event::assertDispatchedTimes(MinecraftPlayersUpdated::class, 2);
    }

    public function test_stopped_query_cannot_overwrite_a_restarted_monitor(): void
    {
        Event::fake();
        $query = $this->mock(MinecraftQueryService::class);
        $cache = $this->mock(MinecraftPlayersCache::class);
        $manager = new MinecraftQueryManager($query, $cache, 0.001);
        $query->shouldReceive('query')->twice()->andReturnUsing(function (string $host) use ($manager): array {
            if ($host === 'old') {
                $manager->stop(7, false);
                $manager->start(7, 'new');
            } else {
                $manager->stop(7, false);
            }
            return self::RESULT;
        });
        $cache->shouldReceive('forget')->twice()->with(7);
        $cache->shouldNotReceive('update');
        $cache->shouldNotReceive('get');

        $manager->start(7, 'old');
        delay(0.02);

        $this->assertFalse($manager->isMonitoring(7));
        Event::assertNotDispatched(MinecraftPlayersUpdated::class);
    }

    public function test_unexpected_error_is_reported_and_monitor_is_removed(): void
    {
        $query = $this->mock(MinecraftQueryService::class);
        $cache = $this->mock(MinecraftPlayersCache::class);
        $error = new \Error('unexpected error');
        $query->shouldReceive('query')->once()->andThrow($error);
        $cache->shouldNotReceive('update');
        $this->mock(ExceptionHandler::class)->shouldReceive('report')->once()->with($error);
        $manager = new MinecraftQueryManager($query, $cache);

        $manager->start(7, 'example.test');
        delay(0.01);

        $this->assertFalse($manager->isMonitoring(7));
        $this->assertSame([], $manager->getMonitoredServerIds());
    }

    public function test_cancelling_an_in_flight_query_does_not_mark_server_unavailable_or_report_failure(): void
    {
        Event::fake();
        $query = $this->mock(MinecraftQueryService::class);
        $cache = $this->mock(MinecraftPlayersCache::class);
        $manager = new MinecraftQueryManager($query, $cache);
        $query->shouldReceive('query')->once()->withArgs(
            fn ($host, $port, $timeout, $cancellation) => $host === 'example.test'
                && $port === 25565 && $timeout === 2.0 && $cancellation instanceof Cancellation
        )->andReturnUsing(function ($host, $port, $timeout, Cancellation $cancellation) use ($manager): array {
            $manager->stop(7, false);
            $cancellation->throwIfRequested();
            return self::RESULT;
        });
        $cache->shouldReceive('forget')->once()->with(7);
        $cache->shouldNotReceive('markUnavailable');
        $cache->shouldNotReceive('update');
        Log::shouldReceive('debug')->never();
        $this->mock(ExceptionHandler::class)->shouldNotReceive('report');

        $manager->start(7, 'example.test');
        delay(0.01);

        $this->assertFalse($manager->isMonitoring(7));
        Event::assertNotDispatched(MinecraftPlayersUpdated::class);
    }
}
