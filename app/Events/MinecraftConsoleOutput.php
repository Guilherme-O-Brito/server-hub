<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

class MinecraftConsoleOutput implements ShouldBroadcastNow
{
    use Dispatchable;

    public function __construct(
        public readonly int $serverId,
        public readonly string $type,
        public readonly string $message,
    ) {}

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel(
                "servers.minecraft.{$this->serverId}.console"
            ),
        ];
    }

    public function broadcastAs(): string
    {
        return 'minecraft.console.output';
    }

    public function broadcastWith(): array
    {
        return [
            'server_id' => $this->serverId,
            'type' => $this->type,
            'message' => $this->message,
        ];
    }
}
