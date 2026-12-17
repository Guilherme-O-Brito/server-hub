<?php

namespace Tests\Unit\Actions;

use App\Actions\StopMinecraftServerAction;
use App\Exceptions\MinecraftServerStateException;
use App\Events\MinecraftConsoleSyncRequested;
use App\Events\MinecraftServerStatusChanged;
use App\Jobs\StopMinecraftServerJob;
use App\enums\MinecraftServerStatus;
use App\enums\ExecutionSlotStatus;
use App\Models\ExecutionSlot;
use App\Models\MinecraftServer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class StopMinecraftServerActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_execute_marks_server_stopping_dispatches_job_and_returns_null(): void
    {
        Queue::fake();
        Event::fake([MinecraftConsoleSyncRequested::class, MinecraftServerStatusChanged::class]);

        $owner = User::factory()->create();
        [$minecraftServer, $executionSlot] = $this->createRunningServerWithSlot($owner, [
            'last_error' => 'previous error',
            'operation_id' => $this->operationId(11),
        ]);

        $result = (new StopMinecraftServerAction())->execute($minecraftServer);

        $minecraftServer->refresh();
        $executionSlot->refresh();

        $this->assertNull($result);
        $this->assertSame(MinecraftServerStatus::Stopping, $minecraftServer->status);
        $this->assertValidOperationId($minecraftServer->operation_id);
        $this->assertNotSame($this->operationId(11), $minecraftServer->operation_id);
        $this->assertNull($minecraftServer->last_error);
        $this->assertSame(ExecutionSlotStatus::Allocated, $executionSlot->status);
        $this->assertTrue($executionSlot->server->is($minecraftServer));
        Event::assertDispatched(MinecraftServerStatusChanged::class, fn (MinecraftServerStatusChanged $event) => $event->server->is($minecraftServer));
        Event::assertDispatched(MinecraftConsoleSyncRequested::class, fn (MinecraftConsoleSyncRequested $event) => $event->serverId === $minecraftServer->id);

        Queue::assertPushed(StopMinecraftServerJob::class, function (StopMinecraftServerJob $job) use ($minecraftServer, $executionSlot) {
            return $job->serverId === $minecraftServer->id
                && $job->slotId === $executionSlot->id
                && $job->operationId === $minecraftServer->operation_id;
        });
    }

    #[DataProvider('invalidServerStatuses')]
    public function test_execute_rejects_non_running_servers_without_dispatching_job(?MinecraftServerStatus $status): void
    {
        Queue::fake();

        $owner = User::factory()->create();
        $minecraftServer = $this->createMinecraftServer($owner, $status);
        $executionSlot = ExecutionSlot::factory()->occupied($minecraftServer)->create([
            'slot_number' => 1,
            'status' => ExecutionSlotStatus::Allocated,
        ]);

        try {
            (new StopMinecraftServerAction())->execute($minecraftServer);
            $this->fail('Expected MinecraftServerStateException to be thrown.');
        } catch (MinecraftServerStateException $exception) {
            $this->assertSame('Minecraft server is not running.', $exception->getMessage());
            $this->assertSame(409, $exception->statusCode());
        }

        $minecraftServer->refresh();
        $executionSlot->refresh();

        $this->assertSame($status, $minecraftServer->status);
        $this->assertSame(ExecutionSlotStatus::Allocated, $executionSlot->status);
        $this->assertTrue($executionSlot->server->is($minecraftServer));
        Queue::assertNothingPushed();
    }

    public function test_execute_requires_associated_execution_slot_without_dispatching_job(): void
    {
        Queue::fake();

        $owner = User::factory()->create();
        $minecraftServer = $this->createMinecraftServer($owner, MinecraftServerStatus::Running);

        try {
            (new StopMinecraftServerAction())->execute($minecraftServer);
            $this->fail('Expected MinecraftServerStateException to be thrown.');
        } catch (MinecraftServerStateException $exception) {
            $this->assertSame('Minecraft server has no execution slot.', $exception->getMessage());
            $this->assertSame(409, $exception->statusCode());
        }

        $this->assertSame(MinecraftServerStatus::Running, $minecraftServer->refresh()->status);
        Queue::assertNothingPushed();
    }

    public function test_execute_rejects_server_that_is_already_stopping_without_dispatching_job(): void
    {
        Queue::fake();

        $owner = User::factory()->create();
        $minecraftServer = $this->createMinecraftServer($owner, MinecraftServerStatus::Stopping);
        $executionSlot = ExecutionSlot::factory()->occupied($minecraftServer)->create([
            'slot_number' => 1,
            'status' => ExecutionSlotStatus::Allocated,
        ]);

        try {
            (new StopMinecraftServerAction())->execute($minecraftServer);
            $this->fail('Expected MinecraftServerStateException to be thrown.');
        } catch (MinecraftServerStateException $exception) {
            $this->assertSame('Minecraft server is not running.', $exception->getMessage());
            $this->assertSame(409, $exception->statusCode());
        }

        $minecraftServer->refresh();
        $executionSlot->refresh();

        $this->assertSame(MinecraftServerStatus::Stopping, $minecraftServer->status);
        $this->assertSame(ExecutionSlotStatus::Allocated, $executionSlot->status);
        $this->assertSame($minecraftServer->id, $executionSlot->server_id);
        $this->assertSame($minecraftServer->getMorphClass(), $executionSlot->server_type);
        Queue::assertNothingPushed();
    }

    public function test_execute_rolls_back_status_change_when_transaction_fails_before_commit(): void
    {
        Queue::fake();

        $owner = User::factory()->create();
        [$minecraftServer, $executionSlot] = $this->createRunningServerWithSlot($owner);

        MinecraftServer::updated(function () {
            throw new RuntimeException('Fail inside stop transaction');
        });

        try {
            (new StopMinecraftServerAction())->execute($minecraftServer);
            $this->fail('Expected the stop transaction to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Fail inside stop transaction', $exception->getMessage());
        } finally {
            MinecraftServer::flushEventListeners();
        }

        $minecraftServer->refresh();
        $executionSlot->refresh();

        $this->assertSame(MinecraftServerStatus::Running, $minecraftServer->status);
        $this->assertSame(ExecutionSlotStatus::Allocated, $executionSlot->status);
        $this->assertTrue($executionSlot->server->is($minecraftServer));
        Queue::assertNothingPushed();
    }

    public static function invalidServerStatuses(): array
    {
        return [
            'stopped' => [MinecraftServerStatus::Stopped],
            'starting' => [MinecraftServerStatus::Starting],
            'failed' => [MinecraftServerStatus::Failed],
            'deleting' => [MinecraftServerStatus::Deleting],
            'provisioning' => [MinecraftServerStatus::Provisioning],
            'restarting' => [MinecraftServerStatus::Restarting],
            'delete failed' => [MinecraftServerStatus::DeleteFailed],
            'null status' => [null],
        ];
    }

    private function createRunningServerWithSlot(User $owner, array $attributes = []): array
    {
        $minecraftServer = $this->createMinecraftServer($owner, MinecraftServerStatus::Running, $attributes);
        $executionSlot = ExecutionSlot::factory()->occupied($minecraftServer)->create([
            'slot_number' => 1,
            'status' => ExecutionSlotStatus::Allocated,
        ]);

        return [$minecraftServer, $executionSlot];
    }

    private function createMinecraftServer(User $owner, ?MinecraftServerStatus $status, array $attributes = []): MinecraftServer
    {
        return MinecraftServer::factory()->for($owner, 'owner')->create(array_merge([
            'server_name' => 'Action Stop Server',
            'motd' => 'Action stop motd',
            'difficulty' => 1,
            'force_gamemode' => true,
            'allow_flight' => false,
            'status' => $status,
        ], $attributes));
    }
}
