<?php

namespace App\Http\Controllers;

use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesFilesystemService;
use App\Services\Kubernetes\TerminalTarget;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Streams a file, or a folder as .tar.gz, from a container in a pod to the browser. */
class KubernetesFileDownloadController extends FileBrowserDownloadController
{
    public function __invoke(string $token): StreamedResponse
    {
        /** @var array{user_id:int,team_id:int,cluster_uuid:string,identifier:string,through_tools:bool,path:string,is_dir:bool,name:string}|null $download */
        $download = Cache::pull(self::cacheKey("kubernetes:$token"));
        abort_unless(is_array($download) && $download['user_id'] === auth()->id(), 404);
        Gate::authorize('canAccessTerminal');
        abort_unless($download['team_id'] === currentTeam()->id, 403);
        try {
            $target = TerminalTarget::find(auth()->user(), $download['team_id'], $download['cluster_uuid'], $download['identifier']);
            $filesystem = new KubernetesFilesystemService($target, $download['through_tools']);
            // A file can grow on the way, and the browser is told one size.
            $left = $download['is_dir'] ? null : $filesystem->downloadInfo($download['path'])['size'];
            $filesystem->audit('download', $download['path']);
            $data = $filesystem->download($download['path'], $download['is_dir']);
        } catch (KubernetesException $exception) {
            abort(match ($exception->reason) {
                ErrorCode::NotFound => 404,
                ErrorCode::Forbidden => 403,
                default => 409,
            }, $exception->getMessage());
        } catch (RuntimeException $exception) {
            abort(409, $exception->getMessage());
        }

        return $this->stream($download['name'], function (callable $write) use ($data, $left): void {
            foreach ($data as $part) {
                $part = $left === null ? $part : substr($part, 0, $left);
                if ($part === '' || connection_aborted()) {
                    break;
                }
                $left = $left === null ? null : $left - strlen($part);
                $write($part);
            }
        }, $left === null ? [] : ['Content-Length' => (string) $left]);
    }
}
