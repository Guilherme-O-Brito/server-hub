<?php

namespace Tests\Unit\Services;

use App\Services\RuntimeSecretService;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Tests\TestCase;

class RuntimeSecretServiceTest extends TestCase
{
    public function test_store_encrypts_secret_and_stores_it_forever_in_redis(): void
    {
        $cache = $this->createMock(Repository::class);
        Cache::shouldReceive('store')->once()->with('redis')->andReturn($cache);
        Crypt::shouldReceive('encryptString')->once()->with('plain-secret')->andReturn('encrypted-secret');
        $cache->expects($this->once())
            ->method('forever')
            ->with('runtime-secrets:service-key', 'encrypted-secret')
            ->willReturn(true);

        $this->assertTrue((new RuntimeSecretService())->store('service-key', 'plain-secret'));
    }

    public function test_get_returns_null_when_secret_is_missing(): void
    {
        $cache = $this->createMock(Repository::class);
        Cache::shouldReceive('store')->once()->with('redis')->andReturn($cache);
        $cache->expects($this->once())
            ->method('get')
            ->with('runtime-secrets:service-key')
            ->willReturn(null);
        Crypt::shouldReceive('decryptString')->never();

        $this->assertNull((new RuntimeSecretService())->get('service-key'));
    }

    public function test_get_decrypts_the_cached_secret(): void
    {
        $cache = $this->createMock(Repository::class);
        Cache::shouldReceive('store')->once()->with('redis')->andReturn($cache);
        $cache->expects($this->once())
            ->method('get')
            ->with('runtime-secrets:service-key')
            ->willReturn('encrypted-secret');
        Crypt::shouldReceive('decryptString')->once()->with('encrypted-secret')->andReturn('plain-secret');

        $this->assertSame('plain-secret', (new RuntimeSecretService())->get('service-key'));
    }

    public function test_delete_forgets_the_namespaced_secret_from_redis(): void
    {
        $cache = $this->createMock(Repository::class);
        Cache::shouldReceive('store')->once()->with('redis')->andReturn($cache);
        $cache->expects($this->once())
            ->method('forget')
            ->with('runtime-secrets:service-key')
            ->willReturn(true);

        $this->assertTrue((new RuntimeSecretService())->delete('service-key'));
    }
}
