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

    private function createServer(MinecraftServerStatus $status = MinecraftServerStatus::Running): MinecraftServer
    {
        $owner = User::factory()->create();

        return MinecraftServer::factory()
            ->for($owner, 'owner')
            ->create(['status' => $status]);
    }
}
