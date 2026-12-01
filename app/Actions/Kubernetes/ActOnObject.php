<?php

namespace App\Actions\Kubernetes;

use App\Jobs\Kubernetes\DrainKubernetesNodeJob;
use App\Jobs\Kubernetes\ReconcileKubernetesInventoryJob;
use App\Models\KubernetesObject;
use App\Models\KubernetesOperation;
use App\Models\User;
use App\Services\Kubernetes\Access\Ability;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\Access\NamespaceIdentity;
use App\Services\Kubernetes\Action;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/** The only way for a person to act on an object: from a page, the API and MCP. It asks for permission and keeps a record. */
final class ActOnObject
{
    public const int MOST_REPLICAS = 1000;

    /** @return list<string> What the kind can do. */
    public static function available(KubernetesObject $object): array
    {
        // What a controller made, it would make again.
        $top = $object->owner_uid === null;

        return match (["$object->api_version", $object->kind]) {
            ['apps/v1', 'Deployment'] => ['restart', 'scale', 'pause', 'resume', 'label', 'delete'],
            ['apps/v1', 'StatefulSet'] => ['restart', 'scale', 'label', 'delete'],
            ['apps/v1', 'DaemonSet'] => ['restart', 'label', 'delete'],
            ['apps/v1', 'ReplicaSet'], ['v1', 'ReplicationController'] => $top ? ['scale', 'label', 'delete'] : ['label', 'delete'],
            ['batch/v1', 'CronJob'], ['batch/v1', 'Job'] => ['pause', 'resume', 'label', 'delete'],
            ['v1', 'Pod'] => ['evict', 'debug', 'label', 'delete'],
            ['v1', 'Node'] => ['cordon', 'uncordon', 'drain', 'label'],
            default => ['label', 'delete'],
        };
    }

    public static function ability(string $type): Ability
    {
        return match ($type) {
            'scale', 'label' => Ability::Change,
            'delete' => Ability::Delete,
            // It is for a terminal.
            'debug' => Ability::Terminal,
            default => Ability::Operate,
        };
    }

    /** @throws KubernetesException What is wrong with the request. What goes wrong in the cluster is in the operation. */
    public static function run(User $user, int $teamId, KubernetesObject $object, string $type, array $options = []): KubernetesOperation
    {
        $refusal = app(KubernetesAccess::class)->refusal($user, $teamId, $object, self::ability($type))
            // A debug container also changes the pod.
            ?? ($type === 'debug' ? app(KubernetesAccess::class)->refusal($user, $teamId, $object, Ability::Operate) : null);
        if ($refusal !== null) {
            throw new KubernetesException($refusal->status() === 404 ? ErrorCode::NotFound : ErrorCode::Forbidden, $refusal->message());
        }
        if ($object->trashed()) {
            throw new KubernetesException(ErrorCode::NotFound, 'This is no longer in the cluster.');
        }
        if (! in_array($type, self::available($object), true)) {
            throw new KubernetesException(ErrorCode::Invalid, "A {$object->kind} cannot do this.");
        }
        if ($type === 'debug') {
            $target = $options['target'] ?? null;
            if (! is_string($target) || ! in_array($target, array_column(array_filter($object->status['containers'] ?? [], fn (array $one): bool => ($one['state'] ?? null) === 'running' && $one['type'] !== 'debug'), 'name'), true)) {
                throw new KubernetesException(ErrorCode::Invalid, 'There is no such container that runs.');
            }
            // Only Coolify decides which image comes into a pod.
            $options = ['target' => $target, 'name' => 'debug-'.Str::lower(Str::random(8)), 'image' => (string) config('constants.kubelink.debug_image')];
        }
        $action = self::action($type, $options);
        // Only what the action uses comes into the record.
        $options = match ($type) {
            'scale' => ['replicas' => (int) $options['replicas']],
            'label' => ['key' => $options['key'], 'value' => $options['value'] ?? null],
            'delete' => ['orphan' => (bool) ($options['orphan'] ?? false)],
            'drain' => array_filter(['force' => ($options['force'] ?? false) === true]),
            'debug' => $options,
            default => [],
        };
        $cluster = $object->cluster;
        $operation = DB::transaction(function () use ($cluster, $user, $teamId, $object, $type, $options): KubernetesOperation {
            // Two requests at the same time must not both start a drain.
            $cluster->newQuery()->whereKey($cluster->id)->lockForUpdate()->value('id');
            if ($type === 'drain' && KubernetesOperation::query()->where(['kubernetes_cluster_id' => $cluster->id, 'object_uid' => $object->uid, 'action' => 'drain', 'status' => 'running'])->exists()) {
                throw new KubernetesException(ErrorCode::Conflict, 'This server is being drained.');
            }

            return KubernetesOperation::create([
                'kubernetes_cluster_id' => $cluster->id, 'team_id' => $teamId, 'user_id' => $user->id, 'object_uid' => $object->uid,
                'kind' => $object->kind, 'namespace' => $object->namespace, 'name' => $object->name, 'action' => $type, 'options' => $options,
            ]);
        });
        try {
            NamespaceIdentity::require($cluster, $object->namespace);
            app(KubernetesGateway::class)->act($cluster, $object->ref(), $object->uid, $action);
        } catch (KubernetesException $exception) {
            $operation->finish('failed', $exception->getMessage());
            self::audit($operation, 'warning');

            return $operation;
        } catch (Throwable $exception) {
            // Nobody knows whether the cluster did it, so the record says that it was tried.
            $operation->finish('failed', 'Coolify could not go on with this. Look at the object before you try it again.');
            self::audit($operation, 'warning');
            throw $exception;
        }
        if ($type === 'drain') {
            DrainKubernetesNodeJob::dispatch($operation);
        } else {
            $operation->finish('finished');
            ReconcileKubernetesInventoryJob::dispatch($cluster);
        }
        self::audit($operation);

        return $operation;
    }

    public static function cancel(User $user, int $teamId, KubernetesObject $object, KubernetesOperation $operation): void
    {
        $refusal = app(KubernetesAccess::class)->refusal($user, $teamId, $object, self::ability($operation->action));
        if ($refusal !== null) {
            throw new KubernetesException(ErrorCode::Forbidden, $refusal->message());
        }
        if ($operation->finish('cancelled', "Stopped by {$user->name}. The server takes no new pods until it is put back.")) {
            self::audit($operation);
        }
    }

    private static function action(string $type, array $options): Action
    {
        $invalid = fn (string $message) => throw new KubernetesException(ErrorCode::Invalid, $message);
        if ($type === 'scale') {
            $replicas = $options['replicas'] ?? null;
            $replicas = is_scalar($replicas) ? filter_var($replicas, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => self::MOST_REPLICAS]]) : false;

            return $replicas === false ? $invalid('The number of replicas is from 0 to '.self::MOST_REPLICAS.'.') : Action::scale($replicas);
        }
        if ($type === 'label') {
            $key = $options['key'] ?? null;
            $value = $options['value'] ?? null;
            if (! is_string($key) || ! preg_match('~^([a-z0-9]([-a-z0-9.]{0,251}[a-z0-9])?/)?[A-Za-z0-9]([-A-Za-z0-9_.]{0,61}[A-Za-z0-9])?$~D', $key)) {
                $invalid('This is not the name of a label.');
            }
            if ($value !== null && (! is_string($value) || ! preg_match('~^([A-Za-z0-9]([-A-Za-z0-9_.]{0,61}[A-Za-z0-9])?)?$~D', $value))) {
                $invalid('A label has at most 63 letters, digits, dots, dashes and underscores.');
            }
            // The cluster, Coolify or another tool decides with these what an object is, and may delete it.
            if (preg_match('~^(kubernetes\.io/|coolify\.io/|pod-security\.kubernetes\.io/|app\.kubernetes\.io/(managed-by|instance)$|argocd\.argoproj\.io/|(kustomize|helm)\.toolkit\.fluxcd\.io/|olm\.)~', $key)) {
                $invalid('This label cannot be changed.');
            }

            return Action::label([$key => $value]);
        }

        return match ($type) {
            'restart' => Action::restart(),
            'pause' => Action::pause(),
            'resume' => Action::resume(),
            'cordon', 'drain' => Action::cordon(),
            'uncordon' => Action::uncordon(),
            'evict' => Action::evict(),
            'debug' => Action::debug($options['name'], $options['image'], $options['target']),
            'delete' => Action::delete(orphan: (bool) ($options['orphan'] ?? false)),
        };
    }

    /** One event for what was asked, and for a drain one more for how it ended. */
    public static function audit(KubernetesOperation $operation, string $level = 'info'): void
    {
        $cluster = $operation->cluster;
        auditLog("kubernetes.object.{$operation->action}", [
            'resource' => 'kubernetes_object', 'team_id' => $cluster->team_id, 'cluster_uuid' => $cluster->uuid,
            'kind' => $operation->kind, 'namespace' => $operation->namespace, 'object_name' => $operation->name, 'object_uid' => $operation->object_uid,
            'for_team_id' => $operation->team_id, 'user_id' => $operation->user_id, 'options' => $operation->options, 'status' => $operation->status, 'message' => $operation->message,
            'audit_description' => ucfirst($operation->action)." {$operation->kind} {$operation->name} of {$cluster->name}: {$operation->status}",
        ], $level);
    }
}
