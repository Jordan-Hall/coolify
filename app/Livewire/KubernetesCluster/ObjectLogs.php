<?php

namespace App\Livewire\KubernetesCluster;

use App\Actions\Kubernetes\ReadObjectLogs;
use App\Livewire\KubernetesCluster\Concerns\FindsCluster;
use App\Livewire\Project\Shared\GetLogs;
use App\Models\KubernetesObject;
use App\Services\Kubernetes\Access\Ability;
use App\Services\Kubernetes\Data\LogLine;
use App\Services\Kubernetes\Data\ObjectLogs as Logs;
use App\Services\Kubernetes\KubernetesException;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Url;
use Livewire\Component;

/** The logs of a pod, or of the pods of a workload, in the viewer that applications have. */
class ObjectLogs extends Component
{
    use FindsCluster;

    #[Locked]
    public string $uid;

    #[Url]
    public string $container = '';

    /** What the container wrote before it started again. */
    #[Url]
    public bool $previous = false;

    public bool $streamLogs = false;

    public bool $showTimeStamps = true;

    public ?int $numberOfLines = 100;

    #[Locked]
    public ?string $logsUnavailableMessage = null;

    protected function clusterAbility(): string
    {
        return 'see';
    }

    public function mount(string $cluster_uuid, string $object_uid): void
    {
        $this->findCluster($cluster_uuid);
        $this->uid = $object_uid;
        $this->selectFirst();
    }

    protected function selectFirst(): void
    {
        $names = ReadObjectLogs::containers(ReadObjectLogs::pods($this->object()));
        $this->container = in_array($this->container, $names, true) ? $this->container : ($names[0] ?? '');
    }

    /** Returned instead of kept, so a log is not in every request. With `$since` only the lines after it. */
    #[Renderless]
    public function getLogs(mixed $since = null): string
    {
        $known = is_array($since) ? array_filter($since, is_string(...)) : [];
        $logs = $this->read((int) $this->numberOfLines, $known);

        return $logs === null ? '' : $logs->text(fn (string $pod, LogLine $line): string => "$pod\t$line->time $line->text", GetLogs::MAX_DISPLAY_SIZE_BYTES);
    }

    #[Renderless]
    public function showAllLogs(): string
    {
        $this->numberOfLines = -1;

        return $this->getLogs();
    }

    #[Renderless]
    public function copyLogs(): string
    {
        return $this->export((int) $this->numberOfLines, GetLogs::MAX_DISPLAY_SIZE_BYTES);
    }

    #[Renderless]
    public function downloadAllLogs(): string
    {
        return $this->export(ReadObjectLogs::MOST_LINES, GetLogs::MAX_DOWNLOAD_SIZE_BYTES);
    }

    public function toggleStreamLogs(): void
    {
        $this->streamLogs = ! $this->streamLogs;
    }

    public function toggleTimestamps(): void
    {
        $this->showTimeStamps = ! $this->showTimeStamps;
    }

    private function export(int $lines, int $maxBytes): string
    {
        $logs = $this->read($lines);
        $one = $logs === null || count(array_unique(array_column($logs->rows, 'pod'))) < 2;

        return $logs === null ? '' : sanitizeLogsForExport($logs->text(fn (string $pod, LogLine $line): string => ($one ? '' : "$pod | ").($this->showTimeStamps ? "$line->time " : '').$line->text, $maxBytes));
    }

    /** @param array<string, string> $after */
    private function read(int $lines, array $after = []): ?Logs
    {
        $this->logsUnavailableMessage = null;
        try {
            $logs = $this->lines($lines, $after);
        } catch (KubernetesException $exception) {
            $this->logsUnavailableMessage = $exception->getMessage();

            return null;
        }
        if ($logs->rows === [] && $logs->errors !== []) {
            $this->logsUnavailableMessage = array_values($logs->errors)[0];
        }

        return $logs;
    }

    /** @param array<string, string> $after */
    protected function lines(int $lines, array $after): Logs
    {
        return ReadObjectLogs::run(auth()->user(), currentTeam()->id, $this->object(), $this->container, $lines, $after, $this->previous);
    }

    protected function canReadLogs(KubernetesObject $object): bool
    {
        return $this->access()->allows(auth()->user(), currentTeam()->id, $object, Ability::Logs);
    }

    protected function object(): KubernetesObject
    {
        return $this->visibleObjects()->where('uid', $this->uid)->firstOr(fn () => abort(404));
    }

    /** Also one that is gone, so that its page can say so. */
    protected function shownObject(): KubernetesObject
    {
        return $this->visibleObjects()->withTrashed()->where('uid', $this->uid)->firstOr(fn () => abort(404));
    }

    protected function isEmbedded(): bool
    {
        return false;
    }

    public function render(): View
    {
        $object = $this->shownObject();
        $pods = $object->trashed() ? collect() : ReadObjectLogs::pods($object);

        return view('livewire.kubernetes-cluster.object-logs', [
            'object' => $object,
            'containers' => ReadObjectLogs::containers($pods),
            'restarted' => $this->previous || $pods->contains(fn (KubernetesObject $pod): bool => collect($pod->status['containers'] ?? [])->contains(fn (array $one): bool => $one['name'] === $this->container && ($one['restarts'] ?? 0) > 0)),
            'podCount' => $pods->count(),
            'canReadLogs' => $this->canReadLogs($object),
            'isEmbedded' => $this->isEmbedded(),
        ]);
    }
}
