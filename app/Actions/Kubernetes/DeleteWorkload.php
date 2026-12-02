<?php

namespace App\Actions\Kubernetes;

use App\Enums\ApplicationDeploymentStatus as Status;
use App\Jobs\Kubernetes\DeleteKubernetesWorkloadJob;
use App\Models\KubernetesWorkload;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use Illuminate\Support\Facades\DB;

/** Deletes an application that Coolify made, and what it made for it. Who calls it has checked the policy of the workload. */
final class DeleteWorkload
{
    public static function run(KubernetesWorkload $workload, bool $volumes = false): void
    {
        if ($workload->isAdopted()) {
            throw new KubernetesException(ErrorCode::Refused, 'Coolify did not make this, so it does not delete it. Release it instead.');
        }
        DB::transaction(function () use ($workload, $volumes): void {
            $now = KubernetesWorkload::withoutGlobalScopes()->lockForUpdate()->findOrFail($workload->id);
            if ($now->deleting_at !== null) {
                throw new KubernetesException(ErrorCode::Refused, 'The application is being deleted.');
            }
            $now->update(['deleting_at' => now(), 'is_deleting_volumes' => $volumes, 'deletion_message' => null]);
            $now->deployments()->where('status', Status::QUEUED)->whereNull('active_workload_id')->update(['status' => Status::CANCELLED_BY_USER, 'message' => 'The application is deleted.', 'finished_at' => now()]);
            $now->deployments()->whereNotNull('active_workload_id')->update(['is_cancel_requested' => true]);
        });
        auditLog('kubernetes.workload.delete_requested', [
            'resource' => 'kubernetes_workload', 'team_id' => $workload->team_id, 'workload_uuid' => $workload->uuid, 'volumes' => $volumes,
            'audit_description' => "Deletion of {$workload->name}",
        ], 'warning');
        DeleteKubernetesWorkloadJob::dispatch($workload->refresh());
    }
}
