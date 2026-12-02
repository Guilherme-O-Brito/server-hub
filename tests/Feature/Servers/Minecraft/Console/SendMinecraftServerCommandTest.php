<?php

namespace Tests\Feature\Servers\Minecraft;

use App\Actions\MinecraftConsole\SendMinecraftServerCommandAction;
use App\Jobs\SendMinecraftServerCommandJob;
use App\Models\MinecraftServer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class SendMinecraftServerCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_send_command_and_receives_accepted_without_a_response_body(): void
    {
        Queue::fake();

        $owner = User::factory()->create();
        $server = MinecraftServer::factory()->for($owner, 'owner')->create(['status' => 'running']);

        $response = $this->actingAs($owner)->postJson(
            "/servers/minecraft/{$server->id}/console/commands",
            ['command' => 'list']
        );

        $response->assertNoContent(202);
        Queue::assertPushed(SendMinecraftServerCommandJob::class, function (SendMinecraftServerCommandJob $job) use ($server) {
            return $job->serverId === $server->id && $job->command === 'list';
        });
    }

    public function test_guest_receives_401_and_command_is_not_queued(): void
    {
        Queue::fake();
        $server = MinecraftServer::factory()->create(['status' => 'running']);

        $this->postJson("/servers/minecraft/{$server->id}/console/commands", ['command' => 'list'])
            ->assertUnauthorized();

        Queue::assertNothingPushed();
    }

    public function test_authenticated_user_without_console_permission_receives_403(): void
    {
        Queue::fake();
        $owner = User::factory()->create();
        $user = User::factory()->create();
        $server = MinecraftServer::factory()->for($owner, 'owner')->create(['status' => 'running']);
        $server->admins()->attach($user->id);

        $this->actingAs($user)->postJson(
            "/servers/minecraft/{$server->id}/console/commands",
            ['command' => 'list']
        )->assertForbidden();

        Queue::assertNothingPushed();
    }

    #[DataProvider('invalidCommands')]
    public function test_invalid_command_payload_returns_422_without_queueing_a_job(array $payload): void
    {
        Queue::fake();
        $owner = User::factory()->create();
        $server = MinecraftServer::factory()->for($owner, 'owner')->create(['status' => 'running']);

        $this->actingAs($owner)->postJson(
            "/servers/minecraft/{$server->id}/console/commands",
            $payload
        )->assertUnprocessable()->assertJsonValidationErrors('command');

        Queue::assertNothingPushed();
    }

    public static function invalidCommands(): array
    {
        return [
            'missing command' => [[]],
            'null command' => [['command' => null]],
            'empty command' => [['command' => '']],
            'non string command' => [['command' => ['list']]],
            'too long' => [['command' => str_repeat('a', 257)]],
            'control character' => [['command' => "say hello\nthere"]],
            'blocked stop command' => [['command' => 'stop']],
            'blocked slash command case insensitive' => [['command' => '/STOP']],
            'blocked namespaced command' => [['command' => 'minecraft:stop']],
            'blocked leading whitespace command' => [['command' => '  /reload']],
            'blocked command with arguments' => [['command' => 'whitelist list']],
            'blocked command namespace after plugin prefix' => [['command' => 'minecraft:execute as Steve run say hi']],
            'blocked restart' => [['command' => 'restart']],
            'blocked save-off' => [['command' => 'save-off']],
            'blocked function' => [['command' => 'function foo:bar']],
            'blocked debug' => [['command' => 'debug start']],
            'blocked jfr' => [['command' => 'jfr start']],
            'blocked perf' => [['command' => 'perf']],
        ];
    }

    public function test_command_at_maximum_length_is_accepted_and_queued(): void
    {
        Queue::fake();
        $owner = User::factory()->create();
        $server = MinecraftServer::factory()->for($owner, 'owner')->create(['status' => 'running']);
        $command = 'a'.str_repeat('b', 255);

        $this->actingAs($owner)->postJson(
            "/servers/minecraft/{$server->id}/console/commands",
            ['command' => $command]
        )->assertNoContent(202);

        Queue::assertPushed(SendMinecraftServerCommandJob::class, fn (SendMinecraftServerCommandJob $job) =>
            $job->serverId === $server->id && $job->command === $command
        );
    }

    public function test_unknown_server_returns_404(): void
    {
        $owner = User::factory()->create();

        $this->actingAs($owner)->postJson('/servers/minecraft/999999/console/commands', ['command' => 'list'])
            ->assertNotFound();
    }

    public function test_queue_dispatch_failure_returns_503(): void
    {
        $owner = User::factory()->create();
        $server = MinecraftServer::factory()->for($owner, 'owner')->create(['status' => 'running']);
        $action = $this->createMock(SendMinecraftServerCommandAction::class);
        $action->expects($this->once())
            ->method('execute')
            ->willThrowException(new RuntimeException('Queue unavailable'));
        $this->app->instance(SendMinecraftServerCommandAction::class, $action);

        $this->actingAs($owner)->postJson(
            "/servers/minecraft/{$server->id}/console/commands",
            ['command' => 'list']
        )->assertStatus(503);
    }

    public function test_console_commands_are_limited_to_five_requests_per_second_and_limit_resets(): void
    {
        Queue::fake();
        $owner = User::factory()->create();
        $server = MinecraftServer::factory()->for($owner, 'owner')->create(['status' => 'running']);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->actingAs($owner)->postJson(
                "/servers/minecraft/{$server->id}/console/commands",
                ['command' => 'list']
            )->assertNoContent(202);
        }

        $this->actingAs($owner)->postJson(
            "/servers/minecraft/{$server->id}/console/commands",
            ['command' => 'list']
        )->assertTooManyRequests();

        $this->travel(2)->seconds();

        $this->actingAs($owner)->postJson(
            "/servers/minecraft/{$server->id}/console/commands",
            ['command' => 'list']
        )->assertNoContent(202);

        Queue::assertPushed(SendMinecraftServerCommandJob::class, 6);
    }

    public function test_non_running_server_returns_409_and_does_not_queue_command(): void
    {
        Queue::fake();
        $owner = User::factory()->create();
        $server = MinecraftServer::factory()->for($owner, 'owner')->create(['status' => 'stopped']);

        $this->actingAs($owner)->postJson(
            "/servers/minecraft/{$server->id}/console/commands",
            ['command' => 'list']
        )->assertStatus(409)->assertExactJson([
            'message' => 'Minecraft server is not running.',
        ]);

        Queue::assertNothingPushed();
    }
}
