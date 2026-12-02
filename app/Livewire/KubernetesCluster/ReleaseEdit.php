<?php

namespace App\Livewire\KubernetesCluster;

use App\Actions\Kubernetes\EditRelease;
use App\Livewire\KubernetesCluster\Concerns\FindsCluster;
use App\Models\KubernetesObject;
use App\Models\KubernetesOperation;
use App\Models\KubernetesRevision;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\Helm\ChartSource;
use App\Services\Kubernetes\KubernetesException;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;
use Symfony\Component\Yaml\Yaml;

/** Changes the values of the Helm release that an object belongs to, after a review. */
class ReleaseEdit extends Component
{
    use FindsCluster, WithFileUploads;

    #[Locked]
    public string $uid;

    /** The release as the person saw it. An edit of another revision is refused. */
    #[Locked]
    public int $revision = 0;

    /** @var array<string, string|bool> */
    #[Locked]
    public array $release = [];

    public string $values = '';

    #[Locked]
    public string $defaults = '';

    public string $tab = 'values';

    public string $consent = '';

    #[Locked]
    public ?string $undo = null;

    /** What Helm is at work on. */
    #[Locked]
    public ?string $operation = null;

    public string $source = '';

    public string $username = '';

    public string $password = '';

    public $upload = null;

    /** The package of the chart that the person gave. It is checked by its name. */
    #[Locked]
    public ?string $package = null;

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

    /** Takes the release as it is now, and forgets what was written here. */
    public function reload(): void
    {
        $this->try(function (): void {
            $editor = $this->editor();
            $release = $editor->release();
            $dump = fn (\stdClass $values): string => (array) $values === [] ? '' : Yaml::dump($values, 32, 2, Yaml::DUMP_OBJECT_AS_MAP | Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK | Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE);
            $this->revision = $release->revision;
            $this->values = $dump($release->values);
            $this->defaults = $dump($release->defaults);
            $this->release = ['name' => $editor->ref->name, 'namespace' => $editor->ref->namespace, 'chart' => "$release->chart $release->version", 'status' => $release->status, 'complete' => $release->isComplete];
            $this->fill(['tab' => 'values', 'undo' => null, 'consent' => '']);
        });
    }

    public function open(string $tab): void
    {
        abort_unless(in_array($tab, ['values', 'defaults', 'chart', 'review'], true), 404);
        $this->fill(['undo' => null, 'consent' => '', 'tab' => $tab]);
    }

    /** Takes the package from where its maker keeps it. */
    public function fetch(): void
    {
        $this->try(function (): void {
            $release = $this->editor()->release();
            $this->keep((new ChartSource(trim($this->source), $this->username, $this->password))->package($release->chart, $release->version));
        });
        $this->password = '';
    }

    public function updatedUpload(): void
    {
        $this->validate(['upload' => ['file', 'max:'.intdiv(ChartSource::MOST_BYTES, 1024)]]);
        $this->try(fn () => $this->keep(ChartSource::checked($this->upload->get())));
        $this->upload->delete();
        $this->upload = null;
    }

    public function apply(): void
    {
        $this->try(fn () => $this->began($this->editor()->apply($this->values, $this->revision, $this->consent, $this->chart())));
    }

    public function reviewUndo(string $revision): void
    {
        $this->try(fn () => $this->fill(['undo' => $this->revision($this->editor(), $revision)->uuid, 'consent' => '', 'tab' => 'review']));
    }

    public function applyUndo(): void
    {
        $this->try(function (): void {
            $editor = $this->editor();
            $this->began($editor->undo($this->revision($editor, (string) $this->undo), $this->consent));
        });
    }

    /** Is Helm done? */
    public function poll(): void
    {
        $operation = $this->operation === null ? null : $this->cluster->operations()->where('uuid', $this->operation)->first();
        if ($operation?->isRunning()) {
            return;
        }
        $this->operation = null;
        if ($operation?->status === 'finished') {
            $this->dispatch('success', $operation->action === 'rollback' ? 'Undone.' : 'Applied.');
            $this->reload();
        } elseif ($operation !== null) {
            $this->dispatch('error', (string) $operation->message);
        }
    }

    private function began(KubernetesOperation $operation): void
    {
        $this->fill(['operation' => $operation->uuid, 'tab' => 'values', 'undo' => null, 'consent' => '']);
        $this->dispatch('success', 'Helm is at work. It waits until the pods are ready.');
    }

    /** A package is too large for the page. */
    private function keep(string $package): void
    {
        $this->package = hash('sha256', $package);
        Cache::put($this->key(), Crypt::encryptString($package), now()->addHours(2));
        $this->dispatch('success', 'Coolify has the package of the chart.');
    }

    private function chart(): ?string
    {
        if ($this->package === null) {
            return null;
        }
        $kept = Cache::get($this->key());

        return is_string($kept) ? Crypt::decryptString($kept) : throw new KubernetesException(ErrorCode::Expired, 'Give the package of the chart again.');
    }

    private function key(): string
    {
        return 'kubernetes-chart:'.auth()->id().":$this->package";
    }

    private function editor(): EditRelease
    {
        return EditRelease::for(auth()->user(), currentTeam()->id, $this->object());
    }

    private function revision(EditRelease $editor, string $uuid): KubernetesRevision
    {
        return $editor->edits()->where('uuid', $uuid)->firstOr(fn () => abort(404));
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
        $editor = $review = $problem = null;
        try {
            $editor = $this->editor();
            if ($this->tab === 'review') {
                $review = $this->undo === null ? $editor->review($this->values, $this->revision, $this->chart()) : $editor->reviewUndo($this->revision($editor, $this->undo));
            }
        } catch (KubernetesException $exception) {
            $problem = $exception->getMessage();
        }

        return view('livewire.kubernetes-cluster.release-edit', [
            'object' => $object, 'review' => $review, 'problem' => $problem,
            'revisions' => $editor?->edits()->with('operation.user')->latest('id')->limit(KubernetesRevision::KEPT)->get() ?? collect(),
        ]);
    }
}
