<?php

use App\Services\Kubernetes\Action;
use App\Services\Kubernetes\Data\Container;
use App\Services\Kubernetes\Data\Credential;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\Data\ObservedObject;
use App\Services\Kubernetes\Data\Outcome;
use App\Services\Kubernetes\Data\SyncState;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\ObserverManifest;
use Illuminate\Support\Facades\Process;
use Tests\Support\Kubernetes\ContractWorld;

/*
 * What Coolify expects of a cluster. The fake gateway and the real one pass the same tests, so a test with the fake
 * proves something about a real cluster.
 */

dataset('worlds', ['fake', 'real']);

function world(string $kind): ContractWorld
{
    $world = test()->world = ContractWorld::open($kind, test()->target);
    $world->gateway->apply($world->cluster, [manifest('v1', 'Namespace', $world->namespace)]);

    return $world;
}

function manifest(string $api, string $kind, string $name, array $rest = [], ?string $namespace = null): array
{
    return ['apiVersion' => $api, 'kind' => $kind, 'metadata' => array_filter(['name' => $name, 'namespace' => $namespace])] + $rest;
}

function configMap(ContractWorld $world, array $data, string $name = 'settings'): array
{
    return manifest('v1', 'ConfigMap', $name, ['data' => $data], $world->namespace);
}

function deployment(ContractWorld $world): array
{
    $labels = ['app' => 'web'];

    return manifest('apps/v1', 'Deployment', 'web', ['spec' => [
        'replicas' => 0, 'selector' => ['matchLabels' => $labels],
        'template' => ['metadata' => ['labels' => $labels], 'spec' => ['containers' => [['name' => 'main', 'image' => 'busybox']]]],
    ]], $world->namespace);
}

function refusal(callable $run): ?KubernetesException
{
    try {
        $run();
    } catch (KubernetesException $exception) {
        return $exception;
    }

    return null;
}

function outcomes(array $results): array
{
    return array_map(fn ($result): string => $result->outcome->value, $results);
}

beforeEach(fn () => $this->target = $this);

it('watches a cluster with the read-only login that people apply', function () {
    $world = world('real');
    $read = fn (string $command): string => Process::env(['KUBECONFIG' => getenv('KUBERNETES_CONTRACT_KUBECONFIG')])->run($command)->throw()->output();
    $manifest = ObserverManifest::yaml();
    $world->kubectl(['apply', '-f', '-'], $manifest);
    try {
        $token = $world->eventually(fn () => $read(ObserverManifest::READ_TOKEN));
        $world->cluster->setCredential(new Credential($world->credential->server, $read(ObserverManifest::READ_CERTIFICATE), token: $token));
        $world->gateway->connect($world->cluster);
        $snapshot = $world->eventually(function () use ($world) {
            $snapshot = $world->gateway->snapshot($world->cluster);

            return $snapshot->resources === [] || collect($snapshot->resources)->contains(fn ($resource) => $resource->state === SyncState::Syncing) ? null : $snapshot;
        });
        $denied = collect($snapshot->resources)->where('state', SyncState::Denied)
            // The kinds of Kubernetes itself. Those of extensions are for the cluster admin.
            ->filter(fn ($resource) => preg_match('~^([a-z0-9]+|[a-z.]+\.k8s\.io/.+|[a-z]+/.+)$~', $resource->apiVersion))->map(fn ($resource) => $resource->kind)->values()->all();

        expect($world->gateway->discover($world->cluster)->uid)->not->toBeNull()
            ->and($denied)->toBe(['Secret'])
            ->and(refusal(fn () => $world->gateway->read($world->cluster, new ObjectRef('v1', 'Secret', ObserverManifest::NAME, ObserverManifest::NAMESPACE)))?->reason)->toBe(ErrorCode::Forbidden)
            ->and($world->gateway->apply($world->cluster, [configMap($world, ['key' => 'value'])])[0]->outcome)->toBe(Outcome::Failed);
    } finally {
        $world->kubectl(['delete', '--ignore-not-found', '--wait=false', '-f', '-'], $manifest);
    }
});

afterEach(fn () => isset($this->world) && $this->world->close());

it('describes a cluster before it is connected', function (string $kind) {
    $world = world($kind);
    $found = $world->gateway->probe($world->credential);

    expect($found->version)->toStartWith('v1.')
        ->and($found->platform)->toStartWith('linux/')
        ->and($found->uid)->toMatch('/^[0-9a-f-]{36}$/')
        ->and($found->find('apps/v1', 'Deployment')->subresources)->toContain('scale')
        ->and($found->find('v1', 'Node')->namespaced)->toBeFalse()
        ->and($found->find('v1', 'Pod')->verbs)->toContain('watch')
        ->and($found->find('v1', 'Nothing'))->toBeNull()
        ->and($world->gateway->discover($world->cluster)->uid)->toBe($found->uid);
})->with('worlds');

it('tells a wrong login from a cluster that does not answer', function (string $kind) {
    $world = world($kind);
    $wrong = new Credential($world->credential->server, $world->credential->ca, $world->credential->serverName, 'wrong-token');
    $gone = new Credential('https://127.0.0.1:9', $world->credential->ca, token: 'x');

    expect(refusal(fn () => $world->gateway->probe($wrong))?->reason)->toBe(ErrorCode::BadCredential)
        ->and(refusal(fn () => $world->gateway->probe($gone))?->reason)->toBe(ErrorCode::Unreachable);
})->with('worlds');

it('reports a connected cluster as healthy', function (string $kind) {
    $world = world($kind);
    $health = $world->eventually(fn () => ($found = $world->gateway->health($world->cluster))->connected ? $found : null);

    expect($health?->connected)->toBeTrue()
        ->and($health->error)->toBeNull()
        ->and($health->seenAt->diffInSeconds(now()))->toBeLessThan(120);
})->with('worlds');

it('shows everything first, and only the changes after it', function (string $kind) {
    $world = world($kind);
    $live = function () use ($world) {
        $first = $world->gateway->snapshot($world->cluster);

        return collect($first->resources)->every(fn ($r) => $r->state === SyncState::Live) && ! $first->more ? $first : null;
    };
    $first = $world->eventually($live);
    expect($first->full)->toBeTrue();
    $names = fn (array $objects) => array_map(fn (ObservedObject $o) => "{$o->plural}/{$o->object['metadata']['name']}", $objects);
    expect($names($first->objects))->toContain("namespaces/{$world->namespace}");

    $applied = $world->gateway->apply($world->cluster, [configMap($world, ['a' => 'hidden-value'])])[0];
    [$epoch, $cursor] = [$first->epoch, $first->cursor];
    $seen = $gone = [];
    $next = function () use ($world, &$epoch, &$cursor, &$seen, &$gone) {
        $page = $world->gateway->snapshot($world->cluster, $epoch, $cursor, 50);
        expect($page->full)->toBeFalse()->and($page->cursor)->toBeGreaterThanOrEqual($cursor);
        [$cursor, $epoch] = [$page->cursor, $page->epoch];
        array_push($seen, ...$page->objects);
        array_push($gone, ...$page->deleted);
    };
    $found = $world->eventually(function () use ($next, &$seen, $applied) {
        $next();

        return array_find($seen, fn (ObservedObject $o) => $o->uid() === $applied->uid);
    });
    expect($found)->not->toBeNull()
        ->and($found->apiVersion)->toBe('v1')
        ->and(json_encode($found->object))->not->toContain('hidden-value')
        ->and($names($seen))->not->toContain("namespaces/{$world->namespace}");

    $world->gateway->act($world->cluster, $applied->object, $applied->uid, Action::delete());
    expect($world->eventually(function () use ($next, &$gone, $applied) {
        $next();

        return in_array($applied->uid, $gone, true);
    }))->toBeTrue();
})->with('worlds');

it('starts again for a place that it does not know', function (string $kind) {
    $world = world($kind);

    expect($world->gateway->snapshot($world->cluster, 'another', 5)->full)->toBeTrue();
})->with('worlds');

it('gives a large snapshot in pages that miss nothing', function (string $kind) {
    $world = world($kind);
    $world->gateway->apply($world->cluster, array_map(fn (int $i) => configMap($world, ['a' => '1'], "page-$i"), range(1, 12)));
    $names = [];
    $world->eventually(function () use ($world, &$names) {
        $names = [];
        [$epoch, $cursor] = ['', 0];
        do {
            $page = $world->gateway->snapshot($world->cluster, $epoch, $cursor, 5);
            [$epoch, $cursor] = [$page->epoch, $page->cursor];
            array_push($names, ...array_map(fn ($o) => $o->object['metadata']['name'], array_filter($page->objects, fn ($o) => ($o->object['metadata']['namespace'] ?? null) === $world->namespace)));
        } while ($page->more);

        return count(preg_grep('/^page-/', array_unique($names))) === 12;
    });
    expect(array_values(array_unique(preg_grep('/^page-/', $names))))->toHaveCount(12);
})->with('worlds');

it('reads one object, and its contents only when told', function (string $kind) {
    $world = world($kind);
    $world->gateway->apply($world->cluster, [manifest('v1', 'Secret', 'login', ['data' => ['password' => base64_encode('hunter2')]], $world->namespace)]);
    $secret = new ObjectRef('v1', 'Secret', 'login', $world->namespace);
    $value = base64_encode('hunter2');

    expect(json_encode($world->gateway->read($world->cluster, $secret)))->not->toContain($value)
        ->and($world->gateway->read($world->cluster, $secret, true)['data']['password'])->toBe($value)
        ->and(refusal(fn () => $world->gateway->read($world->cluster, new ObjectRef('v1', 'Secret', 'none', $world->namespace)))?->reason)->toBe(ErrorCode::NotFound)
        ->and(refusal(fn () => $world->gateway->read($world->cluster, new ObjectRef('v1', 'Nothing', 'a', $world->namespace)))?->reason)->toBe(ErrorCode::NotFound)
        ->and(refusal(fn () => $world->gateway->read($world->cluster, new ObjectRef('v1', 'Secret', 'login')))?->reason)->toBe(ErrorCode::Invalid);
})->with('worlds');

it('changes nothing in a dry run', function (string $kind) {
    $world = world($kind);
    $world->gateway->apply($world->cluster, [configMap($world, ['a' => '1'])]);
    $results = $world->gateway->dryRun($world->cluster, [configMap($world, ['a' => '2']), configMap($world, ['a' => '1'], 'new')]);

    expect(outcomes($results))->toBe(['changed', 'created'])
        ->and($results[0]->before['data'])->toBe(['a' => '1'])
        ->and($results[0]->after['data'])->toBe(['a' => '2'])
        ->and($results[1]->before)->toBeNull()
        ->and($world->gateway->read($world->cluster, new ObjectRef('v1', 'ConfigMap', 'settings', $world->namespace), true)['data'])->toBe(['a' => '1'])
        ->and(refusal(fn () => $world->gateway->read($world->cluster, new ObjectRef('v1', 'ConfigMap', 'new', $world->namespace)))?->reason)->toBe(ErrorCode::NotFound);
})->with('worlds');

it('says what a dry run cannot check, because its namespace does not exist yet', function (string $kind) {
    $world = world($kind);
    $name = "{$world->namespace}-new";
    $results = $world->gateway->dryRun($world->cluster, [manifest('v1', 'Namespace', $name), manifest('v1', 'ConfigMap', 'a', [], $name)]);

    expect(outcomes($results))->toBe(['created', 'unchecked']);
})->with('worlds');

it('applies in order, tells what changed and drops what is not wanted any more', function (string $kind) {
    $world = world($kind);
    $apply = fn (array $data) => $world->gateway->apply($world->cluster, [configMap($world, $data)])[0];
    $created = $apply(['a' => '1', 'b' => '1']);
    $same = $apply(['a' => '1', 'b' => '1']);
    $changed = $apply(['a' => '2']);

    expect([$created->outcome, $same->outcome, $changed->outcome])->toBe([Outcome::Created, Outcome::Unchanged, Outcome::Changed])
        ->and($changed->uid)->toBe($created->uid)
        ->and($same->resourceVersion)->toBe($created->resourceVersion)
        ->and($changed->resourceVersion)->not->toBe($created->resourceVersion)
        ->and($created->object)->toEqual(new ObjectRef('v1', 'ConfigMap', 'settings', $world->namespace))
        ->and($world->gateway->read($world->cluster, $created->object, true)['data'])->toBe(['a' => '2']);
})->with('worlds');

it('stops at the first failure', function (string $kind) {
    $world = world($kind);
    $results = $world->gateway->apply($world->cluster, [
        configMap($world, ['a' => '1'], 'first'),
        manifest('v1', 'ConfigMap', 'second', [], 'coolify-contract-missing'),
        configMap($world, ['a' => '1'], 'third'),
    ]);

    expect(outcomes($results))->toBe(['created', 'failed', 'skipped'])
        ->and($results[1]->code)->toBe(ErrorCode::NotFound)
        ->and($results[1]->error)->toContain('coolify-contract-missing');
})->with('worlds');

it('takes a field of another program only when told', function (string $kind) {
    $world = world($kind);
    $world->outside(configMap($world, ['a' => 'theirs', 'b' => 'theirs']));
    $ours = [configMap($world, ['a' => 'ours'])];
    $results = $world->gateway->apply($world->cluster, $ours);
    $read = fn () => $world->gateway->read($world->cluster, new ObjectRef('v1', 'ConfigMap', 'settings', $world->namespace), true)['data'];

    expect($results[0]->code)->toBe(ErrorCode::Conflict)
        ->and($results[0]->conflicts[0]['field'])->toContain('data.a')
        ->and($results[0]->conflicts[0]['message'])->toContain('someone')
        ->and($read())->toEqual(['a' => 'theirs', 'b' => 'theirs'])
        ->and($world->gateway->dryRun($world->cluster, $ours)[0]->code)->toBe(ErrorCode::Conflict)
        ->and($world->gateway->apply($world->cluster, $ours, force: true)[0]->outcome)->toBe(Outcome::Changed)
        ->and($read())->toEqual(['a' => 'ours', 'b' => 'theirs']);
})->with('worlds');

it('restarts, scales, pauses and deletes a workload', function (string $kind) {
    $world = world($kind);
    $applied = $world->gateway->apply($world->cluster, [deployment($world)])[0];
    $act = fn (Action $action) => $world->gateway->act($world->cluster, $applied->object, $applied->uid, $action);
    $read = fn () => $world->gateway->read($world->cluster, $applied->object);

    expect($act(Action::restart())->uid)->toBe($applied->uid)
        ->and($read()['spec']['template']['metadata']['annotations'])->toHaveKey('kubectl.kubernetes.io/restartedAt');
    $act(Action::pause());
    expect($read()['spec']['paused'])->toBeTrue();
    $act(Action::resume());
    expect($read()['spec']['paused'] ?? false)->toBeFalse();
    $act(Action::pause());
    $act(Action::scale(2));
    expect($read()['spec']['replicas'])->toBe(2);
    $act(Action::delete());
    expect($world->eventually(fn () => refusal($read)?->reason === ErrorCode::NotFound))->toBeTrue();
})->with('worlds');

it('does nothing with an object that is not the one that was shown', function (string $kind) {
    $world = world($kind);
    $applied = $world->gateway->apply($world->cluster, [deployment($world)])[0];
    $try = fn (Action $action, string $uid, ?string $version = null) => refusal(fn () => $world->gateway->act($world->cluster, $applied->object, $uid, $action, $version))?->reason;
    $other = '00000000-0000-0000-0000-000000000000';

    expect(array_map(fn (Action $action) => $try($action, $other), [Action::restart(), Action::scale(1), Action::pause(), Action::delete()]))->toBe(array_fill(0, 4, ErrorCode::Conflict))
        ->and($try(Action::pause(), $applied->uid, '1'))->toBe(ErrorCode::Conflict)
        ->and($try(Action::cordon(), $applied->uid))->toBe(ErrorCode::Invalid)
        ->and($world->gateway->read($world->cluster, $applied->object)['spec']['replicas'])->toBe(0);
})->with('worlds');

it('stops and allows new pods on a server', function (string $kind) {
    $world = world($kind);
    $node = $world->eventually(fn () => array_find($world->gateway->snapshot($world->cluster)->objects, fn (ObservedObject $o) => $o->plural === 'nodes'));
    $ref = new ObjectRef('v1', 'Node', $node->object['metadata']['name']);
    $read = fn () => $world->gateway->read($world->cluster, $ref)['spec']['unschedulable'] ?? false;

    $world->gateway->act($world->cluster, $ref, $node->uid(), Action::cordon());
    expect($read())->toBeTrue();
    $world->gateway->act($world->cluster, $ref, $node->uid(), Action::uncordon());
    expect($read())->toBeFalse();
})->with('worlds');

it('answers what the login may do', function (string $kind) {
    $world = world($kind);

    expect($world->gateway->access($world->cluster, [['verb' => 'list', 'resource' => 'pods'], ['verb' => 'patch', 'group' => 'apps', 'resource' => 'deployments', 'namespace' => $world->namespace]]))->toBe([true, true]);
})->with('worlds');

it('reads the log of the container of exactly that pod, opens a terminal and evicts it', function (string $kind) {
    $world = world($kind);
    $world->pod('writer', ['one', 'two', 'three']);
    $ref = new ObjectRef('v1', 'Pod', 'writer', $world->namespace);
    $uid = $world->gateway->read($world->cluster, $ref)['metadata']['uid'];
    $container = new Container($world->namespace, 'writer', $uid, 'main');
    $other = new Container($world->namespace, 'writer', '00000000-0000-0000-0000-000000000000', 'main');
    $texts = fn (iterable $lines) => array_map(fn ($line) => $line->text, iterator_to_array(is_array($lines) ? new ArrayIterator($lines) : $lines, false));

    $page = $world->gateway->logs($world->cluster, $container);
    expect($texts($page->lines))->toBe(['one', 'two', 'three'])
        ->and($page->truncated)->toBeFalse()
        ->and($page->lines[0]->time)->toMatch('/^\d{4}-\d\d-\d\dT/')
        ->and($texts($world->gateway->logs($world->cluster, $container, tail: 1)->lines))->toBe(['three'])
        ->and(refusal(fn () => $world->gateway->logs($world->cluster, $other))?->reason)->toBe(ErrorCode::Conflict)
        ->and(refusal(fn () => $world->gateway->logs($world->cluster, new Container($world->namespace, 'writer', $uid, 'none')))?->reason)->toBe(ErrorCode::Refused);

    $followed = [];
    foreach ($world->gateway->follow($world->cluster, $container, tail: 2) as $line) {
        $followed[] = $line->text;
        if (count($followed) === 2) {
            break;
        }
    }
    expect($followed)->toBe(['two', 'three'])
        ->and(strlen($world->gateway->openExec($world->cluster, $container, ['sh'])))->toBeGreaterThanOrEqual(32)
        ->and(refusal(fn () => $world->gateway->openExec($world->cluster, $other, ['sh']))?->reason)->toBe(ErrorCode::Conflict)
        ->and(refusal(fn () => $world->gateway->openExec($world->cluster, $container, []))?->reason)->toBe(ErrorCode::Invalid);

    $world->gateway->act($world->cluster, $ref, $uid, Action::evict());
    expect($world->eventually(fn () => refusal(fn () => $world->gateway->read($world->cluster, $ref))?->reason === ErrorCode::NotFound))->toBeTrue();
})->with('worlds');

it('runs a command and gives its exact bytes', function (string $kind) {
    $world = world($kind);
    $world->pod('worker', []);
    $uid = $world->gateway->read($world->cluster, new ObjectRef('v1', 'Pod', 'worker', $world->namespace))['metadata']['uid'];
    $container = new Container($world->namespace, 'worker', $uid, 'main');
    $run = fn (array $command, string $input = '') => $world->gateway->run($world->cluster, $container, $command, $input);
    $bytes = random_bytes(200_000)."\0\r\n\xFF";

    expect($run(['cat'], $bytes)->output)->toBe($bytes)
        ->and($run(['cat'])->output)->toBe('')
        ->and($run(['true'])->successful())->toBeTrue();
    // A command has the time that its caller gives, whether that is less or more than the usual minute.
    $timed = fn (int $seconds, string $sleep) => $world->gateway->run($world->cluster, $container, ['sleep', $sleep], seconds: $seconds);
    expect(refusal(fn () => $timed(2, '30')))->not->toBeNull()
        ->and($timed(120, $kind === 'fake' ? '1' : '70')->successful())->toBeTrue();
    $failed = $run(['sh', '-c', 'echo out; echo wrong >&2; exit 3']);
    expect([$failed->exitCode, $failed->output, trim($failed->error), $failed->successful()])->toBe([3, "out\n", 'wrong', false])
        ->and(refusal(fn () => $run([]))?->reason)->toBe(ErrorCode::Invalid)
        ->and(refusal(fn () => $world->gateway->run($world->cluster, new Container($world->namespace, 'worker', '00000000-0000-0000-0000-000000000000', 'main'), ['true']))?->reason)->toBe(ErrorCode::Conflict);
})->with('worlds');

it('copies exact bytes out of and into a container', function (string $kind) {
    $world = world($kind);
    $world->pod('worker', []);
    $uid = $world->gateway->read($world->cluster, new ObjectRef('v1', 'Pod', 'worker', $world->namespace))['metadata']['uid'];
    $container = new Container($world->namespace, 'worker', $uid, 'main');
    $bytes = random_bytes(3_000_000)."\0\r\n\xFF";
    $path = '/tmp/copy-'.bin2hex(random_bytes(6));
    $in = fn (string $content, string $command) => $world->gateway->copyIn($world->cluster, $container, ['sh', '-c', $command], tap(fopen('php://temp', 'w+b'), function ($stream) use ($content) {
        fwrite($stream, $content);
        rewind($stream);
    }));
    $out = fn (string $command) => $world->gateway->copyOut($world->cluster, $container, ['sh', '-c', $command]);
    $all = fn (iterable $parts) => implode('', iterator_to_array($parts, false));

    expect($in($bytes, "cat > $path; wc -c < $path")->output)->toContain((string) strlen($bytes))
        ->and($all($out("cat $path")) === $bytes)->toBeTrue()
        ->and($all($out("rm $path")))->toBe('')
        ->and($in('', 'cat')->output)->toBe('');
    $failed = $in('x', 'cat >/dev/null; echo wrong >&2; exit 3');
    expect([$failed->exitCode, trim($failed->error)])->toBe([3, 'wrong'])
        ->and(refusal(fn () => $out('echo no >&2; exit 1')))->reason->toBe(ErrorCode::Refused)->getMessage()->toContain('no')
        ->and(refusal(fn () => $all($out('echo half; exit 1'))))->not->toBeNull();
})->with('worlds');

it('sets and removes labels', function (string $kind) {
    $world = world($kind);
    [$applied] = $world->gateway->apply($world->cluster, [configMap($world, ['a' => 'b'])]);
    $label = fn (array $labels) => $world->gateway->act($world->cluster, $applied->object, $applied->uid, Action::label($labels));
    $read = fn () => $world->gateway->read($world->cluster, $applied->object)['metadata']['labels'] ?? [];

    $label(['example.com/tier' => 'web', 'old' => 'yes']);
    expect($read())->toMatchArray(['example.com/tier' => 'web', 'old' => 'yes']);
    $label(['old' => null]);
    expect($read())->toHaveKey('example.com/tier')->not->toHaveKey('old');
})->with('worlds');

it('adds a debug container to a running pod, and runs a command in it', function (string $kind) {
    $world = world($kind);
    $world->pod('worker', []);
    $ref = new ObjectRef('v1', 'Pod', 'worker', $world->namespace);
    $uid = $world->gateway->read($world->cluster, $ref)['metadata']['uid'];
    $world->gateway->act($world->cluster, $ref, $uid, Action::debug('debug-1', 'busybox', 'main'));
    $state = fn () => collect($world->gateway->read($world->cluster, $ref)['status']['ephemeralContainerStatuses'] ?? [])->firstWhere('name', 'debug-1')['state'] ?? [];

    expect($world->eventually(fn () => array_key_exists('running', $state())))->toBeTrue()
        ->and($world->gateway->run($world->cluster, new Container($world->namespace, 'worker', $uid, 'debug-1'), ['echo', 'here'])->output)->toBe("here\n");
})->with('worlds');

it('resizes a running pod without a restart', function (string $kind) {
    $world = world($kind);
    $world->pod('worker', [], ['requests' => ['cpu' => '20m', 'memory' => '16Mi'], 'limits' => ['cpu' => '200m', 'memory' => '64Mi']]);
    $ref = new ObjectRef('v1', 'Pod', 'worker', $world->namespace);
    $before = $world->gateway->read($world->cluster, $ref);
    $world->gateway->act($world->cluster, $ref, $before['metadata']['uid'], Action::resize('main', ['cpu' => '30m'], ['memory' => '96Mi']));
    $live = fn () => $world->gateway->read($world->cluster, $ref);
    expect($live()['spec']['containers'][0]['resources'])->toEqual(['requests' => ['cpu' => '30m', 'memory' => '16Mi'], 'limits' => ['cpu' => '200m', 'memory' => '96Mi']]);
    if ($kind !== 'fake') {
        // What the container has in fact, and that nothing waits.
        expect($world->eventually(fn () => ($live()['status']['containerStatuses'][0]['resources']['limits']['memory'] ?? null) === '96Mi'
            && ($live()['status']['observedGeneration'] ?? 0) >= $live()['metadata']['generation']))->toBeTrue();
    }
    expect([$live()['metadata']['uid'], $live()['status']['containerStatuses'][0]['restartCount']])->toBe([$before['metadata']['uid'], 0]);

    $error = refusal(fn () => $world->gateway->act($world->cluster, $ref, 'another', Action::resize('main', ['cpu' => '40m'], [])));
    expect($error?->reason)->toBeIn([ErrorCode::Conflict, ErrorCode::NotFound]);
})->with('worlds');

it('tells that an image has no shell, and reads its files through a debug container', function () {
    $world = world('real');
    $world->outside(['apiVersion' => 'v1', 'kind' => 'Pod', 'metadata' => ['name' => 'bare', 'namespace' => $world->namespace],
        'spec' => ['containers' => [['name' => 'main', 'image' => 'registry.k8s.io/pause:3.10']], 'terminationGracePeriodSeconds' => 0]]);
    $ref = new ObjectRef('v1', 'Pod', 'bare', $world->namespace);
    $state = fn (string $list, string $name) => collect($world->gateway->read($world->cluster, $ref)['status'][$list] ?? [])->firstWhere('name', $name)['state'] ?? [];
    expect($world->eventually(fn () => array_key_exists('running', $state('containerStatuses', 'main'))))->toBeTrue();
    $uid = $world->gateway->read($world->cluster, $ref)['metadata']['uid'];
    $result = $world->gateway->run($world->cluster, new Container($world->namespace, 'bare', $uid, 'main'), ['sh', '-c', 'exit 0']);
    expect($result->successful())->toBeFalse()->and($result->exitCode)->toBeIn([-1, 126, 127]);

    $world->gateway->act($world->cluster, $ref, $uid, Action::debug('debug-1', config('constants.kubelink.debug_image'), 'main'));
    expect($world->eventually(fn () => array_key_exists('running', $state('ephemeralContainerStatuses', 'debug-1'))))->toBeTrue();
    $files = $world->gateway->run($world->cluster, new Container($world->namespace, 'bare', $uid, 'debug-1'), ['sh', '-c', 'ls /proc/1/root/ && cat /proc/1/comm']);
    expect($files->error)->toBe('')->and($files->successful())->toBeTrue()->and($files->output)->toContain('pause');
});

it('opens a terminal once with its ticket', function () {
    $world = world('real');
    $world->pod('shell', []);
    $uid = $world->gateway->read($world->cluster, new ObjectRef('v1', 'Pod', 'shell', $world->namespace))['metadata']['uid'];
    $ticket = $world->gateway->openExec($world->cluster, new Container($world->namespace, 'shell', $uid, 'main'), ['sh']);

    $shown = $world->terminal($ticket, "stty size; echo sum-$((40+2)); exit 7\n");
    expect($shown)->toContain('30 100')->toContain('sum-42')->toContain('"exit_code":7')
        ->and($world->terminal($ticket, "id\n"))->not->toContain(' 101 ')->not->toContain('uid=')
        ->and($world->terminal('not-a-ticket', "id\n"))->not->toContain('uid=');
});

it('has the usage only when the cluster measures it', function (string $kind) {
    $world = world($kind);
    $usage = $world->gateway->usage($world->cluster);

    expect($usage->nodes === null || is_array($usage->nodes))->toBeTrue()
        ->and(($usage->nodes === null) === ($usage->pods === null))->toBeTrue();
})->with('worlds');

it('replaces an object that nobody else changed, and keeps what only the cluster may write', function (string $kind) {
    $world = world($kind);
    $world->outside(configMap($world, ['a' => '1', 'b' => '2']));
    $ref = new ObjectRef('v1', 'ConfigMap', 'settings', $world->namespace);
    $seen = $world->gateway->manifest($world->cluster, $ref);
    $new = $seen->with(['data'], (object) ['a' => '3']);

    $dry = $world->gateway->replace($world->cluster, $ref, $seen->uid(), $seen->version(), $new, true);
    expect([$dry->outcome, (array) $dry->before->get(['data']), (array) $dry->after->get(['data'])])->toBe([Outcome::Changed, ['a' => '1', 'b' => '2'], ['a' => '3']])
        ->and($world->gateway->read($world->cluster, $ref, true)['data'])->toBe(['a' => '1', 'b' => '2']);

    $done = $world->gateway->replace($world->cluster, $ref, $seen->uid(), $seen->version(), $new);
    expect($done->outcome)->toBe(Outcome::Changed)
        ->and($done->after->uid())->toBe($seen->uid())
        ->and($done->after->version())->not->toBe($seen->version())
        ->and($world->gateway->read($world->cluster, $ref, true)['data'])->toBe(['a' => '3']);

    // What the person saw is old now.
    $stale = refusal(fn () => $world->gateway->replace($world->cluster, $ref, $seen->uid(), $seen->version(), $seen));
    $other = refusal(fn () => $world->gateway->replace($world->cluster, $ref, 'another', $done->after->version(), $seen));
    expect([$stale?->reason, $other?->reason])->toBe([ErrorCode::Conflict, ErrorCode::Conflict]);
    foreach ([['kind', 'Secret'], ['metadata.name', 'x'], ['metadata.namespace', 'default']] as [$path, $value]) {
        $moved = refusal(fn () => $world->gateway->replace($world->cluster, $ref, $seen->uid(), $done->after->version(), $seen->with(explode('.', $path), $value)));
        expect($moved?->reason)->toBe(ErrorCode::Invalid);
    }
})->with('worlds');

it('replaces a Secret whose values the person does not see', function (string $kind) {
    $world = world($kind);
    $world->outside(manifest('v1', 'Secret', 'login', ['data' => ['user' => base64_encode('me'), 'password' => base64_encode('old-pass')]], $world->namespace));
    $ref = new ObjectRef('v1', 'Secret', 'login', $world->namespace);
    $seen = $world->gateway->manifest($world->cluster, $ref);
    expect((array) $seen->get(['data']))->toEqual(['user' => '(hidden)', 'password' => '(hidden)'])
        ->and((array) $world->gateway->manifest($world->cluster, $ref, true)->get(['data']))->toEqual(['user' => base64_encode('me'), 'password' => base64_encode('old-pass')]);

    $done = $world->gateway->replace($world->cluster, $ref, $seen->uid(), $seen->version(), $seen->with(['data', 'password'], base64_encode('new-pass')));
    expect((array) $done->after->get(['data']))->toEqual(['user' => '(hidden)', 'password' => '(hidden, new)'])
        ->and($world->gateway->read($world->cluster, $ref, true)['data'])->toEqual(['user' => base64_encode('me'), 'password' => base64_encode('new-pass')]);
    $unknown = refusal(fn () => $world->gateway->replace($world->cluster, $ref, $seen->uid(), $done->after->version(), $seen->with(['data', 'more'], '(hidden)')));
    expect($unknown?->reason)->toBe(ErrorCode::Invalid);
})->with('worlds');
