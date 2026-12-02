<?php

namespace App\Livewire\Project\KubernetesApplication;

use App\Actions\Kubernetes\SaveWorkload;
use App\Livewire\Project\KubernetesApplication\Concerns\FindsWorkload;
use App\Models\KubernetesWorkload;
use Illuminate\View\View;
use Livewire\Component;

/** Where the application can be reached. */
class Domains extends Component
{
    use FindsWorkload;

    private const array BLANK = ['scheme' => 'https', 'host' => '', 'port' => '', 'path' => '/', 'noindex' => false];

    /** @var array{scheme: string, host: string, port: string|int, path: string, noindex: bool} */
    public array $new = self::BLANK;

    /** @var list<array{scheme: string, host: string, port: string|int, path: string, noindex: bool}> */
    public array $routes = [];

    public function mount(KubernetesWorkload $workload): void
    {
        $this->workload = $workload;
        $this->authorize('view', $workload);
        $this->fillForm();
    }

    public function add(): void
    {
        $route = array_intersect_key($this->new, self::BLANK) + self::BLANK;
        $route['port'] = $route['port'] === '' ? ($this->workload->ports[0] ?? '') : $route['port'];
        if ($this->store([...$this->workload->domain_routes ?? [], $route])) {
            $this->new = self::BLANK;
        }
    }

    public function save(): void
    {
        $this->store(array_values(array_map(fn (mixed $route): mixed => is_array($route) ? array_intersect_key($route, self::BLANK) : $route, $this->routes)));
    }

    /** By what it is, because another person may have changed the list. */
    public function remove(string $host, string $path): void
    {
        $this->store(array_values(array_filter($this->workload->domain_routes ?? [], fn (array $route): bool => $route['host'] !== $host || $route['path'] !== $path)));
    }

    private function store(array $routes): bool
    {
        $isDone = $this->attempt('update', fn () => SaveWorkload::run($this->workload, ['domain_routes' => $routes], auth()->user()), 'Domains saved. The next deployment uses them.');
        $isDone && $this->fillForm();

        return $isDone;
    }

    private function fillForm(): void
    {
        $this->routes = array_map(fn (array $route): array => array_intersect_key($route, self::BLANK) + self::BLANK, $this->workload->domain_routes ?? []);
    }

    public function render(): View
    {
        return view('livewire.project.kubernetes-application.domains', ['ingress' => $this->workload->cluster->ingress_class]);
    }
}
