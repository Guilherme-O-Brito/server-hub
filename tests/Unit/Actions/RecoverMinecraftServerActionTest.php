<?php

namespace Tests\Unit\Actions;

use App\Actions\RecoverMinecraftServerAction;
use App\enums\MinecraftServerStatus;
use App\Events\MinecraftConsoleSyncRequested;
use App\Exceptions\MinecraftServerStateException;
use App\Jobs\ReprovisionMinecraftServerJob;
use App\Models\MinecraftServer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RecoverMinecraftServerActionTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('recoverableStatuses')]
    public function test_recovery_preserves_original_context_and_dispatches_job(?MinecraftServerStatus $status): void
    {
        Queue::fake();
        Event::fake([MinecraftConsoleSyncRequested::class]);
        $server = MinecraftServer::factory()->create([
            'status' => $status, 'operation_id' => $this->operationId(1), 'last_error' => 'Original error',
        ]);
        $this->freezeTime();
        $deadline = now()->addSeconds(ReprovisionMinecraftServerJob::TIMEOUT_SECONDS)->timestamp;
        (new RecoverMinecraftServerAction())->execute($server);
        $server->refresh();
        $this->assertSame(MinecraftServerStatus::Recovering, $server->status);
        $this->assertSame('Original error', $server->last_error);
        $this->assertValidOperationId($server->operation_id);
        $this->assertNotSame($this->operationId(1), $server->operation_id);
        Queue::assertPushed(ReprovisionMinecraftServerJob::class, fn ($job) => $job->serverId === $server->id
            && $job->operationId === $server->operation_id && $job->previousStatus === $status?->value
            && $job->previousOperationId === $this->operationId(1) && $job->deadlineTimestamp === $deadline);
        Event::assertDispatched(MinecraftConsoleSyncRequested::class, fn ($event) => $event->serverId === $server->id);
    }

    public static function recoverableStatuses(): array
    {
        return [
            'failed' => [MinecraftServerStatus::Failed], 'running' => [MinecraftServerStatus::Running],
            'starting' => [MinecraftServerStatus::Starting], 'stopping' => [MinecraftServerStatus::Stopping],
            'stopped' => [MinecraftServerStatus::Stopped], 'provisioning' => [MinecraftServerStatus::Provisioning],
            'delete failed' => [MinecraftServerStatus::DeleteFailed], 'restarting' => [MinecraftServerStatus::Restarting],
            'null' => [null],
        ];
    }

    public function test_recovery_cannot_interrupt_deletion(): void
    {
        Queue::fake();
        $server = MinecraftServer::factory()->create(['status' => MinecraftServerStatus::Deleting]);
        try {
            (new RecoverMinecraftServerAction())->execute($server);
            $this->fail('Expected the recovery to be rejected.');
        } catch (MinecraftServerStateException $exception) {
            $this->assertSame(409, $exception->statusCode());
        }
        $this->assertSame(MinecraftServerStatus::Deleting, $server->refresh()->status);
        Queue::assertNothingPushed();
    }
}
