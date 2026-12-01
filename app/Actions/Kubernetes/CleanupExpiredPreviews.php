<?php

namespace App\Actions\Kubernetes;

use App\Models\KubernetesWorkload;

/** Removes Kubernetes pull request previews whose expiry time has passed. */
final class CleanupExpiredPreviews
{
    public static function run(): int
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
                RemovePreview::run($preview);
                $removed++;
            });

        return $removed;
    }
}
