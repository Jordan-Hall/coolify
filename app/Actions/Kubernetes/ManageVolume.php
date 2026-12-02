<?php

namespace App\Actions\Kubernetes;

use App\Models\KubernetesVolume;
use App\Models\KubernetesWorkload;
use App\Models\User;
use App\Services\Kubernetes\Access\Ability;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\Access\NamespaceIdentity;
use App\Services\Kubernetes\Action;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\Deploy\WorkloadRenderer;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Storage of an application. The next deployment gives it to the pods or takes it away. Data goes only when a person says so. */
final class ManageVolume
{
    private const string SIZE = '/\A[1-9]\d{0,5}(Mi|Gi|Ti)\z/';

    /** @param array<string, mixed> $data name, mount_path, size, storage_class, is_shared, is_read_only, claim */
    public static function add(KubernetesWorkload $workload, array $data, User $user): KubernetesVolume
    {
        Gate::forUser($user)->authorize('update', $workload);
        self::refuseAdopted($workload);
        $rules = [
            'name' => ['required', 'string', 'regex:/\A[a-z]([-a-z0-9]{0,18}[a-z0-9])?\z/'],
            'mount_path' => ['required', 'string', 'max:1024'],
            'size' => ['nullable', 'string', 'regex:'.self::SIZE],
            'storage_class' => ['nullable', 'string', 'max:253', 'regex:/\A[a-z0-9]([-a-z0-9.]*[a-z0-9])?\z/'],
            'is_shared' => ['boolean'], 'is_read_only' => ['boolean'],
            'claim' => ['nullable', 'string', 'max:253', 'regex:/\A[a-z0-9]([-a-z0-9.]*[a-z0-9])?\z/'],
        ];
        $values = Validator::make(Arr::only($data, array_keys($rules)), $rules, self::messages())->validate();
        $cluster = $workload->cluster;
        $isShared = (bool) ($values['is_shared'] ?? false);
        if (filled($values['claim'] ?? null)) {
            [$values['size'], $isShared] = self::foreignClaim($workload, $values['claim'], $user);
            $values['storage_class'] = null;
        } else {
            $values['storage_class'] = ($values['storage_class'] ?? null) ?: ($isShared ? $cluster->shared_storage_class : $cluster->storage_class);
            if ($isShared && $values['storage_class'] === null) {
                throw ValidationException::withMessages(['storage_class' => 'Choose a storage class that several servers can write.']);
            }
        }
        $values = ['size' => ($values['size'] ?? null) ?: '1Gi', 'is_shared' => $isShared, 'claim' => ($values['claim'] ?? null) ?: null] + $values;

        return self::store($workload, function (KubernetesWorkload $now) use ($values): KubernetesVolume {
            if ($now->volumes()->where('name', $values['name'])->exists()) {
                throw ValidationException::withMessages(['name' => 'Another volume of the application has this name. It may be one that is detached.']);
            }

            return $now->volumes()->create($values);
        }, 'volume_added');
    }

    /** @param array<string, mixed> $data mount_path, size, is_read_only */
    public static function update(KubernetesVolume $volume, array $data, User $user): KubernetesVolume
    {
        $workload = $volume->workload;
        Gate::forUser($user)->authorize('update', $workload);
        $rules = ['mount_path' => ['required', 'string', 'max:1024'], 'size' => ['required', 'string', 'regex:'.self::SIZE], 'is_read_only' => ['required', 'boolean']];
        $rules = Arr::only($rules, array_keys($data));
        $values = Validator::make(Arr::only($data, array_keys($rules)), $rules, self::messages())->validate();
        if (isset($values['size']) && $values['size'] !== $volume->size) {
            $volume->claim === null || throw ValidationException::withMessages(['size' => 'Coolify did not make this storage, so it does not resize it.']);
            self::bytes($values['size']) > self::bytes($volume->size) || throw ValidationException::withMessages(['size' => 'Storage can only grow.']);
        }

        return self::store($workload, function () use ($volume, $values): KubernetesVolume {
            $volume->update($values);

            return $volume->refresh();
        }, 'volume_changed');
    }

    /** The pods do not have it after the next deployment. Its data stays. */
    public static function detach(KubernetesVolume $volume, User $user): void
    {
        Gate::forUser($user)->authorize('update', $volume->workload);
        self::store($volume->workload, function () use ($volume): void {
            self::refuseFilling($volume);
            $volume->update(['detached_at' => $volume->detached_at ?? now()]);
        }, 'volume_detached');
    }

    public static function attach(KubernetesVolume $volume, User $user): void
    {
        Gate::forUser($user)->authorize('update', $volume->workload);
        self::store($volume->workload, function () use ($volume): void {
            self::refuseFilling($volume);
            $volume->update(['detached_at' => null]);
        }, 'volume_attached');
    }

    /** The data goes too. What Coolify did not make is only forgotten. */
    public static function delete(KubernetesVolume $volume, User $user): void
    {
        $workload = $volume->workload;
        Gate::forUser($user)->authorize('delete', $workload);
        self::refuseFilling($volume);
        if ($volume->detached_at === null && $workload->deployed() !== null) {
            throw new KubernetesException(ErrorCode::Refused, 'Detach the volume and deploy the application first.');
        }
        DB::transaction(function () use ($workload, $volume): void {
            // A deployment does not start while the row is locked, and one that runs has the volume or not.
            KubernetesWorkload::withoutGlobalScopes()->lockForUpdate()->findOrFail($workload->id);
            $specs = array_filter([$workload->active(), $workload->deployed(), ...$workload->deployments()->active()->get()]);
            foreach ($specs as $deployment) {
                if (array_any($deployment->workloadSpec()->volumes, fn ($used): bool => $used->name === $volume->name)) {
                    throw new KubernetesException(ErrorCode::Refused, 'The pods have the volume. Deploy the application first.');
                }
            }
            $volume->claim === null && self::remove($workload, $volume);
            $volume->delete();
        });
        self::audit($workload, 'volume_deleted', "Volume {$volume->name}".($volume->claim === null ? ' and its data' : ''), 'warning');
    }

    private static function remove(KubernetesWorkload $workload, KubernetesVolume $volume): void
    {
        $namespace = app(KubernetesAccess::class)->deployable($workload->team_id, $workload->cluster, $workload->namespace);
        if (! kubernetesEnabled() || $namespace === null || $namespace->uid !== $workload->namespace_uid) {
            throw new KubernetesException(ErrorCode::Refused, "Applications of this team may not run in the namespace {$workload->namespace}.");
        }
        NamespaceIdentity::require($workload->cluster, $workload->namespace);
        $gateway = app(KubernetesGateway::class);
        $ref = new ObjectRef('v1', 'PersistentVolumeClaim', $volume->claimName(), $workload->namespace);
        try {
            $live = $gateway->read($workload->cluster, $ref);
            if (($live['metadata']['labels'][WorkloadRenderer::WORKLOAD] ?? null) !== $workload->uuid) {
                throw new KubernetesException(ErrorCode::Refused, "The storage {$ref->name} is not from this application.");
            }
            $gateway->act($workload->cluster, $ref, $live['metadata']['uid'], Action::delete());
        } catch (KubernetesException $exception) {
            // It was never deployed, or somebody deleted it.
            $exception->reason === ErrorCode::NotFound || throw $exception;
        }
    }

    /** @return array{string, bool} Its size, and whether several servers can write it. */
    public static function foreignClaim(KubernetesWorkload $workload, string $name, User $user): array
    {
        $object = $workload->cluster->objects()->where(['api_version' => 'v1', 'kind' => 'PersistentVolumeClaim', 'namespace' => $workload->namespace, 'name' => $name])->first();
        // Whoever may not change it may not give it to pods that do.
        if ($object === null || ! app(KubernetesAccess::class)->allows($user, $workload->team_id, $object, Ability::Deploy)) {
            throw ValidationException::withMessages(['claim' => 'There is no storage with this name in the namespace that you may use.']);
        }
        $live = app(KubernetesGateway::class)->read($workload->cluster, $object->ref());
        if (isset($live['metadata']['labels'][WorkloadRenderer::WORKLOAD])) {
            throw ValidationException::withMessages(['claim' => 'This storage is from another application of Coolify.']);
        }

        return [(string) ($live['spec']['resources']['requests']['storage'] ?? '1Gi'), in_array('ReadWriteMany', $live['spec']['accessModes'] ?? [], true)];
    }

    /**
     * @template T
     *
     * @param  callable(KubernetesWorkload): T  $change
     * @return T
     */
    private static function store(KubernetesWorkload $workload, callable $change, string $event): mixed
    {
        $result = DB::transaction(function () use ($workload, $change): mixed {
            $now = KubernetesWorkload::withoutGlobalScopes()->lockForUpdate()->findOrFail($workload->id);
            $before = $now->spec()->problems();
            $result = $change($now);
            $problems = array_diff($now->spec()->problems(), $before);
            $problems === [] || throw ValidationException::withMessages(['mount_path' => array_values($problems)]);

            return $result;
        });
        self::audit($workload, $event, "Storage of {$workload->name} changed");

        return $result;
    }

    private static function audit(KubernetesWorkload $workload, string $event, string $text, string $level = 'info'): void
    {
        auditLog("kubernetes.workload.$event", ['resource' => 'kubernetes_workload', 'team_id' => $workload->team_id, 'workload_uuid' => $workload->uuid, 'audit_description' => $text], $level);
    }

    /** The copy would be done twice, and the second time over data that is in use. */
    private static function refuseFilling(KubernetesVolume $volume): void
    {
        if ($volume->fresh()?->copy_of !== null && $volume->workload->active() !== null) {
            throw new KubernetesException(ErrorCode::Refused, 'The volume is being filled. Wait for the deployment, or cancel it.');
        }
    }

    private static function refuseAdopted(KubernetesWorkload $workload): void
    {
        $workload->isAdopted() && throw ValidationException::withMessages(['name' => 'Coolify did not take over the storage of this application.']);
    }

    private static function bytes(string $size): int
    {
        return (int) $size * ['Mi' => 1, 'Gi' => 1024, 'Ti' => 1024 ** 2][substr($size, -2)];
    }

    /** @return array<string, string> */
    private static function messages(): array
    {
        return ['name.regex' => 'A name has at most 20 small letters, digits and dashes, and starts with a letter.', 'size.regex' => 'A size has a unit, such as 500Mi or 10Gi.'];
    }
}
