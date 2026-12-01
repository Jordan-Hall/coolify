<?php

namespace App\Services\Kubernetes\Deploy;

/** Storage that stays when the pods of a workload go. */
final readonly class Volume
{
    /**
     * @param  bool  $isShared  Pods on different servers may write it at the same time.
     * @param  ?string  $claim  A claim that something else made. It is used and never changed.
     */
    public function __construct(
        public string $name,
        public string $path,
        public string $size = '1Gi',
        public ?string $class = null,
        public bool $isShared = false,
        public bool $isReadOnly = false,
        public ?string $claim = null,
    ) {}
}
