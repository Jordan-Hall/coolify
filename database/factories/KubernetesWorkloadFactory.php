<?php

namespace Database\Factories;

use App\Models\Environment;
use App\Models\KubernetesCluster;
use App\Models\KubernetesWorkload;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<KubernetesWorkload> */
class KubernetesWorkloadFactory extends Factory
{
    public function definition(): array
    {
        return [
            'environment_id' => Environment::factory(),
            'project_id' => fn (array $attributes): int => Environment::findOrFail($attributes['environment_id'])->project_id,
            'team_id' => fn (array $attributes): int => Environment::findOrFail($attributes['environment_id'])->project->team_id,
            'kubernetes_cluster_id' => KubernetesCluster::factory(),
            'name' => 'web', 'object_name' => 'web', 'namespace' => 'shop', 'namespace_uid' => 'ns-uid', 'image' => 'nginx:1',
        ];
    }
}
