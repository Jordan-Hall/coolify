<?php

namespace App\Services\Kubernetes;

use App\Exceptions\ContainerShellUnavailableException;
use App\Models\LocalFileVolume;
use App\Services\ContainerFilesystemService;
use App\Services\FileDownloadStorageService;
use App\Services\Kubernetes\Data\CommandResult;
use App\Services\Kubernetes\Data\Container;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** The files of a container in a pod. An image without a shell is read through its debug container. */
class KubernetesFilesystemService extends ContainerFilesystemService
{
    private ?Container $tools = null;

    /** @var list<string> What may not be a link, for the command that is being made. */
    private array $paths = [];

    /**
     * @param  bool  $throughTools  Reach the files from the debug container, through /proc/1/root.
     * @param  ?string  $readOnly  Why nothing may be changed.
     */
    public function __construct(private TerminalTarget $target, private bool $throughTools = false, private ?string $readOnly = null) {}

    public function list(string $path): array
    {
        return $this->parseListing($this->execute($this->buildListCommand($path)));
    }

    public function read(string $path): string
    {
        $unreadable = fn () => new RuntimeException('File is not editable (binary or too large).');
        $this->audit('read', $path);
        $info = $this->downloadInfo($path);
        if ($info['isDir'] || $info['size'] > LocalFileVolume::MAX_CONTENT_SIZE) {
            throw $unreadable();
        }
        $content = '';
        foreach ($this->download($path, false) as $part) {
            $content .= $part;
            if (strlen($content) > LocalFileVolume::MAX_CONTENT_SIZE) {
                throw $unreadable();
            }
        }
        if (str_contains($content, "\0") || ! mb_check_encoding($content, 'UTF-8')) {
            throw $unreadable();
        }

        return $content;
    }

    public function write(string $path, string $content): void
    {
        $this->writeViaUpload($path, $content);
    }

    /** The whole file arrives in the container before the old one changes, which keeps its owner and permissions. */
    public function upload(string $localTmpPath, string $destPath): void
    {
        $this->change('upload', $destPath);
        $destination = $this->escapePath($destPath, 'upload path');
        $folder = $this->escapePath(dirname($destPath), 'upload path');
        $staged = trim((string) $this->execute($this->dockerExecShell("mktemp $folder/.coolify-XXXXXX 2>/dev/null || mktemp")));
        if (! preg_match('#^/[^\s]+\.?[A-Za-z0-9]+$#D', $staged)) {
            throw new RuntimeException('The container has no place for the file.');
        }
        $quoted = escapeshellarg($staged);
        $input = fopen($localTmpPath, 'rb');
        if ($input === false) {
            throw new RuntimeException('The uploaded file is not there any more.');
        }
        try {
            $size = trim($this->output($this->gateway()->copyIn($this->target->pod->cluster, $this->container(), ['sh', '-c', "cat > $quoted && wc -c < $quoted"], $input)));
            if ($size !== (string) fstat($input)['size']) {
                throw new RuntimeException('The container did not get all of the file.');
            }
            $this->execute($this->dockerExecShell("cat $quoted > $destination"));
        } finally {
            fclose($input);
            // What went wrong before matters more than what is left over.
            rescue(fn () => $this->raw("rm -f $quoted"), report: false);
        }
    }

    public function makeDirectory(string $path): void
    {
        $this->change('make-directory', $path);
        parent::makeDirectory($path);
    }

    public function createFile(string $path): void
    {
        $this->change('create', $path);
        parent::createFile($path);
    }

    public function chmod(string $path, string $mode): void
    {
        $this->change('chmod', $path, ['mode' => $this->normalizeMode($mode)]);
        parent::chmod($path, $mode);
    }

    public function rename(string $from, string $to): void
    {
        $this->change('rename', $from, ['to' => $to]);
        parent::rename($from, $to);
    }

    public function delete(string $path): void
    {
        $this->change('delete', $path);
        parent::delete($path);
    }

    public function buildRenameCommand(string $from, string $to): string
    {
        return $this->dockerExecShell('mv -- '.$this->escapeItself($from, 'rename source').' '.$this->escapeItself($to, 'rename target'));
    }

    public function buildDeleteCommand(string $path): string
    {
        return $this->dockerExecShell('rm -rf -- '.$this->escapeItself($path, 'delete path'));
    }

    public function downloadInfo(string $path): array
    {
        $info = parent::downloadInfo($path);
        if ($info['isDir']) {
            $this->execute($this->dockerExecShell("command -v tar >/dev/null || { echo 'The container has no tar, which folders need.' >&2; exit 1; }"));
        }

        return $info;
    }

    public function buildDownloadCommand(string $path, bool $isDir): string
    {
        $escaped = $this->escapePath($path, 'download path');

        return $this->dockerExecShell($isDir ? "tar czf - -C $escaped ." : "cat -- $escaped");
    }

    /**
     * Starts at once, so a refusal comes before the first byte.
     *
     * @return iterable<string>
     */
    public function download(string $path, bool $isDir): iterable
    {
        return $this->gateway()->copyOut($this->target->pod->cluster, $this->container(), ['sh', '-c', $this->buildDownloadCommand($path, $isDir)]);
    }

    public function streamDownload(string $path, bool $isDir, callable $write): void
    {
        foreach ($this->download($path, $isDir) as $part) {
            if (connection_aborted()) {
                break;
            }
            $write($part);
        }
    }

    /** S3 needs the length of what comes, so it is staged on Coolify: the container has no way to S3. */
    public function uploadToS3(string $path, bool $isDir, string $url, array $headers): void
    {
        $staged = tmpfile();
        try {
            foreach ($this->download($path, $isDir) as $part) {
                if (ftell($staged) + strlen($part) > FileDownloadStorageService::MAX_SIZE) {
                    throw new RuntimeException('The file is too large.');
                }
                if (fwrite($staged, $part) !== strlen($part)) {
                    throw new RuntimeException('Coolify has no room for the file.');
                }
            }
            $length = ftell($staged);
            rewind($staged);
            Http::withHeaders($headers + ['Content-Length' => $length])
                ->withOptions(['allow_redirects' => false])->timeout(3600)
                ->withBody(Utils::streamFor($staged), $headers['Content-Type'] ?? 'application/octet-stream')
                ->put($url)->throw();
        } finally {
            if (is_resource($staged)) {
                fclose($staged);
            }
        }
    }

    public function defaultRoot(): string
    {
        // An image without a shell has no other way to tell.
        $folder = $this->throughTools ? '' : rtrim($this->raw('pwd')->output, "\n");

        return str_starts_with($folder, '/') ? $folder : '/';
    }

    public function audit(string $event, string $path, array $details = []): void
    {
        $pod = $this->target->pod;
        auditLog("kubernetes.file.$event", [
            'resource' => 'kubernetes_object', 'team_id' => $pod->cluster->team_id, 'cluster_uuid' => $pod->cluster->uuid,
            'kind' => 'Pod', 'namespace' => $pod->namespace, 'object_name' => $pod->name, 'object_uid' => $pod->uid,
            'container' => $this->target->container->container, 'path' => $path, ...$details,
            'audit_description' => ucfirst($event)." $path in $pod->name of {$pod->cluster->name}",
        ]);
    }

    protected function escapePath(string $path, string $label): string
    {
        validateShellSafePath($path, $label);

        if (! $this->throughTools) {
            return escapeshellarg($path);
        }
        $part = '/proc/1/root';
        foreach (array_filter(explode('/', $path), fn (string $name): bool => $name !== '') as $name) {
            $this->paths[] = $part .= "/$name";
        }

        return escapeshellarg("/proc/1/root$path");
    }

    protected function dockerExecShell(string $innerShell): string
    {
        $paths = array_unique($this->paths);
        $this->paths = [];
        if (! $this->throughTools) {
            return $innerShell;
        }
        // A link would lead into the debug container instead.
        $links = $paths === [] ? '' : 'for path in '.implode(' ', array_map('escapeshellarg', $paths)).'; do '
            .'[ ! -L "$path" ] || { echo "${path#/proc/1/root} is a link. Open its target instead." >&2; exit 1; }; done; ';

        // Exit 126 means the kernel denied access.
        return "[ -x /proc/1/root/ ] || { echo 'The debug container may not read the files of this container.' >&2; exit 126; }; $links$innerShell";
    }

    protected function execute(string $command): string
    {
        return $this->output($this->raw($command));
    }

    /** A link is renamed and deleted itself, so only the folders on the way may not be links. */
    private function escapeItself(string $path, string $label): string
    {
        $escaped = $this->escapePath($path, $label);
        if ($this->throughTools && trim($path, '/') !== '') {
            array_pop($this->paths);
        }

        return $escaped;
    }

    private function change(string $event, string $path, array $details = []): void
    {
        if ($this->readOnly !== null) {
            throw new KubernetesException(ErrorCode::Forbidden, $this->readOnly);
        }
        $this->audit($event, $path, $details);
    }

    private function raw(string $command): CommandResult
    {
        return $this->gateway()->run($this->target->pod->cluster, $this->container(), ['sh', '-c', $command]);
    }

    /** @throws ContainerShellUnavailableException When there is no shell, or a tool that is needed is missing. */
    private function output(CommandResult $result): string
    {
        return match (true) {
            $result->successful() => $result->output,
            $result->truncated => throw new RuntimeException('This is too much to show here. Use the terminal.'),
            in_array($result->exitCode, [-1, 126, 127], true) => throw new ContainerShellUnavailableException(trim($result->error) ?: 'The container has no shell.', $result->exitCode),
            default => throw new RuntimeException(trim($result->error) ?: "The command ended with code $result->exitCode.", $result->exitCode),
        };
    }

    private function container(): Container
    {
        if (! $this->throughTools) {
            return $this->target->container;
        }

        try {
            $this->tools ??= $this->target->tools();
        } catch (KubernetesException $exception) {
            throw $exception->reason === ErrorCode::Refused ? new ContainerShellUnavailableException($exception->getMessage(), 126) : $exception;
        }

        return $this->tools ?? throw new ContainerShellUnavailableException('Its image has no shell, or lacks the tools that are needed. A debug container can read them.', 127);
    }

    private function gateway(): KubernetesGateway
    {
        return app(KubernetesGateway::class);
    }
}
