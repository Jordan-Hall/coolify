<?php

namespace App\Actions\Kubernetes;

use App\Models\KubernetesDeployment;
use App\Models\KubernetesWorkload;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\Access\NamespaceIdentity;
use App\Services\Kubernetes\Action;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\Data\Outcome;
use App\Services\Kubernetes\Deploy\WorkloadRenderer;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** Puts the maintenance page in front of an application, changes it, or takes it away. Its pods run on. */
final class SwitchMaintenance
{
    public function __construct(private readonly KubernetesGateway $gateway) {}

    public static function run(KubernetesWorkload $workload, bool $isEnabled, ?string $page = null): void
    {
        $page = filled($page) ? $page : null;
        $same = $workload->is_maintenance_enabled === $isEnabled && $workload->maintenance_page === $page;
        $problem = match (true) {
            $workload->isAdopted() => 'Coolify did not take over the domains of this application, so it cannot put a page in front of it.',
            $isEnabled && ($workload->domain_routes ?? []) === [] => 'Add a domain first. Only a domain can show the page.',
            $isEnabled && $workload->cluster->ingress_class === null => 'Choose how the cluster serves domains first.',
            default => null,
        };
        if ($problem !== null) {
            throw new KubernetesException(ErrorCode::Invalid, $problem);
        }
        $before = $workload->only(['is_maintenance_enabled', 'maintenance_page']);
        $change = fn () => $workload->update(['is_maintenance_enabled' => $isEnabled, 'maintenance_page' => $page]);
        if ($same || (! $isEnabled && ! $workload->is_maintenance_enabled) || $workload->deployed() === null) {
            $change();

            return;
        }
        try {
            // A step of a deployment writes the same objects.
            $active = $workload->active();
            $work = function () use ($workload, $change): void {
                $change();
                app(self::class)->show($workload);
            };
            $active === null ? $work() : Cache::lock(KubernetesDeployment::lockName($active->id), 120)->block(60, $work);
        } catch (LockTimeoutException) {
            throw new KubernetesException(ErrorCode::Busy, 'A deployment of the application is at work. Try again in a moment.');
        } catch (Throwable $exception) {
            $workload->update($before);
            throw $exception;
        }
        auditLog('kubernetes.workload.maintenance', [
            'resource' => 'kubernetes_workload', 'team_id' => $workload->team_id, 'workload_uuid' => $workload->uuid, 'is_enabled' => $isEnabled,
            'audit_description' => "Maintenance of {$workload->name}: ".($isEnabled ? 'on' : 'off'),
        ]);
    }

    private function show(KubernetesWorkload $workload): void
    {
        $namespace = app(KubernetesAccess::class)->deployable($workload->team_id, $workload->cluster, $workload->namespace);
        if (! kubernetesEnabled() || $namespace === null || $namespace->uid !== $workload->namespace_uid) {
            throw new KubernetesException(ErrorCode::Refused, "Applications of this team may not run in the namespace {$workload->namespace}.");
        }
        NamespaceIdentity::require($workload->cluster, $workload->namespace);
        $deployed = $workload->deployed();
        $deployed->setRelation('workload', $workload);
        $spec = $deployed->workloadSpec();
        $manifests = new WorkloadRenderer($spec)->entry();
        foreach ($manifests as $manifest) {
            $live = $this->read($workload, ObjectRef::of($manifest));
            if ($live !== null && ! $this->isOurs($workload, $live)) {
                throw new KubernetesException(ErrorCode::Refused, "{$manifest['kind']} {$manifest['metadata']['name']} is already in the namespace, and not from this application.");
            }
        }
        $failed = array_find($this->gateway->apply($workload->cluster, $manifests, false), fn ($result): bool => $result->outcome === Outcome::Failed);
        if ($failed !== null) {
            throw new KubernetesException($failed->code ?? ErrorCode::Invalid, "{$failed->object->kind} {$failed->object->name}: {$failed->error}", $failed->conflicts);
        }
        if ($spec->maintenance !== null) {
            return;
        }
        $name = "{$workload->object_name}-maintenance";
        foreach ([['v1', 'Service'], ['apps/v1', 'Deployment'], ['networking.k8s.io/v1', 'NetworkPolicy'], ['v1', 'ConfigMap']] as [$version, $kind]) {
            $ref = new ObjectRef($version, $kind, $name, $workload->namespace);
            $live = $this->read($workload, $ref);
            if ($live !== null && $this->isOurs($workload, $live)) {
                $this->gateway->act($workload->cluster, $ref, $live['metadata']['uid'], Action::delete());
            }
        }
    }

    private function isOurs(KubernetesWorkload $workload, array $live): bool
    {
        return ($live['metadata']['labels'][WorkloadRenderer::WORKLOAD] ?? null) === $workload->uuid;
    }

    private function read(KubernetesWorkload $workload, ObjectRef $ref): ?array
    {
        try {
            return $this->gateway->read($workload->cluster, $ref);
        } catch (KubernetesException $exception) {
            return $exception->reason === ErrorCode::NotFound ? null : throw $exception;
        }
    }
}
