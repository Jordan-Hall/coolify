<?php

namespace Tests\Support\Kubernetes;

use App\Services\Kubernetes\Data\ApiResource;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use Illuminate\Support\Str;

/** The API server of a cluster, in memory. The contract suite proves that it behaves like a real one. */
class FakeCluster
{
    public readonly string $uid;

    public string $epoch;

    public bool $online = true;

    /** @var array<string, array> Objects by kind, namespace and name. */
    public array $objects = [];

    /** @var list<array{uid: string, key: ?string}> Every change. The place in the list is the cursor. */
    public array $changes = [];

    /** @var array<string, array<string, string>> The manager of every field of an object. */
    private array $managers = [];

    /** @var array<string, list<string>> */
    public array $lines = [];

    /** @var array<string, list<string>> What "uid/container" wrote before it started again. */
    public array $previous = [];

    /** @var list<string> Plurals that the credential may not read. */
    public array $denied = [];

    /** @var list<ApiResource> */
    public array $resources;

    public ?array $usage = null;

    /** The state in which a debug container starts. */
    public array $debugState = ['running' => ['startedAt' => '2026-01-01T00:00:00Z']];

    /** @var list<string> Why the next evictions do not happen. */
    public array $blockedEvictions = [];

    private int $version = 0;

    public function __construct(public string $endpoint = 'https://cluster.test:6443', public string $token = 'test-token', public string $kubernetes = 'v1.37.2+k3s1')
    {
        $this->uid = (string) Str::uuid();
        $this->epoch = Str::random(8);
        $all = ['create', 'delete', 'deletecollection', 'get', 'list', 'patch', 'update', 'watch'];
        $resource = fn (string $group, string $version, string $plural, string $kind, array $subresources = [], bool $namespaced = true) => new ApiResource($group, $version, $plural, $kind, $namespaced, $all, $subresources, true);
        $this->resources = [
            $resource('', 'v1', 'namespaces', 'Namespace', ['status', 'finalize'], false),
            $resource('', 'v1', 'nodes', 'Node', ['status', 'proxy'], false),
            $resource('', 'v1', 'pods', 'Pod', ['status', 'log', 'exec', 'eviction', 'attach', 'portforward', 'proxy']),
            $resource('', 'v1', 'configmaps', 'ConfigMap'),
            $resource('', 'v1', 'secrets', 'Secret'),
            $resource('', 'v1', 'services', 'Service', ['status']),
            $resource('', 'v1', 'events', 'Event'),
            $resource('', 'v1', 'persistentvolumeclaims', 'PersistentVolumeClaim', ['status']),
            $resource('', 'v1', 'resourcequotas', 'ResourceQuota', ['status']),
            $resource('', 'v1', 'limitranges', 'LimitRange'),
            $resource('apps', 'v1', 'deployments', 'Deployment', ['status', 'scale']),
            $resource('apps', 'v1', 'statefulsets', 'StatefulSet', ['status', 'scale']),
            $resource('apps', 'v1', 'daemonsets', 'DaemonSet', ['status']),
            $resource('apps', 'v1', 'replicasets', 'ReplicaSet', ['status', 'scale']),
            $resource('batch', 'v1', 'jobs', 'Job', ['status']),
            $resource('batch', 'v1', 'cronjobs', 'CronJob', ['status']),
        ];
        foreach (['default', 'kube-system'] as $name) {
            $this->put(['apiVersion' => 'v1', 'kind' => 'Namespace', 'metadata' => ['name' => $name]]);
        }
        $this->put(['apiVersion' => 'v1', 'kind' => 'Node', 'metadata' => ['name' => 'node-1'], 'spec' => ['podCIDR' => '10.42.0.0/24']]);
        $this->change(new ObjectRef('v1', 'Node', 'node-1'), fn (array $node): array => $node + ['status' => ['conditions' => [['type' => 'Ready', 'status' => 'True']]]]);
    }

    /** Adds a kind, as a CustomResourceDefinition does. */
    public function kind(string $apiVersion, string $plural, string $kind, bool $namespaced = true): void
    {
        [$group, $version] = explode('/', $apiVersion);
        $this->resources[] = new ApiResource($group, $version, $plural, $kind, $namespaced, ['create', 'delete', 'get', 'list', 'patch', 'update', 'watch'], ['status'], true);
    }

    public function resource(string $apiVersion, string $kind): ApiResource
    {
        return array_find($this->resources, fn (ApiResource $r): bool => $r->apiVersion() === $apiVersion && $r->kind === $kind)
            ?? throw new KubernetesException(ErrorCode::NotFound, "The cluster has no kind $kind in $apiVersion.");
    }

    public function key(ObjectRef $ref): string
    {
        $namespaced = $this->resource($ref->apiVersion, $ref->kind)->namespaced;
        if ($namespaced && blank($ref->namespace)) {
            throw new KubernetesException(ErrorCode::Invalid, 'The object needs a namespace.');
        }

        return implode('/', [$ref->apiVersion, $ref->kind, $namespaced ? $ref->namespace : '', $ref->name]);
    }

    public function get(ObjectRef $ref): array
    {
        return $this->objects[$this->key($ref)] ?? throw new KubernetesException(ErrorCode::NotFound, "{$ref->kind} {$ref->name} not found");
    }

    /** Writes an object as someone who is not Coolify. */
    public function put(array $object, string $manager = 'kubectl'): array
    {
        unset($object['metadata']['resourceVersion']);

        return $this->merge($object, $manager, true);
    }

    /** Server-side apply: a manager owns the fields that it sends, and drops the ones that it stops to send. */
    public function merge(array $manifest, string $manager, bool $force, bool $dry = false): array
    {
        $ref = ObjectRef::of($manifest);
        $key = $this->key($ref);
        if ($this->resource($ref->apiVersion, $ref->kind)->namespaced && ! isset($this->objects["v1/Namespace//{$ref->namespace}"])) {
            throw new KubernetesException(ErrorCode::NotFound, "namespaces \"{$ref->namespace}\" not found");
        }
        unset($manifest['status']);
        $live = $this->objects[$key] ?? null;
        $owners = $this->managers[$key] ?? [];
        foreach (['uid', 'resourceVersion'] as $field) {
            if (isset($manifest['metadata'][$field]) && $manifest['metadata'][$field] !== ($live['metadata'][$field] ?? null)) {
                throw new KubernetesException(ErrorCode::Conflict, "The $field is another.");
            }
        }
        $wanted = $this->flatten($this->byName($manifest));
        $has = $live ? $this->flatten($this->byName($live)) : [];
        $conflicts = [];
        foreach ($wanted as $path => $value) {
            $owner = $owners[$path] ?? $manager;
            if ($owner !== $manager && ($has[$path] ?? null) != $value) {
                $conflicts[] = ['field' => str_replace('.[', '[', '.'.str_replace("\0", '.', $path)), 'message' => "conflict with \"$owner\""];
            }
        }
        if ($conflicts !== [] && ! $force) {
            throw new KubernetesException(ErrorCode::Conflict, 'Another manager owns '.count($conflicts).' of the fields.', $conflicts);
        }
        $new = $this->byName($live ?? ['apiVersion' => $ref->apiVersion, 'kind' => $ref->kind, 'metadata' => []]);
        foreach ($owners as $path => $owner) {
            if ($owner === $manager && ! array_key_exists($path, $wanted)) {
                data_forget($new, explode("\0", $path));
                unset($owners[$path]);
            }
        }
        foreach ($wanted as $path => $value) {
            data_set($new, explode("\0", $path), $value);
            $owners[$path] = $manager;
        }
        $new = $this->asList($new);
        if ($new == $live) {
            return $live;
        }
        if ($ref->kind === 'Deployment') {
            $new['spec']['replicas'] ??= 1;
        }
        $new['metadata']['uid'] ??= (string) Str::uuid();
        $new['metadata']['creationTimestamp'] ??= now()->toIso8601ZuluString();
        // As in a real cluster, a change of what is wanted is a new generation.
        if (($new['spec'] ?? null) != ($live['spec'] ?? null)) {
            $new['metadata']['generation'] = ($live['metadata']['generation'] ?? 0) + 1;
        }
        if ($dry) {
            return $new;
        }
        $this->managers[$key] = $owners;

        return $this->store($key, $new);
    }

    /** Stores an object with everything, also its status. */
    public function store(string $key, array $object): array
    {
        $object['metadata']['resourceVersion'] = (string) ++$this->version;
        $this->objects[$key] = $object;
        $this->changes[] = ['uid' => $object['metadata']['uid'], 'key' => $key];

        return $object;
    }

    /** @param callable(array): array $change */
    public function change(ObjectRef $ref, callable $change): array
    {
        return $this->store($this->key($ref), $change($this->get($ref)));
    }

    public function remove(ObjectRef $ref, bool $orphan = false): void
    {
        $object = $this->get($ref);
        $uid = $object['metadata']['uid'];
        unset($this->objects[$this->key($ref)], $this->managers[$this->key($ref)]);
        $this->changes[] = ['uid' => $uid, 'key' => null];
        foreach ($this->objects as $key => $other) {
            $owned = collect($other['metadata']['ownerReferences'] ?? [])->contains('uid', $uid);
            if (($owned && ! $orphan) || ($ref->kind === 'Namespace' && ($other['metadata']['namespace'] ?? null) === $ref->name)) {
                isset($this->objects[$key]) && $this->remove(ObjectRef::of($other));
            }
        }
    }

    /** A running pod with a container, and what the container wrote. */
    public function pod(string $namespace, string $name, array $lines = [], array $metadata = [], string $container = 'main', array $spec = []): array
    {
        $this->put([
            'apiVersion' => 'v1', 'kind' => 'Pod', 'metadata' => ['name' => $name, 'namespace' => $namespace] + $metadata,
            'spec' => $spec + ['nodeName' => 'node-1', 'containers' => [['name' => $container, 'image' => 'busybox']]],
        ]);
        $pod = $this->change(new ObjectRef('v1', 'Pod', $name, $namespace), fn (array $pod): array => $pod + ['status' => [
            'phase' => 'Running', 'conditions' => [['type' => 'Ready', 'status' => 'True']],
            'containerStatuses' => [['name' => $container, 'ready' => true, 'restartCount' => 0, 'image' => 'busybox', 'state' => ['running' => ['startedAt' => now()->toIso8601ZuluString()]]]],
        ]]);
        $this->lines[$pod['metadata']['uid'].'/'.$container] = $lines;

        return $pod;
    }

    /** Lists where the API server knows each item by its name. */
    private function byName(array $value): array
    {
        foreach ($value as $key => $item) {
            if (in_array($key, ['containers', 'env'], true) && is_array($item) && $item !== [] && array_is_list($item) && array_all($item, fn (mixed $one): bool => isset($one['name']))) {
                $item = array_combine(array_map(fn (array $one): string => '[name="'.$one['name'].'"]', $item), $item);
            }
            $value[$key] = is_array($item) ? $this->byName($item) : $item;
        }

        return $value;
    }

    private function asList(array $value): array
    {
        foreach ($value as $key => $item) {
            $item = is_array($item) ? $this->asList($item) : $item;
            $isNamed = in_array($key, ['containers', 'env'], true) && is_array($item) && array_all(array_keys($item), fn (int|string $name): bool => str_starts_with((string) $name, '[name='));
            $value[$key] = $isNamed ? array_values(array_filter($item)) : $item;
        }

        return $value;
    }

    /** @return array<string, mixed> Values by path. A list is one value. */
    private function flatten(array $value, array $path = []): array
    {
        $flat = [];
        foreach ($value as $key => $item) {
            $place = [...$path, $key];
            if ($path === [] && in_array($key, ['apiVersion', 'kind', 'status'], true)) {
                continue;
            }
            if ($path === ['metadata'] && in_array($key, ['name', 'namespace', 'uid', 'resourceVersion', 'creationTimestamp', 'managedFields', 'generation'], true)) {
                if (in_array($key, ['name', 'namespace'], true)) {
                    $flat[implode("\0", $place)] = $item;
                }

                continue;
            }
            $flat += is_array($item) && ! array_is_list($item) ? $this->flatten($item, $place) : [implode("\0", $place) => $item];
        }

        return $flat;
    }
}
