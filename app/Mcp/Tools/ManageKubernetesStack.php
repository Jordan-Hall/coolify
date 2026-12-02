<?php

namespace App\Mcp\Tools;

use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly(false)]
#[IsDestructive]
class ManageKubernetesStack extends RestActionTool
{
    protected string $name = 'manage_kubernetes_stack';

    protected string $description = 'List, create, update, deploy, start, stop, restart, clone, move and delete multi-service Compose stacks running on a Kubernetes cluster.';

    public function shouldRegister(): bool
    {
        return kubernetesEnabled() && parent::shouldRegister();
    }

    protected function actions(): array
    {
        return [
            'list' => ['method' => 'GET', 'path' => 'kubernetes/stacks', 'ability' => 'read', 'description' => 'list Kubernetes stacks of the team'],
            'get' => ['method' => 'GET', 'path' => 'kubernetes/stacks/{uuid}', 'ability' => 'read', 'description' => 'get one stack and its services'],
            'create' => ['method' => 'POST', 'path' => 'kubernetes/stacks', 'ability' => 'write', 'description' => 'create a stack from Compose YAML'],
            'create_template' => ['method' => 'POST', 'path' => 'kubernetes/stacks/template', 'ability' => 'write', 'description' => 'create a stack from a one-click service template'],
            'create_git' => ['method' => 'POST', 'path' => 'kubernetes/stacks/git', 'ability' => 'write', 'description' => 'create a stack from a Git repository'],
            'update' => ['method' => 'PATCH', 'path' => 'kubernetes/stacks/{uuid}', 'ability' => 'write', 'description' => 'update stack settings or Compose YAML'],
            'delete' => ['method' => 'DELETE', 'path' => 'kubernetes/stacks/{uuid}', 'ability' => 'delete', 'confirm' => true, 'description' => 'delete a stack and its workloads'],
            'deploy' => ['method' => 'POST', 'path' => 'kubernetes/stacks/{uuid}/deploy', 'ability' => 'deploy', 'description' => 'deploy stack services in depends_on order'],
            'start' => ['method' => 'POST', 'path' => 'kubernetes/stacks/{uuid}/start', 'ability' => 'deploy', 'description' => 'start all services of the stack'],
            'stop' => ['method' => 'POST', 'path' => 'kubernetes/stacks/{uuid}/stop', 'ability' => 'deploy', 'confirm' => true, 'description' => 'stop all services of the stack'],
            'restart' => ['method' => 'POST', 'path' => 'kubernetes/stacks/{uuid}/restart', 'ability' => 'deploy', 'description' => 'restart all services of the stack'],
            'services' => ['method' => 'GET', 'path' => 'kubernetes/stacks/{uuid}/services', 'ability' => 'read', 'description' => 'list service workloads in the stack'],
            'clone' => ['method' => 'POST', 'path' => 'kubernetes/stacks/{uuid}/clone', 'ability' => 'write', 'description' => 'clone a stack'],
            'move' => ['method' => 'POST', 'path' => 'kubernetes/stacks/{uuid}/move', 'ability' => 'write', 'confirm' => true, 'description' => 'move a stack to another environment'],
        ];
    }

    protected function pathParams(): array
    {
        return ['uuid' => 'Stack UUID (all except list and create actions).'];
    }

    protected function dataDescription(): string
    {
        return 'The request fields matching the Kubernetes Stacks REST API.';
    }
}
