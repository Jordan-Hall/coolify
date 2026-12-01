<?php

namespace App\Livewire\KubernetesCluster\Concerns;

use App\Actions\Kubernetes\ActOnObject;
use App\Actions\Kubernetes\ReadObjectLogs;
use App\Models\KubernetesObject;
use App\Services\Kubernetes\Access\Ability;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\TerminalTarget;
use Livewire\Attributes\Locked;

/** For pages that open the containers of an object: its terminal and its files. */
trait OpensContainers
{
    use FindsCluster;

    /** How long a debug container may take to start: its image can be on its way. */
    public const int DEBUG_SECONDS = 180;

    #[Locked]
    public string $uid;

    /** The debug container that is starting. */
    #[Locked]
    public ?string $debug = null;

    #[Locked]
    public int $debugUntil = 0;

    protected function clusterAbility(): string
    {
        return 'see';
    }

    protected function object(): KubernetesObject
    {
        return $this->visibleObjects()->where('uid', $this->uid)->firstOr(fn () => abort(404));
    }

    protected function allowed(): bool
    {
        return $this->access()->allows(auth()->user(), currentTeam()->id, $this->object(), Ability::Terminal);
    }

    /** Is it a part of the page of something else? */
    protected function isEmbedded(): bool
    {
        return false;
    }

    protected function canDebug(): bool
    {
        return $this->access()->allows(auth()->user(), currentTeam()->id, $this->object(), Ability::Operate);
    }

    /** @return list<array{value: string, label: string}> The containers that ran when Coolify looked last. */
    protected function options(): array
    {
        if (! $this->allowed()) {
            return [];
        }

        return ReadObjectLogs::pods($this->object())->flatMap(fn (KubernetesObject $pod): array => array_map(
            fn (array $container): array => ['value' => TerminalTarget::identifier($pod, $container['name']), 'label' => "$pod->name · {$container['name']}"],
            array_filter($pod->status['containers'] ?? [], fn (array $container): bool => ($container['state'] ?? null) === 'running'),
        ))->values()->all();
    }

    /** Adds a container with tools next to the one that was chosen. */
    protected function addDebug(string $identifier): void
    {
        if (! in_array($identifier, array_column($this->options(), 'value'), true)) {
            $this->dispatch('error', 'Choose a container that runs.');

            return;
        }
        [$uid, $container] = explode(':', $identifier, 2);
        try {
            $pod = $this->visibleObjects()->pods()->where('uid', $uid)->firstOr(fn () => abort(404));
            $operation = ActOnObject::run(auth()->user(), currentTeam()->id, $pod, 'debug', ['target' => $container]);
        } catch (KubernetesException $exception) {
            $this->dispatch('error', $exception->getMessage());

            return;
        }
        if ($operation->status === 'failed') {
            $this->dispatch('error', (string) $operation->message);

            return;
        }
        $this->debug = TerminalTarget::identifier($pod, $operation->options['name']);
        $this->debugUntil = now()->addSeconds(self::DEBUG_SECONDS)->getTimestamp();
    }

    /** Does the debug container run? It is given up after its time. */
    protected function debugRuns(): bool
    {
        if ($this->debug === null) {
            return false;
        }
        try {
            TerminalTarget::find(auth()->user(), currentTeam()->id, $this->cluster->uuid, $this->debug)->requireRunning();
        } catch (KubernetesException $exception) {
            // A name that the cluster does not yet show, or an image that is still on its way.
            if ($exception->reason !== ErrorCode::Refused || now()->getTimestamp() >= $this->debugUntil) {
                $this->debug = null;
                $this->dispatch('error', "The debug container did not start: {$exception->getMessage()}");
            }

            return false;
        }

        return true;
    }
}
