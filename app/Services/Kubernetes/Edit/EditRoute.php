<?php

namespace App\Services\Kubernetes\Edit;

/** Where a change of an object has to be made, so that nothing puts the old state back. */
enum EditRoute: string
{
    /** The object at the top of the chain. Nothing writes it but people. */
    case Direct = 'direct';
    /** The resource that an operator makes the objects from. */
    case Operator = 'operator';
    /** The values of a Helm release. */
    case Helm = 'helm';
    /** The repository that Argo CD or Flux follows. */
    case Git = 'git';
    /** An application that Coolify deploys. */
    case Application = 'application';
    /** A file on a server, that only its kubelet reads. */
    case StaticPod = 'static_pod';

    /** Does a direct change last only until the owner writes the object again? */
    public function isTemporary(): bool
    {
        return in_array($this, [self::Helm, self::Git], true);
    }
}
