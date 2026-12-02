<?php

namespace App\Jobs\Kubernetes;

use App\Actions\Kubernetes\ActOnObject;
use App\Actions\Kubernetes\ReconcileKubernetesInventory;
use App\Models\KubernetesObject;
use App\Models\KubernetesOperation;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\Action;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;
use Throwable;

/** Moves the pods from a server, as their disruption budgets allow. One run is one try with each pod, then it queues itself again. */
class DrainKubernetesNodeJob implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    private const int SECONDS_BETWEEN = 5;

    private const int MOST_MINUTES = 60;

    public int $tries = 1;

    public int $timeout = 600;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public KubernetesOperation $operation)
    {
        $this->onQueue('high');
    }

    public function handle(KubernetesGateway $gateway): void
    {
        $operation = $this->operation->refresh();
        if (! $operation->isRunning()) {
            return;
        }
        $cluster = $operation->cluster;
        $node = $cluster->objects()->where('uid', $operation->object_uid)->first();
        if ($node === null) {
            $this->end('finished', 'The server is no longer in the cluster.');

            return;
        }
        $refusal = $this->refusal($node);
        if ($refusal !== null) {
            $this->end('failed', $refusal);

            return;
        }
        if ($operation->created_at->diffInMinutes(now()) >= self::MOST_MINUTES) {
            $this->end('failed', 'It is not done after an hour. '.$operation->message);

            return;
        }
        try {
            ReconcileKubernetesInventory::run($cluster);
            // An old list could miss a pod that is still there.
            if ($cluster->resources()->where(['api_version' => 'v1', 'plural' => 'pods'])->first()?->staleness() !== null) {
                throw new KubernetesException(ErrorCode::Unreachable, 'The list of pods is not up to date.');
            }
            $pods = $this->pods($node);
            $alone = $pods->whereNull('owner');
            if ($alone->isNotEmpty() && ! ($operation->options['force'] ?? false)) {
                $this->end('failed', 'Nothing starts these pods again elsewhere: '.$alone->map(fn (KubernetesObject $pod): string => "$pod->namespace/$pod->name")->implode(', '));

                return;
            }
            if ($pods->isEmpty()) {
                $this->end('finished', 'The server has no more pods to move.');

                return;
            }
            $message = $this->evict($gateway, $node, $pods) ?? $pods->count().' pods still have to move.';
        } catch (KubernetesException $exception) {
            $message = $exception->getMessage();
        }
        KubernetesOperation::query()->whereKey($operation->id)->where('status', 'running')->update(['message' => $message]);
        self::dispatch($operation)->delay(self::SECONDS_BETWEEN);
    }

    public function failed(?Throwable $exception): void
    {
        $this->end('failed', 'Coolify could not go on with this. Try it again.');
    }

    /** @return Collection<int, KubernetesObject> Not what runs on every server, what the server itself runs, or what already ended. */
    private function pods(KubernetesObject $node): Collection
    {
        return $node->cluster->objects()->pods()->where('status->node', $node->name)->orderBy('namespace')->orderBy('name')->get()
            ->reject(fn (KubernetesObject $pod): bool => in_array($pod->owner['kind'] ?? null, ['DaemonSet', 'Node'], true)
                || in_array($pod->status['phase'] ?? null, ['Succeeded', 'Failed'], true))->values();
    }

    /** Why this may not go on. Each time it is asked again. */
    private function refusal(KubernetesObject $node): ?string
    {
        $user = $this->operation->user()->first();

        return match (true) {
            ! kubernetesEnabled() => 'Kubernetes is switched off.',
            $user === null => 'Who started this is no longer here.',
            default => app(KubernetesAccess::class)->refusal($user, (int) $this->operation->team_id, $node, ActOnObject::ability('drain'))?->message(),
        };
    }

    /** Tries each pod, and says why the first that cannot move now does not. */
    private function evict(KubernetesGateway $gateway, KubernetesObject $node, Collection $pods): ?string
    {
        $blocked = null;
        foreach ($pods as $pod) {
            // A stop in the meantime, or a permission that was taken back, counts for the pods that are left.
            if (! $this->operation->refresh()->isRunning() || $this->refusal($node) !== null) {
                break;
            }
            try {
                $gateway->act($pod->cluster, $pod->ref(), $pod->uid, Action::evict());
            } catch (KubernetesException $exception) {
                if (! in_array($exception->reason, [ErrorCode::NotFound, ErrorCode::Conflict], true)) {
                    $blocked ??= "$pod->namespace/$pod->name: ".$exception->getMessage();
                }
            }
        }

        return $blocked;
    }

    private function end(string $status, string $message): void
    {
        if ($this->operation->finish($status, $message)) {
            ActOnObject::audit($this->operation, $status === 'failed' ? 'warning' : 'info');
            ReconcileKubernetesInventoryJob::dispatch($this->operation->cluster);
        }
    }
}
