<?php

namespace App\Actions\Kubernetes;

use App\Models\KubernetesWorkload;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\Access\NamespaceIdentity;
use App\Services\Kubernetes\Action;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\Deploy\WorkloadRenderer;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;
use App\Services\Kubernetes\OwnerResolver;
use Illuminate\Support\Facades\DB;

/** Gives back what was adopted. It runs on as it is. Who calls it has checked the policy of the workload. */
final class ReleaseWorkload
{
    public function __construct(private KubernetesGateway $gateway) {}

    public function run(KubernetesWorkload $workload): void
    {
        if (! $workload->isAdopted()) {
            throw new KubernetesException(ErrorCode::Refused, 'Only what was adopted can be released. Delete this application instead.');
        }
        // From here nothing can be deployed.
        DB::transaction(function () use ($workload): void {
            KubernetesWorkload::withoutGlobalScopes()->lockForUpdate()->findOrFail($workload->id);
            if ($workload->deployments()->where(fn ($query) => $query->whereNotNull('active_workload_id')->orWhere('status', 'queued'))->exists()) {
                throw new KubernetesException(ErrorCode::Refused, 'A deployment runs. Stop it, or wait for it.');
            }
            $workload->update(['deleting_at' => now()]);
        });
        try {
            $this->unlabel($workload);
        } catch (KubernetesException $exception) {
            $workload->update(['deleting_at' => null]);
            throw $exception;
        }
        auditLog('kubernetes.workload.released', [
            'resource' => 'kubernetes_workload', 'team_id' => $workload->team_id, 'workload_uuid' => $workload->uuid,
            'audit_description' => "{$workload->object_kind} {$workload->namespace}/{$workload->object_name} released",
        ]);
        $workload->delete();
    }

    private function unlabel(KubernetesWorkload $workload): void
    {
        $cluster = $workload->cluster;
        try {
            NamespaceIdentity::require($cluster, $workload->namespace);
            $ref = new ObjectRef('apps/v1', $workload->object_kind, $workload->object_name, $workload->namespace);
            $live = $this->gateway->read($cluster, $ref);
        } catch (KubernetesException $exception) {
            // It is gone, so there is nothing to give back.
            if (in_array($exception->reason, [ErrorCode::NotFound, ErrorCode::UnknownCluster], true)) {
                return;
            }
            throw $exception;
        }
        if ($live['metadata']['uid'] !== $workload->adopted['uid'] || ($live['metadata']['labels'][WorkloadRenderer::WORKLOAD] ?? null) !== $workload->uuid) {
            return;
        }
        $namespace = app(KubernetesAccess::class)->deployable($workload->team_id, $cluster, $workload->namespace);
        if ($namespace === null || $namespace->uid !== $workload->namespace_uid) {
            throw new KubernetesException(ErrorCode::Refused, "Applications of this team may not run in the namespace {$workload->namespace}. An admin of the cluster allows it again, and then you can release this.");
        }
        $this->gateway->act($cluster, $ref, $live['metadata']['uid'], Action::label([WorkloadRenderer::WORKLOAD => null, OwnerResolver::ADOPTED_LABEL => null]));
    }
}
