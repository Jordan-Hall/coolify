<?php

namespace App\Actions\Kubernetes;

use App\Models\KubernetesDeployment;
use App\Models\KubernetesObject;
use App\Models\KubernetesWorkload;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\Access\NamespaceIdentity;
use App\Services\Kubernetes\Action;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;

/**
 * Gives the running pods the amounts of CPU and memory that are saved, without a restart. New pods get them with the
 * next deployment, because a change of their template would replace every pod.
 */
final class ResizeWorkload
{
    /** A server answers within seconds. What takes longer goes on without us. */
    private const int SECONDS = 8;

    public function __construct(private readonly KubernetesGateway $gateway) {}

    /** @return list<array{pod: string, result: string, message: ?string}> The result is resized, in_progress, deferred, infeasible or failed. */
    public static function run(KubernetesWorkload $workload): array
    {
        $problem = match (true) {
            $workload->deleting_at !== null => 'The application is being deleted.',
            $workload->isAdopted() && ! in_array('resources', $workload->adopted['fields'], true) => 'Coolify did not take over the resources of this application.',
            default => null,
        };
        if ($problem !== null) {
            throw new KubernetesException(ErrorCode::Refused, $problem);
        }
        try {
            return Cache::lock("kubernetes-resize:{$workload->id}", 300)->block(5, fn (): array => app(self::class)->resize($workload));
        } catch (LockTimeoutException) {
            throw new KubernetesException(ErrorCode::Busy, 'The pods are being resized already.');
        }
    }

    private function resize(KubernetesWorkload $workload): array
    {
        if ($workload->active() instanceof KubernetesDeployment) {
            throw new KubernetesException(ErrorCode::Busy, 'A deployment of the application is at work. It uses the new amounts if it started after the change.');
        }
        $namespace = app(KubernetesAccess::class)->deployable($workload->team_id, $workload->cluster, $workload->namespace);
        if (! kubernetesEnabled() || $namespace === null || $namespace->uid !== $workload->namespace_uid) {
            throw new KubernetesException(ErrorCode::Refused, "Applications of this team may not run in the namespace {$workload->namespace}.");
        }
        NamespaceIdentity::require($workload->cluster, $workload->namespace);
        $pods = $this->pods($workload);
        if ($pods->isEmpty()) {
            throw new KubernetesException(ErrorCode::Refused, 'The application has no running pod.');
        }
        $spec = $workload->spec();
        $action = Action::resize(
            $workload->adopted['container'] ?? 'app',
            ['cpu' => $spec->cpuRequest, 'memory' => $spec->memoryRequest],
            ['cpu' => $spec->cpuLimit, 'memory' => $spec->memoryLimit],
        );
        $results = [];
        foreach ($pods as $pod) {
            $results[$pod->uid] = ['pod' => $pod->name, 'result' => 'in_progress', 'message' => null];
            try {
                $this->gateway->act($workload->cluster, $pod->ref(), $pod->uid, $action);
            } catch (KubernetesException $exception) {
                $results[$pod->uid] = ['pod' => $pod->name, 'result' => 'failed', 'message' => $exception->getMessage()];
            }
        }
        for ($second = 0; $second < self::SECONDS && in_array('in_progress', array_column($results, 'result'), true); $second++) {
            Sleep::for(1)->second();
            foreach ($pods as $pod) {
                if ($results[$pod->uid]['result'] === 'in_progress') {
                    $results[$pod->uid] = ['pod' => $pod->name, ...$this->state($workload, $pod)];
                }
            }
        }
        auditLog('kubernetes.workload.resized', [
            'resource' => 'kubernetes_workload', 'team_id' => $workload->team_id, 'workload_uuid' => $workload->uuid,
            'results' => array_count_values(array_column($results, 'result')),
            'audit_description' => "Running pods of {$workload->name} resized",
        ]);

        return array_values($results);
    }

    /** @return Collection<int, KubernetesObject> */
    private function pods(KubernetesWorkload $workload): Collection
    {
        $object = $workload->object();

        return $object === null ? collect() : $workload->cluster->objects()->pods()->where('namespace', $workload->namespace)
            ->where(fn ($query) => $query->where('root_uid', $object->uid)->orWhere('owner_uid', $object->uid))->orderBy('name')->get()
            ->filter(fn (KubernetesObject $pod): bool => in_array('running', array_column($pod->status['containers'] ?? [], 'state'), true))->values();
    }

    /** @return array{result: string, message: ?string} What the server of the pod made of it. */
    private function state(KubernetesWorkload $workload, KubernetesObject $pod): array
    {
        try {
            $live = $this->gateway->read($workload->cluster, $pod->ref());
        } catch (KubernetesException $exception) {
            return ['result' => 'failed', 'message' => $exception->getMessage()];
        }
        if ($live['metadata']['uid'] !== $pod->uid) {
            return ['result' => 'failed', 'message' => 'The pod is gone.'];
        }
        $conditions = collect($live['status']['conditions'] ?? [])->where('status', 'True')->keyBy('type');
        $pending = $conditions->get('PodResizePending');
        // Without this, the server has not looked at the change yet, and its silence says nothing.
        $isSeen = ($live['status']['observedGeneration'] ?? 0) >= ($live['metadata']['generation'] ?? 0);

        return match (true) {
            ! $isSeen => ['result' => 'in_progress', 'message' => null],
            ($pending['reason'] ?? null) === 'Infeasible' => ['result' => 'infeasible', 'message' => $pending['message'] ?? null],
            $pending !== null => ['result' => 'deferred', 'message' => $pending['message'] ?? null],
            $conditions->has('PodResizeInProgress') => ($conditions['PodResizeInProgress']['reason'] ?? null) === 'Error'
                ? ['result' => 'failed', 'message' => $conditions['PodResizeInProgress']['message'] ?? null]
                : ['result' => 'in_progress', 'message' => null],
            default => ['result' => 'resized', 'message' => null],
        };
    }
}
