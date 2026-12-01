<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\BuildsResponse;
use App\Mcp\Concerns\CallsRestApi;
use App\Mcp\Concerns\ResolvesTeam;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class GetKubernetesObject extends Tool
{
    protected string $name = 'get_kubernetes_object';

    protected string $description = 'Get a pod, workload or other object of a Kubernetes cluster: status, containers, owners, latest events and the actions that the token can do with it.';

    use BuildsResponse;
    use CallsRestApi;
    use ResolvesTeam;

    public function shouldRegister(): bool
    {
        return kubernetesEnabled();
    }

    public function handle(Request $request): Response
    {
        if ($error = $this->ensureAbility($request, 'read', $this->name)) {
            return $error;
        }
        if (is_null($this->resolveTeamId($request))) {
            return $this->mcpError($request, 'Invalid token.');
        }
        $params = ['cluster_uuid' => $request->get('cluster_uuid'), 'object_uid' => $request->get('object_uid')];
        try {
            $result = $this->callRestApi('GET', 'kubernetes/{cluster_uuid}/objects/{object_uid}', $params);
        } catch (\InvalidArgumentException $exception) {
            return $this->mcpError($request, $exception->getMessage());
        }
        $context = $params + ['status' => $result['status']];
        if ($result['status'] >= 400) {
            return $this->mcpError($request, $result['body']['message'], $context);
        }

        return $this->mcpSuccess($request, $this->respond($result['body']), $context);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'cluster_uuid' => $schema->string()->description('Cluster UUID.')->required(),
            'object_uid' => $schema->string()->description('The uid of the object.')->required(),
        ];
    }
}
