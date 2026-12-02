<?php

namespace App\Livewire\KubernetesCluster;

use App\Actions\Kubernetes\ChangeNamespaceAccess;
use App\Livewire\KubernetesCluster\Concerns\FindsCluster;
use App\Models\Team;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;
use App\Services\Kubernetes\OperatorManifest;
use Illuminate\Support\Collection;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** What Coolify may do in which namespace, and for which teams. */
class Access extends Component
{
    use FindsCluster;

    /** What to apply in the cluster before Coolify can do what was asked. */
    #[Locked]
    public ?string $manifest = null;

    protected function clusterAbility(): string
    {
        return 'update';
    }

    public function mount(string $cluster_uuid): void
    {
        $this->findCluster($cluster_uuid);
    }

    public function set(string $namespace, string $ability, bool $allowed): void
    {
        abort_unless(in_array($ability, ['write', 'terminal', 'deploy'], true), 404);
        $this->existing($namespace);
        $this->manifest = null;
        // To take something back always works, also when the cluster does not answer.
        if ($allowed && ! $this->loginMay($ability, $namespace)) {
            return;
        }
        ChangeNamespaceAccess::set($this->cluster, $namespace, $ability, $allowed);
        $this->dispatch('success', 'Access saved.');
    }

    public function checkHelm(string $namespace): void
    {
        $this->existing($namespace);
        $this->manifest = null;
        if ($this->loginMay('helm', $namespace)) {
            $this->dispatch('success', "Coolify can change Helm releases in $namespace.");
        }
    }

    public function checkServers(): void
    {
        $this->manifest = null;
        if ($this->loginMay('servers', null)) {
            $this->dispatch('success', 'Coolify can stop and drain the servers of this cluster.');
        }
    }

    /** @param list<string> $abilities */
    public function grant(string $namespace, int $teamId, array $abilities): void
    {
        $this->existing($namespace);
        $team = $this->teams()->firstWhere('id', $teamId);
        abort_if($team === null, 404);
        ChangeNamespaceAccess::grant($this->cluster, $namespace, $team, $abilities);
        $this->dispatch('success', "{$team->name} sees $namespace.");
    }

    public function revoke(string $namespace, int $teamId): void
    {
        ChangeNamespaceAccess::revoke($this->cluster, $namespace, $teamId);
        $this->dispatch('success', 'Access taken back.');
    }

    private function loginMay(string $ability, ?string $namespace): bool
    {
        try {
            $allowed = ! in_array(false, app(KubernetesGateway::class)->access($this->cluster, OperatorManifest::checks($ability, $namespace)), true);
        } catch (KubernetesException $exception) {
            $this->dispatch('error', $exception->getMessage());

            return false;
        }
        if (! $allowed) {
            $this->manifest = OperatorManifest::yaml($ability, $namespace);
            $this->dispatch('error', 'The login that Coolify has cannot do this in the cluster yet.');
        }

        return $allowed;
    }

    private function existing(string $namespace): void
    {
        abort_unless($this->names()->contains($namespace) && ! KubernetesAccess::isProtected($this->cluster, $namespace), 404);
    }

    /** @return Collection<int, string> */
    private function names(): Collection
    {
        return $this->cluster->objects()->where('api_version', 'v1')->where('kind', 'Namespace')->orderBy('name')->pluck('name');
    }

    /** @return Collection<int, Team> The teams that the user can give a namespace to. */
    private function teams(): Collection
    {
        $teams = isInstanceAdmin() ? Team::query()->orderBy('name')->get() : auth()->user()->teams()->orderBy('name')->get();

        return $teams->reject(fn (Team $team): bool => $team->id === $this->cluster->team_id)->values();
    }

    public function render(): View
    {
        $rows = $this->cluster->namespaces()->with('grants.team')->get()->keyBy('name');

        return view('livewire.kubernetes-cluster.access', [
            'namespaces' => $this->names()->map(fn (string $name): array => [
                'name' => $name, 'row' => $rows->get($name), 'protected' => KubernetesAccess::isProtected($this->cluster, $name),
            ])->sortBy('protected')->values(),
            'teams' => $this->teams(),
        ]);
    }
}
