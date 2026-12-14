<?php

namespace Tests\Unit\Console\Commands;

use Amp\Redis\Connection\RedisConnection;
use Amp\Redis\Protocol\RedisResponse;
use Amp\Socket\InternetAddress;
use Amp\Socket\Socket;
use Amp\Socket\SocketConnector;
use App\Console\Commands\MinecraftConsoleRelay;
use App\enums\MinecraftServerStatus;
use App\Events\MinecraftPlayersUpdated;
use App\Models\MinecraftServer;
use App\Services\Minecraft\MinecraftConsoleConnectionManager;
use App\Services\Minecraft\MinecraftPlayersCache;
use App\Services\Minecraft\MinecraftQueryLifeCycle;
use App\Services\Minecraft\MinecraftQueryManager;
use App\Services\Minecraft\MinecraftQueryService;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Revolt\EventLoop;
use RuntimeException;
use Tests\TestCase;

use function Amp\delay;
use function Amp\Socket\socketConnector;

class MinecraftConsoleRelayTest extends TestCase
{
    use RefreshDatabase;

    public function test_process_message_synchronizes_console_and_query_for_valid_notification(): void
    {
        $manager = $this->mock(MinecraftConsoleConnectionManager::class);
        $manager->shouldReceive('sync')->once()->with(42);
        $lifecycle = $this->mock(MinecraftQueryLifeCycle::class);
        $lifecycle->shouldReceive('syncServer')->once()->with(42);
        Log::shouldReceive('debug')->once()->with('Synced Minecraft Console', ['server_id' => 42]);

        $this->processMessage('{"server_id":42}', $manager, $lifecycle);
    }

    #[DataProvider('invalidNotifications')]
    public function test_process_message_ignores_invalid_notifications(mixed $message, bool $logsWarning): void
    {
        $manager = $this->mock(MinecraftConsoleConnectionManager::class);
        $manager->shouldNotReceive('sync');
        $lifecycle = $this->mock(MinecraftQueryLifeCycle::class);
        $lifecycle->shouldNotReceive('syncServer');
        Log::shouldReceive('warning')->times($logsWarning ? 1 : 0)->with('Invalid Redis notification for the Console Relay');

        $this->processMessage($message, $manager, $lifecycle);
    }

    public static function invalidNotifications(): array
    {
        return [
            'null' => [null, false],
            'array' => [['server_id' => 42], false],
            'integer' => [42, false],
            'invalid json' => ['{', true],
            'missing id' => ['{}', true],
            'null id' => ['{"server_id":null}', true],
            'zero' => ['{"server_id":0}', true],
            'negative' => ['{"server_id":-1}', true],
            'string id' => ['{"server_id":"42"}', true],
            'decimal id' => ['{"server_id":42.5}', true],
            'boolean id' => ['{"server_id":true}', true],
        ];
    }

    #[DataProvider('syncFailures')]
    public function test_sync_failures_are_logged_and_do_not_prevent_the_other_lifecycle(string $failed): void
    {
        $error = new RuntimeException('sync failed');
        $manager = $this->mock(MinecraftConsoleConnectionManager::class);
        $console = $manager->shouldReceive('sync')->once()->with(42);
        $lifecycle = $this->mock(MinecraftQueryLifeCycle::class);
        $query = $lifecycle->shouldReceive('syncServer')->once()->with(42);
        ($failed === 'console' ? $console : $query)->andThrow($error);
        Log::shouldReceive('error')->once()->with('Minecraft relay lifecycle operation failed.', [
            'operation' => "{$failed}.sync", 'exception' => $error,
        ]);
        Log::shouldReceive('debug')->once()->with('Synced Minecraft Console', ['server_id' => 42]);

        $this->processMessage('{"server_id":42}', $manager, $lifecycle);
    }

    public static function syncFailures(): array
    {
        return ['console' => ['console'], 'query' => ['query']];
    }

    #[DataProvider('reconciliationFailures')]
    public function test_reconciliation_runs_both_lifecycles_even_if_one_fails(?string $failed): void
    {
        $error = new RuntimeException('reconcile failed');
        $consoleCalls = 0;
        $console = function () use (&$consoleCalls, $failed, $error): void {
            $consoleCalls++;
            if ($failed === 'console') {
                throw $error;
            }
        };
        $lifecycle = $this->mock(MinecraftQueryLifeCycle::class);
        $query = $lifecycle->shouldReceive('reconcile')->once();
        if ($failed === 'query') {
            $query->andThrow($error);
        }
        if ($failed !== null) {
            Log::shouldReceive('error')->once()->with('Minecraft relay lifecycle operation failed.', [
                'operation' => "{$failed}.reconcile", 'exception' => $error,
            ]);
        } else {
            Log::shouldReceive('error')->never();
        }

        (new ReflectionMethod(MinecraftConsoleRelay::class, 'reconcileAll'))->invoke(new MinecraftConsoleRelay(), $console, $lifecycle);

        $this->assertSame(1, $consoleCalls);
    }

    public static function reconciliationFailures(): array
    {
        return ['success' => [null], 'console failure' => ['console'], 'query failure' => ['query']];
    }

    public function test_notification_drives_player_monitor_cache_broadcast_and_shutdown(): void
    {
        Event::fake();
        $server = MinecraftServer::factory()->create(['status' => MinecraftServerStatus::Running]);
        $store = new Repository(new ArrayStore());
        Cache::shouldReceive('store')->with('redis')->andReturn($store);
        $query = $this->mock(MinecraftQueryService::class);
        $query->shouldReceive('query')->once()->andReturn(['online' => 2, 'max' => 20, 'players' => ['Alex', 'Steve']]);
        $cache = new MinecraftPlayersCache();
        $queryManager = new MinecraftQueryManager($query, $cache, 60);
        $lifecycle = new MinecraftQueryLifeCycle($queryManager);
        $console = $this->mock(MinecraftConsoleConnectionManager::class);
        $console->shouldReceive('sync')->twice()->with($server->id);

        $this->processMessage(json_encode(['server_id' => $server->id]), $console, $lifecycle);
        delay(0.01);

        $this->assertTrue($queryManager->isMonitoring($server->id));
        $this->assertSame(2, $cache->get($server->id)['online']);
        Event::assertDispatched(MinecraftPlayersUpdated::class, function (MinecraftPlayersUpdated $event) use ($server): bool {
            $payload = $event->broadcastWith();
            return $payload['server_id'] === $server->id && $payload['online'] === 2 && $payload['max'] === 20 && $payload['players'] === ['Alex', 'Steve'];
        });

        $server->update(['status' => MinecraftServerStatus::Stopped]);
        $this->processMessage(json_encode(['server_id' => $server->id]), $console, $lifecycle);
        delay(0.001);

        $this->assertFalse($queryManager->isMonitoring($server->id));
        $this->assertFalse($cache->get($server->id)['available']);
        Event::assertDispatchedTimes(MinecraftPlayersUpdated::class, 2);
        Event::assertDispatched(MinecraftPlayersUpdated::class, function (MinecraftPlayersUpdated $event) use ($server): bool {
            $payload = $event->broadcastWith();
            return $payload['server_id'] === $server->id && $payload['available'] === false && $payload['online'] === null && $payload['max'] === null;
        });
    }

    public function test_command_reconciles_processes_notifications_and_stops_both_managers(): void
    {
        if (!extension_loaded('pcntl') || !extension_loaded('posix')) {
            $this->markTestSkipped('Signal handling requires pcntl and posix.');
        }

        config([
            'database.redis.default' => ['host' => '127.0.0.1', 'port' => 6379],
            'database.redis.options.prefix' => 'test:',
            'minecraftconsole.redis_channel' => 'control',
            'minecraftconsole.redis_reconnect_delay' => 1.0,
            'minecraftconsole.reconciliation_interval' => 60.0,
        ]);
        $console = $this->mock(MinecraftConsoleConnectionManager::class);
        $console->shouldReceive('syncAll')->once();
        $console->shouldReceive('sync')->once()->with(42);
        $console->shouldReceive('shutdown')->once();
        $lifecycle = $this->mock(MinecraftQueryLifeCycle::class);
        $lifecycle->shouldReceive('reconcile')->once();
        $lifecycle->shouldReceive('syncServer')->once()->with(42);
        $queryManager = $this->mock(MinecraftQueryManager::class);
        $queryManager->shouldReceive('stopAll')->once()->with(false);

        $socket = $this->mock(Socket::class);
        $socket->shouldReceive('getRemoteAddress')->once()->andReturn(new InternetAddress('127.0.0.1', 6379));
        $socket->shouldReceive('isClosed')->andReturnFalse();
        $socket->shouldReceive('write')->once()->with("*2\r\n$9\r\nSUBSCRIBE\r\n$12\r\ntest:control\r\n");
        $socket->shouldReceive('close')->zeroOrMoreTimes();
        $reads = 0;
        $socket->shouldReceive('read')->andReturnUsing(function () use (&$reads): ?string {
            if (++$reads === 1) {
                return "*3\r\n$9\r\nsubscribe\r\n$12\r\ntest:control\r\n:1\r\n"
                    ."*3\r\n$7\r\nmessage\r\n$12\r\ntest:control\r\n$16\r\n{\"server_id\":42}\r\n";
            }
            delay(0.05);
            return null;
        });
        $connector = $this->mock(SocketConnector::class);
        $connector->shouldReceive('connect')->once()->andReturn($socket);
        $originalConnector = socketConnector();
        socketConnector($connector);
        $signal = EventLoop::delay(0.02, fn () => posix_kill(getmypid(), SIGTERM));

        try {
            $this->artisan('minecraft:console-relay')->assertExitCode(0);
        } finally {
            EventLoop::cancel($signal);
            socketConnector($originalConnector);
        }
    }

    #[DataProvider('authenticationCases')]
    public function test_authentication_uses_redis_credentials_when_provided(array $config, array $arguments): void
    {
        $connection = $this->mock(RedisConnection::class);
        if ($arguments === []) {
            $connection->shouldNotReceive('send');
            $connection->shouldNotReceive('receive');
        } else {
            $response = $this->mock(RedisResponse::class);
            $response->shouldReceive('unwrap')->once()->andReturn('OK');
            $connection->shouldReceive('send')->once()->with(...$arguments);
            $connection->shouldReceive('receive')->once()->andReturn($response);
        }

        (new ReflectionMethod(MinecraftConsoleRelay::class, 'authenticate'))->invoke(new MinecraftConsoleRelay(), $connection, $config);
    }

    public static function authenticationCases(): array
    {
        return [
            'no credentials' => [[], []],
            'password' => [['password' => 'secret'], ['AUTH', 'secret']],
            'username and password' => [['username' => 'user', 'password' => 'secret'], ['AUTH', 'user', 'secret']],
            'username without password' => [['username' => 'user'], ['AUTH', 'user', '']],
        ];
    }

    public function test_authentication_rejects_a_non_ok_response(): void
    {
        $connection = $this->mock(RedisConnection::class);
        $connection->shouldReceive('send')->once()->with('AUTH', 'secret');
        $connection->shouldReceive('receive')->once()->andReturnNull();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Redis authentication refused.');
        (new ReflectionMethod(MinecraftConsoleRelay::class, 'authenticate'))->invoke(new MinecraftConsoleRelay(), $connection, ['password' => 'secret']);
    }

    private function processMessage(mixed $message, MinecraftConsoleConnectionManager $manager, MinecraftQueryLifeCycle $lifecycle): void
    {
        (new ReflectionMethod(MinecraftConsoleRelay::class, 'processMessage'))->invoke(new MinecraftConsoleRelay(), $message, $manager, $lifecycle);
    }
}
