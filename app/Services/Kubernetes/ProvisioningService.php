<?php 

namespace App\Services\Kubernetes;

use App\Models\ExecutionSlot;
use App\Models\MinecraftServer;
use App\Services\Minecraft\MinecraftRconCredentialService;

class ProvisioningService
{
    public function __construct(protected MinecraftRconCredentialService $minecraftRconCredentialService, protected MinecraftManifestBuilder $minecraftBuilder, protected ExecutionSlotManifestBuilder $slotBuilder, protected KubernetesClient $client)
    {}

    public function provisionMinecraftServer(MinecraftServer $server): void
    {
        $this->client->createConfigMap($this->minecraftBuilder->server_env($server));

        $this->client->createPvc($this->minecraftBuilder->pvc($server));

        $this->client->createDeployment($this->minecraftBuilder->deployment($server));

        $this->client->createService($this->minecraftBuilder->service($server));

    }

    public function updateMinecraftServer(MinecraftServer $server): void
    {
        $this->client->updateConfigMap($server->getEnvName(), $this->minecraftBuilder->server_env($server));
    }

    public function deleteMinecraftServer(MinecraftServer $server): void
    {
        $this->client->deleteDeployment($server->getDeployName());

        $this->client->deletePvc($server->getStorageName());

        $this->client->deleteConfigMap($server->getEnvName());

        $this->client->deleteService($server->getServiceName());

        $this->minecraftRconCredentialService->deleteRconSecret($server);
    }

    public function minecraftPvcExists(MinecraftServer $server): bool
    {
        $pvc = $this->client->findPvc($server->getStorageName());

        if ($pvc === null) {
            return false;
        }

        $this->validateMinecraftResource($server, $pvc);

        if (isset($pvc['metadata']['deletionTimestamp'])) {
            throw new \RuntimeException('Minecraft PVC is being deleted.');
        }

        return true;
    }

    public function reprovisionMinecraftServer(MinecraftServer $server): bool
    {
        if (! $this->minecraftPvcExists($server)) {
            throw new \RuntimeException('Minecraft PVC no longer exists.');
        }

        $deployment = $this->client->findDeployment($server->getDeployName());
        $service = $this->client->findService($server->getServiceName());
        $configMap = $this->client->findConfigMap($server->getEnvName());
        $secret = $this->client->findSecret($server->getRconSecretName());

        foreach ([$deployment, $service, $configMap, $secret] as $resource) {
            if ($resource !== null) {
                $this->validateMinecraftResource($server, $resource);
            }
        }

        if ($deployment !== null) {
            if (! isset($deployment['metadata']['deletionTimestamp'])) {
                $this->client->deleteDeploymentForeground($server->getDeployName());
            }

            return false;
        }

        if ($this->client->listReplicaSetsByLabelSelector('app='.$server->getDeployName()) !== []
            || $this->client->listPodsByLabelSelector('app='.$server->getDeployName()) !== []) {
            return false;
        }

        if ($service !== null) {
            $this->client->deleteService($server->getServiceName());
        }
        if ($configMap !== null) {
            $this->client->deleteConfigMap($server->getEnvName());
        }
        $this->minecraftRconCredentialService->deleteRconSecret($server);

        if ($this->client->findService($server->getServiceName()) !== null
            || $this->client->findConfigMap($server->getEnvName()) !== null
            || $this->client->findSecret($server->getRconSecretName()) !== null) {
            return false;
        }

        $this->client->createConfigMap($this->minecraftBuilder->server_env($server));
        $this->client->createDeployment($this->minecraftBuilder->deployment($server));
        $this->client->createService($this->minecraftBuilder->service($server));

        return true;
    }

    private function validateMinecraftResource(MinecraftServer $server, array $resource): void
    {
        $labels = $resource['metadata']['labels'] ?? [];

        if (($labels['app.kubernetes.io/managed-by'] ?? null) !== 'server-hub'
            || ($labels['server-hub.io/server-id'] ?? null) !== (string) $server->id) {
            throw new \RuntimeException('Minecraft resource does not belong to this server.');
        }
    }

    public function startMinecraftServer(MinecraftServer $server): int
    {
        $this->minecraftRconCredentialService->createRconSecret($server);

        $manifest = $this->minecraftBuilder->deployment($server);
        $manifest['spec']['replicas'] = 1;

        $deployment = $this->client->updateDeployment($server->getDeployName(), $manifest);
        $generation = $deployment['metadata']['generation'] ?? null;

        if (! is_numeric($generation) || (int) $generation < 1) {
            throw new \RuntimeException('Kubernetes did not return the Minecraft Deployment generation.');
        }

        return (int) $generation;
    }

    public function stopMinecraftServer(MinecraftServer $server): int
    {
        $manifest = $this->minecraftBuilder->deployment($server);
        $manifest['spec']['replicas'] = 0;

        $deployment = $this->client->updateDeployment($server->getDeployName(), $manifest);
        $generation = $deployment['metadata']['generation'] ?? null;

        if (! is_numeric($generation) || (int) $generation < 1) {
            throw new \RuntimeException('Kubernetes did not return the Minecraft Deployment generation.');
        }

        return (int) $generation;
    }

    public function isMinecraftServerStopped(MinecraftServer $server, int $deploymentGeneration): bool
    {
        $deployment = $this->client->getDeployment($server->getDeployName());
        $observedGeneration = $deployment['status']['observedGeneration'] ?? 0;
        $replicas = $deployment['spec']['replicas'] ?? null;

        if ((int) $observedGeneration < $deploymentGeneration || (int) $replicas !== 0) {
            return false;
        }

        return $this->client->listPodsByLabelSelector('app='.$server->getDeployName()) === [];
    }

    public function isMinecraftServerStarted(MinecraftServer $server, int $deploymentGeneration): bool
    {
        $deployment = $this->client->getDeployment($server->getDeployName());

        return (int) ($deployment['status']['observedGeneration'] ?? 0) >= $deploymentGeneration
            && (int) ($deployment['spec']['replicas'] ?? 0) === 1
            && (int) ($deployment['status']['updatedReplicas'] ?? 0) === 1
            && (int) ($deployment['status']['readyReplicas'] ?? 0) === 1
            && (int) ($deployment['status']['replicas'] ?? 0) === 1;
    }

    public function deleteMinecraftRconSecret(MinecraftServer $server): void
    {
        $this->minecraftRconCredentialService->deleteRconSecret($server);
    }

    public function provisionExecutionSlotService(ExecutionSlot $slot): void
    {
        $this->client->createService($this->slotBuilder->service($slot));
    }

    public function updateExecutionSlotService(ExecutionSlot $slot):void
    {
        $this->client->updateService($slot->service_name, $this->slotBuilder->service($slot));
    }

    public function deleteExecutionSlotService(ExecutionSlot $slot): void
    {
        $this->client->deleteService($slot->service_name);
    }
}
