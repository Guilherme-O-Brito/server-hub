<?php

namespace App\Services\Kubernetes;

use Illuminate\Support\Facades\Http;
use Log;

class KubernetesClient
{
    protected string $baseUrl;
    protected ?string $token = null;
    public function __construct()
    {
        $this->baseUrl = 'https://kubernetes.default.svc';
    }

    protected function handleResponse($response, array $manifest): array
    {
        if ($response->failed()) {
            Log::error('Kubernetes API Error', [
                'status' => $response->status(),
                'body' => $response->body(),
                'manifest' => $manifest,
            ]);

            throw new \RuntimeException($response->body());
        }

        return $response->json();
    }

    protected function client()
    {
        $this->token ??= trim(file_get_contents('/var/run/secrets/kubernetes.io/serviceaccount/token'));
        return Http::withToken($this->token)->withoutVerifying();
    }

    public function createDeployment(array $manifest): array
    {
        $response =  $this->client()->post("{$this->baseUrl}/apis/apps/v1/namespaces/games/deployments", $manifest);

        return $this->handleResponse($response, $manifest);
    }

    public function updateDeployment(string $name, array $manifest): array
    {
        $response = $this->client()->put("{$this->baseUrl}/apis/apps/v1/namespaces/games/deployments/{$name}", $manifest);
        
        return $this->handleResponse($response, $manifest);
    }

    public function getDeployment(string $name): array
    {
        $response = $this->client()->get("{$this->baseUrl}/apis/apps/v1/namespaces/games/deployments/{$name}");

        return $this->handleResponse($response, []);
    }

    private function getResourceIfExists(string $path): ?array
    {
        $response = $this->client()->get("{$this->baseUrl}{$path}");

        if ($response->status() === 404) {
            return null;
        }

        return $this->handleResponse($response, []);
    }

    public function findDeployment(string $name): ?array
    {
        return $this->getResourceIfExists("/apis/apps/v1/namespaces/games/deployments/{$name}");
    }

    public function findPvc(string $name): ?array
    {
        return $this->getResourceIfExists("/api/v1/namespaces/games/persistentvolumeclaims/{$name}");
    }

    public function findConfigMap(string $name): ?array
    {
        return $this->getResourceIfExists("/api/v1/namespaces/games/configmaps/{$name}");
    }

    public function findService(string $name): ?array
    {
        return $this->getResourceIfExists("/api/v1/namespaces/games/services/{$name}");
    }

    public function findSecret(string $name): ?array
    {
        return $this->getResourceIfExists("/api/v1/namespaces/games/secrets/{$name}");
    }

    public function deleteDeploymentForeground(string $name): void
    {
        $response = $this->client()->delete(
            "{$this->baseUrl}/apis/apps/v1/namespaces/games/deployments/{$name}",
            ['propagationPolicy' => 'Foreground']
        );

        if ($response->status() !== 404) {
            $this->handleResponse($response, []);
        }
    }

    public function deleteDeployment(string $name): void
    {
        $response = $this->client()->delete("{$this->baseUrl}/apis/apps/v1/namespaces/games/deployments/{$name}");
        
        if ($response->status() === 404) {
            return;
        }

        $this->handleResponse($response, []);
    }

    public function createPvc(array $manifest): array
    {
        $response = $this->client()->post("{$this->baseUrl}/api/v1/namespaces/games/persistentvolumeclaims", $manifest);

        return $this->handleResponse($response, $manifest);
    }

    public function deletePvc(string $name): void
    {
        $response = $this->client()->delete("{$this->baseUrl}/api/v1/namespaces/games/persistentvolumeclaims/{$name}");
        
        if ($response->status() === 404) {
            return;
        }

        $this->handleResponse($response, []);
    }

    public function createConfigMap(array $manifest): array
    {
        $response = $this->client()->post("{$this->baseUrl}/api/v1/namespaces/games/configmaps", $manifest);

        return $this->handleResponse($response, $manifest);
    }

    public function updateConfigMap(string $name, array $manifest): array
    {
        $response = $this->client()->put("{$this->baseUrl}/api/v1/namespaces/games/configmaps/{$name}", $manifest);

        return $this->handleResponse($response, $manifest);
    }

    public function deleteConfigMap(string $name): void
    {
        $response = $this->client()->delete("{$this->baseUrl}/api/v1/namespaces/games/configmaps/{$name}");
        
        if ($response->status() === 404) {
            return;
        }

        $this->handleResponse($response, []);
    }

    public function getPod(string $name): array
    {
        $response = $this->client()->get("{$this->baseUrl}/api/v1/namespaces/games/pods/{$name}");

        return $this->handleResponse($response, []);
    }

    public function listPodsByLabelSelector(string $labelSelector): array
    {
        $response = $this->client()->get(
            "{$this->baseUrl}/api/v1/namespaces/games/pods",
            ['labelSelector' => $labelSelector]
        );

        $result = $this->handleResponse($response, []);
        $items = $result['items'] ?? null;

        if (! is_array($items)) {
            throw new \RuntimeException('Kubernetes returned an invalid pod list.');
        }

        return $items;
    }

    public function listReplicaSetsByLabelSelector(string $labelSelector): array
    {
        $response = $this->client()->get(
            "{$this->baseUrl}/apis/apps/v1/namespaces/games/replicasets",
            ['labelSelector' => $labelSelector]
        );

        $result = $this->handleResponse($response, []);
        $items = $result['items'] ?? null;

        if (! is_array($items)) {
            throw new \RuntimeException('Kubernetes returned an invalid ReplicaSet list.');
        }

        return $items;
    }

    public function createService(array $manifest): array
    {
        $response = $this->client()->post("{$this->baseUrl}/api/v1/namespaces/games/services", $manifest);

        return $this->handleResponse($response, $manifest);
    }

    public function updateService(string $name, array $manifest): array
    {
        $response = $this->client()->put("{$this->baseUrl}/api/v1/namespaces/games/services/{$name}", $manifest);
    
        return $this->handleResponse($response, $manifest);    
    }

    public function deleteService(string $name): void
    {
        $response = $this->client()->delete("{$this->baseUrl}/api/v1/namespaces/games/services/{$name}");

        if ($response->status() === 404) {
            return;
        }

        $this->handleResponse($response, []);
    }
    
    public function createSecret(array $manifest): array
    {
        $response = $this->client()->post("{$this->baseUrl}/api/v1/namespaces/games/secrets", $manifest);

        return $this->handleResponse($response, $manifest);
    }

    public function getSecret(string $name): array
    {
        $response = $this->client()->get("{$this->baseUrl}/api/v1/namespaces/games/secrets/{$name}");

        return $this->handleResponse($response, []);
    }

    public function deleteSecret(string $name): void
    {
        $response = $this->client()->delete("{$this->baseUrl}/api/v1/namespaces/games/secrets/{$name}");

        if ($response->status() === 404) {
            return;
        }

        $this->handleResponse($response, []);
    }

}
