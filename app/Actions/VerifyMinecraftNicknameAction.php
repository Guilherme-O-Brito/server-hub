<?php

namespace App\Actions;

use Illuminate\Support\Facades\Http;

class VerifyMinecraftNicknameAction
{
    public function execute(string $nickname): bool
    {
        $response = Http::get('https://api.mojang.com/users/profiles/minecraft/'.rawurlencode($nickname));

        if ($response->notFound()) {
            return false;
        }

        $response->throw();

        return $response->successful();
    }
}
