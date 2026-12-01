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

    public function status(): int
    {
        return match ($this) {
            self::Unauthorized, self::BadCredential => 401,
            self::Forbidden => 403,
            self::NotFound, self::UnknownCluster => 404,
            self::Conflict => 409,
            self::Expired => 410,
            self::TooLarge => 413,
            self::Invalid, self::Refused => 422,
            self::Busy => 429,
            self::Unreachable, self::KubelinkDown => 502,
        };
    }
}
