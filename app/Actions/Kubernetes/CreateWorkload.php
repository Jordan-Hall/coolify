<?php

namespace App\Actions\Kubernetes;

use App\Models\Environment;
use App\Models\KubernetesCluster;
use App\Models\KubernetesWorkload;
use App\Models\User;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\Build\BuildPack;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Makes an application. Nothing is in the cluster before it is deployed. */
final class CreateWorkload
{
    /** @param array<string, mixed> $data Settings of SaveWorkload, and optionally the name of its objects as `object_name`. */
    public static function run(User $user, Environment $environment, KubernetesCluster $cluster, string $namespace, array $data): KubernetesWorkload
    {
        Gate::forUser($user)->authorize('create', [KubernetesWorkload::class, $environment]);
        $teamId = $environment->project->team_id;
        $allowed = app(KubernetesAccess::class)->deployable($teamId, $cluster, $namespace);
        if (! kubernetesEnabled() || $allowed === null) {
            throw new KubernetesException(ErrorCode::Refused, "Applications of this team may not run in the namespace $namespace.");
        }
        if (! app(KubernetesAccess::class)->mayPlace($user, $teamId, $allowed)) {
            throw new KubernetesException(ErrorCode::Forbidden, "You need write access on the whole team, or on an application in the namespace $namespace, to add one there.");
        }
        $pack = filled($data['build_pack'] ?? null) ? BuildPack::tryFrom((string) $data['build_pack']) : null;
        $rules = [
            'name' => ['required'],
            'image' => $pack === null && blank($data['build_pack'] ?? null) ? ['required'] : ['nullable'],
            'object_name' => ['nullable', 'string', 'regex:/\A[a-z]([-a-z0-9]{0,38}[a-z0-9])?\z/'],
        ];
        if ($pack === BuildPack::Inline) {
            $rules['dockerfile'] = ['required', 'string'];
        } elseif ($pack !== null) {
            $rules['git_repository'] = ['required', 'string'];
            $rules['git_branch'] = ['required', 'string'];
        }
        Validator::make($data, $rules, [
            'object_name.regex' => 'A name in Kubernetes has at most 40 small letters, digits and dashes, and starts with a letter.',
        ])->validate();

        return DB::transaction(function () use ($user, $environment, $cluster, $namespace, $allowed, $teamId, $data): KubernetesWorkload {
            // Two people cannot take one name.
            KubernetesCluster::query()->lockForUpdate()->findOrFail($cluster->id);
            $workload = KubernetesWorkload::create([
                'team_id' => $teamId, 'project_id' => $environment->project_id, 'environment_id' => $environment->id, 'kubernetes_cluster_id' => $cluster->id,
                'namespace' => $namespace, 'namespace_uid' => $allowed->uid, 'object_name' => self::objectName($cluster, $namespace, $data), 'name' => 'new', 'image' => 'new',
            ]);
            SaveWorkload::run($workload, $data, $user);
            auditLog('kubernetes.workload.created', [
                'resource' => 'kubernetes_workload', 'team_id' => $teamId, 'workload_uuid' => $workload->uuid, 'cluster_uuid' => $cluster->uuid,
                'audit_description' => "{$workload->name} created in the namespace $namespace",
            ]);

            return $workload->refresh();
        });
    }

    private static function objectName(KubernetesCluster $cluster, string $namespace, array $data): string
    {
        $isTaken = fn (string $name): bool => KubernetesWorkload::withoutGlobalScopes()->where(['kubernetes_cluster_id' => $cluster->id, 'namespace' => $namespace, 'object_name' => $name])->exists()
            // Something else that has the name would be refused at the first deployment.
            || $cluster->objects()->where(['namespace' => $namespace, 'name' => $name])->whereIn('kind', ['Deployment', 'Service', 'StatefulSet', 'Ingress'])->exists();
        $wanted = $data['object_name'] ?? null;
        if (filled($wanted)) {
            return ! $isTaken($wanted) ? $wanted : throw ValidationException::withMessages(['object_name' => 'Something in the namespace has this name already.']);
        }
        $base = is_string($data['name']) ? trim(substr(preg_replace('/\A[^a-z]+/', '', Str::slug($data['name'])), 0, 30), '-') : '';
        $base = $base === '' ? 'app' : $base;
        for ($name = $base; $isTaken($name); $name = "$base-".strtolower(Str::random(6)));

        return $name;
    }
}
