<?php

namespace Tests\Unit\Events;

use App\Events\ExecutionSlotDeleted;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class ExecutionSlotDeletedTest extends TestCase
{
    public function test_broadcast_targets_the_private_execution_slots_channel_after_commit(): void
    {
        $event = new ExecutionSlotDeleted(42);

        $this->assertInstanceOf(ShouldBroadcast::class, $event);
        $this->assertInstanceOf(ShouldDispatchAfterCommit::class, $event);
        $this->assertSame(['private-execution-slots'], array_map(
            fn (PrivateChannel $channel) => $channel->name,
            $event->broadcastOn()
        ));
        $this->assertSame('slot.deleted', $event->broadcastAs());
        $this->assertSame(['id' => 42], $event->broadcastWith());
    }

    public function test_dispatch_carries_the_deleted_slot_id(): void
    {
        Event::fake();

        ExecutionSlotDeleted::dispatch(42);

        Event::assertDispatched(ExecutionSlotDeleted::class, fn ($event) => $event->slot_id === 42);
    }
}
