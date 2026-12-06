<?php

namespace App\Console\Commands;

use App\Services\Minecraft\MinecraftConsoleConnectionManager;
use Illuminate\Console\Command;

use function Amp\delay;

class TestMinecraftConsole extends Command
{
    protected $signature =
        'minecraft:test-console {serverIds*}';

    protected $description =
        'Testa o gerenciador de conexões Minecraft';

    public function handle(
        MinecraftConsoleConnectionManager $manager
    ): int {
        try {
            foreach ($this->argument('serverIds') as $id) {
                $manager->sync((int) $id);

                $this->info(
                    "Monitoramento solicitado: {$id}"
                );
            }

            delay(60);
        } finally {
            $manager->shutdown();
        }

        return self::SUCCESS;
    }
}
