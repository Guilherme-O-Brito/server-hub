<?php

namespace App\Events\Minecraft;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

class MinecraftPlayersUpdated implements ShouldBroadcastNow
{
    use Dispatchable;

    public function __construct(
        private readonly int $serverId,
        private readonly array $state
    ) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel(
            "servers.{$this->serverId}"
        );
    }

    public function broadcastAs(): string
    {
        return 'minecraft.players.updated';
    }

    public function broadcastWith(): array
    {
        return [
            'server_id' => $this->serverId,
            'available' => $this->state['available'],
            'online' => $this->state['online'],
            'max' => $this->state['max'],
            'players' => $this->state['players'],
            'updated_at' => $this->state['updated_at'],
        ];
    }
}