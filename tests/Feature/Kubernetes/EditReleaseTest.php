<?php

use App\Actions\Kubernetes\EditRelease;
use App\Actions\Kubernetes\ReconcileKubernetesInventory;
use App\Jobs\Kubernetes\ChangeKubernetesReleaseJob;
use App\Models\AuditEvent;
use App\Models\InstanceSettings;
use App\Models\KubernetesCluster;
use App\Models\KubernetesOperation;
use App\Models\KubernetesRevision;
use App\Models\Team;
use App\Services\Kubernetes\Data\Credential;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\Helm\ObjectChange;
use App\Services\Kubernetes\Helm\Release;
use App\Services\Kubernetes\Helm\ReleaseObject;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Kubernetes\AccessWorld;
use Tests\Support\Kubernetes\FakeKubernetesGateway;

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake();
    InstanceSettings::forceCreate(['id' => 0, 'is_kubernetes_enabled' => true]);
    app()->instance(KubernetesGateway::class, $this->gateway = new FakeKubernetesGateway);
    $this->fake = $this->gateway->add();
    $this->cluster = KubernetesCluster::factory()->for(Team::factory())->make(['name' => 'prod']);
    $this->cluster->setCredential(new Credential($this->fake->endpoint, token: $this->fake->token))->save();
    foreach (['shop', 'other'] as $name) {
        $this->fake->put(['apiVersion' => 'v1', 'kind' => 'Namespace', 'metadata' => ['name' => $name]]);
    }
    $this->notes = ['meta.helm.sh/release-name' => 'web', 'meta.helm.sh/release-namespace' => 'shop'];
    $this->put = fn (string $apiVersion, string $kind, string $name, array $more = [], string $namespace = 'shop') => $this->fake->put(array_replace_recursive([
        'apiVersion' => $apiVersion, 'kind' => $kind, 'metadata' => ['name' => $name, 'namespace' => $namespace, 'labels' => ['app.kubernetes.io/managed-by' => 'Helm'], 'annotations' => $this->notes],
    ], $more), 'helm');
    $this->made = fn (string $apiVersion, string $kind, string $name, array $more = [], ?string $namespace = 'shop', bool $hook = false): ReleaseObject => ReleaseObject::of(json_decode(json_encode([
        'api_version' => $apiVersion, 'kind' => $kind, 'name' => $name, 'namespace' => $namespace, 'outside' => $namespace !== 'shop', 'hook' => $hook,
        'manifest' => array_replace_recursive(['apiVersion' => $apiVersion, 'kind' => $kind, 'metadata' => ['name' => $name] + ($namespace === null ? [] : ['namespace' => $namespace])], $more),
    ])));
    $this->spec = fn (int $replicas, string $image = 'web:1') => ['spec' => ['replicas' => $replicas, 'template' => ['metadata' => ['labels' => ['app' => 'web']], 'spec' => ['containers' => [['name' => 'main', 'image' => $image]]]]]];
    $this->fake->kind('rbac.authorization.k8s.io/v1', 'roles', 'Role');
    $this->live = ($this->put)('apps/v1', 'Deployment', 'web', ($this->spec)(1));
    /** What the chart makes besides the Deployment. */
    $this->more = fn (stdClass $values): array => [];
    $this->gateway->chart = fn (stdClass $values): array => [
        ($this->made)('apps/v1', 'Deployment', 'web', ($this->spec)($values->replicas ?? 1, $values->image ?? 'web:1')), ...($this->more)($values),
    ];
    $this->install = function (array $values = [], bool $complete = true, string $status = 'deployed', bool $serverSide = true): void {
        $values = (object) $values;
        $this->gateway->releases['shop/web'] = [new Release(1, $status, 'web', '1.2.3', $complete, $values, (object) ['replicas' => 1], null, ($this->gateway->chart)($values), $serverSide, [['revision' => 1, 'status' => $status]])];
    };
    ($this->install)();
    $this->sync = function (): void {
        ReconcileKubernetesInventory::run($this->cluster);
        $this->cluster->refresh();
    };
    ($this->sync)();
    AccessWorld::open($this->cluster);
    $this->user = AccessWorld::user($this->cluster->team);
    $this->object = fn (?array $live = null) => $this->cluster->objects()->where('uid', ($live ?? $this->live)['metadata']['uid'])->firstOrFail();
    $this->editor = fn ($user = null, ?int $team = null, ?array $live = null) => EditRelease::for($user ?? $this->user, $team ?? $this->cluster->team_id, ($this->object)($live));
    $this->review = fn (string $values, int $revision = 1, ?string $chart = null) => ($this->editor)()->review($values, $revision, $chart);
    $this->does = fn (string $values) => array_map(fn (ObjectChange $one): string => "$one->does $one->label", ($this->review)($values)->changes);
    $this->run = fn () => Queue::pushed(ChangeKubernetesReleaseJob::class)->last()->handle($this->gateway);
    $this->change = function (string $values): KubernetesOperation {
        $revision = ($this->editor)()->release()->revision;
        $operation = ($this->editor)()->apply($values, $revision, ($this->review)($values, $revision)->consent());
        ($this->run)();

        return $operation->refresh();
    };
    $this->why = function (Closure $try): ?array {
        try {
            $try();
        } catch (KubernetesException $exception) {
            return [$exception->reason, $exception->getMessage()];
        }

        return null;
    };
    $this->code = fn (Closure $try): ?ErrorCode => ($this->why)($try)[0] ?? null;
});

it('changes the values of a release with a record, and takes it back', function () {
    $review = ($this->review)("replicas: 3 # more\n");
    expect($review->changes)->toHaveCount(2)
        ->and($review->changes[0]->does)->toBe('values')->and($review->changes[0]->changes[0]->name())->toBe('values.replicas')
        ->and($review->changes[1]->label)->toBe('Deployment web')->and($review->changes[1]->changes[0]->name())->toBe('spec.replicas')
        ->and($review->wide)->toBeFalse()->and($review->force)->toBeFalse()
        ->and($this->gateway->releases['shop/web'])->toHaveCount(1)->and(KubernetesOperation::count())->toBe(0);

    $operation = ($this->editor)()->apply("replicas: 3 # more\n", 1, $review->consent());
    expect($operation->only('action', 'status', 'object_uid', 'user_id', 'team_id'))->toBe(['action' => 'upgrade', 'status' => 'running', 'object_uid' => $this->live['metadata']['uid'], 'user_id' => $this->user->id, 'team_id' => $this->cluster->team_id])
        ->and($this->gateway->releases['shop/web'])->toHaveCount(1);
    $job = Queue::pushed(ChangeKubernetesReleaseJob::class)->sole();
    expect($job)->toBeInstanceOf(ShouldBeEncrypted::class)->and($job->tries)->toBe(1)->and($job->queue)->toBe('high')->and($job->timeout)->toBeGreaterThan(690);
    ($this->run)();
    expect($operation->refresh()->status)->toBe('finished')->and(array_last($this->gateway->releases['shop/web'])->values->replicas)->toBe(3)
        ->and($this->gateway->sent)->toContain(['upgradeRelease', 'shop/web', "replicas: 3 # more\n", null, false, false]);
    $edit = ($this->editor)()->edits()->sole();
    expect(json_decode($edit->after)->revision)->toBe(2)->and($edit->paths)->toBe(['values.replicas']);
    $audit = AuditEvent::query()->where('event', 'kubernetes.object.upgrade')->sole();
    expect($audit->team_id)->toBe($this->cluster->team_id);

    // As Helm does.
    $this->fake->change(new ObjectRef('apps/v1', 'Deployment', 'web', 'shop'), fn (array $live): array => array_replace_recursive($live, ['spec' => ['replicas' => 3]]));
    $undo = ($this->editor)()->reviewUndo($edit);
    expect($undo->changes[0]->changes[0]->lines())->toBe([['-', 'replicas: 3']]);
    $back = ($this->editor)()->undo($edit, $undo->consent());
    expect($edit->refresh()->undone_at)->toBeNull();
    ($this->run)();
    expect($back->refresh()->only('action', 'status'))->toBe(['action' => 'rollback', 'status' => 'finished'])
        ->and($edit->refresh()->undone_at)->not->toBeNull()->and((array) array_last($this->gateway->releases['shop/web'])->values)->toBe([])
        ->and($this->gateway->sent)->toContain(['rollbackRelease', 'shop/web', 1, false, false])
        ->and(($this->code)(fn () => ($this->editor)()->undo($edit, $undo->consent())))->toBe(ErrorCode::Conflict);
});

it('does not undo an edit when the release changed after it', function () {
    ($this->change)('replicas: 2');
    $edit = ($this->editor)()->edits()->sole();
    ($this->change)('replicas: 3');
    expect(($this->code)(fn () => ($this->editor)()->reviewUndo($edit)))->toBe(ErrorCode::Conflict);
    $running = ($this->editor)()->apply('replicas: 4', 3, ($this->review)('replicas: 4', 3)->consent());
    $edit = KubernetesRevision::query()->where('kubernetes_operation_id', $running->id)->sole();
    expect(($this->code)(fn () => ($this->editor)()->undo($edit)))->toBe(ErrorCode::Conflict);
});

it('does not undo the edit of another release', function () {
    ($this->change)('replicas: 2');
    $edit = ($this->editor)()->edits()->sole();
    $edit->update(['object_uid' => 'shop/else']);
    expect(($this->code)(fn () => ($this->editor)()->undo($edit)))->toBe(ErrorCode::NotFound);
});

it('refuses an edit of a release that changed since, or that Helm is at work on', function () {
    ($this->change)('replicas: 2');
    expect(($this->code)(fn () => ($this->review)('replicas: 3', 1)))->toBe(ErrorCode::Conflict);
    ($this->install)(status: 'pending-upgrade');
    expect(($this->why)(fn () => ($this->review)('replicas: 3')))->toBe([ErrorCode::Conflict, 'Helm is at work on this release.']);
});

it('changes nothing when nothing is different', function () {
    ($this->install)(['replicas' => 2]);
    ($this->fake)->change(new ObjectRef('apps/v1', 'Deployment', 'web', 'shop'), fn (array $live): array => array_replace_recursive($live, ['spec' => ['replicas' => 2]]));
    expect(($this->code)(fn () => ($this->editor)()->apply("# only a word\nreplicas: 2", 1)))->toBe(ErrorCode::Invalid)
        ->and(KubernetesOperation::count())->toBe(0);
    // It is kept for the next upgrade, even when no object differs today.
    expect(($this->does)("replicas: 2\nlater: yes"))->toBe(['values Values']);
});

it('says what it adds and removes', function () {
    $this->more = fn (stdClass $values): array => ($values->cache ?? false) ? [($this->made)('v1', 'ConfigMap', 'cache', ['data' => ['a' => 'b']])] : [($this->made)('v1', 'PersistentVolumeClaim', 'old'), ($this->made)('v1', 'ConfigMap', 'kept', ['metadata' => ['annotations' => ['helm.sh/resource-policy' => 'keep']]])];
    foreach (['PersistentVolumeClaim' => 'old', 'ConfigMap' => 'kept'] as $kind => $name) {
        ($this->put)('v1', $kind, $name, $kind === 'ConfigMap' ? ['metadata' => ['annotations' => ['helm.sh/resource-policy' => 'keep']]] : []);
    }
    ($this->sync)();
    ($this->install)();
    expect(($this->does)('cache: true'))->toBe(['values Values', 'added ConfigMap cache', 'removed PersistentVolumeClaim old', 'removed ConfigMap kept']);
    $review = ($this->review)('cache: true');
    expect($review->warnings)->toBe(['PersistentVolumeClaim old is deleted, and its data with it.', 'ConfigMap kept stays in the cluster, but the release does not manage it any more.'])
        ->and(($this->code)(fn () => ($this->editor)()->apply('cache: true', 1)))->toBe(ErrorCode::Refused)
        ->and(($this->code)(fn () => ($this->editor)()->apply('cache: true', 1, hash('sha256', '[]'))))->toBe(ErrorCode::Refused);
    Queue::assertNotPushed(ChangeKubernetesReleaseJob::class);
});

it('warns about permissions, hooks and what a pod may newly reach', function () {
    $this->more = fn (stdClass $values): array => [
        ($this->made)('rbac.authorization.k8s.io/v1', 'Role', 'reader', ['rules' => [['verbs' => [($values->all ?? false) ? '*' : 'get'], 'resources' => ['pods'], 'apiGroups' => ['']]]]),
        ($this->made)('batch/v1', 'Job', 'migrate', ['metadata' => ['annotations' => ['helm.sh/hook' => 'pre-install, pre-upgrade']]], hook: true),
        ($this->made)('v1', 'Pod', 'test', ['metadata' => ['annotations' => ['helm.sh/hook' => 'test']]], hook: true),
        ...($values->all ?? false) ? [($this->made)('apps/v1', 'DaemonSet', 'agent', ['spec' => ['template' => ['spec' => ['hostNetwork' => true, 'containers' => [['name' => 'a', 'image' => 'a:1']]]]]])] : [],
    ];
    ($this->put)('rbac.authorization.k8s.io/v1', 'Role', 'reader', ['rules' => [['verbs' => ['get'], 'resources' => ['pods'], 'apiGroups' => ['']]]]);
    ($this->install)();
    $warnings = implode("\n", ($this->review)('all: true')->warnings);
    expect($warnings)->toContain('Role reader: it decides what others may do in the cluster.', 'Job migrate runs around this change.', 'DaemonSet agent: ')
        ->not->toContain('Pod test')
        ->and(implode("\n", ($this->review)('replicas: 2')->warnings))->not->toContain('Role reader', 'DaemonSet');
});

it('warns about what somebody changed directly, and only then takes it back', function () {
    $this->more = fn (stdClass $values): array => [($this->made)('v1', 'ConfigMap', 'gone'), ($this->made)('v1', 'Secret', 'login', ['data' => ['a' => 'b']])];
    ($this->install)();
    $this->fake->change(new ObjectRef('apps/v1', 'Deployment', 'web', 'shop'), fn (array $live): array => array_replace_recursive($live, ['spec' => ['replicas' => 5]]));
    $review = ($this->review)('image: web:2');
    expect($review->warnings)->toContain('Deployment web was changed directly in the cluster (spec.replicas). The upgrade replaces this.', 'ConfigMap gone is not in the cluster any more. The upgrade may make it again.')
        ->and($review->force)->toBeTrue()->and(implode($review->warnings))->not->toContain('Secret');
    ($this->install)(serverSide: false);
    expect(($this->review)('image: web:2')->force)->toBeFalse();
    ($this->install)();
    ($this->change)('image: web:2');
    expect($this->gateway->sent)->toContain(['upgradeRelease', 'shop/web', 'image: web:2', null, true, false]);
});

it('hides the values of a Secret, and still sees that one changes', function () {
    $this->more = fn (stdClass $values): array => [($this->made)('v1', 'Secret', 'login', ['data' => ['password' => base64_encode($values->password ?? 'old')]])];
    ($this->install)();
    $review = ($this->review)('password: new');
    expect(array_map(fn (ObjectChange $one) => $one->label, $review->changes))->toBe(['Values', 'Secret login'])
        ->and(json_encode($review->changes[1]->changes[0]->lines()))->not->toContain(base64_encode('old'), base64_encode('new'));
    ($this->change)('password: new');
    $said = json_encode([KubernetesOperation::all(), KubernetesRevision::all(), AuditEvent::all(), KubernetesRevision::all()->map(fn ($one) => [$one->before, $one->after])]);
    expect($said)->not->toContain('new"', base64_encode('new'));
});

it('asks for the package of a chart that the cluster does not hold whole', function () {
    ($this->install)(complete: false);
    expect(($this->code)(fn () => ($this->review)('replicas: 2')))->toBe(ErrorCode::Invalid)
        ->and(($this->review)('replicas: 2', 1, 'package')->changes)->toHaveCount(2);
    ($this->editor)()->apply('replicas: 2', 1, ($this->review)('replicas: 2', 1, 'package')->consent(), 'package');
    ($this->run)();
    expect(array_last($this->gateway->sent))->toBe(['upgradeRelease', 'shop/web', 'replicas: 2', 'package', false, false]);
});

it('lets only an admin reach past the namespace of the release, and only with consent', function () {
    $this->more = fn (stdClass $values): array => [($this->made)('rbac.authorization.k8s.io/v1', 'ClusterRole', 'web', [], null)];
    ($this->install)();
    $review = ($this->review)('replicas: 2');
    expect($review->wide)->toBeTrue()->and($review->warnings)->toContain('ClusterRole web is not in the namespace shop. The release reaches it too.');
    ($this->change)('replicas: 2');
    expect(array_last($this->gateway->sent))->toBe(['upgradeRelease', 'shop/web', 'replicas: 2', null, false, true]);
    $member = AccessWorld::user($this->cluster->team, 'member');
    expect(($this->code)(fn () => ($this->editor)($member)->review('replicas: 3', 2)))->toBe(ErrorCode::Forbidden);
});

it('refuses a chart that reaches a namespace without changes', function () {
    $this->more = fn (stdClass $values): array => ($values->far ?? false) ? [($this->made)('v1', 'ConfigMap', 'far', [], 'other')] : [];
    expect(($this->why)(fn () => ($this->review)('far: true')))->toBe([ErrorCode::Forbidden, 'The release also has ConfigMap far in other. Changes are off in the namespace other.']);
    AccessWorld::open($this->cluster, 'other');
    expect(($this->does)('far: true'))->toBe(['values Values', 'added ConfigMap far in other']);
});

it('refuses a release that has what Coolify deploys, or says so', function () {
    $this->more = fn (stdClass $values): array => ($values->more ?? false) ? [($this->made)('v1', 'ConfigMap', 'mine', ['metadata' => ['labels' => ['coolify.io/applicationId' => '1']]])] : [];
    expect(($this->code)(fn () => ($this->review)('more: true')))->toBe(ErrorCode::Forbidden);
    $this->more = fn (stdClass $values): array => ($values->more ?? false) ? [($this->made)('apps/v1', 'Deployment', 'theirs', [], 'other')] : [];
    AccessWorld::open($this->cluster, 'other');
    AccessWorld::object($this->cluster, 'other', ['api_version' => 'apps/v1', 'plural' => 'deployments', 'kind' => 'Deployment', 'name' => 'theirs', 'ownership' => 'managed']);
    expect(($this->why)(fn () => ($this->review)('more: true')))->toBe([ErrorCode::Forbidden, 'The release also has Deployment theirs in other. Coolify deploys this. Change it in its application.']);
});

it('refuses who may not change it', function () {
    $team = Team::factory()->create();
    $stranger = AccessWorld::user($team);
    expect(($this->code)(fn () => ($this->editor)($stranger, $team->id)))->toBe(ErrorCode::NotFound);
    $this->cluster->namespaces()->where('name', 'shop')->sole()->grants()->create(['team_id' => $team->id, 'abilities' => ['write']]);
    expect(($this->code)(fn () => ($this->editor)($stranger, $team->id)))->toBe(ErrorCode::Forbidden);
    $reader = AccessWorld::user($this->cluster->team, 'member', [['scope' => 'team', 'levels' => ['read']]]);
    expect(($this->code)(fn () => ($this->editor)($reader)))->toBe(ErrorCode::Forbidden);
    $this->cluster->namespaces()->where('name', 'shop')->update(['is_writable' => false]);
    expect(($this->code)(fn () => ($this->editor)()))->not->toBeNull();
});

it('refuses what is not of Helm, or of a release in another namespace', function () {
    $plain = $this->fake->put(['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'metadata' => ['name' => 'plain', 'namespace' => 'shop']] + ($this->spec)(1));
    $far = ($this->put)('apps/v1', 'Deployment', 'far', ['metadata' => ['annotations' => ['meta.helm.sh/release-namespace' => 'other']]] + ($this->spec)(1));
    $template = $this->fake->put(['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'metadata' => ['name' => 'template', 'namespace' => 'shop', 'labels' => ['app.kubernetes.io/managed-by' => 'Helm']]] + ($this->spec)(1));
    ($this->sync)();
    expect(($this->code)(fn () => ($this->editor)(live: $plain)))->toBe(ErrorCode::Refused)
        ->and(($this->why)(fn () => ($this->editor)(live: $far)))->toBe([ErrorCode::Refused, 'Its release is in the namespace other. Open an object of that namespace.'])
        ->and(($this->code)(fn () => ($this->editor)(live: $template)))->toBe(ErrorCode::Conflict);
});

it('sends the person to the HelmChart that would put its values back', function () {
    $this->fake->kind('helm.cattle.io/v1', 'helmcharts', 'HelmChart');
    $this->fake->put(['apiVersion' => 'helm.cattle.io/v1', 'kind' => 'HelmChart', 'metadata' => ['name' => 'web', 'namespace' => 'other'], 'spec' => ['targetNamespace' => 'elsewhere']]);
    ($this->sync)();
    expect(($this->code)(fn () => ($this->editor)()))->toBeNull();
    $this->fake->change(new ObjectRef('helm.cattle.io/v1', 'HelmChart', 'web', 'other'), fn (array $live): array => ['spec' => ['targetNamespace' => 'shop']] + $live);
    expect(($this->why)(fn () => ($this->editor)())[1])->toContain('The HelmChart web in other makes this release');
});

it('keeps what a failed upgrade says, and it can not be undone', function () {
    $this->gateway->refuseRelease = new KubernetesException(ErrorCode::Refused, 'The pods did not get ready.');
    $operation = ($this->change)('replicas: 2');
    expect($operation->only('status', 'message'))->toBe(['status' => 'failed', 'message' => 'The pods did not get ready.'])
        ->and(($this->code)(fn () => ($this->editor)()->undo(($this->editor)()->edits()->sole())))->toBe(ErrorCode::Conflict);
    $operation = ($this->editor)()->apply('replicas: 3', 1, ($this->review)('replicas: 3')->consent());
    Queue::pushed(ChangeKubernetesReleaseJob::class)->last()->failed(null);
    expect($operation->refresh()->status)->toBe('failed')->and($operation->message)->toContain('Look at the release');
    ($this->run)();
    expect($this->gateway->releases['shop/web'])->toHaveCount(1);
});

it('asks again when it begins', function (Closure $happens) {
    $operation = ($this->editor)()->apply('replicas: 2', 1, ($this->review)('replicas: 2')->consent());
    $happens->call($this);
    // As a worker does before a job.
    app()->forgetScopedInstances();
    ($this->run)();
    expect($operation->refresh()->status)->toBe('failed')->and($this->gateway->releases['shop/web'])->toHaveCount(1);
})->with([
    'the person lost access' => [fn () => $this->cluster->team->members()->updateExistingPivot($this->user->id, ['role' => 'member', 'access' => json_encode([['scope' => 'team', 'levels' => ['read']]])])],
    'the person is gone' => [fn () => $this->cluster->team->members()->detach($this->user->id)],
    'changes are off' => [fn () => $this->cluster->namespaces()->update(['is_writable' => false])],
    'Kubernetes is off' => [fn () => InstanceSettings::query()->update(['is_kubernetes_enabled' => false])],
    'the object belongs to another release' => [function () {
        $this->gateway->releases['shop/else'] = $this->gateway->releases['shop/web'];
        ($this->put)('apps/v1', 'Deployment', 'web', ['metadata' => ['annotations' => ['meta.helm.sh/release-name' => 'else']]] + ($this->spec)(1));
    }],
]);
