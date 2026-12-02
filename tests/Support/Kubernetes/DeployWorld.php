<?php

namespace Tests\Support\Kubernetes;

use App\Actions\Kubernetes\ReconcileKubernetesInventory;
use App\Actions\Node\ReadImageArchitectures;
use App\Jobs\Kubernetes\DeployKubernetesWorkloadJob;
use App\Models\Environment;
use App\Models\InstanceSettings;
use App\Models\KubernetesCluster;
use App\Models\KubernetesDeployment;
use App\Models\KubernetesWorkload;
use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Services\Kubernetes\Data\Credential;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\KubernetesGateway;
use Illuminate\Support\Facades\Queue;

/** A cluster in memory with one application, and the controllers that a test plays. */
final class DeployWorld
{
    public FakeKubernetesGateway $gateway;

    /** Has no digest before a test sets `digests`. */
    public ReadImageArchitectures $registry;

    public FakeCluster $fake;

    public KubernetesCluster $cluster;

    public Team $team;

    public User $user;

    public Environment $environment;

    public KubernetesWorkload $workload;

    public function __construct(array $settings = [])
    {
        InstanceSettings::query()->find(0) ?? InstanceSettings::forceCreate(['id' => 0, 'is_kubernetes_enabled' => true]);
        Queue::fake([DeployKubernetesWorkloadJob::class]);
        app()->instance(KubernetesGateway::class, $this->gateway = new FakeKubernetesGateway);
        app()->instance(ReadImageArchitectures::class, $this->registry = new class extends ReadImageArchitectures
        {
            /** @var array<string, string> */
            public array $digests = [];

            public function digest(string $image, ?array $login = null): ?string
            {
                return $this->digests[$image] ?? null;
            }
        });
        $this->fake = $this->gateway->add();
        foreach ([['networking.k8s.io/v1', 'ingresses', 'Ingress'], ['networking.k8s.io/v1', 'networkpolicies', 'NetworkPolicy'], ['autoscaling/v2', 'horizontalpodautoscalers', 'HorizontalPodAutoscaler'], ['policy/v1', 'poddisruptionbudgets', 'PodDisruptionBudget'], ['traefik.io/v1alpha1', 'middlewares', 'Middleware']] as [$version, $plural, $kind]) {
            $this->fake->kind($version, $plural, $kind);
        }
        $this->fake->put(['apiVersion' => 'v1', 'kind' => 'Namespace', 'metadata' => ['name' => 'shop']]);
        $this->team = Team::factory()->create();
        $this->cluster = KubernetesCluster::factory()->for($this->team)->make(['ingress_class' => 'traefik']);
        $this->cluster->setCredential(new Credential($this->fake->endpoint, token: $this->fake->token))->save();
        ReconcileKubernetesInventory::run($this->cluster);
        $namespace = AccessWorld::open($this->cluster);
        $this->user = AccessWorld::user($this->team);
        $this->environment = Environment::factory()->create(['project_id' => Project::factory()->create(['team_id' => $this->team->id])->id]);
        $this->workload = KubernetesWorkload::factory()->create($settings + [
            'environment_id' => $this->environment->id, 'kubernetes_cluster_id' => $this->cluster->id, 'namespace_uid' => $namespace->uid, 'ports' => [80],
        ]);
    }

    /** One step, as a worker does it. */
    public function step(KubernetesDeployment $deployment): KubernetesDeployment
    {
        new DeployKubernetesWorkloadJob($deployment)->handle($this->gateway);

        return $deployment->refresh();
    }

    /** Steps until it waits for the controllers, or ends. */
    public function until(KubernetesDeployment $deployment, string $stage): KubernetesDeployment
    {
        for ($i = 0; $i < 20 && $deployment->refresh()->stage->value !== $stage && $deployment->status->isActive(); $i++) {
            $this->step($deployment);
        }

        return $deployment;
    }

    /** Runs it to the end in a cluster where every pod gets ready. */
    public function finish(KubernetesDeployment $deployment): KubernetesDeployment
    {
        for ($i = 0; $i < 30 && $deployment->refresh()->status->isActive(); $i++) {
            $this->has('Deployment', 'web') && $this->pods();
            $this->endJobs();
            $this->step($deployment);
        }

        return $deployment;
    }

    /** What the controller of Deployments reports. Without numbers everything is new and ready. */
    public function pods(?int $replicas = null, ?int $updated = null, ?int $available = null, array $conditions = []): void
    {
        $this->fake->change($this->ref('Deployment', 'web'), function (array $live) use ($replicas, $updated, $available, $conditions): array {
            $wanted = $live['spec']['replicas'] ?? 1;
            $live['metadata']['generation'] ??= 1;
            $live['status'] = ['observedGeneration' => $live['metadata']['generation'], 'replicas' => $replicas ?? $wanted, 'updatedReplicas' => $updated ?? $wanted, 'availableReplicas' => $available ?? $wanted, 'readyReplicas' => $available ?? $wanted, 'conditions' => $conditions];

            return $live;
        });
    }

    public function endJobs(string $type = 'Complete'): void
    {
        foreach ($this->fake->objects as $object) {
            if ($object['kind'] === 'Job' && ! isset($object['status'])) {
                $this->fake->change(ObjectRef::of($object), fn (array $live): array => ['status' => ['conditions' => [['type' => $type, 'status' => 'True', 'message' => 'It ended.']]]] + $live);
            }
        }
    }

    public function has(string $kind, string $name): bool
    {
        return $this->get($kind, $name) !== null;
    }

    public function get(string $kind, string $name): ?array
    {
        return array_find($this->fake->objects, fn (array $object): bool => $object['kind'] === $kind && $object['metadata']['name'] === $name);
    }

    /** @return list<string> The names of the objects of a kind in the namespace. */
    public function names(string $kind): array
    {
        return array_values(array_map(fn (array $object): string => $object['metadata']['name'], array_filter($this->fake->objects, fn (array $object): bool => $object['kind'] === $kind && ($object['metadata']['namespace'] ?? null) === 'shop')));
    }

    public function ref(string $kind, string $name): ObjectRef
    {
        return ObjectRef::of($this->get($kind, $name));
    }
}
