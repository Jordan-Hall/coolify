<?php

namespace App\Actions\Kubernetes;

use App\Models\KubernetesStack;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/** Deletes a KubernetesStack and queues removal of every child service workload. */
final class DeleteStack
{
    public static function run(KubernetesStack $stack, bool $deleteVolumes = false, ?User $user = null): void
    {
        if ($user !== null) {
            Gate::forUser($user)->authorize('delete', $stack);
        }
        $stack->update(['deleting_at' => now()]);
        foreach ($stack->workloads()->whereNull('deleting_at')->get() as $workload) {
            DeleteWorkload::run($workload, volumes: $deleteVolumes);
        }
        auditLog('kubernetes.stack.deleted', [
            'resource' => 'kubernetes_stack', 'team_id' => $stack->team_id, 'stack_uuid' => $stack->uuid, 'volumes' => $deleteVolumes,
            'audit_description' => "Deletion of stack {$stack->name}",
        ], 'warning');
    }
}
