<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** While Kubernetes is off nothing tells that it exists. Runs before the login. */
class EnsureKubernetesEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(kubernetesEnabled(), 404);

        return $next($request);
    }
}
