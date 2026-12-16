<?php

namespace Tests\Unit\Actions;

use App\Actions\ToggleMinecraftServerOnlineModeAction;
use App\enums\MinecraftServerStatus;
use App\Exceptions\MinecraftServerStateException;
use App\Jobs\UpdateMinecraftInfrastructureJob;
use App\Models\MinecraftServer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class ToggleMinecraftServerOnlineModeActionTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('onlineModes')]
    public function test_toggle_updates_server_and_dispatches_only_after_commit(bool $initial): void
    {
        Queue::fake();
        $server = MinecraftServer::factory()->create([
            'online_mode' => $initial,
            'last_error' => 'previous error',
            'operation_id' => $this->operationId(1),
        ]);

        DB::beginTransaction();
        (new ToggleMinecraftServerOnlineModeAction())->execute($server);
        Queue::assertNothingPushed();
        DB::commit();

        $server->refresh();
        $this->assertSame(! $initial, $server->online_mode);
        $this->assertSame(MinecraftServerStatus::Provisioning, $server->status);
        $this->assertNull($server->last_error);
        $this->assertValidOperationId($server->operation_id);
        $this->assertNotSame($this->operationId(1), $server->operation_id);
        Queue::assertPushed(UpdateMinecraftInfrastructureJob::class, fn ($job) => $job->serverId === $server->id && $job->operationId === $server->operation_id);
    }

    public static function onlineModes(): array
    {
        return ['enabled' => [true], 'disabled' => [false]];
    }

    #[DataProvider('invalidStatuses')]
    public function test_non_stopped_server_is_rejected_without_changes(?MinecraftServerStatus $status): void
    {
        Queue::fake();
        $server = MinecraftServer::factory()->create(['online_mode' => true, 'status' => $status]);

        try {
            (new ToggleMinecraftServerOnlineModeAction())->execute($server);
            $this->fail('Expected a state exception.');
        } catch (MinecraftServerStateException $exception) {
            $this->assertSame('Minecraft server is not stopped.', $exception->getMessage());
        }

        $this->assertTrue($server->refresh()->online_mode);
        $this->assertSame($status, $server->status);
        Queue::assertNothingPushed();
    }

    public static function invalidStatuses(): array
    {
        $statuses = array_filter(MinecraftServerStatus::cases(), fn ($status) => $status !== MinecraftServerStatus::Stopped);

        return array_merge(array_map(fn ($status) => [$status], $statuses), [[null]]);
    }

    public function test_failure_rolls_back_changes_and_does_not_dispatch_job(): void
    {
        Queue::fake();
        $server = MinecraftServer::factory()->create([
            'online_mode' => true,
            'last_error' => 'preserved error',
            'operation_id' => $this->operationId(2),
        ]);

        MinecraftServer::updated(function () {
            throw new RuntimeException('Transaction failed');
        });

        try {
            (new ToggleMinecraftServerOnlineModeAction())->execute($server);
            $this->fail('Expected transaction failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Transaction failed', $exception->getMessage());
        } finally {
            MinecraftServer::flushEventListeners();
        }

        $server->refresh();
        $this->assertTrue($server->online_mode);
        $this->assertSame(MinecraftServerStatus::Stopped, $server->status);
        $this->assertSame('preserved error', $server->last_error);
        $this->assertSame($this->operationId(2), $server->operation_id);
        Queue::assertNothingPushed();
    }
}
