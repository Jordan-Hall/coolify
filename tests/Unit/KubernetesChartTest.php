<?php

use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

/** Renders the chart as "helm template" does. Helm must be installed: the chart is part of the product. */
function helmTemplate(array $set = [], string $release = 'coolify', array $flags = []): Process
{
    $command = ['helm', 'template', $release, dirname(__DIR__, 2).'/kubernetes/chart/coolify', '--namespace', 'coolify-system', ...$flags];
    foreach ($set + ['existingSecret' => 'coolify-env'] as $key => $value) {
        array_push($command, '--set', "{$key}={$value}");
    }
    $process = new Process($command);
    $process->run();

    return $process;
}

function renderChart(array $set = [], string $release = 'coolify', array $flags = []): array
{
    $process = helmTemplate($set, $release, $flags);
    expect($process->getExitCode())->toBe(0, $process->getErrorOutput());
    $objects = [];
    foreach (preg_split('/^---$/m', $process->getOutput()) as $document) {
        if ($object = Yaml::parse($document)) {
            $objects["{$object['kind']}/{$object['metadata']['name']}"] = $object;
        }
    }

    return $objects;
}

function chartPods(array $objects): array
{
    return array_filter(array_map(fn ($object) => $object['spec']['template'] ?? null, $objects));
}

function migrationJob(array $objects): string
{
    return array_values(preg_grep('#^Job/#', array_keys($objects)))[0];
}

it('runs every part of Coolify in its own pod', function () {
    $objects = renderChart();
    $workloads = array_keys(chartPods($objects));
    sort($workloads);

    expect($workloads)->toBe([
        'Deployment/coolify', 'Deployment/coolify-flux', 'Deployment/coolify-kubelink', 'Deployment/coolify-realtime', 'Deployment/coolify-scheduler',
        'Deployment/coolify-worker', migrationJob($objects), 'StatefulSet/coolify-db', 'StatefulSet/coolify-redis',
    ]);
});

it('runs without Docker, root or privileges', function () {
    $objects = renderChart(['extraCa.configMap' => 'company-ca']);
    expect(json_encode($objects))->not->toContain('docker.sock')->not->toContain('hostPath')->not->toContain('hostNetwork')->not->toContain('privileged');
    foreach (chartPods($objects) as $name => $pod) {
        $spec = $pod['spec'];
        expect($spec['automountServiceAccountToken'])->toBeFalse($name)
            ->and($spec['securityContext']['runAsNonRoot'])->toBeTrue($name)
            ->and($spec['securityContext']['seccompProfile'])->toBe(['type' => 'RuntimeDefault']);
        foreach ([...$spec['containers'], ...($spec['initContainers'] ?? [])] as $container) {
            expect($container['securityContext'])->toBe(['allowPrivilegeEscalation' => false, 'capabilities' => ['drop' => ['ALL']]])
                ->and($container['resources'])->toHaveKeys(['requests.cpu', 'requests.memory', 'limits.memory']);
        }
    }
});

it('starts pods only on a database that their version can use', function () {
    foreach (chartPods(renderChart()) as $name => $pod) {
        if (str_starts_with($name, 'Deployment/')) {
            expect(array_slice(end($pod['spec']['initContainers'])['command'], -3))->toBe(['php', 'artisan', 'kubernetes:await-schema']);
        }
    }
});

it('creates the directories of the volume before anything is mounted inside them', function () {
    $objects = renderChart(['owner' => 'coolifyctl']);
    $pods = array_filter(chartPods($objects));
    $pods['upgrade'] = json_decode($objects['ConfigMap/coolify-upgrade-job']['data']['job.json'], true)['spec']['template'];
    $seen = 0;

    foreach ($pods as $name => $pod) {
        if (! in_array('storage', array_column($pod['spec']['volumes'] ?? [], 'name'))) {
            continue;
        }
        $seen++;
        $first = $pod['spec']['initContainers'][0];
        expect($first['name'])->toBe('prepare-storage', $name)
            ->and($first['volumeMounts'])->toEqual([['name' => 'storage', 'mountPath' => '/volume']])
            ->and($first['args'][0])->toContain('ssh/mux');
    }
    expect($seen)->toBe(9);
});

it('migrates in a new Job for every release', function () {
    $first = migrationJob(renderChart());

    expect(migrationJob(renderChart(['image.tag' => '9.9.9'])))->not->toBe($first)
        ->and(migrationJob(renderChart(['postgresql.external.host' => 'other'])))->not->toBe($first)
        ->and(migrationJob(renderChart()))->toBe($first);
});

it('keeps the dashboard available during an upgrade', function () {
    $spec = renderChart()['Deployment/coolify']['spec'];

    expect($spec['strategy'])->toBe(['type' => 'RollingUpdate', 'rollingUpdate' => ['maxSurge' => 1, 'maxUnavailable' => 0]])
        ->and($spec['template']['spec']['containers'][0])->toHaveKeys(['readinessProbe', 'livenessProbe', 'startupProbe', 'lifecycle'])
        ->and(renderChart()['Deployment/coolify-worker']['spec']['strategy'])->toBe(['type' => 'Recreate']);
});

it('connects every Service to a pod that listens on its port', function (array $set) {
    $objects = renderChart($set);
    foreach ($objects as $name => $service) {
        if ($service['kind'] !== 'Service') {
            continue;
        }
        $pods = array_filter(chartPods($objects), fn ($pod) => array_intersect_assoc($service['spec']['selector'], $pod['metadata']['labels']) === $service['spec']['selector']);
        expect($pods)->toHaveCount(1, $name);
        $ports = array_merge(...array_map(fn ($container) => array_column($container['ports'] ?? [], 'name'), array_values($pods)[0]['spec']['containers']));
        foreach ($service['spec']['ports'] as $port) {
            expect($ports)->toContain($port['targetPort']);
        }
    }
})->with(['LoadBalancer' => [[]], 'NodePort' => [['service.type' => 'NodePort']], 'ClusterIP' => [['service.type' => 'ClusterIP']]]);

it('gives the pods the addresses of the Services', function (string $release, string $name) {
    $objects = renderChart([], $release);
    $config = $objects["ConfigMap/{$name}-config"]['data'];

    expect($config)->toMatchArray([
        'COOLIFY_RUNTIME' => 'kubernetes',
        'DB_HOST' => "{$name}-db", 'REDIS_HOST' => "{$name}-redis",
        'PUSHER_BACKEND_HOST' => "{$name}-ws", 'REALTIME_HOST' => "{$name}-ws", 'TERMINAL_AUTH_HOST' => $name,
        'KUBELINK_LISTEN' => '0.0.0.0:7090', 'KUBELINK_URL' => "http://{$name}-kubelink:7090",
        'FLUX_HOST' => "{$name}-flux", 'FLUX_INTERNAL_URL' => "http://{$name}-flux:7080",
        'FLUX_EVENTS_URL' => "http://{$name}:8080/api/v1/internal/sentinel/control/events",
    ]);
    foreach (['-db', '-redis', '-ws', '-flux', '-kubelink', ''] as $suffix) {
        expect($objects)->toHaveKey("Service/{$name}{$suffix}");
    }
    expect($objects["Service/{$name}"]['spec']['ports'][0]['port'])->toBe(8080);
})->with([['coolify', 'coolify'], ['team', 'team-coolify']]);

it('puts no secret in the objects it renders', function () {
    $objects = renderChart();
    expect(preg_grep('#^Secret/#', array_keys($objects)))->toBe([]);
    foreach (chartPods($objects) as $name => $pod) {
        if (! str_starts_with($name, 'StatefulSet/')) {
            expect(end($pod['spec']['containers'])['envFrom'][1])->toBe(['secretRef' => ['name' => 'coolify-env']]);
        }
    }
});

it('refuses to make a new APP_KEY without a cluster', function () {
    $process = helmTemplate(['existingSecret' => '']);

    expect($process->getExitCode())->not->toBe(0)->and($process->getErrorOutput())->toContain('existingSecret is required');
});

it('refuses settings that cannot work', function (array $set, string $reason) {
    $process = helmTemplate($set);

    expect($process->getExitCode())->not->toBe(0)->and($process->getErrorOutput())->toContain($reason);
})->with([
    [['postgresql.enabled' => 'false'], 'postgresql.external.host is required'],
    [['redis.enabled' => 'false'], 'redis.external.host is required'],
    [['ingress.enabled' => 'true'], 'domain is required'],
    [['web.replicas' => '2'], 'ReadWriteMany'],
    [['owner' => 'nobody'], 'owner'],
    [['service.type' => 'Nothing'], 'type'],
    [['web.replica' => '2'], 'replica'],
    [['service.port' => '70000'], 'port'],
    [['image.digest' => 'latest'], 'digest'],
]);

it('uses another database and Redis', function () {
    $objects = renderChart(['postgresql.enabled' => 'false', 'postgresql.external.host' => 'pg.test', 'postgresql.external.port' => '6432', 'redis.enabled' => 'false', 'redis.external.host' => 'redis.test']);

    expect(array_keys($objects))->not->toContain('StatefulSet/coolify-db', 'StatefulSet/coolify-redis', 'Service/coolify-db')
        ->and($objects['ConfigMap/coolify-config']['data'])->toMatchArray(['DB_HOST' => 'pg.test', 'DB_PORT' => '6432', 'REDIS_HOST' => 'redis.test']);
});

it('keeps the data at uninstall', function () {
    $objects = renderChart();

    expect($objects['PersistentVolumeClaim/coolify-storage']['metadata']['annotations'])->toBe(['helm.sh/resource-policy' => 'keep'])
        ->and($objects['StatefulSet/coolify-db']['spec']['persistentVolumeClaimRetentionPolicy'])->toBe(['whenDeleted' => 'Retain', 'whenScaled' => 'Retain']);
});

it('restarts the pods when a setting changes', function () {
    $checksum = fn (array $set) => renderChart($set)['Deployment/coolify-worker']['spec']['template']['metadata']['annotations']['checksum/config'];

    expect($checksum(['env.APP_NAME' => 'Other']))->not->toBe($checksum([]));
});

it('lets only Coolify reach the database, Redis, kubelink and the Flux commands', function (string $policy, int $port, array $components) {
    $ingress = renderChart()["NetworkPolicy/{$policy}"]['spec']['ingress'];
    $rules = array_values(array_filter($ingress, fn ($rule) => in_array(['port' => $port], $rule['ports'])));

    expect($rules)->toHaveCount(1)
        ->and($rules[0]['from'][0]['podSelector']['matchLabels']['app.kubernetes.io/instance'])->toBe('coolify')
        ->and($rules[0]['from'][0]['podSelector']['matchExpressions'][0]['values'])->toBe($components);
})->with([
    ['coolify-db', 5432, ['web', 'worker', 'scheduler', 'realtime', 'flux', 'kubelink', 'migration']],
    ['coolify-redis', 6379, ['web', 'worker', 'scheduler', 'realtime', 'flux', 'kubelink', 'migration']],
    ['coolify-flux', 7080, ['web', 'worker', 'scheduler']],
    ['coolify-kubelink', 7090, ['web', 'worker', 'scheduler', 'realtime']],
]);

it('never exposes kubelink outside the cluster', function (string $type) {
    $services = array_filter(renderChart(['service.type' => $type]), fn ($object) => $object['kind'] === 'Service' && in_array('kubelink', array_column($object['spec']['ports'], 'targetPort')));

    expect(array_keys($services))->toBe(['Service/coolify-kubelink'])
        ->and($services['Service/coolify-kubelink']['spec'])->not->toHaveKey('type');
})->with(['LoadBalancer', 'NodePort', 'ClusterIP']);

it('has a ready kubelink before it stops the old one, and never two that stay', function () {
    $spec = renderChart()['Deployment/coolify-kubelink']['spec'];

    expect($spec['replicas'])->toBe(1)
        ->and($spec['strategy']['rollingUpdate'])->toBe(['maxSurge' => 1, 'maxUnavailable' => 0])
        ->and($spec['template']['spec']['containers'][0]['readinessProbe']['httpGet'])->toBe(['path' => '/health', 'port' => 'kubelink']);
});

it('never exposes the Flux commands outside the cluster', function () {
    expect(array_column(renderChart()['Service/coolify-flux-public']['spec']['ports'], 'targetPort'))->toBe(['flux']);
});

it('serves a domain with TLS', function () {
    $objects = renderChart(['domain' => 'coolify.test', 'ingress.enabled' => 'true', 'ingress.tls.enabled' => 'true', 'ingress.className' => 'traefik']);
    $spec = $objects['Ingress/coolify']['spec'];

    expect($spec['ingressClassName'])->toBe('traefik')
        ->and($spec['tls'])->toBe([['hosts' => ['coolify.test'], 'secretName' => 'coolify-tls']])
        ->and($spec['rules'][0]['host'])->toBe('coolify.test')
        ->and($objects['ConfigMap/coolify-config']['data'])->toMatchArray(['PUSHER_PORT' => '443', 'TERMINAL_PORT' => '443']);
});

it('trusts a company certificate in every Coolify container', function () {
    foreach (chartPods(renderChart(['extraCa.configMap' => 'company-ca', 'extraCa.key' => 'root.pem'])) as $name => $pod) {
        if (str_starts_with($name, 'StatefulSet/')) {
            continue;
        }
        expect($pod['spec']['initContainers'][1]['name'])->toBe('prepare-ca');
        foreach ([...array_slice($pod['spec']['initContainers'], 2), ...$pod['spec']['containers']] as $container) {
            expect(array_column($container['volumeMounts'], 'mountPath'))->toContain('/etc/ssl/certs/ca-certificates.crt');
        }
    }
});

it('creates the first user from a Secret', function () {
    $environment = collect(renderChart(['rootUser.existingSecret' => 'first-user'])[migrationJob(renderChart(['rootUser.existingSecret' => 'first-user']))]['spec']['template']['spec']['containers'][0]['env']);

    expect($environment->pluck('valueFrom.secretKeyRef.key', 'name')->filter()->all())
        ->toBe(['ROOT_USERNAME' => 'username', 'ROOT_USER_EMAIL' => 'email', 'ROOT_USER_PASSWORD' => 'password']);
});

it('requires the configured root user in every pod, but gives its password to the migration Job only', function () {
    $objects = renderChart(['rootUser.existingSecret' => 'first-user']);
    $seen = 0;
    foreach ($objects as $name => $object) {
        $pod = $object['spec']['template']['spec'] ?? [];
        foreach ([...$pod['initContainers'] ?? [], ...$pod['containers'] ?? []] as $container) {
            $environment = array_column($container['env'] ?? [], null, 'name');
            if (! isset($environment['COOLIFY_POD_ROLE'])) {
                continue;
            }
            $seen++;
            expect($environment['ROOT_USER_REQUIRED']['value'] ?? null)->toBe('true')
                ->and(isset($environment['ROOT_USER_PASSWORD']))->toBe($environment['COOLIFY_POD_ROLE']['value'] === 'migration');
        }
    }
    expect($seen)->toBeGreaterThan(5);
});

it('uses the pinned image', function () {
    $digest = 'sha256:'.str_repeat('a', 64);
    $objects = renderChart(['image.repository' => 'registry.test/coolify', 'image.digest' => $digest]);

    expect($objects['Deployment/coolify']['spec']['template']['spec']['containers'][0]['image'])->toBe("registry.test/coolify@{$digest}");
});

it('passes the checks of Helm', function () {
    $process = new Process(['helm', 'lint', '--strict', dirname(__DIR__, 2).'/kubernetes/chart/coolify', '--set', 'existingSecret=coolify-env']);
    $process->run();

    expect($process->getExitCode())->toBe(0, $process->getOutput());
});

it('does not publish the dashboard beside an ingress unless asked', function (array $set, array $expected) {
    $public = array_values(preg_grep('#^Service/.*-public$#', array_keys(renderChart($set + ['domain' => 'coolify.example.test', 'ingress.enabled' => 'true']))));
    sort($public);

    expect($public)->toBe($expected);
})->with([
    [[], ['Service/coolify-flux-public']],
    [['service.besideIngress' => 'true'], ['Service/coolify-flux-public', 'Service/coolify-public', 'Service/coolify-ws-public']],
]);

it('does not use the realtime host name that Coolify ignores', function () {
    // config/broadcasting.php treats "coolify-realtime" as the removed container of an old Docker install.
    $objects = renderChart();
    $config = $objects['ConfigMap/coolify-config']['data'];

    expect($config['PUSHER_BACKEND_HOST'])->toBe('coolify-ws')
        ->and($config['REALTIME_HOST'])->toBe('coolify-ws')
        ->and($objects)->toHaveKey('Service/coolify-ws');
});

it('gives rights to the upgrader only, and only when coolifyctl owns the installation', function () {
    $helm = renderChart();
    expect(json_encode($helm))->not->toContain('upgrade-job')
        ->and(preg_grep('#^(Role|RoleBinding)/#', array_keys($helm)))->toBe([]);

    $objects = renderChart(['owner' => 'coolifyctl']);
    $tokens = array_filter(chartPods($objects), fn ($pod) => $pod['spec']['automountServiceAccountToken']);
    expect(array_keys($tokens))->toBe(['Deployment/coolify-upgrader'])
        ->and($tokens['Deployment/coolify-upgrader']['spec']['serviceAccountName'])->toBe('coolify-upgrader')
        ->and($objects['RoleBinding/coolify-upgrader']['subjects'])->toBe([['kind' => 'ServiceAccount', 'name' => 'coolify-upgrader', 'namespace' => 'coolify-system']])
        ->and(preg_grep('#^Cluster#', array_keys($objects)))->toBe([]);
    expect($objects['Role/coolify-upgrader']['rules'])->toBe([
        ['apiGroups' => ['batch'], 'resources' => ['jobs'], 'verbs' => ['get', 'create', 'delete']],
        ['apiGroups' => [''], 'resources' => ['pods'], 'verbs' => ['list']],
    ]);
    foreach ($objects['Role/coolify-upgrade']['rules'] as $rule) {
        expect($rule['resources'])->not->toContain('*')->and($rule['verbs'])->not->toContain('*', 'escalate', 'bind', 'impersonate');
    }
    $database = $objects['NetworkPolicy/coolify-db']['spec']['ingress'][0]['from'][0]['podSelector']['matchExpressions'][0]['values'];
    expect($database)->toContain('upgrader', 'upgrade')
        ->and($objects['NetworkPolicy/coolify-upgrader']['spec']['ingress'])->toBe([]);
});

it('may change every kind of object that the chart makes', function () {
    $objects = renderChart(['owner' => 'coolifyctl', 'ingress.enabled' => 'true', 'domain' => 'c.test']);
    $resources = array_merge(...array_column($objects['Role/coolify-upgrade']['rules'], 'resources'));
    foreach ($objects as $object) {
        $plural = strtolower($object['kind']).'s';
        expect($resources)->toContain(['ingresss' => 'ingresses', 'networkpolicys' => 'networkpolicies'][$plural] ?? $plural);
    }
});

it('prepares an upgrade Job of which only the version and the number change', function (array $set) {
    $objects = renderChart(['owner' => 'coolifyctl', 'image.repository' => 'registry.test:5443/coolify', 'extraCa.configMap' => 'company-ca'] + $set);
    $job = json_decode($objects['ConfigMap/coolify-upgrade-job']['data']['job.json'], true);
    $pod = $job['spec']['template']['spec'];

    expect($job['metadata']['name'])->toBe('coolify-upgrade-__ID__')
        ->and($pod['containers'][0]['command'])->toBe(['php', 'artisan', 'kubernetes:helm-upgrade', '__ID__', '__VERSION__', 'registry.test:5443/coolify'])
        ->and($pod['serviceAccountName'])->toBe('coolify-upgrade')
        ->and($pod['securityContext']['runAsNonRoot'])->toBeTrue()
        ->and($job['spec']['backoffLimit'])->toBe(0);
    foreach ([...$pod['containers'], ...$pod['initContainers']] as $container) {
        expect($container['image'])->toBe('registry.test:5443/coolify:__VERSION__');
    }
})->with([[['image.tag' => '5.0.0']], [['image.digest' => 'sha256:'.str_repeat('a', 64)]]]);

it('tells Coolify who owns it and where its chart is', function () {
    $data = renderChart(['chart' => 'oci://registry.test/charts/coolify'])['ConfigMap/coolify-config']['data'];

    expect($data['COOLIFY_OWNER'])->toBe('helm')
        ->and($data['COOLIFY_CHART'])->toBe('oci://registry.test/charts/coolify')
        ->and($data)->toHaveKey('COOLIFY_CHART_VERSION');
});

/** Runs the command of a container with a stand-in for its program, and returns what the program saw. */
function stopChartCommand(array $container, string $program, int $signal, string $script): array
{
    $dir = sys_get_temp_dir().'/coolify-stop-'.bin2hex(random_bytes(6));
    mkdir($dir);
    file_put_contents("$dir/$program", "#!/bin/bash\n$script\n");
    chmod("$dir/$program", 0755);
    $process = new Process([...$container['command'], ...$container['args'] ?? []], null, ['PATH' => "$dir:/usr/bin:/bin", 'REDIS_PASSWORD' => 'secret', 'DIR' => $dir]);
    $process->start();
    for ($i = 0; $i < 100 && ! file_exists("$dir/ready"); $i++) {
        usleep(50_000);
    }
    $start = microtime(true);
    $process->signal($signal);
    for ($i = 0; $i < 100 && $process->isRunning(); $i++) {
        usleep(50_000);
    }
    $result = ['stopped' => ! $process->isRunning(), 'seconds' => microtime(true) - $start, 'code' => $process->getExitCode(), 'output' => $process->getOutput()];
    $process->stop(0);
    exec('rm -rf '.escapeshellarg($dir));

    return $result;
}

// The image has STOPSIGNAL SIGQUIT, and the first process of a container ignores a signal that it does not handle.
it('stops every program of Coolify when Kubernetes stops the pod', function (string $workload, int $signal) {
    $container = chartPods(renderChart())["Deployment/$workload"]['spec']['containers'][0];
    $result = stopChartCommand($container, 'php', $signal, <<<'BASH'
[ "$2" = app:init ] || [ "$2" = optimize ] && exit 0
trap 'echo "graceful"; sleep 0.3; echo "done"; exit 3' TERM
touch "$DIR/ready"
while :; do sleep 0.05; done
BASH);

    expect($result)->toMatchArray(['stopped' => true, 'code' => 3, 'output' => "graceful\ndone\n"])
        ->and($result['seconds'])->toBeLessThan(3);
})->with(['coolify-worker', 'coolify-scheduler', 'coolify-flux', 'coolify-kubelink'])->with([SIGTERM, SIGQUIT]);

it('supervises every long-running program', function () {
    foreach (chartPods(renderChart(['owner' => 'coolifyctl', 'chart' => 'oci://x.test/coolify'])) as $name => $pod) {
        foreach ($pod['spec']['initContainers'] ?? [] as $container) {
            if (in_array('kubernetes:await-schema', $container['command'] ?? [], true)) {
                expect($container['command'][2])->toContain("' TERM QUIT");
            }
        }
        foreach ($pod['spec']['containers'] as $container) {
            if (str_starts_with($name, 'Deployment/') && $name !== 'Deployment/coolify') {
                expect(str_contains($container['command'][2] ?? '', "' TERM QUIT"))->toBeTrue("$name {$container['name']}");
            }
        }
    }
});

it('stops the web server after the Service stopped sending requests', function () {
    $web = chartPods(renderChart())['Deployment/coolify']['spec']['containers'][0];

    expect($web['lifecycle']['preStop']['exec']['command'])->toBe(['sh', '-c', 'sleep 10; kill -TERM 1']);
});

it('stops Redis without a wait and gives it the password privately', function () {
    $redis = chartPods(renderChart())['StatefulSet/coolify-redis']['spec']['containers'][0];
    $result = stopChartCommand($redis, 'redis-server', SIGTERM, <<<'BASH'
trap 'exit 0' TERM
echo "$*"; cat; touch "$DIR/ready"
while :; do sleep 0.05; done
BASH);

    expect($result)->toMatchArray(['stopped' => true, 'code' => 0])
        ->and($result['output'])->toBe("- --save 20 1 --loglevel warning --dir /data\nrequirepass secret\n");
});

it('stops a migration that cannot succeed, and gives each Job its own backup', function () {
    $job = collect(renderChart())->first(fn (array $object) => $object['kind'] === 'Job');
    $container = $job['spec']['template']['spec']['containers'][0];

    expect($job['spec']['template']['spec']['restartPolicy'])->toBe('Never')
        ->and($job['spec']['backoffLimit'])->toBe(20)
        ->and($job['spec']['podFailurePolicy'])->toBe(['rules' => [['action' => 'FailJob', 'onExitCodes' => ['containerName' => $container['name'], 'operator' => 'In', 'values' => [65]]]]])
        ->and($container['env'])->toContain(['name' => 'KUBERNETES_MIGRATION_RUN', 'valueFrom' => ['fieldRef' => ['fieldPath' => "metadata.labels['batch.kubernetes.io/controller-uid']"]]]);
});

it('stops a pod that still waits for the database', function (string $workload, int $signal) {
    $pod = chartPods(renderChart())["Deployment/$workload"]['spec'];
    $result = stopChartCommand(end($pod['initContainers']), 'php', $signal, 'touch "$DIR/ready"; while :; do sleep 0.05; done');

    expect($result['stopped'])->toBeTrue()->and($result['seconds'])->toBeLessThan(3);
})->with(['coolify', 'coolify-worker', 'coolify-scheduler'])->with([SIGTERM, SIGQUIT]);

it('stops a migration that still waits for the database', function (int $signal) {
    $objects = renderChart();
    $containers = array_column(chartPods($objects)[migrationJob($objects)]['spec']['initContainers'], null, 'name');
    $result = stopChartCommand($containers['await-database'], 'pg_isready', $signal, 'touch "$DIR/ready"; exit 1');

    expect($result['stopped'])->toBeTrue()->and($result['seconds'])->toBeLessThan(4);
})->with([SIGTERM, SIGQUIT]);
