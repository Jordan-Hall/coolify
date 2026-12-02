<?php

namespace App\Actions\Kubernetes;

use App\Enums\ApplicationDeploymentStatus as Status;
use App\Enums\CancelPreviousDeployments;
use App\Enums\KubernetesDeploymentStage as Stage;
use App\Jobs\Kubernetes\DeployKubernetesWorkloadJob;
use App\Models\KubernetesDeployment;
use App\Models\KubernetesWorkload;
use App\Models\User;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\Build\BuildPack;
use App\Services\Kubernetes\Deploy\Rollout;
use App\Services\Kubernetes\Deploy\WorkloadSpec;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use Illuminate\Support\Facades\DB;

/** The only way to change what runs of a workload. Who calls it has checked the policy of the workload. */
final class DeployWorkload
{
    private const array AUTOMATIC = ['api', 'webhook', 'mcp'];

    /** What brings no new version. */
    private const array LIFECYCLE = ['start', 'stop', 'restart'];

    /** Deploys the settings as they are now. */
    public static function deploy(KubernetesWorkload $workload, ?User $user, string $trigger = 'manual', ?string $image = null, ?string $commit = null, bool $force = false, CancelPreviousDeployments $cancelPrevious = CancelPreviousDeployments::NONE): KubernetesDeployment
    {
        if ($workload->desired_state !== 'running') {
            $workload->update(['desired_state' => 'running']);
        }

        // An image that somebody names is there already.
        $build = $image === null ? self::build($workload, $commit, $force) : [];

        return self::queue($workload, $user, $trigger, $workload->spec($image), $build + ['commit' => $commit, 'is_forced' => $force], $cancelPrevious);
    }

    /** The image of an earlier deployment, with the settings as they are now. */
    public static function rollback(KubernetesWorkload $workload, ?User $user, KubernetesDeployment $to): KubernetesDeployment
    {
        $kept = $workload->deployments()->where('status', Status::FINISHED)->latest('id')->limit(Rollout::KEPT)->get();
        if (! $kept->contains($to)) {
            throw new KubernetesException(ErrorCode::Refused, 'This deployment cannot be rolled back to.');
        }
        if ($workload->desired_state !== 'running') {
            $workload->update(['desired_state' => 'running']);
        }

        return self::queue($workload, $user, 'rollback', $workload->spec($to->spec['image']), ['commit' => $to->commit, 'build_hash' => $to->build_hash, 'rollback_of_id' => $to->id]);
    }

    public static function restart(KubernetesWorkload $workload, ?User $user): KubernetesDeployment
    {
        $workload->increment('restarts');

        return self::again($workload, $user, 'restart', 'running');
    }

    public static function start(KubernetesWorkload $workload, ?User $user): KubernetesDeployment
    {
        return self::again($workload, $user, 'start', 'running');
    }

    public static function stop(KubernetesWorkload $workload, ?User $user): KubernetesDeployment
    {
        return self::again($workload, $user, 'stop', 'stopped');
    }

    /** Stops a deployment. What ran before it goes on. */
    public static function cancel(KubernetesDeployment $deployment): void
    {
        DB::transaction(function () use ($deployment): void {
            $now = KubernetesDeployment::query()->lockForUpdate()->findOrFail($deployment->id);
            match (true) {
                ! $now->status->isActive() => throw new KubernetesException(ErrorCode::Refused, 'The deployment has ended.'),
                $now->active_workload_id === null => $now->update(['status' => Status::CANCELLED_BY_USER, 'message' => 'The deployment was stopped.', 'finished_at' => now()]),
                default => $now->update(['is_cancel_requested' => true]),
            };
        });
    }

    /** What was deployed last, with as many pods as it should have. Settings that were saved since wait for a deployment. */
    private static function again(KubernetesWorkload $workload, ?User $user, string $trigger, string $state): KubernetesDeployment
    {
        if ($state === 'stopped' && $workload->isAdopted() && ! $workload->adoption()->has('replicas')) {
            throw new KubernetesException(ErrorCode::Invalid, 'Coolify did not take over the number of pods, so it cannot stop them.');
        }
        $last = $workload->deployed() ?? throw new KubernetesException(ErrorCode::Refused, 'Deploy the application first.');
        $workload->update(['desired_state' => $state]);

        return self::queue($workload, $user, $trigger, self::scaled($workload, $last->spec, $state === 'stopped'), ['commit' => $last->commit, 'build_hash' => $last->build_hash]);
    }

    /** @return array<string, mixed> What the deployment makes before it starts pods. */
    private static function build(KubernetesWorkload $workload, ?string $commit, bool $force): array
    {
        if ($workload->build_pack === null) {
            return [];
        }
        $spec = $workload->buildSpec() ?? throw new KubernetesException(ErrorCode::Refused, 'Choose where the images of this application are stored.');
        if ($spec->pack->hasRepository() && (blank($spec->repository) || blank($spec->ref))) {
            throw new KubernetesException(ErrorCode::Refused, 'Choose the repository and the branch of this application.');
        }
        if ($spec->pack === BuildPack::Inline && blank($spec->dockerfile)) {
            throw new KubernetesException(ErrorCode::Refused, 'Enter the Dockerfile of this application.');
        }
        $on = $workload->cluster->buildsOn();
        if ($on->build_namespace === null) {
            throw new KubernetesException(ErrorCode::Refused, "Choose where {$on->name} builds images, in its settings.");
        }
        $commit = $spec->pack->hasRepository() && $commit !== 'HEAD' ? $commit : null;
        if ($commit !== null && preg_match('/\A([0-9a-f]{40}|[0-9a-f]{64})\z/', $commit) !== 1) {
            throw new KubernetesException(ErrorCode::Invalid, 'Give the whole commit.');
        }
        $commit ??= $spec->commit;

        return ['commit' => $commit, 'build' => ['commit' => $commit, 'isCacheDisabled' => $spec->isCacheDisabled || $force] + $spec->toArray(), 'build_hash' => $spec->hash($workload->secret_key)];
    }

    /** @param array<string, mixed> $spec */
    private static function scaled(KubernetesWorkload $workload, array $spec, bool $isStopped): WorkloadSpec
    {
        return WorkloadSpec::fromArray(['replicas' => $isStopped ? 0 : $workload->replicas, 'maxReplicas' => $isStopped ? null : $workload->max_replicas, 'restarts' => $workload->restarts] + $spec);
    }

    /** @return array<string, mixed> */
    private static function stored(WorkloadSpec $spec): array
    {
        return ['image' => $spec->image, 'spec' => ['maintenance' => null] + $spec->toArray(), 'spec_hash' => $spec->hash()];
    }

    /** @param array<string, mixed> $more */
    private static function queue(KubernetesWorkload $workload, ?User $user, string $trigger, WorkloadSpec $spec, array $more, CancelPreviousDeployments $cancelPrevious = CancelPreviousDeployments::NONE): KubernetesDeployment
    {
        if (! kubernetesEnabled()) {
            throw new KubernetesException(ErrorCode::Refused, 'Kubernetes is switched off.');
        }
        $namespace = app(KubernetesAccess::class)->deployable($workload->team_id, $workload->cluster, $workload->namespace);
        if ($namespace === null || $namespace->uid !== $workload->namespace_uid) {
            throw new KubernetesException(ErrorCode::Refused, "Applications of this team may not run in the namespace {$workload->namespace}.");
        }
        $problems = $spec->problems();
        if ($workload->isAdopted()) {
            (filled($workload->pre_deployment_command) || filled($workload->post_deployment_command)) && $problems[] = 'An adopted application has no deployment commands.';
            $trigger === 'rollback' && ! $workload->adoption()->has('image') && $problems[] = 'Coolify did not take over the image, so it cannot roll it back.';
        }
        if ($problems !== []) {
            throw new KubernetesException(ErrorCode::Invalid, implode(' ', $problems));
        }
        $deployment = DB::transaction(function () use ($workload, $user, $trigger, $spec, $more, $cancelPrevious): KubernetesDeployment {
            $now = KubernetesWorkload::withoutGlobalScopes()->lockForUpdate()->findOrFail($workload->id);
            if ($now->deleting_at !== null) {
                throw new KubernetesException(ErrorCode::Refused, 'The application is being deleted.');
            }
            $waiting = in_array($trigger, self::LIFECYCLE, true) ? $workload->deployments()->where('status', Status::QUEUED)->whereNull('active_workload_id')->whereNotIn('trigger', self::LIFECYCLE)->latest('id')->first() : null;
            if ($waiting !== null) {
                // Its pods are new anyway, and the version that somebody asked for is not lost.
                $waiting->update(self::stored(self::scaled($now, $waiting->spec, $trigger === 'stop')));

                return $waiting;
            }
            // One waits at most, and it is the newest.
            $workload->deployments()->where('status', Status::QUEUED)->whereNull('active_workload_id')
                ->update(['status' => Status::CANCELLED_BY_USER, 'message' => 'A newer deployment took its place.', 'finished_at' => now()]);

            // What nobody asked for by hand can give way, as long as it has changed nothing that serves.
            $isGivingWay = in_array($trigger, self::AUTOMATIC, true) && ($workload->is_auto_cancel_enabled || $cancelPrevious === CancelPreviousDeployments::BUILDING);
            $active = $isGivingWay ? $workload->active() : null;
            if ($active !== null && in_array($active->trigger, self::AUTOMATIC, true) && $active->stage->isBefore(Stage::Start)) {
                $active->update(['is_cancel_requested' => true]);
            }

            return $workload->deployments()->create($more + [
                'user_id' => $user?->id, 'trigger' => $trigger, ...self::stored($spec),
            ]);
        });
        auditLog('kubernetes.deployment.queued', [
            'resource' => 'kubernetes_workload', 'team_id' => $workload->team_id, 'workload_uuid' => $workload->uuid, 'deployment_uuid' => $deployment->uuid, 'trigger' => $trigger,
            'audit_description' => "Deployment of {$workload->name} ($trigger)",
        ]);
        self::startNext($workload);

        return $deployment->refresh();
    }

    /** Starts what waits, when nothing runs. */
    public static function startNext(KubernetesWorkload $workload): void
    {
        $deployment = DB::transaction(function () use ($workload): ?KubernetesDeployment {
            $now = KubernetesWorkload::withoutGlobalScopes()->lockForUpdate()->find($workload->id);
            $next = $workload->deployments()->active()->exists() ? null : $workload->deployments()->where('status', Status::QUEUED)->latest('id')->first();
            if ($now !== null && in_array($next?->trigger, self::LIFECYCLE, true) && ($last = $now->deployed()) !== null) {
                // Another version may have come while it waited.
                $next->update(['commit' => $last->commit, 'build_hash' => $last->build_hash] + self::stored(self::scaled($now, $last->spec, $next->trigger === 'stop')));
            }
            $next?->update(['active_workload_id' => $workload->id, 'heartbeat_at' => now()]);

            return $next;
        });
        if ($deployment !== null) {
            DeployKubernetesWorkloadJob::dispatch($deployment);
        }
    }
}
