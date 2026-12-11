<?php

namespace App\Services\Minecraft;

use App\enums\MinecraftServerStatus;
use App\Models\MinecraftServer;

class MinecraftQueryLifeCycle
{
    public function __construct(
        private readonly MinecraftQueryManager $manager
    ) {}

    /**
     * Synchronizes a specific server.
     *
     * @param callable(MinecraftServer): string $resolveHost
     */
    public function syncServer(int $serverId, callable $resolveHost): void 
    {
        $server = MinecraftServer::query()
            ->whereKey($serverId)
            ->where('status', MinecraftServerStatus::Running)
            ->first();

        if ($server === null) {
            $this->manager->stop(
                serverId: $serverId,
                broadcast: $this->manager->isMonitoring(
                    $serverId
                )
            );

            return;
        }

        $this->startMonitoring($server, $resolveHost);
    }

    /**
     * Synchronizes all running servers.
     *
     * @param callable(MinecraftServer): string $resolveHost
     */
    public function reconcile(callable $resolveHost): void 
    {
        $servers = MinecraftServer::query()
            ->where('status', MinecraftServerStatus::Running)
            ->get();

        $runningIds = $servers->modelKeys();

        // Ends monitoring activities that should not exist.
        foreach ($this->manager->getMonitoredServerIds() as $serverId) {
            if (!in_array($serverId, $runningIds, true)) {
                $this->manager->stop($serverId);
            }
        }

        // Initiates monitoring processes that do not yet exist.
        foreach ($servers as $server) {
            $this->startMonitoring($server, $resolveHost);
        }
    }

    private function startMonitoring(MinecraftServer $server,callable $resolveHost): void 
    {
        $serverId = (int) $server->id;

        if ($this->manager->isMonitoring($serverId)) {
            return;
        }

        $host = $resolveHost($server);

        $this->manager->start(
            serverId: $serverId,
            host: $host,
            port: 25565
        );
    }
}