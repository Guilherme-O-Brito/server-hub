<?php

namespace App\Console\Commands;

use App\Services\Minecraft\MinecraftConsoleConnectionManager;
use Amp\CancelledException;
use Amp\DeferredCancellation;
use Amp\Redis\Connection\RedisConnection;
use Illuminate\Console\Command;
use Illuminate\Support\ConfigurationUrlParser;
use Illuminate\Support\Facades\Log;
use Revolt\EventLoop;
use RuntimeException;
use Throwable;
use App\Services\Minecraft\MinecraftQueryManager;
use App\Services\Minecraft\MinecraftQueryLifeCycle;

use function Amp\delay;
use function Amp\Redis\createRedisConnector;

class MinecraftConsoleRelay extends Command
{
    protected $signature = 'minecraft:console-relay';

    protected $description = 'Monitors Minecraft server consoles';

    public function handle(MinecraftConsoleConnectionManager $manager): int 
    {
        $queryManager = app(MinecraftQueryManager::class);

        $queryLifecycle = app(MinecraftQueryLifeCycle::class);

        $stop = new DeferredCancellation();

        $connection = null;

        $prefix = (string) config('database.redis.options.prefix', '');
        $channel = $prefix . (string) config('minecraftconsole.redis_channel');

        $reconnectDelay = (float) config('minecraftconsole.redis_reconnect_delay');

        $reconciliationInterval = (float) config('minecraftconsole.reconciliation_interval');

        $redisConfig = (new ConfigurationUrlParser())->parseConfiguration(config('database.redis.default'));

        $host = $redisConfig['host'];
        $port = $redisConfig['port'];

        $connector = createRedisConnector(
            "redis://{$host}:{$port}"
        );

        // it addresses the conclusion of the process.
        $stopHandler = function () use ($stop, &$connection): void 
        {
            $stop->cancel();

            $connection?->close();
        };

        $signals = [
            EventLoop::onSignal(SIGTERM, $stopHandler),
            EventLoop::onSignal(SIGINT, $stopHandler),
        ];

        // periodic security reconciliation.
        $reconciliation = EventLoop::repeat(
            $reconciliationInterval,
            function () use ($manager, $stop, $queryLifecycle): void {
                if ($stop->isCancelled()) {
                    return;
                }

                try {
                    $this->reconcileAll(
                        fn () => $manager->syncAll(),
                        $queryLifecycle
                    );
                } catch (Throwable $e) {
                    Log::error(
                        'Failure in console reconciliation',
                        ['exception' => $e::class]
                    );
                }
            }
        );

        $this->info('Minecraft Console Relay started.');

        try {
            while (!$stop->isCancelled()) {
                try {
                    $connection = $connector->connect(
                        $stop->getCancellation()
                    );

                    $stop->getCancellation()->throwIfRequested();

                    // Limits the authentication time
                    // and confirmation of the signature.
                    $setupTimeout = EventLoop::delay(5, fn () => $connection->close());

                    try {
                        $this->authenticate(
                            $connection,
                            $redisConfig
                        );

                        $connection->send(
                            'SUBSCRIBE',
                            $channel
                        );

                        $response = $connection->receive()?->unwrap();

                        if (
                            !is_array($response) ||
                            ($response[0] ?? null) !== 'subscribe' ||
                            ($response[1] ?? null) !== $channel
                        ) {
                            throw new RuntimeException(
                                'Redis subscription not confirmed.'
                            );
                        }
                    } finally {
                        EventLoop::cancel($setupTimeout);
                    }

                    // Retrieves active servers and changes
                    // that occurred during a disconnection.
                    $this->reconcileAll(
                        fn () => $manager->syncAll(),
                        $queryLifecycle
                    );

                    $this->info(
                        "Listening to Redis channel: {$channel}"
                    );

                    while (!$stop->isCancelled()) {
                        $response = $connection->receive()?->unwrap();

                        if ($response === null) {
                            break;
                        }

                        if (
                            !is_array($response) ||
                            ($response[0] ?? null) !== 'message' ||
                            ($response[1] ?? null) !== $channel
                        ) {
                            continue;
                        }

                        $this->processMessage($response[2] ?? null, $manager, $queryLifecycle);
                    }
                } catch (Throwable $e) {
                    if (!$stop->isCancelled()) {
                        Log::warning(
                            'Console Relay Redis connection failure',
                            ['exception' => $e::class]
                        );
                    }
                } finally {
                    $connection?->close();
                    $connection = null;
                }

                if (!$stop->isCancelled()) {
                    delay(
                        $reconnectDelay,
                        cancellation: $stop->getCancellation()
                    );
                }
            }
        } catch (CancelledException) {
            // Closure requested.
        } finally {
            $stop->cancel();

            EventLoop::cancel($reconciliation);

            $connection?->close();

            foreach ($signals as $signal) {
                EventLoop::cancel($signal);
            }

            $this->runLifecycleOperation(
                'query.shutdown',
                fn () => $queryManager->stopAll(
                    broadcast: false
                )
            );

            $this->runLifecycleOperation(
                'console.shutdown',
                fn () => $manager->shutdown()
            );

            $this->info('Minecraft Console Relay has ended.');
        }

        return self::SUCCESS;
    }

    private function authenticate(RedisConnection $connection, #[\SensitiveParameter] array $config): void 
    {
        $username = (string) ($config['username'] ?? '');
        $password = (string) ($config['password'] ?? '');

        if ($username === '' && $password === '') {
            return;
        }

        if ($username !== '') {
            $connection->send(
                'AUTH',
                $username,
                $password
            );
        } else {
            $connection->send('AUTH', $password);
        }

        if ($connection->receive()?->unwrap() !== 'OK') {
            throw new RuntimeException(
                'Redis authentication refused.'
            );
        }
    }

    private function processMessage(mixed $message, MinecraftConsoleConnectionManager $manager, MinecraftQueryLifeCycle $queryLifecycle): void
    {
        if (!is_string($message)) {
            return;
        }

        $payload = json_decode($message, true);

        $serverId = $payload['server_id'] ?? null;

        if (!is_int($serverId) || $serverId <= 0) {
            Log::warning(
                'Invalid Redis notification for the Console Relay'
            );

            return;
        }

        try {
            $this->runLifecycleOperation('console.sync',
                fn () => $manager->sync($serverId)
            );

            $this->runLifecycleOperation('query.sync',
                fn () => $queryLifecycle->syncServer($serverId)
            );

            Log::debug('Synced Minecraft Console', [
                'server_id' => $serverId,
            ]);
        } catch (Throwable $e) {
            Log::error(
                'Failed to sync Minecraft console',
                [
                    'server_id' => $serverId,
                    'exception' => $e::class,
                ]
            );
        }
    }

    private function runLifecycleOperation(string $operation, callable $callback): void 
    {
        try {
            $callback();
        } catch (Throwable $exception) {
            Log::error('Minecraft relay lifecycle operation failed.', [
                'operation' => $operation,
                'exception' => $exception,
            ]);
        }
    }

    private function reconcileAll(callable $syncConsole, MinecraftQueryLifecycle $queryLifecycle): void 
    {
        $this->runLifecycleOperation(
            'console.reconcile',
            $syncConsole
        );

        $this->runLifecycleOperation(
            'query.reconcile',
            fn () => $queryLifecycle->reconcile()
        );
    }
}
