<?php

namespace App\Services\Kubernetes;

use App\Models\KubernetesCluster;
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
use App\Services\Kubernetes\Data\Receipt;
use App\Services\Kubernetes\Data\Snapshot;
use App\Services\Kubernetes\Data\Usage;
use App\Services\Kubernetes\Helm\Release;
use App\Services\Kubernetes\Helm\ReleaseRef;
use App\Services\Kubernetes\Helm\UpgradedRelease;

/**
 * Everything that Coolify does with a cluster. It executes: who may do it is decided before.
 *
 * Every function throws a KubernetesException when the cluster, its credential or the request does not allow it.
 */
interface KubernetesGateway
{
    /** Looks at a cluster that is not saved. Nothing stays. */
    public function probe(Credential $credential): Discovery;

    /** Starts to watch a cluster, or watches it with another credential. */
    public function connect(KubernetesCluster $cluster): void;

    public function disconnect(KubernetesCluster $cluster): void;

    public function health(KubernetesCluster $cluster): Health;

    public function discover(KubernetesCluster $cluster): Discovery;

    /** The changes since a place of an earlier snapshot, or everything. */
    public function snapshot(KubernetesCluster $cluster, string $epoch = '', int $cursor = 0, ?int $limit = null): Snapshot;

    /**
     * What the credential may do, in the order of the checks.
     *
     * @param  list<array{verb: string, group?: string, resource: string, subresource?: string, namespace?: string, name?: string}>  $checks
     * @return list<bool>
     */
    public function access(KubernetesCluster $cluster, array $checks): array;

    /** One object as it is now. The values of a Secret or ConfigMap come only when they are asked for. */
    public function read(KubernetesCluster $cluster, ObjectRef $object, bool $contents = false): array;

    /** One object to edit. The values of a Secret are "(hidden)", unless they are asked for. */
    public function manifest(KubernetesCluster $cluster, ObjectRef $object, bool $contents = false): Manifest;

    /**
     * Puts an edited object in the place of the one that was seen, or only checks it. It keeps the owners, the state and
     * every value that is still "(hidden)". An object that changed since then is a conflict.
     */
    public function replace(KubernetesCluster $cluster, ObjectRef $object, string $uid, string $resourceVersion, Manifest $manifest, bool $dry = false): Edited;

    /** A release of Helm as it is now, or as it was in one of its revisions. */
    public function release(KubernetesCluster $cluster, ReleaseRef $release, ?int $revision = null): Release;

    /**
     * Gives a release new values.
     *
     * @param  int  $revision  As the person saw it. A release that moved on is refused.
     * @param  ?string  $chart  The package of the same chart, when the release does not hold all of it.
     * @param  bool  $wide  Also what is not in the namespace of the release.
     */
    public function upgradeRelease(KubernetesCluster $cluster, ReleaseRef $release, int $revision, string $values, ?string $chart = null, bool $force = false, bool $wide = false, bool $dry = false): UpgradedRelease;

    /** Goes back to a revision. @return int The new revision. */
    public function rollbackRelease(KubernetesCluster $cluster, ReleaseRef $release, int $revision, int $to, bool $force = false, bool $wide = false): int;

    /**
     * What apply would do. The cluster checks every manifest.
     *
     * @param  list<array>  $manifests
     * @return list<Applied>
     */
    public function dryRun(KubernetesCluster $cluster, array $manifests, bool $force = false): array;

    /**
     * Applies the manifests in order and stops at the first failure.
     *
     * @param  list<array>  $manifests
     * @return list<Applied>
     */
    public function apply(KubernetesCluster $cluster, array $manifests, bool $force = false): array;

    /** Does something with the object that the person saw: the uid must still be the same. */
    public function act(KubernetesCluster $cluster, ObjectRef $object, string $uid, Action $action, ?string $resourceVersion = null): Receipt;

    public function usage(KubernetesCluster $cluster): Usage;

    public function logs(KubernetesCluster $cluster, Container $container, ?int $tail = null, ?string $after = null, bool $previous = false): LogPage;

    /** @return iterable<LogLine> New lines as they come, until the container or the time for it ends. */
    public function follow(KubernetesCluster $cluster, Container $container, ?int $tail = null, ?string $after = null): iterable;

    /**
     * A one-time permission for a terminal, which the terminal server opens.
     *
     * @param  list<string>  $command
     */
    public function openExec(KubernetesCluster $cluster, Container $container, array $command): string;

    /**
     * Runs a command and waits for it, at most 60 seconds. The input is at most 1 MiB and the output 4 MiB.
     *
     * @param  int|null  $seconds  More time, up to 10 hours. Then a command that writes more goes on, and the rest is dropped.
     * @param  list<string>  $command
     */
    public function run(KubernetesCluster $cluster, Container $container, array $command, string $input = '', ?int $seconds = null): CommandResult;

    /**
     * What a command writes, as it comes. It starts at once: a command that fails before it writes anything is refused here.
     * A failure after that is thrown while it is read, so a part never looks like all of it.
     *
     * @param  list<string>  $command
     * @return iterable<string>
     */
    public function copyOut(KubernetesCluster $cluster, Container $container, array $command): iterable;

    /**
     * Gives a command a file as its input, which is at most 1 GiB.
     *
     * A container runtime closes the input of a command that has no output open any more, so the command must write
     * something at its end, such as how much it read.
     *
     * @param  list<string>  $command
     * @param  resource  $input
     */
    public function copyIn(KubernetesCluster $cluster, Container $container, array $command, mixed $input): CommandResult;
}
