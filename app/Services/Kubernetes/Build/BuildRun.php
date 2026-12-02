<?php

namespace App\Services\Kubernetes\Build;

use App\Actions\Kubernetes\ReconcileKubernetesInventory;
use App\Actions\Node\Build\IssueNodeGitCredential;
use App\Actions\Node\Build\ResolveGitCommit;
use App\Enums\KubernetesDeploymentStage as Stage;
use App\Models\KubernetesCluster;
use App\Models\KubernetesDeployment;
use App\Models\KubernetesWorkload;
use App\Models\NodeWorkload;
use App\Services\Kubernetes\Action;
use App\Services\Kubernetes\Data\Container;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\Data\Outcome;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/** Makes the image of a deployment, one step at a time. A step that runs twice does the same as one. */
final class BuildRun
{
    private const int LINES = 1000;

    /** A container that waits for one of these has told why. */
    private const array STUCK = ['ErrImagePull', 'ImagePullBackOff', 'InvalidImageName', 'CreateContainerConfigError', 'CreateContainerError', 'RunContainerError'];

    private KubernetesWorkload $workload;

    public function __construct(private KubernetesGateway $gateway, private KubernetesDeployment $deployment)
    {
        $this->workload = $deployment->workload;
    }

    /** @return ?string The image, by its digest. Null while it is made. */
    public function step(): ?string
    {
        $spec = $this->spec();
        if ($spec->pack->hasRepository() && $spec->commit === null) {
            $spec = $this->resolve($spec);
        }
        $cluster = $this->claim();
        if ($cluster === null) {
            return null;
        }
        $this->requireNamespace($cluster);
        $renderer = $this->renderer($cluster, $spec);
        $job = $this->job($cluster, $renderer);
        if ($job === null) {
            if (isset($this->deployment->build_state['job'])) {
                throw new KubernetesException(ErrorCode::NotFound, 'The build was removed from the cluster.');
            }
            $this->apply($cluster, [$renderer->job()]);
            $job = $this->job($cluster, $renderer) ?? throw new KubernetesException(ErrorCode::NotFound, 'The build was removed from the cluster.');
        }
        if (! isset($this->deployment->build_state['job'])) {
            // The pod waits for these, and has no network before.
            $this->apply($cluster, $renderer->contents($this->credential($spec), $this->workload->buildLogin($spec->image) ?? '{"auths":{}}', $job['metadata']['uid']));
            $this->deployment->update(['build_state' => ['job' => $job['metadata']['uid'], 'logs' => []]]);
            $this->deployment->line("The build of {$spec->image} starts.");

            return null;
        }
        $ended = array_find($job['status']['conditions'] ?? [], fn (array $condition): bool => in_array($condition['type'], ['Complete', 'Failed'], true) && $condition['status'] === 'True');
        $pod = $this->pod($cluster, $job['metadata']['uid']);
        $pod === null || $this->readLogs($cluster, $pod);
        if ($ended === null) {
            $this->reportRefusal($cluster, $job['metadata']['uid'], $pod);

            return null;
        }
        if ($ended['type'] === 'Failed') {
            throw new KubernetesException(ErrorCode::Refused, ($ended['reason'] ?? '') === 'DeadlineExceeded'
                ? "The build did not end in {$cluster->build_timeout} seconds."
                : 'The build failed. '.$this->reason($pod, (string) ($ended['message'] ?? '')));
        }
        $message = array_find($pod['status']['containerStatuses'] ?? [], fn (array $status): bool => $status['name'] === 'build')['state']['terminated']['message'] ?? '';
        if (preg_match('/\Asha256:[0-9a-f]{64}\z/', trim((string) $message)) !== 1) {
            throw new KubernetesException(ErrorCode::Refused, 'The build did not tell what it made.');
        }
        $image = "{$spec->image}:{$this->tag()}@".trim($message);
        $this->deployment->line("The image is $image.");

        return $image;
    }

    /** Removes what a build needs, also when it is not done. */
    public function clean(): void
    {
        $cluster = $this->deployment->buildCluster;
        if ($cluster === null || $this->deployment->build_started_at === null) {
            return;
        }
        $renderer = $this->renderer($cluster, $this->spec());
        $job = $this->job($cluster, $renderer);
        if ($job !== null) {
            try {
                // What it needed goes with it.
                $this->gateway->act($cluster, ObjectRef::of($job), $job['metadata']['uid'], Action::delete());
            } catch (KubernetesException $exception) {
                $exception->reason === ErrorCode::NotFound || throw $exception;
            }
        }
        $this->deployment->update(['build_cluster_id' => null]);
    }

    private function spec(): BuildSpec
    {
        return BuildSpec::fromArray($this->deployment->build);
    }

    /** @return array{git_https_token?: string, git_ssh_private_key?: string} */
    private function credential(BuildSpec $spec): array
    {
        try {
            return $spec->pack->hasRepository() ? IssueNodeGitCredential::run(new NodeWorkload(['team_id' => $this->workload->team_id, 'github_app_id' => $spec->githubAppId, 'private_key_id' => $spec->privateKeyId])) : [];
        } catch (RuntimeException $exception) {
            throw new KubernetesException(ErrorCode::Refused, $exception->getMessage());
        }
    }

    private function resolve(BuildSpec $spec): BuildSpec
    {
        try {
            $commit = ResolveGitCommit::run((string) $spec->repository, (string) $spec->ref, $this->credential($spec));
        } catch (RuntimeException $exception) {
            throw $exception instanceof KubernetesException ? $exception : new KubernetesException(ErrorCode::Refused, $exception->getMessage());
        }
        $this->deployment->update(['commit' => $commit, 'build' => ['commit' => $commit] + $this->deployment->build]);
        $this->deployment->line("{$spec->ref} is the commit $commit.");

        return $this->spec();
    }

    /** One more build where as many as allowed run already waits. @return ?KubernetesCluster Where it runs. */
    private function claim(): ?KubernetesCluster
    {
        if ($this->deployment->build_started_at !== null) {
            return $this->deployment->buildCluster ?? throw new KubernetesException(ErrorCode::Refused, 'The cluster that made the image is not there any more.');
        }
        $cluster = $this->workload->cluster->buildsOn();
        $isFree = Cache::lock("kubernetes-builds:{$cluster->id}", 30)->block(10, function () use ($cluster): bool {
            $running = KubernetesDeployment::query()->active()->where('stage', Stage::Build)->where('build_cluster_id', $cluster->id)->whereNotNull('build_started_at')->count();
            $running < $cluster->concurrent_builds && $this->deployment->update(['build_cluster_id' => $cluster->id, 'build_started_at' => now()]);

            return $running < $cluster->concurrent_builds;
        });
        if (! $isFree && ! isset($this->deployment->build_state['waits'])) {
            $this->deployment->update(['build_state' => ['waits' => true]]);
            $this->deployment->line("Waits for a build that runs already. {$cluster->name} runs {$cluster->concurrent_builds} at a time.");
        }

        return $isFree ? $cluster : null;
    }

    /** It must be the namespace that an admin gave, as it lets pods do more than others do. */
    private function requireNamespace(KubernetesCluster $cluster): void
    {
        if ($cluster->build_namespace === null) {
            throw new KubernetesException(ErrorCode::Refused, "Choose where {$cluster->name} builds images, in its settings.");
        }
        $live = $this->read($cluster, new ObjectRef('v1', 'Namespace', $cluster->build_namespace));
        if ($live === null || ($live['metadata']['uid'] ?? null) !== $cluster->build_namespace_uid) {
            throw new KubernetesException(ErrorCode::Conflict, "The namespace {$cluster->build_namespace} is another one than the one that was chosen for builds. Save the settings of {$cluster->name} again.");
        }
    }

    private function renderer(KubernetesCluster $cluster, BuildSpec $spec): BuildRenderer
    {
        return new BuildRenderer($cluster, $spec, $this->deployment->uuid, $this->tag(), "cache-{$this->workload->uuid}");
    }

    private function tag(): string
    {
        return "{$this->workload->uuid}-".substr(hash('sha256', $this->deployment->uuid), 0, 12);
    }

    /** @return ?array<string, mixed> */
    private function job(KubernetesCluster $cluster, BuildRenderer $renderer): ?array
    {
        $job = $this->read($cluster, new ObjectRef('batch/v1', 'Job', $renderer->name(), (string) $cluster->build_namespace));
        if ($job !== null && ($job['metadata']['labels'][BuildRenderer::LABEL] ?? null) !== $this->deployment->uuid) {
            throw new KubernetesException(ErrorCode::Refused, "Job {$renderer->name()} is not from this deployment.");
        }

        return $job;
    }

    /** @return ?array<string, mixed> */
    private function pod(KubernetesCluster $cluster, string $jobUid): ?array
    {
        ReconcileKubernetesInventory::run($cluster);
        $pod = $cluster->objects()->pods()->where(['namespace' => $cluster->build_namespace, 'owner_uid' => $jobUid])->latest('id')->first();

        return $pod === null ? null : $this->read($cluster, new ObjectRef('v1', 'Pod', $pod->name, $pod->namespace));
    }

    /** What every container wrote since the last look. @param array<string, mixed> $pod */
    private function readLogs(KubernetesCluster $cluster, array $pod): void
    {
        $state = $this->deployment->build_state;
        foreach ([...$pod['status']['initContainerStatuses'] ?? [], ...$pod['status']['containerStatuses'] ?? []] as $status) {
            $name = $status['name'];
            // BuildKit tells the build container what it does, and its own log is for who runs the cluster.
            if ($name === 'buildkitd' || (! isset($status['state']['running']) && ! isset($status['state']['terminated']))) {
                continue;
            }
            try {
                $container = new Container($pod['metadata']['namespace'], $pod['metadata']['name'], $pod['metadata']['uid'], $name);
                $page = $this->gateway->logs($cluster, $container, self::LINES, $state['logs'][$name] ?? null);
            } catch (KubernetesException $exception) {
                if (in_array($exception->reason, [ErrorCode::NotFound, ErrorCode::Conflict, ErrorCode::Refused], true)) {
                    continue;
                }
                throw $exception;
            }
            if ($page->lines !== []) {
                $this->deployment->lines(array_map(fn ($line): string => $line->text, $page->lines));
                $state['logs'][$name] = $page->lines[count($page->lines) - 1]->time;
                $this->deployment->update(['build_state' => $state]);
            }
        }
    }

    /**
     * What keeps it from starting. A Job that gets no pod tells it in its events only.
     *
     * @param  ?array<string, mixed>  $pod
     */
    private function reportRefusal(KubernetesCluster $cluster, string $jobUid, ?array $pod): void
    {
        $state = $this->deployment->build_state;
        $waiting = array_find([...$pod['status']['initContainerStatuses'] ?? [], ...$pod['status']['containerStatuses'] ?? []], fn (array $status): bool => in_array($status['state']['waiting']['reason'] ?? null, self::STUCK, true));
        $message = match (true) {
            $pod === null => $cluster->events()->where('object_uid', $jobUid)->where('type', 'Warning')->latest('id')->value('message'),
            $waiting !== null => "{$waiting['name']}: {$waiting['state']['waiting']['reason']} ".($waiting['state']['waiting']['message'] ?? ''),
            default => array_find($pod['status']['conditions'] ?? [], fn (array $condition): bool => $condition['type'] === 'PodScheduled' && $condition['status'] === 'False')['message'] ?? null,
        };
        if (filled($message) && ($state['refusal'] ?? null) !== $message) {
            $this->deployment->update(['build_state' => ['refusal' => $message] + $state]);
            $this->deployment->line($message, 'stderr');
        }
    }

    /** @param ?array<string, mixed> $pod */
    private function reason(?array $pod, string $otherwise): string
    {
        foreach ([...$pod['status']['initContainerStatuses'] ?? [], ...$pod['status']['containerStatuses'] ?? []] as $status) {
            $ended = $status['state']['terminated'] ?? null;
            if ($ended !== null && ($ended['exitCode'] ?? 0) !== 0) {
                return ($ended['reason'] ?? '') === 'OOMKilled' ? "The step {$status['name']} needs more memory than it may use." : "The step {$status['name']} ended with {$ended['exitCode']}.";
            }
        }

        return filled($pod['status']['message'] ?? null) ? $pod['status']['message'] : $otherwise;
    }

    /** @param list<array<string, mixed>> $manifests */
    private function apply(KubernetesCluster $cluster, array $manifests): void
    {
        foreach ($this->gateway->apply($cluster, $manifests) as $result) {
            if ($result->outcome === Outcome::Failed) {
                throw new KubernetesException($result->code ?? ErrorCode::Invalid, "{$result->object->kind} {$result->object->name}: {$result->error}", $result->conflicts);
            }
        }
    }

    /** @return ?array<string, mixed> */
    private function read(KubernetesCluster $cluster, ObjectRef $ref): ?array
    {
        try {
            return $this->gateway->read($cluster, $ref);
        } catch (KubernetesException $exception) {
            return $exception->reason === ErrorCode::NotFound ? null : throw $exception;
        }
    }
}
