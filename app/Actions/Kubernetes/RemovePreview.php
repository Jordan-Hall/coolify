<?php

namespace App\Actions\Kubernetes;

use App\Models\KubernetesWorkload;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use RuntimeException;

/** Removes a Kubernetes pull request preview, its volumes and its dedicated preview namespace. */
final class RemovePreview
{
    public static function run(KubernetesWorkload $preview, ?User $requestedBy = null): void
    {
        if (! $preview->isPreview()) {
            throw new RuntimeException('Only a preview can be removed this way.');
        }
        if ($requestedBy !== null) {
            Gate::forUser($requestedBy)->authorize('delete', $preview);
        }
        if ($preview->deleting_at !== null) {
            return;
        }
        DeleteWorkload::run($preview, volumes: true);
    }
}
