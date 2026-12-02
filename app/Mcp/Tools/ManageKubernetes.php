<?php

namespace App\Mcp\Tools;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly(false)]
#[IsDestructive]
class ManageKubernetes extends RestActionTool
{
    protected string $name = 'manage_kubernetes';

    protected string $description = 'Act on the pods, workloads and servers of a Kubernetes cluster, also those that Coolify did not make. The team must have been given the action in the namespace.';

    public function shouldRegister(): bool
    {
        return kubernetesEnabled() && parent::shouldRegister();
    }

    public function handle(Request $request): Response
    {
        $data = $request->get('data');
        // No replicas is a stop.
        if ($request->get('action') === 'scale' && is_array($data) && ($data['replicas'] ?? null) === 0 && $error = $this->ensureConfirmed($request, "{$this->name} scale to 0")) {
            return $error;
        }

        return parent::handle($request);
    }

    protected function actions(): array
    {
        return [
            'settings' => ['method' => 'GET', 'path' => 'kubernetes/{cluster_uuid}/settings', 'ability' => 'read', 'description' => 'how the applications in the cluster serve domains and keep data'],
            'update_settings' => ['method' => 'PATCH', 'path' => 'kubernetes/{cluster_uuid}/settings', 'ability' => 'write', 'description' => 'data: ingress_class, ingress_namespace, cluster_issuer, storage_class, shared_storage_class. Null takes one away. Each application takes a change at its next deployment'],
            'restart' => ['method' => 'POST', 'path' => 'kubernetes/{cluster_uuid}/objects/{object_uid}/actions/restart', 'ability' => 'deploy', 'description' => 'make the pods again, one after the other'],
            'scale' => ['method' => 'POST', 'path' => 'kubernetes/{cluster_uuid}/objects/{object_uid}/actions/scale', 'ability' => 'write', 'description' => 'data: replicas. 0 stops the workload and needs confirm=true'],
            'pause' => ['method' => 'POST', 'path' => 'kubernetes/{cluster_uuid}/objects/{object_uid}/actions/pause', 'ability' => 'deploy', 'description' => 'stop a rollout, or a schedule or job'],
            'resume' => ['method' => 'POST', 'path' => 'kubernetes/{cluster_uuid}/objects/{object_uid}/actions/resume', 'ability' => 'deploy', 'description' => 'go on after pause'],
            'evict' => ['method' => 'POST', 'path' => 'kubernetes/{cluster_uuid}/objects/{object_uid}/actions/evict', 'ability' => 'deploy', 'description' => 'move a pod, when its disruption budget lets it'],
            'label' => ['method' => 'POST', 'path' => 'kubernetes/{cluster_uuid}/objects/{object_uid}/actions/label', 'ability' => 'write', 'description' => 'data: key, value (null removes it)'],
            'delete' => ['method' => 'POST', 'path' => 'kubernetes/{cluster_uuid}/objects/{object_uid}/actions/delete', 'ability' => 'delete', 'confirm' => true, 'description' => 'data: orphan=true keeps the pods of a workload'],
            'cordon' => ['method' => 'POST', 'path' => 'kubernetes/{cluster_uuid}/objects/{object_uid}/actions/cordon', 'ability' => 'deploy', 'description' => 'let a server take no new pods'],
            'uncordon' => ['method' => 'POST', 'path' => 'kubernetes/{cluster_uuid}/objects/{object_uid}/actions/uncordon', 'ability' => 'deploy', 'description' => 'let a server take pods again'],
            'drain' => ['method' => 'POST', 'path' => 'kubernetes/{cluster_uuid}/objects/{object_uid}/actions/drain', 'ability' => 'deploy', 'confirm' => true, 'description' => 'move every pod off a server. Goes on after the answer: read it with operation'],
            'manifest' => ['method' => 'GET', 'path' => 'kubernetes/{cluster_uuid}/objects/{object_uid}/manifest', 'ability' => 'write', 'description' => 'what an edit of the object changes, often its parent, with its version'],
            'review_edit' => ['method' => 'POST', 'path' => 'kubernetes/{cluster_uuid}/objects/{object_uid}/edit/review', 'ability' => 'write', 'description' => 'what an edit would do. data: manifest, version'],
            'edit' => ['method' => 'POST', 'path' => 'kubernetes/{cluster_uuid}/objects/{object_uid}/edit', 'ability' => 'write', 'confirm' => true, 'description' => 'data: manifest, version and the consent of the review. Show a person the warnings first'],
            'adoption' => ['method' => 'GET', 'path' => 'kubernetes/{cluster_uuid}/objects/{object_uid}/adoption', 'ability' => 'write', 'description' => 'what Coolify could take over of a workload, and why not the rest. data: container'],
            'review_adoption' => ['method' => 'POST', 'path' => 'kubernetes/{cluster_uuid}/objects/{object_uid}/adoption/review', 'ability' => 'write', 'description' => 'check that an adoption would change no pod. data: container, fields'],
            'adopt' => ['method' => 'POST', 'path' => 'kubernetes/{cluster_uuid}/objects/{object_uid}/adoption', 'ability' => 'write', 'confirm' => true, 'description' => 'take over fields without a restart. Needs the deploy ability too. data: environment_uuid, name, container, fields (image, replicas, resources, env)'],
            'revisions' => ['method' => 'GET', 'path' => 'kubernetes/{cluster_uuid}/objects/{object_uid}/revisions', 'ability' => 'write', 'description' => 'what Coolify edited of the object'],
            'review_undo' => ['method' => 'POST', 'path' => 'kubernetes/{cluster_uuid}/objects/{object_uid}/revisions/{revision_uuid}/undo/review', 'ability' => 'write', 'description' => 'what an undo would do'],
            'undo' => ['method' => 'POST', 'path' => 'kubernetes/{cluster_uuid}/objects/{object_uid}/revisions/{revision_uuid}/undo', 'ability' => 'write', 'confirm' => true, 'description' => 'take back an edit. data: the consent of the review'],
            'release' => ['method' => 'GET', 'path' => 'kubernetes/{cluster_uuid}/objects/{object_uid}/release', 'ability' => 'write', 'description' => 'the Helm release of the object, with its values and revision'],
            'review_release' => ['method' => 'POST', 'path' => 'kubernetes/{cluster_uuid}/objects/{object_uid}/release/review', 'ability' => 'write', 'description' => 'what new values would do. data: values (YAML, they replace all), revision, and chart when the release needs it'],
            'upgrade_release' => ['method' => 'POST', 'path' => 'kubernetes/{cluster_uuid}/objects/{object_uid}/release', 'ability' => 'write', 'confirm' => true, 'description' => 'data: as for review_release, and the consent of the review. Show a person the warnings first. It goes on in the background'],
            'release_revisions' => ['method' => 'GET', 'path' => 'kubernetes/{cluster_uuid}/objects/{object_uid}/release/revisions', 'ability' => 'write', 'description' => 'what Coolify changed of the release'],
            'review_release_undo' => ['method' => 'POST', 'path' => 'kubernetes/{cluster_uuid}/objects/{object_uid}/release/revisions/{revision_uuid}/undo/review', 'ability' => 'write', 'description' => 'what an undo of an upgrade would do'],
            'undo_release' => ['method' => 'POST', 'path' => 'kubernetes/{cluster_uuid}/objects/{object_uid}/release/revisions/{revision_uuid}/undo', 'ability' => 'write', 'confirm' => true, 'description' => 'take back an upgrade. data: the consent of the review'],
            'git' => ['method' => 'GET', 'path' => 'kubernetes/{cluster_uuid}/objects/{object_uid}/git', 'ability' => 'write', 'description' => 'where Argo CD or Flux takes the object from, if it is paused, and the files. data: location, app'],
            'git_file' => ['method' => 'GET', 'path' => 'kubernetes/{cluster_uuid}/objects/{object_uid}/git/file', 'ability' => 'write', 'description' => 'a file of the repository with its version. data: path'],
            'review_git' => ['method' => 'POST', 'path' => 'kubernetes/{cluster_uuid}/objects/{object_uid}/git/review', 'ability' => 'write', 'description' => 'which lines a change of a file would change. data: path, version, text'],
            'propose_git' => ['method' => 'POST', 'path' => 'kubernetes/{cluster_uuid}/objects/{object_uid}/git', 'ability' => 'write', 'confirm' => true, 'description' => 'open a pull request with a new text of a file. data: as for review_git, and title'],
            'git_revisions' => ['method' => 'GET', 'path' => 'kubernetes/{cluster_uuid}/objects/{object_uid}/git/revisions', 'ability' => 'write', 'description' => 'the pull requests that Coolify opened for the object'],
            'review_git_undo' => ['method' => 'POST', 'path' => 'kubernetes/{cluster_uuid}/objects/{object_uid}/git/revisions/{revision_uuid}/undo/review', 'ability' => 'write', 'description' => 'what an undo of a pull request would do'],
            'undo_git' => ['method' => 'POST', 'path' => 'kubernetes/{cluster_uuid}/objects/{object_uid}/git/revisions/{revision_uuid}/undo', 'ability' => 'write', 'confirm' => true, 'description' => 'close a pull request, or open one that takes it back when it was merged'],
            'operation' => ['method' => 'GET', 'path' => 'kubernetes/{cluster_uuid}/objects/{object_uid}/operations/{operation_uuid}', 'ability' => 'read', 'description' => 'how an action goes on or ended'],
            'cancel' => ['method' => 'POST', 'path' => 'kubernetes/{cluster_uuid}/objects/{object_uid}/operations/{operation_uuid}/cancel', 'ability' => 'deploy', 'description' => 'stop a drain that goes on. What it did until then stays'],
        ];
    }

    protected function pathParams(): array
    {
        return [
            'cluster_uuid' => 'Cluster UUID.',
            'object_uid' => 'The uid of the object.',
            'revision_uuid' => 'The uuid of an edit (review_undo, undo, review_release_undo, undo_release, review_git_undo, undo_git).',
            'operation_uuid' => 'The uuid of the answer to an action (operation, cancel).',
        ];
    }

    protected function dataDescription(): string
    {
        return 'replicas (scale), key and value (label), orphan (delete), manifest and version (review_edit, edit), consent (edit, undo, upgrade_release, undo_release), values, revision and chart {url, username, password or package in base64} (review_release, upgrade_release), path, version, text, title, location and app (the git actions), container, fields, environment_uuid and name (the adoption actions).';
    }
}
