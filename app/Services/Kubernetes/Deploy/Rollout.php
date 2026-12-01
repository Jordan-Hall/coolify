<?php

namespace App\Services\Kubernetes\Deploy;

use App\Actions\Kubernetes\ReconcileKubernetesInventory;
use App\Actions\Node\ReadImageArchitectures;
use App\Enums\KubernetesDeploymentStage as Stage;
use App\Enums\KubernetesDeploymentStatus as Status;
use App\Models\KubernetesCluster;
use App\Models\KubernetesDeployment;
use App\Models\KubernetesVolume;
use App\Models\KubernetesWorkload;
use App\Services\Access\AccessResolver;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\Access\NamespaceIdentity;
use App\Services\Kubernetes\Action;
use App\Services\Kubernetes\Data\Container;
use App\Services\Kubernetes\Data\LogLine;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\Data\Outcome;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;
use Illuminate\Support\Collection;

/**
 * Brings a deployment to its end, one step at a time. A step that runs twice does the same as one, so a worker that
 * stops in the middle loses nothing. Old pods serve until new ones are ready, and go on when those never are.
 */
final class Rollout
{
    /** How many deployments a rollback can reach, with their Secrets. */
    public const int KEPT = 10;

    private const int MOST_HOURS = 3;

    /** As the progressDeadlineSeconds of a Deployment. */
    private const int SECONDS_STUCK = 600;

    /** What has the data of people. It is never removed here. */
    private const array DATA = ['PersistentVolumeClaim'];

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
        if ($this->deployment->status === Status::Queued) {
            $this->deployment->update(['status' => Status::Running, 'started_at' => now()]);
        }
        try {
            $this->requireAllowed();
        } catch (KubernetesException $exception) {
            return $this->isTemporary($exception) && ! $this->isLate() ? true : $this->end(Status::Failed, $exception->getMessage());
        }
        // It puts the version before it back already, and a new look at the pods must not call that a success.
        if ($this->deployment->ending !== null) {
            return $this->stop($this->deployment->ending, $this->deployment->ending_message ?? '');
        }
        if ($this->deployment->is_cancel_requested) {
            return $this->stop(Status::Cancelled, 'The deployment was stopped.');
        }
        if ($this->isLate()) {
            return $this->stop(Status::Failed, 'The deployment is not done after '.self::MOST_HOURS.' hours.');
        }
        try {
            return match ($this->deployment->stage) {
                Stage::Build => $this->pin(),
                Stage::Checks => $this->check(),
                Stage::Migrate => $this->migrate(),
                Stage::Start, Stage::Switch, Stage::Drain => $this->roll(),
                Stage::Done => $this->complete(),
            };
        } catch (KubernetesException $exception) {
            // A cluster that does not answer may answer soon. Nothing changed that cannot wait.
            return $this->isTemporary($exception) ? true : $this->stop(Status::Failed, $this->explain($exception));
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

    private function check(): bool
    {
        $problems = $this->deployment->workloadSpec()->problems();
        if ($problems !== []) {
            return $this->stop(Status::Failed, implode(' ', $problems));
        }
        $taken = $this->takenHosts();
        if ($taken !== []) {
            return $this->stop(Status::Failed, 'Another application of this cluster has the domain '.implode(', ', $taken).'.');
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
            if ($volume->claim !== null && ($claim === null || ! in_array($claim['metadata']['labels'][WorkloadRenderer::WORKLOAD] ?? $this->workload->uuid, [$this->workload->uuid], true))) {
                throw new KubernetesException(ErrorCode::Refused, $claim === null ? "There is no claim {$volume->claim}." : "The claim {$volume->claim} belongs to another application.");
            }
        }
        // Everything that the cluster would refuse, before anything changes.
        $wrong = array_filter($this->gateway->dryRun($this->cluster, $this->ready($manifests), $this->deployment->is_forced), fn ($result): bool => $result->outcome === Outcome::Failed && ! $this->isScalingOnly($result->conflicts));
        if ($wrong !== []) {
            $first = reset($wrong);
            throw new KubernetesException($first->code ?? ErrorCode::Invalid, implode("\n", array_map(fn ($result): string => "{$result->object->kind} {$result->object->name}: {$result->error}", $wrong)), array_merge(...array_map(fn ($result): array => $result->conflicts, array_values($wrong))));
        }
        $this->deployment->line('The cluster accepts everything.');

        return $this->next(Stage::Migrate);
    }

    private function migrate(): bool
    {
        $this->apply($this->renderer->surroundings());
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

    /** @return Collection<int, KubernetesVolume> */
    private function copies(): Collection
    {
        $names = array_map(fn (Volume $volume): string => $volume->name, $this->deployment->workloadSpec()->volumes);

        return $this->workload->volumes()->attached()->whereNotNull('copy_of')->whereIn('name', $names)->orderBy('id')->get();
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
            $this->apply($this->renderer->traffic());

            return $this->next(Stage::Done);
        }
        if ($live['spec']['paused'] ?? false) {
            return $this->stop(Status::Failed, 'Someone paused the Deployment in the cluster.');
        }
        $progress = array_find($status['conditions'] ?? [], fn (array $condition): bool => $condition['type'] === 'Progressing');
        $replica = array_find($status['conditions'] ?? [], fn (array $condition): bool => $condition['type'] === 'ReplicaFailure' && $condition['status'] === 'True');
        // Only a Deployment tells by itself that it does not get on.
        $isStuck = $this->workload->object_kind !== 'Deployment' && $this->deployment->progressed_at?->diffInSeconds(now()) >= self::SECONDS_STUCK;
        if ($isStuck || ($progress['reason'] ?? null) === 'ProgressDeadlineExceeded') {
            return $this->stop(Status::Failed, implode(' ', array_filter(['The new pods did not get ready in time.', $replica['message'] ?? null, ...$this->reasons($live['metadata']['uid'])])));
        }

        return true;
    }

    private function complete(): bool
    {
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
                return $this->end(Status::Finished, 'The deployment is done, but its post-deployment command failed. '.$exception->getMessage());
            }
        }

        return $this->end(Status::Finished, null);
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
        $this->deployment->update(['ending' => $status, 'ending_message' => $message]);
        $before = $this->before();
        try {
            $this->removeCopyJobs();
        } catch (KubernetesException $exception) {
            if ($this->isTemporary($exception) && ! $this->isLate()) {
                return true;
            }
        }
        // Nothing has changed before this.
        if ($before !== null && ! $this->deployment->stage->isBefore($this->workload->isAdopted() ? Stage::Start : Stage::Migrate)) {
            try {
                $this->removeJob('pre');
                $renderer = new WorkloadRenderer($before->workloadSpec());
                $this->apply([...$renderer->surroundings(), $renderer->deployment(), ...$renderer->traffic()]);
                $this->prune($before);
                $message .= ' The version before it is back.';
            } catch (KubernetesException $exception) {
                if ($this->isTemporary($exception) && ! $this->isLate()) {
                    return true;
                }
                $message .= ' The version before it could not be put back: '.$exception->getMessage();
            }
        }

        return $this->end($status, $message);
    }

    private function end(Status $status, ?string $message): bool
    {
        $message === null || $this->deployment->line($message, $status === Status::Finished ? 'stdout' : 'stderr');
        $this->deployment->update(['status' => $status, 'message' => $message, 'finished_at' => now(), 'active_workload_id' => null]);
        $this->deployment->workload()->where('uuid', $this->workload->uuid)->update(['updated_at' => now()]);
        auditLog('kubernetes.deployment.'.$status->value, [
            'resource' => 'kubernetes_workload', 'team_id' => $this->workload->team_id, 'workload_uuid' => $this->workload->uuid, 'deployment_uuid' => $this->deployment->uuid,
            'audit_description' => "Deployment of {$this->workload->name}: {$status->value}",
        ], $status === Status::Failed ? 'warning' : 'info');

        return false;
    }

    private function next(Stage $stage): bool
    {
        $this->deployment->update(['stage' => $stage]);

        return true;
    }

    private function before(): ?KubernetesDeployment
    {
        return $this->workload->deployments()->where('status', Status::Finished)->where('id', '<', $this->deployment->id)->latest('id')->first();
    }

    /** Removes what earlier versions had and this one has not. What others made is never in it. */
    private function prune(KubernetesDeployment $stays): void
    {
        if ($this->workload->isAdopted()) {
            return;
        }
        $key = fn (array $manifest): string => "{$manifest['kind']}/{$manifest['metadata']['name']}";
        $versions = $this->workload->deployments()->where('id', '<=', $this->deployment->id)->latest('id')->limit(2 * self::KEPT + 5)->get();
        $kept = [];
        foreach ($versions->where('status', Status::Finished)->prepend($stays)->unique('id')->take(self::KEPT) as $version) {
            foreach (new WorkloadRenderer($version->workloadSpec())->all() as $manifest) {
                if ($version->is($stays) || ($manifest['kind'] === 'Secret' && ($manifest['immutable'] ?? false))) {
                    $kept[$key($manifest)] = true;
                }
            }
        }
        $gone = [];
        foreach ($versions as $version) {
            foreach (new WorkloadRenderer($version->workloadSpec())->all() as $manifest) {
                if (! isset($kept[$key($manifest)]) && ! in_array($manifest['kind'], [...self::DATA, 'Deployment'], true)) {
                    $gone[$key($manifest)] = ObjectRef::of($manifest);
                }
            }
        }
        foreach ($gone as $ref) {
            $this->remove($ref);
        }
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
    private function apply(array $manifests): void
    {
        $results = $this->gateway->apply($this->cluster, $this->ready($manifests), $this->deployment->is_forced && ! $this->workload->isAdopted());
        $failed = array_find($results, fn ($result): bool => $result->outcome === Outcome::Failed);
        if ($failed === null) {
            return;
        }
        if (! $this->workload->isAdopted() && $this->isScalingOnly($failed->conflicts)) {
            // Only the number of pods, which the autoscaler or a person changed since. The rest is not forced.
            $at = array_search($failed, $results, true);
            $forced = $this->gateway->apply($this->cluster, $this->ready([$manifests[$at]]), true);
            if ($forced[0]->outcome !== Outcome::Failed) {
                $this->apply(array_slice($manifests, $at + 1));

                return;
            }
            $failed = $forced[0];
        }
        throw new KubernetesException($failed->code ?? ErrorCode::Invalid, "{$failed->object->kind} {$failed->object->name}: {$failed->error}", $failed->conflicts);
    }

    /**
     * An autoscaler decides the number of pods. To leave the field out would set it to one, so it is sent as it is.
     *
     * @param  list<array>  $manifests
     * @return list<array>
     */
    private function ready(array $manifests): array
    {
        return $this->workload->isAdopted() ? $manifests : array_map(function (array $manifest): array {
            if ($manifest['kind'] === 'Deployment' && ! isset($manifest['spec']['replicas'])) {
                $spec = $this->deployment->workloadSpec();
                $live = $this->read($this->ref())['spec']['replicas'] ?? $spec->replicas;
                $manifest['spec']['replicas'] = max($spec->replicas, min($live, $spec->maxReplicas ?? $live));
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
            [$result] = $this->gateway->dryRun($this->cluster, [new WorkloadRenderer($before->workloadSpec())->deployment()]);
            $isSame = $result->outcome === Outcome::Unchanged || ($result->outcome === Outcome::Changed && $result->before['spec'] == $result->after['spec']);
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

    /** @return list<string> The domains that other applications of any team have in this cluster. */
    private function takenHosts(): array
    {
        $routes = $this->deployment->workloadSpec()->routes;
        if ($routes === []) {
            return [];
        }
        $others = app(AccessResolver::class)->withoutVisibilityScope(fn () => KubernetesWorkload::query()->where('kubernetes_cluster_id', $this->cluster->id)->whereKeyNot($this->workload->id)->get());

        // Applications of one team may share a domain by path. Those of two teams may not.
        $isTaken = fn (Route $route): bool => $others->contains(fn (KubernetesWorkload $other): bool => array_any(
            $other->domain_routes ?? [],
            fn (array $theirs): bool => strtolower($theirs['host']) === strtolower($route->host)
                && ($other->team_id !== $this->workload->team_id || rtrim($theirs['path'] ?? '/', '/') === rtrim($route->path, '/')),
        ));

        return array_values(array_unique(array_map(fn (Route $route): string => $route->host, array_filter($routes, $isTaken))));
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
