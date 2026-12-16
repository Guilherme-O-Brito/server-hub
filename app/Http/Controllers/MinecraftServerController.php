<?php

namespace App\Http\Controllers;

use App\Actions\ToggleMinecraftServerOnlineModeAction;

use App\Actions\CreateMinecraftServerAction;
use App\Actions\DeleteMinecraftServerAction;
use App\Actions\RecoverMinecraftServerAction;
use App\Actions\StartMinecraftServerAction;
use App\Actions\StopMinecraftServerAction;
use App\Actions\UpdateMinecraftServerAction;
use App\Exceptions\MinecraftServerStateException;
use App\Exceptions\NoExecutionSlotAvailableException;
use App\Events\MinecraftPlayersUpdated;
use App\Http\Requests\CreateMinecraftServerRequest;
use App\Http\Requests\UpdateMinecraftServerRequest;
use App\Models\MinecraftServer;
use App\Services\Minecraft\MinecraftPlayersCache;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Http\Request;

class MinecraftServerController extends Controller
{   
    public function adminErrors()
    {
        $servers = MinecraftServer::query()
            ->leftJoin('users', 'minecraft_servers.owner_id', '=', 'users.id')
            ->whereNotNull('minecraft_servers.last_error')
            ->where('minecraft_servers.last_error', '<>', '')
            ->orderBy('minecraft_servers.server_name')
            ->orderBy('minecraft_servers.id')
            ->toBase()
            ->get([
                'minecraft_servers.id',
                'minecraft_servers.server_name',
                'users.name as owner',
                'minecraft_servers.last_error',
            ]);

        return response()->json($servers)->header('Cache-Control', 'no-store');
    }

    public function index(Request $request)
    {   
        
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'page' => ['nullable', 'integer', 'min:1']
        ]);
        
        $user = $request->user();
        
        $search = trim($validated['search'] ?? '');

        $servers = MinecraftServer::query()
            ->visibleToUser($user)
            ->with([
                'version',
                'executionSlot',
                'admins' => function (BelongsToMany $query) use ($user) {
                    $query->where('users.id', $user->id);
                },
            ])
            ->when($search !== '',
                fn ($query) => $query->where(
                    'server_name',
                    'like',
                    '%'.$search.'%'
                )
            )->orderBy('server_name')->orderBy('id')
            ->paginate(8)->withQueryString()->through(function (MinecraftServer $server) use ($user) {
                $server->setAttribute(
                'access_role',
                    $server->accessRoleFor($user)
                );

                $server->unsetRelation('admins');

                return $server;
            });
        
        return response()->json($servers);
    }

    public function get(Request $request, MinecraftServer $minecraftServer)
    {
        if ($request->user()->cannot('view', $minecraftServer)) {
            abort(403);
        }

        $user = $request->user();

        $minecraftServer->load([
            'version',
            'executionSlot',
            'admins' => fn (BelongsToMany $query) => $query->where('users.id', $user->id),
        ]);

        $minecraftServer->setAttribute(
            'access_role',
            $minecraftServer->accessRoleFor($user)
        );

        $minecraftServer->unsetRelation('admins');

        return response()->json($minecraftServer);
    }

    public function players(Request $request, MinecraftServer $minecraftServer, MinecraftPlayersCache $cache)
    {
        if ($request->user()->cannot('view', $minecraftServer)) {
            abort(403);
        }

        $event = new MinecraftPlayersUpdated($minecraftServer->id, $cache->get($minecraftServer->id));

        return response()->json($event->broadcastWith())->header('Cache-Control', 'no-store');
    }

    public function create(CreateMinecraftServerRequest $request, CreateMinecraftServerAction $action) {
        $validated = $request->validated();

        $user = auth()->user();

        $action->execute($user, $validated);
        
        return response()->json(['message' => 'Minecraft server created successfully'], 201);

    }

    public function update(UpdateMinecraftServerRequest $request, MinecraftServer $minecraftServer, UpdateMinecraftServerAction $action)
    {
        if ($request->user()->cannot('update', $minecraftServer)) {
            abort(403);
        }

        $validated = $request->validated();

        $user = $request->user();
        try {
            $action->execute($user, $minecraftServer, $validated);
        } catch (MinecraftServerStateException $e) {
            return response()->json(['message' => $e->getMessage()], $e->statusCode());
        }
        
        return response()->json(['message' => 'Minecraft server successfully modified']);
    }

    public function toggleOnlineMode(Request $request, MinecraftServer $minecraftServer, ToggleMinecraftServerOnlineModeAction $action)
    {
        if ($request->user()->cannot('update', $minecraftServer)) {
            abort(403);
        }

        try {
            $action->execute($minecraftServer);
        } catch (MinecraftServerStateException $e) {
            return response()->json(['message' => $e->getMessage()], $e->statusCode());
        }

        return response()->json(['message' => 'Minecraft server online mode toggled.']);
    }

    public function delete(Request $request, MinecraftServer $minecraftServer, DeleteMinecraftServerAction $action) 
    {
        if ($request->user()->cannot('delete', $minecraftServer)) {
            abort(403);
        }
        try {
            $action->execute($minecraftServer);
        } catch (MinecraftServerStateException $e) {
            return response()->json(['message' => $e->getMessage()], $e->statusCode());
        }

        return response()->json(['message' => 'Server successfully deleted']);
    }

    public function start(Request $request, MinecraftServer $minecraftServer, StartMinecraftServerAction $action)
    {
        if ($request->user()->cannot('start', $minecraftServer)) {
            abort(403);
        }

        try {
            $action->execute($minecraftServer);
            return response()->json(['message' => 'Minecraft server is starting']);
        } catch (NoExecutionSlotAvailableException|MinecraftServerStateException $e) {
            return response()->json(['message' => $e->getMessage()], $e->statusCode());
        }

    }

    public function stop(Request $request, MinecraftServer $minecraftServer, StopMinecraftServerAction $action)
    {
        if ($request->user()->cannot('stop', $minecraftServer)) {
            abort(403);
        }

        try {
            $action->execute($minecraftServer);
            return response()->json(['message' => 'Minecraft server is stopping']);
        } catch (MinecraftServerStateException $e) {
            return response()->json(['message' => $e->getMessage()], $e->statusCode());
        }
    }

    public function recover(MinecraftServer $minecraftServer, RecoverMinecraftServerAction $action)
    {
        try {
            $action->execute($minecraftServer);

            return response()->json(['message' => 'Minecraft server recovery has started'], 202);
        } catch (MinecraftServerStateException $e) {
            return response()->json(['message' => $e->getMessage()], $e->statusCode());
        }
    }

}
