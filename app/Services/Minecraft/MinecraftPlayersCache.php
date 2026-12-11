<?php

namespace App\Services\Minecraft;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

class MinecraftPlayersCache
{
    private const int TTL = 30;

    public function get(int $serverId): array
    {
        return $this->store()->get(
            $this->key($serverId),
            $this->unavailableState()
        );
    }

    public function update(int $serverId, array $result): bool 
    {
        $previous = $this->get($serverId);

        $current = [
            'available' => true,
            'online' => $result['online'],
            'max' => $result['max'],
            'players' => $result['players'],
            'updated_at' => now()->utc()->toIso8601String(),
        ];

        $this->persist($serverId, $current);

        return $this->hasChanged($previous, $current);
    }

    public function markUnavailable(int $serverId): bool
    {
        $previous = $this->get($serverId);

        $current = $this->unavailableState(
            $previous['updated_at']
        );

        $this->persist($serverId, $current);

        return $this->hasChanged($previous, $current);
    }

    public function forget(int $serverId): void
    {
        $this->store()->forget($this->key($serverId));
    }

    private function persist(int $serverId, array $state): void 
    {
        $saved = $this->store()->put(
            $this->key($serverId),
            $state,
            self::TTL
        );

        if (!$saved) {
            throw new RuntimeException('Failed to persist Minecraft players cache.');
        }
    }

    private function hasChanged(array $previous, array $current): bool 
    {
        return $previous['available'] !== $current['available']
            || $previous['online'] !== $current['online']
            || $previous['max'] !== $current['max']
            || $previous['players'] !== $current['players'];
    }

    private function unavailableState(?string $updatedAt = null): array 
    {
        return [
            'available' => false,
            'online' => null,
            'max' => null,
            'players' => null,
            'updated_at' => $updatedAt,
        ];
    }

    private function key(int $serverId): string
    {
        return "minecraft:server:{$serverId}:players";
    }

    private function store(): Repository
    {
        return Cache::store('redis');
    }
}