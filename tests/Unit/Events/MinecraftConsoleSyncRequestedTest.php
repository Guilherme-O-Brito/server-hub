<?php

namespace Tests\Unit\Events;

use App\Events\MinecraftConsoleSyncRequested;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class MinecraftConsoleSyncRequestedTest extends TestCase
{
    public function test_event_contains_the_server_id_and_is_dispatched_after_commit(): void
    {
        $event = new MinecraftConsoleSyncRequested(42);

        $this->assertInstanceOf(ShouldDispatchAfterCommit::class, $event);
        $this->assertSame(42, $event->serverId);
    }

    public function test_dispatch_carries_the_requested_server_id(): void
    {
        Event::fake();

        MinecraftConsoleSyncRequested::dispatch(42);

        Event::assertDispatched(MinecraftConsoleSyncRequested::class, fn ($event) => $event->serverId === 42);
    }
}
