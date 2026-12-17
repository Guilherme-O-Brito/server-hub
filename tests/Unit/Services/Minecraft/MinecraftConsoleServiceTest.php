<?php

namespace Tests\Unit\Services\Minecraft;

use Amp\Websocket\Client\WebsocketConnection;
use Amp\Websocket\WebsocketMessage;
use App\Services\Minecraft\MinecraftConsoleService;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;
use UnexpectedValueException;

class MinecraftConsoleServiceTest extends TestCase
{
    public function test_connect_rejects_a_password_that_is_not_a_valid_websocket_token(): void
    {
        $service = new MinecraftConsoleService();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Password is not compatible with the WebSocket protocol.');

        $service->connect('minecraft-42-console-service.games.svc.cluster.local', 'invalid password');
    }

    public function test_get_history_returns_string_lines_and_closes_the_connection(): void
    {
        $connection = $this->createMock(WebsocketConnection::class);
        $connection->expects($this->once())
            ->method('receive')
            ->willReturn(WebsocketMessage::fromText(
                '{"type":"logHistory","lines":["first line",12,"second line"]}'
            ));

        $service = $this->getMockBuilder(MinecraftConsoleService::class)
            ->onlyMethods(['connect', 'disconnect'])
            ->getMock();
        $service->expects($this->once())
            ->method('connect')
            ->with(
                'minecraft-42-console-service.games.svc.cluster.local',
                'secret-password'
            )
            ->willReturn($connection);
        $service->expects($this->once())
            ->method('disconnect')
            ->with($connection);

        $history = $service->getHistory(
            'minecraft-42-console-service.games.svc.cluster.local',
            'secret-password'
        );

        $this->assertSame(['first line', 'second line'], $history);
    }

    public function test_listen_passes_stdout_and_stderr_to_the_callback_and_ignores_other_messages(): void
    {
        $connection = $this->createMock(WebsocketConnection::class);
        $connection->expects($this->exactly(4))
            ->method('receive')
            ->willReturnOnConsecutiveCalls(
                WebsocketMessage::fromText('{"type":"stdout","data":"hello"}'),
                WebsocketMessage::fromText('{"type":"keepalive"}'),
                WebsocketMessage::fromText('{"type":"stderr","data":"warning"}'),
                null
            );
        $service = new MinecraftConsoleService();
        $output = [];

        $service->listen(
            $connection,
            function (string $type, string $data) use (&$output): void {
                $output[] = [$type, $data];
            }
        );

        $this->assertSame([
            ['stdout', 'hello'],
            ['stderr', 'warning'],
        ], $output);
    }

    public function test_listen_throws_when_websocket_authentication_is_rejected(): void
    {
        $connection = $this->createMock(WebsocketConnection::class);
        $connection->expects($this->once())
            ->method('receive')
            ->willReturn(WebsocketMessage::fromText('{"type":"authFailure"}'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('WebSocket authentication rejected.');

        (new MinecraftConsoleService())->listen($connection, static function (): void {});
    }

    public function test_listen_throws_when_output_data_is_not_a_string(): void
    {
        $connection = $this->createMock(WebsocketConnection::class);
        $connection->expects($this->once())
            ->method('receive')
            ->willReturn(WebsocketMessage::fromText('{"type":"stdout","data":42}'));

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Invalid console message.');

        (new MinecraftConsoleService())->listen($connection, static function (): void {});
    }

    public function test_disconnect_closes_an_open_connection(): void
    {
        $connection = $this->createMock(WebsocketConnection::class);
        $connection->expects($this->once())
            ->method('isClosed')
            ->willReturn(false);
        $connection->expects($this->once())->method('close');

        (new MinecraftConsoleService())->disconnect($connection);
    }
}
