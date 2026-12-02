<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Actions\Kubernetes\DeployWorkload;
use App\Enums\ApplicationDeploymentStatus;
use App\Enums\CancelPreviousDeployments;
use App\Models\KubernetesDeployment;
use App\Models\KubernetesWorkload;
use App\Services\Kubernetes\KubernetesException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/** What the deployment API of Coolify does for an application in a Kubernetes cluster. */
trait DeploysKubernetesWorkloads
{
    use HandlesKubernetesWorkloads;

    /** Applications in a cluster do not exist while Kubernetes is off. */
    private function kubernetesWorkload(string $uuid, int $teamId): ?KubernetesWorkload
    {
        $workload = kubernetesEnabled() ? KubernetesWorkload::query()->where('team_id', $teamId)->where('uuid', $uuid)->first() : null;

        return $workload !== null && Gate::allows('view', $workload) ? $workload : null;
    }

    private function kubernetesDeployment(string $uuid, int $teamId): ?KubernetesDeployment
    {
        $deployment = kubernetesEnabled() ? KubernetesDeployment::query()->where('uuid', $uuid)->whereRelation('workload', 'team_id', $teamId)->first() : null;

        return $deployment !== null && Gate::allows('view', $deployment->workload) ? $deployment : null;
    }

    /** @return Collection<int, array<string, mixed>> */
    private function activeKubernetesDeployments(int $teamId): Collection
    {
        return (kubernetesEnabled() ? KubernetesDeployment::query()->whereRelation('workload', 'team_id', $teamId) : KubernetesDeployment::query()->whereRaw('false'))
            ->whereIn('status', [ApplicationDeploymentStatus::QUEUED, ApplicationDeploymentStatus::IN_PROGRESS])->with('workload')->orderBy('id')->get()
            ->filter(fn (KubernetesDeployment $deployment): bool => Gate::allows('view', $deployment->workload))->map($this->kubernetesDeploymentReport(...))->values();
    }

    /** @return array{count: int, deployments: Collection<int, array<string, mixed>>} */
    private function kubernetesDeployments(KubernetesWorkload $workload, int $skip, int $take): array
    {
        $deployments = $workload->deployments()->latest('id')->skip($skip)->take($take)->get()->each->setRelation('workload', $workload);

        return ['count' => $workload->deployments()->count(), 'deployments' => $deployments->map($this->kubernetesDeploymentReport(...))];
    }

    /** @return array<string, mixed> The log only for who may read it. */
    private function kubernetesDeploymentReport(KubernetesDeployment $deployment): array
    {
        $workload = $deployment->workload;

        return $this->deploymentReport($deployment) + ['application_uuid' => $workload->uuid, 'application_name' => $workload->name] + ($this->readsSecrets($workload) ? ['logs' => $deployment->log ?? []] : []);
    }

    /** @return array{message: string, deployment_uuid: ?string} */
    private function deployKubernetesWorkload(KubernetesWorkload $workload, bool $force, int $pr, ?string $dockerTag, CancelPreviousDeployments $cancelPrevious): array
    {
        $problem = match (true) {
            Gate::denies('deploy', $workload) => 'Unauthorized to deploy this application.',
            $dockerTag !== null => 'Applications in a Kubernetes cluster do not support docker_tag.',
            $pr !== 0 => "Pull request {$pr} not found for this resource.",
            default => null,
        };
        if ($problem !== null) {
            return ['message' => $problem, 'deployment_uuid' => null];
        }
        try {
            $deployment = DeployWorkload::deploy($workload, Auth::user(), 'api', force: $force, cancelPrevious: $cancelPrevious);
        } catch (KubernetesException $exception) {
            return ['message' => $exception->getMessage(), 'deployment_uuid' => null];
        }

        return ['message' => "Application {$workload->name} deployment queued.", 'deployment_uuid' => $deployment->uuid];
    }

    private function cancelKubernetesDeployment(KubernetesDeployment $deployment): JsonResponse
    {
        if (Gate::denies('deploy', $deployment->workload)) {
            return response()->json(['message' => 'You do not have permission to cancel this deployment.'], 403);
        }
        try {
            DeployWorkload::cancel($deployment);
        } catch (KubernetesException) {
            return response()->json(['message' => "Deployment cannot be cancelled. Current status: {$deployment->refresh()->status->value}"], 400);
        }
        auditLog('api.deployment.cancelled', ['team_id' => $deployment->workload->team_id, 'deployment_uuid' => $deployment->uuid, 'workload_uuid' => $deployment->workload->uuid]);

        return response()->json(['message' => 'Deployment cancelled successfully.', 'deployment_uuid' => $deployment->uuid, 'status' => $deployment->refresh()->status->value]);
    }
}
