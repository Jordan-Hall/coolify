<?php

namespace App\Livewire\KubernetesCluster;

use App\Exceptions\ContainerShellUnavailableException;
use App\Http\Controllers\FileBrowserDownloadController;
use App\Jobs\Kubernetes\PrepareKubernetesFileDownloadJob;
use App\Livewire\KubernetesCluster\Concerns\OpensContainers;
use App\Livewire\Project\Shared\FileBrowser;
use App\Services\ContainerFilesystemService;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesFilesystemService;
use App\Services\Kubernetes\TerminalTarget;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;

/** The files of a pod, or of the pods of a workload, on the page that applications have. */
class ObjectFiles extends FileBrowser
{
    use OpensContainers;

    public function mount($resource = null, string $cluster_uuid = '', string $object_uid = ''): void
    {
        $this->findCluster($cluster_uuid);
        $this->uid = $object_uid;
        $this->prepare();
    }

    protected function prepare(): void
    {
        $this->type = 'kubernetes';
        $this->parameters = get_route_parameters();
        $this->resource = $this->object();
        $this->authorizeFileAccess();
        $this->containerRunning = $this->resourceRuns();
        $this->filesLoaded = ! $this->containerRunning;
    }

    /** Adds a container with tools to the pod, to reach the files of an image without a shell. */
    public function startDebug(): void
    {
        $this->guard();
        try {
            if ($this->target()->tools() === null) {
                $this->addDebug($this->container);
            } else {
                $this->loadEntries();
            }
        } catch (KubernetesException $exception) {
            $this->dispatch('error', $exception->getMessage());
        }
    }

    /** Polled until the debug container runs. */
    public function checkDebug(): void
    {
        $this->authorizeFileAccess();
        if ($this->debugRuns()) {
            $this->debug = null;
            $this->useHelper = true;
            $this->loadEntries();
        }
    }

    public function selectContainer(string $name): void
    {
        try {
            parent::selectContainer($name);
        } catch (KubernetesException $exception) {
            $this->entries = [];
            $this->dispatch('error', $exception->getMessage());
        }
    }

    protected function authorizeFileAccess(): void
    {
        $this->authorize('canAccessTerminal');
        abort_unless($this->allowed(), 403);
    }

    protected function resourceRuns(): bool
    {
        return $this->options() !== [];
    }

    protected function resolveContainers(): array
    {
        return array_column($this->options(), 'value');
    }

    protected function containerLabel(string $name): string
    {
        return array_column($this->options(), 'label', 'value')[$name] ?? $name;
    }

    protected function resolveType(Model $resource): string
    {
        return 'kubernetes';
    }

    protected function service(): ContainerFilesystemService
    {
        $target = $this->target();

        return new KubernetesFilesystemService($target, $this->useHelper, $target->readOnly(auth()->user(), currentTeam()->id));
    }

    protected function loadEntries(): void
    {
        try {
            parent::loadEntries();
        } catch (RuntimeException $exception) {
            $this->entries = [];
            $this->dispatch('error', $exception->getMessage());
        }
    }

    protected function explain(ContainerShellUnavailableException $exception): string
    {
        return $exception->getMessage();
    }

    /** Why files cannot be changed here, or null. */
    protected function readOnly(): ?string
    {
        try {
            return $this->container === null ? null : $this->target()->readOnly(auth()->user(), currentTeam()->id);
        } catch (KubernetesException $exception) {
            return $exception->getMessage();
        }
    }

    protected function prepareDownload(string $downloadId, string $path, bool $isDir, string $name, int $s3StorageId): void
    {
        $this->filesystem()->audit('download', $path);
        PrepareKubernetesFileDownloadJob::dispatch($downloadId, auth()->id(), currentTeam()->id, $this->cluster->uuid, $this->container, $path, $isDir, $name, $s3StorageId, $this->useHelper);
    }

    protected function downloadUrl(string $path, bool $isDir, string $name): string
    {
        $token = Str::random(64);
        Cache::put(FileBrowserDownloadController::cacheKey("kubernetes:$token"), [
            'user_id' => auth()->id(),
            'team_id' => currentTeam()->id,
            'cluster_uuid' => $this->cluster->uuid,
            'identifier' => $this->container,
            'through_tools' => $this->useHelper,
            'path' => $path,
            'is_dir' => $isDir,
            'name' => $name,
        ], FileBrowserDownloadController::TOKEN_TTL_SECONDS);

        return route('kubernetes-cluster.files.download', $token);
    }

    private function filesystem(): KubernetesFilesystemService
    {
        return new KubernetesFilesystemService($this->target(), $this->useHelper);
    }

    private function target(): TerminalTarget
    {
        return TerminalTarget::find(auth()->user(), currentTeam()->id, $this->cluster->uuid, (string) $this->container);
    }
}
