<?php

namespace App\Livewire\KubernetesCluster;

use App\Actions\Kubernetes\ActOnObject;
use App\Actions\Kubernetes\AdoptWorkload;
use App\Actions\Kubernetes\ReadObjectLogs;
use App\Livewire\KubernetesCluster\Concerns\FindsCluster;
use App\Models\KubernetesObject;
use App\Services\Kubernetes\Access\Ability;
use App\Services\Kubernetes\Edit\EditTarget;
use App\Services\Kubernetes\KubernetesException;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** One object of a cluster: how it is, who owns it, what it owns and what happened to it. */
class ObjectShow extends Component
{
    use FindsCluster;

    #[Locked]
    public string $uid;

    public string $labelKey = '';

    public string $labelValue = '';

    protected function clusterAbility(): string
    {
        return 'see';
    }

    public function mount(string $cluster_uuid, string $object_uid): void
    {
        $this->findCluster($cluster_uuid);
        $this->uid = $object_uid;
    }

    public function act(string $type, array $options = []): void
    {
        // Delete asks for the password first, and a debug container has its own way.
        abort_if($type === 'delete' || ! in_array($type, ['restart', 'scale', 'pause', 'resume', 'evict', 'label', 'cordon', 'uncordon', 'drain'], true), 404);
        $this->perform($type, $options);
    }

    public function setLabel(): void
    {
        if ($this->perform('label', ['key' => trim($this->labelKey), 'value' => trim($this->labelValue)]) === null) {
            $this->reset('labelKey', 'labelValue');
        }
    }

    /** @param list<string> $selected */
    public function deleteObject(mixed $password = null, array $selected = []): bool|string
    {
        if (! verifyPasswordConfirmation($password, $this)) {
            return 'The provided password is incorrect.';
        }

        return $this->perform('delete', ['orphan' => in_array('orphan', $selected, true)]) ?? true;
    }

    public function cancel(string $operation): void
    {
        $object = $this->object();
        $found = $this->cluster->operations()->where('object_uid', $object->uid)->where('uuid', $operation)->firstOr(fn () => abort(404));
        try {
            ActOnObject::cancel(auth()->user(), currentTeam()->id, $object, $found);
            $this->dispatch('success', 'Stopped. Pods that moved stay where they are.');
        } catch (KubernetesException $exception) {
            $this->dispatch('error', $exception->getMessage());
        }
    }

    /** @return ?string What went wrong. */
    private function perform(string $type, array $options): ?string
    {
        try {
            $operation = ActOnObject::run(auth()->user(), currentTeam()->id, $this->object(), $type, $options);
            $error = $operation->status === 'failed' ? (string) $operation->message : null;
        } catch (KubernetesException $exception) {
            $error = $exception->getMessage();
        }
        $error === null ? $this->dispatch('success', $type === 'drain' ? 'The server is being drained.' : 'Done.') : $this->dispatch('error', $error);

        return $error;
    }

    private function object(): KubernetesObject
    {
        return $this->visibleObjects()->where('uid', $this->uid)->firstOr(fn () => abort(404));
    }

    public function render(): View
    {
        $object = $this->visibleObjects()->withTrashed()->where('uid', $this->uid)->first();
        abort_if($object === null, 404);

        return view('livewire.kubernetes-cluster.object-show', [
            'object' => $object,
            'owners' => $object->owners($this->access()->namespaces(currentTeam()->id, $this->cluster)),
            'children' => $this->visibleObjects()->where('owner_uid', $this->uid)->orderBy('kind')->orderBy('name')->limit(100)->get(),
            'events' => $object->events()->orderByDesc('last_at')->limit(50)->get(),
            'canReadLogs' => ! $object->trashed() && $this->access()->allows(auth()->user(), currentTeam()->id, $object, Ability::Logs) && ReadObjectLogs::pods($object)->isNotEmpty(),
            'canOpenTerminal' => ! $object->trashed() && auth()->user()->can('canAccessTerminal') && $this->access()->allows(auth()->user(), currentTeam()->id, $object, Ability::Terminal) && ReadObjectLogs::pods($object)->isNotEmpty(),
            'canAdopt' => AdoptWorkload::isOffered(auth()->user(), currentTeam()->id, $object),
            'canEdit' => ! $object->trashed() && EditTarget::isOpenTo(auth()->user(), currentTeam()->id, $object),
            'actions' => $object->trashed() ? [] : array_values(array_filter(ActOnObject::available($object), fn (string $type): bool => $this->access()->allows(auth()->user(), currentTeam()->id, $object, ActOnObject::ability($type)))),
            'operations' => $this->cluster->operations()->with('user')->where('object_uid', $object->uid)->latest('id')->limit(10)->get(),
            'stale' => $this->staleness($object->api_version, $object->plural),
        ]);
    }
}
