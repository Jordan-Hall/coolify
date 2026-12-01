<?php

use App\Actions\Kubernetes\EditObject;
use App\Actions\Kubernetes\ReconcileKubernetesInventory;
use App\Models\AuditEvent;
use App\Models\InstanceSettings;
use App\Models\KubernetesCluster;
use App\Models\KubernetesOperation;
use App\Models\KubernetesRevision;
use App\Models\Team;
use App\Services\Kubernetes\Data\Credential;
use App\Services\Kubernetes\Data\Manifest;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\Edit\EditRoute;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Kubernetes\AccessWorld;
use Tests\Support\Kubernetes\FakeKubernetesGateway;

uses(RefreshDatabase::class);

const IMAGE = ['spec', 'template', 'spec', 'containers', 0, 'image'];

beforeEach(function () {
    Queue::fake();
    InstanceSettings::forceCreate(['id' => 0, 'is_kubernetes_enabled' => true]);
    app()->instance(KubernetesGateway::class, $this->gateway = new FakeKubernetesGateway);
    $this->fake = $this->gateway->add();
    $this->fake->put(['apiVersion' => 'v1', 'kind' => 'Namespace', 'metadata' => ['name' => 'shop']]);
    $this->cluster = KubernetesCluster::factory()->for(Team::factory())->make(['name' => 'prod']);
    $this->cluster->setCredential(new Credential($this->fake->endpoint, token: $this->fake->token))->save();
    $this->put = fn (string $apiVersion, string $kind, array $more = [], string $name = 'web') => $this->fake->put(array_replace_recursive(['apiVersion' => $apiVersion, 'kind' => $kind, 'metadata' => ['name' => $name, 'namespace' => 'shop']], $more));
    $this->template = ['metadata' => ['labels' => ['app' => 'web']], 'spec' => ['containers' => [['name' => 'main', 'image' => 'web:1', 'readinessProbe' => ['httpGet' => ['path' => '/up', 'port' => 80]], 'resources' => ['requests' => ['cpu' => '500m', 'memory' => '256Mi']]]]]];
    $this->deployment = ($this->put)('apps/v1', 'Deployment', ['spec' => ['replicas' => 2, 'template' => $this->template]]);
    $this->put_node = function (string $cpu): void {
        $this->fake->put(['apiVersion' => 'v1', 'kind' => 'Node', 'metadata' => ['name' => 'a']]);
        $this->fake->change(new ObjectRef('v1', 'Node', 'a'), fn (array $node): array => ['status' => ['allocatable' => ['cpu' => $cpu, 'memory' => '8Gi'], 'conditions' => [['type' => 'Ready', 'status' => 'True']]]] + $node);
    };
    ($this->put_node)('4');
    $this->sync = function (): void {
        ReconcileKubernetesInventory::run($this->cluster);
        $this->cluster->refresh();
    };
    ($this->sync)();
    AccessWorld::open($this->cluster);
    $this->user = AccessWorld::user($this->cluster->team);
    $this->object = fn (array $live) => $this->cluster->objects()->where('uid', $live['metadata']['uid'])->firstOrFail();
    $this->editor = fn (array $live, $user = null, ?int $team = null) => EditObject::for($user ?? $this->user, $team ?? $this->cluster->team_id, ($this->object)($live));
    $this->read = fn (array $live) => $this->gateway->read($this->cluster, new ObjectRef($live['apiVersion'], $live['kind'], $live['metadata']['name'], $live['metadata']['namespace'] ?? null), true);
    $this->child = fn (array $parent, string $apiVersion, string $kind, string $name, array $more = []) => ($this->put)($apiVersion, $kind, array_replace_recursive(['metadata' => ['ownerReferences' => [['apiVersion' => $parent['apiVersion'], 'kind' => $parent['kind'], 'name' => $parent['metadata']['name'], 'uid' => $parent['metadata']['uid'], 'controller' => true]]]], $more), $name);
    $this->change = function (array $live, array $path, mixed $value, bool $agree = true): KubernetesOperation {
        $editor = ($this->editor)($live);
        $seen = $editor->open();
        $new = $seen->with($path, $value);

        return $editor->apply($new, $seen->version(), $agree ? $editor->review($new, $seen->version())->consent() : '');
    };
    $this->guest = function (array $abilities = ['write']): array {
        $team = Team::factory()->create();
        $this->cluster->namespaces()->where('name', 'shop')->sole()->grants()->create(['team_id' => $team->id, 'abilities' => $abilities]);

        return [AccessWorld::user($team), $team->id];
    };
    $this->refused = function (Closure $try): ?ErrorCode {
        try {
            $try();
        } catch (KubernetesException $exception) {
            return $exception->reason;
        }

        return null;
    };
});

it('edits the parent of a pod, with a record and a way back', function () {
    $set = ($this->child)($this->deployment, 'apps/v1', 'ReplicaSet', 'web-5', ['spec' => ['template' => $this->template]]);
    $pod = ($this->child)($set, 'v1', 'Pod', 'web-5-x');
    ($this->sync)();
    $editor = ($this->editor)($pod);
    expect($editor->target()->route)->toBe(EditRoute::Direct)->and($editor->target()->object->kind)->toBe('Deployment')
        ->and($editor->target()->note())->toBe('Deployed with kubectl. Coolify edits its parent, Deployment web. A later kubectl apply may replace this change.');
    $seen = $editor->open();
    $new = $seen->with(IMAGE, 'web:2');
    $review = $editor->review($new, $seen->version());
    expect($review->changes[0]->name())->toBe('spec.template.spec.containers.0.image')
        ->and($review->changes[0]->lines())->toBe([['-', "image: 'web:1'"], ['+', "image: 'web:2'"]])
        ->and($review->warnings)->toBe([])->and($review->summary)->toBe('Zero downtime ready: 2 replicas, readiness check and enough spare capacity.')
        ->and(($this->read)($this->deployment)['spec']['template']['spec']['containers'][0]['image'])->toBe('web:1')
        ->and(KubernetesOperation::count())->toBe(0);

    $operation = $editor->apply($new, $seen->version());
    expect($operation->only('action', 'status', 'object_uid', 'team_id', 'user_id'))->toBe(['action' => 'edit', 'status' => 'finished', 'object_uid' => $this->deployment['metadata']['uid'], 'team_id' => $this->cluster->team_id, 'user_id' => $this->user->id])
        ->and($operation->options)->toBe(['paths' => ['spec.template.spec.containers.0.image'], 'route' => 'direct'])
        ->and(($this->read)($this->deployment)['spec']['template']['spec']['containers'][0]['image'])->toBe('web:2');
    $audit = AuditEvent::query()->where('event', 'kubernetes.object.edit')->sole();
    expect($audit->team_id)->toBe($this->cluster->team_id)->and(json_encode($audit->metadata))->not->toContain('web:2');

    $revision = KubernetesRevision::sole();
    $undo = $editor->undo($revision);
    expect($undo->only('action', 'status'))->toBe(['action' => 'undo', 'status' => 'finished'])
        ->and(($this->read)($this->deployment)['spec'])->toEqual($this->deployment['spec'])
        ->and($revision->refresh()->undone_at)->not->toBeNull()
        ->and(($this->refused)(fn () => $editor->undo($revision)))->toBe(ErrorCode::Conflict);
    // The undo is an edit too.
    $editor->undo(KubernetesRevision::query()->latest('id')->first());
    expect(($this->read)($this->deployment)['spec']['template']['spec']['containers'][0]['image'])->toBe('web:2');
});

it('refuses an edit of what somebody changed since then', function () {
    $editor = ($this->editor)($this->deployment);
    $seen = $editor->open();
    ($this->put)('apps/v1', 'Deployment', ['spec' => ['replicas' => 5, 'template' => $this->template]]);
    expect(($this->refused)(fn () => $editor->review($seen->with(IMAGE, 'web:2'), $seen->version())))->toBe(ErrorCode::Conflict)
        ->and(($this->refused)(fn () => $editor->apply($seen->with(IMAGE, 'web:2'), $seen->version())))->toBe(ErrorCode::Conflict)
        ->and(KubernetesOperation::count())->toBe(0);
});

it('undoes only what the edit changed, and not what was changed after it', function () {
    ($this->change)($this->deployment, IMAGE, 'web:2');
    $live = ($this->read)($this->deployment);
    $live['spec']['replicas'] = 7;
    $this->fake->put($live);
    ($this->editor)($this->deployment)->undo(KubernetesRevision::sole());
    expect(($this->read)($this->deployment)['spec'])->toEqual(['replicas' => 7, 'template' => $this->template]);

    ($this->change)($this->deployment, IMAGE, 'web:3');
    $live = ($this->read)($this->deployment);
    $live['spec']['template']['spec']['containers'][0]['image'] = 'web:4';
    $this->fake->put($live);
    $revision = KubernetesRevision::query()->latest('id')->first();
    expect(fn () => ($this->editor)($this->deployment)->undo($revision))->toThrow(KubernetesException::class, 'spec.template.spec.containers.0.image was changed again after this edit');

    // Another container stands at this place now.
    $live['spec']['template']['spec']['containers'] = [['name' => 'other', 'image' => 'web:3']];
    $this->fake->put($live);
    expect(($this->refused)(fn () => ($this->editor)($this->deployment)->undo($revision)))->toBe(ErrorCode::Conflict)
        ->and($revision->refresh()->undone_at)->toBeNull();
});

it('undoes nothing of another object', function () {
    ($this->change)($this->deployment, IMAGE, 'web:2');
    $other = ($this->put)('apps/v1', 'Deployment', ['spec' => ['replicas' => 1, 'template' => $this->template]], 'other');
    ($this->sync)();
    expect(($this->refused)(fn () => ($this->editor)($other)->undo(KubernetesRevision::sole())))->toBe(ErrorCode::NotFound);
    $this->fake->remove(new ObjectRef('apps/v1', 'Deployment', 'web', 'shop'));
    ($this->put)('apps/v1', 'Deployment', ['spec' => ['replicas' => 2, 'template' => $this->template]]);
    expect(($this->refused)(fn () => ($this->editor)($this->deployment)->undo(KubernetesRevision::sole())))->toBe(ErrorCode::Conflict);
});

it('records an edit that the cluster refuses, and offers no undo for it', function () {
    $editor = ($this->editor)($this->deployment);
    $seen = $editor->open();
    $new = $seen->with(IMAGE, 'web:2');
    $this->gateway->refuseReplace = new KubernetesException(ErrorCode::Refused, 'A webhook says no.');
    $operation = $editor->apply($new, $seen->version());
    expect($operation->only('status', 'message'))->toBe(['status' => 'failed', 'message' => 'A webhook says no.'])
        ->and(AuditEvent::query()->where('event', 'kubernetes.object.edit')->sole()->level)->toBe('warning')
        ->and(($this->refused)(fn () => $editor->undo(KubernetesRevision::sole())))->toBe(ErrorCode::Conflict);
});

it('changes one value of a Secret, and no record shows any', function () {
    $secret = ($this->put)('v1', 'Secret', ['data' => ['user' => base64_encode('me'), 'password' => base64_encode('old-pass')]], 'login');
    ($this->sync)();
    $editor = ($this->editor)($secret);
    $seen = $editor->open();
    expect($seen->json())->not->toContain(base64_encode('old-pass'));
    $new = $seen->with(['stringData', 'password'], 'new-pass')->with(['data', 'password'], base64_encode('new-pass'))->with(['stringData'], null);
    $review = $editor->review($new, $seen->version());
    expect($review->changes[0]->lines())->toBe([['-', 'password: (hidden)'], ['+', "password: '(hidden, new)'"]]);
    $editor->apply($new, $seen->version());
    $revision = KubernetesRevision::sole();
    expect(($this->read)($secret)['data'])->toEqual(['user' => base64_encode('me'), 'password' => base64_encode('new-pass')])
        ->and(Manifest::fromJson($revision->before)->get(['data', 'password']))->toBe(base64_encode('old-pass'))
        ->and(Manifest::fromJson($revision->after)->get(['data', 'password']))->toBe(base64_encode('new-pass'));
    $stored = json_encode([DB::table('kubernetes_revisions')->get(), DB::table('kubernetes_operations')->get(), AuditEvent::query()->get(), $revision->toArray()]);
    foreach (['old-pass', 'new-pass', base64_encode('old-pass'), base64_encode('new-pass')] as $value) {
        expect($stored)->not->toContain($value);
    }
    $editor->undo($revision);
    expect(($this->read)($secret)['data'])->toEqual(['user' => base64_encode('me'), 'password' => base64_encode('old-pass')]);
});

it('keeps the latest revisions', function () {
    foreach (range(1, KubernetesRevision::KEPT + 3) as $replicas) {
        ($this->change)($this->deployment, ['spec', 'replicas'], $replicas + 2);
    }
    expect(KubernetesRevision::count())->toBe(KubernetesRevision::KEPT)->and(KubernetesOperation::count())->toBe(KubernetesRevision::KEPT + 3);
});

it('says nothing is different', function () {
    expect(fn () => ($this->change)($this->deployment, ['spec', 'replicas'], 2))->toThrow(KubernetesException::class, 'Nothing is different.');
});

describe('who owns it', function () {
    it('sends the edit to where it lasts', function (array $metadata, EditRoute $route, string $note) {
        $live = ($this->put)('apps/v1', 'Deployment', ['metadata' => $metadata, 'spec' => ['template' => $this->template]], 'owned');
        ($this->sync)();
        $target = ($this->editor)($live)->target();
        expect([$target->route, $target->object->name])->toBe([$route, 'owned'])->and($target->note())->toContain($note);
    })->with([
        'Helm' => [['annotations' => ['meta.helm.sh/release-name' => 'owned']], EditRoute::Helm, 'temporary: the next Helm upgrade replaces it'],
        'Argo CD' => [['annotations' => ['argocd.argoproj.io/tracking-id' => 'a:apps/Deployment:shop/owned']], EditRoute::Git, 'Argo CD deploys this from a repository.'],
        'Flux' => [['labels' => ['kustomize.toolkit.fluxcd.io/name' => 'apps']], EditRoute::Git, 'only lasts while Flux is paused'],
        'a tool' => [['labels' => ['app.kubernetes.io/managed-by' => 'terraform']], EditRoute::Direct, 'terraform says that it manages this.'],
    ]);

    it('edits the resource of an operator', function (string $apiVersion, string $kind, string $controller) {
        $this->fake->kind($apiVersion, strtolower($kind).'s', $kind);
        $resource = ($this->put)($apiVersion, $kind, ['spec' => ['instances' => 3]], 'db');
        $pod = ($this->child)($resource, 'v1', 'Pod', 'db-1');
        ($this->sync)();
        foreach ([$pod, $resource] as $live) {
            $target = ($this->editor)($live)->target();
            expect([$target->route, $target->object->kind])->toBe([EditRoute::Operator, $kind])->and($target->note())->toContain("$controller makes this");
        }
        $review = ($this->editor)($pod)->review(($seen = ($this->editor)($pod)->open())->with(['spec', 'instances'], 4), $seen->version());
        expect($review->warnings)->toBe(["$controller decides what it restarts for this change. Coolify cannot know it before."]);
    })->with([['postgresql.cnpg.io/v1', 'Cluster', 'CloudNativePG'], ['pingcap.com/v1alpha1', 'TidbCluster', 'TiDB Operator'], ['k8s.keycloak.org/v2alpha1', 'Keycloak', 'Keycloak Operator'], ['application.kubero.dev/v1alpha1', 'KuberoApp', 'Kubero']]);

    it('needs agreement to what the owner will replace', function () {
        $live = ($this->put)('apps/v1', 'Deployment', ['metadata' => ['annotations' => ['meta.helm.sh/release-name' => 'owned']], 'spec' => ['replicas' => 2, 'template' => $this->template]], 'owned');
        ($this->sync)();
        expect(fn () => ($this->change)($live, IMAGE, 'web:2', agree: false))->toThrow(KubernetesException::class, 'the next Helm upgrade replaces it')
            ->and(($this->read)($live)['spec']['template']['spec']['containers'][0]['image'])->toBe('web:1')
            ->and(($this->change)($live, IMAGE, 'web:2')->options['agreed'][0])->toContain('temporary');
    });

    it('does not edit what Coolify deploys, what the cluster needs, or what has an unknown parent', function () {
        $mine = ($this->put)('apps/v1', 'Deployment', ['metadata' => ['labels' => ['app.kubernetes.io/managed-by' => 'coolify', 'coolify.io/workload' => 'x']], 'spec' => ['template' => $this->template]], 'mine');
        $system = $this->fake->put(['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'metadata' => ['name' => 'dns', 'namespace' => 'kube-system'], 'spec' => ['template' => $this->template]]);
        $orphan = ($this->child)(['apiVersion' => 'example.com/v1', 'kind' => 'Thing', 'metadata' => ['name' => 'x', 'uid' => 'gone']], 'v1', 'Pod', 'orphan');
        ($this->sync)();
        expect(fn () => ($this->editor)($mine))->toThrow(KubernetesException::class, 'Change it in its application.')
            ->and(($this->refused)(fn () => ($this->editor)($system)))->toBe(ErrorCode::Forbidden)
            ->and(fn () => ($this->editor)($orphan))->toThrow(KubernetesException::class, 'belongs to something');
    });

    it('knows a static pod, for an admin of the cluster', function () {
        $node = ($this->read)(['apiVersion' => 'v1', 'kind' => 'Node', 'metadata' => ['name' => 'a']]);
        $pod = ($this->child)($node, 'v1', 'Pod', 'static-a', ['metadata' => ['annotations' => ['kubernetes.io/config.mirror' => 'x']]]);
        ($this->sync)();
        expect(($this->editor)($pod)->target()->route)->toBe(EditRoute::StaticPod)
            ->and(($this->refused)(fn () => ($this->editor)($pod, AccessWorld::user($this->cluster->team, 'member'))))->toBe(ErrorCode::Forbidden)
            ->and(($this->refused)(fn () => ($this->editor)($pod, ...($this->guest)())))->toBe(ErrorCode::Forbidden)
            ->and(($this->refused)(fn () => ($this->editor)($pod)->open()))->toBe(ErrorCode::Refused);
    });

    it('never changes who owns an object', function (array $path, mixed $value) {
        expect(($this->refused)(fn () => ($this->change)($this->deployment, $path, $value)))->toBe(ErrorCode::Forbidden)
            ->and(KubernetesOperation::count())->toBe(0);
    })->with([
        [['metadata', 'labels', 'app.kubernetes.io/managed-by'], 'Helm'], [['metadata', 'labels', 'coolify.io/workload'], 'x'], [['metadata', 'annotations', 'meta.helm.sh/release-name'], 'x'],
        [['metadata', 'annotations', 'argocd.argoproj.io/tracking-id'], 'x'], [['metadata', 'annotations', 'objectset.rio.cattle.io/id'], 'x'],
        [['metadata', 'ownerReferences'], [['apiVersion' => 'v1', 'kind' => 'Pod', 'name' => 'x', 'uid' => 'x']]],
    ]);
});

describe('what it disturbs', function () {
    it('warns, and does nothing without agreement to exactly that', function (string $kind, array $spec, array $path, mixed $value, string $warning) {
        $live = ($this->put)('apps/v1', $kind, ['spec' => array_replace_recursive(['template' => $this->template], $spec)], 'one');
        ($this->sync)();
        $editor = ($this->editor)($live);
        $seen = $editor->open();
        $new = $seen->with($path, $value);
        $review = $editor->review($new, $seen->version());
        expect(implode(' ', $review->warnings))->toContain($warning)->and($review->summary)->toBe('')
            ->and(($this->refused)(fn () => $editor->apply($new, $seen->version())))->toBe(ErrorCode::Refused)
            ->and(($this->refused)(fn () => $editor->apply($new, $seen->version(), hash('sha256', '["other"]'))))->toBe(ErrorCode::Refused)
            ->and($editor->apply($new, $seen->version(), $review->consent())->options['agreed'])->toBe($review->warnings);
    })->with([
        'stopped' => ['Deployment', ['replicas' => 2], ['spec', 'replicas'], 0, 'All pods stop'],
        'recreated' => ['Deployment', ['replicas' => 2, 'strategy' => ['type' => 'Recreate']], IMAGE, 'x:2', 'All pods stop before'],
        'all unavailable' => ['Deployment', ['replicas' => 2, 'strategy' => ['rollingUpdate' => ['maxUnavailable' => '100%']]], IMAGE, 'x:2', 'no pod is available'],
        'one and no surge' => ['Deployment', ['replicas' => 1, 'strategy' => ['rollingUpdate' => ['maxUnavailable' => 1, 'maxSurge' => 0]]], IMAGE, 'x:2', 'no pod is available'],
        'scaled in the same edit' => ['Deployment', ['replicas' => 4, 'strategy' => ['rollingUpdate' => ['maxUnavailable' => 2]]], ['spec'], (object) ['replicas' => 2, 'strategy' => (object) ['rollingUpdate' => (object) ['maxUnavailable' => 2]], 'template' => (object) ['spec' => (object) ['containers' => []]]], 'no pod is available'],
        'no readiness' => ['Deployment', ['replicas' => 2], ['spec', 'template', 'spec', 'containers', 0, 'readinessProbe'], null, 'has no readiness check'],
        'one of a set' => ['StatefulSet', ['replicas' => 1], IMAGE, 'x:2', 'it has only one'],
        'daemon' => ['DaemonSet', [], IMAGE, 'x:2', 'stops the pod of a server'],
        'no capacity' => ['Deployment', ['replicas' => 2], ['spec', 'template', 'spec', 'containers', 0, 'resources', 'requests', 'cpu'], '5', 'No server has enough'],
        'wrong servers' => ['Deployment', ['replicas' => 2], ['spec', 'template', 'spec', 'nodeSelector'], (object) ['disk' => 'ssd'], 'No server has enough'],
    ]);

    it('says when nothing is disturbed', function (string $apiVersion, string $kind, array $spec, array $path, mixed $value, string $summary) {
        $live = ($this->put)($apiVersion, $kind, ['spec' => array_replace_recursive($kind === 'CronJob' ? [] : ['template' => $this->template], $spec)], 'one');
        ($this->sync)();
        $seen = ($this->editor)($live)->open();
        $review = ($this->editor)($live)->review($seen->with($path, $value), $seen->version());
        expect($review->warnings)->toBe([])->and($review->summary)->toBe($summary);
    })->with([
        ['apps/v1', 'Deployment', ['replicas' => 1], IMAGE, 'x:2', 'Zero downtime ready: 1 replica, readiness check and enough spare capacity.'],
        ['apps/v1', 'Deployment', ['replicas' => 2], ['spec', 'replicas'], 3, 'Zero downtime ready: 3 replicas instead of 2. The running pods stay.'],
        ['apps/v1', 'Deployment', ['replicas' => 2], ['spec', 'replicas'], 1, '1 replica instead of 2. The others stop after their shutdown time.'],
        ['apps/v1', 'Deployment', ['replicas' => 2], ['metadata', 'labels', 'tier'], 'x', 'This does not restart a pod.'],
        ['apps/v1', 'Deployment', ['replicas' => 0], IMAGE, 'x:2', 'Nothing runs now.'],
        ['apps/v1', 'StatefulSet', ['replicas' => 2], IMAGE, 'x:2', 'Zero downtime ready: 2 replicas and readiness check.'],
        ['apps/v1', 'StatefulSet', ['replicas' => 1, 'updateStrategy' => ['type' => 'OnDelete']], IMAGE, 'x:2', 'The running pods stay. Each one uses this after it was deleted.'],
        ['apps/v1', 'DaemonSet', ['updateStrategy' => ['rollingUpdate' => ['maxSurge' => 1]]], IMAGE, 'x:2', 'Zero downtime ready: surge and readiness check.'],
        ['batch/v1', 'CronJob', ['schedule' => '* * * * *'], ['spec', 'jobTemplate', 'spec', 'template', 'spec', 'terminationGracePeriodSeconds'], 5, 'The next run uses this. A running job goes on.'],
    ]);

    it('counts what the other pods take, and the taints', function () {
        ($this->put_node)('1');
        $this->fake->pod('shop', 'big', spec: ['nodeName' => 'a', 'containers' => [['name' => 'main', 'image' => 'x', 'resources' => ['requests' => ['cpu' => '600m']]]]]);
        ($this->sync)();
        $review = fn () => ($this->editor)($this->deployment)->review(($seen = ($this->editor)($this->deployment)->open())->with(IMAGE, 'x:2'), $seen->version())->warnings;
        expect($review())->toBe(['No server has enough spare capacity for one more pod, so the new one may wait.']);
        $this->fake->remove(new ObjectRef('v1', 'Pod', 'big', 'shop'));
        ($this->sync)();
        expect($review())->toBe([]);
        $node = ($this->read)(['apiVersion' => 'v1', 'kind' => 'Node', 'metadata' => ['name' => 'a']]);
        $this->fake->change(ObjectRef::of($node), fn (array $node): array => array_replace_recursive($node, ['spec' => ['taints' => [['key' => 'only', 'value' => 'db', 'effect' => 'NoSchedule']]]]));
        ($this->sync)();
        expect($review())->toHaveCount(1);
        $this->deployment['spec']['template']['spec']['tolerations'] = [['key' => 'only', 'operator' => 'Exists']];
        $this->fake->put($this->deployment);
        expect($review())->toBe([]);
    });
});

describe('other teams', function () {
    it('are refused everywhere without a grant to change', function () {
        $stranger = AccessWorld::user($other = Team::factory()->create());
        expect(($this->refused)(fn () => ($this->editor)($this->deployment, $stranger, $other->id)))->toBe(ErrorCode::NotFound)
            ->and(($this->refused)(fn () => ($this->editor)($this->deployment, ...($this->guest)(['logs']))))->toBe(ErrorCode::Forbidden)
            ->and(($this->refused)(fn () => ($this->editor)($this->deployment, AccessWorld::user($this->cluster->team, 'member', [['scope' => 'team', 'levels' => ['read']]]))))->toBe(ErrorCode::Forbidden);
        $this->cluster->namespaces()->where('name', 'shop')->update(['is_writable' => false]);
        expect(($this->refused)(fn () => ($this->editor)($this->deployment)))->toBe(ErrorCode::Forbidden);
    });

    it('edit what stays in the namespace', function () {
        $editor = ($this->editor)($this->deployment, ...($this->guest)());
        $seen = $editor->open();
        expect($editor->apply($seen->with(IMAGE, 'web:2'), $seen->version())->status)->toBe('finished');
    });

    it('never reach out of the namespace through a pod', function (array $path, mixed $value) {
        [$user, $team] = ($this->guest)();
        $editor = ($this->editor)($this->deployment, $user, $team);
        $seen = $editor->open();
        $new = $seen->with(['spec', 'template', 'spec', ...$path], $value);
        expect(($this->refused)(fn () => $editor->review($new, $seen->version())))->toBe(ErrorCode::Forbidden)
            ->and(($this->refused)(fn () => $editor->apply($new, $seen->version())))->toBe(ErrorCode::Forbidden);
        // The team of the cluster may, after it agreed.
        $own = ($this->editor)($this->deployment);
        $review = $own->review($new, $seen->version());
        expect($review->warnings)->not->toBeEmpty()->and(($this->refused)(fn () => $own->apply($new, $seen->version())))->toBe(ErrorCode::Refused)
            ->and($own->apply($new, $seen->version(), $review->consent())->status)->toBe('finished');
        // What is there already does not stop the guest from another edit.
        $seen = $editor->open();
        $change = $seen->with(['spec', 'template', 'spec', 'terminationGracePeriodSeconds'], 45);
        expect($editor->apply($change, $seen->version(), $editor->review($change, $seen->version())->consent())->status)->toBe('finished');
    })->with([
        'host network' => [['hostNetwork'], true], 'host PID' => [['hostPID'], true], 'host IPC' => [['hostIPC'], true],
        'host path' => [['volumes'], [(object) ['name' => 'x', 'hostPath' => (object) ['path' => '/']]]],
        'NFS' => [['volumes'], [(object) ['name' => 'x', 'nfs' => (object) ['server' => '10.0.0.1', 'path' => '/']]]],
        'CSI' => [['volumes'], [(object) ['name' => 'x', 'csi' => (object) ['driver' => 'host.csi']]]],
        'token' => [['volumes'], [(object) ['name' => 'x', 'projected' => (object) ['sources' => [(object) ['serviceAccountToken' => (object) ['path' => 'a']]]]]]],
        'account' => [['serviceAccountName'], 'admin'], 'node' => [['nodeName'], 'a'], 'runtime' => [['runtimeClassName'], 'weak'], 'priority' => [['priorityClassName'], 'system-node-critical'],
        'sysctl' => [['securityContext'], (object) ['sysctls' => [(object) ['name' => 'kernel.msgmax', 'value' => '1']]]],
        'seccomp' => [['securityContext'], (object) ['seccompProfile' => (object) ['type' => 'Unconfined']]],
        'SELinux' => [['securityContext'], (object) ['seLinuxOptions' => (object) ['type' => 'spc_t']]],
        'host process' => [['securityContext'], (object) ['windowsOptions' => (object) ['hostProcess' => true]]],
        'privileged' => [['containers', 0, 'securityContext'], (object) ['privileged' => true]],
        'capability' => [['containers', 0, 'securityContext'], (object) ['capabilities' => (object) ['add' => ['SYS_ADMIN']]]],
        'proc' => [['containers', 0, 'securityContext'], (object) ['procMount' => 'Unmasked']],
        'AppArmor' => [['containers', 0, 'securityContext'], (object) ['appArmorProfile' => (object) ['type' => 'Unconfined']]],
        'host port' => [['containers', 0, 'ports'], [(object) ['containerPort' => 80, 'hostPort' => 80]]],
        'probe of another host' => [['containers', 0, 'livenessProbe'], (object) ['httpGet' => (object) ['host' => '169.254.169.254', 'port' => 80]]],
        'hook to another host' => [['containers', 0, 'lifecycle'], (object) ['preStop' => (object) ['httpGet' => (object) ['host' => '10.0.0.1', 'port' => 80]]]],
        'init container' => [['initContainers'], [(object) ['name' => 'i', 'image' => 'x', 'securityContext' => (object) ['privileged' => true]]]],
    ]);

    it('edit only the kinds that stay in the namespace', function (string $apiVersion, string $kind, array $more) {
        $this->fake->kind('rbac.authorization.k8s.io/v1', 'rolebindings', 'RoleBinding');
        $this->fake->kind('postgresql.cnpg.io/v1', 'clusters', 'Cluster');
        $live = ($this->put)($apiVersion, $kind, $more, 'x');
        ($this->sync)();
        expect(($this->refused)(fn () => ($this->editor)($live, ...($this->guest)())->open()))->toBe(ErrorCode::Forbidden)
            ->and(($this->editor)($live)->open()->object->kind)->toBe($kind);
    })->with([['v1', 'Service', ['spec' => []]], ['rbac.authorization.k8s.io/v1', 'RoleBinding', []], ['postgresql.cnpg.io/v1', 'Cluster', []], ['v1', 'Secret', ['type' => 'kubernetes.io/service-account-token', 'data' => ['token' => 'eA==']]]]);

    it('cannot undo into what they may not do', function () {
        $host = ['spec', 'template', 'spec', 'hostNetwork'];
        $this->deployment['spec']['template']['spec']['hostNetwork'] = true;
        $this->fake->put($this->deployment);
        ($this->change)($this->deployment, $host, null);
        $editor = ($this->editor)($this->deployment, ...($this->guest)());
        expect(($this->refused)(fn () => $editor->undo(KubernetesRevision::sole())))->toBe(ErrorCode::Forbidden);
    });
});

it('does nothing in a namespace that is another one now', function () {
    $editor = ($this->editor)($this->deployment);
    $seen = $editor->open();
    $this->cluster->namespaces()->where('name', 'shop')->update(['uid' => 'before']);
    expect(($this->refused)(fn () => $editor->apply($seen->with(IMAGE, 'x:2'), $seen->version())))->toBe(ErrorCode::Conflict);
});
