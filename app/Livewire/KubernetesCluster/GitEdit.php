<?php

namespace App\Livewire\KubernetesCluster;

use App\Actions\Kubernetes\EditGit;
use App\Livewire\KubernetesCluster\Concerns\FindsCluster;
use App\Models\KubernetesObject;
use App\Models\KubernetesOperation;
use App\Models\KubernetesRevision;
use App\Services\Kubernetes\Git\GitLocation;
use App\Services\Kubernetes\KubernetesException;
use Closure;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** Changes the files that Argo CD or Flux deploys an object from, with a pull request. */
class GitEdit extends Component
{
    use FindsCluster;

    #[Locked]
    public string $uid;

    #[Locked]
    public int $location = 0;

    /** @var list<array{string, string}> The places and the branch of each. */
    #[Locked]
    public array $locations = [];

    /** @var array<string, string> */
    #[Locked]
    public array $source = [];

    /** @var list<string> */
    #[Locked]
    public array $files = [];

    #[Locked]
    public string $path = '';

    /** The file as the person saw it. An edit of another one is refused. */
    #[Locked]
    public string $sha = '';

    public string $text = '';

    public string $title = '';

    public string $tab = 'file';

    /** The address of the last pull request. */
    #[Locked]
    public ?string $pull = null;

    #[Locked]
    public ?string $failure = null;

    protected function clusterAbility(): string
    {
        return 'see';
    }

    public function mount(string $cluster_uuid, string $object_uid): void
    {
        $this->findCluster($cluster_uuid);
        $this->uid = $object_uid;
        $this->load();
    }

    public function choose(int $location): void
    {
        abort_unless(isset($this->locations[$location]), 404);
        $this->location = $location;
        $this->load();
    }

    /** Opens a file as it is now, and forgets what was written here. */
    public function open(string $path): void
    {
        $this->try(function () use ($path): void {
            $file = $this->editor()->open($path);
            $this->fill(['path' => $file->path, 'sha' => $file->sha, 'text' => $file->text, 'tab' => 'file', 'title' => '']);
        });
    }

    public function show(string $tab): void
    {
        abort_unless(in_array($tab, ['file', 'review'], true), 404);
        $this->tab = $tab;
    }

    public function propose(): void
    {
        $this->try(function (): void {
            if ($this->ended($this->editor()->propose($this->path, $this->sha, $this->text, $this->title))) {
                $this->fill(['tab' => 'file', 'title' => '']);
            }
        });
    }

    public function undo(string $revision): void
    {
        $this->try(function () use ($revision): void {
            $editor = $this->editor();
            $this->ended($editor->undo($editor->edits()->where('uuid', $revision)->firstOr(fn () => abort(404))));
        });
    }

    private function load(): void
    {
        $this->fill(['failure' => null, 'files' => [], 'path' => '', 'sha' => '', 'text' => '', 'title' => '', 'tab' => 'file']);
        try {
            $editor = $this->editor();
            $this->source = ['controller' => $editor->source->controller, 'name' => $editor->source->name, 'paused' => $editor->source->isPaused ? 'Paused' : 'Active'];
            $this->locations = array_map(fn (GitLocation $location): array => [$location->repository()['name'] ?? $location->url, "$location->revision /$location->path"], $editor->source->locations);
            $this->source += ['repository' => $editor->repository()->name, 'branch' => $editor->branch()];
            $this->files = $editor->files();
            if ($this->files !== []) {
                $this->open($this->files[0]);
            }
        } catch (KubernetesException $exception) {
            $this->failure = $exception->getMessage();
        }
    }

    private function ended(KubernetesOperation $operation): bool
    {
        if ($operation->status !== 'finished') {
            $this->dispatch('error', (string) $operation->message);

            return false;
        }
        $this->pull = $operation->options['pull'] ?? null;
        $this->dispatch('success', $operation->action === 'undo' ? 'Undone.' : 'The pull request is open.');

        return true;
    }

    private function editor(): EditGit
    {
        return EditGit::for(auth()->user(), currentTeam()->id, $this->object(), $this->location);
    }

    private function object(): KubernetesObject
    {
        return $this->visibleObjects()->where('uid', $this->uid)->firstOr(fn () => abort(404));
    }

    private function try(Closure $do): void
    {
        try {
            $do();
        } catch (KubernetesException $exception) {
            $this->dispatch('error', $exception->getMessage());
        }
    }

    public function render(): View
    {
        $object = $this->object();
        $lines = [];
        $problem = $this->failure;
        $revisions = collect();
        try {
            $editor = $this->editor();
            $lines = $this->tab === 'review' ? $editor->review($this->path, $this->sha, $this->text) : [];
            $revisions = $editor->edits()->with('operation.user')->latest('id')->limit(KubernetesRevision::KEPT)->get();
        } catch (KubernetesException $exception) {
            $problem = $exception->getMessage();
        }

        return view('livewire.kubernetes-cluster.git-edit', ['object' => $object, 'lines' => $lines, 'problem' => $problem, 'revisions' => $revisions]);
    }
}
