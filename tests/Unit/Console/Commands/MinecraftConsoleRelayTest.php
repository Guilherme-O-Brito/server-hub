<?php

namespace Tests\Unit\Console\Commands;

use App\Console\Commands\MinecraftConsoleRelay;
use App\Services\Minecraft\MinecraftConsoleConnectionManager;
use App\Services\Minecraft\MinecraftQueryLifeCycle;
use Illuminate\Support\Facades\Log;
use ReflectionMethod;
use Tests\TestCase;

class MinecraftConsoleRelayTest extends TestCase
{
    public function test_process_message_synchronizes_the_server_id_from_a_valid_notification(): void
    {
        $manager = $this->createMock(MinecraftConsoleConnectionManager::class);
        $manager->expects($this->once())->method('sync')->with(42);
        $queryLifecycle = $this->createMock(MinecraftQueryLifeCycle::class);
        $queryLifecycle->expects($this->once())->method('syncServer')->with(42);

        $this->processMessage('{"server_id":42}', $manager, $queryLifecycle);
    }

    public function test_process_message_ignores_invalid_notifications(): void
    {
        $manager = $this->createMock(MinecraftConsoleConnectionManager::class);
        $manager->expects($this->never())->method('sync');
        $queryLifecycle = $this->createMock(MinecraftQueryLifeCycle::class);
        $queryLifecycle->expects($this->never())->method('syncServer');

        Log::shouldReceive('warning')
            ->once()
            ->with('Invalid Redis notification for the Console Relay');

        $this->processMessage('{"server_id":0}', $manager, $queryLifecycle);
    }

    public function test_process_message_logs_manager_failures_without_rethrowing(): void
    {
        $manager = $this->createMock(MinecraftConsoleConnectionManager::class);
        $manager->expects($this->once())
            ->method('sync')
            ->with(42)
            ->willThrowException(new \RuntimeException('sync failed'));

        $queryLifecycle = $this->createMock(MinecraftQueryLifeCycle::class);
        $queryLifecycle->expects($this->once())->method('syncServer')->with(42);

        Log::shouldReceive('error')
            ->once()
            ->with('Minecraft relay lifecycle operation failed.', \Mockery::on(
                fn (array $context) => $context['operation'] === 'console.sync'
                    && $context['exception'] instanceof \RuntimeException
            ));
        Log::shouldReceive('debug')->once();

        $this->processMessage('{"server_id":42}', $manager, $queryLifecycle);
    }

    private function processMessage(
        string $message,
        MinecraftConsoleConnectionManager $manager,
        MinecraftQueryLifeCycle $queryLifecycle
    ): void {
        $method = new ReflectionMethod(MinecraftConsoleRelay::class, 'processMessage');
        $method->invoke(new MinecraftConsoleRelay(), $message, $manager, $queryLifecycle);
    }
}
