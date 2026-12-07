<?php

namespace Tests\Unit\Console\Commands;

use App\Console\Commands\MinecraftConsoleRelay;
use App\Services\Minecraft\MinecraftConsoleConnectionManager;
use Illuminate\Support\Facades\Log;
use ReflectionMethod;
use Tests\TestCase;

class MinecraftConsoleRelayTest extends TestCase
{
    public function test_process_message_synchronizes_the_server_id_from_a_valid_notification(): void
    {
        $manager = $this->createMock(MinecraftConsoleConnectionManager::class);
        $manager->expects($this->once())->method('sync')->with(42);

        $this->processMessage('{"server_id":42}', $manager);
    }

    public function test_process_message_ignores_invalid_notifications(): void
    {
        $manager = $this->createMock(MinecraftConsoleConnectionManager::class);
        $manager->expects($this->never())->method('sync');

        Log::shouldReceive('warning')
            ->once()
            ->with('Invalid Redis notification for the Console Relay');

        $this->processMessage('{"server_id":0}', $manager);
    }

    public function test_process_message_logs_manager_failures_without_rethrowing(): void
    {
        $manager = $this->createMock(MinecraftConsoleConnectionManager::class);
        $manager->expects($this->once())
            ->method('sync')
            ->with(42)
            ->willThrowException(new \RuntimeException('sync failed'));

        Log::shouldReceive('error')
            ->once()
            ->with('Failed to sync Minecraft console', [
                'server_id' => 42,
                'exception' => \RuntimeException::class,
            ]);

        $this->processMessage('{"server_id":42}', $manager);
    }

    private function processMessage(
        string $message,
        MinecraftConsoleConnectionManager $manager
    ): void {
        $method = new ReflectionMethod(MinecraftConsoleRelay::class, 'processMessage');
        $method->invoke(new MinecraftConsoleRelay(), $message, $manager);
    }
}
