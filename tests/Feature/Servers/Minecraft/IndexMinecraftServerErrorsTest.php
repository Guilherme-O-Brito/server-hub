<?php

namespace Tests\Feature\Servers\Minecraft;

use App\enums\MinecraftServerStatus;
use App\Models\MinecraftServer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IndexMinecraftServerErrorsTest extends TestCase
{
    use RefreshDatabase;

    private const ROUTE = '/admin/servers/minecraft/errors';

    public function test_platform_admin_receives_only_recorded_errors_and_requested_fields(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $firstOwner = User::factory()->create(['name' => 'Ana', 'is_admin' => false]);
        $secondOwner = User::factory()->create(['name' => 'Bruno', 'is_admin' => false]);

        $zeta = MinecraftServer::factory()->for($secondOwner, 'owner')->create([
            'server_name' => 'Zeta',
            'status' => MinecraftServerStatus::DeleteFailed,
            'last_error' => "Deletion failed\nDetails",
            'operation_id' => $this->operationId(1),
        ]);
        $alpha = MinecraftServer::factory()->for($firstOwner, 'owner')->create([
            'server_name' => 'Alpha',
            'status' => MinecraftServerStatus::Failed,
            'last_error' => '{"reason":"Unavailable"}',
        ]);
        $beta = MinecraftServer::factory()->for($secondOwner, 'owner')->create([
            'server_name' => 'Beta',
            'status' => MinecraftServerStatus::Running,
            'last_error' => 'Previous failure',
        ]);
        MinecraftServer::factory()->for($firstOwner, 'owner')->create([
            'server_name' => 'Null error',
            'status' => MinecraftServerStatus::Failed,
            'last_error' => null,
        ]);
        MinecraftServer::factory()->for($firstOwner, 'owner')->create([
            'server_name' => 'Empty error',
            'status' => MinecraftServerStatus::Failed,
            'last_error' => '',
        ]);

        $this->actingAs($admin)->getJson(self::ROUTE)
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson([
                ['id' => $alpha->id, 'server_name' => 'Alpha', 'owner' => 'Ana', 'last_error' => '{"reason":"Unavailable"}'],
                ['id' => $beta->id, 'server_name' => 'Beta', 'owner' => 'Bruno', 'last_error' => 'Previous failure'],
                ['id' => $zeta->id, 'server_name' => 'Zeta', 'owner' => 'Bruno', 'last_error' => "Deletion failed\nDetails"],
            ]);
    }

    public function test_platform_admin_receives_empty_array_when_no_errors_exist(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $owner = User::factory()->create();
        MinecraftServer::factory()->for($owner, 'owner')->create(['last_error' => null]);

        $this->actingAs($admin)->getJson(self::ROUTE)
            ->assertOk()
            ->assertExactJson([]);
    }

    public function test_guest_cannot_access_error_details(): void
    {
        $this->getJson(self::ROUTE)->assertUnauthorized();
    }

    public function test_server_owner_without_platform_admin_role_cannot_access_error_details(): void
    {
        $owner = User::factory()->create(['is_admin' => false]);
        MinecraftServer::factory()->for($owner, 'owner')->create(['last_error' => 'Sensitive error']);

        $this->actingAs($owner)->getJson(self::ROUTE)
            ->assertForbidden()
            ->assertJsonMissing(['last_error' => 'Sensitive error']);
    }

    public function test_server_admin_without_platform_admin_role_cannot_access_error_details(): void
    {
        $owner = User::factory()->create(['is_admin' => false]);
        $serverAdmin = User::factory()->create(['is_admin' => false]);
        $server = MinecraftServer::factory()->for($owner, 'owner')->create(['last_error' => 'Sensitive error']);
        $server->admins()->attach($serverAdmin);

        $this->actingAs($serverAdmin)->getJson(self::ROUTE)
            ->assertForbidden()
            ->assertJsonMissing(['last_error' => 'Sensitive error']);
    }
}
