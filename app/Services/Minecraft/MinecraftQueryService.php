<?php

namespace App\Services\Minecraft;

use Amp\Cancellation;
use App\Services\Minecraft\MinecraftQueryClient;

class MinecraftQueryService
{
    public function __construct(
        private readonly MinecraftQueryClient $client
    ) {}

    /**
     * @return array{
     *     online: int,
     *     max: int,
     *     players: list<string>
     * }
     */
    public function query(
        string $host,
        int $port = 25565,
        float $timeout = 2.0,
        ?Cancellation $cancellation = null
    ): array {
        $result = $this->client->query(
            host: $host,
            port: $port,
            timeout: $timeout,
            cancellation: $cancellation
        );

        $players = $result['players'];

        sort($players, SORT_STRING);

        return [
            'online' => $result['online'],
            'max' => $result['max'],
            'players' => $players,
        ];
    }
}