<?php

namespace App\Actions\Kubernetes;

use App\Models\KubernetesStack;
use App\Models\KubernetesWorkload;
use App\Models\User;
use App\Services\Kubernetes\Stack\StackRenderer;
use App\Support\ValidationPatterns;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

/** Updates a KubernetesStack and reconciles its child service workloads when Compose changes. */
final class SaveStack
{
    /** @param array<string, mixed> $data */
    public static function run(KubernetesStack $stack, array $data, User $user): KubernetesStack
    {
        Gate::forUser($user)->authorize('update', $stack);
        $validated = Validator::make($data, [
            'name' => ['sometimes', ...ValidationPatterns::nameRules()],
            'description' => ['sometimes', ...ValidationPatterns::descriptionRules()],
            'compose_raw' => ['sometimes', 'required', 'string', 'max:500000'],
            'is_raw_compose_deployment_enabled' => ['sometimes', 'boolean'],
            'is_git_submodules_enabled' => ['sometimes', 'boolean'],
            'is_git_lfs_enabled' => ['sometimes', 'boolean'],
            'is_git_shallow_clone_enabled' => ['sometimes', 'boolean'],
        ])->validate();

        $plan = array_key_exists('compose_raw', $validated)
            ? StackRenderer::plan($validated['compose_raw'], $stack->variables ?? [], $stack->hasGitSource())
            : null;
        if ($plan !== null) {
            (new KubernetesStack(['compose_parsed' => $plan['parsed']]))->deployOrder();
        }

        DB::transaction(function () use ($stack, $validated, $plan): void {
            $now = KubernetesStack::withoutGlobalScopes()->lockForUpdate()->findOrFail($stack->id);
            $updates = $validated;
            if ($plan !== null) {
                $updates['compose_parsed'] = $plan['parsed'];
                $updates['variables'] = $plan['variables'];
            }
            $now->update($updates);

            if ($plan !== null) {
                $existing = $now->workloads()->get()->toBase()->keyBy('stack_service_name');
                $kept = [];
                foreach ($plan['services'] as $svc) {
                    $name = $svc['service'];
                    $kept[] = $name;
                    /** @var ?KubernetesWorkload $workload */
                    $workload = $existing->get($name);
                    if ($workload === null) {
                        CreateStack::createServiceWorkload($now, $svc, $now->hasGitSource());
                    } else {
                        $workload->update(array_filter([
                            'image' => $svc['image'] ?? $workload->image,
                            'ports' => $svc['ports'],
                            'command' => $svc['command'],
                            'arguments' => $svc['arguments'],
                            'replicas' => $svc['replicas'],
                            'cpu_limit' => $svc['cpu_limit'],
                            'memory_limit' => $svc['memory_limit'] ?? $workload->memory_limit,
                        ], fn ($v) => $v !== null));
                    }
                }
                foreach ($existing->except($kept) as $removed) {
                    if ($removed->deleting_at === null) {
                        DeleteWorkload::run($removed, volumes: false);
                    }
                }
            }
        });

        auditLog('kubernetes.stack.updated', [
            'resource' => 'kubernetes_stack', 'team_id' => $stack->team_id, 'stack_uuid' => $stack->uuid,
            'audit_description' => "Stack {$stack->name} updated",
        ]);

        return $stack->refresh();
    }
}
