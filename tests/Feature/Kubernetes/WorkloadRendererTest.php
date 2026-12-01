<?php

use App\Services\Kubernetes\Deploy\File;
use App\Services\Kubernetes\Deploy\HealthCheck;
use App\Services\Kubernetes\Deploy\Ingress;
use App\Services\Kubernetes\Deploy\PodProfile;
use App\Services\Kubernetes\Deploy\Route;
use App\Services\Kubernetes\Deploy\Volume;
use App\Services\Kubernetes\Deploy\WorkloadRenderer;
use App\Services\Kubernetes\Deploy\WorkloadSpec;
use App\Services\Kubernetes\Edit\PodSecurity;

beforeEach(function () {
    $this->spec = fn (mixed ...$more): WorkloadSpec => new WorkloadSpec(...['uuid' => 'w1', 'key' => 'k', 'name' => 'web', 'namespace' => 'shop', 'environmentUuid' => 'e1', 'image' => 'nginx@sha256:aa', ...$more]);
    $this->all = fn (mixed ...$more): array => new WorkloadRenderer(($this->spec)(...$more))->all();
    $this->one = fn (string $kind, mixed ...$more): ?array => array_find(($this->all)(...$more), fn (array $object): bool => $object['kind'] === $kind);
    $this->pod = fn (mixed ...$more): array => ($this->one)('Deployment', ...$more)['spec']['template']['spec'];
    $this->named = function (mixed ...$more): array {
        $objects = ($this->all)(...$more);

        return array_combine(array_map(fn (array $object): string => "{$object['kind']}/{$object['metadata']['name']}", $objects), $objects);
    };
});

it('closes what nobody asked for', function () {
    $pod = ($this->pod)();
    expect($pod['automountServiceAccountToken'])->toBeFalse()->and($pod['enableServiceLinks'])->toBeFalse()
        ->and($pod['securityContext'])->toBe(['runAsNonRoot' => true, 'seccompProfile' => ['type' => 'RuntimeDefault']])
        ->and($pod['containers'][0]['securityContext'])->toBe(['allowPrivilegeEscalation' => false, 'capabilities' => ['drop' => ['ALL']]])
        ->and($pod['containers'][0]['resources'])->toBe(['requests' => ['cpu' => '50m', 'memory' => '64Mi'], 'limits' => ['memory' => '512Mi']])
        ->and($pod)->not->toHaveKeys(['volumes', 'imagePullSecrets', 'hostNetwork'])
        ->and(PodSecurity::reaches(json_decode(json_encode($pod))))->toBe(['It runs as the service account default.']);
    $policy = ($this->one)('NetworkPolicy')['spec'];
    expect($policy['policyTypes'])->toBe(['Ingress', 'Egress'])
        ->and($policy['ingress'])->toBe([['from' => [['podSelector' => ['matchLabels' => ['coolify.io/environment' => 'e1']]]]]])
        ->and($policy['podSelector'])->toBe(['matchLabels' => ['coolify.io/workload' => 'w1']])
        ->and(json_encode($policy['egress']))->toContain('169.254.0.0')
        ->and(array_column(($this->all)(), 'kind'))->toBe(['NetworkPolicy', 'Deployment']);
});

it('gives everything the same labels and namespace, and labels of a person change none of them', function () {
    $objects = ($this->all)(ports: [80], environment: ['A' => '1'], replicas: 2, maxReplicas: 3, routes: [new Route('a.test', 80)], ingress: new Ingress, labels: ['team' => 'x', 'coolify.io/workload' => 'other', 'coolify.io/role' => 'job']);
    foreach ($objects as $object) {
        expect($object['metadata']['namespace'])->toBe('shop')->and($object['metadata']['labels'])
            ->toMatchArray(['team' => 'x', 'coolify.io/workload' => 'w1', 'coolify.io/environment' => 'e1', 'app.kubernetes.io/managed-by' => 'coolify']);
    }
    $deployment = array_find($objects, fn (array $object): bool => $object['kind'] === 'Deployment');
    expect($deployment['spec']['selector']['matchLabels'])->toBe(['coolify.io/workload' => 'w1', 'coolify.io/role' => 'web'])
        ->and($deployment['spec']['template']['metadata']['labels'])->toMatchArray($deployment['spec']['selector']['matchLabels']);
});

it('starts a new pod before it stops an old one', function () {
    $spec = ($this->one)('Deployment', ports: [80], healthCheck: new HealthCheck('http', 80, '/up'), replicas: 3)['spec'];
    $container = $spec['template']['spec']['containers'][0];
    expect($spec['replicas'])->toBe(3)->and($spec['strategy'])->toBe(['type' => 'RollingUpdate', 'rollingUpdate' => ['maxUnavailable' => 0, 'maxSurge' => 1]])
        ->and($container['readinessProbe'])->toBe(['httpGet' => ['path' => '/up', 'port' => 80, 'scheme' => 'HTTP'], 'periodSeconds' => 5, 'timeoutSeconds' => 5, 'failureThreshold' => 3])
        ->and($container['startupProbe'])->toMatchArray(['periodSeconds' => 2, 'failureThreshold' => 28])
        ->and($container['lifecycle'])->toBe(['preStop' => ['sleep' => ['seconds' => 15]]])
        ->and($spec['template']['spec']['terminationGracePeriodSeconds'])->toBe(45)
        ->and($spec['template']['spec']['topologySpreadConstraints'][0]['topologyKey'])->toBe('kubernetes.io/hostname');
});

it('stops the old pod first when only one server can write a volume', function () {
    $volume = new Volume('data', '/data', '5Gi', 'local-path');
    $named = ($this->named)(volumes: [$volume]);
    expect($named['Deployment/web']['spec']['strategy'])->toBe(['type' => 'Recreate'])
        ->and($named['PersistentVolumeClaim/web-data']['spec'])->toBe(['accessModes' => ['ReadWriteOnce'], 'storageClassName' => 'local-path', 'resources' => ['requests' => ['storage' => '5Gi']]])
        ->and(($this->pod)(volumes: [$volume]))->toMatchArray(['volumes' => [['name' => 'data', 'persistentVolumeClaim' => ['claimName' => 'web-data']]]])
        ->and(($this->one)('Deployment', volumes: [new Volume('data', '/data', isShared: true)])['spec']['strategy']['type'])->toBe('RollingUpdate')
        ->and(($this->one)('PersistentVolumeClaim', volumes: [new Volume('data', '/data', isShared: true)])['spec']['accessModes'])->toBe(['ReadWriteMany']);
});

it('uses a claim of something else and never writes it', function () {
    $volume = new Volume('data', '/data', isReadOnly: true, claim: 'theirs');
    expect(($this->one)('PersistentVolumeClaim', volumes: [$volume]))->toBeNull()
        ->and(($this->pod)(volumes: [$volume])['volumes'][0]['persistentVolumeClaim']['claimName'])->toBe('theirs')
        ->and(($this->pod)(volumes: [$volume])['containers'][0]['volumeMounts'])->toBe([['name' => 'data', 'mountPath' => '/data', 'readOnly' => true]]);
});

it('puts values only in Secrets, whose names change with the values', function () {
    $with = fn (array $environment, string $key = 'k'): array => ($this->one)('Secret', environment: $environment, key: $key);
    $secret = $with(['B' => 'two', 'A' => 'sesame']);
    expect($secret['immutable'])->toBeTrue()->and($secret['data'])->toBe(['B' => base64_encode('two'), 'A' => base64_encode('sesame')])
        ->and($with(['A' => 'sesame', 'B' => 'two'])['metadata']['name'])->toBe($secret['metadata']['name'])
        ->and($with(['A' => 'other', 'B' => 'two'])['metadata']['name'])->not->toBe($secret['metadata']['name'])
        // Who reads the names and knows the uuid cannot try values.
        ->and($with(['B' => 'two', 'A' => 'sesame'], 'k2')['metadata']['name'])->not->toBe($secret['metadata']['name'])
        ->and(json_encode(($this->one)('Deployment', environment: ['A' => 'sesame'], files: ['cert' => 'sesame'])))->not->toContain('sesame')
        ->and(($this->pod)(environment: ['B' => 'two', 'A' => 'sesame'])['containers'][0]['envFrom'])->toBe([['secretRef' => ['name' => $secret['metadata']['name']]]]);
    $pod = ($this->pod)(files: ['cert' => 'x']);
    expect($pod['containers'][0]['volumeMounts'])->toBe([['name' => 'coolify-files', 'mountPath' => '/run/secrets', 'readOnly' => true]])
        ->and(new WorkloadRenderer(($this->spec)(files: ['cert' => 'x']))->secretNames())->toBe([$pod['volumes'][0]['secret']['secretName']]);
    expect(($this->pod)(files: ['cert' => 'x', 'key' => 'y'], fileModes: ['key' => 0400])['volumes'][0]['secret']['items'])
        ->toBe([['key' => 'cert', 'path' => 'cert', 'mode' => 0444], ['key' => 'key', 'path' => 'key', 'mode' => 0400]]);
});

it('gives each port a place in the Service, and the ports of servers their own', function () {
    $named = ($this->named)(ports: [80], routes: [new Route('a.test', 3000)], ingress: new Ingress, published: [30080 => 80, 30053 => 53]);
    expect(array_column($named['Service/web']['spec']['ports'], 'port'))->toBe([53, 80, 3000])
        ->and($named['Service/web']['spec'])->toMatchArray(['type' => 'ClusterIP', 'selector' => ['coolify.io/workload' => 'w1', 'coolify.io/role' => 'web']])
        ->and($named['Service/web-public']['spec']['ports'][0])->toBe(['name' => 'n30080', 'port' => 30080, 'targetPort' => 80, 'nodePort' => 30080, 'protocol' => 'TCP'])
        ->and($named['NetworkPolicy/web']['spec']['ingress'])->toHaveCount(3)
        ->and($named['NetworkPolicy/web']['spec']['ingress'][1])->toBe(['from' => [['namespaceSelector' => ['matchLabels' => ['kubernetes.io/metadata.name' => 'kube-system']]]], 'ports' => [['protocol' => 'TCP', 'port' => 3000]]])
        ->and($named['NetworkPolicy/web']['spec']['ingress'][2])->toBe(['ports' => [['protocol' => 'TCP', 'port' => 80], ['protocol' => 'TCP', 'port' => 53]]]);
});

it('serves domains through Traefik', function () {
    $named = ($this->named)(routes: [new Route('a.test', 80), new Route('a.test', 81, '/api'), new Route('b.test', 80)], ingress: new Ingress(clusterIssuer: 'letsencrypt'));
    $https = $named['Ingress/web'];
    expect(array_column($https['spec']['rules'], 'host'))->toBe(['a.test', 'b.test'])
        ->and($https['spec']['ingressClassName'])->toBe('traefik')
        ->and(array_column($https['spec']['rules'][0]['http']['paths'], 'path'))->toBe(['/', '/api'])
        ->and($https['spec']['tls'][0])->toBe(['hosts' => ['a.test'], 'secretName' => 'web-tls-'.substr(hash('sha256', 'a.test'), 0, 8)])
        ->and($https['metadata']['annotations'])->toMatchArray(['cert-manager.io/cluster-issuer' => 'letsencrypt', 'traefik.ingress.kubernetes.io/router.entrypoints' => 'websecure', 'traefik.ingress.kubernetes.io/router.tls' => 'true',
            'traefik.ingress.kubernetes.io/router.middlewares' => 'shop-web-gzip@kubernetescrd,shop-web-path@kubernetescrd'])
        ->and($named['Ingress/web-http']['metadata']['annotations'])->toBe(['traefik.ingress.kubernetes.io/router.entrypoints' => 'web', 'traefik.ingress.kubernetes.io/router.middlewares' => 'shop-web-https@kubernetescrd'])
        ->and($named['Ingress/web-http']['spec'])->not->toHaveKey('tls')
        ->and($named['Middleware/web-path']['spec'])->toBe(['stripPrefix' => ['prefixes' => ['/api']]])
        ->and($named['Middleware/web-https']['spec'])->toBe(['redirectScheme' => ['scheme' => 'https', 'permanent' => true]])
        ->and(json_encode($named['Middleware/web-gzip']['spec']))->toBe('{"compress":{}}');
});

it('protects both http and https when http is not sent on', function () {
    $named = ($this->named)(routes: [new Route('a.test', 80)], ingress: new Ingress(forceHttps: false, basicAuth: 'u:hash', allowedIps: ['10.0.0.0/8'], requestHeaders: ['X-A' => '1'], responseHeaders: ['X-B' => '2'], gzip: false));
    $chain = 'shop-web-ips@kubernetescrd,shop-web-auth@kubernetescrd,shop-web-headers@kubernetescrd';
    foreach (['Ingress/web', 'Ingress/web-http'] as $ingress) {
        expect($named[$ingress]['metadata']['annotations']['traefik.ingress.kubernetes.io/router.middlewares'])->toBe($chain);
    }
    expect($named['Secret/web-auth']['data'])->toBe(['users' => base64_encode('u:hash')])
        ->and($named['Middleware/web-auth']['spec'])->toBe(['basicAuth' => ['secret' => 'web-auth', 'removeHeader' => true]])
        ->and($named['Middleware/web-headers']['spec']['headers'])->toBe(['customRequestHeaders' => ['X-A' => '1'], 'customResponseHeaders' => ['X-B' => '2']])
        ->and($named['Ingress/web']['spec']['tls'])->toBe([['hosts' => ['a.test']]])
        ->and($named)->not->toHaveKey('Middleware/web-https');
});

it('sends the other name of a domain on', function () {
    $named = ($this->named)(routes: [new Route('www.a.test', 80)], ingress: new Ingress(www: 'www', permanentRedirect: false));
    $name = 'web-www-'.substr(hash('sha256', 'a.test'), 0, 8);
    expect($named["Ingress/$name"]['spec']['rules'][0]['host'])->toBe('a.test')
        ->and($named["Middleware/$name"]['spec']['redirectRegex'])->toBe(['regex' => '^(https?)://a\.test(:[0-9]+)?/(.*)', 'replacement' => '${1}://www.a.test${2}/${3}', 'permanent' => false])
        ->and($named)->toHaveKey("Ingress/$name-http");
});

it('serves domains through another ingress with nothing of Traefik', function () {
    $named = ($this->named)(routes: [new Route('a.test', 80)], ingress: new Ingress('nginx', 'ingress-nginx', 'ca'));
    expect(array_filter(array_keys($named), fn (string $name): bool => str_contains($name, 'Ingress') || str_contains($name, 'Middleware')))->toBe([2 + 1 => 'Ingress/web'])
        ->and($named['Ingress/web']['metadata']['annotations'])->toBe(['cert-manager.io/cluster-issuer' => 'ca']);
});

it('leaves the number of pods to the autoscaler', function () {
    $named = ($this->named)(replicas: 2, maxReplicas: 8, cpuTarget: 60);
    expect($named['Deployment/web']['spec'])->not->toHaveKey('replicas')
        ->and($named['HorizontalPodAutoscaler/web']['spec'])->toMatchArray(['minReplicas' => 2, 'maxReplicas' => 8, 'scaleTargetRef' => ['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'name' => 'web']])
        ->and($named['HorizontalPodAutoscaler/web']['spec']['metrics'][0]['resource']['target']['averageUtilization'])->toBe(60)
        ->and($named['PodDisruptionBudget/web']['spec'])->toBe(['maxUnavailable' => 1, 'selector' => ['matchLabels' => ['coolify.io/workload' => 'w1', 'coolify.io/role' => 'web']]])
        // One pod with a budget would stop every server from being drained.
        ->and(($this->named)(replicas: 1))->not->toHaveKey('PodDisruptionBudget/web')
        ->and(($this->one)('Deployment', replicas: 0)['spec']['replicas'])->toBe(0);
});

it('runs a command in a pod that gets no requests and starts next to the pods that run', function () {
    $spec = ($this->spec)(ports: [80], healthCheck: new HealthCheck('tcp', 80), environment: ['A' => '1'], arguments: ['x'], restarts: 2,
        volumes: [new Volume('data', '/data'), new Volume('media', '/media', isShared: true)]);
    $job = new WorkloadRenderer($spec)->job('web-pre-1', 'php artisan migrate', 300);
    $pod = $job['spec']['template']['spec'];
    expect($job['kind'])->toBe('Job')->and($job['spec'])->toMatchArray(['backoffLimit' => 0, 'activeDeadlineSeconds' => 300])
        ->and($job['spec']['template']['metadata']['labels'])->toMatchArray(['coolify.io/workload' => 'w1', 'coolify.io/role' => 'job'])
        ->and($pod['restartPolicy'])->toBe('Never')
        ->and($pod['containers'][0]['command'])->toBe(['/bin/sh', '-c', 'php artisan migrate'])
        ->and($pod['containers'][0])->not->toHaveKeys(['readinessProbe', 'startupProbe', 'ports', 'lifecycle', 'args'])
        ->and($pod['containers'][0]['envFrom'])->toHaveCount(1)
        ->and(array_column($pod['volumes'], 'name'))->toBe(['media'])
        ->and(array_column($pod['containers'][0]['volumeMounts'], 'name'))->toBe(['media'])
        ->and($pod['containers'][0]['securityContext']['capabilities'])->toBe(['drop' => ['ALL']]);
});

it('gives only what is asked for', function () {
    $pod = ($this->pod)(profile: PodProfile::Baseline, runAsUser: 1000, fsGroup: 1000, capabilities: ['NET_ADMIN'], readOnlyRoot: true, pullConfig: '{}', gpus: 2, command: ['sh'], arguments: ['-c', 'x'], cpuLimit: '1', restarts: 1);
    expect($pod['securityContext'])->toBe(['runAsUser' => 1000, 'fsGroup' => 1000, 'fsGroupChangePolicy' => 'OnRootMismatch', 'seccompProfile' => ['type' => 'RuntimeDefault']])
        ->and($pod['containers'][0]['securityContext'])->toBe(['readOnlyRootFilesystem' => true, 'capabilities' => ['add' => ['NET_ADMIN']]])
        ->and($pod['imagePullSecrets'])->toBe([['name' => ($this->one)('Secret', pullConfig: '{}')['metadata']['name']]])
        ->and(($this->one)('Secret', pullConfig: '{}'))->toMatchArray(['type' => 'kubernetes.io/dockerconfigjson', 'data' => ['.dockerconfigjson' => base64_encode('{}')]])
        ->and($pod['containers'][0])->toMatchArray(['command' => ['sh'], 'args' => ['-c', 'x']])
        ->and($pod['containers'][0]['resources']['limits'])->toBe(['cpu' => '1', 'memory' => '512Mi', 'nvidia.com/gpu' => '2'])
        ->and(array_column($pod['volumes'], 'name'))->toBe(['coolify-tmp'])
        ->and(($this->pod)(image: 'nginx:1')['containers'][0]['imagePullPolicy'])->toBe('Always')
        ->and(($this->one)('Deployment', restarts: 1)['spec']['template']['metadata']['annotations'])->toBe(['coolify.io/restarts' => '1']);
});

it('asks the health check in the way that was chosen', function (HealthCheck $check, array $probe) {
    expect($check->probe())->toBe($probe);
})->with([
    'http' => [fn () => new HealthCheck('http', 8443, '/up', 'https', 'a.test'), ['httpGet' => ['path' => '/up', 'port' => 8443, 'scheme' => 'HTTPS', 'httpHeaders' => [['name' => 'Host', 'value' => 'a.test']]]]],
    'tcp' => [fn () => new HealthCheck('tcp', 5432), ['tcpSocket' => ['port' => 5432]]],
    'command' => [fn () => new HealthCheck('cmd', null, 'test -f /ok'), ['exec' => ['command' => ['/bin/sh', '-c', 'test -f /ok']]]],
]);

it('knows what cannot be deployed', function (array $more, string $problem) {
    expect(($this->spec)()->problems())->toBe([])->and(($this->spec)(...$more)->problems())->toBe([$problem]);
})->with([
    [['name' => 'Web'], 'A name in Kubernetes has at most 40 small letters, digits and dashes, and starts with a letter.'],
    [['name' => str_repeat('a', 41)], 'A name in Kubernetes has at most 40 small letters, digits and dashes, and starts with a letter.'],
    [['name' => "web\n"], 'A name in Kubernetes has at most 40 small letters, digits and dashes, and starts with a letter.'],
    [['ports' => [0]], 'A port is a number from 1 to 65535.'],
    [['published' => [80 => 80]], 'A port of the servers is a number from 30000 to 32767.'],
    [['replicas' => -1], 'The number of pods is from 0 to 1000.'],
    [['replicas' => 2, 'volumes' => [new Volume('a', '/a')]], 'A volume that only one server can write allows one pod. Use shared storage for more.'],
    [['replicas' => 1, 'maxReplicas' => 2, 'volumes' => [new Volume('a', '/a')]], 'A volume that only one server can write allows one pod. Use shared storage for more.'],
    [['replicas' => 3, 'maxReplicas' => 2], 'Automatic scaling needs at least one pod, and a highest number that is not lower.'],
    [['maxReplicas' => 2, 'cpuRequest' => null], 'Automatic scaling needs a CPU request to measure against.'],
    [['routes' => [new Route('a.test', 80)]], 'Choose how the cluster serves domains before you add one.'],
    [['routes' => [new Route('a.test', 80)], 'ingress' => new Ingress('nginx', basicAuth: 'x')], 'Only Traefik can have basic auth, allowed addresses, headers and www redirects here.'],
    [['healthCheck' => new HealthCheck('http')], 'The health check needs a port.'],
    [['environment' => ['A=B' => 'x']], 'The name of a variable or secret file has only letters, digits, dots, dashes and underscores.'],
    [['files' => ['..' => 'x']], 'The name of a variable or secret file has only letters, digits, dots, dashes and underscores.'],
    [['files' => ['a/b' => 'x']], 'The name of a variable or secret file has only letters, digits, dots, dashes and underscores.'],
    'not UTF-8 1' => [['environment' => ['A' => "\xff"]], 'A variable or secret file is not text.'],
    [['files' => ['a' => str_repeat('a', 700_001)]], 'The variables, the secret files and the files can each be 700 kB together.'],
    [['volumes' => [new Volume('a', '/')]], 'A volume or file needs an absolute path that is not the root.'],
    [['volumes' => [new Volume('a', '/a/../etc')]], 'A volume or file needs an absolute path that is not the root.'],
    [['volumes' => [new Volume('a', 'a')]], 'A volume or file needs an absolute path that is not the root.'],
    [['volumes' => [new Volume('a', '/a'), new Volume('b', '/a/')]], 'Two volumes or files have the same path.'],
    [['capabilities' => ['CHOWN']], 'The restricted profile allows no other capability than NET_BIND_SERVICE.'],
    [['runAsUser' => 0], 'The restricted profile does not allow the user root.'],
    [['profile' => PodProfile::Baseline, 'capabilities' => ['SYS_ADMIN']], 'A capability reaches out of the pod.'],
]);

it('puts files at their paths, and other files of the directory stay', function () {
    $files = [new File('/etc/app/a.conf', 'one', 0400), new File('/etc/b.conf', 'two')];
    $objects = ($this->named)(mounts: $files);
    $secret = array_find($objects, fn (array $object): bool => $object['kind'] === 'Secret');
    $pod = $objects['Deployment/web']['spec']['template']['spec'];
    expect($secret['data'])->toBe(['file-0' => base64_encode('one'), 'file-1' => base64_encode('two')])
        ->and($pod['containers'][0]['volumeMounts'])->toBe([
            ['name' => 'coolify-mounts', 'mountPath' => '/etc/app/a.conf', 'subPath' => 'file-0', 'readOnly' => true],
            ['name' => 'coolify-mounts', 'mountPath' => '/etc/b.conf', 'subPath' => 'file-1', 'readOnly' => true],
        ])
        ->and($pod['volumes'][0]['secret']['items'][0])->toBe(['key' => 'file-0', 'path' => 'file-0', 'mode' => 0400])
        ->and($pod['volumes'][0]['secret']['secretName'])->toBe($secret['metadata']['name']);
    $spec = ($this->spec)(mounts: $files);
    expect(WorkloadSpec::fromArray(json_decode(json_encode($spec->toArray()), true)))->toEqual($spec);
    expect(($this->spec)(mounts: [new File('/a', 'x')], volumes: [new Volume('v', '/a/', '1Gi')])->problems())->toBe(['Two volumes or files have the same path.']);
});

it('asks for servers with the labels and the GPU', function () {
    $pod = ($this->pod)(gpus: 2, gpuResource: 'amd.com/gpu', nodeSelector: ['gpu.product' => 'mi300']);
    expect($pod['nodeSelector'])->toBe(['gpu.product' => 'mi300'])
        ->and($pod['containers'][0]['resources']['limits']['amd.com/gpu'])->toBe('2')
        ->and($pod['tolerations'])->toBe([['key' => 'amd.com/gpu', 'operator' => 'Exists', 'effect' => 'NoSchedule']])
        ->and(($this->pod)())->not->toHaveKeys(['nodeSelector', 'tolerations'])
        ->and(($this->spec)(nodeSelector: ['a b' => 'c'])->problems())->toHaveCount(1)
        ->and(($this->spec)(nodeSelector: ['a' => "c\n"])->problems())->toHaveCount(1)
        ->and(($this->spec)(gpuResource: 'gpu')->problems())->toHaveCount(1);
});

it('tells search engines to stay away from the routes that want it', function () {
    $objects = ($this->named)(routes: [new Route('a.test', 80), new Route('b.test', 80, noindex: true)], ingress: new Ingress(gzip: false));
    expect($objects['Ingress/web']['spec']['rules'])->toHaveCount(1)
        ->and($objects['Ingress/web-noindex']['spec']['rules'][0]['host'])->toBe('b.test')
        ->and($objects['Ingress/web-noindex']['metadata']['annotations']['traefik.ingress.kubernetes.io/router.middlewares'])->toBe('shop-web-noindex@kubernetescrd')
        ->and($objects['Middleware/web-noindex']['spec']['headers']['customResponseHeaders'])->toBe(['X-Robots-Tag' => 'noindex, nofollow'])
        ->and($objects['Ingress/web']['metadata']['annotations'])->not->toHaveKey('traefik.ingress.kubernetes.io/router.middlewares');
});

it('gives the maintenance page nothing of the application', function () {
    $objects = ($this->named)(routes: [new Route('a.test', 80)], ingress: new Ingress, environment: ['KEY' => 'secret'], maintenance: '<h1>Soon</h1>');
    $pod = $objects['Deployment/web-maintenance']['spec']['template']['spec'];
    expect(json_encode($pod))->not->toContain('envFrom')->and($pod['automountServiceAccountToken'])->toBeFalse()
        ->and($objects['Ingress/web']['spec']['rules'][0]['http']['paths'][0]['backend']['service'])->toBe(['name' => 'web-maintenance', 'port' => ['number' => 8080]])
        ->and(PodSecurity::reaches(json_decode(json_encode($pod))))->toBe(['It runs as the service account default.'])
        ->and(array_keys(($this->named)(maintenance: 'x')))->not->toContain('Deployment/web-maintenance');
});
