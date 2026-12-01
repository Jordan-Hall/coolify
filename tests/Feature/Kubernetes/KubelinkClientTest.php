<?php

use App\Models\InstanceSettings;
use App\Models\KubernetesCluster;
use App\Services\Kubernetes\Action;
use App\Services\Kubernetes\Data\Container;
use App\Services\Kubernetes\Data\Credential;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\Helm\ReleaseRef;
use App\Services\Kubernetes\KubelinkClient;
use App\Services\Kubernetes\KubelinkRuntime;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    config(['constants.kubelink.url' => 'http://kubelink.test']);
    $this->cluster = new KubernetesCluster(['uuid' => 'abc']);
    $this->cluster->setCredential(new Credential('https://10.0.0.1:6443', token: 'secret-token'));
    $this->client = new KubelinkClient;
});

function kubelinkError(string $code, string $message = 'It failed.', array $conflicts = [], int $status = 400)
{
    return Http::response(['error' => compact('code', 'message', 'conflicts')], $status);
}

it('is the gateway of the application', function () {
    expect(app(KubernetesGateway::class))->toBeInstanceOf(KubelinkClient::class);
});

it('logs in to kubelink and sends what the cluster needs', function () {
    Http::fake(['*' => Http::response(['started' => true])]);
    $this->client->connect($this->cluster);

    Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
        && $request->url() === 'http://kubelink.test/v1/clusters/abc'
        && $request->hasHeader('Authorization', 'Bearer '.KubelinkRuntime::token())
        && $request->data() === ['server' => 'https://10.0.0.1:6443', 'token' => 'secret-token']);
});

it('connects the cluster again after a restart of kubelink', function () {
    Http::fakeSequence()
        ->push(['error' => ['code' => 'unknown_cluster', 'message' => '', 'conflicts' => []]], 428)
        ->push(['started' => true])
        ->push([true]);

    expect($this->client->access($this->cluster, [['verb' => 'list', 'resource' => 'pods']]))->toBe([true]);
    Http::assertSentCount(3);
});

it('tries only once more', function () {
    Http::fake(['*/abc' => Http::response([]), '*' => kubelinkError('unknown_cluster', status: 428)]);

    expect(fn () => $this->client->usage($this->cluster))->toThrow(KubernetesException::class);
    Http::assertSentCount(3);
});

it('keeps the reason of every failure', function (ErrorCode $code) {
    Http::fake(['*/abc' => Http::response([]), '*' => kubelinkError($code->value, 'It failed.', [['field' => '.a', 'message' => 'm']])]);
    try {
        $this->client->usage($this->cluster);
    } catch (KubernetesException $exception) {
        expect($exception->reason)->toBe($code)->and($exception->getMessage())->toBe('It failed.')->and($exception->conflicts)->toBe([['field' => '.a', 'message' => 'm']]);

        return;
    }
    $this->fail('Nothing failed.');
})->with(ErrorCode::cases());

it('knows every reason that kubelink has', function () {
    preg_match_all('/(?<!Status)Code::(\w+)\b/', file_get_contents(base_path('kubelink/src/error.rs')), $found);
    $names = array_unique(array_map(fn (string $name) => Str::snake($name), $found[1]));

    expect($names)->not->toBeEmpty()
        ->and(array_values(array_diff($names, array_column(ErrorCode::cases(), 'value'))))->toBe([]);
});

it('says when kubelink does not answer, or answers something else', function (Closure $answer) {
    Http::fake(['*' => $answer]);
    expect(fn () => $this->client->probe(new Credential('https://a.test', token: 'x')))->toThrow(fn (KubernetesException $e) => expect($e->reason)->toBe(ErrorCode::KubelinkDown));
})->with([
    'no connection' => [fn () => Http::failedConnection()],
    'a proxy' => [fn () => Http::response('<html>', 502)],
    'no JSON' => [fn () => Http::response('hello')],
]);

it('asks for the changes since a place', function () {
    Http::fake(['*' => Http::response([
        'health' => ['connected' => false, 'seen_at' => 1700000000, 'code' => 'unreachable', 'error' => 'gone'],
        'epoch' => 'e2', 'cursor' => 9, 'full' => false, 'more' => true, 'objects' => [['api_version' => 'v1', 'plural' => 'pods', 'object' => ['metadata' => ['uid' => 'u1']]]],
        'deleted' => ['u2'], 'resources' => [['group' => 'apps', 'version' => 'v1', 'plural' => 'deployments', 'kind' => 'Deployment', 'namespaced' => true, 'state' => 'denied', 'seen_at' => null, 'error' => 'no']],
    ])]);
    $page = $this->client->snapshot($this->cluster, 'e1', 7, 100);

    expect($page->objects[0]->uid())->toBe('u1')
        ->and($page->health->code)->toBe(ErrorCode::Unreachable)
        ->and($page->health->seenAt->getTimestamp())->toBe(1700000000)
        ->and($page->resources[0]->apiVersion)->toBe('apps/v1');
    Http::assertSent(fn (Request $request) => $request->url() === 'http://kubelink.test/v1/clusters/abc/snapshot?epoch=e1&cursor=7&limit=100');
});

it('keeps empty objects and fractions of a manifest', function () {
    Http::fake(['*' => Http::response([])]);
    $this->client->apply($this->cluster, [['spec' => ['emptyDir' => (object) [], 'weight' => 1.0, 'list' => []]]]);

    Http::assertSent(fn (Request $request) => $request->body() === '{"manifests":[{"spec":{"emptyDir":{},"weight":1.0,"list":[]}}],"force":false}');
});

it('sends an action with the object that was shown', function () {
    Http::fake(['*' => Http::response(['uid' => 'u1', 'resource_version' => null])]);
    $this->client->act($this->cluster, new ObjectRef('apps/v1', 'Deployment', 'web', 'n'), 'u1', Action::scale(3), '7');

    Http::assertSent(fn (Request $request) => $request->data() === [
        'target' => ['api_version' => 'apps/v1', 'kind' => 'Deployment', 'namespace' => 'n', 'name' => 'web'],
        'uid' => 'u1', 'resource_version' => '7', 'action' => ['type' => 'scale', 'replicas' => 3],
    ]);
});

it('gives the lines of a followed log one by one', function () {
    Http::fake(['*' => Http::response("{\"time\":\"t1\",\"text\":\"one\"}\n{\"time\":\"t2\",\"text\":\"two\"}\n")]);
    $lines = iterator_to_array($this->client->follow($this->cluster, new Container('n', 'p', 'u', 'c')));

    expect(array_column(array_map(fn ($line) => (array) $line, $lines), 'text'))->toBe(['one', 'two']);
});

it('refuses a negative number of replicas', function () {
    Action::scale(-1);
})->throws(InvalidArgumentException::class);

it('tells where the name of a server may lead', function (string $server, bool $cloud, array $allowed, array $expected, bool $localhost = false) {
    config(['constants.coolify.self_hosted' => ! $cloud]);
    InstanceSettings::unguarded(fn () => InstanceSettings::query()->updateOrCreate(['id' => 0], ['webhook_allowed_internal_hosts' => $allowed, 'webhook_allow_localhost' => $localhost]));
    Http::fake(['*' => Http::response(['error' => ['code' => 'unreachable', 'message' => 'x']], 502)]);
    rescue(fn () => $this->client->probe(new Credential($server, token: 't')), report: false);
    Http::assertSent(fn ($request) => array_diff_key($request->data(), ['server' => 1, 'token' => 1]) === $expected);
})->with([
    'a name' => ['https://k8s.example.com:6443', false, ['10.0.0.0/8'], ['network' => 'private', 'allow' => ['10.0.0.0/8']]],
    'a name in the cloud' => ['https://k8s.example.com', true, [], ['network' => 'public', 'allow' => []]],
    'this machine' => ['https://localhost', false, [], ['network' => 'private', 'allow' => ['127.0.0.0/8', '::1']], true],
    'an address' => ['https://10.0.0.1:6443', false, [], []],
    'an IPv6 address' => ['https://[fd00::1]:6443', true, [], []],
    'a name that the operator allows' => ['https://K8s.example.com.', true, ['k8s.example.com'], []],
]);

it('reads, upgrades and rolls back a release', function () {
    $object = ['api_version' => 'v1', 'kind' => 'ConfigMap', 'name' => 'web', 'namespace' => 'shop', 'outside' => false, 'hook' => false, 'manifest' => ['apiVersion' => 'v1', 'kind' => 'ConfigMap', 'metadata' => ['name' => 'web', 'namespace' => 'shop'], 'data' => (object) []]];
    Http::fake([
        '*/helm/release' => fn () => Http::response(['revision' => 2, 'status' => 'deployed', 'chart' => ['name' => 'web', 'version' => '1.2.3', 'complete' => false], 'values' => ['a' => (object) []], 'defaults' => (object) [], 'schema' => null, 'objects' => [$object], 'server_side' => true, 'history' => [['revision' => 2, 'status' => 'deployed']]]),
        '*/helm/upgrade' => fn () => Http::response(['revision' => 3, 'status' => 'deployed', 'values' => ['a' => 1], 'objects' => [$object]]),
        '*/helm/rollback' => fn () => Http::response(['revision' => 4, 'status' => 'deployed']),
    ]);
    $ref = new ReleaseRef('shop', 'web');
    $release = $this->client->release($this->cluster, $ref, 2);
    expect([$release->revision, $release->chart, $release->version, $release->isComplete, $release->serverSide, $release->history])->toBe([2, 'web', '1.2.3', false, true, [['revision' => 2, 'status' => 'deployed']]])
        ->and($release->values)->toEqual((object) ['a' => (object) []])
        ->and($this->client->upgradeRelease($this->cluster, $ref, 2, 'a: 1', "\x1f\x8b", force: true, dry: true)->values)->toEqual((object) ['a' => 1])
        ->and($this->client->rollbackRelease($this->cluster, $ref, 3, 2, wide: true))->toBe(4);
    $at = ['namespace' => 'shop', 'name' => 'web'];
    foreach (['release' => ['revision' => 2], 'upgrade' => ['revision' => 2, 'values' => 'a: 1', 'chart' => 'H4s=', 'force' => true, 'wide' => false, 'dry' => true], 'rollback' => ['revision' => 3, 'to' => 2, 'force' => false, 'wide' => true]] as $name => $body) {
        Http::assertSent(fn (Request $request) => $request->url() === "http://kubelink.test/v1/clusters/abc/helm/$name" && $request->method() === 'POST' && $request->data() === $at + $body);
    }
});

it('keeps why Helm refused', function (string $call, array $arguments) {
    Http::fake(['*' => fn () => kubelinkError('conflict', 'The release changed.', status: 409)]);
    expect(fn () => $this->client->$call($this->cluster, new ReleaseRef('shop', 'web'), ...$arguments))->toThrow(fn (KubernetesException $exception) => expect([$exception->reason, $exception->getMessage()])->toBe([ErrorCode::Conflict, 'The release changed.']));
})->with(['read' => ['release', []], 'upgrade' => ['upgradeRelease', [1, '']], 'rollback' => ['rollbackRelease', [2, 1]]]);
