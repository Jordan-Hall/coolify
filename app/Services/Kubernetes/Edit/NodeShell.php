<?php

namespace App\Services\Kubernetes\Edit;

use App\Models\Server;

/** Runs a script as root on the server that is a node. */
class NodeShell
{
    public function run(Server $server, string $script): string
    {
        $shell = $server->isNonRoot() ? 'sudo sh' : 'sh';

        // In a pipe: a long script does not fit in one argument of a command.
        return (string) instant_remote_process(["printf %s '".base64_encode($script)."' | base64 -d | $shell"], $server, no_sudo: true);
    }
}
