<?php

use App\Actions\Kubernetes\CreateDatabase;
use App\Actions\Kubernetes\CreateStack;
use App\Actions\Kubernetes\DeleteDatabase;
use App\Actions\Kubernetes\DeployDatabase;
use App\Actions\Kubernetes\ImportDatabase;
use App\Actions\Kubernetes\ManageBackup;
use App\Actions\Kubernetes\ManageExternalSecret;
use App\Actions\Kubernetes\ManageScheduledTask;
use App\Actions\Kubernetes\MigrateWorkload;
use App\Actions\Kubernetes\SaveDatabase;
use App\Models\InstanceSettings;
use App\Models\KubernetesWorkload;
use App\Models\S3Storage;
use App\Models\ScheduledDatabaseBackup;
use App\Models\Team;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\Database\DatabaseEngine;
use App\Services\Kubernetes\Deploy\WorkloadRenderer;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\Stack\StackRenderer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Kubernetes\AccessWorld;
use Tests\Support\Kubernetes\DeployWorld;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::forceCreate(['id' => 0, 'is_kubernetes_enabled' => true, 'is_api_enabled' => true]);
    $this->w = new DeployWorld(['name' => 'v-app']);
    foreach ([['cert-manager.io/v1', 'certificates', 'Certificate'], ['postgresql.cnpg.io/v1', 'clusters', 'Cluster'], ['snapshot.storage.k8s.io/v1', 'volumesnapshots', 'VolumeSnapshot'], ['external-secrets.io/v1beta1', 'externalsecrets', 'ExternalSecret']] as $k) {
        $this->w->fake->kind(...$k);
    }
    Queue::fake();
    app()->forgetScopedInstances();
    $this->be($this->w->user);
    session(['currentTeam' => $this->w->team]);
    $this->api = function (string $method, string $path, array $data = [], array $abilities = ['*']) {
        $user = AccessWorld::user($this->w->team, 'owner');
        session(['currentTeam' => $this->w->team]);
        $token = $user->createToken('t', $abilities)->plainTextToken;
        app('auth')->forgetGuards();
        app()->forgetScopedInstances();

        return $this->withToken($token)->json($method, $path, $data);
    };
    $this->db = fn (string $engine = 'postgresql', array $a = []) => CreateDatabase::run($this->w->user, $this->w->environment, $this->w->cluster, 'shop', $engine, ['name' => 'd-'.Str::lower(Str::random(6)), ...$a]);
    $this->obj = fn (string $v, string $k, string $n) => $this->w->fake->get(new ObjectRef($v, $k, $n, 'shop'));
    $this->state = fn (string $v, string $k, string $n, array $s) => $this->w->fake->change(new ObjectRef($v, $k, $n, 'shop'), fn (array $o) => [...$o, 'status' => $s]);
    $this->s3 = S3Storage::forceCreate(['uuid' => (string) Str::uuid(), 'team_id' => $this->w->team->id, 'name' => 's3', 'endpoint' => 'https://s3.example.test', 'bucket' => 'bk', 'region' => 'us-east-1', 'key' => 'KEYX', 'secret' => 'SECX']);
});

it('validates credentials', function () {
    foreach ([['username' => "a'; DROP"], ['database' => 'x-y'], ['password' => "a\nb"], ['password' => "a\0b"]] as $c) {
        expect(fn () => ($this->db)('postgresql', ['credentials' => $c]))->toThrow(KubernetesException::class);
        $db = ($this->db)();
        expect(fn () => SaveDatabase::run($this->w->user, $db, ['credentials' => $c]))->toThrow(KubernetesException::class);
    }
    expect(($this->db)('postgresql', ['credentials' => ['username' => 'bob']])->credentials['username'])->toBe('bob');
    ($this->api)('PATCH', '/api/v1/kubernetes/databases/'.$db->uuid, ['credentials' => ['username' => 'a b']])->assertStatus(422);
    $body = ['project_uuid' => $this->w->environment->project->uuid, 'environment_uuid' => $this->w->environment->uuid, 'cluster_uuid' => $this->w->cluster->uuid, 'namespace' => 'shop', 'engine' => 'postgresql', 'name' => 'api-db'];
    ($this->api)('POST', '/api/v1/kubernetes/databases', [...$body, 'credentials' => ['username' => 'a b']])->assertStatus(422);
    $r = ($this->api)('POST', '/api/v1/kubernetes/databases', [...$body, 'credentials' => ['username' => 'good_one']]);
    expect($r->status())->toBe(201, $r->getContent());
});

it('renders restricted pods, role selectors and a network policy', function (string $engine) {
    $db = ($this->db)($engine, ['ssl_enabled' => $engine === 'postgresql', 'is_public' => true, 'public_port' => 30100, 'public_service_type' => 'NodePort']);
    DeployDatabase::deploy($db, $this->w->user);
    $pod = ($this->obj)('apps/v1', 'StatefulSet', $db->object_name)['spec']['template'];
    $uid = DatabaseEngine::from($engine)->runAsUser($db->image);
    expect($uid)->toBeGreaterThan(0);
    expect($pod['spec']['securityContext'])->toMatchArray(['runAsNonRoot' => true, 'runAsUser' => $uid, 'fsGroup' => $uid, 'seccompProfile' => ['type' => 'RuntimeDefault']]);
    foreach ($pod['spec']['containers'] as $c) {
        expect($c['securityContext'])->toMatchArray(['allowPrivilegeEscalation' => false, 'capabilities' => ['drop' => ['ALL']]]);
    }
    expect($pod['metadata']['labels']['coolify.io/role'])->toBe('database');
    $services = 0;
    $policies = 0;
    foreach ($this->w->fake->objects as $o) {
        $o = (array) $o;
        if (($o['kind'] ?? '') === 'Service' && str_starts_with($o['metadata']['name'], $db->object_name)) {
            expect($o['spec']['selector']['coolify.io/role'])->toBe('database');
            $services++;
        }
        if (($o['kind'] ?? '') === 'NetworkPolicy' && str_contains($o['metadata']['name'], $db->object_name)) {
            expect(json_encode($o))->toContain('"backup"')->toContain('"database-import"');
            $policies++;
        }
    }
    expect($services)->toBeGreaterThanOrEqual(2)->and($policies)->toBe(1);
    if ($engine === 'postgresql') {
        expect(json_encode($pod['spec']['containers'][0], JSON_UNESCAPED_SLASHES))->toContain('ssl=on')->toContain('ssl_cert_file=/etc/coolify-tls/tls.crt')->toContain('ssl_key_file=/etc/coolify-tls/tls.key');
    }
})->with(DatabaseEngine::values());

it('restricts replicas and public ports', function () {
    expect(fn () => ($this->db)('postgresql', ['replicas' => 2]))->toThrow(KubernetesException::class);
    expect(fn () => ($this->db)('mysql', ['replicas' => 2, 'operator_mode' => true]))->toThrow(KubernetesException::class);
    expect(($this->db)('postgresql', ['replicas' => 2, 'operator_mode' => true])->replicas)->toBe(2);
    foreach ([[29999, false], [30000, true], [32767, true], [32768, false]] as [$p, $ok]) {
        $make = fn () => ($this->db)('postgresql', ['is_public' => true, 'public_port' => $p, 'public_service_type' => 'NodePort']);
        $ok ? expect($make()->public_port)->toBe($p) : expect($make)->toThrow(KubernetesException::class);
    }
    foreach ([[0, false], [443, true], [65535, true], [65536, false]] as [$p, $ok]) {
        $make = fn () => ($this->db)('postgresql', ['is_public' => true, 'public_port' => $p, 'public_service_type' => 'LoadBalancer']);
        $ok ? expect($make()->public_port)->toBe($p) : expect($make)->toThrow(KubernetesException::class);
    }
});

it('restarts, rotates TLS and deletes', function () {
    $db = ($this->db)('postgresql', ['ssl_enabled' => true]);
    SaveDatabase::run($this->w->user, $db, ['operator_mode' => true]);
    SaveDatabase::run($this->w->user, $db, ['operator_mode' => false]);
    DeployDatabase::deploy($db->refresh(), $this->w->user);
    $cert = collect($this->w->fake->objects)->firstWhere('kind', 'Certificate');
    $secret = $cert['spec']['secretName'];
    $this->w->fake->put(['apiVersion' => 'v1', 'kind' => 'Secret', 'metadata' => ['name' => $secret, 'namespace' => 'shop']]);
    ($this->api)('POST', "/api/v1/kubernetes/databases/{$db->uuid}/restart")->assertOk();
    $note = ($this->obj)('apps/v1', 'StatefulSet', $db->object_name)['spec']['template']['metadata']['annotations'] ?? [];
    expect(implode(' ', array_keys($note)))->toMatch('/restarted-?at/i');
    DeployDatabase::rotateSsl($db->refresh(), $this->w->user);
    expect(fn () => ($this->obj)('v1', 'Secret', $secret))->toThrow(KubernetesException::class);
    expect(($this->obj)('cert-manager.io/v1', 'Certificate', $cert['metadata']['name']))->not->toBeEmpty();
    expect(fn () => SaveDatabase::run($this->w->user, $db->refresh(), ['operator_mode' => true]))->toThrow(KubernetesException::class);
    DeleteDatabase::run($db->refresh(), $this->w->user, false);
    expect(fn () => ($this->obj)('apps/v1', 'StatefulSet', $db->object_name))->toThrow(KubernetesException::class);
});

it('restarts an operator database', function () {
    $cn = ($this->db)('postgresql', ['replicas' => 2, 'operator_mode' => true]);
    DeployDatabase::deploy($cn, $this->w->user);
    DeployDatabase::restart($cn->refresh(), $this->w->user);
    expect(json_encode(($this->obj)('postgresql.cnpg.io/v1', 'Cluster', $cn->object_name)['metadata']['annotations'] ?? []))->toMatch('/restartedAt/i');
});

it('refuses bad backups', function () {
    $db = ($this->db)();
    $bk = fn (array $a, $t = null) => ManageBackup::create($this->w->user, $t ?? $db, $a);
    $s3 = ['strategy' => 'dump', 's3_storage_uuid' => $this->s3->uuid];
    expect(fn () => $bk(['strategy' => 'dump']))->toThrow(KubernetesException::class);
    expect(fn () => $bk(['strategy' => 'csi_snapshot', 'frequency' => '0 1 * * *']))->toThrow(KubernetesException::class);
    expect(fn () => $bk([...$s3, 'databases_to_backup' => 'a;b']))->toThrow(KubernetesException::class);
    expect(fn () => $bk(['strategy' => 'csi_snapshot', 'pvc_name' => 'other-app-data']))->toThrow(KubernetesException::class);
    expect(fn () => $bk($s3, ($this->db)('surrealdb')))->toThrow(KubernetesException::class);
    expect(ScheduledDatabaseBackup::count())->toBe(0);
    $b = $bk($s3);
    expect(fn () => ManageBackup::update($this->w->user, $b->fresh(), ['s3_storage_uuid' => null]))->toThrow(KubernetesException::class);
    $s = $bk(['strategy' => 'csi_snapshot', 'enabled' => false]);
    expect(fn () => ManageBackup::update($this->w->user, $s, ['enabled' => true]))->toThrow(KubernetesException::class);
});

it('dumps with an init container and an uploader', function (string $engine) {
    if (! DatabaseEngine::from($engine)->supportsDump()) {
        expect(fn () => ManageBackup::create($this->w->user, ($this->db)($engine), ['strategy' => 'dump', 's3_storage_uuid' => $this->s3->uuid]))->toThrow(KubernetesException::class);

        return;
    }
    $db = ($this->db)($engine);
    $b = ManageBackup::create($this->w->user, $db, ['strategy' => 'dump', 's3_storage_uuid' => $this->s3->uuid]);
    $e = ManageBackup::runNow($this->w->user, $b);
    expect($e->status)->toBe('running')->and($e->finished_at)->toBeNull();
    $cron = collect($this->w->fake->objects)->firstWhere('kind', 'CronJob');
    $job = ($this->obj)('batch/v1', 'Job', $e->job_name);
    foreach ([$cron['spec']['jobTemplate']['spec'], $job['spec']] as $i => $spec) {
        $p = $spec['template'];
        expect($p['metadata']['labels']['coolify.io/role'])->toBe('backup');
        expect($p['spec']['securityContext'])->toMatchArray(['runAsNonRoot' => true, 'runAsUser' => 1000, 'seccompProfile' => ['type' => 'RuntimeDefault']]);
        $in = $p['spec']['initContainers'][0];
        expect($in['image'])->toBe($db->image);
        expect(end($in['command']))->toContain('set -euo pipefail')->toContain('/work/dump.gz');
        $up = $p['spec']['containers'][0];
        expect($up['name'])->toBe('uploader')->and($up['image'])->toBe('amazon/aws-cli:2.22.0');
        expect(end($up['command']))->toContain($i ? $e->s3_path : '$(date -u +%Y%m%dT%H%M%SZ).gz')->toContain('/work/dump.gz');
        foreach ([$in, $up] as $c) {
            expect($c['securityContext'])->toMatchArray(['allowPrivilegeEscalation' => false, 'capabilities' => ['drop' => ['ALL']]]);
        }
    }
})->with(DatabaseEngine::values());

it('reconciles backups', function () {
    $db = ($this->db)();
    $b = ManageBackup::create($this->w->user, $db, ['strategy' => 'dump', 's3_storage_uuid' => $this->s3->uuid, 'retention_count' => 2]);
    $e = ManageBackup::runNow($this->w->user, $b);
    expect(ManageBackup::reconcileExecution($e->fresh())->status)->toBe('running');
    $this->w->fake->online = false;
    expect(ManageBackup::reconcileExecution($e->fresh())->status)->toBe('running');
    $this->w->fake->online = true;
    ($this->state)('batch/v1', 'Job', $e->job_name, ['succeeded' => 1, 'completionTime' => '2026-12-01T10:00:00Z']);
    $r = ($this->api)('GET', "/api/v1/kubernetes/databases/{$db->uuid}/backups/{$b->uuid}/executions")->assertOk()->assertJsonPath('0.status', 'success');
    expect($r->getContent())->not->toContain('KEYX')->not->toContain('SECX')->not->toContain('backupable')->not->toContain('kubeconfig');
    expect($e->fresh()->finished_at)->not->toBeNull();
    $e2 = ManageBackup::runNow($this->w->user, $b);
    ($this->state)('batch/v1', 'Job', $e2->job_name, ['failed' => 1]);
    expect(ManageBackup::reconcileExecution($e2->fresh())->status)->toBe('failed');
    $e3 = ManageBackup::runNow($this->w->user, $b);
    expect($b->executions()->where('status', 'running')->pluck('id')->all())->toBe([$e3->id]);
    expect($b->executions()->count())->toBeLessThanOrEqual(3);
    $s = ManageBackup::create($this->w->user, $db, ['strategy' => 'csi_snapshot', 'enabled' => false]);
    foreach ([[['readyToUse' => true], 'success'], [['error' => ['message' => 'boom']], 'failed'], [['readyToUse' => false], 'running']] as [$st, $want]) {
        $x = ManageBackup::runNow($this->w->user, $s->fresh());
        expect($x->status)->toBe('running');
        ($this->state)('snapshot.storage.k8s.io/v1', 'VolumeSnapshot', $x->snapshot_name, $st);
        expect(ManageBackup::reconcileExecution($x->fresh())->status)->toBe($want);
    }
});

it('backs up a workload claim read-only', function () {
    $vol = $this->w->workload->volumes()->create(['name' => 'up', 'mount_path' => '/up']);
    $wb = ManageBackup::create($this->w->user, $this->w->workload, ['strategy' => 'dump', 's3_storage_uuid' => $this->s3->uuid]);
    $we = ManageBackup::runNow($this->w->user, $wb);
    $spec = ($this->obj)('batch/v1', 'Job', $we->job_name)['spec']['template']['spec'];
    expect($spec['volumes'][0]['persistentVolumeClaim'])->toBe(['claimName' => $vol->claimName(), 'readOnly' => true]);
    expect($spec['initContainers'][0]['image'])->toBe('alpine:3.20');
    expect(collect($spec['initContainers'][0]['volumeMounts'])->firstWhere('mountPath', '/backup-source')['readOnly'])->toBeTrue();
    ($this->state)('batch/v1', 'Job', $we->job_name, ['succeeded' => 1]);
    ($this->api)('GET', "/api/v1/kubernetes/applications/{$this->w->workload->uuid}/volume-backups/{$wb->uuid}/executions")->assertOk()->assertJsonPath('0.status', 'success');
});

it('keeps another team out', function () {
    $db = ($this->db)();
    $b = ManageBackup::create($this->w->user, $db, ['strategy' => 'csi_snapshot', 'enabled' => false]);
    $other = AccessWorld::user(Team::factory()->create());
    expect(fn () => ManageBackup::create($other, $db, ['strategy' => 'csi_snapshot', 'enabled' => false]))->toThrow(Exception::class);
    expect(fn () => ManageBackup::runNow($other, $b))->toThrow(Exception::class);
    expect(fn () => ManageBackup::update($other, $b, ['enabled' => false]))->toThrow(Exception::class);
    expect(fn () => ManageBackup::delete($other, $b))->toThrow(Exception::class);
    expect(fn () => DeployDatabase::deploy($db, $other))->toThrow(Exception::class);
    expect(fn () => ImportDatabase::run($other, $db, ['source_type' => 's3', 's3_storage_uuid' => $this->s3->uuid, 'source_path' => 'x.gz']))->toThrow(Exception::class);
    expect(fn () => ManageScheduledTask::create($other, $db, ['name' => 'n', 'command' => 'id', 'frequency' => '* * * * *']))->toThrow(Exception::class);
});

it('imports safely with separate S3 fetch and engine guards', function () {
    $run = fn ($db, array $a) => ImportDatabase::run($this->w->user, $db, ['source_type' => 's3', 's3_storage_uuid' => $this->s3->uuid, 'source_path' => 'b/x.gz', ...$a]);
    foreach (['redis', 'valkey', 'keydb', 'dragonfly'] as $e) {
        expect(fn () => $run(($this->db)($e), []))->toThrow(KubernetesException::class);
    }
    $mongo = ($this->db)('mongodb');
    $cur = $mongo->credentials['database'];
    $job = ($this->obj)('batch/v1', 'Job', $run($mongo, ['target_database' => 'fresh'])->job_name);
    $c = $job['spec']['template']['spec'];
    $cmd = end($c['containers'][0]['command']);
    expect($cmd)->toContain("--nsFrom='{$cur}.*'")->toContain("--nsTo='fresh.*'")->toContain('/work/import.gz');
    expect($c['initContainers'][0]['image'])->toBe('amazon/aws-cli:2.22.0');
    expect(end($c['initContainers'][0]['command']))->toContain('/work/import.gz');
    expect($cmd)->not->toContain('aws s3');
    expect(json_encode($c['containers'][0]))->not->toContain('-s3"');
    expect($c['securityContext'])->toMatchArray(['runAsNonRoot' => true, 'runAsUser' => 1000]);
    expect($job['spec']['template']['metadata']['labels']['coolify.io/role'])->toBe('database-import');
    $src = $run($mongo, ['target_database' => 'fresh', 'source_database' => 'srcdb']);
    expect(json_encode(($this->obj)('batch/v1', 'Job', $src->job_name), JSON_UNESCAPED_SLASHES))->toContain('srcdb.*');
    expect(fn () => $run($mongo, ['target_database' => 'f', 'source_database' => "a'b"]))->toThrow(KubernetesException::class);
    $pg = ($this->db)();
    expect(fn () => ImportDatabase::run($this->w->user, $pg, ['source_type' => 'upload', 'source_path' => 'a.gz']))->toThrow(KubernetesException::class);
    $cmd = json_encode(($this->obj)('batch/v1', 'Job', $run($pg, ['target_database' => 'fresh'])->job_name));
    expect($cmd)->toContain('fresh')->toContain('ON_ERROR_STOP=1');
});

it('runs scheduled tasks with real env secret name and reconciles status', function () {
    $w = $this->w->workload;
    $w->environment_variables()->create(['key' => 'A', 'value' => 'b', 'is_preview' => false, 'is_runtime' => true, 'is_buildtime' => false]);
    $w = $w->fresh();
    $renderer = new WorkloadRenderer($w->spec());
    $env = $renderer->envSecretName();
    expect($env)->not->toBeNull();
    expect(collect($renderer->all())->where('kind', 'Secret')->pluck('metadata.name'))->toContain($env);
    $t = ManageScheduledTask::create($this->w->user, $w, ['name' => 'n', 'command' => 'echo hi', 'frequency' => '* * * * *', 'execution_mode' => 'cronjob']);
    $e = ManageScheduledTask::execute($this->w->user, $t, $w);
    expect($e->status)->toBe('running')->and($e->finished_at)->toBeNull();
    $name = collect($this->w->fake->objects)->where('kind', 'Job')->last()['metadata']['name'];
    expect(json_encode(($this->obj)('batch/v1', 'Job', $name)))->toContain($env)->toContain('scheduled-task');
    expect(ManageScheduledTask::reconcileExecution($e->fresh())->status)->toBe('running');
    ($this->state)('batch/v1', 'Job', $name, ['conditions' => [['type' => 'Failed', 'status' => 'True', 'message' => 'BackoffLimitExceeded']]]);
    $x = ManageScheduledTask::reconcileExecution($e->fresh());
    expect($x->status)->toBe('failed')->and($x->finished_at)->not->toBeNull();
    $db = ($this->db)();
    $t2 = ManageScheduledTask::create($this->w->user, $db, ['name' => 'n2', 'command' => 'echo hi', 'frequency' => '* * * * *', 'execution_mode' => 'cronjob']);
    $e2 = ManageScheduledTask::execute($this->w->user, $t2, $db);
    $name = collect($this->w->fake->objects)->where('kind', 'Job')->pluck('metadata.name')->first(fn ($n) => str_contains((string) $e2->message, $n));
    ($this->state)('batch/v1', 'Job', $name, ['succeeded' => 1]);
    expect(ManageScheduledTask::reconcileExecution($e2->fresh())->status)->toBe('success');
});

it('refuses a migration that deletes the source', function () {
    $before = KubernetesWorkload::count();
    expect(fn () => MigrateWorkload::run($this->w->user, $this->w->workload, $this->w->environment, $this->w->cluster, 'shop', 'copy', false, true))->toThrow(KubernetesException::class);
    expect(KubernetesWorkload::count())->toBe($before)->and($this->w->workload->fresh()->deleting_at)->toBeNull();
    MigrateWorkload::run($this->w->user, $this->w->workload, $this->w->environment, $this->w->cluster, 'shop', 'copy', false, false);
    expect(KubernetesWorkload::count())->toBe($before + 1);
});

it('gates secrets on read:sensitive', function () {
    $db = ($this->db)();
    $refs = [['secretKey' => 'PW', 'remoteKey' => 'vaultpath', 'property' => 'propx']];
    foreach ([$db, $this->w->workload] as $t) {
        ManageExternalSecret::save($this->w->user, $t, ['secret_store_name' => 'st', 'remote_refs' => $refs]);
    }
    foreach (["/api/v1/kubernetes/databases/{$db->uuid}", "/api/v1/kubernetes/applications/{$this->w->workload->uuid}"] as $u) {
        $low = ($this->api)('GET', "$u/external-secrets", [], ['read'])->assertOk()->getContent();
        expect($low)->toContain('PW')->not->toContain('vaultpath')->not->toContain('propx');
        expect(($this->api)('GET', "$u/external-secrets", [], ['read', 'read:sensitive'])->assertOk()->getContent())->toContain('vaultpath');
        $post = ($this->api)('POST', "$u/external-secrets", ['secret_store_name' => 'st2', 'remote_refs' => $refs], ['write']);
        expect($post->status())->toBeLessThan(300, $post->getContent());
        expect($post->getContent())->not->toContain('vaultpath');
    }
    ($this->api)('GET', "/api/v1/kubernetes/databases/{$db->uuid}", [], ['read'])->assertOk()->assertJsonPath('internal_url', null);
    expect(($this->api)('GET', "/api/v1/kubernetes/databases/{$db->uuid}", [], ['read', 'read:sensitive'])->json('internal_url'))->toContain('postgres');
});

it('refuses unsupported compose directives', function (string $bad) {
    expect(fn () => StackRenderer::plan("services:\n  a:\n    image: alpine\n$bad\n", [], false, 'shop'))->toThrow(RuntimeException::class);
})->with([
    '    env_file: .env', '    secrets: [a]', '    configs: [a]', "    volumes:\n      - ./data:/d", "    volumes:\n      - ~/data:/d",
    "    volumes:\n      - /srv/x:/d", "    volumes:\n      - \${D:-./x}:/d", "    volumes:\n      - type: bind\n        source: ./x\n        target: /d",
    "secrets:\n  s:\n    file: ./s", "configs:\n  s:\n    file: ./s", "volumes:\n  s:\n    driver_opts:\n      type: none\n      o: bind\n      device: /etc",
]);

it('fills service addresses and shares one claim between stack services', function () {
    $p = fn (string $y, array $v = [], ?string $ns = 'shop') => StackRenderer::plan($y, $v, false, $ns);
    $ok = $p("services:\n  web-app:\n    image: alpine\n    ports: ['8080:80']\n    volumes:\n      - /etc/localtime:/etc/localtime:ro\n      - v:/d\n    environment:\n      - SERVICE_URL_WEB_APP\n      - SERVICE_FQDN_WEB_APP_3000\n      - U=\${SERVICE_URL_WEB_APP}/x\nvolumes:\n  v: {}\n");
    $env = $ok['services'][0]['environment'];
    expect($env['SERVICE_URL_WEB_APP'])->toBe('http://web-app.shop.svc.cluster.local:80');
    expect($env['U'])->toBe('http://web-app.shop.svc.cluster.local:80/x');
    expect($env['SERVICE_FQDN_WEB_APP_3000'])->toBe('web-app.shop.svc.cluster.local:3000');
    expect($ok['services'][0]['ports'])->toBe([80, 3000]);

    $stack = CreateStack::run($this->w->user, $this->w->environment, $this->w->cluster, 'shop', "services:\n  one:\n    image: alpine\n    depends_on: [two]\n    volumes: ['sh:/d', 'own:/o']\n  two:\n    image: alpine\n    volumes: ['sh:/d']\nvolumes:\n  sh: {}\n  own: {}\n");
    $w = $stack->workloads()->get()->keyBy('stack_service_name');
    $owner = $w['two']->volumes()->where('mount_path', '/d')->sole();
    $user = $w['one']->volumes()->where('mount_path', '/d')->sole();
    expect($owner->claim)->toBeNull()->and($user->claim)->toBe($owner->claimName());
    expect($w['one']->volumes()->where('mount_path', '/o')->sole()->claim)->toBeNull();
    $pvc = collect((new WorkloadRenderer($w['two']->spec()))->all())->where('kind', 'PersistentVolumeClaim')->sole();
    expect($pvc['metadata']['labels']['coolify.io/stack'])->toBe($stack->uuid);
});
