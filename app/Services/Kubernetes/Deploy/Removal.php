<?php

namespace App\Services\Kubernetes\Deploy;

use App\Models\KubernetesNamespace;
use App\Models\KubernetesObject;
use App\Models\KubernetesWorkload;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\Action;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;

/** Removes from a cluster what Coolify made for a workload. What has not its label is never touched. */
final readonly class Removal
{
    /** In this order, so nothing sends requests to pods that go. */
    private const array KINDS = [
        'Ingress' => 'networking.k8s.io/v1', 'Middleware' => 'traefik.io/v1alpha1', 'HorizontalPodAutoscaler' => 'autoscaling/v2', 'Deployment' => 'apps/v1',
        'Job' => 'batch/v1', 'Service' => 'v1', 'ConfigMap' => 'v1', 'PodDisruptionBudget' => 'policy/v1', 'NetworkPolicy' => 'networking.k8s.io/v1', 'Secret' => 'v1', 'PersistentVolumeClaim' => 'v1',
    ];

    public function __construct(private KubernetesGateway $gateway, private KubernetesWorkload $workload) {}

    public function run(): void
    {
        if (! $this->isThere()) {
            return;
        }
        $namespace = app(KubernetesAccess::class)->deployable($this->workload->team_id, $this->workload->cluster, $this->workload->namespace);
        if ($namespace === null || $namespace->uid !== $this->workload->namespace_uid) {
            throw new KubernetesException(ErrorCode::Refused, "Applications of this team may not run in the namespace {$this->workload->namespace}. An admin of the cluster allows it again, and then you can delete this.");
        }
        $refs = $this->refs();
        foreach (array_keys(self::KINDS) as $kind) {
            foreach ($kind === 'PersistentVolumeClaim' && ! $this->workload->is_deleting_volumes ? [] : $refs as $ref) {
                $ref->kind === $kind && $this->remove($ref);
            }
        }
        $this->removePreviewNamespace();
    }

    /** Removes the dedicated preview namespace when it carries this preview's label. */
    private function removePreviewNamespace(): void
    {
        if (! $this->workload->isPreview() || blank($this->workload->preview_namespace)) {
            return;
        }
        $ref = new ObjectRef('v1', 'Namespace', $this->workload->preview_namespace);
        try {
            $live = $this->gateway->read($this->workload->cluster, $ref);
            if (($live['metadata']['labels']['coolify.io/preview'] ?? null) === $this->workload->uuid) {
                $this->gateway->act($this->workload->cluster, $ref, $live['metadata']['uid'], Action::delete());
            }
        } catch (KubernetesException $exception) {
            if ($exception->reason !== ErrorCode::NotFound) {
                throw $exception;
            }
        }
        KubernetesNamespace::query()
            ->where(['kubernetes_cluster_id' => $this->workload->kubernetes_cluster_id, 'name' => $this->workload->preview_namespace])
            ->delete();
    }

    /** A namespace that is gone took everything with it. Another one of the same name has nothing of this. */
    private function isThere(): bool
    {
        try {
            return $this->gateway->read($this->workload->cluster, new ObjectRef('v1', 'Namespace', $this->workload->namespace))['metadata']['uid'] === $this->workload->namespace_uid;
        } catch (KubernetesException $exception) {
            return $exception->reason === ErrorCode::NotFound ? false : throw $exception;
        }
    }

    /** @return array<string, ObjectRef> */
    private function refs(): array
    {
        $refs = [];
        foreach ($this->workload->deployments()->latest('id')->limit(50)->get() as $deployment) {
            foreach (new WorkloadRenderer($deployment->workloadSpec())->all() as $manifest) {
                $refs["{$manifest['kind']}/{$manifest['metadata']['name']}"] = ObjectRef::of($manifest);
            }
        }
        // What an earlier version had, and the Jobs of its commands.
        $this->workload->cluster->objects()->where('namespace', $this->workload->namespace)->whereNull('owner_uid')->whereIn('kind', array_keys(self::KINDS))
            ->where('labels->'.WorkloadRenderer::WORKLOAD, $this->workload->uuid)
            ->each(function (KubernetesObject $object) use (&$refs): void {
                $object->api_version === self::KINDS[$object->kind] && $refs["{$object->kind}/{$object->name}"] = $object->ref();
            });

        return $refs;
    }

    private function remove(ObjectRef $ref): void
    {
        try {
            $live = $this->gateway->read($this->workload->cluster, $ref);
            if (($live['metadata']['labels'][WorkloadRenderer::WORKLOAD] ?? null) === $this->workload->uuid) {
                $this->gateway->act($this->workload->cluster, $ref, $live['metadata']['uid'], Action::delete());
            }
        } catch (KubernetesException $exception) {
            // A cluster without the kind, such as Middleware, has none of it.
            if ($exception->reason !== ErrorCode::NotFound) {
                throw $exception;
            }
        }
    }
}
