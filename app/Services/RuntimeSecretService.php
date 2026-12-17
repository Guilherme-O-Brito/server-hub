<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

class RuntimeSecretService
{
    public function store(string $key, string $secret): bool
    {
        return Cache::store('redis')->forever(
            $this->key($key),
            Crypt::encryptString($secret)
        );
    }

    public function get(string $key): ?string
    {
        $secret = Cache::store('redis')->get(
            $this->key($key)
        );

        return $secret === null
            ? null
            : Crypt::decryptString($secret);
    }

    public function delete(string $key): bool
    {
        return Cache::store('redis')->forget(
            $this->key($key)
        );
    }

    private function key(string $key): string
    {
        return "runtime-secrets:{$key}";
    }
}
