<?php

namespace App\Livewire\KubernetesCluster;

use App\Actions\Kubernetes\AdoptWorkload;
use App\Actions\Kubernetes\EditObject;
use App\Livewire\KubernetesCluster\Concerns\FindsCluster;
use App\Models\KubernetesObject;
use App\Models\KubernetesOperation;
use App\Models\KubernetesRevision;
use App\Services\Kubernetes\Data\Manifest;
use App\Services\Kubernetes\Edit\EditForm;
use App\Services\Kubernetes\Edit\EditTarget;
use App\Services\Kubernetes\Edit\Review;
use App\Services\Kubernetes\KubernetesException;
use Closure;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** Edits an object, or the parent that would undo the edit: a form first, then YAML, its events and a review. */
class ObjectEdit extends Component
{
    use FindsCluster;

    #[Locked]
    public string $uid;

    /** The object as the person saw it. An edit of another version is refused. */
    #[Locked]
    public string $version = '';

    public string $yaml = '';

    /** @var array<string, mixed> By the id of the field. */
    public array $form = [];

    public string $tab = 'form';

    /** What the person agreed to, of the review that is on the page. */
    public string $consent = '';

    public ?string $undo = null;

    protected function clusterAbility(): string
    {
        return 'see';
    }

    public function mount(string $cluster_uuid, string $object_uid): void
    {
        $this->findCluster($cluster_uuid);
        $this->uid = $object_uid;
        $this->reload();
    }

    /** Takes the object as it is now, and forgets what was written here. */
    public function reload(): void
    {
        $this->try(function (): void {
            $manifest = $this->editor()->open();
            $this->version = $manifest->version();
            $this->yaml = $manifest->yaml();
            $this->fill(['tab' => 'form', 'undo' => null, 'consent' => '']);
            $this->showForm($manifest);
        });
    }

    public function open(string $tab): void
    {
        abort_unless(in_array($tab, ['form', 'yaml', 'events', 'review'], true), 404);
        $this->fill(['undo' => null, 'consent' => '']);
        $this->try(function () use ($tab): void {
            $manifest = $this->manifest();
            $this->yaml = $manifest->yaml();
            $this->showForm($manifest);
            $this->tab = $tab;
        });
    }

    public function apply(): void
    {
        $this->try(function (): void {
            $this->ended($this->editor()->apply($this->manifest(), $this->version, $this->consent));
        });
    }

    public function reviewUndo(string $revision): void
    {
        $this->fill(['undo' => $this->revision($revision)->uuid, 'consent' => '', 'tab' => 'review']);
    }

    public function applyUndo(): void
    {
        $revision = $this->revision((string) $this->undo);
        $this->try(fn () => $this->ended($this->editor()->undo($revision, $this->consent)));
    }

    private function ended(KubernetesOperation $operation): void
    {
        if ($operation->status === 'failed') {
            $this->dispatch('error', (string) $operation->message);

            return;
        }
        $this->dispatch('success', $operation->action === 'undo' ? 'Undone.' : 'Applied.');
        $this->reload();
    }

    private function showForm(Manifest $manifest): void
    {
        $this->form = array_map(fn ($field) => $field->shown(), EditForm::fields($manifest, $this->schema()));
    }

    /** What the person wants: the YAML, with what the form says on top of it. */
    private function manifest(): Manifest
    {
        $manifest = Manifest::fromYaml($this->yaml);

        return $this->tab === 'form' ? EditForm::apply($manifest, $this->form, $this->schema()) : $manifest;
    }

    private function schema(): ?array
    {
        return once(fn () => EditForm::schema($this->target()->object));
    }

    private function editor(): EditObject
    {
        return EditObject::for(auth()->user(), currentTeam()->id, $this->object());
    }

    private function target(): EditTarget
    {
        return EditTarget::resolve(auth()->user(), currentTeam()->id, $this->object());
    }

    private function revision(string $uuid): KubernetesRevision
    {
        return $this->cluster->revisions()->where('object_uid', $this->target()->key())->where('uuid', $uuid)->firstOr(fn () => abort(404));
    }

    private function object(): KubernetesObject
    {
        $object = $this->visibleObjects()->withTrashed()->where('uid', $this->uid)->first();
        // A new file gives a static pod a new uid, and a wrong one no pod at all. It stays open for the undo.
        abort_if($object === null, 404);

        return $object;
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
        $review = $problem = null;
        try {
            $target = $this->target();
            if ($this->tab === 'review') {
                $review = $this->undo === null ? $this->editor()->review($this->manifest(), $this->version) : $this->editor()->reviewUndo($this->revision($this->undo));
            }
        } catch (KubernetesException $exception) {
            $target ??= null;
            $problem = $exception->getMessage();
        }
        try {
            $fields = $target === null || $this->yaml === '' ? [] : EditForm::fields(Manifest::fromYaml($this->yaml), $this->schema());
        } catch (KubernetesException) {
            $fields = [];
        }

        return view('livewire.kubernetes-cluster.object-edit', [
            'canAdopt' => $target !== null && AdoptWorkload::isOffered(auth()->user(), currentTeam()->id, $target->object),
            'object' => $object, 'target' => $target, 'fields' => $fields, 'review' => $review instanceof Review ? $review : null, 'problem' => $problem,
            'events' => $target?->object->events()->orderByDesc('last_at')->limit(50)->get() ?? collect(),
            'revisions' => $target === null ? collect() : $this->cluster->revisions()->with('operation.user')->where('object_uid', $target->key())->latest('id')->limit(KubernetesRevision::KEPT)->get(),
        ]);
    }
}
