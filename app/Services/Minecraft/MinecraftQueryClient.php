<?php

namespace App\Services\Minecraft;

use Amp\Cancellation;
use Amp\CompositeCancellation;
use Amp\TimeoutCancellation;
use Amp\Socket\ConnectContext;
use RuntimeException;

use function Amp\Socket\connect;

class MinecraftQueryClient
{
    private const MAGIC = "\xFE\xFD";

    private const HANDSHAKE = "\x09";

    private const STAT = "\x00";

    private const FULL_STAT_PADDING = "\x00\x00\x00\x00";

    public function query(
        string $host,
        int $port = 25565,
        float $timeout = 2.0,
        ?Cancellation $cancellation = null
    ): array {
        $deadline = new TimeoutCancellation($timeout);

        $cancellation = $cancellation === null
            ? $deadline
            : new CompositeCancellation(
                $deadline,
                $cancellation
            );

        $cancellation->throwIfRequested();

        $socket = connect(
            "udp://{$host}:{$port}",
            context: (new ConnectContext())->withConnectTimeout($timeout),
            cancellation: $cancellation
        );

        try {
            $cancellation->throwIfRequested();

            $sessionId = pack(
                'N',
                random_int(0, 0x7FFFFFFF) & 0x0F0F0F0F
            );

            // Request the challenge token.
            $socket->write(
                self::MAGIC
                . self::HANDSHAKE
                . $sessionId
            );

            $response = $socket->read(
                $cancellation,
                65535
            );

            $token = $this->parseChallenge($response, $sessionId);

            $cancellation->throwIfRequested();

            // Request the Full Stat.
            $socket->write(
                self::MAGIC
                . self::STAT
                . $sessionId
                . pack('N', $token)
                . self::FULL_STAT_PADDING
            );

            $response = $socket->read($cancellation, 65535);

            $cancellation->throwIfRequested();

            return $this->parseFullStat($response, $sessionId);
        } finally {
            $socket->close();
        }
    }

    private function parseChallenge(?string $response, string $sessionId): int 
    {
        if ($response === null || !str_starts_with($response, self::HANDSHAKE . $sessionId)) {
            throw new RuntimeException('Invalid Minecraft Query handshake response.');
        }

        $payload = substr($response, 5);

        if (!preg_match('/^-?\d+\x00$/D', $payload)) {
            throw new RuntimeException('Invalid Minecraft Query challenge token.');
        }

        $token = (int) substr($payload, 0, -1);

        if ($token < -2147483648 || $token > 2147483647) {
            throw new RuntimeException('Minecraft Query challenge token out of range.');
        }

        return $token;
    }

    private function parseFullStat(?string $response, string $sessionId): array 
    {
        $header = self::STAT . $sessionId . "splitnum\x00\x80\x00";

        if ($response === null || !str_starts_with($response, $header)) {
            throw new RuntimeException('Invalid Minecraft Query Full Stat response.');
        }

        $offset = strlen($header);

        $properties = [];

        // Reads the key-value pairs.
        while (true) {
            $key = $this->readString($response, $offset);

            if ($key === '') {
                break;
            }

            $properties[$key] = $this->readString($response, $offset);
        }

        $marker = "\x01player_\x00\x00";

        if (substr($response, $offset, strlen($marker)) !== $marker) {
            throw new RuntimeException('Invalid Minecraft Query players section.');
        }

        $offset += strlen($marker);

        $players = [];

        // Read the names of the connected players.
        while (true) {
            $player = $this->readString($response, $offset);

            if ($player === '') {
                break;
            }

            $players[] = $player;
        }

        foreach (['numplayers', 'maxplayers'] as $field) {
            if (!isset($properties[$field]) || !ctype_digit($properties[$field])) {
                throw new RuntimeException("Invalid Minecraft Query field: {$field}.");
            }
        }

        return [
            'online' => (int) $properties['numplayers'],
            'max' => (int) $properties['maxplayers'],
            'players' => $players,
            'properties' => $properties,
        ];
    }

    private function readString(string $payload, int &$offset): string 
    {
        $end = strpos($payload, "\x00", $offset);

        if ($end === false) {
            throw new RuntimeException('Incomplete Minecraft Query response.');
        }

        $value = substr($payload, $offset, $end - $offset);

        $offset = $end + 1;

        return $value;
    }
}