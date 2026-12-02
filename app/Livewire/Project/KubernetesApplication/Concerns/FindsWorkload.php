<?php

namespace App\Livewire\Project\KubernetesApplication\Concerns;

use App\Models\KubernetesWorkload;
use App\Services\Kubernetes\KubernetesException;
use Closure;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;

/** For everything on the page of an application of Kubernetes. */
trait FindsWorkload
{
    use AuthorizesRequests;

    #[Locked]
    public KubernetesWorkload $workload;

    /** On every request: the feature can be off by then, or the user in another team. */
    public function bootedFindsWorkload(): void
    {
        abort_unless(kubernetesEnabled() && $this->workload->team_id === currentTeam()?->id, 404);
        $this->authorize('view', $this->workload);
    }

    #[On('workload-changed')]
    public function workloadChanged(): void
    {
        $this->workload->refresh();
    }

    /** Does what the user asked, or tells why it cannot be done. */
    protected function attempt(string $ability, Closure $do, ?string $success = null): bool
    {
        $this->authorize($ability, $this->workload);
        try {
            $do();
        } catch (ValidationException $exception) {
            $this->dispatch('error', implode(' ', array_unique(array_merge(...array_values($exception->errors())))));

            return false;
        } catch (KubernetesException $exception) {
            $this->dispatch('error', $exception->getMessage());

            return false;
        }
        $this->workload->refresh();
        $success === null || $this->dispatch('success', $success);
        $this->dispatch('workload-changed');

        return true;
    }
}
