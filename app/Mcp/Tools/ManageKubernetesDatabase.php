<?php

namespace App\Mcp\Tools;

use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly(false)]
#[IsDestructive]
class ManageKubernetesDatabase extends RestActionTool
{
    protected string $name = 'manage_kubernetes_database';

    protected string $description = 'List, inspect, create, update, start, stop, restart, rotate SSL, back up, import, and delete Kubernetes databases.';

    public function shouldRegister(): bool
    {
        return kubernetesEnabled() && parent::shouldRegister();
    }

    protected function actions(): array
    {
        return [
            'list' => ['method' => 'GET', 'path' => 'kubernetes/databases', 'ability' => 'read', 'description' => 'list Kubernetes databases of the team'],
            'get' => ['method' => 'GET', 'path' => 'kubernetes/databases/{uuid}', 'ability' => 'read', 'description' => 'get one Kubernetes database (internal_url needs read:sensitive)'],
            'create' => ['method' => 'POST', 'path' => 'kubernetes/databases', 'ability' => 'write', 'description' => 'create a managed Kubernetes database'],
            'update' => ['method' => 'PATCH', 'path' => 'kubernetes/databases/{uuid}', 'ability' => 'write', 'description' => 'update database settings, config, SSL, or public access'],
            'delete' => ['method' => 'DELETE', 'path' => 'kubernetes/databases/{uuid}', 'ability' => 'delete', 'confirm' => true, 'description' => 'delete a database and optionally its PVCs'],
            'start' => ['method' => 'POST', 'path' => 'kubernetes/databases/{uuid}/start', 'ability' => 'deploy', 'description' => 'deploy and start the database StatefulSet'],
            'stop' => ['method' => 'POST', 'path' => 'kubernetes/databases/{uuid}/stop', 'ability' => 'deploy', 'confirm' => true, 'description' => 'scale the database StatefulSet to zero'],
            'restart' => ['method' => 'POST', 'path' => 'kubernetes/databases/{uuid}/restart', 'ability' => 'deploy', 'confirm' => true, 'description' => 'rolling-restart the database StatefulSet'],
            'rotate_ssl' => ['method' => 'POST', 'path' => 'kubernetes/databases/{uuid}/rotate-ssl', 'ability' => 'deploy', 'confirm' => true, 'description' => 'rotate the database TLS certificate'],
            'logs' => ['method' => 'GET', 'path' => 'kubernetes/databases/{uuid}/logs', 'ability' => 'read:sensitive', 'description' => 'read logs of the database pod'],
            'backups' => ['method' => 'GET', 'path' => 'kubernetes/databases/{uuid}/backups', 'ability' => 'read', 'description' => 'list backup schedules'],
            'create_backup' => ['method' => 'POST', 'path' => 'kubernetes/databases/{uuid}/backups', 'ability' => 'write', 'description' => 'create a dump or CSI snapshot backup schedule'],
            'run_backup' => ['method' => 'POST', 'path' => 'kubernetes/databases/{uuid}/backups/{backup_uuid}/run', 'ability' => 'deploy', 'description' => 'start an immediate backup Job or snapshot'],
            'backup_executions' => ['method' => 'GET', 'path' => 'kubernetes/databases/{uuid}/backups/{backup_uuid}/executions', 'ability' => 'read', 'description' => 'list backup executions'],
            'delete_backup' => ['method' => 'DELETE', 'path' => 'kubernetes/databases/{uuid}/backups/{backup_uuid}', 'ability' => 'write', 'confirm' => true, 'description' => 'delete a backup schedule'],
            'imports' => ['method' => 'GET', 'path' => 'kubernetes/databases/{uuid}/imports', 'ability' => 'read', 'description' => 'list database imports'],
            'start_import' => ['method' => 'POST', 'path' => 'kubernetes/databases/{uuid}/imports', 'ability' => 'deploy', 'confirm' => true, 'description' => 'start a database restore/import Job'],
            'import_status' => ['method' => 'GET', 'path' => 'kubernetes/databases/{uuid}/imports/{import_uuid}', 'ability' => 'read', 'description' => 'read and reconcile a database import Job'],
            'scheduled_tasks' => ['method' => 'GET', 'path' => 'kubernetes/databases/{uuid}/scheduled-tasks', 'ability' => 'read', 'description' => 'list scheduled tasks'],
            'create_scheduled_task' => ['method' => 'POST', 'path' => 'kubernetes/databases/{uuid}/scheduled-tasks', 'ability' => 'write', 'description' => 'create a scheduled CronJob task'],
            'execute_scheduled_task' => ['method' => 'POST', 'path' => 'kubernetes/databases/{uuid}/scheduled-tasks/{task_uuid}/execute', 'ability' => 'deploy', 'description' => 'execute a scheduled task now'],
            'external_secrets' => ['method' => 'GET', 'path' => 'kubernetes/databases/{uuid}/external-secrets', 'ability' => 'read', 'description' => 'list external secret bindings'],
            'save_external_secret' => ['method' => 'POST', 'path' => 'kubernetes/databases/{uuid}/external-secrets', 'ability' => 'write', 'description' => 'attach an ExternalSecret binding'],
            'delete_external_secret' => ['method' => 'DELETE', 'path' => 'kubernetes/databases/{uuid}/external-secrets/{secret_uuid}', 'ability' => 'write', 'confirm' => true, 'description' => 'remove an ExternalSecret binding'],
        ];
    }

    protected function pathParams(): array
    {
        return [
            'uuid' => 'Database UUID (all except list and create).',
            'backup_uuid' => 'Backup schedule UUID.',
            'import_uuid' => 'Import record UUID.',
            'task_uuid' => 'Scheduled task UUID.',
            'secret_uuid' => 'External secret binding UUID.',
        ];
    }

    protected function dataDescription(): string
    {
        return 'The request fields matching the Kubernetes Databases REST API.';
    }
}
