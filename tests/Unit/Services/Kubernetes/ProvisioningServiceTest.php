<?php

namespace Tests\Unit\Services\Kubernetes;

use App\enums\MinecraftServerStatus;
use App\enums\ExecutionSlotStatus;
use App\Models\ExecutionSlot;
use App\Models\MinecraftServer;
use App\Models\User;
use App\Services\Kubernetes\ExecutionSlotManifestBuilder;
use App\Services\Kubernetes\KubernetesClient;
use App\Services\Kubernetes\MinecraftManifestBuilder;
use App\Services\Kubernetes\ProvisioningService;
use App\Services\Minecraft\MinecraftRconCredentialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProvisioningServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_provision_minecraft_server_uses_builders_and_client_and_marks_server_stopped(): void
    {
        $owner = User::factory()->create();

        $minecraftServer = MinecraftServer::factory()->for($owner, 'owner')->create([
            'server_name' => 'Provisioned Server',
            'motd' => 'Provisioning motd',
            'difficulty' => 3,
            'force_gamemode' => false,
            'allow_flight' => true,
        ]);

        $minecraftServer->whitelist()->create([
            'nickname' => 'Steve_01',
        ]);

        $builder = $this->createMock(MinecraftManifestBuilder::class);
        $slotBuilder = $this->createMock(ExecutionSlotManifestBuilder::class);
        $client = $this->createMock(KubernetesClient::class);
        $credentials = $this->createMock(MinecraftRconCredentialService::class);

        $configMapManifest = ['kind' => 'ConfigMap'];
        $pvcManifest = ['kind' => 'PersistentVolumeClaim'];
        $deploymentManifest = ['kind' => 'Deployment'];
        $serviceManifest = ['kind' => 'Service'];

        $builder->expects($this->once())
            ->method('server_env')
            ->with($minecraftServer)
            ->willReturn($configMapManifest);

        $builder->expects($this->once())
            ->method('pvc')
            ->with($minecraftServer)
            ->willReturn($pvcManifest);

        $builder->expects($this->once())
            ->method('deployment')
            ->with($minecraftServer)
            ->willReturn($deploymentManifest);

        $builder->expects($this->once())
            ->method('service')
            ->with($minecraftServer)
            ->willReturn($serviceManifest);

        $client->expects($this->once())
            ->method('createConfigMap')
            ->with($configMapManifest)
            ->willReturn([]);

        $client->expects($this->once())
            ->method('createPvc')
            ->with($pvcManifest)
            ->willReturn([]);

        $client->expects($this->once())
            ->method('createDeployment')
            ->with($deploymentManifest)
            ->willReturn([]);

        $client->expects($this->once())
            ->method('createService')
            ->with($serviceManifest)
            ->willReturn([]);

        $service = $this->newProvisioningService($builder, $slotBuilder, $client, $credentials);

        $service->provisionMinecraftServer($minecraftServer);

        $minecraftServer->refresh();

        $this->assertSame(MinecraftServerStatus::Stopped, $minecraftServer->status);
    }

    public function test_delete_minecraft_server_uses_delete_calls_for_all_resources(): void
    {
        $owner = User::factory()->create();

        $minecraftServer = MinecraftServer::factory()->for($owner, 'owner')->create([
            'server_name' => 'Delete Server',
            'motd' => 'Delete motd',
            'difficulty' => 1,
            'force_gamemode' => true,
            'allow_flight' => false,
        ]);

        $builder = $this->createMock(MinecraftManifestBuilder::class);
        $slotBuilder = $this->createMock(ExecutionSlotManifestBuilder::class);
        $client = $this->createMock(KubernetesClient::class);
        $credentials = $this->createMock(MinecraftRconCredentialService::class);

        $client->expects($this->once())
            ->method('deleteDeployment')
            ->with("minecraft-{$minecraftServer->id}");

        $client->expects($this->once())
            ->method('deletePvc')
            ->with("minecraft-{$minecraftServer->id}-storage");

        $client->expects($this->once())
            ->method('deleteConfigMap')
            ->with("minecraft-env-{$minecraftServer->id}");

        $client->expects($this->once())
            ->method('deleteService')
            ->with("minecraft-{$minecraftServer->id}-console-service");

        $credentials->expects($this->once())
            ->method('deleteRconSecret')
            ->with($minecraftServer);

        $service = $this->newProvisioningService($builder, $slotBuilder, $client, $credentials);

        $service->deleteMinecraftServer($minecraftServer);
    }

    public function test_update_minecraft_server_updates_existing_config_map_and_marks_server_stopped(): void
    {
        $owner = User::factory()->create();

        $minecraftServer = MinecraftServer::factory()->for($owner, 'owner')->create([
            'server_name' => 'Updated Server',
            'motd' => 'Updated motd',
            'difficulty' => 2,
            'force_gamemode' => false,
            'allow_flight' => true,
        ]);

        $builder = $this->createMock(MinecraftManifestBuilder::class);
        $slotBuilder = $this->createMock(ExecutionSlotManifestBuilder::class);
        $client = $this->createMock(KubernetesClient::class);
        $credentials = $this->createMock(MinecraftRconCredentialService::class);

        $configMapManifest = ['kind' => 'ConfigMap'];

        $builder->expects($this->once())
            ->method('server_env')
            ->with($minecraftServer)
            ->willReturn($configMapManifest);

        $client->expects($this->once())
            ->method('updateConfigMap')
            ->with("minecraft-env-{$minecraftServer->id}", $configMapManifest)
            ->willReturn([]);

        $service = $this->newProvisioningService($builder, $slotBuilder, $client, $credentials);

        $service->updateMinecraftServer($minecraftServer);

        $minecraftServer->refresh();

        $this->assertSame(MinecraftServerStatus::Stopped, $minecraftServer->status);
    }

    public function test_start_minecraft_server_updates_deployment_with_one_replica(): void
    {
        $owner = User::factory()->create();

        $minecraftServer = MinecraftServer::factory()->for($owner, 'owner')->create([
            'server_name' => 'Start Server',
            'motd' => 'Start motd',
            'difficulty' => 2,
            'force_gamemode' => false,
            'allow_flight' => true,
            'status' => MinecraftServerStatus::Starting,
        ]);

        $builder = $this->createMock(MinecraftManifestBuilder::class);
        $slotBuilder = $this->createMock(ExecutionSlotManifestBuilder::class);
        $client = $this->createMock(KubernetesClient::class);
        $credentials = $this->createMock(MinecraftRconCredentialService::class);

        $deploymentManifest = [
            'kind' => 'Deployment',
            'spec' => [
                'replicas' => 0,
                'template' => [],
            ],
        ];
        $expectedManifest = $deploymentManifest;
        $expectedManifest['spec']['replicas'] = 1;

        $builder->expects($this->once())
            ->method('deployment')
            ->with($minecraftServer)
            ->willReturn($deploymentManifest);

        $credentials->expects($this->once())
            ->method('createRconSecret')
            ->with($minecraftServer);

        $client->expects($this->once())
            ->method('updateDeployment')
            ->with("minecraft-{$minecraftServer->id}", $expectedManifest)
            ->willReturn(['metadata' => ['generation' => 9]]);

        $service = $this->newProvisioningService($builder, $slotBuilder, $client, $credentials);

        $this->assertSame(9, $service->startMinecraftServer($minecraftServer));
    }

    public function test_start_rejects_a_deployment_response_without_a_valid_generation(): void
    {
        $server = new MinecraftServer();
        $server->id = 42;
        $builder = $this->createMock(MinecraftManifestBuilder::class);
        $builder->method('deployment')->willReturn(['spec' => ['replicas' => 0]]);
        $client = $this->createMock(KubernetesClient::class);
        $client->method('updateDeployment')->willReturn(['metadata' => []]);
        $service = $this->newProvisioningService(
            $builder,
            $this->createMock(ExecutionSlotManifestBuilder::class),
            $client,
            $this->createMock(MinecraftRconCredentialService::class)
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Kubernetes did not return the Minecraft Deployment generation.');
        $service->startMinecraftServer($server);
    }

    public function test_start_readiness_requires_observed_generation_and_updated_ready_replica(): void
    {
        $server = new MinecraftServer();
        $server->id = 42;
        $client = $this->createMock(KubernetesClient::class);
        $ready = ['spec' => ['replicas' => 1], 'status' => ['observedGeneration' => 9, 'replicas' => 1, 'updatedReplicas' => 1, 'readyReplicas' => 1]];
        $oldGeneration = $ready;
        $oldGeneration['status']['observedGeneration'] = 8;
        $notReady = $ready;
        $notReady['status']['readyReplicas'] = 0;
        $oldReplica = $ready;
        $oldReplica['status']['updatedReplicas'] = 0;
        $rolling = $ready;
        $rolling['status']['replicas'] = 2;
        $scaledDown = $ready;
        $scaledDown['spec']['replicas'] = 0;
        $client->method('getDeployment')->with('minecraft-42')->willReturnOnConsecutiveCalls($oldGeneration, $notReady, $oldReplica, $rolling, $scaledDown, $ready);
        $service = $this->newProvisioningService($this->createMock(MinecraftManifestBuilder::class), $this->createMock(ExecutionSlotManifestBuilder::class), $client, $this->createMock(MinecraftRconCredentialService::class));

        for ($i = 0; $i < 5; $i++) {
            $this->assertFalse($service->isMinecraftServerStarted($server, 9));
        }
        $this->assertTrue($service->isMinecraftServerStarted($server, 9));
    }

    public function test_stop_minecraft_server_updates_deployment_with_zero_replicas(): void
    {
        $owner = User::factory()->create();

        $minecraftServer = MinecraftServer::factory()->for($owner, 'owner')->create([
            'server_name' => 'Stop Server',
            'motd' => 'Stop motd',
            'difficulty' => 2,
            'force_gamemode' => false,
            'allow_flight' => true,
            'status' => MinecraftServerStatus::Stopping,
        ]);

        $builder = $this->createMock(MinecraftManifestBuilder::class);
        $slotBuilder = $this->createMock(ExecutionSlotManifestBuilder::class);
        $client = $this->createMock(KubernetesClient::class);
        $credentials = $this->createMock(MinecraftRconCredentialService::class);

        $deploymentManifest = [
            'kind' => 'Deployment',
            'spec' => [
                'replicas' => 1,
                'template' => [],
            ],
        ];
        $expectedManifest = $deploymentManifest;
        $expectedManifest['spec']['replicas'] = 0;

        $builder->expects($this->once())
            ->method('deployment')
            ->with($minecraftServer)
            ->willReturn($deploymentManifest);

        $client->expects($this->once())
            ->method('updateDeployment')
            ->with("minecraft-{$minecraftServer->id}", $expectedManifest)
            ->willReturn(['metadata' => ['generation' => 9]]);

        $credentials->expects($this->never())->method('deleteRconSecret');

        $service = $this->newProvisioningService($builder, $slotBuilder, $client, $credentials);

        $this->assertSame(9, $service->stopMinecraftServer($minecraftServer));
    }

    public function test_is_minecraft_server_stopped_waits_for_the_deployment_to_observe_the_scale_down(): void
    {
        $minecraftServer = new MinecraftServer();
        $minecraftServer->id = 42;
        $builder = $this->createMock(MinecraftManifestBuilder::class);
        $slotBuilder = $this->createMock(ExecutionSlotManifestBuilder::class);
        $client = $this->createMock(KubernetesClient::class);
        $credentials = $this->createMock(MinecraftRconCredentialService::class);

        $client->expects($this->once())
            ->method('getDeployment')
            ->with('minecraft-42')
            ->willReturn([
                'spec' => ['replicas' => 0],
                'status' => ['observedGeneration' => 8],
            ]);
        $client->expects($this->never())->method('listPodsByLabelSelector');

        $service = $this->newProvisioningService($builder, $slotBuilder, $client, $credentials);

        $this->assertFalse($service->isMinecraftServerStopped($minecraftServer, 9));
    }

    public function test_is_minecraft_server_stopped_requires_no_pods_after_scale_down_is_observed(): void
    {
        $minecraftServer = new MinecraftServer();
        $minecraftServer->id = 42;
        $builder = $this->createMock(MinecraftManifestBuilder::class);
        $slotBuilder = $this->createMock(ExecutionSlotManifestBuilder::class);
        $client = $this->createMock(KubernetesClient::class);
        $credentials = $this->createMock(MinecraftRconCredentialService::class);

        $client->expects($this->once())
            ->method('getDeployment')
            ->with('minecraft-42')
            ->willReturn([
                'spec' => ['replicas' => 0],
                'status' => ['observedGeneration' => 9],
            ]);
        $client->expects($this->once())
            ->method('listPodsByLabelSelector')
            ->with('app=minecraft-42')
            ->willReturn([['metadata' => ['name' => 'minecraft-42-pod', 'deletionTimestamp' => 'now']]]);

        $service = $this->newProvisioningService($builder, $slotBuilder, $client, $credentials);

        $this->assertFalse($service->isMinecraftServerStopped($minecraftServer, 9));
    }

    public function test_is_minecraft_server_stopped_returns_true_only_when_generation_is_observed_and_pods_are_gone(): void
    {
        $minecraftServer = new MinecraftServer();
        $minecraftServer->id = 42;
        $builder = $this->createMock(MinecraftManifestBuilder::class);
        $slotBuilder = $this->createMock(ExecutionSlotManifestBuilder::class);
        $client = $this->createMock(KubernetesClient::class);
        $credentials = $this->createMock(MinecraftRconCredentialService::class);

        $client->expects($this->once())
            ->method('getDeployment')
            ->with('minecraft-42')
            ->willReturn([
                'spec' => ['replicas' => 0],
                'status' => ['observedGeneration' => 9],
            ]);
        $client->expects($this->once())
            ->method('listPodsByLabelSelector')
            ->with('app=minecraft-42')
            ->willReturn([]);

        $service = $this->newProvisioningService($builder, $slotBuilder, $client, $credentials);

        $this->assertTrue($service->isMinecraftServerStopped($minecraftServer, 9));
    }

    public function test_provision_execution_slot_uses_builder_and_client_without_changing_slot_state(): void
    {
        $executionSlot = ExecutionSlot::factory()->create([
            'slot_number' => 1,
            'external_port' => 30000,
            'service_name' => 'server-service-1',
            'status' => ExecutionSlotStatus::Provisioning,
        ]);

        $minecraftBuilder = $this->createMock(MinecraftManifestBuilder::class);
        $slotBuilder = $this->createMock(ExecutionSlotManifestBuilder::class);
        $client = $this->createMock(KubernetesClient::class);
        $credentials = $this->createMock(MinecraftRconCredentialService::class);

        $serviceManifest = ['kind' => 'Service'];

        $slotBuilder->expects($this->once())
            ->method('service')
            ->with($executionSlot)
            ->willReturn($serviceManifest);

        $client->expects($this->once())
            ->method('createService')
            ->with($serviceManifest)
            ->willReturn([]);

        $service = $this->newProvisioningService($minecraftBuilder, $slotBuilder, $client, $credentials);

        $service->provisionExecutionSlotService($executionSlot);

        $executionSlot->refresh();

        $this->assertSame(ExecutionSlotStatus::Provisioning, $executionSlot->status);
    }

    public function test_update_execution_slot_updates_existing_service_and_marks_slot_allocated(): void
    {
        $executionSlot = ExecutionSlot::factory()->create([
            'slot_number' => 1,
            'external_port' => 30000,
            'service_name' => 'server-service-1',
            'status' => ExecutionSlotStatus::Allocated,
        ]);

        $minecraftBuilder = $this->createMock(MinecraftManifestBuilder::class);
        $slotBuilder = $this->createMock(ExecutionSlotManifestBuilder::class);
        $client = $this->createMock(KubernetesClient::class);
        $credentials = $this->createMock(MinecraftRconCredentialService::class);

        $serviceManifest = ['kind' => 'Service'];

        $slotBuilder->expects($this->once())
            ->method('service')
            ->with($executionSlot)
            ->willReturn($serviceManifest);

        $client->expects($this->once())
            ->method('updateService')
            ->with('server-service-1', $serviceManifest)
            ->willReturn([]);

        $service = $this->newProvisioningService($minecraftBuilder, $slotBuilder, $client, $credentials);

        $service->updateExecutionSlotService($executionSlot);

        $executionSlot->refresh();

        $this->assertSame(ExecutionSlotStatus::Allocated, $executionSlot->status);
    }

    public function test_update_execution_slot_points_free_slot_service_to_no_allocated_selector(): void
    {
        $executionSlot = ExecutionSlot::factory()->create([
            'slot_number' => 1,
            'external_port' => 30000,
            'service_name' => 'server-service-1',
            'status' => ExecutionSlotStatus::Free,
        ]);

        $minecraftBuilder = $this->createMock(MinecraftManifestBuilder::class);
        $credentials = $this->createMock(MinecraftRconCredentialService::class);
        $client = $this->createMock(KubernetesClient::class);
        $client->expects($this->once())
            ->method('updateService')
            ->with(
                'server-service-1',
                $this->callback(fn (array $manifest): bool => $manifest['spec']['selector'] === ['app' => 'no-allocated'])
            );

        $service = new ProvisioningService(
            $credentials,
            $minecraftBuilder,
            new ExecutionSlotManifestBuilder(),
            $client
        );

        $service->updateExecutionSlotService($executionSlot);
    }

    public function test_delete_execution_slot_uses_delete_service_call(): void
    {
        $executionSlot = ExecutionSlot::factory()->create([
            'slot_number' => 1,
            'external_port' => 30000,
            'service_name' => 'server-service-1',
            'status' => ExecutionSlotStatus::Deleting,
        ]);

        $minecraftBuilder = $this->createMock(MinecraftManifestBuilder::class);
        $slotBuilder = $this->createMock(ExecutionSlotManifestBuilder::class);
        $client = $this->createMock(KubernetesClient::class);
        $credentials = $this->createMock(MinecraftRconCredentialService::class);

        $client->expects($this->once())
            ->method('deleteService')
            ->with('server-service-1');

        $service = $this->newProvisioningService($minecraftBuilder, $slotBuilder, $client, $credentials);

        $service->deleteExecutionSlotService($executionSlot);
    }

    public function test_reprovision_rejects_missing_pvc_without_deleting_resources(): void
    {
        $server = MinecraftServer::factory()->create();
        $client = $this->mock(KubernetesClient::class);
        $client->shouldReceive('findPvc')->once()->with($server->getStorageName())->andReturnNull();
        $client->shouldNotReceive('deletePvc');
        $client->shouldNotReceive('deleteDeploymentForeground');
        $service = new ProvisioningService($this->mock(MinecraftRconCredentialService::class), $this->mock(MinecraftManifestBuilder::class), $this->mock(ExecutionSlotManifestBuilder::class), $client);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Minecraft PVC no longer exists.');
        $service->reprovisionMinecraftServer($server);
    }

    public function test_reprovision_waits_for_foreground_deployment_deletion(): void
    {
        $server = MinecraftServer::factory()->create();
        $resource = $this->recoveryResource($server);
        $client = $this->mock(KubernetesClient::class);
        $client->shouldReceive('findPvc')->once()->andReturn($resource);
        $client->shouldReceive('findDeployment')->once()->andReturn($resource);
        $client->shouldReceive('findService')->once()->andReturn($resource);
        $client->shouldReceive('findConfigMap')->once()->andReturn($resource);
        $client->shouldReceive('findSecret')->once()->andReturn($resource);
        $client->shouldReceive('deleteDeploymentForeground')->once()->with($server->getDeployName());
        $client->shouldNotReceive('deletePvc');
        $client->shouldNotReceive('deleteService');
        $credentials = $this->mock(MinecraftRconCredentialService::class);
        $credentials->shouldNotReceive('deleteRconSecret');
        $service = new ProvisioningService($credentials, $this->mock(MinecraftManifestBuilder::class), $this->mock(ExecutionSlotManifestBuilder::class), $client);

        $this->assertFalse($service->reprovisionMinecraftServer($server));
    }

    public function test_reprovision_waits_for_replicasets_and_pods_before_deleting_remaining_resources(): void
    {
        $server = MinecraftServer::factory()->create();
        $client = $this->mock(KubernetesClient::class);
        $client->shouldReceive('findPvc')->twice()->andReturn($this->recoveryResource($server));
        $client->shouldReceive('findDeployment')->twice()->andReturnNull();
        $client->shouldReceive('findService')->twice()->andReturnNull();
        $client->shouldReceive('findConfigMap')->twice()->andReturnNull();
        $client->shouldReceive('findSecret')->twice()->andReturnNull();
        $client->shouldReceive('listReplicaSetsByLabelSelector')->twice()->andReturn([['metadata' => ['name' => 'old']]], []);
        $client->shouldReceive('listPodsByLabelSelector')->once()->andReturn([['metadata' => ['name' => 'old']]]);
        $client->shouldNotReceive('deletePvc');
        $client->shouldNotReceive('createDeployment');
        $credentials = $this->mock(MinecraftRconCredentialService::class);
        $credentials->shouldNotReceive('deleteRconSecret');
        $service = new ProvisioningService($credentials, $this->mock(MinecraftManifestBuilder::class), $this->mock(ExecutionSlotManifestBuilder::class), $client);

        $this->assertFalse($service->reprovisionMinecraftServer($server));
        $this->assertFalse($service->reprovisionMinecraftServer($server));
    }

    public function test_reprovision_recreates_stopped_resources_without_touching_pvc_or_creating_secret(): void
    {
        $server = MinecraftServer::factory()->create();
        $resource = $this->recoveryResource($server);
        $client = $this->mock(KubernetesClient::class);
        $client->shouldReceive('findPvc')->once()->andReturn($resource);
        $client->shouldReceive('findDeployment')->once()->andReturnNull();
        $client->shouldReceive('findService')->twice()->andReturn($resource, null);
        $client->shouldReceive('findConfigMap')->twice()->andReturn($resource, null);
        $client->shouldReceive('findSecret')->twice()->andReturn($resource, null);
        $client->shouldReceive('listReplicaSetsByLabelSelector')->once()->andReturn([]);
        $client->shouldReceive('listPodsByLabelSelector')->once()->andReturn([]);
        $client->shouldReceive('deleteService')->once()->with($server->getServiceName());
        $client->shouldReceive('deleteConfigMap')->once()->with($server->getEnvName());
        $client->shouldNotReceive('deletePvc');
        $client->shouldNotReceive('createPvc');
        $client->shouldNotReceive('createSecret');
        $client->shouldReceive('createConfigMap')->once()->with(['kind' => 'ConfigMap'])->andReturn([]);
        $client->shouldReceive('createDeployment')->once()->with(['spec' => ['replicas' => 0]])->andReturn([]);
        $client->shouldReceive('createService')->once()->with(['kind' => 'Service'])->andReturn([]);
        $builder = $this->mock(MinecraftManifestBuilder::class);
        $builder->shouldReceive('server_env')->once()->with($server)->andReturn(['kind' => 'ConfigMap']);
        $builder->shouldReceive('deployment')->once()->with($server)->andReturn(['spec' => ['replicas' => 0]]);
        $builder->shouldReceive('service')->once()->with($server)->andReturn(['kind' => 'Service']);
        $credentials = $this->mock(MinecraftRconCredentialService::class);
        $credentials->shouldReceive('deleteRconSecret')->once()->with($server);
        $credentials->shouldNotReceive('createRconSecret');
        $service = new ProvisioningService($credentials, $builder, $this->mock(ExecutionSlotManifestBuilder::class), $client);

        $this->assertTrue($service->reprovisionMinecraftServer($server));
    }

    public function test_reprovision_rejects_resources_owned_by_another_server(): void
    {
        $server = MinecraftServer::factory()->create();
        $client = $this->mock(KubernetesClient::class);
        $client->shouldReceive('findPvc')->once()->andReturn(['metadata' => ['labels' => ['app.kubernetes.io/managed-by' => 'server-hub', 'server-hub.io/server-id' => '99999']]]);
        $client->shouldNotReceive('deletePvc');
        $client->shouldNotReceive('deleteDeploymentForeground');
        $service = new ProvisioningService($this->mock(MinecraftRconCredentialService::class), $this->mock(MinecraftManifestBuilder::class), $this->mock(ExecutionSlotManifestBuilder::class), $client);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Minecraft resource does not belong to this server.');
        $service->reprovisionMinecraftServer($server);
    }

    public function test_reprovision_rejects_pvc_already_being_deleted(): void
    {
        $server = MinecraftServer::factory()->create();
        $resource = $this->recoveryResource($server);
        $resource['metadata']['deletionTimestamp'] = '2026-12-15T12:00:00Z';
        $client = $this->mock(KubernetesClient::class);
        $client->shouldReceive('findPvc')->once()->andReturn($resource);
        $client->shouldNotReceive('deleteDeploymentForeground');
        $service = new ProvisioningService($this->mock(MinecraftRconCredentialService::class), $this->mock(MinecraftManifestBuilder::class), $this->mock(ExecutionSlotManifestBuilder::class), $client);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Minecraft PVC is being deleted.');
        $service->reprovisionMinecraftServer($server);
    }

    public function test_reprovision_waits_when_other_resources_are_still_being_deleted(): void
    {
        $server = MinecraftServer::factory()->create();
        $resource = $this->recoveryResource($server);
        $client = $this->mock(KubernetesClient::class);
        $client->shouldReceive('findPvc')->once()->andReturn($resource);
        $client->shouldReceive('findDeployment')->once()->andReturnNull();
        $client->shouldReceive('findService')->twice()->andReturn($resource, $resource);
        $client->shouldReceive('findConfigMap')->once()->andReturnNull();
        $client->shouldReceive('findSecret')->once()->andReturnNull();
        $client->shouldReceive('listReplicaSetsByLabelSelector')->once()->andReturn([]);
        $client->shouldReceive('listPodsByLabelSelector')->once()->andReturn([]);
        $client->shouldReceive('deleteService')->once()->with($server->getServiceName());
        $client->shouldNotReceive('createDeployment');
        $client->shouldNotReceive('deletePvc');
        $credentials = $this->mock(MinecraftRconCredentialService::class);
        $credentials->shouldReceive('deleteRconSecret')->once()->with($server);
        $service = new ProvisioningService($credentials, $this->mock(MinecraftManifestBuilder::class), $this->mock(ExecutionSlotManifestBuilder::class), $client);

        $this->assertFalse($service->reprovisionMinecraftServer($server));
    }

    public function test_reprovision_rejects_foreign_non_pvc_resources_before_deleting_anything(): void
    {
        $server = MinecraftServer::factory()->create();
        $client = $this->mock(KubernetesClient::class);
        $client->shouldReceive('findPvc')->once()->andReturn($this->recoveryResource($server));
        $client->shouldReceive('findDeployment')->once()->andReturn($this->recoveryResource($server));
        $client->shouldReceive('findService')->once()->andReturn(['metadata' => ['labels' => []]]);
        $client->shouldReceive('findConfigMap')->once()->andReturnNull();
        $client->shouldReceive('findSecret')->once()->andReturnNull();
        $client->shouldNotReceive('deleteDeploymentForeground');
        $client->shouldNotReceive('deleteService');
        $service = new ProvisioningService($this->mock(MinecraftRconCredentialService::class), $this->mock(MinecraftManifestBuilder::class), $this->mock(ExecutionSlotManifestBuilder::class), $client);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Minecraft resource does not belong to this server.');
        $service->reprovisionMinecraftServer($server);
    }

    private function recoveryResource(MinecraftServer $server): array
    {
        return ['metadata' => ['labels' => [
            'app.kubernetes.io/managed-by' => 'server-hub',
            'server-hub.io/server-id' => (string) $server->id,
        ]]];
    }

    private function newProvisioningService(
        MinecraftManifestBuilder $minecraftBuilder,
        ExecutionSlotManifestBuilder $slotBuilder,
        KubernetesClient $client,
        MinecraftRconCredentialService $credentials
    ): ProvisioningService {
        return new ProvisioningService($credentials, $minecraftBuilder, $slotBuilder, $client);
    }
}
