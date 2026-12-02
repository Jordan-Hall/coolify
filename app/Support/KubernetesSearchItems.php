<?php

namespace App\Support;

use App\Livewire\Project\KubernetesApplication\Show;
use App\Models\KubernetesCluster;
use App\Models\KubernetesDatabase;
use App\Models\KubernetesObject;
use App\Models\KubernetesStack;
use App\Models\KubernetesWorkload;
use App\Services\Kubernetes\Access\KubernetesAccess;
use Illuminate\Support\Str;

/** The Ctrl+K search entries of the Kubernetes clusters. They change often, so they are not cached. */
final class KubernetesSearchItems
{
    private const int LIMIT = 1000;

    /** @return list<array<string, mixed>> */
    public static function resources(int $teamId): array
    {
        if (! kubernetesEnabled()) {
            return [];
        }
        $access = app(KubernetesAccess::class);
        $clusters = $access->clusters($teamId)->orderBy('name')->get()->keyBy('id');
        $items = $clusters->flatMap(fn (KubernetesCluster $cluster): array => [
            self::item($cluster->name, 'Kubernetes cluster', $cluster->link($teamId), 'kubernetes k8s k3s cluster'),
            self::item($cluster->name.' > All pods', 'Kubernetes cluster', route('kubernetes-cluster.pods', ['cluster_uuid' => $cluster->uuid]), 'kubernetes k8s pods containers'),
        ]);
        $workloads = $access->objects($teamId, $clusters)->workloads()
            ->orderBy('name')->limit(self::LIMIT)->get(['id', 'kubernetes_cluster_id', 'uid', 'kind', 'namespace', 'name'])
            ->map(fn (KubernetesObject $object): array => self::item(
                $object->name, "{$object->kind} in {$object->namespace} on {$clusters[$object->kubernetes_cluster_id]->name}",
                $object->link($clusters[$object->kubernetes_cluster_id]), "kubernetes {$object->kind} {$object->namespace}",
            ));

        return $items->concat($workloads)->values()->all();
    }

    /** @return list<array<string, mixed>> The applications, stacks, and databases of the team that the access grants of the user show. */
    public static function applications(int $teamId): array
    {
        if (! kubernetesEnabled()) {
            return [];
        }
        $apps = KubernetesWorkload::query()->where('team_id', $teamId)->whereNull('preview_of_id')->whereNull('kubernetes_stack_id')->with(['cluster', 'environment.project'])
            ->orderBy('name')->limit(self::LIMIT)->get()
            ->filter(fn (KubernetesWorkload $workload): bool => $workload->link() !== null)
            ->map(fn (KubernetesWorkload $workload): array => self::item(
                $workload->name, "Kubernetes application in {$workload->environment->project->name} / {$workload->environment->name}",
                $workload->link(), implode(' ', [$workload->uuid, $workload->description, $workload->image, $workload->namespace, $workload->cluster->name, ...$workload->urls()]),
            ) + ['uuid' => $workload->uuid, 'pages' => self::pages($workload)]);

        $stacks = KubernetesStack::query()->where('team_id', $teamId)->whereNull('deleting_at')->with(['cluster', 'environment.project'])
            ->orderBy('name')->limit(self::LIMIT)->get()
            ->filter(fn (KubernetesStack $stack): bool => $stack->link() !== null)
            ->map(fn (KubernetesStack $stack): array => self::item(
                $stack->name, "Kubernetes stack in {$stack->environment->project->name} / {$stack->environment->name}",
                $stack->link(), implode(' ', [$stack->uuid, $stack->description, $stack->namespace, $stack->cluster?->name, ...$stack->urls()]),
            ) + ['uuid' => $stack->uuid]);

        $databases = KubernetesDatabase::query()->where('team_id', $teamId)->whereNull('deleting_at')->with(['cluster', 'environment.project'])
            ->orderBy('name')->limit(self::LIMIT)->get()
            ->filter(fn (KubernetesDatabase $db): bool => $db->link() !== null)
            ->map(fn (KubernetesDatabase $db): array => self::item(
                $db->name, "Kubernetes {$db->engine} database in {$db->environment->project->name} / {$db->environment->name}",
                $db->link(), implode(' ', [$db->uuid, $db->engine, $db->image, $db->namespace, $db->cluster?->name]),
            ) + ['uuid' => $db->uuid]);

        return $apps->concat($stacks)->concat($databases)->values()->all();
    }

    /** @return array<string, array<string, array{label: string, keywords: string, path: string}>> The pages of an application for the palette, such as "nginx > Domains". */
    public static function pageRegistry(): array
    {
        $parameters = ['project_uuid' => 'p', 'environment_uuid' => 'e', 'workload_uuid' => 'w'];
        $parent = route('project.kubernetes-application.show', $parameters, false);

        return ['kubernetes' => collect(Show::SECTIONS)->except('general')->map(fn (string $label, string $section): array => [
            'label' => $label, 'keywords' => str_replace('-', ' ', $section),
            'path' => Str::after(route("project.kubernetes-application.$section", $parameters, false), $parent),
        ])->all()];
    }

    /** @return list<string> */
    private static function pages(KubernetesWorkload $workload): array
    {
        $user = auth()->user();

        return array_values(array_filter(array_diff(array_keys(Show::SECTIONS), ['general']), fn (string $section): bool => Show::sectionOf($workload, $section) && match ($section) {
            'danger' => $user?->can('delete', $workload) ?? false,
            'terminal' => $user?->can('canAccessTerminal') ?? false,
            default => true,
        }));
    }

    private static function item(string $name, string $description, string $link, string $keywords): array
    {
        return ['name' => $name, 'type' => 'kubernetes', 'description' => $description, 'link' => $link, 'search_text' => mb_strtolower("$name $description $keywords")];
    }
}
