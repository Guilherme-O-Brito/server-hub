<?php

namespace App\Listeners;

use App\Events\MinecraftConsoleSyncRequested;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Log;
use Throwable;

class PublishMinecraftConsoleSync
{
    public function handle(MinecraftConsoleSyncRequested $event): void 
    {
        try {
            Redis::publish(
                config('minecraftconsole.redis_channel'),
                json_encode([
                    'server_id' => $event->serverId,
                ], JSON_THROW_ON_ERROR)
            );
        } catch (Throwable $e) {
            Log::error(
                'Failed to publish Minecraft console synchronization',
                [
                    'server_id' => $event->serverId,
                    'exception' => $e::class,
                ]
            );
        }
    }
}
