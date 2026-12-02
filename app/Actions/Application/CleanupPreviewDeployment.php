<?php

namespace App\Actions\Application;

use App\Actions\Kubernetes\DeleteWorkload;
use App\Enums\ApplicationDeploymentStatus;
use App\Jobs\DeleteResourceJob;
use App\Jobs\SyncGithubDeploymentJob;
use App\Models\Application;
use App\Models\ApplicationDeploymentQueue;
use App\Models\ApplicationPreview;
use App\Models\KubernetesWorkload;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

class CleanupPreviewDeployment
{
    use AsAction;

    public string $jobQueue = 'high';

    /**
     * Clean up a PR preview deployment completely (Docker Application or KubernetesWorkload).
     *
     * This handles:
     * 1. Cancelling active deployments for the PR (QUEUED/IN_PROGRESS → CANCELLED_BY_USER)
     * 2. Killing helper containers by deployment_uuid
     * 3. Stopping/removing all running PR containers (or Kubernetes preview namespace & volumes)
     * 4. Dispatching DeleteResourceJob for thorough cleanup (volumes, networks, database records)
     *
     * This unifies the cleanup logic from GitHub webhook handler to be used across all providers.
     */
    public function handle(
        Application|KubernetesWorkload $application,
        ?int $pull_request_id = null,
        ?ApplicationPreview $preview = null,
        ?User $requestedBy = null,
    ): array {
        if ($application instanceof KubernetesWorkload) {
            return $this->cleanupKubernetesPreview($application, $pull_request_id, $requestedBy);
        }

        $pull_request_id ??= (int) ($preview?->pull_request_id ?? 0);
        $result = [
            'cancelled_deployments' => 0,
            'killed_containers' => 0,
            'status' => 'success',
        ];

        // GitHub must not show a closed pull request as deployed, also when the server is down.
        try {
            SyncGithubDeploymentJob::deactivatePullRequest($application, $pull_request_id);
        } catch (\Throwable $e) {
            \Log::warning("Failed to queue GitHub deployment deactivation for application {$application->id}: {$e->getMessage()}");
        }

        $server = $application->destination->server;

        if (! $server->isFunctional()) {
            return [
                ...$result,
                'status' => 'failed',
                'message' => 'Server is not functional',
            ];
        }

        // Step 1: Cancel all active deployments for this PR and kill helper containers
        $result['cancelled_deployments'] = $this->cancelActiveDeployments(
            $application,
            $pull_request_id,
            $server
        );

        if ($result['cancelled_deployments'] > 0) {
            try {
                next_after_cancel($server, $application);
            } catch (\Throwable $e) {
                \Log::warning("Failed to advance deployment queue after cleaning up preview for application {$application->id}: {$e->getMessage()}");
            }
        }

        // Step 2: Stop and remove all running PR containers
        $result['killed_containers'] = $this->stopRunningContainers(
            $application,
            $pull_request_id,
            $server
        );

        // Step 3: Find or use provided preview, then dispatch cleanup job for thorough cleanup
        if (! $preview) {
            $preview = ApplicationPreview::where('application_id', $application->id)
                ->where('pull_request_id', $pull_request_id)
                ->first();
        }

        if ($preview) {
            DeleteResourceJob::dispatch($preview);
        }

        return $result;
    }

    /** Removes expired Kubernetes pull request previews whose TTL has passed. */
    public static function cleanupExpiredKubernetesPreviews(): int
    {
        if (! kubernetesEnabled()) {
            return 0;
        }

        $removed = 0;
        KubernetesWorkload::withoutGlobalScopes()
            ->whereNotNull('preview_of_id')
            ->whereNull('deleting_at')
            ->whereNotNull('preview_expires_at')
            ->where('preview_expires_at', '<=', now())
            ->each(function (KubernetesWorkload $preview) use (&$removed): void {
                self::run($preview);
                $removed++;
            });

        return $removed;
    }

    /** @return array{cancelled_deployments: int, killed_containers: int, status: string} */
    private function cleanupKubernetesPreview(KubernetesWorkload $workload, ?int $pullRequestId, ?User $requestedBy): array
    {
        $preview = $workload->isPreview()
            ? $workload
            : ($pullRequestId !== null
                ? $workload->previews()->withoutGlobalScopes()->where('pull_request_id', $pullRequestId)->first()
                : null);

        if (! $preview instanceof KubernetesWorkload || ! $preview->isPreview()) {
            throw new RuntimeException('Only a preview can be removed this way.');
        }

        if ($requestedBy !== null) {
            Gate::forUser($requestedBy)->authorize('delete', $preview);
        }

        if ($preview->deleting_at === null) {
            DeleteWorkload::run($preview, volumes: true);
        }

        return [
            'cancelled_deployments' => 0,
            'killed_containers' => 0,
            'status' => 'success',
        ];
    }

    /**
     * Cancel all active (QUEUED/IN_PROGRESS) deployments for this PR.
     */
    private function cancelActiveDeployments(
        Application $application,
        int $pull_request_id,
        $server
    ): int {
        $activeDeployments = ApplicationDeploymentQueue::where('application_id', $application->id)
            ->where('pull_request_id', $pull_request_id)
            ->whereIn('status', [
                ApplicationDeploymentStatus::QUEUED->value,
                ApplicationDeploymentStatus::IN_PROGRESS->value,
            ])
            ->get();

        $cancelled = 0;
        foreach ($activeDeployments as $deployment) {
            try {
                // Mark deployment as cancelled
                $deployment->update([
                    'status' => ApplicationDeploymentStatus::CANCELLED_BY_USER->value,
                ]);
                $cancelled++;

                // Add cancellation log entry
                $deployment->addLogEntry('Deployment cancelled: Pull request closed.', 'stderr');

                // Try to kill helper container if it exists
                $this->killHelperContainer($deployment->deployment_uuid, $server);
            } catch (\Throwable $e) {
                \Log::warning("Failed to cancel deployment {$deployment->id}: {$e->getMessage()}");
            }
        }

        return $cancelled;
    }

    /**
     * Kill the helper container used during deployment.
     */
    private function killHelperContainer(string $deployment_uuid, $server): void
    {
        try {
            $escapedUuid = escapeshellarg($deployment_uuid);
            $checkCommand = "docker ps -a --filter name={$escapedUuid} --format '{{.Names}}'";
            $containerExists = instant_remote_process([$checkCommand], $server);

            if ($containerExists && str($containerExists)->trim()->isNotEmpty()) {
                instant_remote_process(["docker rm -f {$escapedUuid}"], $server);
            }
        } catch (\Throwable $e) {
            // Silently handle - container may already be gone
        }
    }

    /**
     * Stop and remove all running containers for this PR.
     */
    private function stopRunningContainers(
        Application $application,
        int $pull_request_id,
        $server
    ): int {
        $killed = 0;

        try {
            if ($server->isSwarm()) {
                $escapedStackName = escapeshellarg("{$application->uuid}-{$pull_request_id}");
                instant_remote_process(["docker stack rm {$escapedStackName}"], $server);
                $killed++;
            } else {
                $containers = getCurrentApplicationContainerStatus(
                    $server,
                    $application,
                    $pull_request_id
                );

                if ($containers->isNotEmpty()) {
                    foreach ($containers as $container) {
                        $containerName = data_get($container, 'Names');
                        if ($containerName) {
                            $escapedContainerName = escapeshellarg($containerName);
                            instant_remote_process(
                                ["docker rm -f {$escapedContainerName}"],
                                $server
                            );
                            $killed++;
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            \Log::warning("Error stopping containers for PR #{$pull_request_id}: {$e->getMessage()}");
        }

        return $killed;
    }
}
