<?php

namespace App\Mcp\Tools;

use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly(false)]
#[IsDestructive]
class ManageKubernetesApplication extends RestActionTool
{
    protected string $name = 'manage_kubernetes_application';

    protected string $description = 'List, create, change, deploy and run the applications of the team that Coolify runs on a Kubernetes cluster, with their storage, variables, tags and tasks. Same validation and permissions as the REST API.';

    public function shouldRegister(): bool
    {
        return kubernetesEnabled() && parent::shouldRegister();
    }

    protected function actions(): array
    {
        return [
            'list' => ['method' => 'GET', 'path' => 'kubernetes/applications', 'ability' => 'read', 'description' => 'the applications of the team'],
            'get' => ['method' => 'GET', 'path' => 'kubernetes/applications/{uuid}', 'ability' => 'read', 'description' => 'an application with its settings'],
            'create' => ['method' => 'POST', 'path' => 'kubernetes/applications', 'ability' => 'write', 'description' => 'data: project_uuid, environment_uuid or environment_name, cluster_uuid, namespace, name, image, ports, domains and any other setting. instant_deploy needs the deploy ability'],
            'update' => ['method' => 'PATCH', 'path' => 'kubernetes/applications/{uuid}', 'ability' => 'write', 'description' => 'data: the settings to change. The next deployment uses them'],
            'delete' => ['method' => 'DELETE', 'path' => 'kubernetes/applications/{uuid}', 'ability' => 'delete', 'confirm' => true, 'description' => 'its storage stays, unless data has delete_volumes=true. What was adopted is released'],
            'release' => ['method' => 'POST', 'path' => 'kubernetes/applications/{uuid}/release', 'ability' => 'delete', 'confirm' => true, 'description' => 'give an adopted application back. Its pods run on'],
            'deploy' => ['method' => 'POST', 'path' => 'kubernetes/applications/{uuid}/deploy', 'ability' => 'deploy', 'description' => 'data: force, cancel_previous'],
            'start' => ['method' => 'POST', 'path' => 'kubernetes/applications/{uuid}/start', 'ability' => 'deploy', 'description' => 'start the application'],
            'stop' => ['method' => 'POST', 'path' => 'kubernetes/applications/{uuid}/stop', 'ability' => 'deploy', 'confirm' => true, 'description' => 'stop the application'],
            'restart' => ['method' => 'POST', 'path' => 'kubernetes/applications/{uuid}/restart', 'ability' => 'deploy', 'description' => 'make the pods again, one after the other'],
            'resize' => ['method' => 'POST', 'path' => 'kubernetes/applications/{uuid}/resize', 'ability' => 'write', 'description' => 'give the running pods the saved CPU and memory without a restart. Needs the deploy ability too'],
            'maintenance' => ['method' => 'POST', 'path' => 'kubernetes/applications/{uuid}/maintenance', 'ability' => 'write', 'confirm' => true, 'description' => 'show a page in place of the application. Needs the deploy ability too. data: is_enabled, page'],
            'logs' => ['method' => 'GET', 'path' => 'kubernetes/applications/{uuid}/logs', 'ability' => 'read:sensitive', 'description' => 'data: container, lines, show_timestamps'],
            'clone' => ['method' => 'POST', 'path' => 'kubernetes/applications/{uuid}/clone', 'ability' => 'write', 'description' => 'data: name, and optionally environment_uuid, destination_uuid (a namespace) and clone_volume_data. The copy has no domain and no published port, and is not deployed'],
            'move' => ['method' => 'POST', 'path' => 'kubernetes/applications/{uuid}/move', 'ability' => 'write', 'confirm' => true, 'description' => 'data: environment_uuid'],
            'deployments' => ['method' => 'GET', 'path' => 'kubernetes/applications/{uuid}/deployments', 'ability' => 'read', 'description' => 'the deployments of the application'],
            'deployment' => ['method' => 'GET', 'path' => 'kubernetes/applications/{uuid}/deployments/{deployment_uuid}', 'ability' => 'read', 'description' => 'a deployment, how far it is and how many pods are old and new'],
            'cancel' => ['method' => 'POST', 'path' => 'kubernetes/applications/{uuid}/deployments/{deployment_uuid}/cancel', 'ability' => 'deploy', 'description' => 'stop a deployment. The old pods go on'],
            'revisions' => ['method' => 'GET', 'path' => 'kubernetes/applications/{uuid}/revisions', 'ability' => 'read', 'description' => 'what can be rolled back to'],
            'rollback' => ['method' => 'POST', 'path' => 'kubernetes/applications/{uuid}/rollback', 'ability' => 'deploy', 'confirm' => true, 'description' => 'data: deployment_uuid of a revision'],
            'volumes' => ['method' => 'GET', 'path' => 'kubernetes/applications/{uuid}/volumes', 'ability' => 'read', 'description' => 'the volumes of the application'],
            'add_volume' => ['method' => 'POST', 'path' => 'kubernetes/applications/{uuid}/volumes', 'ability' => 'write', 'description' => 'add storage. data: same fields as the REST API'],
            'update_volume' => ['method' => 'PATCH', 'path' => 'kubernetes/applications/{uuid}/volumes/{volume_uuid}', 'ability' => 'write', 'description' => 'change storage'],
            'delete_volume' => ['method' => 'DELETE', 'path' => 'kubernetes/applications/{uuid}/volumes/{volume_uuid}', 'ability' => 'delete', 'confirm' => true, 'description' => 'delete storage and everything in it'],
            'files' => ['method' => 'GET', 'path' => 'kubernetes/applications/{uuid}/files', 'ability' => 'read', 'description' => 'the files of the application'],
            'add_file' => ['method' => 'POST', 'path' => 'kubernetes/applications/{uuid}/files', 'ability' => 'write', 'description' => 'add a file. data: same fields as the REST API'],
            'update_file' => ['method' => 'PATCH', 'path' => 'kubernetes/applications/{uuid}/files/{file_uuid}', 'ability' => 'write', 'description' => 'change a file'],
            'delete_file' => ['method' => 'DELETE', 'path' => 'kubernetes/applications/{uuid}/files/{file_uuid}', 'ability' => 'write', 'confirm' => true, 'description' => 'delete a file'],
            'envs' => ['method' => 'GET', 'path' => 'kubernetes/applications/{uuid}/envs', 'ability' => 'read', 'description' => 'the environment variables'],
            'add_env' => ['method' => 'POST', 'path' => 'kubernetes/applications/{uuid}/envs', 'ability' => 'write', 'description' => 'data: key, value, is_preview, is_literal, is_multiline, is_shown_once, is_runtime, is_buildtime, comment'],
            'update_env' => ['method' => 'PATCH', 'path' => 'kubernetes/applications/{uuid}/envs', 'ability' => 'write', 'description' => 'data: as for add_env'],
            'bulk_envs' => ['method' => 'PATCH', 'path' => 'kubernetes/applications/{uuid}/envs/bulk', 'ability' => 'write', 'description' => 'data: {data: [variables]}'],
            'delete_env' => ['method' => 'DELETE', 'path' => 'kubernetes/applications/{uuid}/envs/{env_uuid}', 'ability' => 'write', 'confirm' => true, 'description' => 'delete a variable'],
            'tags' => ['method' => 'GET', 'path' => 'kubernetes/applications/{uuid}/tags', 'ability' => 'read', 'description' => 'the tags of the application'],
            'add_tag' => ['method' => 'POST', 'path' => 'kubernetes/applications/{uuid}/tags', 'ability' => 'write', 'description' => 'data: tag_name'],
            'remove_tag' => ['method' => 'DELETE', 'path' => 'kubernetes/applications/{uuid}/tags/{tag_uuid}', 'ability' => 'delete', 'confirm' => true, 'description' => 'take a tag off the application'],
            'tasks' => ['method' => 'GET', 'path' => 'kubernetes/applications/{uuid}/scheduled-tasks', 'ability' => 'read', 'description' => 'the scheduled tasks'],
            'add_task' => ['method' => 'POST', 'path' => 'kubernetes/applications/{uuid}/scheduled-tasks', 'ability' => 'write', 'description' => 'data: name, command, frequency, container, timeout, use_shell, enabled'],
            'update_task' => ['method' => 'PATCH', 'path' => 'kubernetes/applications/{uuid}/scheduled-tasks/{task_uuid}', 'ability' => 'write', 'description' => 'data: as for add_task'],
            'delete_task' => ['method' => 'DELETE', 'path' => 'kubernetes/applications/{uuid}/scheduled-tasks/{task_uuid}', 'ability' => 'delete', 'confirm' => true, 'description' => 'delete a task and its runs'],
            'task_runs' => ['method' => 'GET', 'path' => 'kubernetes/applications/{uuid}/scheduled-tasks/{task_uuid}/executions', 'ability' => 'read', 'description' => 'the runs of a task'],
            'run_task' => ['method' => 'POST', 'path' => 'kubernetes/applications/{uuid}/scheduled-tasks/{task_uuid}/execute', 'ability' => 'deploy', 'description' => 'run a task now'],
            'previews' => ['method' => 'GET', 'path' => 'kubernetes/applications/{uuid}/previews', 'ability' => 'read', 'description' => 'the pull request previews of the application'],
            'preview' => ['method' => 'GET', 'path' => 'kubernetes/applications/{uuid}/previews/{pull_request_id}', 'ability' => 'read', 'description' => 'one pull request preview'],
            'deploy_preview' => ['method' => 'POST', 'path' => 'kubernetes/applications/{uuid}/previews', 'ability' => 'deploy', 'description' => 'deploy a pull request preview. data: pull_request_id, and optionally commit, ref, pull_request_html_url'],
            'update_preview' => ['method' => 'PATCH', 'path' => 'kubernetes/applications/{uuid}/previews/{pull_request_id}', 'ability' => 'write', 'description' => 'change domains of a preview. data: domains'],
            'delete_preview' => ['method' => 'DELETE', 'path' => 'kubernetes/applications/{uuid}/previews/{pull_request_id}', 'ability' => 'delete', 'confirm' => true, 'description' => 'delete a pull request preview and its namespace'],
            'preview_logs' => ['method' => 'GET', 'path' => 'kubernetes/applications/{uuid}/previews/{pull_request_id}/logs', 'ability' => 'read:sensitive', 'description' => 'read logs of a pull request preview'],
            'volume_backups' => ['method' => 'GET', 'path' => 'kubernetes/applications/{uuid}/volume-backups', 'ability' => 'read', 'description' => 'list volume backups'],
            'add_volume_backup' => ['method' => 'POST', 'path' => 'kubernetes/applications/{uuid}/volume-backups', 'ability' => 'write', 'description' => 'create a volume backup schedule'],
            'run_volume_backup' => ['method' => 'POST', 'path' => 'kubernetes/applications/{uuid}/volume-backups/{backup_uuid}/run', 'ability' => 'deploy', 'description' => 'run a volume backup now'],
            'volume_backup_executions' => ['method' => 'GET', 'path' => 'kubernetes/applications/{uuid}/volume-backups/{backup_uuid}/executions', 'ability' => 'read', 'description' => 'list volume backup executions'],
            'delete_volume_backup' => ['method' => 'DELETE', 'path' => 'kubernetes/applications/{uuid}/volume-backups/{backup_uuid}', 'ability' => 'write', 'confirm' => true, 'description' => 'delete a volume backup'],
            'delete_volume_backup_execution' => ['method' => 'DELETE', 'path' => 'kubernetes/applications/{uuid}/volume-backups/{backup_uuid}/executions/{execution_uuid}', 'ability' => 'write', 'confirm' => true, 'description' => 'delete a volume backup execution'],
            'external_secrets' => ['method' => 'GET', 'path' => 'kubernetes/applications/{uuid}/external-secrets', 'ability' => 'read', 'description' => 'list external secrets'],
            'save_external_secret' => ['method' => 'POST', 'path' => 'kubernetes/applications/{uuid}/external-secrets', 'ability' => 'write', 'description' => 'configure an external secret'],
            'delete_external_secret' => ['method' => 'DELETE', 'path' => 'kubernetes/applications/{uuid}/external-secrets/{secret_uuid}', 'ability' => 'write', 'confirm' => true, 'description' => 'delete an external secret'],
            'migrate' => ['method' => 'POST', 'path' => 'kubernetes/applications/{uuid}/migrate', 'ability' => 'write', 'description' => 'migrate or clone across environments and clusters'],
            'vulnerabilities' => ['method' => 'GET', 'path' => 'kubernetes/applications/{uuid}/vulnerabilities', 'ability' => 'read', 'description' => 'list image vulnerability scans'],
            'scan_vulnerabilities' => ['method' => 'POST', 'path' => 'kubernetes/applications/{uuid}/vulnerabilities/scan', 'ability' => 'deploy', 'description' => 'run Grype and Syft scan Jobs by running digest'],
            'dns' => ['method' => 'GET', 'path' => 'kubernetes/applications/{uuid}/dns', 'ability' => 'read', 'description' => 'list synced DNS records'],
            'sync_dns' => ['method' => 'POST', 'path' => 'kubernetes/applications/{uuid}/dns', 'ability' => 'write', 'description' => 'sync DNS records to cluster ingress'],
            'release_dns' => ['method' => 'DELETE', 'path' => 'kubernetes/applications/{uuid}/dns/{hostname}', 'ability' => 'write', 'confirm' => true, 'description' => 'release a DNS record'],
            'set_runtime_class' => ['method' => 'PATCH', 'path' => 'kubernetes/applications/{uuid}/runtime-class', 'ability' => 'write', 'description' => 'assign administrator-installed RuntimeClass such as sysbox-runc'],
            'save_failover' => ['method' => 'PATCH', 'path' => 'kubernetes/applications/{uuid}/failover', 'ability' => 'write', 'description' => 'configure PodDisruptionBudget and failover settings'],
        ];
    }

    protected function pathParams(): array
    {
        return [
            'uuid' => 'Application UUID (all except list and create).',
            'deployment_uuid' => 'The uuid of a deployment (deployment, cancel).',
            'volume_uuid' => 'The uuid of a volume.',
            'file_uuid' => 'The uuid of a file.',
            'env_uuid' => 'The uuid of a variable (delete_env).',
            'tag_uuid' => 'The uuid of a tag (remove_tag).',
            'task_uuid' => 'The uuid of a scheduled task.',
            'pull_request_id' => 'The pull request number of a preview.',
            'backup_uuid' => 'The uuid of a volume backup.',
            'execution_uuid' => 'The uuid of a volume backup execution.',
            'secret_uuid' => 'The uuid of an external secret.',
            'hostname' => 'The DNS hostname to release.',
        ];
    }

    protected function dataDescription(): string
    {
        return 'The fields of the request, as the action describes and as in the REST API.';
    }
}
