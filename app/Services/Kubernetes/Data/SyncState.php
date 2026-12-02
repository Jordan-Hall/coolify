<?php

namespace App\Services\Kubernetes\Data;

enum SyncState: string
{
    /** The first list did not finish. */
    case Syncing = 'syncing';
    case Live = 'live';
    /** The objects are the last known ones. They are not gone. */
    case Stale = 'stale';
    /** The credential may not read this resource. */
    case Denied = 'denied';
}
