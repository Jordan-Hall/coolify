<?php

namespace App\Actions\Kubernetes;

use App\Models\KubernetesCluster;
use App\Models\Team;
use App\Services\Kubernetes\Data\Credential;
use App\Services\Kubernetes\Data\Discovery;
use App\Services\Kubernetes\KubernetesGateway;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;
use Throwable;

/** Connects a cluster to a team. Nothing in the cluster changes. */
class ConnectKubernetesCluster
{
    use AsAction;

    public function __construct(private readonly KubernetesGateway $gateway) {}

    public function handle(Team $team, string $name, Credential $credential, ?string $description = null): KubernetesCluster
    {
        $values = Validator::make(['name' => trim($name), 'description' => $description], [
            'name' => ['required', 'string', 'max:255', Rule::unique('kubernetes_clusters')->where('team_id', $team->id)],
            'description' => ['nullable', 'string', 'max:1000'],
        ])->validate();
        $discovery = ProbeKubernetesCluster::run($credential);
        $this->refuseSecond($team, $discovery);

        $cluster = (new KubernetesCluster)->setCredential($credential)->fill($values + [
            'team_id' => $team->id,
            'cluster_uid' => $discovery->uid,
            'version' => $discovery->version,
            'platform' => $discovery->platform,
            'is_connected' => true,
            'last_seen_at' => now(),
        ]);
        $cluster->save();
        try {
            $this->gateway->connect($cluster);
        } catch (Throwable $exception) {
            $cluster->delete();
            throw $exception;
        }

        return $cluster;
    }

    private function refuseSecond(Team $team, Discovery $discovery): void
    {
        $same = $discovery->uid === null ? null : KubernetesCluster::query()->where('team_id', $team->id)->firstWhere('cluster_uid', $discovery->uid);
        if ($same) {
            throw ValidationException::withMessages(['endpoint' => "This cluster is already connected as {$same->name}."]);
        }
    }
}
