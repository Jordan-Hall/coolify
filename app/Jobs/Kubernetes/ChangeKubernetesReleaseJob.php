<?php

namespace App\Jobs\Kubernetes;

use App\Actions\Kubernetes\ActOnObject;
use App\Actions\Kubernetes\EditRelease;
use App\Models\KubernetesRevision;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Lets Helm upgrade a release, or take an upgrade back. It waits until the pods are ready. */
class ChangeKubernetesReleaseJob implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    /** A second run could undo what the first did. */
    public int $tries = 1;

    public int $timeout = 900;

    public bool $deleteWhenMissingModels = true;

    /**
     * @param  ?string  $values  None goes back to an earlier revision.
     * @param  ?string  $chart  The package of the chart.
     */
    public function __construct(public KubernetesRevision $edit, public ?string $values = null, public ?string $chart = null)
    {
        $this->onQueue('high');
    }

    public function handle(KubernetesGateway $gateway): void
    {
        $edit = $this->edit->refresh();
        $operation = $edit->operation;
        if (! $operation->isRunning()) {
            return;
        }
        $options = $operation->options;
        [$wide, $force] = [$options['wide'] ?? false, $options['force'] ?? false];
        try {
            $editor = $this->editor();
            $editor->requireStill($wide);
            $cluster = $editor->object->cluster;
            $revision = $this->values === null
                ? $gateway->rollbackRelease($cluster, $editor->ref, $options['revision'], $options['to'], $force, $wide)
                : $gateway->upgradeRelease($cluster, $editor->ref, $options['revision'], $this->values, $this->chart, $force, $wide)->revision;
        } catch (KubernetesException $exception) {
            $this->fails($exception->getMessage());

            return;
        }
        $edit->update(['after' => json_encode(['revision' => $revision])]);
        if ($operation->finish('finished')) {
            if ($edit->undo_of_id !== null) {
                KubernetesRevision::query()->whereKey($edit->undo_of_id)->update(['undone_at' => now()]);
            }
            KubernetesRevision::trim($edit->kubernetes_cluster_id, $edit->object_uid);
            ReconcileKubernetesInventoryJob::dispatch($cluster);
            ActOnObject::audit($operation);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $this->fails('Coolify could not go on with this. Look at the release before you try it again.');
    }

    private function editor(): EditRelease
    {
        $operation = $this->edit->operation;
        $user = $operation->user()->first();
        $object = $operation->cluster->objects()->where('uid', $operation->object_uid)->first();
        if (! kubernetesEnabled()) {
            throw new KubernetesException(ErrorCode::Refused, 'Kubernetes is switched off.');
        }
        if ($user === null || $object === null) {
            throw new KubernetesException(ErrorCode::Refused, $user === null ? 'Who started this is no longer here.' : 'The object is no longer in the cluster.');
        }
        $editor = EditRelease::for($user, (int) $operation->team_id, $object);
        if ($editor->ref->key() !== $this->edit->object_uid) {
            throw new KubernetesException(ErrorCode::Conflict, 'The object belongs to another release now.');
        }

        return $editor;
    }

    private function fails(string $message): void
    {
        $operation = $this->edit->operation;
        if ($operation->finish('failed', $message)) {
            ActOnObject::audit($operation, 'warning');
            ReconcileKubernetesInventoryJob::dispatch($operation->cluster);
        }
    }
}
