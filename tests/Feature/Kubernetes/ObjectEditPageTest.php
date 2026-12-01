<?php

use App\Actions\Kubernetes\ReconcileKubernetesInventory;
use App\Livewire\KubernetesCluster\ObjectEdit;
use App\Models\InstanceSettings;
use App\Models\KubernetesCluster;
use App\Models\KubernetesRevision;
use App\Models\Team;
use App\Services\Kubernetes\Data\Credential;
use App\Services\Kubernetes\Data\Manifest;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\Edit\EditForm;
use App\Services\Kubernetes\Edit\Field;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\Kubernetes\AccessWorld;
use Tests\Support\Kubernetes\FakeKubernetesGateway;

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake();
    InstanceSettings::forceCreate(['id' => 0, 'is_kubernetes_enabled' => true]);
    app()->instance(KubernetesGateway::class, $this->gateway = new FakeKubernetesGateway);
    $this->fake = $this->gateway->add();
    $this->fake->put(['apiVersion' => 'v1', 'kind' => 'Namespace', 'metadata' => ['name' => 'shop']]);
    $this->cluster = KubernetesCluster::factory()->for(Team::factory())->make(['name' => 'prod']);
    $this->cluster->setCredential(new Credential($this->fake->endpoint, token: $this->fake->token))->save();
    $this->put = fn (string $apiVersion, string $kind, array $more = [], string $name = 'web') => $this->fake->put(array_replace_recursive(['apiVersion' => $apiVersion, 'kind' => $kind, 'metadata' => ['name' => $name, 'namespace' => 'shop']], $more));
    $this->deployment = ($this->put)('apps/v1', 'Deployment', ['spec' => ['replicas' => 2, 'template' => ['metadata' => ['labels' => ['app' => 'web']], 'spec' => ['containers' => [['name' => 'main', 'image' => 'web:1', 'readinessProbe' => ['httpGet' => ['path' => '/up', 'port' => 80]]]]]]]]);
    $this->config = ($this->put)('v1', 'ConfigMap', ['data' => ['app.conf' => "a=1\n"]], 'settings');
    $this->secret = ($this->put)('v1', 'Secret', ['type' => 'Opaque', 'data' => ['password' => base64_encode('old-value'), 'user' => base64_encode('web')]], 'login');
    $this->sync = function (): void {
        ReconcileKubernetesInventory::run($this->cluster);
        $this->cluster->refresh();
    };
    ($this->sync)();
    AccessWorld::open($this->cluster);
    $this->as = function (Team $team, string $role = 'owner', ?array $access = null) {
        $user = AccessWorld::user($team, $role, $access);
        $this->actingAs($user);
        session(['currentTeam' => $team]);

        return $user;
    };
    ($this->as)($this->cluster->team);
    $this->page = fn (array $live) => Livewire::test(ObjectEdit::class, ['cluster_uuid' => $this->cluster->uuid, 'object_uid' => $live['metadata']['uid']]);
    $this->read = fn (array $live) => $this->gateway->read($this->cluster, new ObjectRef($live['apiVersion'], $live['kind'], $live['metadata']['name'], 'shop'), true);
    $this->id = fn (array $path): string => new Field('', $path, 'text', null)->id();
    $this->replicas = 'form.'.($this->id)(['spec', 'replicas']);
    $this->agree = fn ($page) => $page->set('consent', $page->viewData('review')->consent());
});

it('edits with a form, after a review', function () {
    $pod = ($this->put)('v1', 'Pod', ['metadata' => ['ownerReferences' => [['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'name' => 'web', 'uid' => $this->deployment['metadata']['uid'], 'controller' => true]]]], 'web-x');
    ($this->sync)();
    $this->get(route('kubernetes-cluster.edit', ['cluster_uuid' => $this->cluster->uuid, 'object_uid' => $pod['metadata']['uid']]))->assertOk()
        ->assertSee('Coolify edits its parent, Deployment web.')->assertSee('Replicas')->assertSee('Readiness path')->assertSee('Shutdown time');
    $page = ($this->page)($pod)->assertSet($this->replicas, '2')->set($this->replicas, '3')->call('open', 'review')
        ->assertSee('Server dry-run passed')->assertSee('spec.replicas')->assertSee('replicas: 3');
    expect(($this->read)($this->deployment)['spec']['replicas'])->toBe(2);
    ($this->agree)($page)->call('apply')->assertDispatched('success')->assertSet('tab', 'form')->assertSet($this->replicas, '3')->assertSee('spec.replicas');
    expect(($this->read)($this->deployment)['spec']['replicas'])->toBe(3);

    // And back again.
    $page->call('reviewUndo', KubernetesRevision::sole()->uuid)->assertSee('Undo safely')->assertSee('replicas: 2');
    ($this->agree)($page)->call('applyUndo')->assertDispatched('success')->assertSet($this->replicas, '2');
    expect(($this->read)($this->deployment)['spec']['replicas'])->toBe(2);
});

it('keeps the form and the YAML the same', function () {
    $page = ($this->page)($this->deployment)->set($this->replicas, '5')->call('open', 'yaml');
    expect($page->get('yaml'))->toContain('replicas: 5');
    $page->set('yaml', str_replace('replicas: 5', 'replicas: 7', $page->get('yaml')))->call('open', 'form')->assertSet($this->replicas, '7')
        ->call('open', 'yaml')->set('yaml', 'a: [1')->call('open', 'form')->assertDispatched('error')->assertSet('tab', 'yaml')->assertSet('yaml', 'a: [1')
        ->call('reload')->assertSet($this->replicas, '2');
});

it('says what is wrong with a value and stays where it was', function (string $value) {
    ($this->page)($this->deployment)->set($this->replicas, $value)->call('open', 'review')->assertDispatched('error')->assertSet('tab', 'form');
})->with(['a text' => 'many', 'half' => '1.5']);

it('does not apply what nobody agreed to', function () {
    $page = ($this->page)($this->deployment)->set($this->replicas, '0')->call('open', 'review')->assertSee('I understand this');
    expect($page->viewData('review')->warnings)->not->toBe([]);
    $page->call('apply')->assertDispatched('error');
    expect(($this->read)($this->deployment)['spec']['replicas'])->toBe(2);
});

it('refuses an edit of something that changed since it was shown', function () {
    $page = ($this->page)($this->deployment)->set($this->replicas, '3');
    ($this->put)('apps/v1', 'Deployment', ['spec' => ['replicas' => 4]]);
    $page->call('open', 'review')->assertSee('This cannot be done')->assertDontSee('Apply safely');
    expect(($this->read)($this->deployment)['spec']['replicas'])->toBe(4);
    expect(fn () => $page->set('version', '1'))->toThrow(Exception::class);
});

it('shows the events of what is edited', function () {
    $this->fake->put(['apiVersion' => 'v1', 'kind' => 'Event', 'metadata' => ['name' => 'e', 'namespace' => 'shop'], 'involvedObject' => ['kind' => 'Deployment', 'name' => 'web', 'namespace' => 'shop', 'uid' => $this->deployment['metadata']['uid']], 'reason' => 'ScalingReplicaSet', 'message' => 'Scaled it', 'type' => 'Normal', 'lastTimestamp' => now()->toIso8601String()]);
    ($this->sync)();
    ($this->page)($this->deployment)->call('open', 'events')->assertSee('ScalingReplicaSet')->assertSee('Scaled it')->call('open', 'nothing')->assertNotFound();
});

it('changes a value of a Secret without showing any', function () {
    $password = 'form.'.($this->id)(['data', 'password']);
    $page = ($this->page)($this->secret)->assertSet($password, '')->assertDontSee(base64_encode('old-value'))->assertDontSee('old-value');
    $page->set($password, 'new value')->call('open', 'review')->assertDontSee(base64_encode('old-value'));
    ($this->agree)($page)->call('apply')->assertDispatched('success');
    expect(($this->read)($this->secret)['data'])->toEqual(['password' => base64_encode('new value'), 'user' => base64_encode('web')])
        ->and($page->html())->not->toContain(base64_encode('new value'))->and($page->get('yaml'))->not->toContain(base64_encode('new value'));
});

it('changes a file of a ConfigMap', function () {
    $page = ($this->page)($this->config)->set('form.'.($this->id)(['data', 'app.conf']), "a=2\nb=3\n")->call('open', 'review');
    ($this->agree)($page)->call('apply');
    expect(($this->read)($this->config)['data'])->toBe(['app.conf' => "a=2\nb=3\n"]);
});

it('is closed to who may not see it', function () {
    $owner = auth()->user();
    $other = ($this->as)($team = Team::factory()->create());
    $this->get(route('kubernetes-cluster.edit', ['cluster_uuid' => $this->cluster->uuid, 'object_uid' => $this->deployment['metadata']['uid']]))->assertNotFound();
    foreach ([['open', 'review'], ['apply'], ['reload'], ['applyUndo'], ['reviewUndo', 'x']] as $call) {
        $this->actingAs($owner);
        session(['currentTeam' => $this->cluster->team]);
        $page = ($this->page)($this->deployment);
        $this->actingAs($other);
        session(['currentTeam' => $team]);
        $page->call(...$call)->assertForbidden();
    }
    expect(KubernetesRevision::count())->toBe(0);
});

it('is closed to who may only look', function (Closure $who) {
    $who->call($this);
    $show = route('kubernetes-cluster.object', ['cluster_uuid' => $this->cluster->uuid, 'object_uid' => $this->deployment['metadata']['uid']]);
    $this->get($show)->assertOk()->assertDontSee(route('kubernetes-cluster.edit', ['cluster_uuid' => $this->cluster->uuid, 'object_uid' => $this->deployment['metadata']['uid']]));
    ($this->page)($this->deployment)->assertDispatched('error')->assertSet('version', '')->assertSet('yaml', '')->assertSee('This cannot be done')
        ->call('apply')->assertDispatched('error');
    expect(($this->read)($this->deployment)['spec']['replicas'])->toBe(2);
})->with([
    'a member who reads' => [function () {
        ($this->as)($this->cluster->team, 'member', [['scope' => 'team', 'levels' => ['read']]]);
    }],
    'a team with logs only' => [function () {
        $team = Team::factory()->create();
        $this->cluster->namespaces()->sole()->grants()->create(['team_id' => $team->id, 'abilities' => ['logs']]);
        ($this->as)($team);
    }],
    'a namespace that is read only' => [fn () => $this->cluster->namespaces()->sole()->update(['is_writable' => false])],
]);

it('tells another team what was edited, but not by whom', function () {
    $this->get(route('kubernetes-cluster.object', ['cluster_uuid' => $this->cluster->uuid, 'object_uid' => $this->deployment['metadata']['uid']]))
        ->assertSee(route('kubernetes-cluster.edit', ['cluster_uuid' => $this->cluster->uuid, 'object_uid' => $this->deployment['metadata']['uid']]));
    $owner = auth()->user();
    $owner->update(['name' => 'Somebody Else']);
    $page = ($this->page)($this->deployment)->set($this->replicas, '3')->call('open', 'review');
    ($this->agree)($page)->call('apply')->assertSee('Somebody Else');
    $team = Team::factory()->create();
    $this->cluster->namespaces()->sole()->grants()->create(['team_id' => $team->id, 'abilities' => ['write']]);
    ($this->as)($team);
    ($this->page)($this->deployment)->assertSee('spec.replicas')->assertDontSee('Somebody Else');
});

it('undoes only edits of the object on the page', function () {
    $page = ($this->page)($this->config)->set('form.'.($this->id)(['data', 'app.conf']), 'x')->call('open', 'review');
    ($this->agree)($page)->call('apply');
    ($this->page)($this->deployment)->call('reviewUndo', KubernetesRevision::sole()->uuid)->assertNotFound();
    ($this->page)($this->deployment)->set('undo', KubernetesRevision::sole()->uuid)->call('applyUndo')->assertNotFound();
});

$template = fn (array $container, array $spec = []): array => ['template' => ['spec' => ['containers' => [['name' => 'main', 'image' => 'a:1'] + $container]]]] + $spec;
$of = fn (string $apiVersion, string $kind, array $more): Manifest => Manifest::fromJson(json_encode(['apiVersion' => $apiVersion, 'kind' => $kind, 'metadata' => ['name' => 'x', 'namespace' => 'shop']] + $more));
$labels = fn (Manifest $manifest, ?array $schema = null): array => array_column(EditForm::fields($manifest, $schema), 'label');
$set = function (Manifest $manifest, string $label, mixed $value, ?array $schema = null): Manifest {
    return EditForm::apply($manifest, [array_find_key(EditForm::fields($manifest, $schema), fn (Field $field): bool => $field->label === $label) => $value], $schema);
};

it('has the fields of each kind', function (string $apiVersion, string $kind, array $more, array $expected) use ($of, $labels) {
    expect($labels($of($apiVersion, $kind, $more)))->toBe($expected);
})->with([
    'a deployment with a port' => ['apps/v1', 'Deployment', ['spec' => $template(['ports' => [['containerPort' => 80]]])], ['Replicas', 'Shutdown time', 'Image', 'CPU limit', 'Memory limit', 'CPU that is kept free', 'Memory that is kept free', 'Readiness path']],
    'no port, so no readiness path' => ['apps/v1', 'StatefulSet', ['spec' => $template([])], ['Replicas', 'Shutdown time', 'Image', 'CPU limit', 'Memory limit', 'CPU that is kept free', 'Memory that is kept free']],
    'a check that is a command' => ['apps/v1', 'DaemonSet', ['spec' => $template(['ports' => [['containerPort' => 80]], 'readinessProbe' => ['exec' => ['command' => ['x']]]])], ['Shutdown time', 'Image', 'CPU limit', 'Memory limit', 'CPU that is kept free', 'Memory that is kept free']],
    'a cron job' => ['batch/v1', 'CronJob', ['spec' => ['schedule' => '* * * * *', 'jobTemplate' => ['spec' => $template([])]]], ['Schedule', 'Shutdown time', 'Image', 'CPU limit', 'Memory limit', 'CPU that is kept free', 'Memory that is kept free']],
    'a pod' => ['v1', 'Pod', ['spec' => ['containers' => [['name' => 'main', 'image' => 'a:1']]]], ['Shutdown time', 'Image']],
    'an autoscaler' => ['autoscaling/v2', 'HorizontalPodAutoscaler', ['spec' => ['maxReplicas' => 3]], ['Smallest number of replicas', 'Largest number of replicas']],
    'a volume' => ['v1', 'PersistentVolumeClaim', ['spec' => []], ['Size']],
    'a kind without a form' => ['v1', 'Service', ['spec' => ['type' => 'ClusterIP']], []],
]);

it('gives a new readiness check a port, and takes the whole check away', function () use ($of, $template, $set) {
    $manifest = $of('apps/v1', 'Deployment', ['spec' => $template(['ports' => [['containerPort' => 8080]]])]);
    $new = $set($manifest, 'Readiness path', '/health');
    expect($new->get(['spec', 'template', 'spec', 'containers', 0, 'readinessProbe']))->toEqual((object) ['httpGet' => (object) ['port' => 8080, 'path' => '/health']])
        ->and($set($new, 'Readiness path', '')->json())->toBe($manifest->json())
        ->and(fn () => $set($manifest, 'Readiness path', 'health'))->toThrow(KubernetesException::class)
        ->and($set($manifest, 'Memory limit', ' 1Gi ')->get(['spec', 'template', 'spec', 'containers', 0, 'resources', 'limits', 'memory']))->toBe('1Gi');
});

$schema = ['properties' => ['spec' => ['properties' => [
    'instances' => ['type' => 'integer', 'description' => "How many\n  servers."], 'imageName' => ['type' => 'string'], 'mode' => ['type' => 'string', 'enum' => ['a', 'b']],
    'on' => ['type' => 'boolean'], 'ratio' => ['type' => 'number'], 'port' => ['x-kubernetes-int-or-string' => true], 'list' => ['type' => 'array'],
    'storage' => ['type' => 'object', 'properties' => ['size' => ['type' => 'string'], 'class' => ['type' => 'string']]],
]]]];

it('makes the form of an operator from what it says about its resource', function () use ($of, $set, $schema) {
    $manifest = $of('postgresql.cnpg.io/v1', 'Cluster', ['spec' => ['instances' => 1, 'storage' => ['size' => '1Gi'], 'list' => [1]]]);
    $fields = EditForm::fields($manifest, $schema);
    $shape = [];
    foreach ($fields as $field) {
        $shape[implode('.', $field->path)] = $field->type;
    }
    expect($shape)->toEqual(['spec.instances' => 'number', 'spec.imageName' => 'text', 'spec.mode' => 'select', 'spec.on' => 'toggle', 'spec.ratio' => 'decimal', 'spec.port' => 'text', 'spec.storage.size' => 'text'])
        ->and(array_key_first($shape))->toBe('spec.instances')
        ->and(array_values($fields)[0]->help)->toBe('How many servers.')
        ->and($set($manifest, 'Instances', '3', $schema)->get(['spec', 'instances']))->toBe(3)
        ->and($set($manifest, 'Ratio', '0.5', $schema)->get(['spec', 'ratio']))->toBe(0.5)
        ->and($set($manifest, 'On', true, $schema)->get(['spec', 'on']))->toBeTrue()
        ->and($set($manifest, 'Mode', 'b', $schema)->get(['spec', 'mode']))->toBe('b')
        ->and(fn () => $set($manifest, 'Mode', 'c', $schema))->toThrow(KubernetesException::class)
        ->and(fn () => $set($manifest, 'Ratio', 'x', $schema))->toThrow(KubernetesException::class)
        ->and(fn () => $set($manifest, 'Image Name', ['a'], $schema))->toThrow(KubernetesException::class)
        ->and(EditForm::apply($manifest, array_map(fn (Field $field) => $field->shown(), $fields), $schema)->json())->toBe($manifest->json());
});

it('offers what is set when nothing is known about a resource', function () use ($of, $labels) {
    expect($labels($of('example.com/v1', 'Thing', ['spec' => ['size' => 3, 'on' => true, 'ratio' => 1.5, 'deep' => ['name' => 'a'], 'list' => []]])))->toEqualCanonicalizing(['Size', 'On', 'Ratio', 'Name']);
});

it('reads the schema of the version that is in use', function () use ($schema) {
    $this->fake->kind('postgresql.cnpg.io/v1', 'clusters', 'Cluster');
    $this->fake->kind('apiextensions.k8s.io/v1', 'customresourcedefinitions', 'CustomResourceDefinition', false);
    $live = ($this->put)('postgresql.cnpg.io/v1', 'Cluster', ['spec' => ['instances' => 1]], 'db');
    ($this->sync)();
    $object = $this->cluster->objects()->where('uid', $live['metadata']['uid'])->sole();
    expect(EditForm::schema($object))->toBeNull();
    $this->fake->put(['apiVersion' => 'apiextensions.k8s.io/v1', 'kind' => 'CustomResourceDefinition', 'metadata' => ['name' => 'clusters.postgresql.cnpg.io'], 'spec' => ['group' => 'postgresql.cnpg.io', 'versions' => [['name' => 'v1beta1', 'schema' => ['openAPIV3Schema' => []]], ['name' => 'v1', 'schema' => ['openAPIV3Schema' => $schema]]]]]);
    expect(EditForm::schema($object))->toEqual($schema);
    $page = ($this->page)($live)->assertSee('Image Name')->set('form.'.($this->id)(['spec', 'instances']), '3')->call('open', 'review')->assertSee('instances: 3');
    ($this->agree)($page)->call('apply');
    expect(($this->read)($live)['spec']['instances'])->toBe(3);
});
