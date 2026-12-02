<?php

namespace App\Livewire\Project\KubernetesApplication;

use App\Actions\Kubernetes\ManageFile;
use App\Actions\Kubernetes\ManageVolume;
use App\Livewire\Project\KubernetesApplication\Concerns\FindsWorkload;
use App\Models\KubernetesFile;
use App\Models\KubernetesVolume;
use App\Models\KubernetesWorkload;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** The volumes and the files of an application. */
class Storage extends Component
{
    use FindsWorkload;

    private const array VOLUME = ['name' => '', 'mount_path' => '', 'size' => '1Gi', 'storage_class' => '', 'is_shared' => false, 'is_read_only' => false, 'claim' => ''];

    private const array FILE = ['mount_path' => '', 'content' => '', 'mode' => '0444'];

    public array $newVolume = self::VOLUME;

    public array $newFile = self::FILE;

    /** What is open to be changed. */
    #[Locked]
    public ?int $volumeId = null;

    #[Locked]
    public ?int $fileId = null;

    public array $volume = [];

    public array $file = [];

    public function mount(KubernetesWorkload $workload): void
    {
        $this->workload = $workload;
        $this->authorize('view', $workload);
    }

    public function addVolume(): void
    {
        $data = array_intersect_key($this->newVolume, self::VOLUME);
        if ($this->attempt('update', fn () => ManageVolume::add($this->workload, array_filter($data, fn (mixed $value): bool => $value !== ''), auth()->user()), 'Volume added. The next deployment mounts it.')) {
            $this->newVolume = self::VOLUME;
        }
    }

    public function editVolume(int $id): void
    {
        $this->authorize('update', $this->workload);
        $volume = $this->volume($id);
        $this->volumeId = $id;
        $this->volume = $volume->only(['mount_path', 'size', 'is_read_only']);
    }

    public function saveVolume(): void
    {
        $data = array_intersect_key($this->volume, array_flip(['mount_path', 'size', 'is_read_only']));
        $volume = $this->volume((int) $this->volumeId);
        if ($volume->claim !== null) {
            unset($data['size']);
        }
        if ($this->attempt('update', fn () => ManageVolume::update($volume, $data, auth()->user()), 'Volume saved. The next deployment uses it.')) {
            $this->close();
        }
    }

    public function detachVolume(int $id): void
    {
        $this->attempt('update', fn () => ManageVolume::detach($this->volume($id), auth()->user()), 'The next deployment takes the volume away from the pods. Its data stays.');
    }

    public function attachVolume(int $id): void
    {
        $this->attempt('update', fn () => ManageVolume::attach($this->volume($id), auth()->user()), 'The next deployment mounts the volume.');
    }

    public function deleteVolume(int $id): void
    {
        $this->attempt('delete', fn () => ManageVolume::delete($this->volume($id), auth()->user()), 'Volume deleted.');
    }

    public function addFile(): void
    {
        if ($this->attempt('update', fn () => ManageFile::add($this->workload, array_intersect_key($this->newFile, self::FILE), auth()->user()), 'File added. The next deployment mounts it.')) {
            $this->newFile = self::FILE;
        }
    }

    public function editFile(int $id): void
    {
        $this->authorize('update', $this->workload);
        $file = $this->file($id);
        $this->fileId = $id;
        $this->file = ['mount_path' => $file->mount_path, 'mode' => sprintf('%04o', $file->mode)];
        if ($this->seesContent()) {
            $this->file['content'] = $file->content;
        }
    }

    public function saveFile(): void
    {
        // Whoever may not read a file does not replace it with what the form did not show.
        $keys = $this->seesContent() ? ['mount_path', 'mode', 'content'] : ['mount_path', 'mode'];
        $data = array_intersect_key($this->file, array_flip($keys));
        if ($this->attempt('update', fn () => ManageFile::update($this->file((int) $this->fileId), $data, auth()->user()), 'File saved. The next deployment uses it.')) {
            $this->close();
        }
    }

    public function deleteFile(int $id): void
    {
        $this->attempt('update', fn () => ManageFile::delete($this->file($id), auth()->user()), 'File deleted. The next deployment takes it away.');
    }

    public function close(): void
    {
        $this->reset('volumeId', 'volume', 'fileId', 'file');
    }

    private function seesContent(): bool
    {
        return auth()->user()->can('viewSensitive', $this->workload);
    }

    private function volume(int $id): KubernetesVolume
    {
        return $this->workload->volumes()->whereKey($id)->firstOr(fn () => abort(404));
    }

    private function file(int $id): KubernetesFile
    {
        return $this->workload->files()->whereKey($id)->firstOr(fn () => abort(404));
    }

    public function render(): View
    {
        return view('livewire.project.kubernetes-application.storage', [
            'volumes' => $this->workload->volumes()->orderBy('name')->get(),
            'files' => $this->workload->files()->orderBy('mount_path')->get(),
            'seesContent' => $this->seesContent(),
        ]);
    }
}
