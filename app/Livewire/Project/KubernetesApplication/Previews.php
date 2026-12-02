<?php

namespace App\Livewire\Project\KubernetesApplication;

use App\Actions\Application\CleanupPreviewDeployment;
use App\Actions\Kubernetes\DeployPreview;
use App\Actions\Kubernetes\DeployWorkload;
use App\Actions\Kubernetes\SaveWorkload;
use App\Actions\Node\UpdateNodeWorkloadDomains;
use App\Livewire\Project\KubernetesApplication\Concerns\FindsWorkload;
use App\Models\KubernetesWorkload;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;
use RuntimeException;
use Throwable;

/** Pull request previews of a Git Kubernetes application. */
class Previews extends Component
{
    use FindsWorkload;

    public bool $isPreviewDeploymentsEnabled = false;

    public bool $isPrDeploymentsPublicEnabled = false;

    public bool $useProductionValuesInPreviews = true;

    public string $previewUrlTemplate = KubernetesWorkload::DEFAULT_PREVIEW_URL_TEMPLATE;

    public string $previewTtlHours = '168';

    public string $pullRequestNumber = '';

    /** @var list<array{number: int, title: string, html_url: string, from_fork: bool}> */
    #[Locked]
    public array $pullRequests = [];

    #[Locked]
    public ?int $rateLimitRemaining = null;

    /** @var array<string, string> */
    public array $previewDomains = [];

    public ?string $domainError = null;

    public function mount(KubernetesWorkload $workload): void
    {
        $this->authorize('view', $workload);
        abort_unless($workload->canHavePreviews(), 404);
        $this->workload = $workload;
        $this->fillSettings();
    }

    public function togglePreviewDeployments(): void
    {
        $this->isPreviewDeploymentsEnabled = ! $this->workload->is_preview_deployments_enabled;
        $this->savePreviewSettings();
    }

    public function savePreviewSettings(): void
    {
        try {
            $ttl = trim($this->previewTtlHours) === '' ? null : (int) $this->previewTtlHours;
            SaveWorkload::run($this->workload, [
                'is_preview_deployments_enabled' => $this->isPreviewDeploymentsEnabled,
                'is_pr_deployments_public_enabled' => $this->isPrDeploymentsPublicEnabled,
                'use_production_values_in_previews' => $this->useProductionValuesInPreviews,
                'preview_ttl_hours' => $ttl,
            ], auth()->user());
            $this->workload->refresh();
            $this->fillSettings();
            $this->dispatch('success', 'Preview settings updated.');
        } catch (Throwable $exception) {
            $this->fillSettings();
            handleError($exception, $this);
        }
    }

    public function saveUrlTemplate(): void
    {
        try {
            $this->previewUrlTemplate = str_replace(' ', '', $this->previewUrlTemplate);
            SaveWorkload::run($this->workload, ['preview_url_template' => $this->previewUrlTemplate], auth()->user());
            $this->workload->refresh();
            $this->fillSettings();
            $this->dispatch('success', 'Preview URL template updated. It applies to new previews.');
        } catch (Throwable $exception) {
            handleError($exception, $this);
        }
    }

    public function resetUrlTemplate(): void
    {
        $this->previewUrlTemplate = KubernetesWorkload::DEFAULT_PREVIEW_URL_TEMPLATE;
        $this->saveUrlTemplate();
    }

    public function deployPullRequest(): void
    {
        $this->domainError = null;
        try {
            $this->authorize('update', $this->workload);
            $number = (int) $this->validate(['pullRequestNumber' => ['required', 'integer', 'min:1', 'max:2147483647']])['pullRequestNumber'];
            ['domain_error' => $this->domainError] = DeployPreview::run(
                $this->workload, $number, null, DeployPreview::manualRef($this->workload, $number), requestedBy: auth()->user(),
            );
            $this->pullRequestNumber = '';
            $this->fillSettings();
            $this->dispatch('success', "Preview deployment of pull request #{$number} queued.");
        } catch (Throwable $exception) {
            handleError($exception, $this);
        }
    }

    public function loadPullRequests(): void
    {
        try {
            $this->authorize('update', $this->workload);
            $githubApp = $this->workload->githubApp;
            if ($githubApp === null) {
                throw new RuntimeException('Loading pull requests is only supported for GitHub App sources.');
            }
            ['rate_limit_remaining' => $this->rateLimitRemaining, 'data' => $data] = githubApi(source: $githubApp, endpoint: '/repos/'.gitRepositorySlug($this->workload->git_repository).'/pulls');
            $this->pullRequests = collect($data)
                ->map(fn ($pullRequest): array => [
                    'number' => (int) data_get($pullRequest, 'number'),
                    'title' => (string) data_get($pullRequest, 'title'),
                    'html_url' => (string) data_get($pullRequest, 'html_url'),
                    'from_fork' => data_get($pullRequest, 'head.repo.id') !== data_get($pullRequest, 'base.repo.id'),
                ])
                ->sortBy('number')
                ->values()
                ->all();
        } catch (Throwable $exception) {
            $this->rateLimitRemaining = 0;
            handleError($exception, $this);
        }
    }

    public function deployLoadedPullRequest(int $number): void
    {
        $this->domainError = null;
        try {
            $this->authorize('update', $this->workload);
            $pullRequest = array_find($this->pullRequests, fn (array $item): bool => $item['number'] === $number)
                ?? throw new RuntimeException("Pull request #{$number} is not in the loaded list.");
            ['domain_error' => $this->domainError] = DeployPreview::run(
                $this->workload, $number, null, DeployPreview::manualRef($this->workload, $number),
                url: $pullRequest['html_url'], fromFork: $pullRequest['from_fork'], requestedBy: auth()->user(),
            );
            $this->fillSettings();
            $this->dispatch('success', "Preview deployment of pull request #{$number} queued.");
        } catch (Throwable $exception) {
            handleError($exception, $this);
        }
    }

    public function redeploy(string $uuid, bool $force = false): void
    {
        try {
            $preview = $this->findPreview($uuid);
            $this->authorize('deploy', $preview);
            DeployWorkload::deploy($preview, auth()->user(), 'manual', force: $force);
            $this->dispatch('success', "Preview #{$preview->pull_request_id} deployment queued.");
        } catch (Throwable $exception) {
            handleError($exception, $this);
        }
    }

    public function start(string $uuid): void
    {
        try {
            $preview = $this->findPreview($uuid);
            $this->authorize('deploy', $preview);
            DeployWorkload::start($preview, auth()->user());
            $this->dispatch('success', "Preview #{$preview->pull_request_id} starting.");
        } catch (Throwable $exception) {
            handleError($exception, $this);
        }
    }

    public function stop(string $uuid): void
    {
        try {
            $preview = $this->findPreview($uuid);
            $this->authorize('deploy', $preview);
            DeployWorkload::stop($preview, auth()->user());
            $this->dispatch('success', "Preview #{$preview->pull_request_id} stopping.");
        } catch (Throwable $exception) {
            handleError($exception, $this);
        }
    }

    public function delete(string $uuid): void
    {
        try {
            $preview = $this->findPreview($uuid);
            CleanupPreviewDeployment::run($preview, requestedBy: auth()->user());
            $this->dispatch('success', "Preview #{$preview->pull_request_id} deletion queued.");
        } catch (Throwable $exception) {
            handleError($exception, $this);
        }
    }

    public function saveDomains(string $uuid): void
    {
        try {
            $preview = $this->findPreview($uuid);
            $raw = trim((string) ($this->previewDomains[$uuid] ?? ''));
            $urls = $raw === '' ? [] : array_values(array_filter(array_map(trim(...), explode(',', $raw))));
            $routes = $urls === [] ? [] : UpdateNodeWorkloadDomains::routesFromUrls($preview, $urls);
            SaveWorkload::run($preview, ['domain_routes' => $routes], auth()->user());
            $this->fillSettings();
            $this->dispatch('success', "Domains of preview #{$preview->pull_request_id} saved.");
        } catch (Throwable $exception) {
            handleError($exception, $this);
        }
    }

    private function findPreview(string $uuid): KubernetesWorkload
    {
        return $this->workload->previews()->where('uuid', $uuid)->firstOrFail();
    }

    private function fillSettings(): void
    {
        $this->isPreviewDeploymentsEnabled = (bool) $this->workload->is_preview_deployments_enabled;
        $this->isPrDeploymentsPublicEnabled = (bool) $this->workload->is_pr_deployments_public_enabled;
        $this->useProductionValuesInPreviews = (bool) $this->workload->use_production_values_in_previews;
        $this->previewUrlTemplate = (string) ($this->workload->preview_url_template ?: KubernetesWorkload::DEFAULT_PREVIEW_URL_TEMPLATE);
        $this->previewTtlHours = $this->workload->preview_ttl_hours === null ? '' : (string) $this->workload->preview_ttl_hours;
        $this->previewDomains = $this->workload->previews()->get()->mapWithKeys(fn (KubernetesWorkload $preview): array => [
            $preview->uuid => implode(',', $preview->urls()),
        ])->all();
    }

    public function render(): View
    {
        return view('livewire.project.kubernetes-application.previews', [
            'previews' => $this->workload->previews()->with('cluster')->get(),
            'canUpdate' => auth()->user()->can('update', $this->workload),
            'canDeploy' => auth()->user()->can('deploy', $this->workload),
            'canDelete' => auth()->user()->can('delete', $this->workload),
        ]);
    }
}
