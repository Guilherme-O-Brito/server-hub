<?php

namespace App\Http\Controllers;

use App\Actions\MinecraftConsole\SendMinecraftServerCommandAction;
use App\enums\MinecraftServerStatus;
use App\Exceptions\MinecraftServerStateException;
use App\Http\Requests\MinecraftCommandRequest;
use App\Models\MinecraftServer;
use App\Services\Minecraft\MinecraftConsoleService;
use App\Services\Minecraft\MinecraftRconCredentialService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class MinecraftConsoleController extends Controller
{
    public function history(Request $request, MinecraftServer $minecraftServer, MinecraftConsoleService $console, MinecraftRconCredentialService $credentials) 
    {
        if ($request->user()->cannot('useConsole', $minecraftServer)) {
            abort(403);
        }

        $minecraftServer->refresh();
        if ($minecraftServer->status !== MinecraftServerStatus::Running) {
            return response()->json([
                'message' => 'Minecraft server is not running.',
            ], 409);
        }

        try {
            $history = $console->getHistory(
                "{$minecraftServer->getServiceName()}.games.svc.cluster.local",
                $credentials->readRconSecret($minecraftServer)
            );
        } catch (Throwable $e) {
            Log::error('Minecraft console history retrieval failed.', [
                'minecraft_server_id' => $minecraftServer->id,
                'exception' => $e::class,
            ]);

            abort(503);
        }

        return response()->json($history);
    }

    public function sendCommand(MinecraftCommandRequest $request, MinecraftServer $minecraftServer, SendMinecraftServerCommandAction $action)
    {

        if ($request->user()->cannot('useConsole', $minecraftServer)) {
            abort(403);
        }

        try {
            $action->execute($minecraftServer, $request->validated('command'));
        } catch (MinecraftServerStateException $e) {
            return response()->json(['message' => $e->getMessage()], $e->statusCode());
        } catch (Throwable $e) {
            report($e);
            abort(503);
        }

        return response()->noContent(202);
    }
}
