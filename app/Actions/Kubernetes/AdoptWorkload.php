<?php

namespace App\Actions\Kubernetes;

use App\Enums\ApplicationDeploymentStatus as Status;
use App\Enums\KubernetesDeploymentStage as Stage;
use App\Models\Environment;
use App\Models\KubernetesCluster;
use App\Models\KubernetesObject;
use App\Models\KubernetesWorkload;
use App\Models\User;
use App\Policies\KubernetesWorkloadPolicy;
use App\Services\Kubernetes\Access\Ability;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\Access\NamespaceIdentity;
use App\Services\Kubernetes\Data\Applied;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\Data\Outcome;
use App\Services\Kubernetes\Deploy\Adopted;
use App\Services\Kubernetes\Deploy\AdoptionPlan;
use App\Services\Kubernetes\Deploy\FieldManagers;
use App\Services\Kubernetes\Deploy\WorkloadRenderer;
use App\Services\Kubernetes\Deploy\WorkloadSpec;
use App\Services\Kubernetes\Edit\EditRoute;
use App\Services\Kubernetes\Edit\EditTarget;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;
use App\Services\Kubernetes\Ownership;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Takes over chosen fields of an object that others made. They keep their values, so no pod restarts. A field that
 * something else writes is not taken, and nothing that Coolify did not make is ever removed.
 */
final class AdoptWorkload
{
    public function __construct(private KubernetesGateway $gateway) {}

    /** Is it worth to ask the cluster? Only the plan tells whether the object can be adopted. */
    public static function isOffered(User $user, int $teamId, KubernetesObject $object): bool
    {
        return ! $object->trashed() && $object->api_version === 'apps/v1' && in_array($object->kind, Adopted::KINDS, true)
            && $object->ownership === Ownership::Observed
            && app(KubernetesAccess::class)->refusal($user, $teamId, $object, Ability::Deploy) === null;
    }

    /** @throws KubernetesException Why the object cannot be adopted. */
    public function plan(User $user, int $teamId, KubernetesObject $object, ?string $container = null): AdoptionPlan
    {
        $live = $this->live($user, $teamId, $object);
        $containers = array_column($live['spec']['template']['spec']['containers'], 'name');
        $container ??= $containers[0];
        if (! in_array($container, $containers, true)) {
            throw new KubernetesException(ErrorCode::Invalid, "There is no container $container.");
        }
        $of = AdoptionPlan::find($live, $container);
        $plain = AdoptionPlan::plain($of);
        $resources = $of['resources'] ?? [];
        $values = [
            'image' => $of['image'],
            'replicas' => $live['kind'] === 'DaemonSet' ? null : (string) ($live['spec']['replicas'] ?? 1),
            'resources' => collect(['requests', 'limits'])->flatMap(fn (string $kind): array => array_map(fn (string $what): string => "$what $kind ".($resources[$kind][$what] ?? 'not set'), ['cpu', 'memory']))->implode(', '),
            'env' => count($plain).' '.Str::plural('variable', count($plain)),
        ];
        $owned = $this->managers($object->cluster, $live, $container, $plain);
        $fields = [];
        foreach (array_filter($values, fn (?string $value): bool => $value !== null) as $field => $value) {
            $managers = $owned[$field];
            $other = array_find($managers, fn (string $manager): bool => ! FieldManagers::isPerson($manager));
            $scaler = $field === 'replicas' ? $this->autoscaler($object->cluster, $live) : null;
            $fields[$field] = ['value' => $value, 'managers' => $managers, 'refusal' => match (true) {
                $scaler !== null => "The autoscaler $scaler changes this.",
                $other !== null => "$other writes this, and would undo a change.",
                default => null,
            }];
        }

        return new AdoptionPlan($live, $container, $containers, $fields, array_values(array_diff(array_column($of['env'] ?? [], 'name'), array_map(strval(...), array_keys($plain)))));
    }

    /**
     * What the cluster would do. It has to be nothing except for the labels of Coolify.
     *
     * @param  list<string>  $fields
     */
    public function preview(User $user, int $teamId, KubernetesObject $object, string $container, array $fields): Applied
    {
        $plan = $this->plan($user, $teamId, $object, $container);
        $adopted = $this->adopted($plan, $fields);

        return $this->check($object->cluster, $this->spec($plan, $adopted));
    }

    /** @param list<string> $fields */
    public function run(User $user, int $teamId, KubernetesObject $object, Environment $environment, string $name, string $container, array $fields): KubernetesWorkload
    {
        if ($environment->project->team_id !== $teamId || ! app(KubernetesWorkloadPolicy::class)->create($user, $environment)) {
            throw new KubernetesException(ErrorCode::Forbidden, 'You may not add applications to this environment.');
        }
        $plan = $this->plan($user, $teamId, $object, $container);
        $adopted = $this->adopted($plan, $fields);
        $cluster = $object->cluster;
        $workload = DB::transaction(function () use ($plan, $adopted, $environment, $name, $teamId, $cluster): KubernetesWorkload {
            $workload = $this->store($plan, $adopted, $environment, $name, $teamId, $cluster);
            $spec = $workload->spec();
            // What is kept must say exactly what runs. Otherwise the next deployment would change more than a person asked for.
            $wanted = new WorkloadRenderer($this->spec($plan, $adopted, $workload->uuid))->deployment();
            if ($spec->problems() !== [] || new WorkloadRenderer($spec)->deployment() != $wanted) {
                throw new KubernetesException(ErrorCode::Refused, implode(' ', $spec->problems()) ?: 'Coolify cannot keep these values as they are. Take fewer fields.');
            }
            $this->check($cluster, $spec);

            return $workload;
        });
        $this->take($workload, $plan);
        $workload->deployments()->create([
            'user_id' => $user->id, 'trigger' => 'adopt', 'status' => Status::FINISHED, 'stage' => Stage::Done, 'image' => $workload->image,
            'spec' => $workload->spec()->toArray(), 'spec_hash' => $workload->spec()->hash(), 'started_at' => now(), 'finished_at' => now(),
        ]);
        auditLog('kubernetes.workload.adopted', [
            'resource' => 'kubernetes_workload', 'team_id' => $teamId, 'workload_uuid' => $workload->uuid, 'cluster_uuid' => $cluster->uuid, 'fields' => $adopted->fields,
            'audit_description' => "{$adopted->kind} {$workload->namespace}/{$workload->object_name} adopted",
        ]);

        return $workload;
    }

    private function live(User $user, int $teamId, KubernetesObject $object): array
    {
        $target = EditTarget::resolve($user, $teamId, $object);
        $refusal = app(KubernetesAccess::class)->refusal($user, $teamId, $object, Ability::Deploy);
        if ($refusal !== null) {
            throw new KubernetesException(ErrorCode::Forbidden, $refusal->message());
        }
        if ($object->api_version !== 'apps/v1' || ! in_array($object->kind, Adopted::KINDS, true)) {
            throw new KubernetesException(ErrorCode::Invalid, 'Only a Deployment, a StatefulSet or a DaemonSet can be adopted.');
        }
        if ($object->ownership === Ownership::Managed) {
            throw new KubernetesException(ErrorCode::Refused, 'Coolify deploys this already.');
        }
        if ($target->object->uid !== $object->uid || $target->route !== EditRoute::Direct || $target->controller() !== null) {
            throw new KubernetesException(ErrorCode::Refused, ($target->controller() ?? 'Something else').' deploys this, and would undo a change. It cannot be adopted.');
        }
        NamespaceIdentity::require($object->cluster, $object->namespace);
        $live = $this->gateway->read($object->cluster, $object->ref());
        if ($live['metadata']['uid'] !== $object->uid) {
            throw new KubernetesException(ErrorCode::Conflict, 'Another object has this name now.');
        }
        // A label is not in the list of objects before the next look at the cluster.
        if (filled($live['metadata']['labels'][WorkloadRenderer::WORKLOAD] ?? null)) {
            throw new KubernetesException(ErrorCode::Refused, 'Coolify deploys this already.');
        }
        $update = $live['spec']['updateStrategy'] ?? [];
        if (($update['type'] ?? null) === 'OnDelete' || ($update['rollingUpdate']['partition'] ?? 0) > 0) {
            throw new KubernetesException(ErrorCode::Refused, 'Its update strategy keeps old pods until someone deletes them, so a deployment would never end. It cannot be adopted.');
        }
        if ($live['spec']['paused'] ?? false) {
            throw new KubernetesException(ErrorCode::Refused, 'It is paused. Resume it before you adopt it.');
        }

        return $live;
    }

    /**
     * The API server only tells who owns a field when someone else wants another value, so it is asked with one.
     *
     * @param  array<string, string>  $plain
     * @return array<string, list<string>>
     */
    private function managers(KubernetesCluster $cluster, array $live, string $container, array $plain): array
    {
        $names = array_map(strval(...), array_keys($plain));
        $probe = new WorkloadSpec(
            uuid: (string) Str::uuid(), key: 'probe', name: $live['metadata']['name'], namespace: $live['metadata']['namespace'], environmentUuid: '',
            image: 'coolify.invalid/probe:1', replicas: ($live['spec']['replicas'] ?? 1) + 1, environment: array_map(fn (string $value): string => $value.'-probe', $plain),
            cpuRequest: '1.234m', cpuLimit: '98765m', memoryRequest: '1234567', memoryLimit: '987654321k',
            adopted: new Adopted($live['kind'], $live['metadata']['uid'], $container, $live['kind'] === 'DaemonSet' ? ['image', 'resources', 'env'] : Adopted::FIELDS, $names),
        );
        [$result] = $this->gateway->dryRun($cluster, [new WorkloadRenderer($probe)->deployment()]);
        if ($result->outcome === Outcome::Failed && $result->conflicts === [] && $result->code !== ErrorCode::Invalid) {
            throw new KubernetesException($result->code ?? ErrorCode::Refused, (string) $result->error);
        }
        $owned = array_fill_keys(Adopted::FIELDS, []);
        foreach ($result->conflicts as $conflict) {
            $field = array_find(Adopted::FIELDS, fn (string $field): bool => new Adopted($live['kind'], '', $container, [$field], $names)->covers($conflict['field']));
            $field !== null && $owned[$field] = array_values(array_unique([...$owned[$field], FieldManagers::name($conflict['message'])]));
        }

        return $owned;
    }

    private function autoscaler(KubernetesCluster $cluster, array $live): ?string
    {
        foreach ($cluster->objects()->where(['kind' => 'HorizontalPodAutoscaler', 'namespace' => $live['metadata']['namespace']])->limit(200)->get() as $scaler) {
            $of = $this->gateway->read($cluster, new ObjectRef($scaler->api_version, $scaler->kind, $scaler->name, $scaler->namespace))['spec']['scaleTargetRef'] ?? [];
            if (($of['kind'] ?? null) === $live['kind'] && ($of['name'] ?? null) === $live['metadata']['name']) {
                return $scaler->name;
            }
        }

        return null;
    }

    /** @param list<string> $fields */
    private function adopted(AdoptionPlan $plan, array $fields): Adopted
    {
        $fields = array_values(array_intersect(Adopted::FIELDS, $fields));
        if ($fields === []) {
            throw new KubernetesException(ErrorCode::Invalid, 'Choose what Coolify takes over.');
        }
        foreach ($fields as $field) {
            if (! in_array($field, $plan->available(), true)) {
                throw new KubernetesException(ErrorCode::Refused, $plan->fields[$field]['refusal'] ?? "A {$plan->live['kind']} does not have this.");
            }
        }

        return new Adopted($plan->live['kind'], $plan->live['metadata']['uid'], $plan->container, $fields, in_array('env', $fields, true) ? array_map(strval(...), array_keys($plan->variables())) : []);
    }

    private function spec(AdoptionPlan $plan, Adopted $adopted, ?string $uuid = null): WorkloadSpec
    {
        $container = AdoptionPlan::find($plan->live, $plan->container);
        $variables = $adopted->has('env') ? $plan->variables() : [];
        ksort($variables);

        return new WorkloadSpec(
            uuid: $uuid ?? (string) Str::uuid(), key: 'preview', name: $plan->live['metadata']['name'], namespace: $plan->live['metadata']['namespace'], environmentUuid: '',
            image: $container['image'], replicas: $plan->live['spec']['replicas'] ?? 1, environment: $variables,
            cpuRequest: $container['resources']['requests']['cpu'] ?? null, cpuLimit: $container['resources']['limits']['cpu'] ?? null,
            memoryRequest: $container['resources']['requests']['memory'] ?? null, memoryLimit: $container['resources']['limits']['memory'] ?? null,
            adopted: $adopted,
        );
    }

    /** Asks the cluster, without a change, whether everything that runs stays as it is. */
    private function check(KubernetesCluster $cluster, WorkloadSpec $spec): Applied
    {
        [$result] = $this->gateway->dryRun($cluster, [new WorkloadRenderer($spec)->deployment()]);
        if ($result->outcome === Outcome::Failed) {
            throw new KubernetesException($result->code ?? ErrorCode::Invalid, (string) $result->error, $result->conflicts);
        }
        if ($result->before === null || $result->after === null || $result->before['spec'] != $result->after['spec']) {
            throw new KubernetesException(ErrorCode::Refused, 'To adopt this would change what runs. When it was adopted before, take at least the same fields.');
        }

        return $result;
    }

    private function store(AdoptionPlan $plan, Adopted $adopted, Environment $environment, string $name, int $teamId, KubernetesCluster $cluster): KubernetesWorkload
    {
        $spec = $this->spec($plan, $adopted);
        $namespace = app(KubernetesAccess::class)->deployable($teamId, $cluster, $spec->namespace);
        if ($namespace === null) {
            throw new KubernetesException(ErrorCode::Refused, "Applications of this team may not run in the namespace {$spec->namespace}.");
        }
        $taken = ['kubernetes_cluster_id' => $cluster->id, 'namespace' => $spec->namespace, 'object_name' => $spec->name];
        if (KubernetesWorkload::withoutGlobalScopes()->where($taken)->exists()) {
            throw new KubernetesException(ErrorCode::Refused, 'An application of Coolify has this name in the namespace already.');
        }
        $managers = array_merge(...array_map(fn (string $field): array => $plan->fields[$field]['managers'], $adopted->fields));
        $workload = KubernetesWorkload::create($taken + [
            'team_id' => $teamId, 'project_id' => $environment->project_id, 'environment_id' => $environment->id,
            'name' => $name, 'namespace_uid' => $namespace->uid, 'object_kind' => $adopted->kind, 'image' => $spec->image, 'replicas' => $spec->replicas,
            'cpu_request' => $spec->cpuRequest, 'cpu_limit' => $spec->cpuLimit, 'memory_request' => $spec->memoryRequest, 'memory_limit' => $spec->memoryLimit,
            'include_coolify_default_variables' => false,
            'adopted' => ['uid' => $adopted->uid, 'container' => $adopted->container, 'fields' => $adopted->fields, 'variables' => $adopted->variables, 'managers' => array_values(array_unique($managers))],
        ]);
        foreach ($spec->environment as $key => $value) {
            $workload->environment_variables()->create(['key' => (string) $key, 'value' => $value, 'is_literal' => true, 'is_preview' => false, 'is_runtime' => true, 'is_buildtime' => false]);
        }

        return $workload->refresh();
    }

    private function take(KubernetesWorkload $workload, AdoptionPlan $plan): void
    {
        $manifest = new WorkloadRenderer($workload->spec())->deployment();
        // Of the object that was looked at. Anything that changed since stops it.
        $manifest['metadata']['resourceVersion'] = $plan->live['metadata']['resourceVersion'];
        try {
            [$result] = $this->gateway->apply($workload->cluster, [$manifest]);
            if ($result->outcome === Outcome::Failed) {
                throw new KubernetesException($result->code ?? ErrorCode::Invalid, $result->code === ErrorCode::Conflict ? 'The object changed in the meantime. Look at it again.' : (string) $result->error, $result->conflicts);
            }
        } catch (KubernetesException $exception) {
            if (in_array($exception->reason, [ErrorCode::Unreachable, ErrorCode::KubelinkDown], true)) {
                // It may have arrived. The application stays, so that it can be released or deployed.
                throw new KubernetesException($exception->reason, "The cluster did not answer, so Coolify does not know whether it took over. Deploy or release {$workload->name}.");
            }
            $workload->delete();
            throw $exception;
        }
    }
}
