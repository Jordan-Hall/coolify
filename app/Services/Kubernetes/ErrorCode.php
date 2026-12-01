<?php

namespace App\Services\Kubernetes;

/** Why something did not work. The values are those of kubelink (kubelink/src/error.rs). */
enum ErrorCode: string
{
    case Unauthorized = 'unauthorized';
    case UnknownCluster = 'unknown_cluster';
    case Invalid = 'invalid';
    case TooLarge = 'too_large';
    case Busy = 'busy';
    case Unreachable = 'unreachable';
    case BadCredential = 'bad_credential';
    case Forbidden = 'forbidden';
    case NotFound = 'not_found';
    case Conflict = 'conflict';
    case Expired = 'expired';
    case Refused = 'refused';
    /** Kubelink itself does not answer. */
    case KubelinkDown = 'kubelink_down';
}
