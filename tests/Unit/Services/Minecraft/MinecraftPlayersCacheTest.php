<?php

namespace Tests\Unit\Services\Minecraft;

use App\Services\Minecraft\MinecraftPlayersCache;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class MinecraftPlayersCacheTest extends TestCase
{
    private const string KEY = 'minecraft:server:42:players';

    private const array UNAVAILABLE = [
        'available' => false, 'online' => null, 'max' => null,
        'players' => null, 'updated_at' => null,
    ];

    private const array RESULT = ['online' => 2, 'max' => 20, 'players' => ['Alex', 'Steve']];

    private function store(): Repository
    {
        $store = $this->mock(Repository::class);
        Cache::shouldReceive('store')->with('redis')->andReturn($store);

        return $store;
    }

    public function test_get_returns_unavailable_state_when_cache_is_empty(): void
    {
        $store = $this->store();
        $store->shouldReceive('get')->once()->with(self::KEY, self::UNAVAILABLE)->andReturn(self::UNAVAILABLE);

        $this->assertSame(self::UNAVAILABLE, (new MinecraftPlayersCache())->get(42));
    }

    public function test_get_returns_cached_state_for_the_requested_server(): void
    {
        $state = ['available' => true, ...self::RESULT, 'updated_at' => '2026-01-01T00:00:00+00:00'];
        $store = $this->store();
        $store->shouldReceive('get')->once()->with('minecraft:server:73:players', self::UNAVAILABLE)->andReturn($state);

        $this->assertSame($state, (new MinecraftPlayersCache())->get(73));
    }

    #[DataProvider('previousStatesForUpdate')]
    public function test_update_persists_current_state_and_reports_relevant_changes(array $previous, bool $changed): void
    {
        $this->travelTo(now()->setDate(2026, 1, 2)->setTime(15, 30)->utc());
        $expected = ['available' => true, ...self::RESULT, 'updated_at' => '2026-01-02T15:30:00+00:00'];
        $store = $this->store();
        $store->shouldReceive('get')->once()->with(self::KEY, self::UNAVAILABLE)->andReturn($previous);
        $store->shouldReceive('put')->once()->with(self::KEY, $expected, 30)->andReturnTrue();

        $this->assertSame($changed, (new MinecraftPlayersCache())->update(42, self::RESULT));
    }

    public static function previousStatesForUpdate(): array
    {
        $same = ['available' => true, ...self::RESULT, 'updated_at' => '2025-01-01T00:00:00+00:00'];

        return [
            'first update' => [self::UNAVAILABLE, true],
            'only timestamp changes' => [$same, false],
            'availability changes' => [array_replace($same, ['available' => false]), true],
            'online count changes' => [array_replace($same, ['online' => 1]), true],
            'maximum count changes' => [array_replace($same, ['max' => 10]), true],
            'player list changes' => [array_replace($same, ['players' => ['Alex']]), true],
            'player order changes' => [array_replace($same, ['players' => ['Steve', 'Alex']]), true],
            'count type changes' => [array_replace($same, ['online' => '2']), true],
        ];
    }

    public function test_update_accepts_empty_player_list_and_zero_counts(): void
    {
        $this->travelTo(now()->setDate(2026, 1, 2)->setTime(15, 30)->utc());
        $result = ['online' => 0, 'max' => 0, 'players' => []];
        $store = $this->store();
        $store->shouldReceive('get')->once()->with(self::KEY, self::UNAVAILABLE)->andReturn(self::UNAVAILABLE);
        $store->shouldReceive('put')->once()->with(self::KEY, ['available' => true, ...$result, 'updated_at' => '2026-01-02T15:30:00+00:00'], 30)->andReturnTrue();

        $this->assertTrue((new MinecraftPlayersCache())->update(42, $result));
    }

    #[DataProvider('previousStatesForUnavailable')]
    public function test_mark_unavailable_clears_data_preserves_timestamp_and_reports_changes(array $previous, bool $changed): void
    {
        $expected = array_replace(self::UNAVAILABLE, ['updated_at' => $previous['updated_at']]);
        $store = $this->store();
        $store->shouldReceive('get')->once()->with(self::KEY, self::UNAVAILABLE)->andReturn($previous);
        $store->shouldReceive('put')->once()->with(self::KEY, $expected, 30)->andReturnTrue();

        $this->assertSame($changed, (new MinecraftPlayersCache())->markUnavailable(42));
    }

    public static function previousStatesForUnavailable(): array
    {
        $unavailable = array_replace(self::UNAVAILABLE, ['updated_at' => '2026-01-01T00:00:00+00:00']);

        return [
            'empty cache' => [self::UNAVAILABLE, false],
            'already unavailable with timestamp' => [$unavailable, false],
            'available' => [array_replace($unavailable, ['available' => true, ...self::RESULT]), true],
            'stale online count' => [array_replace($unavailable, ['online' => 0]), true],
            'stale maximum count' => [array_replace($unavailable, ['max' => 20]), true],
            'stale player list' => [array_replace($unavailable, ['players' => []]), true],
        ];
    }

    #[DataProvider('writeOperations')]
    public function test_failed_write_throws_runtime_exception(string $operation): void
    {
        $store = $this->store();
        $store->shouldReceive('get')->once()->with(self::KEY, self::UNAVAILABLE)->andReturn(self::UNAVAILABLE);
        $store->shouldReceive('put')->once()->andReturnFalse();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Failed to persist Minecraft players cache.');

        $cache = new MinecraftPlayersCache();
        $operation === 'update' ? $cache->update(42, self::RESULT) : $cache->markUnavailable(42);
    }

    public static function writeOperations(): array
    {
        return ['update' => ['update'], 'mark unavailable' => ['markUnavailable']];
    }

    #[DataProvider('readOperations')]
    public function test_read_errors_are_propagated(string $operation): void
    {
        $store = $this->store();
        $store->shouldReceive('get')->once()->andThrow(new RuntimeException('Cache read failed'));
        $store->shouldNotReceive('put');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cache read failed');

        $cache = new MinecraftPlayersCache();
        match ($operation) {
            'get' => $cache->get(42),
            'update' => $cache->update(42, self::RESULT),
            'markUnavailable' => $cache->markUnavailable(42),
        };
    }

    public static function readOperations(): array
    {
        return ['get' => ['get'], ...self::writeOperations()];
    }

    public function test_forget_removes_only_the_requested_server_key(): void
    {
        $store = $this->store();
        $store->shouldReceive('forget')->once()->with(self::KEY)->andReturnTrue();

        (new MinecraftPlayersCache())->forget(42);
    }

    public function test_forget_propagates_cache_errors(): void
    {
        $store = $this->store();
        $store->shouldReceive('forget')->once()->with(self::KEY)->andThrow(new RuntimeException('Cache delete failed'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cache delete failed');
        (new MinecraftPlayersCache())->forget(42);
    }
}
