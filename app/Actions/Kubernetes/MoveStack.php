<?php

namespace App\Actions\Kubernetes;

use App\Models\Environment;
use App\Models\KubernetesStack;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** Moves a KubernetesStack and all of its service workloads to another environment of the same team. */
final class MoveStack
{
    public static function run(KubernetesStack $stack, Environment $to, User $user): KubernetesStack
    {
        Gate::forUser($user)->authorize('update', $stack);
        Gate::forUser($user)->authorize('create', [KubernetesStack::class, $to]);
        if ($to->project->team_id !== $stack->team_id) {
            throw ValidationException::withMessages(['environment_uuid' => 'Select an environment of this team.']);
        }
        DB::transaction(function () use ($stack, $to): void {
            $stack->update(['project_id' => $to->project_id, 'environment_id' => $to->id]);
            $stack->workloads()->update(['project_id' => $to->project_id, 'environment_id' => $to->id]);
        });
        auditLog('kubernetes.stack.moved', [
            'resource' => 'kubernetes_stack', 'team_id' => $stack->team_id, 'stack_uuid' => $stack->uuid, 'environment_uuid' => $to->uuid,
            'audit_description' => "Stack {$stack->name} moved to {$to->name}",
        ]);

        return $stack->refresh();
    }
}
