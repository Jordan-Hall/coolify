<?php

namespace App\Jobs\Kubernetes;

use App\Actions\Kubernetes\DeployWorkload;
use App\Enums\ApplicationDeploymentStatus;
use App\Models\KubernetesDeployment;
use App\Services\Kubernetes\Deploy\Rollout;
use App\Services\Kubernetes\KubernetesGateway;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** Does one step of a deployment, and queues itself for the next. */
class DeployKubernetesWorkloadJob implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    private const int SECONDS_BETWEEN = 2;

    /** After this long without a step, a worker was lost. */
    private const int SECONDS_LOST = 900;

    public int $tries = 1;

    public int $timeout = 600;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public KubernetesDeployment $deployment)
    {
        $this->onQueue('high');
    }

    public function handle(KubernetesGateway $gateway): void
    {
        $deployment = $this->deployment;
        // The one that was picked up again, and a late first one, would otherwise do a step at the same time.
        $goesOn = Cache::lock(KubernetesDeployment::lockName($deployment->id), $this->timeout + 60)->get(function () use ($gateway, $deployment): ?bool {
            $deployment->refresh();
            if ($deployment->active_workload_id === null) {
                return null;
            }
            $deployment->update(['heartbeat_at' => now()]);

            return new Rollout($gateway, $deployment)->step();
        });
        match ($goesOn) {
            true => self::dispatch($deployment)->delay(self::SECONDS_BETWEEN),
            false => $this->deployment->refresh()->active_workload_id === null && DeployWorkload::startNext($deployment->workload),
            null => null,
        };
    }

    public function failed(?Throwable $exception): void
    {
        // Once more, so that the version before it comes back. When that breaks too, nothing is left to try.
        $isFirst = KubernetesDeployment::query()->whereKey($this->deployment->id)->whereNotNull('active_workload_id')->whereNull('ending')->update([
            'ending' => ApplicationDeploymentStatus::FAILED, 'ending_message' => 'Coolify could not go on with this.', 'heartbeat_at' => now(),
        ]);
        if ($isFirst > 0) {
            self::dispatch($this->deployment);

            return;
        }
        $ended = KubernetesDeployment::query()->whereKey($this->deployment->id)->whereNotNull('active_workload_id')->update([
            'status' => ApplicationDeploymentStatus::FAILED, 'active_workload_id' => null, 'finished_at' => now(),
            'message' => 'Coolify could not go on with this. Look at the application before you deploy it again.',
        ]);
        if ($ended > 0) {
            DeployWorkload::startNext($this->deployment->workload);
        }
    }

    /** Goes on with what a lost worker left. */
    public static function resume(): void
    {
        KubernetesDeployment::query()->active()->where('heartbeat_at', '<', now()->subSeconds(self::SECONDS_LOST))->each(function (KubernetesDeployment $deployment): void {
            $deployment->update(['heartbeat_at' => now()]);
            self::dispatch($deployment);
        });
    }
}
