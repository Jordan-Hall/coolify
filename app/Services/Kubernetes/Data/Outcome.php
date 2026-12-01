<?php

namespace App\Services\Kubernetes\Data;

enum Outcome: string
{
    case Created = 'created';
    case Changed = 'changed';
    case Unchanged = 'unchanged';
    case Failed = 'failed';
    /** An earlier manifest failed, so this one was not sent. */
    case Skipped = 'skipped';
    /** Its namespace or kind does not exist before the real run, so the cluster cannot check it. */
    case Unchecked = 'unchecked';
}
