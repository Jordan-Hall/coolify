<?php

namespace Tests\Support\Kubernetes;

use App\Models\KubernetesCluster;
use App\Services\Kubernetes\Action;
use App\Services\Kubernetes\Data\ApiResource;
use App\Services\Kubernetes\Data\Applied;
use App\Services\Kubernetes\Data\CommandResult;
use App\Services\Kubernetes\Data\Container;
use App\Services\Kubernetes\Data\Credential;
use App\Services\Kubernetes\Data\Discovery;
use App\Services\Kubernetes\Data\Edited;
use App\Services\Kubernetes\Data\Health;
use App\Services\Kubernetes\Data\LogLine;
use App\Services\Kubernetes\Data\LogPage;
use App\Services\Kubernetes\Data\Manifest;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\Data\ObservedObject;
use App\Services\Kubernetes\Data\Outcome;
use App\Services\Kubernetes\Data\Receipt;
use App\Services\Kubernetes\Data\ResourceSync;
use App\Services\Kubernetes\Data\Snapshot;
use App\Services\Kubernetes\Data\SyncState;
use App\Services\Kubernetes\Data\Usage;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\Helm\Release;
use App\Services\Kubernetes\Helm\ReleaseRef;
use App\Services\Kubernetes\Helm\UpgradedRelease;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Symfony\Component\Yaml\Yaml;

class FakeKubernetesGateway implements KubernetesGateway
{
    /** @var array<string, FakeCluster> By endpoint. */
    private array $clusters = [];

    /** @var array<string, true> The connected clusters. */
    public array $connected = [];

    public bool $down = false;

    /** @var ?callable(list<string>, string): CommandResult What commands give, when they should not run here. */
    public mixed $answer = null;

    /** @var list<array> Everything that changed something, for tests that nothing else happened. */
    public array $sent = [];

    public function add(?FakeCluster $cluster = null): FakeCluster
    {
        $cluster ??= new FakeCluster;

        return $this->clusters[$cluster->endpoint] = $cluster;
    }

    public function probe(Credential $credential): Discovery
    {
        return $this->describe($this->reach($credential));
    }

    public function connect(KubernetesCluster $cluster): void
    {
        $this->answers();
        $this->connected[$cluster->uuid] = true;
    }

    public function disconnect(KubernetesCluster $cluster): void
    {
        $this->answers();
        unset($this->connected[$cluster->uuid]);
    }

    public function health(KubernetesCluster $cluster): Health
    {
        $this->answers();
        try {
            $this->cluster($cluster);

            return new Health(true, CarbonImmutable::now()->startOfSecond());
        } catch (KubernetesException $exception) {
            return new Health(false, null, $exception->reason, $exception->getMessage());
        }
    }

    public function discover(KubernetesCluster $cluster): Discovery
    {
        return $this->describe($this->cluster($cluster));
    }

    public function snapshot(KubernetesCluster $cluster, string $epoch = '', int $cursor = 0, ?int $limit = null): Snapshot
    {
        $health = $this->health($cluster);
        $fake = $this->clusters[$cluster->credential()->server];
        $full = $epoch !== $fake->epoch || $cursor > count($fake->changes);
        $from = $full ? 0 : $cursor;
        $changes = array_slice($fake->changes, $from, $limit);
        $objects = $deleted = [];
        foreach ($changes as ['uid' => $uid, 'key' => $key]) {
            $object = $key === null ? null : ($fake->objects[$key] ?? null);
            unset($objects[$uid], $deleted[$uid]);
            if ($object === null || $object['metadata']['uid'] !== $uid) {
                $deleted[$uid] = $uid;

                continue;
            }
            $resource = $fake->resource($object['apiVersion'], $object['kind']);
            if (! in_array($resource->plural, $fake->denied, true)) {
                $objects[$uid] = new ObservedObject($object['apiVersion'], $resource->plural, $this->withoutContents($object));
            }
        }
        $state = fn (ApiResource $r): SyncState => match (true) {
            in_array($r->plural, $fake->denied, true) => SyncState::Denied,
            $health->connected === true => SyncState::Live,
            default => SyncState::Stale,
        };

        return new Snapshot(
            $health, $fake->epoch, $from + count($changes), $full, $from + count($changes) < count($fake->changes),
            array_values($objects), $full ? [] : array_values($deleted),
            array_map(fn (ApiResource $r): ResourceSync => new ResourceSync($r->apiVersion(), $r->plural, $r->kind, $state($r), $health->seenAt), $fake->resources),
        );
    }

    public function access(KubernetesCluster $cluster, array $checks): array
    {
        $fake = $this->cluster($cluster);

        return array_map(fn (array $check): bool => ! in_array($check['resource'], $fake->denied, true), $checks);
    }

    public function read(KubernetesCluster $cluster, ObjectRef $object, bool $contents = false): array
    {
        $live = $this->cluster($cluster)->get($object);

        return $contents ? $live : $this->withoutContents($live);
    }

    /** @var array<string, list<Release>> The revisions of releases, by namespace/name. */
    public array $releases = [];

    /** What an upgrade gives: a closure from the values to the objects. */
    public ?Closure $chart = null;

    public ?KubernetesException $refuseRelease = null;

    public function release(KubernetesCluster $cluster, ReleaseRef $release, ?int $revision = null): Release
    {
        $this->cluster($cluster);
        $all = $this->releases["$release->namespace/$release->name"] ?? [];
        $found = $revision === null ? array_last($all) : array_find($all, fn (Release $one): bool => $one->revision === $revision);

        return $found ?? throw new KubernetesException(ErrorCode::NotFound, 'There is no such release.');
    }

    public function upgradeRelease(KubernetesCluster $cluster, ReleaseRef $release, int $revision, string $values, ?string $chart = null, bool $force = false, bool $wide = false, bool $dry = false): UpgradedRelease
    {
        $now = $this->unchangedRelease($cluster, $release, $revision);
        if (! $now->isComplete && $chart === null) {
            throw new KubernetesException(ErrorCode::Invalid, 'The release does not hold all of its chart.');
        }
        $given = Yaml::parse($values, Yaml::PARSE_OBJECT_FOR_MAP) ?? new \stdClass;
        $objects = ($this->chart)($given);
        if (! $dry) {
            $this->changeRelease($release, $now, $given, $objects);
            $this->sent[] = ['upgradeRelease', "$release->namespace/$release->name", $values, $chart, $force, $wide];
        }

        return new UpgradedRelease($revision + 1, $dry ? 'pending-upgrade' : 'deployed', $given, $objects);
    }

    public function rollbackRelease(KubernetesCluster $cluster, ReleaseRef $release, int $revision, int $to, bool $force = false, bool $wide = false): int
    {
        $now = $this->unchangedRelease($cluster, $release, $revision);
        $old = $this->release($cluster, $release, $to);
        $this->sent[] = ['rollbackRelease', "$release->namespace/$release->name", $to, $force, $wide];

        return $this->changeRelease($release, $now, $old->values, $old->objects);
    }

    private function unchangedRelease(KubernetesCluster $cluster, ReleaseRef $release, int $revision): Release
    {
        $now = $this->release($cluster, $release);
        if ($now->revision !== $revision) {
            throw new KubernetesException(ErrorCode::Conflict, 'The release changed since it was shown.');
        }

        return $now;
    }

    private function changeRelease(ReleaseRef $release, Release $now, \stdClass $values, array $objects): int
    {
        if ($this->refuseRelease !== null) {
            throw $this->refuseRelease;
        }
        $this->releases["$release->namespace/$release->name"][] = new Release($now->revision + 1, 'deployed', $now->chart, $now->version, $now->isComplete, $values, $now->defaults, $now->schema, $objects, $now->serverSide, $now->history);

        return $now->revision + 1;
    }

    /** Why the cluster takes no edit, though its check said yes. */
    public ?KubernetesException $refuseReplace = null;

    public function manifest(KubernetesCluster $cluster, ObjectRef $object, bool $contents = false): Manifest
    {
        $live = $this->cluster($cluster)->get($object);

        return $this->asManifest($contents ? $live : $this->forEditor($live));
    }

    public function replace(KubernetesCluster $cluster, ObjectRef $object, string $uid, string $resourceVersion, Manifest $manifest, bool $dry = false): Edited
    {
        $fake = $this->cluster($cluster);
        if ($uid === '' || $resourceVersion === '' || (array) $manifest->ref() != (array) $object) {
            throw new KubernetesException(ErrorCode::Invalid, 'An edit cannot change the kind, the name or the namespace of an object.');
        }
        $before = $fake->get($object);
        if ($before['metadata']['uid'] !== $uid || $before['metadata']['resourceVersion'] !== $resourceVersion) {
            throw new KubernetesException(ErrorCode::Conflict, 'The object changed since it was shown.');
        }
        if (! $dry && $this->refuseReplace !== null) {
            throw $this->refuseReplace;
        }
        if (! $dry) {
            $this->sent[] = ['replace', $cluster->uuid, $object, $manifest];
        }
        $new = $manifest->array();
        foreach (['uid', 'resourceVersion', 'generation', 'creationTimestamp', 'ownerReferences', 'finalizers', 'namespace'] as $field) {
            unset($new['metadata'][$field]);
            isset($before['metadata'][$field]) && $new['metadata'][$field] = $before['metadata'][$field];
        }
        if (($new['metadata']['annotations'] ?? []) === []) {
            unset($new['metadata']['annotations']);
        }
        unset($new['status']);
        isset($before['status']) && $new['status'] = $before['status'];
        if ($object->kind === 'Secret') {
            foreach ($new['data'] ?? [] as $key => $value) {
                $new['data'][$key] = $value === '(hidden)' ? $before['data'][$key] ?? throw new KubernetesException(ErrorCode::Invalid, "The value of $key is not known. Write it.") : $value;
            }
        }
        $outcome = $before == $new ? Outcome::Unchanged : Outcome::Changed;
        $after = $dry || $outcome === Outcome::Unchanged ? $new : $fake->store($fake->key($object), $new);
        if ($object->kind === 'Secret') {
            foreach ($after['data'] ?? [] as $key => $value) {
                $after['data'][$key] = ($before['data'][$key] ?? null) === $value ? '(hidden)' : '(hidden, new)';
            }
        }

        return new Edited($outcome, $this->asManifest($this->forEditor($before)), $this->asManifest($after));
    }

    private function forEditor(array $object): array
    {
        unset($object['metadata']['managedFields'], $object['metadata']['annotations']['kubectl.kubernetes.io/last-applied-configuration']);
        if ($object['kind'] === 'Secret' && isset($object['data'])) {
            $object['data'] = array_map(fn (): string => '(hidden)', $object['data']);
        }

        return $object;
    }

    private function asManifest(array $object): Manifest
    {
        return Manifest::fromJson(json_encode($object));
    }

    public function dryRun(KubernetesCluster $cluster, array $manifests, bool $force = false): array
    {
        return $this->write($cluster, $manifests, $force, true);
    }

    public function apply(KubernetesCluster $cluster, array $manifests, bool $force = false): array
    {
        $this->sent[] = ['apply', $cluster->uuid, $manifests];

        return $this->write($cluster, $manifests, $force, false);
    }

    /** @return list<Applied> */
    private function write(KubernetesCluster $cluster, array $manifests, bool $force, bool $dry): array
    {
        $fake = $this->cluster($cluster);
        $results = [];
        $failed = false;
        foreach ($manifests as $manifest) {
            $ref = ObjectRef::of($manifest);
            if ($failed) {
                $results[] = new Applied($ref, Outcome::Skipped);

                continue;
            }
            try {
                $before = $fake->objects[$fake->key($ref)] ?? null;
                $after = $fake->merge($manifest, 'coolify', $force, $dry);
                $outcome = match (true) {
                    $before === null => Outcome::Created,
                    $before == $after => Outcome::Unchanged,
                    default => Outcome::Changed,
                };
                $results[] = new Applied($ref, $outcome, $before['metadata']['uid'] ?? ($dry ? null : $after['metadata']['uid']), $dry ? null : $after['metadata']['resourceVersion'], before: $dry ? $before : null, after: $dry ? $after : null);
            } catch (KubernetesException $exception) {
                $created = collect($manifests)->contains(fn (array $m): bool => $m['kind'] === 'Namespace' && $m['metadata']['name'] === $ref->namespace);
                if ($dry && $created && $exception->reason === ErrorCode::NotFound) {
                    $results[] = new Applied($ref, Outcome::Unchecked);

                    continue;
                }
                // A dry run shows everything that is wrong.
                $failed = ! $dry;
                $results[] = new Applied($ref, Outcome::Failed, code: $exception->reason, error: $exception->getMessage(), conflicts: $exception->conflicts);
            }
        }

        return $results;
    }

    /** Given an object, the reason why nobody may act on it, or null. */
    public ?Closure $refuseAct = null;

    public function act(KubernetesCluster $cluster, ObjectRef $object, string $uid, Action $action, ?string $resourceVersion = null): Receipt
    {
        $refused = $this->refuseAct === null ? null : ($this->refuseAct)($object);
        $refused === null || throw $refused;
        $fake = $this->cluster($cluster);
        $resource = $fake->resource($object->apiVersion, $object->kind);
        $set = fn (string $path, mixed $value): callable => function (array $live) use ($path, $value): array {
            data_set($live, $path, $value);

            return $live;
        };
        $rollout = in_array($object->kind, ['Deployment', 'StatefulSet', 'DaemonSet'], true);
        $change = match (true) {
            $action->type === 'restart' && $rollout => function (array $live): array {
                $live['spec']['template']['metadata']['annotations']['kubectl.kubernetes.io/restartedAt'] = now()->toIso8601ZuluString();

                return $live;
            },
            $action->type === 'scale' && in_array('scale', $resource->subresources, true) => $set('spec.replicas', $action->options['replicas'] ?? 0),
            in_array($action->type, ['pause', 'resume'], true) && $object->kind === 'Deployment' => $set('spec.paused', $action->type === 'pause'),
            in_array($action->type, ['pause', 'resume'], true) && in_array($object->kind, ['CronJob', 'Job'], true) => $set('spec.suspend', $action->type === 'pause'),
            in_array($action->type, ['cordon', 'uncordon'], true) && $object->kind === 'Node' => $set('spec.unschedulable', $action->type === 'cordon'),
            $action->type === 'label' => function (array $live) use ($action): array {
                $labels = [...$live['metadata']['labels'] ?? [], ...(array) $action->options['labels']];
                $live['metadata']['labels'] = array_filter($labels, fn (?string $value): bool => $value !== null);

                return $live;
            },
            $action->type === 'debug' && $object->kind === 'Pod' => function (array $live) use ($fake, $action): array {
                ['name' => $name, 'image' => $image, 'target' => $target] = $action->options;
                $live['spec']['ephemeralContainers'][] = ['name' => $name, 'image' => $image, 'targetContainerName' => $target];
                $live['status']['ephemeralContainerStatuses'][] = ['name' => $name, 'ready' => false, 'restartCount' => 0, 'image' => $image, 'state' => $fake->debugState];
                $fake->lines["{$live['metadata']['uid']}/$name"] = [];

                return $live;
            },
            $action->type === 'resize' && $object->kind === 'Pod' => function (array $live) use ($action): array {
                foreach ($live['spec']['containers'] as &$container) {
                    foreach ($container['name'] === $action->options['container'] ? ['requests', 'limits'] : [] as $kind) {
                        $container['resources'][$kind] = array_filter([...$container['resources'][$kind] ?? [], ...(array) $action->options[$kind]], fn (?string $amount): bool => $amount !== null);
                    }
                }

                return $live;
            },
            $action->type === 'evict' && $object->kind === 'Pod', $action->type === 'delete' => null,
            default => throw new KubernetesException(ErrorCode::Invalid, "A {$object->kind} cannot do this."),
        };
        if ($action->type === 'evict' && ($why = array_shift($fake->blockedEvictions)) !== null) {
            throw new KubernetesException(ErrorCode::Busy, $why);
        }
        $live = $fake->get($object);
        if ($live['metadata']['uid'] !== $uid || ($resourceVersion !== null && $live['metadata']['resourceVersion'] !== $resourceVersion)) {
            throw new KubernetesException(ErrorCode::Conflict, 'The object changed since it was shown.');
        }
        $this->sent[] = ['act', $cluster->uuid, $object, $action];
        if ($change === null) {
            $fake->remove($object, $action->options['orphan'] ?? false);

            return new Receipt($uid);
        }
        $new = $fake->change($object, $change);

        return new Receipt($uid, $action->type === 'scale' ? null : $new['metadata']['resourceVersion']);
    }

    public function usage(KubernetesCluster $cluster): Usage
    {
        $usage = $this->cluster($cluster)->usage;

        return new Usage($usage['nodes'] ?? null, $usage['pods'] ?? null);
    }

    public function logs(KubernetesCluster $cluster, Container $container, ?int $tail = null, ?string $after = null, bool $previous = false): LogPage
    {
        $lines = $this->lines($cluster, $container, $previous);
        if ($after !== null) {
            $lines = array_values(array_filter($lines, fn (LogLine $line): bool => $line->time > $after));
        }
        $this->sent[] = ['logs', $cluster->uuid, $container, $tail, $after, $previous];

        return new LogPage($tail === null ? $lines : array_slice($lines, -$tail), false);
    }

    public function follow(KubernetesCluster $cluster, Container $container, ?int $tail = null, ?string $after = null): iterable
    {
        return $this->logs($cluster, $container, $tail, $after)->lines;
    }

    public function openExec(KubernetesCluster $cluster, Container $container, array $command): string
    {
        if ($command === []) {
            throw new KubernetesException(ErrorCode::Invalid, 'The command is missing.');
        }
        $this->lines($cluster, $container);
        $this->sent[] = ['exec', $cluster->uuid, $container, $command];

        return Str::random(43);
    }

    public function run(KubernetesCluster $cluster, Container $container, array $command, string $input = '', ?int $seconds = null): CommandResult
    {
        if ($command === []) {
            throw new KubernetesException(ErrorCode::Invalid, 'The command is missing.');
        }
        $this->lines($cluster, $container);
        $this->sent[] = ['run', $cluster->uuid, $container, $command, $input, ...($seconds === null ? [] : [$seconds])];
        if ($this->answer) {
            return ($this->answer)($command, $input);
        }
        // The same programs as in a container, on this machine.
        try {
            $result = Process::timeout($seconds ?? 60)->input($input)->run($command);
        } catch (ProcessTimedOutException) {
            throw new KubernetesException(ErrorCode::Unreachable, 'The command took too long.');
        }

        return new CommandResult($result->exitCode(), $result->output(), $result->errorOutput(), false);
    }

    public function copyOut(KubernetesCluster $cluster, Container $container, array $command): iterable
    {
        $result = $this->run($cluster, $container, $command);
        if ($result->output === '' && ! $result->successful()) {
            throw new KubernetesException(ErrorCode::Refused, trim($result->error) ?: "The command ended with code {$result->exitCode}.");
        }

        return (function () use ($result): iterable {
            yield from $result->output === '' ? [] : str_split($result->output, 1000);
            if (! $result->successful()) {
                throw new KubernetesException(ErrorCode::Unreachable, 'The copy ended before its end.');
            }
        })();
    }

    public function copyIn(KubernetesCluster $cluster, Container $container, array $command, mixed $input): CommandResult
    {
        return $this->run($cluster, $container, $command, stream_get_contents($input));
    }

    /** @return list<LogLine> */
    private function lines(KubernetesCluster $cluster, Container $container, bool $previous = false): array
    {
        $fake = $this->cluster($cluster);
        $pod = $fake->get(new ObjectRef('v1', 'Pod', $container->pod, $container->namespace));
        if ($pod['metadata']['uid'] !== $container->uid) {
            throw new KubernetesException(ErrorCode::Conflict, 'The pod changed since it was shown.');
        }
        $lines = $fake->lines["{$container->uid}/{$container->container}"] ?? throw new KubernetesException(ErrorCode::Refused, "container {$container->container} is not valid for pod {$container->pod}");

        if ($previous) {
            $lines = $fake->previous["{$container->uid}/{$container->container}"] ?? throw new KubernetesException(ErrorCode::Refused, "previous terminated container {$container->container} not found");
        }

        return array_map(fn (string $text, int $i): LogLine => new LogLine(sprintf('2026-01-01T00:00:%02d.000000000Z', $i), $text), $lines, array_keys($lines));
    }

    private function answers(): void
    {
        if ($this->down) {
            throw new KubernetesException(ErrorCode::KubelinkDown, 'Kubelink, the connector to Kubernetes, does not answer.');
        }
    }

    private function cluster(KubernetesCluster $cluster): FakeCluster
    {
        $this->connect($cluster);

        return $this->reach($cluster->credential());
    }

    private function reach(Credential $credential): FakeCluster
    {
        $this->answers();
        $fake = $this->clusters[$credential->server] ?? null;
        if (! $fake?->online) {
            throw new KubernetesException(ErrorCode::Unreachable, 'The cluster does not answer.');
        }
        if ($credential->token !== $fake->token) {
            throw new KubernetesException(ErrorCode::BadCredential, 'The cluster does not accept the credential.');
        }

        return $fake;
    }

    private function describe(FakeCluster $fake): Discovery
    {
        return new Discovery($fake->kubernetes, 'linux/amd64', $fake->uid, $fake->resources, []);
    }

    private function withoutContents(array $object): array
    {
        if (in_array($object['kind'], ['Secret', 'ConfigMap'], true)) {
            unset($object['data'], $object['stringData'], $object['binaryData']);
        }

        return $object;
    }
}
