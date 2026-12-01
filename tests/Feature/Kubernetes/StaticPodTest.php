<?php

use App\Actions\Kubernetes\EditObject;
use App\Actions\Kubernetes\ReconcileKubernetesInventory;
use App\Livewire\KubernetesCluster\ObjectEdit;
use App\Models\AuditEvent;
use App\Models\InstanceSettings;
use App\Models\KubernetesCluster;
use App\Models\KubernetesObject;
use App\Models\KubernetesRevision;
use App\Models\PrivateKey;
use App\Models\Server;
use App\Models\Team;
use App\Services\Kubernetes\Data\Credential;
use App\Services\Kubernetes\Data\Manifest;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\Edit\EditRoute;
use App\Services\Kubernetes\Edit\NodeShell;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\Kubernetes\AccessWorld;
use Tests\Support\Kubernetes\FakeKubernetesGateway;

uses(RefreshDatabase::class);

const POD_IMAGE = ['spec', 'containers', 0, 'image'];

beforeEach(function () {
    Queue::fake();
    InstanceSettings::forceCreate(['id' => 0, 'is_kubernetes_enabled' => true]);
    app()->instance(KubernetesGateway::class, $this->gateway = new FakeKubernetesGateway);
    $this->fake = $this->gateway->add();
    $this->fake->put(['apiVersion' => 'v1', 'kind' => 'Namespace', 'metadata' => ['name' => 'infra']]);
    $node = $this->fake->put(['apiVersion' => 'v1', 'kind' => 'Node', 'metadata' => ['name' => 'Node-A']]);
    $this->fake->change(new ObjectRef('v1', 'Node', 'Node-A'), fn (array $node): array => ['status' => [
        'addresses' => [['type' => 'InternalIP', 'address' => '10.0.0.4'], ['type' => 'ExternalIP', 'address' => '203.0.113.4']],
        'nodeInfo' => ['machineID' => 'aaaa'], 'conditions' => [['type' => 'Ready', 'status' => 'True']],
    ]] + $node);
    $this->fake->put(['apiVersion' => 'v1', 'kind' => 'Pod', 'metadata' => [
        'name' => 'proxy-node-a', 'namespace' => 'infra', 'annotations' => ['kubernetes.io/config.mirror' => 'x'],
        'ownerReferences' => [['apiVersion' => 'v1', 'kind' => 'Node', 'name' => 'Node-A', 'uid' => $node['metadata']['uid'], 'controller' => true]],
    ], 'spec' => ['containers' => [['name' => 'main', 'image' => 'proxy:1']]]]);
    $this->cluster = KubernetesCluster::factory()->for(Team::factory())->make(['name' => 'prod']);
    $this->cluster->setCredential(new Credential($this->fake->endpoint, token: $this->fake->token))->save();
    $this->sync = function (): void {
        ReconcileKubernetesInventory::run($this->cluster);
        $this->cluster->refresh();
    };
    ($this->sync)();
    $this->pod = fn (): KubernetesObject => $this->cluster->objects()->withTrashed()->where('name', 'proxy-node-a')->latest('id')->first();

    // The scripts run for real, in folders of the test.
    $this->root = sys_get_temp_dir().'/static-pod-'.bin2hex(random_bytes(6));
    $this->folder = $this->root.'/etc/kubernetes/manifests';
    File::makeDirectory($this->folder, recursive: true);
    $this->shell = new class($this->root) extends NodeShell
    {
        public array $machines = [];

        public array $asked = [];

        public ?Closure $beforeWrite = null;

        public function __construct(public string $root) {}

        public function run(Server $server, string $script): string
        {
            $this->asked[] = $server->ip;
            $machine = $this->machines[$server->ip] ?? throw new RuntimeException('Connection refused');
            if (str_contains($script, 'machine-id')) {
                return $machine;
            }
            if (str_contains($script, 'TEMPORARY') || str_contains($script, 'sha256sum')) {
                $this->beforeWrite?->__invoke();
                $this->beforeWrite = null;
            }
            $script = preg_replace('~(?<![\w/])/(etc/kubernetes|var/lib)~', $this->root.'/$1', $script);
            $done = Process::input($script)->run('sh');

            return $done->output();
        }
    };
    app()->instance(NodeShell::class, $this->shell);
    $this->file = $this->folder.'/proxy.yaml';
    $this->text = "# kept by hand\napiVersion: v1\nkind: Pod\nmetadata:\n  name: proxy\n  namespace: infra\nspec:\n  containers:\n  - name: main\n    image: proxy:1\n    emptyThing: {}\n";
    File::put($this->file, $this->text);
    chmod($this->file, 0640);
    File::put($this->folder.'/.hidden.yaml', $this->text);
    File::put($this->folder.'/broken.yaml', 'a: [');
    File::put($this->folder.'/other.yaml', str_replace('name: proxy', 'name: other', $this->text));
    $this->server = function (string $ip, ?Team $team = null): Server {
        $team ??= $this->cluster->team;

        return Server::factory()->create(['ip' => $ip, 'team_id' => $team->id, 'private_key_id' => Server::query()->value('private_key_id') ?? PrivateKey::factory()->create(['team_id' => $team->id])->id]);
    };
    ($this->server)('10.0.0.4');
    $this->shell->machines['10.0.0.4'] = "aaaa\n";
    $this->user = AccessWorld::user($this->cluster->team);
    $this->editor = fn (): EditObject => EditObject::for($this->user, $this->cluster->team_id, ($this->pod)());
    $this->error = function (Closure $try): ?KubernetesException {
        try {
            $try();
        } catch (KubernetesException $exception) {
            return $exception;
        }

        return null;
    };
    $this->change = function (string $image = 'proxy:2') {
        $seen = ($this->editor)()->open();
        $new = $seen->with(POD_IMAGE, $image);

        return ($this->editor)()->apply($new, $seen->version(), ($this->editor)()->review($new, $seen->version())->consent());
    };
});

afterEach(fn () => File::deleteDirectory($this->root));

it('edits the file, warns and can undo', function () {
    $editor = ($this->editor)();
    $seen = $editor->open();
    expect($editor->target()->route)->toBe(EditRoute::StaticPod)->and($seen->get(POD_IMAGE))->toBe('proxy:1')->and($seen->version())->toBe(hash('sha256', $this->text));
    $new = $seen->with(POD_IMAGE, 'proxy:2');
    $review = $editor->review($new, $seen->version());
    expect(array_map(fn ($change) => $change->name(), $review->changes))->toBe(['spec.containers.0.image'])
        ->and(implode(' ', $review->warnings))->toContain('starts it again from the new file')->toContain('comments in the file')->not->toContain('control plane')
        ->and(File::get($this->file))->toBe($this->text)
        ->and(($this->error)(fn () => $editor->apply($new, $seen->version()))->reason)->toBe(ErrorCode::Refused)
        ->and($editor->apply($new, $seen->version(), $review->consent())->status)->toBe('finished');
    expect(Yaml::parseFile($this->file))->toBe(['apiVersion' => 'v1', 'kind' => 'Pod', 'metadata' => ['name' => 'proxy', 'namespace' => 'infra'], 'spec' => ['containers' => [['name' => 'main', 'image' => 'proxy:2', 'emptyThing' => []]]]])
        ->and(File::get($this->file))->toContain('emptyThing: {}')->not->toContain('uid', 'resourceVersion')
        ->and(fileperms($this->file) & 0777)->toBe(0640)
        ->and(array_map(fn ($file) => $file->getFilename(), File::allFiles($this->folder, true)))->toHaveCount(4);
    expect(json_encode(AuditEvent::query()->where('event', 'kubernetes.object.edit')->sole()->metadata))->not->toContain('proxy:2');

    $revision = KubernetesRevision::sole();
    $undo = ($this->editor)()->reviewUndo($revision);
    expect(implode(' ', $undo->warnings))->not->toContain('comments')
        ->and(($this->editor)()->undo($revision, $undo->consent())->status)->toBe('finished')
        ->and(Yaml::parseFile($this->file)['spec']['containers'][0]['image'])->toBe('proxy:1');
});

it('keeps the edits when the pod comes back as another, or not at all', function () {
    ($this->change)();
    $pod = new ObjectRef('v1', 'Pod', 'proxy-node-a', 'infra');
    $this->fake->remove($pod);
    ($this->sync)();
    expect(($this->pod)()->trashed())->toBeTrue();
    $revision = KubernetesRevision::sole();
    // The file took the API server down.
    $this->gateway->down = true;
    $review = ($this->editor)()->reviewUndo($revision);
    expect(implode(' ', $review->warnings))->toContain('could not check this')
        ->and(($this->editor)()->undo($revision, $review->consent())->status)->toBe('finished')
        ->and(File::get($this->file))->toContain('proxy:1');
});

it('refuses a file that changed', function () {
    $seen = ($this->editor)()->open();
    $new = $seen->with(POD_IMAGE, 'proxy:2');
    $consent = ($this->editor)()->review($new, $seen->version())->consent();
    File::append($this->file, "# more\n");
    expect(($this->error)(fn () => ($this->editor)()->apply($new, $seen->version(), $consent))->reason)->toBe(ErrorCode::Conflict)
        ->and(File::get($this->file))->not->toContain('proxy:2');
});

it('refuses a file that changes between the review and the write', function () {
    $seen = ($this->editor)()->open();
    $new = $seen->with(POD_IMAGE, 'proxy:2');
    $consent = ($this->editor)()->review($new, $seen->version())->consent();
    $this->shell->beforeWrite = fn () => File::append($this->file, "# more\n");
    $operation = ($this->editor)()->apply($new, $seen->version(), $consent);
    expect($operation->status)->toBe('failed')->and($operation->message)->toContain('changed since')
        ->and(File::get($this->file))->toEndWith("# more\n")->not->toContain('proxy:2')
        ->and(KubernetesRevision::sole()->canUndo())->toBeFalse();
});

it('takes the answer of a retry as done', function () {
    $seen = ($this->editor)()->open();
    $new = $seen->with(POD_IMAGE, 'proxy:2');
    $consent = ($this->editor)()->review($new, $seen->version())->consent();
    $this->shell->beforeWrite = fn () => File::put($this->file, $new->yaml());
    expect(($this->editor)()->apply($new, $seen->version(), $consent)->status)->toBe('finished');
});

it('does not write through a link, and says when the server refuses', function () {
    $seen = ($this->editor)()->open();
    $new = $seen->with(POD_IMAGE, 'proxy:2');
    $consent = ($this->editor)()->review($new, $seen->version())->consent();
    $this->shell->beforeWrite = function () {
        rename($this->file, $this->root.'/elsewhere');
        symlink($this->root.'/elsewhere', $this->file);
    };
    expect(($this->editor)()->apply($new, $seen->version(), $consent)->status)->toBe('failed')
        ->and(File::get($this->root.'/elsewhere'))->toBe($this->text)
        ->and(($this->error)(fn () => ($this->editor)()->open())->reason)->toBe(ErrorCode::NotFound);
});

it('only edits a file that the kubelet takes', function (array $path, mixed $value, string $why) {
    $seen = ($this->editor)()->open();
    $error = ($this->error)(fn () => ($this->editor)()->review($seen->with($path, $value), $seen->version()));
    expect($error?->reason)->toBe(ErrorCode::Invalid)->and($error->getMessage())->toContain($why);
})->with([
    'kind' => [['kind'], 'ConfigMap', 'kind'],
    'version' => [['apiVersion'], 'v2', 'kind'],
    'name' => [['metadata', 'name'], 'x', 'name'],
    'namespace' => [['metadata', 'namespace'], 'x', 'namespace'],
    'no containers' => [['spec', 'containers'], [], 'needs a container'],
    'no image' => [['spec', 'containers', 0, 'image'], null, 'name and an image'],
    'no name' => [['spec', 'containers', 0, 'name'], '', 'name and an image'],
    'init image' => [['spec', 'initContainers'], [(object) ['name' => 'a']], 'name and an image'],
    'secret' => [['spec', 'volumes'], [(object) ['name' => 'a', 'secret' => (object) ['secretName' => 'x']]], 'cannot use'],
    'env' => [['spec', 'containers', 0, 'env'], [(object) ['name' => 'A', 'valueFrom' => (object) ['secretKeyRef' => (object) ['name' => 'x', 'key' => 'y']]]], 'cannot use'],
    'env of a config map' => [['spec', 'containers', 0, 'env'], [(object) ['name' => 'A', 'valueFrom' => (object) ['configMapKeyRef' => (object) ['name' => 'x', 'key' => 'y']]]], 'cannot use'],
    'envFrom' => [['spec', 'containers', 0, 'envFrom'], [(object) ['configMapRef' => (object) ['name' => 'x']]], 'cannot use'],
    'service account' => [['spec', 'serviceAccountName'], 'default', 'cannot use'],
    'server' => [['spec', 'nodeName'], 'b', 'another server'],
]);

it('is too large', function () {
    $seen = ($this->editor)()->open();
    expect(($this->error)(fn () => ($this->editor)()->review($seen->with(['metadata', 'annotations'], (object) ['a' => str_repeat('x', 65_536)]), $seen->version()))->reason)->toBe(ErrorCode::TooLarge);
});

it('says what the pod can reach that it could not before', function () {
    $seen = ($this->editor)()->open();
    $new = $seen->with(['spec', 'hostNetwork'], true);
    expect(($this->editor)()->review($new, $seen->version())->warnings)->toHaveCount(3);
});

it('warns about the control plane', function () {
    File::put($this->file, str_replace('namespace: infra', 'namespace: kube-system', $this->text));
    KubernetesObject::query()->where('name', 'proxy-node-a')->update(['namespace' => 'kube-system']);
    $seen = ($this->editor)()->open();
    expect(implode(' ', ($this->editor)()->review($seen->with(POD_IMAGE, 'proxy:2'), $seen->version())->warnings))->toContain('control plane');
});

it('finds the folder that the kubelet names', function (string $line) {
    File::makeDirectory($this->root.'/own');
    rename($this->file, $this->root.'/own/proxy.json');
    File::put($this->root.'/own/proxy.json', Manifest::fromYaml($this->text)->json());
    File::makeDirectory($this->root.'/var/lib/kubelet', recursive: true);
    File::put($this->root.'/var/lib/kubelet/config.yaml', "kind: KubeletConfiguration\nstaticPodPath: ".sprintf($line, $this->root.'/own')."\n");
    ($this->change)();
    expect(File::get($this->root.'/own/proxy.json'))->toContain('proxy:2');
})->with(['%s', '"%s"']);

it('looks in the folders of K3s and RKE2 too', function (string $folder) {
    File::makeDirectory($this->root.$folder, recursive: true);
    rename($this->file, $this->root.$folder.'/proxy.yaml');
    expect(($this->editor)()->open()->get(POD_IMAGE))->toBe('proxy:1');
})->with(['/var/lib/rancher/k3s/agent/pod-manifests', '/var/lib/rancher/rke2/agent/pod-manifests']);

it('needs a server that really is the node', function (Closure $given, ErrorCode $reason) {
    $given->call($this);
    $error = ($this->error)(fn () => ($this->editor)()->open());
    expect($error?->reason)->toBe($reason);
})->with([
    'another machine with the address' => [function () {
        $this->shell->machines['10.0.0.4'] = 'bbbb';
    }, ErrorCode::Refused],
    'no machine id' => [function () {
        $this->shell->machines['10.0.0.4'] = '';
    }, ErrorCode::Refused],
    'not attached' => [function () {
        Server::query()->update(['ip' => '10.0.0.5']);
    }, ErrorCode::Refused],
    'of another team' => [function () {
        Server::query()->update(['team_id' => Team::factory()->create()->id]);
    }, ErrorCode::Refused],
    'no login' => [function () {
        $this->shell->machines = [];
    }, ErrorCode::Unreachable],
    'a node that is not known' => [function () {
        $this->cluster->objects()->where('name', 'Node-A')->update(['uid' => 'x']);
    }, ErrorCode::Refused],
    'a node that says no machine' => [function () {
        $this->cluster->objects()->where('name', 'Node-A')->update(['status' => ['addresses' => ['10.0.0.4']]]);
        $this->shell->machines['10.0.0.4'] = '';
    }, ErrorCode::Refused],
    'another file' => [function () {
        unlink($this->file);
    }, ErrorCode::NotFound],
]);

it('knows the server by every address, and the server of Coolify itself', function (string $ip) {
    Server::query()->update(['ip' => $ip]);
    $this->shell->machines = [$ip => 'aaaa'];
    expect(($this->editor)()->open()->get(POD_IMAGE))->toBe('proxy:1');
})->with(['203.0.113.4', 'host.docker.internal']);

it('asks no server that has nothing to do with the node', function () {
    ($this->server)('10.0.0.9');
    ($this->editor)()->open();
    expect(array_unique($this->shell->asked))->toBe(['10.0.0.4']);
});

it('is closed to everyone but admins of the team of the cluster', function () {
    $pod = ($this->pod)();
    $member = AccessWorld::user($this->cluster->team, 'member');
    $other = Team::factory()->create();
    AccessWorld::open($this->cluster, 'infra');
    $this->cluster->namespaces()->where('name', 'infra')->sole()->grants()->create(['team_id' => $other->id, 'abilities' => ['write', 'terminal', 'logs']]);
    expect(($this->error)(fn () => EditObject::for($member, $this->cluster->team_id, $pod))->reason)->toBe(ErrorCode::Forbidden)
        ->and(($this->error)(fn () => EditObject::for(AccessWorld::user($other), $other->id, $pod))->reason)->toBe(ErrorCode::Forbidden);
    $stranger = Team::factory()->create();
    expect(($this->error)(fn () => EditObject::for(AccessWorld::user($stranger), $stranger->id, $pod))->reason)->toBe(ErrorCode::NotFound);
});

it('can be edited and undone on the page, also when the pod is gone', function () {
    $this->actingAs($this->user);
    session(['currentTeam' => $this->cluster->team]);
    $open = fn () => Livewire::test(ObjectEdit::class, ['cluster_uuid' => $this->cluster->uuid, 'object_uid' => ($this->pod)()->uid]);
    $page = $open()->call('open', 'yaml');
    $page->set('yaml', str_replace('proxy:1', 'proxy:2', $page->get('yaml')))->call('open', 'review')
        ->assertSee('starts it again from the new file')
        ->set('consent', ($this->editor)()->review(($this->editor)()->open()->with(POD_IMAGE, 'proxy:2'), $page->get('version'))->consent())
        ->call('apply')->assertDispatched('success');
    expect(File::get($this->file))->toContain('proxy:2');
    $this->fake->remove(new ObjectRef('v1', 'Pod', 'proxy-node-a', 'infra'));
    ($this->sync)();
    $revision = KubernetesRevision::sole();
    $page = $open()->call('reviewUndo', $revision->uuid)->assertSee('proxy:1');
    $page->set('consent', ($this->editor)()->reviewUndo($revision)->consent())->call('applyUndo')->assertDispatched('success');
    expect(File::get($this->file))->toContain('proxy:1');
});

it('can be edited and undone with the API, also when the pod is gone', function () {
    InstanceSettings::unguarded(fn () => InstanceSettings::query()->update(['is_api_enabled' => true]));
    session(['currentTeam' => $this->cluster->team]);
    $token = $this->user->createToken('t', ['read', 'write', 'read:sensitive']);
    $token->accessToken->forceFill(['team_id' => $this->cluster->team_id])->save();
    app('auth')->forgetGuards();
    $call = fn (string $method, string $path, array $data = []) => $this->withToken($token->plainTextToken)->json($method, "/api/v1/kubernetes/{$this->cluster->uuid}/objects/".($this->pod)()->uid.$path, $data);
    $seen = $call('GET', '/manifest')->assertOk()->json();
    $asked = ['manifest' => str_replace('proxy:1', 'proxy:2', $seen['manifest']), 'version' => $seen['version']];
    $consent = $call('POST', '/edit/review', $asked)->assertOk()->json('consent');
    $call('POST', '/edit', $asked + ['consent' => $consent])->assertOk();
    expect(File::get($this->file))->toContain('proxy:2');
    $this->fake->remove(new ObjectRef('v1', 'Pod', 'proxy-node-a', 'infra'));
    ($this->sync)();
    $revision = $call('GET', '/revisions')->assertOk()->json('0.uuid') ?? KubernetesRevision::sole()->uuid;
    $consent = $call('POST', "/revisions/$revision/undo/review")->assertOk()->json('consent');
    $call('POST', "/revisions/$revision/undo", ['consent' => $consent])->assertOk();
    expect(File::get($this->file))->toContain('proxy:1');
});

it('sends the script as root, in a pipe', function (string $user, string $shell) {
    $server = ($this->server)('10.0.0.8');
    $server->update(['user' => $user]);
    Process::fake(fn () => Process::result('out'));
    expect((new NodeShell)->run($server->refresh(), "echo 'a b'\n"))->toBe('out');
    Process::assertRan(fn ($process) => str_contains((string) $process->input.(is_array($process->command) ? implode(' ', $process->command) : $process->command), "printf %s '".base64_encode("echo 'a b'\n")."' | base64 -d | $shell"));
})->with(['root' => ['root', 'sh'], 'another' => ['admin', 'sudo sh']]);

it('needs all that a terminal needs', function () {
    $pod = ($this->pod)();
    $this->cluster->team->update(['is_two_factor_required' => true]);
    expect(($this->error)(fn () => EditObject::for($this->user, $this->cluster->team_id, $pod))->reason)->toBe(ErrorCode::Forbidden);
    $this->user->forceFill(['two_factor_confirmed_at' => now()])->save();
    expect(EditObject::for($this->user, $this->cluster->team_id, $pod)->open()->object->kind)->toBe('Pod');
    Server::query()->sole()->settings->update(['is_terminal_enabled' => false]);
    $error = ($this->error)(fn () => EditObject::for($this->user, $this->cluster->team_id, $pod)->open());
    expect([$error->reason, $error->getMessage()])->toBe([ErrorCode::Refused, 'The terminal of the server '.Server::query()->sole()->name.' is off. A file of this pod could do as much as a terminal, so turn it on first.']);
});

it('does not take the pod of another namespace for it', function () {
    File::put($this->folder.'/a-first.yaml', str_replace('namespace: infra', 'namespace: other', $this->text));
    expect(($this->editor)()->open()->version())->toBe(hash('sha256', $this->text));
});
