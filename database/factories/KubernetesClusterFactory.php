<?php

namespace Database\Factories;

use App\Models\KubernetesCluster;
use App\Models\Team;
use App\Services\Kubernetes\Data\Credential;
use Illuminate\Database\Eloquent\Factories\Factory;

class KubernetesClusterFactory extends Factory
{
    protected $model = KubernetesCluster::class;

    public function definition(): array
    {
        return [
            'team_id' => Team::factory(),
            'name' => fake()->unique()->words(2, true),
            'endpoint' => 'https://cluster.test:6443',
            'credentials' => ['token' => 'test-token'],
            'cluster_uid' => fake()->uuid(),
        ];
    }

    public function credential(Credential $credential): static
    {
        return $this->state(fn (): array => ['endpoint' => $credential->server, 'credentials' => array_diff_key($credential->toArray(), ['server' => true])]);
    }
}
