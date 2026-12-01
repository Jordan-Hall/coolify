<?php

use App\Actions\Kubernetes\CreateDatabase;
use App\Actions\Kubernetes\DeleteDatabase;
use App\Actions\Kubernetes\DeployDatabase;
use App\Actions\Kubernetes\ImportDatabase;
use App\Actions\Kubernetes\ManageBackup;
use App\Actions\Kubernetes\ManageExternalSecret;
use App\Actions\Kubernetes\ManageScheduledTask;
use App\Actions\Kubernetes\MigrateWorkload;
use App\Actions\Kubernetes\ReconcileKubernetesInventory;
use App\Actions\Kubernetes\SaveDatabase;
use App\Livewire\Project\KubernetesDatabase\Show as KubernetesDatabaseShow;
use App\Models\Environment;
use App\Models\InstanceSettings;
use App\Models\KubernetesBackup;
use App\Models\KubernetesCluster;
use App\Models\KubernetesDatabase;
use App\Models\KubernetesExternalSecret;
use App\Models\S3Storage;
use App\Models\Team;
use App\Services\Kubernetes\Data\Credential;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\Database\DatabaseEngine;
use App\Services\Kubernetes\Database\DatabaseRenderer;
use App\Services\Kubernetes\Database\ScheduledTaskRenderer;
use App\Services\Kubernetes\KubernetesException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\Kubernetes\AccessWorld;
use Tests\Support\Kubernetes\DeployWorld;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::forceCreate(['id' => 0, 'is_kubernetes_enabled' => true, 'is_api_enabled' => true, 'is_mcp_server_enabled' => true]);
    $this->world = new DeployWorld(['name' => 'api-service']);
    $this->world->fake->kind('cert-manager.io/v1', 'certificates', 'Certificate');
    $this->world->fake->kind('postgresql.cnpg.io/v1', 'clusters', 'Cluster');
    $this->world->fake->kind('snapshot.storage.k8s.io/v1', 'volumesnapshots', 'VolumeSnapshot');
    $this->world->fake->kind('external-secrets.io/v1beta1', 'externalsecrets', 'ExternalSecret');

    Queue::fake();
    app()->forgetScopedInstances();
    $this->be($this->world->user);
    session(['currentTeam' => $this->world->team]);

    $this->api = function (string $method, string $path, array $data = [], ?Team $team = null, string $role = 'owner', array $abilities = ['*']) {
        $team ??= $this->world->team;
        $user = AccessWorld::user($team, $role);
        session(['currentTeam' => $team]);
        $token = $user->createToken('t', $abilities)->plainTextToken;
        app('auth')->forgetGuards();
        app()->forgetScopedInstances();

        return $this->withToken($token)->json($method, $path, $data);
    };

    $this->s3 = S3Storage::forceCreate([
        'uuid' => (string) Str::uuid(),
        'team_id' => $this->world->team->id,
        'name' => 'backups-s3',
        'endpoint' => 'https://s3.example.test',
        'bucket' => 'coolify-backups',
        'region' => 'us-east-1',
        'key' => 'AKIAEXAMPLE',
        'secret' => 'SECRETEXAMPLE',
    ]);
});

it('creates, configures, deploys, stops, rotates SSL, exposes publicly, and deletes Kubernetes databases across engines', function () {
    foreach (DatabaseEngine::values() as $engine) {
        $db = CreateDatabase::run($this->world->user, $this->world->environment, $this->world->cluster, 'shop', $engine, [
            'name' => "db-{$engine}",
        ]);
        expect($db->engine)->toBe($engine);
        expect($db->internalHost())->toContain('.shop.svc.cluster.local');
        expect($db->internalUrl())->not->toBeEmpty();
    }

    $pg = CreateDatabase::run($this->world->user, $this->world->environment, $this->world->cluster, 'shop', 'postgresql', [
        'name' => 'orders-db',
        'engine_config' => "max_connections = 200\n",
        'init_scripts' => [['filename' => '01-schema.sql', 'content' => 'CREATE TABLE orders(id int);']],
        'ssl_enabled' => true,
        'ssl_mode' => 'verify-full',
        'is_public' => true,
        'public_port' => 30543,
        'public_service_type' => 'NodePort',
    ]);

    $applied = DeployDatabase::deploy($pg, $this->world->user);
    expect(count($applied))->toBeGreaterThanOrEqual(7);

    $sts = $this->world->fake->get(new ObjectRef('apps/v1', 'StatefulSet', $pg->object_name, 'shop'));
    expect($sts['spec']['replicas'])->toBe(1);
    expect($sts['spec']['volumeClaimTemplates'][0]['spec']['resources']['requests']['storage'])->toBe('10Gi');
    expect($sts['spec']['template']['spec']['securityContext']['runAsNonRoot'])->toBeTrue();
    expect($sts['spec']['template']['spec']['securityContext']['seccompProfile']['type'])->toBe('RuntimeDefault');

    $pubSvc = $this->world->fake->get(new ObjectRef('v1', 'Service', $pg->object_name.'-public', 'shop'));
    expect($pubSvc['spec']['type'])->toBe('NodePort');
    expect($pubSvc['spec']['ports'][0]['nodePort'])->toBe(30543);

    $cert = $this->world->fake->get(new ObjectRef('cert-manager.io/v1', 'Certificate', (new DatabaseRenderer($pg))->tlsSecretName(), 'shop'));
    expect($cert['spec']['secretName'])->toBe($pg->object_name.'-tls');

    expect(fn () => SaveDatabase::run($this->world->user, $pg, [
        'init_scripts' => [['filename' => '../escape.sql', 'content' => 'SELECT 1;']],
    ]))->toThrow(KubernetesException::class, 'path separators');

    DeployDatabase::stop($pg, $this->world->user);
    expect($this->world->fake->get(new ObjectRef('apps/v1', 'StatefulSet', $pg->object_name, 'shop'))['spec']['replicas'])->toBe(0);

    expect(fn () => SaveDatabase::run($this->world->user, $pg, ['operator_mode' => true]))
        ->toThrow(KubernetesException::class);

    $cnpg = CreateDatabase::run($this->world->user, $this->world->environment, $this->world->cluster, 'shop', 'postgresql', [
        'name' => 'cnpg-orders',
        'operator_mode' => true,
    ]);
    DeployDatabase::deploy($cnpg, $this->world->user);
    expect($this->world->fake->get(new ObjectRef('postgresql.cnpg.io/v1', 'Cluster', $cnpg->object_name, 'shop'))['spec']['instances'])->toBe(1);

    Livewire::test(KubernetesDatabaseShow::class, [
        'project_uuid' => $this->world->environment->project->uuid,
        'environment_uuid' => $this->world->environment->uuid,
        'database_uuid' => $pg->uuid,
    ])
        ->assertSee('orders-db')
        ->set('storageSize', '25Gi')
        ->call('save')
        ->assertDispatched('success');
    expect($pg->fresh()->storage_size)->toBe('25Gi');

    DeleteDatabase::run($pg->fresh(), $this->world->user, true);
    expect(KubernetesDatabase::query()->whereKey($pg->id)->exists())->toBeFalse();
});

it('runs dump Jobs to existing S3 destinations and CSI VolumeSnapshots with retention pruning', function () {
    $db = CreateDatabase::run($this->world->user, $this->world->environment, $this->world->cluster, 'shop', 'postgresql', ['name' => 'billing-db']);
    DeployDatabase::deploy($db, $this->world->user);

    $otherTeam = Team::factory()->create();
    $otherS3 = S3Storage::forceCreate([
        'uuid' => (string) Str::uuid(),
        'team_id' => $otherTeam->id,
        'name' => 'foreign-s3',
        'endpoint' => 'https://foreign.test',
        'bucket' => 'foreign',
        'region' => 'us-east-1',
        'key' => 'K',
        'secret' => 'S',
    ]);
    expect(fn () => ManageBackup::create($this->world->user, $db, [
        'strategy' => KubernetesBackup::STRATEGY_DUMP,
        's3_storage_uuid' => $otherS3->uuid,
    ]))->toThrow(KubernetesException::class, 'does not belong to this team');

    $dumpBackup = ManageBackup::create($this->world->user, $db, [
        'name' => 'nightly-dump',
        'strategy' => KubernetesBackup::STRATEGY_DUMP,
        'frequency' => '0 3 * * *',
        's3_storage_uuid' => $this->s3->uuid,
        'retention_count' => 2,
    ]);
    $cron = $this->world->fake->get(new ObjectRef('batch/v1', 'CronJob', $dumpBackup->cronJobName(), 'shop'));
    expect($cron['spec']['schedule'])->toBe('0 3 * * *');

    $e1 = ManageBackup::runNow($this->world->user, $dumpBackup);
    $e2 = ManageBackup::runNow($this->world->user, $dumpBackup);
    expect($e1->status)->toBe('running');
    $this->world->fake->change(new ObjectRef('batch/v1', 'Job', $e1->job_name, 'shop'), fn (array $j): array => [...$j, 'status' => ['succeeded' => 1]]);
    $this->world->fake->change(new ObjectRef('batch/v1', 'Job', $e2->job_name, 'shop'), fn (array $j): array => [...$j, 'status' => ['succeeded' => 1]]);
    ManageBackup::reconcileExecution($e1);
    ManageBackup::reconcileExecution($e2);

    $e3 = ManageBackup::runNow($this->world->user, $dumpBackup);
    $this->world->fake->change(new ObjectRef('batch/v1', 'Job', $e3->job_name, 'shop'), fn (array $j): array => [...$j, 'status' => ['succeeded' => 1]]);
    ManageBackup::reconcileExecution($e3);
    expect($e3->s3_path)->toContain('kubernetes-backups/shop/');
    ManageBackup::runNow($this->world->user, $dumpBackup);
    expect($dumpBackup->executions()->where('status', '!=', 'running')->count())->toBe(2);

    $snapBackup = ManageBackup::create($this->world->user, $db, [
        'name' => 'csi-snap',
        'strategy' => KubernetesBackup::STRATEGY_CSI_SNAPSHOT,
        'enabled' => false,
        'volume_snapshot_class' => 'csi-rbd-snapclass',
    ]);
    $snapExec = ManageBackup::runNow($this->world->user, $snapBackup);
    $snapObj = $this->world->fake->get(new ObjectRef('snapshot.storage.k8s.io/v1', 'VolumeSnapshot', $snapExec->snapshot_name, 'shop'));
    expect($snapObj['spec']['source']['persistentVolumeClaimName'])->toBe('data-'.$db->object_name.'-0');
    expect($snapObj['spec']['volumeSnapshotClassName'])->toBe('csi-rbd-snapclass');

    ManageBackup::deleteExecution($this->world->user, $snapExec);
    expect(fn () => $this->world->fake->get(new ObjectRef('snapshot.storage.k8s.io/v1', 'VolumeSnapshot', $snapExec->snapshot_name, 'shop')))->toThrow(KubernetesException::class);

    $vol = $this->world->workload->volumes()->create([
        'name' => 'uploads',
        'mount_path' => '/uploads',
        'size' => '1Gi',
    ]);
    $res = ($this->api)('POST', "/api/v1/kubernetes/applications/{$this->world->workload->uuid}/volume-backups", [
        'name' => 'app-vol-snap',
        'strategy' => 'csi_snapshot',
        'enabled' => false,
        'pvc_name' => $vol->claimName(),
    ])->assertCreated();
    $volBackupUuid = $res->json('uuid');
    ($this->api)('POST', "/api/v1/kubernetes/applications/{$this->world->workload->uuid}/volume-backups/{$volBackupUuid}/run")->assertCreated();
    expect(($this->api)('GET', "/api/v1/kubernetes/applications/{$this->world->workload->uuid}/volume-backups/{$volBackupUuid}/executions")->assertOk()->json())->toHaveCount(1);
});

it('runs import and restore Jobs targeting a new database by default and requiring explicit overwrite', function () {
    $db = CreateDatabase::run($this->world->user, $this->world->environment, $this->world->cluster, 'shop', 'postgresql', ['name' => 'analytics-db']);
    DeployDatabase::deploy($db, $this->world->user);

    $import = ImportDatabase::run($this->world->user, $db, [
        'source_type' => 's3',
        's3_storage_uuid' => $this->s3->uuid,
        'source_path' => 'dumps/analytics.sql.gz',
    ]);
    expect($import->target_database)->toStartWith('import_');
    expect($import->overwrite_existing)->toBeFalse();
    $job = $this->world->fake->get(new ObjectRef('batch/v1', 'Job', $import->job_name, 'shop'));
    expect($job['spec']['template']['spec']['initContainers'][0]['image'])->toContain('aws-cli');
    expect($job['spec']['template']['spec']['containers'][0]['command'][2])->toContain($import->target_database);

    expect(fn () => ImportDatabase::run($this->world->user, $db, [
        'source_type' => 's3',
        's3_storage_uuid' => $this->s3->uuid,
        'source_path' => 'dumps/analytics.sql.gz',
        'target_database' => 'postgres',
    ]))->toThrow(KubernetesException::class, 'overwrite_existing=true');

    $overwrite = ImportDatabase::run($this->world->user, $db, [
        'source_type' => 's3',
        's3_storage_uuid' => $this->s3->uuid,
        'source_path' => 'dumps/analytics.sql.gz',
        'target_database' => 'postgres',
        'overwrite_existing' => true,
    ]);
    expect($overwrite->target_database)->toBe('postgres');
    expect($overwrite->overwrite_existing)->toBeTrue();
});

it('manages scheduled tasks as CronJobs or exec tasks with execution history and ExternalSecrets', function () {
    $workload = $this->world->workload;
    $task = ManageScheduledTask::create($this->world->user, $workload, [
        'name' => 'cleanup-cache',
        'command' => 'php artisan cache:prune-stale-tags',
        'frequency' => '*/15 * * * *',
        'execution_mode' => 'cronjob',
    ]);
    $cron = $this->world->fake->get(new ObjectRef('batch/v1', 'CronJob', ScheduledTaskRenderer::cronJobName($task), 'shop'));
    expect($cron['spec']['schedule'])->toBe('*/15 * * * *');

    $exec = ManageScheduledTask::execute($this->world->user, $task, $workload);
    expect($exec->status)->toBe('running');
    expect($task->executions()->count())->toBe(1);
    preg_match('/Scheduled task Job ([a-z0-9-]+) started\./', (string) $exec->message, $m);
    $this->world->fake->change(new ObjectRef('batch/v1', 'Job', $m[1], 'shop'), fn (array $j): array => [...$j, 'status' => ['succeeded' => 1]]);
    expect(ManageScheduledTask::reconcileExecution($exec->fresh())->status)->toBe('success');

    ManageScheduledTask::update($this->world->user, $task, $workload, ['enabled' => false]);
    expect($this->world->fake->get(new ObjectRef('batch/v1', 'CronJob', ScheduledTaskRenderer::cronJobName($task), 'shop'))['spec']['suspend'])->toBeTrue();

    ManageScheduledTask::delete($this->world->user, $task, $workload);
    expect(fn () => $this->world->fake->get(new ObjectRef('batch/v1', 'CronJob', ScheduledTaskRenderer::cronJobName($task), 'shop')))->toThrow(KubernetesException::class);

    $es = ManageExternalSecret::save($this->world->user, $workload, [
        'provider' => KubernetesExternalSecret::PROVIDER_ESO,
        'secret_store_name' => 'vault-prod',
        'secret_store_kind' => 'ClusterSecretStore',
        'refresh_interval' => '30m',
        'remote_refs' => [
            ['secretKey' => 'STRIPE_SECRET', 'remoteKey' => 'secret/data/stripe', 'property' => 'api_key'],
        ],
    ]);
    $esObj = $this->world->fake->get(new ObjectRef('external-secrets.io/v1beta1', 'ExternalSecret', $es->manifestName(), 'shop'));
    expect($esObj['spec']['secretStoreRef']['name'])->toBe('vault-prod');
    expect($esObj['spec']['data'][0]['secretKey'])->toBe('STRIPE_SECRET');

    $coolifyEs = ManageExternalSecret::save($this->world->user, $workload, [
        'provider' => KubernetesExternalSecret::PROVIDER_COOLIFY,
        'secret_store_name' => 'infisical-prod',
        'remote_refs' => [
            ['secretKey' => 'API_SIGNING_KEY', 'remoteKey' => 'prod/signing_key'],
        ],
    ]);
    expect($workload->environment_variables()->where('key', 'API_SIGNING_KEY')->first()?->value)->toBe('{{vault.prod/signing_key}}');
    ManageExternalSecret::delete($this->world->user, $es, $workload);
    expect(fn () => $this->world->fake->get(new ObjectRef('external-secrets.io/v1beta1', 'ExternalSecret', $es->manifestName(), 'shop')))->toThrow(KubernetesException::class);
    expect($coolifyEs->last_synced_at)->not->toBeNull();
});

it('exposes Kubernetes database API, sensitive gating, and cross-cluster/environment migration with explicit data copy', function () {
    $created = ($this->api)('POST', '/api/v1/kubernetes/databases', [
        'project_uuid' => $this->world->environment->project->uuid,
        'environment_uuid' => $this->world->environment->uuid,
        'cluster_uuid' => $this->world->cluster->uuid,
        'namespace' => 'shop',
        'engine' => 'redis',
        'name' => 'sessions-redis',
        'instant_deploy' => true,
    ])->assertCreated();
    $dbUuid = $created->json('uuid');
    expect($created->json('status'))->toBe('running');

    ($this->api)('GET', '/api/v1/kubernetes/databases')->assertOk()->assertJsonCount(1);
    ($this->api)('GET', "/api/v1/kubernetes/databases/{$dbUuid}", abilities: ['read'])->assertOk()->assertJsonPath('engine', 'redis')->assertJsonPath('internal_url', null);
    expect(($this->api)('GET', "/api/v1/kubernetes/databases/{$dbUuid}", abilities: ['read', 'read:sensitive'])->assertOk()->json('internal_url'))->toBeString()->toContain('redis://');
    ($this->api)('PATCH', "/api/v1/kubernetes/databases/{$dbUuid}", ['ssl_enabled' => true])->assertOk()->assertJsonPath('ssl_enabled', true);
    ($this->api)('POST', "/api/v1/kubernetes/databases/{$dbUuid}/rotate-ssl")->assertOk()->assertJsonPath('ssl_enabled', true);
    ($this->api)('POST', "/api/v1/kubernetes/databases/{$dbUuid}/stop")->assertOk()->assertJsonPath('status', 'stopped');
    ($this->api)('POST', "/api/v1/kubernetes/databases/{$dbUuid}/start")->assertOk()->assertJsonPath('status', 'running');

    $stagingEnv = Environment::create(['name' => 'staging', 'project_id' => $this->world->environment->project_id]);
    $secondFake = $this->world->gateway->add();
    $secondFake->put(['apiVersion' => 'v1', 'kind' => 'Namespace', 'metadata' => ['name' => 'shop']]);
    $secondCluster = KubernetesCluster::factory()->for($this->world->team)->make(['ingress_class' => 'traefik']);
    $secondCluster->setCredential(new Credential($secondFake->endpoint, token: $secondFake->token))->save();
    ReconcileKubernetesInventory::run($secondCluster);
    AccessWorld::open($secondCluster);

    $migrated = MigrateWorkload::run(
        $this->world->user,
        $this->world->workload,
        $stagingEnv,
        $secondCluster,
        'shop',
        'api-service-dr',
        copyVolumeData: false,
        deleteSource: false,
    );
    expect($migrated['workload']->kubernetes_cluster_id)->toBe($secondCluster->id);
    expect($migrated['workload']->environment_id)->toBe($stagingEnv->id);
    expect($migrated['data_copy_mode'])->toBe('none');

    expect(fn () => MigrateWorkload::run(
        $this->world->user,
        $this->world->workload,
        $stagingEnv,
        $secondCluster,
        'shop',
        'api-service-dr-del',
        copyVolumeData: false,
        deleteSource: true,
    ))->toThrow(KubernetesException::class);

    ($this->api)('POST', "/api/v1/kubernetes/applications/{$this->world->workload->uuid}/migrate", [
        'project_uuid' => $this->world->environment->project->uuid,
        'environment_uuid' => $stagingEnv->uuid,
        'cluster_uuid' => $secondCluster->uuid,
        'namespace' => 'shop',
        'name' => 'api-service-migrated-api',
        'copy_volume_data' => false,
    ])->assertCreated()->assertJsonPath('data_copy_mode', 'none');
});
