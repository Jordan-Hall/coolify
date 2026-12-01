<?php

namespace App\Services\Kubernetes;

use App\Models\KubernetesObject;
use App\Models\User;
use App\Services\Kubernetes\Access\Ability;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\Data\Container;

/** A container in which a person may run commands. Every terminal and every file request starts here. */
final readonly class TerminalTarget
{
    private function __construct(public KubernetesObject $pod, public Container $container) {}

    public static function identifier(KubernetesObject $pod, string $container): string
    {
        return "$pod->uid:$container";
    }

    /**
     * @param  string  $identifier  As identifier() gives it.
     *
     * @throws KubernetesException When it does not exist for the user, or is not allowed.
     */
    public static function find(User $user, int $teamId, string $cluster, string $identifier): self
    {
        $access = app(KubernetesAccess::class);
        $found = kubernetesEnabled() && preg_match('/^([A-Za-z0-9-]{1,64}):([a-z0-9]([-a-z0-9]{0,61}[a-z0-9])?)$/D', $identifier, $parts)
            ? $access->clusters($teamId)->where('uuid', $cluster)->first() : null;
        $pod = $found === null ? null
            : $access->scope(KubernetesObject::query(), $teamId, $found)->where(['api_version' => 'v1', 'kind' => 'Pod', 'uid' => $parts[1]])->first();
        if ($pod === null) {
            throw new KubernetesException(ErrorCode::NotFound, 'Not found.');
        }
        $refusal = $access->refusal($user, $teamId, $pod, Ability::Terminal);
        if ($refusal !== null) {
            throw new KubernetesException($refusal->status() === 404 ? ErrorCode::NotFound : ErrorCode::Forbidden, $refusal->message());
        }

        return new self($pod, new Container($pod->namespace, $pod->name, $pod->uid, $parts[2]));
    }

    /**
     * Asks the cluster, because what Coolify saw last can be old.
     *
     * @throws KubernetesException Why no command can run in it.
     */
    public function requireRunning(): void
    {
        $state = self::state(app(KubernetesGateway::class)->read($this->pod->cluster, $this->pod->ref()), $this->container);
        if (! array_key_exists('running', $state)) {
            throw new KubernetesException(ErrorCode::Refused, $state['waiting']['message'] ?? 'The container is not running.');
        }
    }

    /** Is there a shell in it? */
    public function hasShell(): bool
    {
        return app(KubernetesGateway::class)->run($this->pod->cluster, $this->container, ['sh', '-c', 'exit 0'])->successful();
    }

    /** @return array{running?: array, waiting?: array, terminated?: array} */
    private static function state(array $live, Container $container): array
    {
        if (($live['metadata']['uid'] ?? null) !== $container->uid) {
            throw new KubernetesException(ErrorCode::Conflict, 'The pod changed since it was shown.');
        }

        return collect(['containerStatuses', 'initContainerStatuses', 'ephemeralContainerStatuses'])
            ->flatMap(fn (string $list): array => $live['status'][$list] ?? [])
            ->firstWhere('name', $container->container)['state'] ?? [];
    }
}
