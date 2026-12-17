<?php

namespace Tests\Unit\Events;

use App\enums\MinecraftServerStatus;
use App\Events\MinecraftConsoleOutput;
use App\Models\MinecraftServer;
use App\Models\User;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Tests\TestCase;

class MinecraftConsoleOutputTest extends TestCase
{
    use RefreshDatabase;

    public function test_broadcasts_output_now_to_the_server_console_channel_with_expected_payload(): void
    {
        $event = new MinecraftConsoleOutput(42, 'stderr', 'server warning');

        $this->assertInstanceOf(ShouldBroadcastNow::class, $event);
        $this->assertSame('minecraft.console.output', $event->broadcastAs());
        $this->assertSame([
            'private-servers.minecraft.42.console',
        ], array_map(
            fn (PrivateChannel $channel) => $channel->name,
            $event->broadcastOn()
        ));
        $this->assertSame([
            'server_id' => 42,
            'type' => 'stderr',
            'message' => 'server warning',
        ], $event->broadcastWith());
    }

    public function test_only_the_server_owner_can_subscribe_to_the_console_channel(): void
    {
        $owner = User::factory()->create();
        $admin = User::factory()->create();
        $unrelatedUser = User::factory()->create();
        $server = MinecraftServer::factory()
            ->for($owner, 'owner')
            ->create(['status' => MinecraftServerStatus::Running]);
        $server->admins()->attach($admin);
        $channelCallback = Broadcast::getChannels()->get(
            'servers.minecraft.{minecraftServer}.console'
        );

        $this->assertTrue($channelCallback($owner, $server));
        $this->assertFalse($channelCallback($admin, $server));
        $this->assertFalse($channelCallback($unrelatedUser, $server));
    }
}
