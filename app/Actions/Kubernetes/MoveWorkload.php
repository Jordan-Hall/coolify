<?php

namespace App\Actions\Kubernetes;

use App\Models\Environment;
use App\Models\KubernetesWorkload;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use Illuminate\Support\Facades\DB;

/** Gives an application another place in the projects of its team. Nothing changes in the cluster. Who calls it has checked the policy of both. */
final class MoveWorkload
{
    public static function run(KubernetesWorkload $workload, Environment $environment): void
    {
        $project = $environment->project;
        if ($project->team_id !== $workload->team_id) {
            throw new KubernetesException(ErrorCode::Forbidden, 'The environment is not one of this team.');
        }
        DB::transaction(function () use ($workload, $environment, $project): void {
            $now = KubernetesWorkload::withoutGlobalScopes()->lockForUpdate()->findOrFail($workload->id);
            match (true) {
                $now->deleting_at !== null => throw new KubernetesException(ErrorCode::Refused, 'The application is being deleted.'),
                $now->environment_id === $environment->id => throw new KubernetesException(ErrorCode::Refused, 'The application is already in this environment.'),
                default => $workload->update(['project_id' => $project->id, 'environment_id' => $environment->id]),
            };
        });
        auditLog('kubernetes.workload.moved', ['resource' => 'kubernetes_workload', 'team_id' => $workload->team_id, 'workload_uuid' => $workload->uuid, 'project_uuid' => $project->uuid, 'environment_uuid' => $environment->uuid]);
        $workload->unsetRelation('project')->unsetRelation('environment');
    }
}
