<?php

namespace App\Actions\Kubernetes;

use App\Models\KubernetesObject;
use App\Models\KubernetesWorkload;
use App\Models\User;
use App\Services\Kubernetes\Access\Ability;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\Access\NamespaceIdentity;
use App\Services\Kubernetes\Data\Container;
use App\Services\Kubernetes\Data\ObjectLogs;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;

/** The only way for a person to read logs: from a page, the API and MCP. Logs can contain secrets: they are neither logged nor kept. */
final class ReadObjectLogs
{
    public const int MOST_LINES = 50000;

    /** Of all pods together. What PHP keeps of it is several times larger. */
    public const int MOST_BYTES = 10 * 1024 * 1024;

    public const int READS_PER_MINUTE = 240;

    /** Of a workload with more pods, the newest are read. */
    public const int MOST_PODS = 10;

    /** As the cluster writes the time of a line. */
    private const string TIME = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,9})?Z$/D';

    /** @return Collection<int, KubernetesObject> The pods that are the object, or run for it. */
    public static function pods(KubernetesObject $object): Collection
    {
        $pods = KubernetesObject::query()->where('kubernetes_cluster_id', $object->kubernetes_cluster_id)->pods();

        // A pod has its own logs, also when it belongs to something. The namespace is what was allowed, so nothing outside it is read.
        return ($object->api_version === 'v1' && $object->kind === 'Pod'
            ? $pods->where('uid', $object->uid)
            : $pods->where('namespace', $object->namespace)->where(fn ($query) => $query->where('root_uid', $object->uid)->orWhere('owner_uid', $object->uid)))
            ->orderByDesc('created_at')->orderBy('name')->limit(self::MOST_PODS)->get();
    }

    /**
     * @param  Collection<int, KubernetesObject>  $pods
     * @return list<string> What can be read, the first of which is the one that people mean.
     */
    public static function containers(Collection $pods): array
    {
        return $pods->flatMap(fn (KubernetesObject $pod) => $pod->status['containers'] ?? [])
            ->sortBy(fn (array $container): int => (int) array_search($container['type'] ?? 'main', ['main', 'sidecar', 'init', 'debug'], true))
            ->pluck('name')->unique()->values()->all();
    }

    /**
     * @param  array<string, string>  $after  Per pod, the time of the last line that is known.
     *
     * @throws KubernetesException
     */
    public static function run(User $user, int $teamId, KubernetesObject $object, ?string $container = null, int $lines = 100, array $after = [], bool $previous = false): ObjectLogs
    {
        $refusal = app(KubernetesAccess::class)->refusal($user, $teamId, $object, Ability::Logs);
        if ($refusal !== null) {
            throw new KubernetesException($refusal->status() === 404 ? ErrorCode::NotFound : ErrorCode::Forbidden, $refusal->message());
        }

        return self::read($user, $teamId, $object, $container, $lines, $after, $previous);
    }

    /**
     * Logs of an application. Who sees the application reads them, also without access to the rest of the cluster.
     *
     * @param  array<string, string>  $after
     *
     * @throws KubernetesException
     */
    public static function forWorkload(User $user, KubernetesWorkload $workload, ?string $container = null, int $lines = 100, array $after = [], bool $previous = false): ObjectLogs
    {
        Gate::forUser($user)->authorize('view', $workload);
        $object = self::workloadObject($workload) ?? throw new KubernetesException(ErrorCode::NotFound, 'There is no pod to read logs from.');

        return self::read($user, $workload->team_id, $object, $container, $lines, $after, $previous);
    }

    /** What runs the pods of a workload, when it is truly the application and its team may still be there. */
    public static function workloadObject(KubernetesWorkload $workload): ?KubernetesObject
    {
        $namespace = kubernetesEnabled() ? app(KubernetesAccess::class)->deployable($workload->team_id, $workload->cluster, $workload->namespace) : null;
        if ($namespace === null || $namespace->uid !== $workload->namespace_uid) {
            return null;
        }

        return $workload->object();
    }

    /**
     * Only for who has checked that the user may read them, which is run() and forWorkload().
     *
     * @param  array<string, string>  $after
     *
     * @throws KubernetesException
     */
    public static function read(User $user, int $teamId, KubernetesObject $object, ?string $container, int $lines, array $after, bool $previous): ObjectLogs
    {
        $key = "kubernetes-logs:{$user->id}";
        if (RateLimiter::tooManyAttempts($key, self::READS_PER_MINUTE)) {
            throw new KubernetesException(ErrorCode::Busy, 'Too many reads of logs. Wait a minute.');
        }
        RateLimiter::hit($key);
        $pods = $object->trashed() || $object->namespace === null ? collect() : self::pods($object);
        $names = self::containers($pods);
        $container = blank($container) ? ($names[0] ?? null) : $container;
        if ($container === null) {
            throw new KubernetesException(ErrorCode::NotFound, 'There is no pod to read logs from.');
        }
        if (! in_array($container, $names, true)) {
            throw new KubernetesException(ErrorCode::Invalid, 'There is no such container.');
        }
        $lines = $lines < 1 ? self::MOST_LINES : min($lines, self::MOST_LINES);
        $pods = $pods->filter(fn (KubernetesObject $pod): bool => in_array($container, array_column($pod->status['containers'] ?? [], 'name'), true));
        // Each pod has its part, so no pod hides the others.
        [$mostLines, $mostBytes] = [intdiv(self::MOST_LINES, max(1, $pods->count())), intdiv(self::MOST_BYTES, max(1, $pods->count()))];
        if ($object->cluster->team_id !== $teamId && $pods->isNotEmpty()) {
            NamespaceIdentity::require($object->cluster, $object->namespace);
        }
        $rows = $errors = [];
        $truncated = false;
        foreach ($pods as $pod) {
            $since = $after[$pod->name] ?? null;
            $since = is_string($since) && preg_match(self::TIME, $since) ? $since : null;
            try {
                $page = app(KubernetesGateway::class)->logs($object->cluster, new Container($pod->namespace, $pod->name, $pod->uid, $container, $teamId), $since === null ? min($lines, $mostLines) : $mostLines, $since, $previous);
            } catch (KubernetesException $exception) {
                $errors[$pod->name] = $exception->getMessage();

                continue;
            }
            [$kept, $size] = [[], 0];
            foreach (array_reverse($page->lines) as $line) {
                $size += strlen($line->text);
                // One long line is better than nothing.
                if ($kept !== [] && $size > $mostBytes) {
                    $truncated = true;
                    break;
                }
                $kept[] = ['pod' => $pod->name, 'line' => $line];
            }
            $truncated = $truncated || $page->truncated;
            array_push($rows, ...array_reverse($kept));
        }
        // PHP keeps the order of lines with the same time.
        usort($rows, fn (array $a, array $b): int => self::comparable($a['line']->time) <=> self::comparable($b['line']->time));

        return new ObjectLogs($rows, $truncated, $errors);
    }

    /** The cluster leaves out the zeros at the end of a time, so as text 01.5Z comes after 01.51Z. */
    private static function comparable(string $time): string
    {
        [$second, $fraction] = [substr($time, 0, 19), substr($time, 20, -1)];

        return $second.str_pad($fraction, 9, '0');
    }
}
