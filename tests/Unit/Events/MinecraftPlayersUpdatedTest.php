<?php

namespace Tests\Unit\Events;

use App\Events\MinecraftPlayersUpdated;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MinecraftPlayersUpdatedTest extends TestCase
{
    #[DataProvider('playerStates')]
    public function test_broadcasts_current_player_state_now_on_the_server_channel(array $state, array $expected): void
    {
        $event = new MinecraftPlayersUpdated(42, $state);

        $this->assertInstanceOf(ShouldBroadcastNow::class, $event);
        $channel = $event->broadcastOn();
        $this->assertInstanceOf(PrivateChannel::class, $channel);
        $this->assertSame('private-servers.minecraft.42', $channel->name);
        $this->assertSame('minecraft.players.updated', $event->broadcastAs());
        $this->assertSame(['server_id' => 42, ...$expected], $event->broadcastWith());
    }

    public static function playerStates(): array
    {
        $available = [
            'available' => true, 'online' => 2, 'max' => 20,
            'players' => ['Alex', 'Steve'], 'updated_at' => '2026-01-01T00:00:00+00:00',
        ];
        $empty = [
            'available' => true, 'online' => 0, 'max' => 20,
            'players' => [], 'updated_at' => '2026-01-01T00:00:00+00:00',
        ];
        $unavailable = [
            'available' => false, 'online' => null, 'max' => null,
            'players' => null, 'updated_at' => null,
        ];
        $unavailableWithTimestamp = array_replace($unavailable, ['updated_at' => '2026-01-01T00:00:00+00:00']);

        return [
            'players online' => [$available, $available],
            'empty server' => [$empty, $empty],
            'unavailable without prior update' => [$unavailable, $unavailable],
            'unavailable after a prior update' => [$unavailableWithTimestamp, $unavailableWithTimestamp],
            'extra cache fields are excluded' => [[...$available, 'internal' => 'private'], $available],
        ];
    }
}
