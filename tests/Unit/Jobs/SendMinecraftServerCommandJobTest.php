<?php

namespace Tests\Unit\Jobs;

use App\Jobs\SendMinecraftServerCommandJob;
use App\Models\MinecraftServer;
use App\Models\User;
use App\Services\Minecraft\MinecraftRconService;
use App\enums\MinecraftServerStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class SendMinecraftServerCommandJobTest extends TestCase
{
    use RefreshDatabase;

    public function test_handle_sends_command_for_running_server_inside_transaction(): void
    {
        $owner = User::factory()->create();
        $server = MinecraftServer::factory()->for($owner, 'owner')->create([
            'status' => MinecraftServerStatus::Running,
        ]);
        $rcon = $this->createMock(MinecraftRconService::class);
        $rcon->expects($this->once())
            ->method('execute')
            ->with($this->callback(fn (MinecraftServer $argument) => $argument->is($server)), 'say hello')
            ->willReturnCallback(function () {
                $this->assertGreaterThan(0, DB::transactionLevel());

                return ' [Server] hello';
            });

        (new SendMinecraftServerCommandJob($server->id, 'say hello'))->handle($rcon);
    }

    #[DataProvider('nonRunningStatuses')]
    public function test_handle_silently_skips_non_running_server(MinecraftServerStatus $status): void
    {
        Log::spy();

        $owner = User::factory()->create();
        $server = MinecraftServer::factory()->for($owner, 'owner')->create(['status' => $status]);
        $rcon = $this->createMock(MinecraftRconService::class);
        $rcon->expects($this->never())->method('execute');

        (new SendMinecraftServerCommandJob($server->id, 'list'))->handle($rcon);

        Log::shouldNotHaveReceived('error');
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

    public function test_handle_silently_skips_missing_server(): void
    {
        Log::spy();
        $rcon = $this->createMock(MinecraftRconService::class);
        $rcon->expects($this->never())->method('execute');

        (new SendMinecraftServerCommandJob(999999, 'list'))->handle($rcon);

        Log::shouldNotHaveReceived('error');
    }

    public function test_handle_propagates_rcon_failure_for_the_queue_worker(): void
    {
        $owner = User::factory()->create();
        $server = MinecraftServer::factory()->for($owner, 'owner')->create([
            'status' => MinecraftServerStatus::Running,
        ]);
        $rcon = $this->createMock(MinecraftRconService::class);
        $rcon->expects($this->once())
            ->method('execute')
            ->with($this->callback(fn (MinecraftServer $argument) => $argument->is($server)), 'list')
            ->willThrowException(new RuntimeException('RCON unavailable'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('RCON unavailable');

        (new SendMinecraftServerCommandJob($server->id, 'list'))->handle($rcon);
    }
}
