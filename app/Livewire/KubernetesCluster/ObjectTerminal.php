<?php

namespace App\Livewire\KubernetesCluster;

use App\Actions\Kubernetes\ActOnObject;
use App\Actions\Kubernetes\ReadObjectLogs;
use App\Livewire\KubernetesCluster\Concerns\FindsCluster;
use App\Livewire\Project\Shared\ExecuteContainerCommand;
use App\Livewire\Project\Shared\Terminal;
use App\Models\KubernetesObject;
use App\Services\Kubernetes\Access\Ability;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\TerminalTarget;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;

/** The terminal of a pod, or of the pods of a workload, on the page that applications have. */
class ObjectTerminal extends ExecuteContainerCommand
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

    public string $debugTarget = '';

    protected function clusterAbility(): string
    {
        return 'see';
    }

    public function mount(string $cluster_uuid = '', string $object_uid = ''): void
    {
        $this->findCluster($cluster_uuid);
        $this->uid = $object_uid;
        $this->type = 'kubernetes';
        $this->parameters = get_route_parameters();
        $this->containers = collect();
        $this->servers = collect();
        $this->resource = $this->object();
        $this->authorize('canAccessTerminal');
        abort_unless($this->allowed(), 403);
    }

    public function loadContainers(): void
    {
        if ($this->containersLoaded) {
            return;
        }
        $this->list();
        $this->containersLoaded = true;
        if ($this->containers->count() === 1) {
            $this->selected_container = $this->containerOptions[0]['value'];
            $this->connectToContainer();
        } elseif ($this->containers->count() > 1) {
            $this->dispatch(Terminal::AUTO_START_CANCELLED_EVENT)->to(Terminal::class);
        }
    }

    #[On('connectToContainer')]
    public function connectToContainer(): void
    {
        try {
            $this->authorize('canAccessTerminal');
            if (! in_array($this->selected_container, array_column($this->options(), 'value'), true) && $this->selected_container !== $this->debug) {
                throw new KubernetesException(ErrorCode::NotFound, 'The container is not running.');
            }
            // The terminal checks the rest again, because anybody can ask it.
            $this->dispatch('send-terminal-command', true, $this->selected_container, $this->cluster->uuid, null, 'kubernetes');
            $this->dispatch('terminal-should-focus');
        } catch (\Throwable $e) {
            $this->failTerminalSession(Terminal::sessionFailureMessage($e));
        } finally {
            $this->isConnecting = false;
        }
    }

    /** The host is not part of a cluster's terminal. */
    #[On('connectToServer')]
    public function connectToServer(): void
    {
        abort(404);
    }

    /** Adds a container with tools, for an image without a shell. */
    public function startDebug(): void
    {
        $this->authorize('canAccessTerminal');
        $this->list();
        $chosen = collect($this->containerOptions)->firstWhere('value', $this->debugTarget);
        if ($chosen === null) {
            $this->dispatch('error', 'Choose a container that runs.');

            return;
        }
        [$uid, $container] = explode(':', $this->debugTarget, 2);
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

    /** Polled until the debug container runs, and then opens it. */
    public function checkDebug(): void
    {
        if ($this->debug === null) {
            return;
        }
        try {
            TerminalTarget::find(auth()->user(), currentTeam()->id, $this->cluster->uuid, $this->debug)->requireRunning();
        } catch (KubernetesException $exception) {
            // A name that the cluster does not yet show, or an image that is still on its way.
            if ($exception->reason !== ErrorCode::Refused || now()->getTimestamp() >= $this->debugUntil) {
                $this->debug = null;
                $this->dispatch('error', "The debug container did not start: {$exception->getMessage()}");
            }

            return;
        }
        $this->selected_container = $this->debug;
        $this->list();
        if (! in_array($this->debug, array_column($this->containerOptions, 'value'), true)) {
            $name = explode(':', $this->debug, 2)[1];
            $this->containerOptions[] = ['value' => $this->debug, 'label' => "$name · debug"];
            $this->containers->push(['server' => ['name' => 'debug'], 'container' => ['Names' => $name]]);
        }
        $this->connectToContainer();
        $this->debug = null;
    }

    protected function canDebug(): bool
    {
        return $this->access()->allows(auth()->user(), currentTeam()->id, $this->object(), Ability::Operate);
    }

    private function allowed(): bool
    {
        return $this->access()->allows(auth()->user(), currentTeam()->id, $this->object(), Ability::Terminal);
    }

    private function list(): void
    {
        $this->containerOptions = $this->options();
        $this->containers = collect($this->containerOptions)->map(function (array $option): array {
            [$pod, $container] = explode(' · ', $option['label'], 2);

            return ['server' => ['name' => $container], 'container' => ['Names' => $pod]];
        });
    }

    /** @return list<array{value: string, label: string}> The containers that ran when Coolify looked last. */
    private function options(): array
    {
        if (! $this->allowed()) {
            return [];
        }

        return ReadObjectLogs::pods($this->object())->flatMap(fn (KubernetesObject $pod): array => array_map(
            fn (array $container): array => ['value' => TerminalTarget::identifier($pod, $container['name']), 'label' => "$pod->name · {$container['name']}"],
            array_filter($pod->status['containers'] ?? [], fn (array $container): bool => ($container['state'] ?? null) === 'running'),
        ))->values()->all();
    }

    private function object(): KubernetesObject
    {
        return $this->visibleObjects()->where('uid', $this->uid)->firstOr(fn () => abort(404));
    }
}
