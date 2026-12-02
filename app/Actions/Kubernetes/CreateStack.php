<?php

namespace App\Actions\Kubernetes;

use App\Actions\Node\Build\IssueNodeGitCredential;
use App\Models\Environment;
use App\Models\KubernetesCluster;
use App\Models\KubernetesStack;
use App\Models\KubernetesVolume;
use App\Models\KubernetesWorkload;
use App\Models\User;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\Stack\StackRenderer;
use App\Services\NodeStack\NodeStackCompose;
use App\Support\ValidationPatterns;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/** Creates a KubernetesStack and its child KubernetesWorkload services from Compose YAML, a template, or Git. */
final class CreateStack
{
    private const string STACK_LABEL = 'coolify.io/stack';

    /**
     * @param  array<string, mixed>  $options
     */
    public static function run(
        User $user,
        Environment $environment,
        KubernetesCluster $cluster,
        string $namespace,
        string $composeRaw,
        array $options = [],
    ): KubernetesStack {
        Gate::forUser($user)->authorize('create', [KubernetesStack::class, $environment]);
        $teamId = $environment->project->team_id;
        $allowed = app(KubernetesAccess::class)->deployable($teamId, $cluster, $namespace);
        if (! kubernetesEnabled() || $allowed === null) {
            throw new KubernetesException(ErrorCode::Refused, "Applications of this team may not run in the namespace $namespace.");
        }
        if (! app(KubernetesAccess::class)->mayPlace($user, $teamId, $allowed)) {
            throw new KubernetesException(ErrorCode::Forbidden, "You need write access on the whole team, or on an application in the namespace $namespace, to add a stack there.");
        }
        Validator::make($options, [
            'name' => ValidationPatterns::nameRules(required: false),
            'description' => ValidationPatterns::descriptionRules(),
            'template' => ['nullable', 'string', 'max:255'],
            'git_repository' => ['nullable', 'string', 'max:2048'],
            'git_branch' => ['nullable', 'string', 'max:255'],
            'base_directory' => ['nullable', 'string', 'max:512'],
            'compose_location' => ['nullable', 'string', 'max:512'],
            'github_app_uuid' => ['nullable', 'string', 'max:64'],
            'private_key_uuid' => ['nullable', 'string', 'max:64'],
            'is_raw_compose_deployment_enabled' => ['boolean'],
        ])->validate();

        $fromGit = filled($options['git_repository'] ?? null);
        $githubAppId = null;
        $privateKeyId = null;
        if (filled($options['github_app_uuid'] ?? null)) {
            $app = IssueNodeGitCredential::githubApps($teamId)->where('uuid', $options['github_app_uuid'])->first()
                ?? throw ValidationException::withMessages(['github_app_uuid' => 'Select an installed GitHub App of this team.']);
            Gate::forUser($user)->authorize('useTeamCredentials');
            $githubAppId = $app->id;
        }
        if (filled($options['private_key_uuid'] ?? null)) {
            $key = IssueNodeGitCredential::privateKeys($teamId)->where('uuid', $options['private_key_uuid'])->first()
                ?? throw ValidationException::withMessages(['private_key_uuid' => 'Select a deploy key of this team.']);
            Gate::forUser($user)->authorize('useTeamCredentials');
            $privateKeyId = $key->id;
        }
        if ($githubAppId !== null && $privateKeyId !== null) {
            throw ValidationException::withMessages(['github_app_uuid' => 'Use a GitHub App or a deploy key, not both.']);
        }

        $plan = StackRenderer::plan($composeRaw, [], $fromGit, $namespace);
        // Validate topological order has no cycles.
        $order = array_flip((new KubernetesStack(['compose_parsed' => $plan['parsed']]))->deployOrder());
        // The service that deploys first owns the claim of a shared volume.
        usort($plan['services'], fn (array $a, array $b): int => ($order[$a['service']] ?? PHP_INT_MAX) <=> ($order[$b['service']] ?? PHP_INT_MAX));

        $name = filled($options['name'] ?? null)
            ? trim((string) $options['name'])
            : (filled($options['template'] ?? null) ? str((string) $options['template'])->headline()->toString() : 'stack-'.substr(bin2hex(random_bytes(3)), 0, 6));

        return DB::transaction(function () use ($environment, $cluster, $namespace, $allowed, $teamId, $composeRaw, $plan, $name, $options, $fromGit, $githubAppId, $privateKeyId): KubernetesStack {
            KubernetesCluster::query()->lockForUpdate()->findOrFail($cluster->id);
            $stack = KubernetesStack::create([
                'team_id' => $teamId,
                'project_id' => $environment->project_id,
                'environment_id' => $environment->id,
                'kubernetes_cluster_id' => $cluster->id,
                'namespace' => $namespace,
                'namespace_uid' => $allowed->uid,
                'name' => $name,
                'description' => $options['description'] ?? null,
                'template' => $options['template'] ?? null,
                'compose_raw' => $composeRaw,
                'compose_parsed' => $plan['parsed'],
                'variables' => $plan['variables'],
                'git_repository' => $options['git_repository'] ?? null,
                'git_branch' => $options['git_branch'] ?? null,
                'base_directory' => $options['base_directory'] ?? null,
                'compose_location' => $options['compose_location'] ?? null,
                'github_app_id' => $githubAppId,
                'private_key_id' => $privateKeyId,
                'is_raw_compose_deployment_enabled' => (bool) ($options['is_raw_compose_deployment_enabled'] ?? false),
            ]);

            foreach ($plan['variables'] as $k => $v) {
                if ($v !== '' && ValidationPatterns::isValidEnvironmentVariableKey($k)) {
                    $stack->environment_variables()->create(['key' => $k, 'value' => $v, 'is_preview' => false, 'is_runtime' => true, 'is_buildtime' => true]);
                }
            }

            foreach ($plan['services'] as $svc) {
                self::createServiceWorkload($stack, $svc, $fromGit);
            }

            auditLog('kubernetes.stack.created', [
                'resource' => 'kubernetes_stack', 'team_id' => $teamId, 'stack_uuid' => $stack->uuid, 'cluster_uuid' => $cluster->uuid,
                'audit_description' => "{$stack->name} created in namespace $namespace",
            ]);

            return $stack->refresh();
        });
    }

    /** Creates a stack from a built-in Coolify one-click service template. */
    public static function fromTemplate(User $user, Environment $environment, KubernetesCluster $cluster, string $namespace, string $template, array $options = []): KubernetesStack
    {
        $templates = get_service_templates();
        $key = resolve_service_template_key($template, $templates);
        $compose = NodeStackCompose::templateCompose((string) $key, $templates);
        if ($compose === null) {
            throw new RuntimeException("Unknown service template: {$template}.");
        }

        return self::run($user, $environment, $cluster, $namespace, $compose, $options + ['template' => $key]);
    }

    /** @param array<string, mixed> $svc */
    public static function createServiceWorkload(KubernetesStack $stack, array $svc, bool $fromGit): KubernetesWorkload
    {
        $objName = self::uniqueObjectName($stack, $svc['object_name']);
        $attrs = [
            'team_id' => $stack->team_id,
            'project_id' => $stack->project_id,
            'environment_id' => $stack->environment_id,
            'kubernetes_cluster_id' => $stack->kubernetes_cluster_id,
            'kubernetes_stack_id' => $stack->id,
            'stack_service_name' => $svc['service'],
            'namespace' => $stack->namespace,
            'namespace_uid' => $stack->namespace_uid,
            'object_name' => $objName,
            'name' => "{$stack->name}-{$svc['service']}",
            'image' => $svc['image'] ?? 'new',
            'ports' => $svc['ports'],
            'command' => $svc['command'],
            'arguments' => $svc['arguments'],
            'replicas' => $svc['replicas'],
            'cpu_limit' => $svc['cpu_limit'],
            'memory_limit' => $svc['memory_limit'] ?? '512Mi',
            'health_check_enabled' => (bool) ($svc['health']['health_check_enabled'] ?? false),
            'health_check_type' => $svc['health']['health_check_type'] ?? 'http',
            'health_check_command' => $svc['health']['health_check_command'] ?? null,
        ];
        // The claim gets the labels of its application, and a rollout lets the other services of the stack mount it.
        if (in_array(true, array_column($svc['volumes'], 'is_shared'), true)) {
            $attrs['custom_labels'] = [self::STACK_LABEL => $stack->uuid];
        }
        if ($fromGit && $svc['build'] !== null) {
            $attrs += [
                'build_pack' => $svc['build']['build_pack'],
                'git_repository' => $stack->git_repository,
                'git_branch' => $stack->git_branch,
                'github_app_id' => $stack->github_app_id,
                'private_key_id' => $stack->private_key_id,
                'base_directory' => $svc['build']['base_directory'],
                'dockerfile_location' => $svc['build']['dockerfile_location'],
                'build_target' => $svc['build']['build_target'],
            ];
        }
        $workload = KubernetesWorkload::create($attrs);

        foreach ($svc['volumes'] as $vol) {
            if ($vol['is_shared']) {
                $vol['claim'] = self::sharedClaim($stack, $workload, $vol['name']);
            }
            $workload->volumes()->create($vol);
        }
        foreach ($svc['files'] as $file) {
            $workload->files()->create($file);
        }
        foreach ($svc['environment'] as $k => $v) {
            if (ValidationPatterns::isValidEnvironmentVariableKey($k)) {
                $workload->environment_variables()->create(['key' => $k, 'value' => $v, 'is_preview' => false, 'is_runtime' => true, 'is_buildtime' => true]);
            }
        }

        return $workload;
    }

    /** The claim that an earlier service of the stack owns for the volume, or null when this service is the first. */
    private static function sharedClaim(KubernetesStack $stack, KubernetesWorkload $workload, string $volume): ?string
    {
        return KubernetesVolume::query()
            ->whereIn('kubernetes_workload_id', $stack->workloads()->whereKeyNot($workload->id)->pluck('id'))
            ->where('name', $volume)->whereNull('detached_at')->orderBy('id')->first()?->claimName();
    }

    private static function uniqueObjectName(KubernetesStack $stack, string $base): string
    {
        $isTaken = fn (string $name): bool => KubernetesWorkload::withoutGlobalScopes()
            ->where(['kubernetes_cluster_id' => $stack->kubernetes_cluster_id, 'namespace' => $stack->namespace, 'object_name' => $name])
            ->exists();
        if (! $isTaken($base)) {
            return $base;
        }
        $prefix = substr(StackRenderer::k8sName($stack->name), 0, 15);
        $candidate = substr("{$prefix}-{$base}", 0, 40);
        for ($name = $candidate; $isTaken($name); $name = substr($base, 0, 32).'-'.substr(bin2hex(random_bytes(3)), 0, 6));

        return $name;
    }
}
