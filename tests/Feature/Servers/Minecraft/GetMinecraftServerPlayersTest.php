<?php

namespace Tests\Feature\Servers\Minecraft;

use App\Events\MinecraftPlayersUpdated;
use App\Models\MinecraftServer;
use App\Models\User;
use App\Services\Minecraft\MinecraftQueryLifeCycle;
use App\Services\Minecraft\MinecraftQueryManager;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class GetMinecraftServerPlayersTest extends TestCase
{
    use RefreshDatabase;

    private const STATE = [
        'available' => true,
        'online' => 2,
        'max' => 20,
        'players' => ['Alex', 'Steve'],
        'updated_at' => '2026-12-15T12:00:00+00:00',
    ];

    public function test_owner_receives_the_cached_state_without_dispatching_events_jobs_or_relay_operations(): void
    {
        Event::fake();
        Queue::fake();
        $owner = User::factory()->create();
        $server = MinecraftServer::factory()->for($owner, 'owner')->create();
        $store = $this->cacheStore();
        $store->put("minecraft:server:{$server->id}:players", self::STATE, 30);
        $manager = $this->mock(MinecraftQueryManager::class);
        $manager->shouldNotReceive('start');
        $manager->shouldNotReceive('stop');
        $lifecycle = $this->mock(MinecraftQueryLifeCycle::class);
        $lifecycle->shouldNotReceive('syncServer');
        $lifecycle->shouldNotReceive('reconcile');

        $response = $this->actingAs($owner)->getJson("/servers/minecraft/{$server->id}/players");

        $response->assertOk()->assertExactJson(['server_id' => $server->id, ...self::STATE]);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(self::STATE, $store->get("minecraft:server:{$server->id}:players"));
        Event::assertNotDispatched(MinecraftPlayersUpdated::class);
        Queue::assertNothingPushed();
    }

    public function test_server_admin_can_read_the_cached_players(): void
    {
        $owner = User::factory()->create();
        $admin = User::factory()->create(['is_admin' => false]);
        $server = MinecraftServer::factory()->for($owner, 'owner')->create();
        $server->admins()->attach($admin);
        $this->cacheStore()->put("minecraft:server:{$server->id}:players", self::STATE, 30);

        $this->actingAs($admin)->getJson("/servers/minecraft/{$server->id}/players")
            ->assertOk()->assertExactJson(['server_id' => $server->id, ...self::STATE]);
    }

    public function test_empty_cache_returns_the_same_unavailable_shape_as_the_event(): void
    {
        $owner = User::factory()->create();
        $server = MinecraftServer::factory()->for($owner, 'owner')->create();
        $this->cacheStore();

        $this->actingAs($owner)->getJson("/servers/minecraft/{$server->id}/players")
            ->assertOk()->assertExactJson([
                'server_id' => $server->id,
                'available' => false,
                'online' => null,
                'max' => null,
                'players' => null,
                'updated_at' => null,
            ]);
    }

    #[DataProvider('cachedStates')]
    public function test_returns_available_or_unavailable_cached_values_without_modification(array $state): void
    {
        $owner = User::factory()->create();
        $server = MinecraftServer::factory()->for($owner, 'owner')->create();
        $this->cacheStore()->put("minecraft:server:{$server->id}:players", $state, 30);

        $this->actingAs($owner)->getJson("/servers/minecraft/{$server->id}/players")
            ->assertOk()->assertExactJson(['server_id' => $server->id, ...$state]);
    }

    public static function cachedStates(): array
    {
        return [
            'no players online' => [[
                'available' => true, 'online' => 0, 'max' => 20, 'players' => [],
                'updated_at' => '2026-12-15T12:00:00+00:00',
            ]],
            'unavailable after a previous update' => [[
                'available' => false, 'online' => null, 'max' => null, 'players' => null,
                'updated_at' => '2026-12-15T12:00:00+00:00',
            ]],
        ];
    }

    #[DataProvider('unauthorizedRoles')]
    public function test_unrelated_users_cannot_read_players_even_if_they_are_platform_admins(bool $platformAdmin): void
    {
        $owner = User::factory()->create();
        $user = User::factory()->create(['is_admin' => $platformAdmin]);
        $server = MinecraftServer::factory()->for($owner, 'owner')->create();
        Cache::shouldReceive('store')->never();

        $this->actingAs($user)->getJson("/servers/minecraft/{$server->id}/players")->assertForbidden();
    }

    public static function unauthorizedRoles(): array
    {
        return ['regular user' => [false], 'platform admin' => [true]];
    }

    public function test_guest_cannot_read_players(): void
    {
        $server = MinecraftServer::factory()->create();
        Cache::shouldReceive('store')->never();

        $this->getJson("/servers/minecraft/{$server->id}/players")->assertUnauthorized();
    }

    public function test_missing_and_non_numeric_server_ids_return_not_found(): void
    {
        $user = User::factory()->create();
        Cache::shouldReceive('store')->never();

        $this->actingAs($user)->getJson('/servers/minecraft/999999/players')->assertNotFound();
        $this->actingAs($user)->getJson('/servers/minecraft/not-a-number/players')->assertNotFound();
    }

    public function test_cache_read_failure_is_not_reported_as_an_empty_state(): void
    {
        $owner = User::factory()->create();
        $server = MinecraftServer::factory()->for($owner, 'owner')->create();
        $store = $this->mock(\Illuminate\Contracts\Cache\Repository::class);
        $store->shouldReceive('get')->once()->andThrow(new RuntimeException('Cache unavailable'));
        Cache::shouldReceive('store')->once()->with('redis')->andReturn($store);

        $this->actingAs($owner)->getJson("/servers/minecraft/{$server->id}/players")->assertInternalServerError();
    }

    private function cacheStore(): Repository
    {
        $store = new Repository(new ArrayStore());
        Cache::shouldReceive('store')->with('redis')->andReturn($store);

        return $store;
    }
}
