<?php

namespace Tests\Unit\Services\Minecraft;

use Amp\DeferredCancellation;
use App\Services\Minecraft\MinecraftQueryClient;
use App\Services\Minecraft\MinecraftQueryService;
use RuntimeException;
use Tests\TestCase;

class MinecraftQueryServiceTest extends TestCase
{
    public function test_query_returns_counts_and_sorted_players_without_raw_properties(): void
    {
        $cancellation = (new DeferredCancellation())->getCancellation();
        $client = $this->createMock(MinecraftQueryClient::class);
        $client->expects($this->once())->method('query')
            ->with('server.internal', 25566, 3.5, $cancellation)
            ->willReturn([
                'online' => 3,
                'max' => 20,
                'players' => ['Steve', 'Alex', 'Bob'],
                'properties' => ['hostname' => 'Private server'],
            ]);

        $this->assertSame([
            'online' => 3,
            'max' => 20,
            'players' => ['Alex', 'Bob', 'Steve'],
        ], (new MinecraftQueryService($client))->query('server.internal', 25566, 3.5, $cancellation));
    }

    public function test_query_uses_default_options_and_accepts_empty_player_list(): void
    {
        $client = $this->createMock(MinecraftQueryClient::class);
        $client->expects($this->once())->method('query')
            ->with('server.internal', 25565, 2.0, null)
            ->willReturn(['online' => 0, 'max' => 10, 'players' => [], 'properties' => []]);

        $this->assertSame(['online' => 0, 'max' => 10, 'players' => []], (new MinecraftQueryService($client))->query('server.internal'));
    }

    public function test_query_propagates_client_errors(): void
    {
        $client = $this->createMock(MinecraftQueryClient::class);
        $client->expects($this->once())->method('query')->willThrowException(new RuntimeException('Query unavailable'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Query unavailable');
        (new MinecraftQueryService($client))->query('server.internal');
    }
}
