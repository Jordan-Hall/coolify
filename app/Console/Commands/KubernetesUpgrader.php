<?php

namespace App\Console\Commands;

use App\Models\InstanceSettings;
use App\Support\Kubernetes\Upgrade;
use Illuminate\Console\Command;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * The only pod of Coolify with a Kubernetes token. It starts the upgrade Job of the chart for a
 * requested version, and reports a Job that cannot report itself.
 */
class KubernetesUpgrader extends Command
{
    protected $signature = 'kubernetes:upgrader {--once : Check one time}';

    protected $description = 'Start the requested upgrades of Coolify';

    public function handle(): int
    {
        do {
            try {
                $this->check();
            } catch (Throwable $exception) {
                // The database and the API restart during an upgrade, so the next check tries again.
                $this->error($exception->getMessage());
            }
            if (! $this->option('once')) {
                Sleep::for(3)->seconds();
            }
        } while (! $this->option('once'));

        return self::SUCCESS;
    }

    private function check(): void
    {
        $upgrade = Upgrade::current();
        match ($upgrade?->status) {
            'requested' => $this->start($upgrade),
            'running', 'installing' => $this->watch($upgrade),
            default => null,
        };
    }

    private function start(Upgrade $upgrade): void
    {
        $version = $upgrade->target_version;
        // This pod has rights that the other pods do not have, so it trusts no value from the database.
        if (! Upgrade::isVersion($version)) {
            Upgrade::fail('The version is not valid.');

            return;
        }
        $current = (string) config('constants.coolify.version');
        if (preg_match('/\Av?\d+\.\d+/i', $version) && version_compare(ltrim($version, 'vV'), $current, '<')) {
            Upgrade::fail("Cannot downgrade from {$current} to {$version}.");

            return;
        }

        // strtr never replaces in a replacement, so a version such as 5.1__ID__ stays what was checked.
        $job = strtr(File::get(config('constants.kubernetes.upgrade_job_file')), [
            '__VERSION__' => $version,
            '__ID__' => (string) $upgrade->id,
        ]);
        // This pod runs for weeks, so it must not use cached settings.
        $job = $this->useRegistry($job, (string) InstanceSettings::query()->whereKey(0)->value('docker_registry_url'));
        $response = $this->api()->withBody($job, 'application/json')->post($this->path('batch/v1', 'jobs'));
        // 409: the Job exists, because an earlier attempt did not get the answer.
        if ($response->successful() || $response->status() === 409) {
            $upgrade->start();
        } elseif ($response->clientError() && $response->status() !== 429) {
            Upgrade::fail('Kubernetes refused the upgrade Job: '.$this->reason($response));
        } else {
            $this->error('The Kubernetes API does not answer: '.$this->reason($response));
        }
    }

    /** Both registries have the official image. Any other image exists only where the chart says. */
    private function useRegistry(string $job, string $registry): string
    {
        return in_array($registry, ['docker.io', 'ghcr.io'], true)
            ? preg_replace('~"(?:docker\.io|ghcr\.io)/coollabsio/coolify(?=[":])~', "\"{$registry}/coollabsio/coolify", $job)
            : $job;
    }

    private function watch(Upgrade $upgrade): void
    {
        $name = $this->job($upgrade);
        $response = $this->api()->get($this->path('batch/v1', "jobs/{$name}"));
        if ($response->notFound()) {
            $this->failUnlessFinished($upgrade, 'The upgrade Job does not exist anymore. Nobody knows if the upgrade is complete.');

            return;
        }
        $response->throw();

        $condition = collect($response->json('status.conditions', []))
            ->first(fn (array $condition) => $condition['status'] === 'True' && in_array($condition['type'], ['Failed', 'Complete'], true));
        if ($condition) {
            $this->failUnlessFinished($upgrade, 'The upgrade Job stopped without a result: '.($condition['message'] ?? $condition['type']));
        } elseif ($upgrade->status === 'running') {
            $this->watchStart($upgrade, $name);
        }
    }

    /** A pod without an image or a node never starts, so it cannot report that. */
    private function watchStart(Upgrade $upgrade, string $name): void
    {
        $response = $this->api()->get($this->path('v1', 'pods'), ['labelSelector' => "job-name={$name}"])->throw();
        $problem = null;
        foreach ($response->json('items', []) as $pod) {
            $problem ??= $this->startProblem($pod['status'] ?? []);
        }
        if ($problem === null) {
            // A download of the image can take longer than a status is valid.
            $upgrade->touch();
        } elseif ($upgrade->started_at?->lt(now()->subMinutes(Upgrade::PULL_MINUTES))) {
            $this->api()->delete($this->path('batch/v1', "jobs/{$name}").'?propagationPolicy=Background')->throw();
            Upgrade::fail("The new version cannot start, so nothing was changed. {$problem}");
        }
    }

    private function startProblem(array $status): ?string
    {
        foreach ([...($status['initContainerStatuses'] ?? []), ...($status['containerStatuses'] ?? [])] as $container) {
            $waiting = $container['state']['waiting'] ?? null;
            if ($waiting && ! in_array($waiting['reason'] ?? '', ['', 'ContainerCreating', 'PodInitializing'], true)) {
                return $waiting['reason'].': '.($waiting['message'] ?? '');
            }
        }
        foreach ($status['conditions'] ?? [] as $condition) {
            if ($condition['type'] === 'PodScheduled' && $condition['status'] === 'False') {
                return 'No node can run it: '.($condition['message'] ?? '');
            }
        }

        return null;
    }

    /** The Job can write its result between the two reads. */
    private function failUnlessFinished(Upgrade $upgrade, string $message): void
    {
        if (in_array($upgrade->refresh()->status, ['running', 'installing'], true)) {
            Upgrade::fail($message);
        }
    }

    private function job(Upgrade $upgrade): string
    {
        $job = json_decode(File::get(config('constants.kubernetes.upgrade_job_file')), true, flags: JSON_THROW_ON_ERROR);

        return str_replace('__ID__', (string) $upgrade->id, $job['metadata']['name']);
    }

    private function path(string $group, string $resource): string
    {
        return ($group === 'v1' ? '/api/v1' : "/apis/{$group}").'/namespaces/'.config('constants.kubernetes.namespace')."/{$resource}";
    }

    private function api(): PendingRequest
    {
        return Http::baseUrl(config('constants.kubernetes.api_url'))
            ->withToken(trim(File::get(config('constants.kubernetes.token_file'))))
            ->withOptions(['verify' => config('constants.kubernetes.ca_file')])
            ->timeout(20);
    }

    private function reason(Response $response): string
    {
        return (string) ($response->json('message') ?? "status {$response->status()}");
    }
}
