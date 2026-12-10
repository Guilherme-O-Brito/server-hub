<?php

namespace Tests\Unit\Services\Minecraft;

use Amp\CancelledException;
use Amp\DeferredCancellation;
use Amp\Socket\ConnectContext;
use Amp\Socket\Socket;
use Amp\Socket\SocketConnector;
use App\Services\Minecraft\MinecraftQueryClient;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

use function Amp\Socket\socketConnector;

class MinecraftQueryClientTest extends TestCase
{
    private SocketConnector $originalConnector;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalConnector = socketConnector();
    }

    protected function tearDown(): void
    {
        socketConnector($this->originalConnector);
        parent::tearDown();
    }

    public function test_query_exchanges_packets_and_returns_full_stat(): void
    {
        $session = null;
        $writes = [];
        $socket = $this->createMock(Socket::class);
        $socket->expects($this->exactly(2))->method('write')
            ->willReturnCallback(function (string $packet) use (&$session, &$writes): void {
                $writes[] = $packet;
                $session ??= substr($packet, 3, 4);
            });
        $socket->expects($this->exactly(2))->method('read')
            ->willReturnCallback(function ($cancellation, $limit) use (&$session, &$reads): string {
                $this->assertSame(65535, $limit);
                $reads = ($reads ?? 0) + 1;
                return $reads === 1
                    ? "\x09".$session."-42\x00"
                    : $this->fullStat($session, "hostname\x00Test Server\x00numplayers\x002\x00maxplayers\x0020\x00\x00\x01player_\x00\x00Alex\x00Steve\x00\x00");
            });
        $socket->expects($this->once())->method('close');
        $connector = $this->createMock(SocketConnector::class);
        $connector->expects($this->once())->method('connect')
            ->with('udp://minecraft.example:25566', $this->callback(fn (ConnectContext $context) => $context->getConnectTimeout() === 3.5), $this->anything())
            ->willReturn($socket);
        socketConnector($connector);

        $result = (new MinecraftQueryClient())->query('minecraft.example', 25566, 3.5);

        $this->assertSame("\xFE\xFD\x09".$session, $writes[0]);
        $this->assertSame("\xFE\xFD\x00".$session.pack('N', -42)."\x00\x00\x00\x00", $writes[1]);
        $this->assertSame([
            'online' => 2,
            'max' => 20,
            'players' => ['Alex', 'Steve'],
            'properties' => ['hostname' => 'Test Server', 'numplayers' => '2', 'maxplayers' => '20'],
        ], $result);
    }

    #[DataProvider('invalidResponses')]
    public function test_invalid_responses_are_rejected_and_socket_is_closed(string $case, string $message): void
    {
        $session = null;
        $reads = 0;
        $socket = $this->createMock(Socket::class);
        $socket->method('write')->willReturnCallback(function (string $packet) use (&$session): void {
            $session ??= substr($packet, 3, 4);
        });
        $socket->method('read')->willReturnCallback(function () use (&$session, &$reads, $case): ?string {
            $reads++;
            if ($reads === 1) {
                return match ($case) {
                    'null_handshake' => null,
                    'wrong_session' => "\x09\xFF\xFF\xFF\xFF"."1\x00",
                    'invalid_token' => "\x09".$session."abc\x00",
                    'token_out_of_range' => "\x09".$session."2147483648\x00",
                    default => "\x09".$session."42\x00",
                };
            }

            return match ($case) {
                'invalid_stat_header' => "\x00bad",
                'missing_marker' => $this->fullStat($session, "numplayers\x000\x00maxplayers\x0020\x00\x00bad"),
                'missing_count' => $this->fullStat($session, "maxplayers\x0020\x00\x00\x01player_\x00\x00\x00"),
                'invalid_count' => $this->fullStat($session, "numplayers\x000\x00maxplayers\x00-1\x00\x00\x01player_\x00\x00\x00"),
                'truncated' => $this->fullStat($session, "numplayers\x000\x00maxplayers"),
            };
        });
        $socket->expects($this->once())->method('close');
        $connector = $this->createMock(SocketConnector::class);
        $connector->method('connect')->willReturn($socket);
        socketConnector($connector);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);
        (new MinecraftQueryClient())->query('minecraft.example');
    }

    public static function invalidResponses(): array
    {
        return [
            'missing handshake' => ['null_handshake', 'Invalid Minecraft Query handshake response.'],
            'wrong session' => ['wrong_session', 'Invalid Minecraft Query handshake response.'],
            'invalid token' => ['invalid_token', 'Invalid Minecraft Query challenge token.'],
            'token outside signed 32-bit range' => ['token_out_of_range', 'Minecraft Query challenge token out of range.'],
            'invalid stat header' => ['invalid_stat_header', 'Invalid Minecraft Query Full Stat response.'],
            'invalid player marker' => ['missing_marker', 'Invalid Minecraft Query players section.'],
            'missing player count' => ['missing_count', 'Invalid Minecraft Query field: numplayers.'],
            'invalid maximum player count' => ['invalid_count', 'Invalid Minecraft Query field: maxplayers.'],
            'truncated property' => ['truncated', 'Incomplete Minecraft Query response.'],
        ];
    }

    public function test_cancelled_request_does_not_connect(): void
    {
        $connector = $this->createMock(SocketConnector::class);
        $connector->expects($this->never())->method('connect');
        socketConnector($connector);
        $cancel = new DeferredCancellation();
        $cancel->cancel();

        $this->expectException(CancelledException::class);
        (new MinecraftQueryClient())->query('minecraft.example', cancellation: $cancel->getCancellation());
    }

    private function fullStat(string $session, string $body): string
    {
        return "\x00".$session."splitnum\x00\x80\x00".$body;
    }
}
