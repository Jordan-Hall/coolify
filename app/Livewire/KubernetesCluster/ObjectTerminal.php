<?php

namespace App\Livewire\KubernetesCluster;

use App\Livewire\KubernetesCluster\Concerns\OpensContainers;
use App\Livewire\Project\Shared\ExecuteContainerCommand;
use App\Livewire\Project\Shared\Terminal;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use Livewire\Attributes\On;

/** The terminal of a pod, or of the pods of a workload, on the page that applications have. */
class ObjectTerminal extends ExecuteContainerCommand
{
    use OpensContainers;

    public string $debugTarget = '';

    public function mount(string $cluster_uuid = '', string $object_uid = ''): void
    {
        $this->findCluster($cluster_uuid);
        $this->uid = $object_uid;
        $this->prepare();
    }

    protected function prepare(): void
    {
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
        $this->addDebug($this->debugTarget);
    }

    /** Polled until the debug container runs, and then opens it. */
    public function checkDebug(): void
    {
        if (! $this->debugRuns()) {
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

    private function list(): void
    {
        $this->containerOptions = $this->options();
        $this->containers = collect($this->containerOptions)->map(function (array $option): array {
            [$pod, $container] = explode(' · ', $option['label'], 2);

            return ['server' => ['name' => $container], 'container' => ['Names' => $pod]];
        });
    }
}
