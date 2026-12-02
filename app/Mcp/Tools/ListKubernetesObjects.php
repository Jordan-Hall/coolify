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
class ListKubernetesObjects extends Tool
{
    protected string $name = 'list_kubernetes_objects';

    protected string $description = 'List the Kubernetes clusters that the team sees, or with cluster_uuid the pods and workloads of one, also those that Coolify did not make.';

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
        $cluster = $request->get('cluster_uuid');
        $filters = array_filter($request->only(['type', 'namespace', 'search', 'per_page', 'page']), fn ($value): bool => $value !== null && $value !== '');
        try {
            $result = $cluster === null
                ? $this->callRestApi('GET', 'kubernetes')
                : $this->callRestApi('GET', 'kubernetes/{cluster_uuid}/objects', ['cluster_uuid' => $cluster], $filters);
        } catch (\InvalidArgumentException $exception) {
            return $this->mcpError($request, $exception->getMessage());
        }
        $context = ['cluster_uuid' => $cluster, 'status' => $result['status']];
        if ($result['status'] >= 400) {
            return $this->mcpError($request, trim($result['body']['message'].' '.(isset($result['body']['errors']) ? json_encode($result['body']['errors']) : '')), $context);
        }

        return $this->mcpSuccess($request, $this->respond($result['body']), $context);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'cluster_uuid' => $schema->string()->description('Cluster UUID. Leave it out to list the clusters.'),
            'type' => $schema->string()->description('pods | workloads'),
            'namespace' => $schema->string()->description('Only this namespace.'),
            'search' => $schema->string()->description('A part of the name.'),
            'per_page' => $schema->integer()->description('Default 50, max 200.'),
            'page' => $schema->integer()->description('Default 1.'),
        ];
    }
}
