<?php

namespace App\Services\Kubernetes\Deploy;

use App\Actions\Kubernetes\ReconcileKubernetesInventory;
use App\Actions\Node\ReadImageArchitectures;
use App\Enums\ApplicationDeploymentStatus as Status;
use App\Enums\KubernetesDeploymentStage as Stage;
use App\Models\KubernetesCluster;
use App\Models\KubernetesDeployment;
use App\Models\KubernetesObject;
use App\Models\KubernetesVolume;
use App\Models\KubernetesWorkload;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\Access\NamespaceIdentity;
use App\Services\Kubernetes\Action;
use App\Services\Kubernetes\Build\BuildRun;
use App\Services\Kubernetes\Data\Container;
use App\Services\Kubernetes\Data\LogLine;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\Data\Outcome;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;
use App\Services\Kubernetes\Observability\ClusterNotificationService;
use App\Services\Kubernetes\Observability\SecurityScanService;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Brings a deployment to its end, one step at a time. A step that runs twice does the same as one, so a worker that
 * stops in the middle loses nothing. Old pods serve until new ones are ready, and go on when those never are.
 */
final class Rollout
{
    /** How many deployments a rollback can reach, with their Secrets. */
    public const int KEPT = 10;

    /** What leads to an application from outside. */
    private const array ENTRIES = ['Ingress'];

    /** What pods start with or are kept by. */
    private const array POD_NEEDS = ['Secret', 'ConfigMap', 'ServiceAccount', 'PodDisruptionBudget', 'HorizontalPodAutoscaler'];

    private const int MOST_HOURS = 3;

    /** As the progressDeadlineSeconds of a Deployment. */
    private const int SECONDS_STUCK = 600;

    /** What has the data of people. It is never removed here. */
    private const array DATA = ['PersistentVolumeClaim'];

    /** What has the ports of pods. */
    private const array PORTS = ['Service', 'NetworkPolicy'];

    private KubernetesWorkload $workload;

    private KubernetesCluster $cluster;

    private WorkloadRenderer $renderer;

    public function __construct(private KubernetesGateway $gateway, private KubernetesDeployment $deployment)
    {
        $this->workload = $deployment->workload;
        $this->cluster = $this->workload->cluster;
        $this->renderer = new WorkloadRenderer($deployment->workloadSpec());
    }

    /** @return bool Is there more to do? */
    public function step(): bool
    {
        if (! $this->deployment->status->isActive()) {
            return false;
        }
        if ($this->deployment->status === Status::QUEUED) {
            $this->deployment->update(['status' => Status::IN_PROGRESS, 'started_at' => now()]);
        }
        try {
            $this->requireAllowed();
        } catch (KubernetesException $exception) {
            return $this->isTemporary($exception) && ! $this->isLate() ? true : $this->end(Status::FAILED, $exception->getMessage());
        }
        // It puts the version before it back already, and a new look at the pods must not call that a success.
        if ($this->deployment->ending !== null) {
            return $this->stop($this->deployment->ending, $this->deployment->ending_message ?? '');
        }
        if ($this->deployment->is_cancel_requested) {
            return $this->stop(Status::CANCELLED_BY_USER, 'The deployment was stopped.');
        }
        if ($this->isLate()) {
            return $this->stop(Status::FAILED, 'The deployment is not done after '.self::MOST_HOURS.' hours.');
        }
        try {
            return match ($this->deployment->stage) {
                Stage::Build => $this->deployment->build === null ? $this->pin() : $this->build(),
                Stage::Checks => $this->check(),
                Stage::Migrate => $this->migrate(),
                Stage::Start, Stage::Switch, Stage::Drain => $this->roll(),
                Stage::Done => $this->complete(),
            };
        } catch (KubernetesException $exception) {
            // A cluster that does not answer may answer soon. Nothing changed that cannot wait.
            return $this->isTemporary($exception) ? true : $this->stop(Status::FAILED, $this->explain($exception));
        }
    }

    private function requireAllowed(): void
    {
        $workload = $this->workload;
        $namespace = app(KubernetesAccess::class)->deployable($workload->team_id, $this->cluster, $workload->namespace);
        if (! kubernetesEnabled() || $namespace === null || $namespace->uid !== $workload->namespace_uid) {
            throw new KubernetesException(ErrorCode::Refused, kubernetesEnabled() ? "Applications of this team may not run in the namespace {$workload->namespace}." : 'Kubernetes is switched off.');
        }
        NamespaceIdentity::require($this->cluster, $workload->namespace);
    }

    /** What a tag points to now is what runs, also on a server that gets a pod later, and after a rollback. */
    private function pin(): bool
    {
        $spec = $this->deployment->workloadSpec();
        if (! $this->isLifecycle() && ! str_contains($spec->image, '@') && ($this->workload->adoption()?->has('image') ?? true)) {
            $digest = app(ReadImageArchitectures::class)->digest($spec->image, $this->workload->registryLogin($spec->image));
            $this->deployment->line($digest === null ? "The registry did not tell the digest of {$spec->image}. The cluster pulls it by its tag." : "{$spec->image} is $digest.");
            $digest === null || $this->deployment->update(['spec' => ['image' => "{$spec->image}@$digest"] + $this->deployment->spec]);
        }

        return $this->next(Stage::Checks);
    }

    private function build(): bool
    {
        $run = new BuildRun($this->gateway, $this->deployment);
        if (! isset($this->deployment->build_state['image'])) {
            $image = $run->step();
            if ($image === null) {
                return true;
            }
            $spec = ['image' => $image] + $this->deployment->spec;
            $this->deployment->update(['image' => $image, 'spec' => $spec, 'spec_hash' => WorkloadSpec::fromArray($spec)->hash(), 'build_state' => ['image' => $image] + $this->deployment->build_state]);
        }
        $run->clean();

        return $this->next(Stage::Checks);
    }

    private function check(): bool
    {
        $spec = $this->deployment->workloadSpec();
        $problems = $spec->problems();
        if ($problems !== []) {
            return $this->stop(Status::FAILED, implode(' ', $problems));
        }
        $digest = str_contains($spec->image, '@sha256:') ? Str::after($spec->image, '@') : '';
        SecurityScanService::enforceDeployGate($this->workload, $digest, $spec->replicas);
        $taken = TakenDomains::of($this->workload, TakenDomains::inSpec($spec));
        if ($taken !== []) {
            return $this->stop(Status::FAILED, 'Another application of this cluster has the domain '.implode(', ', $taken).'.');
        }
        $manifests = $this->renderer->all();
        if ($this->workload->isAdopted()) {
            $this->write($this->unchanged(), dry: true);
            $this->deployment->line('The cluster accepts everything.');

            return $this->next(Stage::Migrate);
        }
        foreach ($manifests as $manifest) {
            $live = $this->read(ObjectRef::of($manifest));
            if ($live !== null && ! $this->isOurs($live)) {
                throw new KubernetesException(ErrorCode::Refused, "{$manifest['kind']} {$manifest['metadata']['name']} is already in the namespace, and not from this application. Choose another name, or adopt it.");
            }
        }
        foreach ($this->deployment->workloadSpec()->volumes as $volume) {
            $claim = $volume->claim === null ? null : $this->read(new ObjectRef('v1', 'PersistentVolumeClaim', $volume->claim, $this->workload->namespace));
            if ($volume->claim !== null) {
                $claimWorkload = $claim['metadata']['labels'][WorkloadRenderer::WORKLOAD] ?? null;
                $claimStack = $claim['metadata']['labels']['coolify.io/stack'] ?? null;
                $sameWorkload = $claimWorkload === null || $claimWorkload === $this->workload->uuid;
                $sameStack = $this->workload->kubernetes_stack_id !== null && $claimStack !== null && $claimStack === $this->workload->stack?->uuid;
                if ($claim === null || (! $sameWorkload && ! $sameStack)) {
                    throw new KubernetesException(ErrorCode::Refused, $claim === null ? "There is no claim {$volume->claim}." : "The claim {$volume->claim} belongs to another application.");
                }
            }
        }
        // Everything that the cluster would refuse, before anything changes.
        $wrong = array_filter($this->gateway->dryRun($this->cluster, $this->ready($manifests, $this->deployment->workloadSpec()), $this->deployment->is_forced), fn ($result): bool => $result->outcome === Outcome::Failed && ! $this->isScalingOnly($result->conflicts));
        if ($wrong !== []) {
            $first = reset($wrong);
            throw new KubernetesException($first->code ?? ErrorCode::Invalid, implode("\n", array_map(fn ($result): string => "{$result->object->kind} {$result->object->name}: {$result->error}", $wrong)), array_merge(...array_map(fn ($result): array => $result->conflicts, array_values($wrong))));
        }
        $this->deployment->line('The cluster accepts everything.');

        return $this->next(Stage::Migrate);
    }

    private function migrate(): bool
    {
        // Old pods have their old ports until the last one is gone.
        $before = $this->before();
        $this->apply($before === null ? $this->renderer->surroundings() : self::overlap($this->renderer->surroundings(), new WorkloadRenderer($before->workloadSpec()), $this->renderer));
        if (! $this->copy()) {
            return true;
        }
        $command = $this->workload->pre_deployment_command;

        return $this->isLifecycle() || blank($command) || $this->command('pre', $command) ? $this->next(Stage::Start) : true;
    }

    /** Fills the volumes of a clone, once. The pods start when they have their data. @return bool Is it done? */
    private function copy(): bool
    {
        $isDone = true;
        foreach ($this->copies() as $volume) {
            ['claim' => $name, 'uid' => $uid] = $volume->copy_of;
            $source = $this->read(new ObjectRef('v1', 'PersistentVolumeClaim', $name, $this->workload->namespace));
            if (($source['metadata']['uid'] ?? null) !== $uid) {
                throw new KubernetesException(ErrorCode::Refused, "The volume that {$volume->name} is a copy of is not there any more. Remove {$volume->name} and add a new one.");
            }
            $spec = array_find($this->deployment->workloadSpec()->volumes, fn (Volume $one): bool => $one->name === $volume->name);
            $job = $this->renderer->copyJob($this->jobName("copy{$volume->id}"), $spec, $name, self::MOST_HOURS * 3600);
            if ($this->once($job, "The copy of the volume {$volume->name}")) {
                $volume->forceFill(['copy_of' => null])->save();
                $this->remove(ObjectRef::of($job));
                $this->deployment->line("The volume {$volume->name} has its data.");
            } else {
                $isDone = false;
            }
        }

        return $isDone;
    }

    /** @return Collection<int, KubernetesVolume> Also what was detached since, because this deployment uses it. */
    private function copies(): Collection
    {
        $names = array_map(fn (Volume $volume): string => $volume->name, $this->deployment->workloadSpec()->volumes);

        return $this->workload->volumes()->whereNotNull('copy_of')->whereIn('name', $names)->orderBy('id')->get();
    }

    private function removeCopyJobs(): void
    {
        foreach ($this->copies() as $volume) {
            $this->removeJob("copy{$volume->id}");
        }
    }

    private function jobName(string $which): string
    {
        return substr($this->workload->object_name, 0, 40)."-$which-".substr(hash('sha256', $this->deployment->uuid), 0, 10);
    }

    private function roll(): bool
    {
        $live = $this->read($this->ref());
        if ($this->deployment->applied_generation === null) {
            $this->takeBackScaling();
            $this->workload->isAdopted() ? $this->write($this->unchanged()) : $this->apply([$this->renderer->deployment()]);
            $live = $this->read($this->ref());
            $this->deployment->update(['applied_generation' => $live['metadata']['generation'] ?? 0, 'progressed_at' => now()]);
            $this->deployment->line('New pods start.');
        }
        if ($live === null) {
            throw new KubernetesException(ErrorCode::NotFound, "The {$this->workload->object_kind} was removed from the cluster.");
        }
        $status = $live['status'] ?? [];
        [$wanted, $updated, $all, $available] = array_map(intval(...), $this->workload->object_kind === 'DaemonSet'
            ? [$status['desiredNumberScheduled'] ?? 0, $status['updatedNumberScheduled'] ?? 0, $status['currentNumberScheduled'] ?? 0, $status['numberAvailable'] ?? 0]
            : [$live['spec']['replicas'] ?? 1, $status['updatedReplicas'] ?? 0, $status['replicas'] ?? 0, $status['availableReplicas'] ?? 0]);
        if (($status['observedGeneration'] ?? 0) < ($live['metadata']['generation'] ?? 0)) {
            return true;
        }
        $old = max(0, $all - $updated);
        // Ready old pods are counted with the available ones.
        $serving = min($updated, max(0, $available - $old));
        $stage = match (true) {
            $serving === 0 && $wanted > 0 => Stage::Start,
            $serving < $wanted => Stage::Switch,
            default => Stage::Drain,
        };
        if ($serving !== $this->deployment->new_pods || $old !== $this->deployment->old_pods) {
            $this->deployment->update(['new_pods' => $serving, 'old_pods' => $old, 'progressed_at' => now()]);
            $this->deployment->line("$serving of $wanted new pods serve. $old old pods still run.");
        }
        $this->deployment->stage->isBefore($stage) && $this->next($stage);
        if ($updated >= $wanted && $all === $updated && $available >= $wanted) {
            // Known before the domains change, as a stop from then on keeps their guards.
            return $this->next(Stage::Done);
        }
        if ($live['spec']['paused'] ?? false) {
            return $this->stop(Status::FAILED, 'Someone paused the Deployment in the cluster.');
        }
        $progress = array_find($status['conditions'] ?? [], fn (array $condition): bool => $condition['type'] === 'Progressing');
        $replica = array_find($status['conditions'] ?? [], fn (array $condition): bool => $condition['type'] === 'ReplicaFailure' && $condition['status'] === 'True');
        // Only a Deployment tells by itself that it does not get on.
        $isStuck = $this->workload->object_kind !== 'Deployment' && $this->deployment->progressed_at?->diffInSeconds(now()) >= self::SECONDS_STUCK;
        if ($isStuck || ($progress['reason'] ?? null) === 'ProgressDeadlineExceeded') {
            return $this->stop(Status::FAILED, implode(' ', array_filter(['The new pods did not get ready in time.', $replica['message'] ?? null, ...$this->reasons($live['metadata']['uid'])])));
        }

        return true;
    }

    private function complete(): bool
    {
        // In every step, as a domain or its page may change while the command runs.
        $this->apply([...$this->renderer->traffic(), ...array_values(array_filter($this->renderer->surroundings(), fn (array $manifest): bool => in_array($manifest['kind'], self::PORTS, true)))]);
        $this->prune($this->deployment);
        $command = $this->workload->post_deployment_command;
        if (! $this->isLifecycle() && filled($command)) {
            try {
                if (! $this->command('post', $command)) {
                    return true;
                }
            } catch (KubernetesException $exception) {
                if ($this->isTemporary($exception)) {
                    throw $exception;
                }

                // The new pods serve already.
                return $this->end(Status::FINISHED, 'The deployment is done, but its post-deployment command failed. '.$exception->getMessage());
            }
        }

        return $this->end(Status::FINISHED, null);
    }

    /** Runs a command once: the cluster has one Job of this name. @return bool Is it done? */
    private function command(string $which, string $command): bool
    {
        return $this->once($this->renderer->job($this->jobName($which), $command, $this->workload->deployment_command_timeout), "The $which-deployment command");
    }

    /** @return bool Is the Job done? */
    private function once(array $manifest, string $what): bool
    {
        $name = $manifest['metadata']['name'];
        $job = $this->read(ObjectRef::of($manifest));
        if ($job === null) {
            $this->apply([$manifest]);
            $this->deployment->line("$what runs.");

            return false;
        }
        if (! $this->isOurs($job)) {
            throw new KubernetesException(ErrorCode::Refused, "Job $name is not from this application.");
        }
        $ended = array_find($job['status']['conditions'] ?? [], fn (array $condition): bool => in_array($condition['type'], ['Complete', 'Failed'], true) && $condition['status'] === 'True');
        if ($ended === null) {
            return false;
        }
        foreach ($this->output($job['metadata']['uid'], $name) as $line) {
            $this->deployment->line($line);
        }
        if ($ended['type'] === 'Failed') {
            throw new KubernetesException(ErrorCode::Refused, "$what failed. ".($ended['message'] ?? ''));
        }

        return true;
    }

    /** @return list<string> What the command wrote. A cluster that no longer has it does not stop the deployment. */
    private function output(string $uid, string $container): array
    {
        $lines = [];
        try {
            ReconcileKubernetesInventory::run($this->cluster);
            foreach ($this->cluster->objects()->pods()->where(['namespace' => $this->workload->namespace, 'owner_uid' => $uid])->get() as $pod) {
                $page = $this->gateway->logs($this->cluster, new Container($pod->namespace, $pod->name, $pod->uid, $pod->status['containers'][0]['name'] ?? $container), 1000);
                $lines = [...$lines, ...array_map(fn (LogLine $line): string => $line->text, $page->lines)];
            }
        } catch (KubernetesException $exception) {
            $lines[] = 'The output cannot be read. '.$exception->getMessage();
        }

        return $lines;
    }

    /** @return list<string> Why pods wait, as the cluster says it. */
    private function reasons(string $uid): array
    {
        ReconcileKubernetesInventory::run($this->cluster);

        return $this->cluster->objects()->pods()->where(['namespace' => $this->workload->namespace, 'root_uid' => $uid])->get()
            ->filter(fn ($pod): bool => ($pod->reason ?? null) !== null)->map(fn ($pod): string => "{$pod->name}: {$pod->reason}.")->unique()->take(5)->values()->all();
    }

    /** A failed deployment never takes the old pods with it: what ran before is asked for again. */
    private function stop(Status $status, string $message): bool
    {
        $this->deployment->update(['ending' => $status, 'ending_message' => $message] + ($this->deployment->ending === null ? ['progressed_at' => now()] : []));
        $before = $this->before();
        foreach ([fn () => $this->removeCopyJobs(), fn () => $this->deployment->build === null || new BuildRun($this->gateway, $this->deployment)->clean()] as $step) {
            try {
                $step();
            } catch (KubernetesException $exception) {
                if ($this->isTemporary($exception) && ! $this->isLate()) {
                    return true;
                }
            }
        }
        if ($before === null) {
            try {
                $this->withdraw();
            } catch (KubernetesException $exception) {
                if ($this->isTemporary($exception) && ! $this->isLate()) {
                    return true;
                }
                $message .= ' What it made could not be removed: '.$exception->getMessage();
            }
        }
        // Nothing has changed before this.
        if ($before !== null && ! $this->deployment->stage->isBefore($this->workload->isAdopted() ? Stage::Start : Stage::Migrate)) {
            $stricter = $this->guarded($before->workloadSpec());
            try {
                // Its domains ask for what the later version asked for already.
                $this->deployment->stage === Stage::Done && $this->keepGuards($before);
                $renderer = new WorkloadRenderer($before->workloadSpec());
                $this->removeJob('pre');
                $isMixed = ! $this->workload->isAdopted() && ! $this->deployment->stage->isBefore(Stage::Start);
                $this->apply([...$isMixed ? self::overlap($renderer->surroundings(), $renderer, $this->renderer) : $renderer->surroundings(), $renderer->deployment(), ...$renderer->traffic()], $before->workloadSpec());
                if ($isMixed && ! $this->isSettled() && $this->deployment->progressed_at?->diffInSeconds(now()) < self::SECONDS_STUCK) {
                    return true;
                }
                // A port that only the new version had stays open to nobody.
                $this->apply($renderer->surroundings(), $before->workloadSpec());
                $this->prune($before);
                $message .= ' The version before it is back.';
            } catch (KubernetesException $exception) {
                if ($this->isTemporary($exception) && ! $this->isLate()) {
                    return true;
                }
                $message .= ' The version before it could not be put back: '.$exception->getMessage();
                $failed = $this->workload->isAdopted() ? [] : $this->closeDoors($before, $stricter);
                $failed = [...$failed, ...$this->attempt([fn () => $this->keepGuards($before)])];
                if (array_any($failed, $this->isTemporary(...)) && ! $this->isLate()) {
                    return true;
                }
                $failed === [] || $message .= ' Who reaches its pods could not be put back: '.$failed[0]->getMessage();
            }
        }

        $this->restoreState($before);

        return $this->end($status, $message);
    }

    /** Are all pods of one version, as far as the cluster has told? */
    private function isSettled(): bool
    {
        $live = $this->read($this->ref());
        $status = $live['status'] ?? [];

        return $live === null || (($status['observedGeneration'] ?? 0) >= ($live['metadata']['generation'] ?? 0) && ($status['replicas'] ?? 0) === ($status['updatedReplicas'] ?? 0));
    }

    /** A first deployment that ends leaves its pods to look at, but no command at work, no domain and no open port. */
    private function withdraw(): void
    {
        $failed = $this->attempt([
            ...array_map(fn (array $manifest): \Closure => fn () => $this->close($manifest), $this->workload->isAdopted() ? [] : self::doors($this->renderer)),
            fn () => $this->removeJob('pre'),
            fn () => $this->removeJob('post'),
            ...array_map(fn (array $manifest): \Closure => fn () => $this->remove(ObjectRef::of($manifest)), $this->renderer->traffic()),
        ]);
        $failed === [] || throw (array_find($failed, $this->isTemporary(...)) ?? $failed[0]);
    }

    /**
     * Who reaches the pods is what the version before says, whichever pods run. What the later version guards stays guarded.
     *
     * @return list<KubernetesException>
     */
    private function closeDoors(KubernetesDeployment $before, ?WorkloadSpec $stricter): array
    {
        $spec = $before->workloadSpec();
        $old = new WorkloadRenderer($spec);
        $guarded = new WorkloadRenderer($stricter ?? $spec);
        $apply = fn (array $manifest): \Closure => fn () => $this->apply([$manifest], $spec);
        // What both versions have is no weaker now, even where it is refused.
        $isSame = fn (array $manifest): bool => in_array($manifest, $old->all(), false) && in_array($manifest, $this->renderer->all(), false);
        $doors = self::doors($old);
        [$failed, $isOpen] = $this->attemptEach($doors, $apply, $isSame);
        if ($isOpen) {
            $ports = array_filter([...$doors, ...self::doors($this->renderer)], fn (array $manifest): bool => ($manifest['spec']['type'] ?? '') === 'NodePort');
            $failed = [...$failed, ...$this->removeEach($ports)];
        }
        [$refused, $isOpen] = $stricter === null ? [[], true] : $this->attemptEach($guarded->entry(), $apply, $isSame);
        $failed = [...$failed, ...$refused];
        if ($isOpen) {
            // Better no domain than one without its password.
            $failed = [...$failed, ...$this->removeEach([...self::entries($this->renderer), ...self::entries($old)])];
        }

        return [...$failed, ...$this->attempt([fn () => $this->prune($before, $guarded)])];
    }

    /** Whatever renders the version from now on has the guards of the later one, and no domain where they cannot be. */
    private function keepGuards(KubernetesDeployment $before): void
    {
        if ($this->workload->isAdopted() || ($before->spec['ingress'] ?? null) === null) {
            return;
        }
        $stricter = $this->guarded($before->workloadSpec());
        // What the version says is how its objects are found, so they go first.
        $failed = $stricter === null ? $this->removeEach(self::entries(new WorkloadRenderer($before->workloadSpec()))) : [];
        $temporary = array_find($failed, $this->isTemporary(...));
        if ($temporary !== null && ! $this->isLate()) {
            throw $temporary;
        }
        // Also when an entry stays: a later restart must not bring back what it asked for.
        $before->update(['spec' => ['ingress' => $stricter?->toArray()['ingress']] + $before->spec]);
        $failed === [] || throw $failed[0];
    }

    /** The domains of one version with what the later one guards too, or null where the ingress cannot guard that. */
    private function guarded(WorkloadSpec $spec): ?WorkloadSpec
    {
        $asked = $this->deployment->workloadSpec()->ingress;
        $had = $spec->ingress;
        if ($had === null || $asked === null) {
            return $spec;
        }
        // A password that was changed may be one that somebody must not use any more.
        $password = $asked->basicAuth ?? $had->basicAuth;
        $addresses = self::inBoth($had->allowedIps, $asked->allowedIps);
        $isStricter = $password !== $had->basicAuth || $addresses !== $had->allowedIps;
        if ($addresses === null || ($isStricter && ! $had->isTraefik())) {
            return null;
        }
        $data = $spec->toArray();

        return WorkloadSpec::fromArray([...$data, 'ingress' => [...$data['ingress'], 'basicAuth' => $password, 'allowedIps' => $addresses]]);
    }

    /**
     * @param  list<string>  $one  Empty is every address.
     * @param  list<string>  $other
     * @return ?list<string> The addresses in both. Null is none.
     */
    private static function inBoth(array $one, array $other): ?array
    {
        if ($one === [] || $other === [] || $one === $other) {
            return $one === [] ? $other : $one;
        }
        $within = fn (array $ranges, array $of): array => array_filter($ranges, function (string $range) use ($of): bool {
            [$address, $bits] = [...explode('/', $range), null];
            $size = fn (?string $bits): int => (int) ($bits ?? (str_contains($address, ':') ? 128 : 32));

            return array_any($of, fn (string $wide): bool => IpUtils::checkIp($address, $wide) && $size($bits) >= $size(explode('/', $wide)[1] ?? null));
        });
        $both = array_values(array_unique([...$within($one, $other), ...$within($other, $one)]));

        return $both === [] ? null : $both;
    }

    /**
     * @param  list<array<string, mixed>>  $manifests
     * @param  \Closure(array<string, mixed>): \Closure  $apply
     * @param  \Closure(array<string, mixed>): bool  $isSame
     * @return array{list<KubernetesException>, bool} What failed, and whether something that matters was refused.
     */
    private function attemptEach(array $manifests, \Closure $apply, \Closure $isSame): array
    {
        $failed = [];
        $isOpen = false;
        foreach ($manifests as $manifest) {
            $refused = $this->attempt([$apply($manifest)]);
            $failed = [...$failed, ...$refused];
            $isOpen = $isOpen || ($refused !== [] && ! $isSame($manifest));
        }

        return [$failed, $isOpen];
    }

    /**
     * @param  array<array<string, mixed>>  $manifests
     * @return list<KubernetesException>
     */
    private function removeEach(array $manifests): array
    {
        return $this->attempt(array_map(fn (array $manifest): \Closure => fn () => $this->remove(ObjectRef::of($manifest)), array_values($manifests)));
    }

    /** @return list<array<string, mixed>> */
    private static function entries(WorkloadRenderer $renderer): array
    {
        return array_values(array_filter($renderer->entry(), fn (array $manifest): bool => in_array($manifest['kind'], self::ENTRIES, true)));
    }

    /** @param array<string, mixed> $manifest */
    private function close(array $manifest): void
    {
        $ref = ObjectRef::of($manifest);
        if ($manifest['kind'] === 'Service') {
            $manifest['spec']['type'] === 'NodePort' && $this->remove($ref);

            return;
        }
        $live = $this->read($ref);
        if ($live !== null && $this->isOurs($live)) {
            // The first rule is the environment's own.
            $manifest['spec']['ingress'] = array_slice($manifest['spec']['ingress'], 0, 1);
            $this->apply([$manifest]);
        }
    }

    /**
     * What decides who reaches the pods.
     *
     * @return list<array<string, mixed>>
     */
    private static function doors(WorkloadRenderer $renderer): array
    {
        return array_values(array_filter($renderer->surroundings(), fn (array $manifest): bool => in_array($manifest['kind'], ['NetworkPolicy', 'Service'], true)));
    }

    /**
     * Does each of them, whether or not another one fails, so that one refusal keeps no port open.
     *
     * @param  list<\Closure(): mixed>  $steps
     * @return list<KubernetesException>
     */
    private function attempt(array $steps): array
    {
        $failed = [];
        foreach ($steps as $step) {
            try {
                $step();
            } catch (KubernetesException $exception) {
                $failed[] = $exception;
            }
        }

        return $failed;
    }

    /** Whether it runs is what the version says that is back, unless somebody asked for something newer. */
    private function restoreState(?KubernetesDeployment $before): void
    {
        $isKnown = $before !== null && ($this->workload->adoption()?->has('replicas') ?? true);
        if ($isKnown && ! $this->workload->deployments()->where('status', Status::QUEUED)->where('id', '>', $this->deployment->id)->exists()) {
            $this->workload->update(['desired_state' => $before->workloadSpec()->replicas === 0 ? 'stopped' : 'running']);
        }
    }

    /**
     * The ports of two versions at once. One that both have stays as it is in the old one.
     *
     * @param  list<array>  $manifests
     * @return list<array>
     */
    private static function overlap(array $manifests, WorkloadRenderer $old, WorkloadRenderer $new): array
    {
        [$old, $new] = [$old->surroundings(), $new->surroundings()];

        return array_map(function (array $manifest) use ($old, $new): array {
            $same = fn (array $one): bool => $one['kind'] === $manifest['kind'] && $one['metadata']['name'] === $manifest['metadata']['name'];
            [$before, $after] = [array_find($old, $same), array_find($new, $same)];
            if ($before === null || $after === null) {
                return $manifest;
            }
            if ($manifest['kind'] === 'Service') {
                $manifest['spec']['ports'] = array_values(array_column($before['spec']['ports'], null, 'name') + array_column($after['spec']['ports'], null, 'name'));
            }
            if ($manifest['kind'] === 'NetworkPolicy') {
                $manifest['spec']['ingress'] = array_values(array_unique([...$before['spec']['ingress'], ...$after['spec']['ingress']], SORT_REGULAR));
            }

            return $manifest;
        }, $manifests);
    }

    private function end(Status $status, ?string $message): bool
    {
        $message === null || $this->deployment->line($message, $status === Status::FINISHED ? 'stdout' : 'stderr');
        $this->deployment->update(['status' => $status, 'message' => $message, 'finished_at' => now(), 'active_workload_id' => null]);
        $this->deployment->workload()->where('uuid', $this->workload->uuid)->update(['updated_at' => now()]);
        auditLog('kubernetes.deployment.'.$status->value, [
            'resource' => 'kubernetes_workload', 'team_id' => $this->workload->team_id, 'workload_uuid' => $this->workload->uuid, 'deployment_uuid' => $this->deployment->uuid,
            'audit_description' => "Deployment of {$this->workload->name}: {$status->value}",
        ], $status === Status::FAILED ? 'warning' : 'info');

        if ($status === Status::FINISHED || $status === Status::FAILED) {
            ClusterNotificationService::emit(
                $this->cluster,
                $status === Status::FINISHED ? 'deploy_succeeded' : 'deploy_failed',
                $status === Status::FINISHED ? 'info' : 'warning',
                "Deployment {$status->value}: {$this->workload->name}",
                (string) ($message ?? "Deployment {$this->deployment->uuid} {$status->value}."),
                ['workload_uuid' => $this->workload->uuid, 'deployment_uuid' => $this->deployment->uuid],
            );
        }

        return false;
    }

    private function next(Stage $stage): bool
    {
        $this->deployment->update(['stage' => $stage]);

        return true;
    }

    private function before(): ?KubernetesDeployment
    {
        return $this->workload->deployments()->where('status', Status::FINISHED)->where('id', '<', $this->deployment->id)->latest('id')->first();
    }

    /** Removes what earlier versions had and this one has not. What others made is never in it. */
    /** @param ?WorkloadRenderer $running Its pods may still run. Then what they start with and what guards them stays. */
    private function prune(KubernetesDeployment $stays, ?WorkloadRenderer $running = null): void
    {
        if ($this->workload->isAdopted()) {
            return;
        }
        $key = fn (array $manifest): string => "{$manifest['kind']}/{$manifest['metadata']['name']}";
        $versions = $this->workload->deployments()->where('id', '<=', $this->deployment->id)->latest('id')->limit(2 * self::KEPT + 5)->get();
        $kept = [];
        foreach ($versions->where('status', Status::FINISHED)->prepend($stays)->unique('id')->take(self::KEPT) as $version) {
            foreach (new WorkloadRenderer($version->workloadSpec())->all() as $manifest) {
                if ($version->is($stays) || ($manifest['kind'] === 'Secret' && ($manifest['immutable'] ?? false))) {
                    $kept[$key($manifest)] = true;
                }
            }
        }
        foreach ($running?->entry() ?? [] as $manifest) {
            $kept[$key($manifest)] = true;
        }
        $gone = [];
        foreach ($versions as $version) {
            foreach (new WorkloadRenderer($version->workloadSpec())->all() as $manifest) {
                if (! isset($kept[$key($manifest)]) && ! in_array($manifest['kind'], [...self::DATA, 'Deployment', ...$running === null ? [] : self::POD_NEEDS], true)) {
                    $gone[$key($manifest)] = ObjectRef::of($manifest);
                }
            }
        }
        // A domain that could not be taken away is in no version any more, and has no guard of one.
        $this->workload->cluster->objects()->where('namespace', $this->workload->namespace)->whereNull('owner_uid')->where(['api_version' => 'networking.k8s.io/v1', 'kind' => 'Ingress'])
            ->where('labels->'.WorkloadRenderer::WORKLOAD, $this->workload->uuid)
            ->each(function (KubernetesObject $object) use ($kept, &$gone): void {
                isset($kept["{$object->kind}/{$object->name}"]) || $gone["{$object->kind}/{$object->name}"] ??= $object->ref();
            });
        $failed = $this->attempt(array_map(fn (ObjectRef $ref): \Closure => fn () => $this->remove($ref), array_values($gone)));
        $failed === [] || throw (array_find($failed, $this->isTemporary(...)) ?? $failed[0]);
    }

    private function removeJob(string $which): void
    {
        $this->remove(new ObjectRef('batch/v1', 'Job', $this->jobName($which), $this->workload->namespace));
    }

    private function remove(ObjectRef $ref): void
    {
        $live = $this->read($ref);
        if ($live === null || ! $this->isOurs($live)) {
            return;
        }
        try {
            $this->gateway->act($this->cluster, $ref, $live['metadata']['uid'], Action::delete());
        } catch (KubernetesException $exception) {
            if ($exception->reason !== ErrorCode::NotFound) {
                throw $exception;
            }
        }
    }

    /** An autoscaler that goes would otherwise change the number of pods once more. */
    private function takeBackScaling(): void
    {
        if (! $this->workload->isAdopted() && $this->deployment->workloadSpec()->maxReplicas === null) {
            $this->remove(new ObjectRef('autoscaling/v2', 'HorizontalPodAutoscaler', $this->workload->object_name, $this->workload->namespace));
        }
    }

    /** @param list<array> $manifests */
    private function apply(array $manifests, ?WorkloadSpec $spec = null): void
    {
        $spec ??= $this->deployment->workloadSpec();
        $results = $this->gateway->apply($this->cluster, $this->ready($manifests, $spec), $this->deployment->is_forced && ! $this->workload->isAdopted());
        $failed = array_find($results, fn ($result): bool => $result->outcome === Outcome::Failed);
        if ($failed === null) {
            return;
        }
        if (! $this->workload->isAdopted() && $this->isScalingOnly($failed->conflicts)) {
            // Only the number of pods, which the autoscaler or a person changed since. The rest is not forced.
            $at = array_search($failed, $results, true);
            $forced = $this->gateway->apply($this->cluster, $this->ready([$manifests[$at]], $spec), true);
            if ($forced[0]->outcome !== Outcome::Failed) {
                $this->apply(array_slice($manifests, $at + 1), $spec);

                return;
            }
            $failed = $forced[0];
        }
        throw new KubernetesException($failed->code ?? ErrorCode::Invalid, "{$failed->object->kind} {$failed->object->name}: {$failed->error}", $failed->conflicts);
    }

    /**
     * An autoscaler decides the number of pods. To leave the field out would set it to one, so it is sent as it is.
     * A volume never gets smaller, also not when an earlier version comes back.
     *
     * @param  list<array>  $manifests
     * @return list<array>
     */
    private function ready(array $manifests, WorkloadSpec $spec): array
    {
        return $this->workload->isAdopted() ? $manifests : array_map(function (array $manifest) use ($spec): array {
            if ($manifest['kind'] === 'Deployment' && ! isset($manifest['spec']['replicas'])) {
                $live = $this->read($this->ref())['spec']['replicas'] ?? $spec->replicas;
                $manifest['spec']['replicas'] = max($spec->replicas, min($live, $spec->maxReplicas ?? $live));
            }
            if ($manifest['kind'] === 'PersistentVolumeClaim') {
                $live = $this->read(ObjectRef::of($manifest))['spec']['resources']['requests']['storage'] ?? null;
                if (Quantity::of($live) > Quantity::of($manifest['spec']['resources']['requests']['storage'])) {
                    $manifest['spec']['resources']['requests']['storage'] = $live;
                }
            }

            return $manifest;
        }, $manifests);
    }

    /** @param list<array{field: string, message: string}> $conflicts */
    private function isScalingOnly(array $conflicts): bool
    {
        return $conflicts !== [] && array_all($conflicts, fn (array $conflict): bool => $conflict['field'] === '.spec.replicas');
    }

    private function ref(): ObjectRef
    {
        return new ObjectRef('apps/v1', $this->workload->object_kind, $this->workload->object_name, $this->workload->namespace);
    }

    /** The version of an adopted object, when its taken fields are still as Coolify last left them. */
    private function unchanged(): string
    {
        $live = $this->read($this->ref());
        if ($live === null || $live['metadata']['uid'] !== $this->workload->adopted['uid'] || ! in_array($live['metadata']['labels'][WorkloadRenderer::WORKLOAD] ?? null, [null, $this->workload->uuid], true)) {
            throw new KubernetesException(ErrorCode::Refused, "The {$this->workload->object_kind} {$this->workload->object_name} that was adopted is no longer in the cluster, or belongs to another application.");
        }
        $before = $this->before();
        if ($before !== null && ! $this->deployment->is_forced) {
            // A worker that was lost after it wrote left the new version there, which is no change by somebody else.
            [$result, $isSame] = [null, false];
            foreach ([new WorkloadRenderer($before->workloadSpec()), $this->renderer] as $renderer) {
                [$answer] = $this->gateway->dryRun($this->cluster, [$renderer->deployment()]);
                $result ??= $answer;
                $isSame = $isSame || $answer->outcome === Outcome::Unchanged || ($answer->outcome === Outcome::Changed && $answer->before['spec'] == $answer->after['spec']);
            }
            if (! $isSame && $result->code !== null && $result->code !== ErrorCode::Conflict) {
                throw new KubernetesException($result->code, (string) $result->error);
            }
            if (! $isSame) {
                throw new KubernetesException(ErrorCode::Conflict, 'What Coolify adopted was changed outside of Coolify.', $result->conflicts);
            }
        }

        return (string) $live['metadata']['resourceVersion'];
    }

    /** Sends the taken fields of an adopted object. They are taken from the managers that the person saw, and from nobody else. */
    private function write(string $version, bool $dry = false): void
    {
        $manifest = $this->renderer->deployment();
        $send = fn (array $manifest, bool $force) => ($dry ? $this->gateway->dryRun($this->cluster, [$manifest], $force) : $this->gateway->apply($this->cluster, [$manifest], $force))[0];
        $result = $send($manifest, false);
        if ($result->outcome === Outcome::Failed && $result->conflicts !== [] && array_all($result->conflicts, $this->isTaken(...))) {
            // With the version, nothing that changed since the look at it is overwritten.
            $manifest['metadata']['resourceVersion'] = $version;
            $result = $send($manifest, true);
            if ($result->code === ErrorCode::Conflict && $result->conflicts === []) {
                throw new KubernetesException(ErrorCode::Busy, 'The object changes all the time.');
            }
        }
        if ($result->outcome === Outcome::Failed) {
            throw new KubernetesException($result->code ?? ErrorCode::Invalid, "{$result->object->kind} {$result->object->name}: {$result->error}", $result->conflicts);
        }
    }

    /** @param array{field: string, message: string} $conflict */
    private function isTaken(array $conflict): bool
    {
        $manager = FieldManagers::name($conflict['message']);

        return $this->workload->adoption()->covers($conflict['field'])
            && (in_array($manager, $this->workload->adopted['managers'], true) || ($this->deployment->is_forced && FieldManagers::isPerson($manager)));
    }

    private function read(ObjectRef $ref): ?array
    {
        try {
            return $this->gateway->read($this->cluster, $ref);
        } catch (KubernetesException $exception) {
            return $exception->reason === ErrorCode::NotFound ? null : throw $exception;
        }
    }

    private function isOurs(array $live): bool
    {
        return ($live['metadata']['labels'][WorkloadRenderer::WORKLOAD] ?? null) === $this->workload->uuid;
    }

    /** A start, stop or restart is no new version, so its commands do not run. */
    private function isLifecycle(): bool
    {
        return in_array($this->deployment->trigger, ['start', 'stop', 'restart'], true);
    }

    private function isLate(): bool
    {
        return $this->deployment->started_at->diffInHours(now()) >= self::MOST_HOURS;
    }

    private function isTemporary(KubernetesException $exception): bool
    {
        return in_array($exception->reason, [ErrorCode::Unreachable, ErrorCode::KubelinkDown, ErrorCode::Busy, ErrorCode::UnknownCluster], true);
    }

    private function explain(KubernetesException $exception): string
    {
        $fields = array_map(fn (array $conflict): string => "{$conflict['field']} ({$conflict['message']})", $exception->conflicts);

        return $exception->getMessage().($fields === [] ? '' : ' Something else changed: '.implode(', ', $fields).'. Deploy again and take the fields back, or leave them.');
    }
}
