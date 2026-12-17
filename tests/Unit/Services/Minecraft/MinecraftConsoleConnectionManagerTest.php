<?php

namespace Tests\Unit\Services\Minecraft;

use Amp\Cancellation;
use Amp\Websocket\Client\WebsocketConnection;
use App\enums\MinecraftServerStatus;
use App\Events\MinecraftConsoleOutput;
use App\Models\MinecraftServer;
use App\Models\User;
use App\Services\Minecraft\MinecraftConsoleConnectionManager;
use App\Services\Minecraft\MinecraftConsoleService;
use App\Services\Minecraft\MinecraftRconCredentialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class MinecraftConsoleConnectionManagerTest extends TestCase
{
    use RefreshDatabase;

    public function test_sync_all_caches_each_server_password_for_its_session_reconnects(): void
    {
        Event::fake();

        config([
            'minecraftconsole.reconnect_initial_delay' => 0.001,
            'minecraftconsole.reconnect_max_delay' => 0.001,
        ]);

        $firstServer = $this->createServer();
        $secondServer = $this->createServer();
        $hosts = [
            $firstServer->id => "{$firstServer->getServiceName()}.games.svc.cluster.local",
            $secondServer->id => "{$secondServer->getServiceName()}.games.svc.cluster.local",
        ];
        $passwords = [
            $firstServer->id => 'first-server-password',
            $secondServer->id => 'second-server-password',
        ];
        $connections = [
            $firstServer->id => $this->createMock(WebsocketConnection::class),
            $secondServer->id => $this->createMock(WebsocketConnection::class),
        ];
        $connectAttempts = array_fill_keys(array_keys($hosts), 0);
        $listenAttempts = array_fill_keys(array_keys($hosts), 0);

        $credentials = $this->createMock(MinecraftRconCredentialService::class);
        $credentials->expects($this->exactly(2))
            ->method('readRconSecret')
            ->willReturnCallback(function (MinecraftServer $server) use ($passwords): string {
                return $passwords[$server->id];
            });

        $manager = null;
        $console = $this->createMock(MinecraftConsoleService::class);
        $console->expects($this->exactly(4))
            ->method('connect')
            ->with(
                $this->callback(fn (string $host): bool => in_array($host, $hosts, true)),
                $this->callback(fn (string $password): bool => in_array($password, $passwords, true)),
                $this->isInstanceOf(Cancellation::class)
            )
            ->willReturnCallback(function (string $host, string $password) use (
                $hosts,
                $passwords,
                $connections,
                &$connectAttempts
            ): WebsocketConnection {
                $serverId = array_search($host, $hosts, true);
                $this->assertNotFalse($serverId);
                $this->assertSame($passwords[$serverId], $password);
                $connectAttempts[$serverId]++;

                return $connections[$serverId];
            });
        $console->expects($this->exactly(4))
            ->method('listen')
            ->willReturnCallback(function (WebsocketConnection $connection, callable $onOutput) use (
                $connections,
                &$listenAttempts,
                &$manager
            ): void {
                $serverId = array_search($connection, $connections, true);
                $this->assertNotFalse($serverId);
                $listenAttempts[$serverId]++;

                if ($listenAttempts[$serverId] === 1) {
                    $onOutput('stdout', "console output for server {$serverId}");
                }

                if ($listenAttempts[$serverId] === 2) {
                    MinecraftServer::query()
                        ->whereKey($serverId)
                        ->update(['status' => MinecraftServerStatus::Stopped]);

                    $manager->sync($serverId);
                }
            });
        $console->expects($this->exactly(4))
            ->method('disconnect');

        $manager = new MinecraftConsoleConnectionManager($console, $credentials);
        $manager->syncAll();

        \Amp\delay(0.05);
        $manager->shutdown();

        $expectedAttempts = array_fill_keys(array_keys($hosts), 2);
        $this->assertSame($expectedAttempts, $connectAttempts);
        $this->assertSame($expectedAttempts, $listenAttempts);
        Event::assertDispatchedTimes(MinecraftConsoleOutput::class, 2);
        Event::assertDispatched(
            MinecraftConsoleOutput::class,
            fn (MinecraftConsoleOutput $event) => $event->serverId === $firstServer->id
                && $event->type === 'stdout'
                && $event->message === "console output for server {$firstServer->id}"
        );
        Event::assertDispatched(
            MinecraftConsoleOutput::class,
            fn (MinecraftConsoleOutput $event) => $event->serverId === $secondServer->id
                && $event->type === 'stdout'
                && $event->message === "console output for server {$secondServer->id}"
        );
    }

    public function test_sync_does_not_start_a_session_for_a_stopped_server(): void
    {
        Event::fake();

        $server = $this->createServer(MinecraftServerStatus::Stopped);
        $console = $this->createMock(MinecraftConsoleService::class);
        $console->expects($this->never())->method('connect');
        $credentials = $this->createMock(MinecraftRconCredentialService::class);
        $credentials->expects($this->never())->method('readRconSecret');

        $manager = new MinecraftConsoleConnectionManager($console, $credentials);
        $manager->sync($server->id);
        $manager->shutdown();

        $this->assertSame(MinecraftServerStatus::Stopped, $server->refresh()->status);
    }

    public function test_repeated_sync_and_sync_all_calls_do_not_open_duplicate_sessions(): void
    {
        Event::fake();

        $server = $this->createServer(MinecraftServerStatus::Starting);
        $connection = $this->createMock(WebsocketConnection::class);

        $credentials = $this->createMock(MinecraftRconCredentialService::class);
        $credentials->expects($this->once())
            ->method('readRconSecret')
            ->with($this->callback(fn (MinecraftServer $candidate) => $candidate->is($server)))
            ->willReturn('server-password');

        $console = $this->createMock(MinecraftConsoleService::class);
        $console->expects($this->once())
            ->method('connect')
            ->with(
                "{$server->getServiceName()}.games.svc.cluster.local",
                'server-password',
                $this->isInstanceOf(Cancellation::class)
            )
            ->willReturn($connection);
        $console->expects($this->once())
            ->method('listen')
            ->willReturnCallback(function (WebsocketConnection $connection, callable $onOutput, Cancellation $cancellation): void {
                \Amp\delay(30, cancellation: $cancellation);
            });
        $console->expects($this->once())
            ->method('disconnect')
            ->with($connection);

        $manager = new MinecraftConsoleConnectionManager($console, $credentials);
        $manager->sync($server->id);
        $manager->sync($server->id);
        $manager->syncAll();

        \Amp\delay(0.01);
        $manager->shutdown();
    }

    public function test_sync_all_disconnects_sessions_for_stopped_and_deleted_servers(): void
    {
        Event::fake();

        $stoppedServer = $this->createServer();
        $deletedServer = $this->createServer();
        $connections = [
            $this->createMock(WebsocketConnection::class),
            $this->createMock(WebsocketConnection::class),
        ];
        $connectCalls = 0;

        $credentials = $this->createMock(MinecraftRconCredentialService::class);
        $credentials->expects($this->exactly(2))
            ->method('readRconSecret')
            ->willReturn('server-password');

        $console = $this->createMock(MinecraftConsoleService::class);
        $console->expects($this->exactly(2))
            ->method('connect')
            ->willReturnCallback(function () use (&$connectCalls, $connections): WebsocketConnection {
                $connection = $connections[min($connectCalls, count($connections) - 1)];
                $connectCalls++;

                return $connection;
            });
        $console->expects($this->exactly(2))
            ->method('listen')
            ->willReturnCallback(function (WebsocketConnection $connection, callable $onOutput, Cancellation $cancellation): void {
                \Amp\delay(30, cancellation: $cancellation);
            });
        $console->expects($this->exactly(2))
            ->method('disconnect');

        $manager = new MinecraftConsoleConnectionManager($console, $credentials);
        $manager->syncAll();
        \Amp\delay(0.01);

        MinecraftServer::query()
            ->whereKey($stoppedServer->id)
            ->update(['status' => MinecraftServerStatus::Stopped]);
        $deletedServer->delete();

        $manager->syncAll();
        \Amp\delay(0.01);
        $manager->shutdown();

        $this->assertSame(2, $connectCalls);
        $this->assertDatabaseMissing('minecraft_servers', ['id' => $deletedServer->id]);
    }

    public function test_sync_restarts_a_cancelled_session_if_the_server_becomes_active_again(): void
    {
        Event::fake();

        $server = $this->createServer();
        $connections = [
            $this->createMock(WebsocketConnection::class),
            $this->createMock(WebsocketConnection::class),
        ];
        $connectCalls = 0;
        $listenCalls = 0;
        $activeListeners = 0;
        $maxConcurrentListeners = 0;

        $credentials = $this->createMock(MinecraftRconCredentialService::class);
        $credentials->expects($this->exactly(2))
            ->method('readRconSecret')
            ->willReturn('server-password');

        $console = $this->createMock(MinecraftConsoleService::class);
        $console->expects($this->exactly(2))
            ->method('connect')
            ->willReturnCallback(function () use (&$connectCalls, $connections): WebsocketConnection {
                $connection = $connections[min($connectCalls, count($connections) - 1)];
                $connectCalls++;

                return $connection;
            });
        $console->expects($this->exactly(2))
            ->method('listen')
            ->willReturnCallback(function (WebsocketConnection $connection, callable $onOutput, Cancellation $cancellation) use (
                &$listenCalls,
                &$activeListeners,
                &$maxConcurrentListeners
            ): void {
                $listenCalls++;
                $activeListeners++;
                $maxConcurrentListeners = max($maxConcurrentListeners, $activeListeners);

                try {
                    \Amp\delay(30, cancellation: $cancellation);
                } finally {
                    $activeListeners--;
                }
            });
        $console->expects($this->exactly(2))
            ->method('disconnect');

        $manager = new MinecraftConsoleConnectionManager($console, $credentials);
        $manager->sync($server->id);
        \Amp\delay(0.01);

        MinecraftServer::query()
            ->whereKey($server->id)
            ->update(['status' => MinecraftServerStatus::Stopped]);
        $manager->sync($server->id);

        MinecraftServer::query()
            ->whereKey($server->id)
            ->update(['status' => MinecraftServerStatus::Running]);
        $manager->sync($server->id);

        \Amp\delay(0.01);
        $manager->shutdown();

        $this->assertSame(2, $connectCalls);
        $this->assertSame(2, $listenCalls);
        $this->assertSame(1, $maxConcurrentListeners);
    }

    public function test_shutdown_cancels_sessions_and_prevents_later_sync_calls_from_reconnecting(): void
    {
        Event::fake();

        $server = $this->createServer();
        $connection = $this->createMock(WebsocketConnection::class);
        $connectCalls = 0;

        $credentials = $this->createMock(MinecraftRconCredentialService::class);
        $credentials->expects($this->once())
            ->method('readRconSecret')
            ->willReturn('server-password');

        $console = $this->createMock(MinecraftConsoleService::class);
        $console->expects($this->once())
            ->method('connect')
            ->willReturnCallback(function () use (&$connectCalls, $connection): WebsocketConnection {
                $connectCalls++;

                return $connection;
            });
        $console->expects($this->once())
            ->method('listen')
            ->willReturnCallback(function (WebsocketConnection $connection, callable $onOutput, Cancellation $cancellation): void {
                \Amp\delay(30, cancellation: $cancellation);
            });
        $console->expects($this->once())
            ->method('disconnect')
            ->with($connection);

        $manager = new MinecraftConsoleConnectionManager($console, $credentials);
        $manager->sync($server->id);
        \Amp\delay(0.01);
        $manager->shutdown();

        $manager->sync($server->id);
        $manager->syncAll();
        \Amp\delay(0.01);

        $this->assertSame(1, $connectCalls);
    }

    private function createServer(MinecraftServerStatus $status = MinecraftServerStatus::Running): MinecraftServer
    {
        $owner = User::factory()->create();

        return MinecraftServer::factory()
            ->for($owner, 'owner')
            ->create(['status' => $status]);
    }
}
