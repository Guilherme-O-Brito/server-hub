<?php

namespace Tests\Unit\Services\Kubernetes;

use App\Services\Kubernetes\KubernetesClient;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class KubernetesClientTest extends TestCase
{
    public function test_create_config_map_sends_expected_post_request(): void
    {
        Http::fake([
            '*' => Http::response(['ok' => true], 201),
        ]);

        $client = $this->newClient();
        $manifest = ['kind' => 'ConfigMap'];

        $client->createConfigMap($manifest);

        Http::assertSent(function (HttpRequest $request) use ($manifest) {
            return $request->method() === 'POST'
                && $request->url() === 'https://kubernetes.default.svc/api/v1/namespaces/games/configmaps'
                && $request->data() === $manifest;
        });
    }

    public function test_create_pvc_sends_expected_post_request(): void
    {
        Http::fake([
            '*' => Http::response(['ok' => true], 201),
        ]);

        $client = $this->newClient();
        $manifest = ['kind' => 'PersistentVolumeClaim'];

        $client->createPvc($manifest);

        Http::assertSent(function (HttpRequest $request) use ($manifest) {
            return $request->method() === 'POST'
                && $request->url() === 'https://kubernetes.default.svc/api/v1/namespaces/games/persistentvolumeclaims'
                && $request->data() === $manifest;
        });
    }

    public function test_create_deployment_sends_expected_post_request(): void
    {
        Http::fake([
            '*' => Http::response(['ok' => true], 201),
        ]);

        $client = $this->newClient();
        $manifest = ['kind' => 'Deployment'];

        $client->createDeployment($manifest);

        Http::assertSent(function (HttpRequest $request) use ($manifest) {
            return $request->method() === 'POST'
                && $request->url() === 'https://kubernetes.default.svc/apis/apps/v1/namespaces/games/deployments'
                && $request->data() === $manifest;
        });
    }

    public function test_create_service_sends_expected_post_request(): void
    {
        Http::fake([
            '*' => Http::response(['ok' => true], 201),
        ]);

        $client = $this->newClient();
        $manifest = ['kind' => 'Service'];

        $client->createService($manifest);

        Http::assertSent(function (HttpRequest $request) use ($manifest) {
            return $request->method() === 'POST'
                && $request->url() === 'https://kubernetes.default.svc/api/v1/namespaces/games/services'
                && $request->data() === $manifest;
        });
    }

    public function test_update_config_map_sends_expected_put_request(): void
    {
        Http::fake([
            '*' => Http::response(['ok' => true], 200),
        ]);

        $client = $this->newClient();
        $manifest = ['kind' => 'ConfigMap'];

        $client->updateConfigMap('minecraft-env-1', $manifest);

        Http::assertSent(function (HttpRequest $request) use ($manifest) {
            return $request->method() === 'PUT'
                && $request->url() === 'https://kubernetes.default.svc/api/v1/namespaces/games/configmaps/minecraft-env-1'
                && $request->data() === $manifest;
        });
    }

    public function test_delete_config_map_sends_expected_delete_request(): void
    {
        Http::fake([
            '*' => Http::response([], 200),
        ]);

        $client = $this->newClient();

        $client->deleteConfigMap('minecraft-env-1');

        Http::assertSent(function (HttpRequest $request) {
            return $request->method() === 'DELETE'
                && $request->url() === 'https://kubernetes.default.svc/api/v1/namespaces/games/configmaps/minecraft-env-1';
        });
    }

    public function test_delete_service_sends_expected_delete_request(): void
    {
        Http::fake([
            '*' => Http::response([], 200),
        ]);

        $client = $this->newClient();

        $client->deleteService('minecraft-1-console-service');

        Http::assertSent(function (HttpRequest $request) {
            return $request->method() === 'DELETE'
                && $request->url() === 'https://kubernetes.default.svc/api/v1/namespaces/games/services/minecraft-1-console-service';
        });
    }

    public function test_delete_pvc_sends_expected_delete_request(): void
    {
        Http::fake([
            '*' => Http::response([], 200),
        ]);

        $client = $this->newClient();

        $client->deletePvc('minecraft-data-claim-1');

        Http::assertSent(function (HttpRequest $request) {
            return $request->method() === 'DELETE'
                && $request->url() === 'https://kubernetes.default.svc/api/v1/namespaces/games/persistentvolumeclaims/minecraft-data-claim-1';
        });
    }

    public function test_delete_deployment_ignores_not_found_response(): void
    {
        Http::fake([
            '*' => Http::response([], 404),
        ]);

        $client = $this->newClient();

        $client->deleteDeployment('minecraft-1');

        Http::assertSent(function (HttpRequest $request) {
            return $request->method() === 'DELETE'
                && str_contains($request->url(), '/apis/apps/v1/namespaces/games/deployments/minecraft-1');
        });
    }

    public function test_delete_config_map_throws_on_server_error(): void
    {
        Http::fake([
            '*' => Http::response(['message' => 'boom'], 500),
        ]);

        $this->expectException(\RuntimeException::class);

        $client = $this->newClient();

        $client->deleteConfigMap('minecraft-env-1');
    }

    public function test_get_pod_sends_expected_get_request(): void
    {
        Http::fake([
            '*' => Http::response(['status' => ['phase' => 'Running']], 200),
        ]);

        $client = $this->newClient();

        $client->getPod('minecraft-1');

        Http::assertSent(function (HttpRequest $request) {
            return $request->method() === 'GET'
                && $request->url() === 'https://kubernetes.default.svc/api/v1/namespaces/games/pods/minecraft-1';
        });
    }

    public function test_get_deployment_sends_expected_get_request(): void
    {
        Http::fake([
            '*' => Http::response(['metadata' => ['generation' => 7]], 200),
        ]);

        $client = $this->newClient();

        $deployment = $client->getDeployment('minecraft-1');

        $this->assertSame(7, $deployment['metadata']['generation']);
        Http::assertSent(function (HttpRequest $request) {
            return $request->method() === 'GET'
                && $request->url() === 'https://kubernetes.default.svc/apis/apps/v1/namespaces/games/deployments/minecraft-1';
        });
    }

    public function test_list_pods_sends_label_selector_and_returns_items(): void
    {
        $pods = [['metadata' => ['name' => 'minecraft-1-pod']]];
        Http::fake([
            '*' => Http::response(['items' => $pods], 200),
        ]);

        $client = $this->newClient();

        $this->assertSame($pods, $client->listPodsByLabelSelector('app=minecraft-1'));
        Http::assertSent(function (HttpRequest $request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return $request->method() === 'GET'
                && parse_url($request->url(), PHP_URL_PATH) === '/api/v1/namespaces/games/pods'
                && ($query['labelSelector'] ?? null) === 'app=minecraft-1';
        });
    }

    public function test_list_pods_rejects_an_invalid_kubernetes_response(): void
    {
        Http::fake([
            '*' => Http::response(['kind' => 'PodList'], 200),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Kubernetes returned an invalid pod list.');

        $this->newClient()->listPodsByLabelSelector('app=minecraft-1');
    }

    #[DataProvider('recoveryResources')]
    public function test_find_recovery_resource_returns_data_or_null_for_not_found(string $method, string $path): void
    {
        Http::fakeSequence()->push(['metadata' => ['name' => 'resource']], 200)->push([], 404);
        $client = $this->newClient();
        $this->assertSame(['metadata' => ['name' => 'resource']], $client->{$method}('resource'));
        $this->assertNull($client->{$method}('resource'));
        Http::assertSent(fn (HttpRequest $request) => $request->method() === 'GET'
            && $request->url() === 'https://kubernetes.default.svc'.$path.'/resource');
    }

    public static function recoveryResources(): array
    {
        return [
            'deployment' => ['findDeployment', '/apis/apps/v1/namespaces/games/deployments'],
            'pvc' => ['findPvc', '/api/v1/namespaces/games/persistentvolumeclaims'],
            'configmap' => ['findConfigMap', '/api/v1/namespaces/games/configmaps'],
            'service' => ['findService', '/api/v1/namespaces/games/services'],
            'secret' => ['findSecret', '/api/v1/namespaces/games/secrets'],
        ];
    }

    public function test_find_pvc_does_not_treat_kubernetes_errors_as_missing(): void
    {
        Http::fake(['*' => Http::response(['message' => 'Forbidden'], 403)]);
        $this->expectException(\RuntimeException::class);
        $this->newClient()->findPvc('minecraft-1-storage');
    }

    public function test_foreground_deletion_requests_cascading_removal_and_accepts_missing_deployment(): void
    {
        Http::fakeSequence()->push([], 200)->push([], 404);
        $client = $this->newClient();
        $client->deleteDeploymentForeground('minecraft-1');
        $client->deleteDeploymentForeground('minecraft-1');
        Http::assertSent(fn (HttpRequest $request) => $request->method() === 'DELETE'
            && $request->url() === 'https://kubernetes.default.svc/apis/apps/v1/namespaces/games/deployments/minecraft-1'
            && $request['propagationPolicy'] === 'Foreground');
        Http::assertSentCount(2);
    }

    public function test_list_replicasets_filters_by_server_and_rejects_invalid_response(): void
    {
        Http::fakeSequence()->push(['items' => [['metadata' => ['name' => 'minecraft-1-abc']]]], 200)->push(['kind' => 'ReplicaSetList'], 200);
        $client = $this->newClient();
        $this->assertSame([['metadata' => ['name' => 'minecraft-1-abc']]], $client->listReplicaSetsByLabelSelector('app=minecraft-1'));
        Http::assertSent(function (HttpRequest $request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            return parse_url($request->url(), PHP_URL_PATH) === '/apis/apps/v1/namespaces/games/replicasets'
                && ($query['labelSelector'] ?? null) === 'app=minecraft-1';
        });
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Kubernetes returned an invalid ReplicaSet list.');
        $client->listReplicaSetsByLabelSelector('app=minecraft-1');
    }

    private function newClient(): KubernetesClient
    {
        $client = new class extends KubernetesClient {
            public function __construct()
            {
            }

            public function setForTest(string $baseUrl, string $token): void
            {
                $this->baseUrl = $baseUrl;
                $this->token = $token;
            }
        };

        $client->setForTest('https://kubernetes.default.svc', 'test-token');

        return $client;
    }
}
