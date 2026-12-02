<?php

namespace App\Http\Controllers;

use App\Actions\MinecraftConsole\SendMinecraftServerCommandAction;
use App\Exceptions\MinecraftServerStateException;
use App\Http\Requests\MinecraftCommandRequest;
use App\Models\MinecraftServer;
use Throwable;

class MinecraftConsoleController extends Controller
{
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
