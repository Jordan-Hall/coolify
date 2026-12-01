<?php

use App\Actions\Kubernetes\EditGit;
use App\Actions\Kubernetes\EditObject;
use App\Actions\Kubernetes\EditRelease;
use App\Actions\Kubernetes\ReconcileKubernetesInventory;
use App\Jobs\Kubernetes\ChangeKubernetesReleaseJob;
use App\Models\InstanceSettings;
use App\Models\KubernetesObject;
use App\Models\KubernetesOperation;
use App\Models\KubernetesRevision;
use App\Models\PrivateKey;
use App\Models\Server;
use App\Models\Team;
use App\Services\Kubernetes\Edit\EditRoute;
use App\Services\Kubernetes\Edit\NodeShell;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Kubernetes\AccessWorld;
use Tests\Support\Kubernetes\ContractWorld;
use Tests\Support\Kubernetes\FakeGithub;
use Tests\Support\Kubernetes\GitWorld;

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake();
    InstanceSettings::forceCreate(['id' => 0, 'is_kubernetes_enabled' => true]);
    $this->world = $world = ContractWorld::open('real', $this);
    $this->namespace = $world->namespace;
    app()->instance(KubernetesGateway::class, $world->gateway);
    $this->team = Team::factory()->create();
    $this->user = AccessWorld::user($this->team);
    $this->cluster = $world->cluster;
    $this->cluster->fill(['name' => 'contract'])->forceFill(['team_id' => $this->team->id, 'is_connected' => true])->save();
    $world->outside(['apiVersion' => 'v1', 'kind' => 'Namespace', 'metadata' => ['name' => $this->namespace]]);
    $world->gateway->connect($this->cluster);
    $this->sync = function (): void {
        ReconcileKubernetesInventory::run($this->cluster);
        $this->cluster->refresh();
    };
    $this->known = fn (string $kind, string $name, ?string $namespace = null): KubernetesObject => $this->world->eventually(function () use ($kind, $name, $namespace): ?KubernetesObject {
        ($this->sync)();

        return $this->cluster->objects()->where(['kind' => $kind, 'namespace' => $namespace ?? $this->namespace])->where('name', 'like', $name)->first();
    });
    expect($world->eventually(function (): bool {
        ($this->sync)();

        return $this->cluster->objects()->where(['kind' => 'Namespace', 'name' => $this->namespace])->exists();
    }))->toBeTrue();
    AccessWorld::open($this->cluster, $this->namespace);
    $this->kubectl = fn (string ...$command): string => trim($this->world->kubectl(['-n', $this->namespace, ...$command]));
    $this->get = fn (string $what, string $path): string => ($this->kubectl)('get', $what, '-o', "jsonpath={{$path}}");
    $this->edit = fn (KubernetesObject $object): EditObject => EditObject::for($this->user, $this->team->id, $object);
    $this->change = function (KubernetesObject $object, array $path, mixed $value): KubernetesOperation {
        $editor = ($this->edit)($object);
        $seen = $editor->open();
        $new = $seen->with($path, $value);

        return $editor->apply($new, $seen->version(), $editor->review($new, $seen->version())->consent());
    };
    $this->last = fn (): KubernetesRevision => KubernetesRevision::query()->latest('id')->first();
    $this->undo = function (KubernetesObject $object): KubernetesOperation {
        $editor = ($this->edit)($object);

        return $editor->undo(($this->last)(), $editor->reviewUndo(($this->last)())->consent());
    };
    $this->code = fn (Closure $do): ?ErrorCode => rescue(fn () => [$do(), null][1], fn (Throwable $exception) => $exception instanceof KubernetesException ? $exception->reason : throw $exception, false);
    // Nobody else gets in, and a stale edit does nothing.
    $this->guarded = function (KubernetesObject $object, array $path, mixed $value): void {
        $other = Team::factory()->create();
        expect(($this->code)(fn () => EditObject::for(AccessWorld::user($other), $other->id, $object)))->toBe(ErrorCode::NotFound)
            ->and(($this->code)(function () use ($object, $path, $value): void {
                $new = ($this->edit)($object)->open()->with($path, $value);
                ($this->edit)($object)->review($new, '1');
            }))->toBe(ErrorCode::Conflict);
    };
    $this->deployment = fn (string $name, array $labels = ['app' => 'web']): array => ['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'metadata' => ['name' => $name, 'namespace' => $this->namespace], 'spec' => [
        'replicas' => 1, 'selector' => ['matchLabels' => $labels], 'template' => ['metadata' => ['labels' => $labels], 'spec' => ['terminationGracePeriodSeconds' => 0, 'containers' => [['name' => 'main', 'image' => 'busybox', 'command' => ['sleep', '3600']]]]]]];
    // How often a controller writes the same object after it: never more than once.
    $this->settled = function (string $what, int $seconds = 8): string {
        $before = ($this->get)($what, '.metadata.generation');
        sleep($seconds);
        expect(($this->get)($what, '.metadata.generation'))->toBe($before);

        return $before;
    };
    $this->needs = function (string $crd): void {
        try {
            $this->world->kubectl(['get', 'crd', $crd]);
        } catch (Throwable) {
            $this->markTestSkipped('scripts/kubernetes-e2e/controllers.sh installs the controllers for this.');
        }
    };
});

afterEach(fn () => isset($this->world) ? $this->world->close() : null);

it('edits the parent of a pod that kubectl made', function () {
    $this->world->outside(($this->deployment)('web'));
    ($this->kubectl)('rollout', 'status', 'deployment/web', '--timeout=180s');
    $pod = ($this->known)('Pod', 'web-%');
    $editor = ($this->edit)($pod);
    expect([$editor->target()->route, $editor->target()->object->kind])->toBe([EditRoute::Direct, 'Deployment'])
        ->and($editor->target()->note())->toContain('A later kubectl apply may replace this change.');
    $path = ['spec', 'template', 'spec', 'containers', 0, 'workingDir'];
    ($this->guarded)($pod, $path, '/tmp');
    expect(($this->change)($pod, $path, '/tmp')->status)->toBe('finished');
    ($this->kubectl)('rollout', 'status', 'deployment/web', '--timeout=180s');
    $this->world->removePods(array_keys($this->world->pods()));
    ($this->kubectl)('rollout', 'status', 'deployment/web', '--timeout=180s');
    expect(($this->get)('pod', '.items[*].spec.containers[0].workingDir'))->toContain('/tmp');
    $edit = ($this->last)();
    ($this->undo)(($this->known)('Deployment', 'web'));
    ($this->kubectl)('rollout', 'status', 'deployment/web', '--timeout=180s');
    expect(($this->get)('deployment/web', '.spec.template.spec.containers[0].workingDir'))->toBe('')
        ->and(($this->code)(fn () => ($this->edit)(($this->known)('Deployment', 'web'))->reviewUndo($edit)))->toBe(ErrorCode::Conflict);
});

it('edits a database through its operator, which takes it over once', function () {
    ($this->needs)('clusters.postgresql.cnpg.io');
    $this->world->outside(['apiVersion' => 'postgresql.cnpg.io/v1', 'kind' => 'Cluster', 'metadata' => ['name' => 'db', 'namespace' => $this->namespace], 'spec' => ['instances' => 1, 'storage' => ['size' => '1Gi'], 'postgresql' => ['parameters' => ['work_mem' => '4MB']]]]);
    ($this->kubectl)('wait', '--for=condition=Ready', 'cluster/db', '--timeout=220s');
    $asks = fn (): string => rescue(fn () => ($this->kubectl)('exec', 'db-1', '-c', 'postgres', '--', 'psql', '-tAc', 'show work_mem'), '', false);
    $pod = ($this->known)('Pod', 'db-1');
    $editor = ($this->edit)($pod);
    expect([$editor->target()->route, $editor->target()->object->kind, $editor->target()->controller()])->toBe([EditRoute::Operator, 'Cluster', 'CloudNativePG'])->and($asks())->toBe('4MB');
    $path = ['spec', 'postgresql', 'parameters', 'work_mem'];
    ($this->guarded)($pod, $path, '8MB');
    ($this->change)($pod, $path, '8MB');
    expect($this->world->eventually(fn () => $asks() === '8MB', 180))->toBeTrue();
    $generation = ($this->settled)('cluster/db');
    $this->world->removePods(['db-1']);
    expect($this->world->eventually(fn () => $asks() === '8MB', 180))->toBeTrue()->and(($this->get)('cluster/db', '.metadata.generation'))->toBe($generation);
    ($this->undo)(($this->known)('Cluster', 'db'));
    expect($this->world->eventually(fn () => $asks() === '4MB', 180))->toBeTrue();
});

it('edits an app of Kubero in its own resource', function () {
    ($this->needs)('kuberoapps.application.kubero.dev');
    $image = ['repository' => 'nginx', 'tag' => '1.29-alpine', 'pullPolicy' => 'IfNotPresent', 'containerPort' => 80];
    $this->world->outside(['apiVersion' => 'application.kubero.dev/v1alpha1', 'kind' => 'KuberoApp', 'metadata' => ['name' => 'shop', 'namespace' => $this->namespace], 'spec' => [
        'name' => 'shop', 'pipeline' => 'p', 'phase' => 'production', 'deploymentstrategy' => 'docker', 'buildstrategy' => 'plain', 'envVars' => [['name' => 'COLOUR', 'value' => 'red']],
        'image' => $image, 'web' => ['replicaCount' => 1], 'worker' => ['replicaCount' => 0], 'cronjobs' => [], 'addons' => [], 'extraVolumes' => [],
    ]]);
    expect($this->world->eventually(fn () => ($this->get)('deployment', '.items[*].metadata.name') !== '', 180))->toBeTrue();
    $name = explode(' ', ($this->get)('deployment', '.items[*].metadata.name'))[0];
    $shown = fn (): string => ($this->get)("deployment/$name", '.spec.template.spec.containers[0].env[?(@.name=="COLOUR")].value');
    $deployment = ($this->known)('Deployment', $name);
    $editor = ($this->edit)($deployment);
    expect([$editor->target()->route, $editor->target()->object->kind])->toBe([EditRoute::Operator, 'KuberoApp'])->and($shown())->toBe('red');
    $path = ['spec', 'envVars', 0, 'value'];
    ($this->guarded)($deployment, $path, 'blue');
    ($this->change)($deployment, $path, 'blue');
    expect($this->world->eventually(fn () => $shown() === 'blue', 180))->toBeTrue();
    $generation = ($this->settled)("deployment/$name");
    ($this->kubectl)('delete', "deployment/$name");
    expect($this->world->eventually(fn () => rescue($shown, '', false) === 'blue', 240))->toBeTrue();
    ($this->undo)(($this->known)('KuberoApp', 'shop'));
    expect($this->world->eventually(fn () => $shown() === 'red', 180))->toBeTrue()->and((int) $generation)->toBeGreaterThan(0);
});

it('edits the values of a Helm release, and a direct change lasts until the next', function () {
    $chart = sys_get_temp_dir().'/'.$this->namespace;
    File::makeDirectory("$chart/templates", recursive: true);
    File::put("$chart/Chart.yaml", "apiVersion: v2\nname: web\nversion: 1.0.0\n");
    File::put("$chart/values.yaml", "replicas: 1\nfolder: /\n");
    File::put("$chart/templates/web.yaml", "apiVersion: apps/v1\nkind: Deployment\nmetadata:\n  name: web\nspec:\n  replicas: {{ .Values.replicas }}\n  selector: {matchLabels: {app: web}}\n  template:\n    metadata: {labels: {app: web}}\n    spec:\n      terminationGracePeriodSeconds: 0\n      containers:\n      - name: main\n        image: busybox\n        workingDir: {{ .Values.folder }}\n        command: [sleep, '3600']\n");
    try {
        Process::timeout(240)->env(['KUBECONFIG' => getenv('KUBERNETES_CONTRACT_KUBECONFIG')])->run(['helm', 'install', 'web', $chart, '-n', $this->namespace, '--wait', '--timeout', '3m'])->throw();
    } finally {
        File::deleteDirectory($chart);
    }
    $object = ($this->known)('Deployment', 'web');
    $pod = ($this->known)('Pod', 'web-%');
    $release = fn (): EditRelease => EditRelease::for($this->user, $this->team->id, $pod);
    $run = function (KubernetesOperation $operation, ?string $values): void {
        (new ChangeKubernetesReleaseJob(KubernetesRevision::query()->where('kubernetes_operation_id', $operation->id)->sole(), $values))->handle($this->world->gateway);
        expect([$operation->fresh()->status, $operation->fresh()->message])->toBe(['finished', $operation->fresh()->message]);
    };
    $upgrade = function (string $values) use ($release, $run): void {
        $revision = $release()->release()->revision;
        $run($release()->apply($values, $revision, $release()->review($values, $revision)->consent()), $values);
    };
    $folder = fn (): string => ($this->get)('deployment/web', '.spec.template.spec.containers[0].workingDir');
    expect(($this->edit)($pod)->target()->route)->toBe(EditRoute::Helm)->and(($this->edit)($pod)->target()->note())->toContain('the next Helm upgrade replaces it')
        ->and(($this->code)(fn () => $release()->review("folder: /tmp\n", 7)))->toBe(ErrorCode::Conflict);
    ($this->guarded)($object, ['spec', 'replicas'], 2);
    $upgrade("folder: /tmp\n");
    $first = ($this->last)();
    expect([$folder(), $release()->release()->revision])->toBe(['/tmp', 2]);
    $this->world->removePods(array_keys($this->world->pods()));
    ($this->kubectl)('rollout', 'status', 'deployment/web', '--timeout=180s');
    expect($folder())->toBe('/tmp');

    $object = ($this->known)('Deployment', 'web');
    $pod = $object;
    ($this->change)($object, ['spec', 'template', 'spec', 'containers', 0, 'workingDir'], '/var');
    expect($folder())->toBe('/var');
    $upgrade("folder: /tmp\nreplicas: 2\n");
    expect([$folder(), ($this->get)('deployment/web', '.spec.replicas')])->toBe(['/tmp', '2']);

    $run($release()->undo(($this->last)(), $release()->reviewUndo(($this->last)())->consent()), null);
    expect(($this->get)('deployment/web', '.spec.replicas'))->toBe('1')->and($first->route)->toBe(EditRoute::Helm);
    $other = Team::factory()->create();
    expect(($this->code)(fn () => EditRelease::for(AccessWorld::user($other), $other->id, $object)))->toBe(ErrorCode::NotFound);
});

it('changes what a GitOps controller deploys in its repository, and directly only while it is paused', function (string $controller) {
    ($this->needs)($controller === 'Argo CD' ? 'applications.argoproj.io' : 'kustomizations.kustomize.toolkit.fluxcd.io');
    $host = "git.$this->namespace.svc.cluster.local";
    $file = fn (int $replicas, string $folder = '/'): string => json_encode(array_replace_recursive(($this->deployment)('web'), ['spec' => ['replicas' => $replicas, 'template' => ['spec' => ['containers' => [['workingDir' => $folder]]]]]]), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    $config = "server.modules=(\"mod_alias\",\"mod_setenv\",\"mod_cgi\")\nserver.document-root=\"/srv\"\nserver.port=80\nalias.url=(\"/acme\"=>\"/usr/libexec/git-core/git-http-backend\")\nsetenv.add-environment=(\"GIT_PROJECT_ROOT\"=>\"/srv\",\"GIT_HTTP_EXPORT_ALL\"=>\"1\")\ncgi.assign=(\"\"=>\"\")\n";
    $start = 'apk add -q git git-daemon lighttpd && git init -q --bare -b main /srv/deploy.git && git config --system safe.directory "*" && git clone -q /srv/deploy.git /work 2>/dev/null; echo "$CONFIG" > /lighttpd.conf && touch /ready && exec lighttpd -D -f /lighttpd.conf';
    $this->world->outsideAll([
        ['apiVersion' => 'v1', 'kind' => 'Pod', 'metadata' => ['name' => 'git', 'namespace' => $this->namespace, 'labels' => ['app' => 'git']], 'spec' => ['terminationGracePeriodSeconds' => 0, 'containers' => [['name' => 'main', 'image' => 'alpine:3.22',
            'command' => ['sh', '-c', $start], 'env' => [['name' => 'CONFIG', 'value' => $config]], 'readinessProbe' => ['tcpSocket' => ['port' => 80], 'periodSeconds' => 1]]]]],
        ['apiVersion' => 'v1', 'kind' => 'Service', 'metadata' => ['name' => 'git', 'namespace' => $this->namespace], 'spec' => ['selector' => ['app' => 'git'], 'ports' => [['port' => 80]]]],
    ]);
    ($this->kubectl)('wait', '--for=condition=Ready', 'pod/git', '--timeout=200s');
    $push = fn (string $text): string => ($this->kubectl)('exec', 'git', '--', 'sh', '-c', 'mkdir -p /work/apps && cd /work && echo "$0" | base64 -d > apps/web.yaml && git add . && git -c user.name=t -c user.email=t@example.com commit -qm x && git push -q origin HEAD:main', base64_encode($text));
    $push($file(1));
    $name = $this->namespace;
    $isArgo = $controller === 'Argo CD';
    $kind = $isArgo ? "application.argoproj.io/$name" : "kustomization.kustomize.toolkit.fluxcd.io/$name";
    $home = $isArgo ? 'argocd' : 'flux-system';
    $auto = ['prune' => true, 'selfHeal' => true];
    $this->world->outsideAll($isArgo ? [
        ['apiVersion' => 'argoproj.io/v1alpha1', 'kind' => 'Application', 'metadata' => ['name' => $name, 'namespace' => $home], 'spec' => ['project' => 'default', 'destination' => ['server' => 'https://kubernetes.default.svc', 'namespace' => $this->namespace],
            'source' => ['repoURL' => "http://$host/acme/deploy.git", 'targetRevision' => 'HEAD', 'path' => 'apps'], 'syncPolicy' => ['automated' => $auto]]],
    ] : [
        ['apiVersion' => 'source.toolkit.fluxcd.io/v1', 'kind' => 'GitRepository', 'metadata' => ['name' => $name, 'namespace' => $home], 'spec' => ['url' => "http://$host/acme/deploy.git", 'ref' => ['branch' => 'main'], 'interval' => '10s']],
        ['apiVersion' => 'kustomize.toolkit.fluxcd.io/v1', 'kind' => 'Kustomization', 'metadata' => ['name' => $name, 'namespace' => $home], 'spec' => ['path' => './apps', 'prune' => true, 'interval' => '10s', 'sourceRef' => ['kind' => 'GitRepository', 'name' => $name]]],
    ]);
    $patch = fn (array $with) => $this->world->kubectl(['patch', $kind, '-n', $home, '--type=merge', '-p', json_encode($with)]);
    $now = function () use ($patch, $isArgo): void {
        if ($isArgo) {
            $patch(['metadata' => ['annotations' => ['argocd.argoproj.io/refresh' => 'hard']]]);
        }
    };
    $pause = fn (bool $is) => $patch(['spec' => $isArgo ? ['syncPolicy' => ['automated' => $is ? null : $auto]] : ['suspend' => $is]]);
    $live = fn (string $path): string => rescue(fn () => ($this->get)('deployment/web', $path), '', false);
    $becomes = fn (string $path, string $value): bool => (bool) $this->world->eventually(function () use ($live, $path, $value, $now): bool {
        $now();
        usleep(800_000);

        return $live($path) === $value;
    }, 180);
    try {
        expect($becomes('.spec.replicas', '1'))->toBeTrue();
        $folder = '.spec.template.spec.containers[0].workingDir';
        $object = $this->world->eventually(function (): ?KubernetesObject {
            $object = ($this->known)('Deployment', 'web');

            return in_array($object->claimed_by, ['Argo CD', 'Flux'], true) ? $object : null;
        });
        GitWorld::app($this->team)->update(['html_url' => "http://$host"]);
        $github = FakeGithub::fake();
        $github->put('apps/web.yaml', $file(1));
        $git = fn (): EditGit => EditGit::for($this->user, $this->team->id, $object);
        expect(($this->edit)($object)->target()->route)->toBe(EditRoute::Git)->and([$git()->source->controller, $git()->source->isPaused, $git()->files()])->toBe([$controller, false, ['apps/web.yaml']]);
        $other = Team::factory()->create();
        expect(($this->code)(fn () => EditGit::for(AccessWorld::user($other), $other->id, $object)))->toBe(ErrorCode::NotFound)
            ->and(($this->code)(fn () => ($this->change)($object, ['spec', 'replicas'], 3)))->toBe(ErrorCode::Refused)
            ->and(($this->code)(fn () => $git()->review('apps/web.yaml', sha1('old'), $file(2))))->toBe(ErrorCode::Conflict);

        // A pull request changes nothing until it is merged, and then the controller takes it over once.
        $seen = $git()->open('apps/web.yaml');
        $generation = (int) $live('.metadata.generation');
        expect($git()->propose($seen->path, $seen->sha, $file(2), '')->status)->toBe('finished')->and($live('.spec.replicas'))->toBe('1');
        $edit = ($this->last)();
        $push($github->read($github->pulls[1]['head'], 'apps/web.yaml'));
        $github->merge(1);
        expect($becomes('.spec.replicas', '2'))->toBeTrue()->and((int) ($this->settled)('deployment/web', 15))->toBe($generation + 1);
        $this->world->removePods(array_filter(array_keys($this->world->pods()), fn (string $pod): bool => str_starts_with($pod, 'web-')));
        ($this->kubectl)('rollout', 'status', 'deployment/web', '--timeout=180s');
        expect($live('.spec.replicas'))->toBe('2');

        // While it is paused a direct change stays, and after that it is gone.
        $pause(true);
        expect($this->world->eventually(fn (): bool => $git()->source->isPaused))->toBeTrue();
        ($this->change)($object, ['spec', 'template', 'spec', 'containers', 0, 'workingDir'], '/tmp');
        sleep(12);
        expect($live($folder))->toBe('/tmp');
        $pause(false);
        expect($becomes($folder, '/'))->toBeTrue();

        expect($git()->reviewUndo($edit))->toBe('revert')->and($git()->undo($edit)->status)->toBe('finished');
        $push($github->read($github->pulls[2]['head'], 'apps/web.yaml'));
        expect($becomes('.spec.replicas', '1'))->toBeTrue();
    } finally {
        rescue(fn () => $this->world->kubectl(['delete', $kind, '-n', $home, '--ignore-not-found']), report: false);
        rescue(fn () => $isArgo || $this->world->kubectl(['delete', "gitrepository.source.toolkit.fluxcd.io/$name", '-n', $home, '--ignore-not-found']), report: false);
    }
})->with(['Argo CD', 'Flux']);

it('edits a static pod in its file, also while the pod is gone', function () {
    $ssh = getenv('KUBERNETES_CONTRACT_NODE_SSH') ?: $this->markTestSkipped('KUBERNETES_CONTRACT_NODE_SSH is a command that logs in to the node.');
    $shell = new class($ssh) extends NodeShell
    {
        public function __construct(private readonly string $ssh) {}

        public function run(Server $server, string $script): string
        {
            return Process::timeout(60)->input($script)->run("$this->ssh sh")->throw()->output();
        }
    };
    app()->instance(NodeShell::class, $shell);
    $server = new Server;
    $file = "/var/lib/rancher/k3s/agent/pod-manifests/$this->namespace.yaml";
    $pod = ['apiVersion' => 'v1', 'kind' => 'Pod', 'metadata' => ['name' => 'proxy', 'namespace' => $this->namespace], 'spec' => ['terminationGracePeriodSeconds' => 1, 'containers' => [['name' => 'main', 'image' => 'busybox', 'command' => ['sleep', '3600'], 'workingDir' => '/']]]];
    try {
        $shell->run($server, "mkdir -p \$(dirname $file)\nprintf %s ".base64_encode(json_encode($pod))." | base64 -d > $file\n");
        $node = trim($this->world->kubectl(['get', 'node', '-o', 'jsonpath={.items[0].metadata.name}']));
        $address = trim($this->world->kubectl(['get', 'node', '-o', 'jsonpath={.items[0].status.addresses[0].address}']));
        Server::factory()->create(['ip' => $address, 'team_id' => $this->team->id, 'private_key_id' => PrivateKey::factory()->create(['team_id' => $this->team->id])->id]);
        $folder = fn (): string => rescue(fn () => ($this->get)("pod/proxy-$node", '.spec.containers[0].workingDir'), '', false);
        $is = fn (string $value) => $this->world->eventually(fn () => $folder() === $value, 120);
        expect($is('/'))->toBeTrue();
        $object = ($this->known)('Pod', "proxy-$node");
        expect(($this->edit)($object)->target()->route)->toBe(EditRoute::StaticPod);
        $path = ['spec', 'containers', 0, 'workingDir'];
        ($this->guarded)($object, $path, '/tmp');
        ($this->change)($object, $path, '/tmp');
        expect($is('/tmp'))->toBeTrue();
        $this->world->removePods(["proxy-$node"]);
        expect($is('/tmp'))->toBeTrue();
        // Not even a pod is left of this one, and the undo still finds its file.
        $object = ($this->known)('Pod', "proxy-$node");
        ($this->change)($object, ['spec', 'nodeSelector'], (object) ['is' => 'nowhere']);
        $broken = ($this->known)('Pod', "proxy-$node");
        ($this->undo)($broken);
        expect($is('/tmp'))->toBeTrue();
    } finally {
        $shell->run($server, "rm -f $file\n");
    }
});
