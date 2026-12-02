<?php

namespace Tests\Unit\Actions\MinecraftConsole;

use App\Actions\MinecraftConsole\SendMinecraftServerCommandAction;
use App\Exceptions\MinecraftServerStateException;
use App\Jobs\SendMinecraftServerCommandJob;
use App\Models\MinecraftServer;
use App\Models\User;
use App\enums\MinecraftServerStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SendMinecraftServerCommandActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_execute_dispatches_command_job_for_running_server(): void
    {
        Queue::fake();

        $owner = User::factory()->create();
        $server = MinecraftServer::factory()->for($owner, 'owner')->create([
            'status' => MinecraftServerStatus::Running,
        ]);

        (new SendMinecraftServerCommandAction())->execute($server, 'say hello');

        Queue::assertPushed(SendMinecraftServerCommandJob::class, fn (SendMinecraftServerCommandJob $job) =>
            $job->serverId === $server->id && $job->command === 'say hello'
        );
    }

    #[DataProvider('nonRunningStatuses')]
    public function test_execute_rejects_non_running_server_without_dispatching(MinecraftServerStatus $status): void
    {
        Queue::fake();

        $owner = User::factory()->create();
        $server = MinecraftServer::factory()->for($owner, 'owner')->create(['status' => $status]);

        try {
            (new SendMinecraftServerCommandAction())->execute($server, 'list');
            $this->fail('Expected a state exception for a non-running server.');
        } catch (MinecraftServerStateException $exception) {
            $this->assertSame('Minecraft server is not running.', $exception->getMessage());
            $this->assertSame(409, $exception->statusCode());
        }

        Queue::assertNothingPushed();
    }

    public static function nonRunningStatuses(): array
    {
        return [
            'provisioning' => [MinecraftServerStatus::Provisioning],
            'stopped' => [MinecraftServerStatus::Stopped],
            'starting' => [MinecraftServerStatus::Starting],
            'stopping' => [MinecraftServerStatus::Stopping],
            'restarting' => [MinecraftServerStatus::Restarting],
            'failed' => [MinecraftServerStatus::Failed],
            'deleting' => [MinecraftServerStatus::Deleting],
            'delete failed' => [MinecraftServerStatus::DeleteFailed],
        ];
    }

    public function test_execute_refreshes_server_state_before_dispatching(): void
    {
        Queue::fake();

        $owner = User::factory()->create();
        $server = MinecraftServer::factory()->for($owner, 'owner')->create([
            'status' => MinecraftServerStatus::Running,
        ]);
        MinecraftServer::query()->whereKey($server->id)->update([
            'status' => MinecraftServerStatus::Stopped->value,
        ]);

        try {
            (new SendMinecraftServerCommandAction())->execute($server, 'list');
            $this->fail('Expected a state exception after refreshing the server status.');
        } catch (MinecraftServerStateException) {
            Queue::assertNothingPushed();
        }
    }
}
