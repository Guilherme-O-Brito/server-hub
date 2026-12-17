<?php

namespace Tests\Unit\Listeners;

use App\Events\MinecraftConsoleSyncRequested;
use App\Listeners\PublishMinecraftConsoleSync;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use RuntimeException;
use Tests\TestCase;

class PublishMinecraftConsoleSyncTest extends TestCase
{
    public function test_sync_event_is_registered_to_publish_after_commit(): void
    {
        Event::fake();

        $this->assertInstanceOf(
            ShouldDispatchAfterCommit::class,
            new MinecraftConsoleSyncRequested(42)
        );
        Event::assertListening(
            MinecraftConsoleSyncRequested::class,
            PublishMinecraftConsoleSync::class.'@handle'
        );
    }

    public function test_handle_publishes_the_server_id_to_the_configured_channel(): void
    {
        config(['minecraftconsole.redis_channel' => 'minecraft-console:control']);

        Redis::shouldReceive('publish')
            ->once()
            ->with('minecraft-console:control', '{"server_id":42}')
            ->andReturn(1);

        (new PublishMinecraftConsoleSync())->handle(new MinecraftConsoleSyncRequested(42));
    }

    public function test_handle_logs_redis_publish_failures_without_rethrowing(): void
    {
        Redis::shouldReceive('publish')
            ->once()
            ->andThrow(new RuntimeException('Redis unavailable'));

        Log::shouldReceive('error')
            ->once()
            ->with('Failed to publish Minecraft console synchronization', [
                'server_id' => 42,
                'exception' => RuntimeException::class,
            ]);

        (new PublishMinecraftConsoleSync())->handle(new MinecraftConsoleSyncRequested(42));
    }
}
