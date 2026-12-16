<?php

namespace Tests\Unit\Actions;

use App\Actions\VerifyMinecraftNicknameAction;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class VerifyMinecraftNicknameActionTest extends TestCase
{
    #[DataProvider('existingNicknames')]
    public function test_real_mojang_api_finds_existing_nickname(string $nickname): void
    {
        $this->assertTrue((new VerifyMinecraftNicknameAction)->execute($nickname));
    }

    public static function existingNicknames(): array
    {
        return ['maria' => ['maria'], 'enzo' => ['enzo']];
    }

    public function test_not_found_returns_false(): void
    {
        Http::fake(['api.mojang.com/*' => Http::response([], 404)]);

        $this->assertFalse((new VerifyMinecraftNicknameAction)->execute('UnknownNick'));
        Http::assertSent(fn (Request $request) => $request->method() === 'GET'
            && $request->url() === 'https://api.mojang.com/users/profiles/minecraft/UnknownNick');
    }

    public function test_server_error_throws_an_exception(): void
    {
        Http::fake(['api.mojang.com/*' => Http::response([], 500)]);

        $this->expectException(RequestException::class);
        (new VerifyMinecraftNicknameAction)->execute('maria');
    }
}
