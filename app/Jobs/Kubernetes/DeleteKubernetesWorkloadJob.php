<?php

namespace App\Jobs\Kubernetes;

use App\Models\KubernetesWorkload;
use App\Services\Kubernetes\Deploy\Removal;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** Deletes a workload when its deployment has ended. The row goes last, so what is left is never forgotten. */
class DeleteKubernetesWorkloadJob implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    private const int SECONDS_BETWEEN = 5;

    /** How long a cluster may not answer. */
    private const int MOST_MINUTES = 30;

    public int $tries = 1;

    public int $timeout = 600;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public KubernetesWorkload $workload)
    {
        $this->onQueue('high');
    }

    public function handle(KubernetesGateway $gateway): void
    {
        Cache::lock("kubernetes-workload-deletion:{$this->workload->id}", $this->timeout + 60)->get(function () use ($gateway): void {
            $workload = $this->workload->fresh();
            if ($workload?->deleting_at === null) {
                return;
            }
            $workload->touch();
            if ($workload->deployments()->whereNotNull('active_workload_id')->exists()) {
                self::dispatch($workload)->delay(self::SECONDS_BETWEEN);

                return;
            }
            try {
                new Removal($gateway, $workload)->run();
            } catch (KubernetesException $exception) {
                $isTemporary = in_array($exception->reason, [ErrorCode::Unreachable, ErrorCode::KubelinkDown, ErrorCode::Busy], true);
                $isTemporary && $workload->deleting_at->diffInMinutes(now()) < self::MOST_MINUTES
                    ? self::dispatch($workload)->delay(self::SECONDS_BETWEEN)
                    : self::giveUp($workload, $exception->getMessage());

                return;
            }
            auditLog('kubernetes.workload.deleted', [
                'resource' => 'kubernetes_workload', 'team_id' => $workload->team_id, 'workload_uuid' => $workload->uuid, 'audit_description' => "{$workload->name} deleted",
            ], 'warning');
            $workload->delete();
        });
    }

    public function failed(?Throwable $exception): void
    {
        $workload = $this->workload->fresh();
        $workload?->deleting_at !== null && self::giveUp($workload, 'Coolify could not go on with the deletion. Delete it again.');
    }

    /** Goes on with what a lost worker left. A release does not take this long. */
    public static function resume(): void
    {
        KubernetesWorkload::withoutGlobalScopes()->whereNotNull('deleting_at')->where('updated_at', '<', now()->subMinutes(15))->each(function (KubernetesWorkload $workload): void {
            $workload->isAdopted() ? self::giveUp($workload, 'Coolify could not go on with the release. Release it again.') : self::dispatch($workload);
        });
    }

    private static function giveUp(KubernetesWorkload $workload, string $message): void
    {
        $workload->update(['deleting_at' => null, 'deletion_message' => $message]);
    }
}
