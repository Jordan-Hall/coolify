<?php

namespace App\Services\Kubernetes\Edit;

use App\Models\KubernetesObject;
use App\Models\Server;
use App\Services\Kubernetes\Data\Edited;
use App\Services\Kubernetes\Data\Manifest;
use App\Services\Kubernetes\Data\Outcome;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;
use Throwable;

/** A pod that the kubelet makes from a file. The cluster only shows a copy of it, so the file is what is edited. */
final class StaticPod
{
    /** Where kubeadm, K3s and RKE2 keep them. The kubelet can name another folder. */
    private const array FOLDERS = ['/etc/kubernetes/manifests', '/var/lib/rancher/k3s/agent/pod-manifests', '/var/lib/rancher/rke2/agent/pod-manifests'];

    private const int MOST_BYTES = 65_536;

    /** The kubelet refuses a pod that needs these from the cluster: it would stop and not come back. */
    private const array VOLUMES = ['configMap', 'secret', 'persistentVolumeClaim', 'projected', 'ephemeral'];

    private ?Server $server = null;

    private string $path = '';

    private bool $hasComments = false;

    public function __construct(private readonly KubernetesObject $pod) {}

    /** The uid of the copy changes with every edit, so the edits are kept under the name. */
    public static function key(KubernetesObject $pod): string
    {
        return 'static:'.hash('sha256', json_encode([$pod->owner['name'] ?? '', $pod->namespace, $pod->name], JSON_THROW_ON_ERROR));
    }

    public function read(): Manifest
    {
        $this->server ??= $this->server();
        $node = strtolower($this->pod->owner['name']);
        foreach ($this->files() as $path => $text) {
            try {
                $manifest = Manifest::fromYaml($text);
            } catch (KubernetesException) {
                continue;
            }
            if ($manifest->object->kind === 'Pod' && $manifest->object->metadata->name.'-'.$node === $this->pod->name && self::namespace($manifest) === $this->pod->namespace) {
                $this->path = $path;
                $this->hasComments = preg_match('/^\s*#/m', $text) === 1;

                return $manifest->with(['metadata', 'uid'], self::key($this->pod))->with(['metadata', 'resourceVersion'], hash('sha256', $text));
            }
        }
        throw new KubernetesException(ErrorCode::NotFound, "Coolify found no file for this pod on the server {$this->server->name}.");
    }

    public function replace(string $version, Manifest $manifest, bool $dry = false): Edited
    {
        $before = $this->read();
        if ($before->version() !== $version) {
            throw new KubernetesException(ErrorCode::Conflict, 'The object changed since it was shown.');
        }
        self::check($before, $manifest);
        $text = $manifest->yaml();
        if (strlen($text) > self::MOST_BYTES) {
            throw new KubernetesException(ErrorCode::TooLarge, 'The file would be more than 64 KiB.');
        }
        $after = $manifest->with(['metadata', 'uid'], $before->uid())->with(['metadata', 'resourceVersion'], hash('sha256', $text));
        $outcome = Change::between($before, $after) === [] ? Outcome::Unchanged : Outcome::Changed;
        if (! $dry && $outcome === Outcome::Changed) {
            match (trim($this->run($this->writing($version, $text)))) {
                'done' => null,
                'changed' => throw new KubernetesException(ErrorCode::Conflict, 'The object changed since it was shown.'),
                default => throw new KubernetesException(ErrorCode::Refused, "The server {$this->server->name} did not let Coolify write the file."),
            };
        }

        return new Edited($outcome, $before, $after);
    }

    /** @return list<string> What the person has to agree to. */
    public function warnings(Manifest $after): array
    {
        $warnings = ['The kubelet stops this pod and starts it again from the new file. Nothing answers in between, and a mistake keeps it stopped until the edit is undone.'];
        if ($this->pod->namespace === 'kube-system') {
            $warnings[] = 'This can be a part of the control plane. Without another control plane server, the cluster does not react until it is back. What runs stays.';
        }
        if ($this->hasComments) {
            $warnings[] = 'The comments in the file are lost.';
        }

        return $this->isChecked($after) ? $warnings : [...$warnings, 'The cluster could not check this before the kubelet reads it.'];
    }

    /** The cluster often lets nobody write here, and may be down because of this very file: neither stops an undo. */
    private function isChecked(Manifest $after): bool
    {
        $metadata = array_diff_key(array_filter($after->array()['metadata']), ['uid' => 0, 'resourceVersion' => 0]);
        // An array of PHP would make a list of an empty map, so what is in the pod stays an object.
        $asked = ['apiVersion' => 'v1', 'kind' => 'Pod', 'metadata' => ['namespace' => self::namespace($after)] + $metadata, 'spec' => $after->object->spec];
        try {
            $applied = app(KubernetesGateway::class)->dryRun($this->pod->cluster, [$asked])[0];
        } catch (KubernetesException $exception) {
            if ($exception->reason === ErrorCode::Invalid) {
                throw $exception;
            }

            return false;
        }
        if ($applied->code === ErrorCode::Invalid) {
            throw new KubernetesException(ErrorCode::Invalid, (string) $applied->error);
        }

        return in_array($applied->outcome, [Outcome::Created, Outcome::Changed, Outcome::Unchanged], true);
    }

    private static function namespace(Manifest $manifest): string
    {
        return $manifest->object->metadata->namespace ?? 'default';
    }

    private static function check(Manifest $before, Manifest $manifest): void
    {
        if ($manifest->object->apiVersion !== 'v1' || $manifest->object->kind !== 'Pod' || $manifest->object->metadata->name !== $before->object->metadata->name
            || self::namespace($manifest) !== self::namespace($before)) {
            self::invalid('The kind, the name and the namespace cannot be changed.');
        }
        $containers = $manifest->get(['spec', 'containers']);
        if (! is_array($containers) || $containers === []) {
            self::invalid('The pod needs a container.');
        }
        foreach ([...$containers, ...(array) $manifest->get(['spec', 'initContainers'])] as $container) {
            foreach ([$container->name ?? null, $container->image ?? null] as $value) {
                if (! is_string($value) || $value === '') {
                    self::invalid('Every container needs a name and an image.');
                }
            }
            foreach ((array) ($container->env ?? []) as $variable) {
                if (isset($variable->valueFrom->secretKeyRef) || isset($variable->valueFrom->configMapKeyRef)) {
                    self::needs();
                }
            }
            if (filled($container->envFrom ?? null)) {
                self::needs();
            }
        }
        foreach ((array) $manifest->get(['spec', 'volumes']) as $volume) {
            if (array_intersect(array_keys((array) $volume), self::VOLUMES) !== []) {
                self::needs();
            }
        }
        foreach (['serviceAccountName', 'serviceAccount', 'ephemeralContainers', 'resourceClaims'] as $field) {
            if (filled($manifest->get(['spec', $field]))) {
                self::needs();
            }
        }
        $node = $manifest->get(['spec', 'nodeName']);
        if ($node !== null && $node !== $before->get(['spec', 'nodeName'])) {
            self::invalid('A static pod cannot move to another server.');
        }
    }

    private static function needs(): never
    {
        self::invalid('A static pod cannot use a ConfigMap, a Secret, a volume or resource claim, a service account or a debug container: the kubelet would not start it.');
    }

    private static function invalid(string $message): never
    {
        throw new KubernetesException(ErrorCode::Invalid, $message);
    }

    /** The server of the same team that really is this node: an address can exist in two networks. */
    private function server(): Server
    {
        $cluster = $this->pod->cluster;
        $name = $this->pod->owner['name'];
        $node = $cluster->objects()->withTrashed()->where(['api_version' => 'v1', 'kind' => 'Node', 'uid' => $this->pod->owner['uid'] ?? ''])->first();
        $machine = $node?->status['machine'] ?? '';
        $isReached = true;
        $servers = $machine === '' ? [] : Server::query()->where('team_id', $cluster->team_id)->get()
            ->filter(fn (Server $server): bool => $server->isLocalhost() || in_array($server->ip, $node->status['addresses'] ?? [], true));
        foreach ($servers as $server) {
            try {
                $id = trim(app(NodeShell::class)->run($server, "cat /etc/machine-id\n"));
            } catch (Throwable) {
                $isReached = false;

                continue;
            }
            if (hash_equals($machine, hash('sha256', $id))) {
                return $server->isTerminalEnabled() ? $server
                    : throw new KubernetesException(ErrorCode::Refused, "The terminal of the server {$server->name} is off. A file of this pod could do as much as a terminal, so turn it on first.");
            }
        }
        throw $isReached
            ? new KubernetesException(ErrorCode::Refused, "The file of this pod is on the node $name. Attach that server to Coolify to edit it.")
            : new KubernetesException(ErrorCode::Unreachable, "Coolify could not log in to the server of the node $name.");
    }

    private function run(string $script): string
    {
        try {
            return app(NodeShell::class)->run($this->server, $script);
        } catch (Throwable) {
            throw new KubernetesException(ErrorCode::Unreachable, "Coolify could not log in to the server {$this->server->name}.");
        }
    }

    /** @return array<string, string> What is in each file, by its path. */
    private function files(): array
    {
        $files = [];
        foreach (explode("\n", $this->run($this->listing())) as $line) {
            [$path, $text] = array_pad(array_map(fn (string $part): string => (string) base64_decode($part, true), explode(' ', trim($line), 2)), 2, '');
            if ($path !== '' && $text !== '') {
                $files[$path] = $text;
            }
        }

        return $files;
    }

    /** One line for each file: its path and what is in it. */
    private function listing(): string
    {
        $listing = <<<'SH'
            named=$(sed -n 's/^staticPodPath: *"\{0,1\}\([^" ]*\).*/\1/p' /var/lib/kubelet/config.yaml 2>/dev/null | head -n 1)
            for folder in FOLDERS "$named"; do
              [ -n "$folder" ] || continue
              for file in "$folder"/*; do
                [ -f "$file" ] && [ ! -L "$file" ] && [ "$(wc -c < "$file")" -le MOST ] || continue
                printf '%s %s\n' "$(printf %s "$file" | base64 | tr -d '\n')" "$(base64 < "$file" | tr -d '\n')"
              done
            done
            true

            SH;

        return strtr($listing, ['FOLDERS' => implode(' ', self::FOLDERS), 'MOST' => self::MOST_BYTES]);
    }

    /** The kubelet reads no file with a dot in front, and sees either the old or the new one. A retry after a lost answer is not a second edit. */
    private function writing(string $version, string $text): string
    {
        $writing = <<<'SH'
            umask 077
            sum=$(sha256sum < PATH | cut -d ' ' -f 1)
            [ "$sum" = NEW ] && { echo done; exit 0; }
            [ "$sum" = OLD ] && [ ! -L PATH ] || { echo changed; exit 0; }
            trap 'rm -f -- TEMPORARY' EXIT
            cp -p -- PATH "TEMPORARY" && printf %s TEXT | base64 -d > "TEMPORARY" && sync && mv -f -- "TEMPORARY" PATH && echo done
            true

            SH;

        return strtr($writing, [
            // The folder is one that the kubelet reads, and its name is in quotes of two kinds.
            'TEMPORARY' => self::plain(dirname($this->path)).'/.coolify-'.bin2hex(random_bytes(8)),
            'PATH' => escapeshellarg($this->path), 'NEW' => hash('sha256', $text), 'OLD' => preg_replace('/[^0-9a-f]/', '', $version), 'TEXT' => base64_encode($text),
        ]);
    }

    private static function plain(string $folder): string
    {
        return preg_match('~^[\w./-]+$~D', $folder) ? $folder : throw new KubernetesException(ErrorCode::Refused, 'The folder of this file has a name that Coolify does not use.');
    }
}
