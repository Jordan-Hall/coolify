<?php

namespace App\Services\Kubernetes;

use App\Models\KubernetesCluster;
use App\Rules\SafeWebhookUrl;
use App\Services\Kubernetes\Data\Applied;
use App\Services\Kubernetes\Data\CommandResult;
use App\Services\Kubernetes\Data\Container;
use App\Services\Kubernetes\Data\Credential;
use App\Services\Kubernetes\Data\Discovery;
use App\Services\Kubernetes\Data\Edited;
use App\Services\Kubernetes\Data\Health;
use App\Services\Kubernetes\Data\LogLine;
use App\Services\Kubernetes\Data\LogPage;
use App\Services\Kubernetes\Data\Manifest;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\Data\Receipt;
use App\Services\Kubernetes\Data\Snapshot;
use App\Services\Kubernetes\Data\Usage;
use App\Services\Kubernetes\Helm\Release;
use App\Services\Kubernetes\Helm\ReleaseRef;
use App\Services\Kubernetes\Helm\UpgradedRelease;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

/** The gateway to clusters through kubelink. */
class KubelinkClient implements KubernetesGateway
{
    /** kubelink allows 30 seconds for a request to the cluster. */
    private const TIMEOUT = 40;

    /** A set of manifests is several requests. */
    private const APPLY_TIMEOUT = 600;

    /** kubelink allows 60 seconds for a command, and time to start it. */
    private const RUN_TIMEOUT = 100;

    /** kubelink ends a followed log after one hour. */
    private const FOLLOW_TIMEOUT = 3700;

    /** kubelink stops helm before that. */
    private const HELM_TIMEOUT = 690;

    public function probe(Credential $credential): Discovery
    {
        return Discovery::fromArray($this->json($this->send('POST', '/v1/probe', self::permitted($credential))));
    }

    /** The name of a server can lead to another address later, so kubelink checks each address that it connects to. */
    private static function permitted(Credential $credential): array
    {
        $host = rtrim(strtolower(trim((string) parse_url($credential->server, PHP_URL_HOST), '[]')), '.');
        $allowed = SafeWebhookUrl::allowedInternalHosts();

        return $credential->toArray() + (filter_var($host, FILTER_VALIDATE_IP) || in_array($host, $allowed, true) ? []
            : ['network' => isCloud() ? 'public' : 'private', 'allow' => $allowed]);
    }

    public function connect(KubernetesCluster $cluster): void
    {
        $this->send('PUT', "/v1/clusters/{$cluster->uuid}", self::permitted($cluster->credential()));
    }

    public function disconnect(KubernetesCluster $cluster): void
    {
        $this->send('DELETE', "/v1/clusters/{$cluster->uuid}");
    }

    public function health(KubernetesCluster $cluster): Health
    {
        return Health::fromArray($this->cluster($cluster, 'GET', ''));
    }

    public function discover(KubernetesCluster $cluster): Discovery
    {
        return Discovery::fromArray($this->cluster($cluster, 'GET', '/discovery'));
    }

    public function snapshot(KubernetesCluster $cluster, string $epoch = '', int $cursor = 0, ?int $limit = null): Snapshot
    {
        $query = http_build_query(array_filter(['epoch' => $epoch, 'cursor' => $cursor, 'limit' => $limit], fn ($value): bool => filled($value)));

        return Snapshot::fromArray($this->cluster($cluster, 'GET', "/snapshot?$query"));
    }

    public function access(KubernetesCluster $cluster, array $checks): array
    {
        return $this->cluster($cluster, 'POST', '/access', $checks);
    }

    public function read(KubernetesCluster $cluster, ObjectRef $object, bool $contents = false): array
    {
        return $this->cluster($cluster, 'POST', '/read', ['target' => $object->toArray(), 'contents' => $contents]);
    }

    public function manifest(KubernetesCluster $cluster, ObjectRef $object, bool $contents = false): Manifest
    {
        $ask = ['target' => $object->toArray()] + ($contents ? ['contents' => true] : ['editable' => true]);

        return Manifest::fromJson($this->connected($cluster, 'POST', '/read', $ask, self::TIMEOUT)->body());
    }

    public function replace(KubernetesCluster $cluster, ObjectRef $object, string $uid, string $resourceVersion, Manifest $manifest, bool $dry = false): Edited
    {
        return Edited::fromJson($this->connected($cluster, 'POST', $dry ? '/replace/dry-run' : '/replace', [
            'target' => $object->toArray(), 'uid' => $uid, 'resource_version' => $resourceVersion, 'manifest' => $manifest->object,
        ], self::TIMEOUT)->body());
    }

    public function release(KubernetesCluster $cluster, ReleaseRef $release, ?int $revision = null): Release
    {
        return Release::fromJson($this->connected($cluster, 'POST', '/helm/release', $release->toArray() + ['revision' => $revision], self::APPLY_TIMEOUT)->body());
    }

    public function upgradeRelease(KubernetesCluster $cluster, ReleaseRef $release, int $revision, string $values, ?string $chart = null, bool $force = false, bool $wide = false, bool $dry = false): UpgradedRelease
    {
        return UpgradedRelease::fromJson($this->connected($cluster, 'POST', '/helm/upgrade', $release->toArray() + [
            'revision' => $revision, 'values' => $values, 'chart' => $chart === null ? null : base64_encode($chart), 'force' => $force, 'wide' => $wide, 'dry' => $dry,
        ], self::HELM_TIMEOUT)->body());
    }

    public function rollbackRelease(KubernetesCluster $cluster, ReleaseRef $release, int $revision, int $to, bool $force = false, bool $wide = false): int
    {
        return $this->cluster($cluster, 'POST', '/helm/rollback', $release->toArray() + ['revision' => $revision, 'to' => $to, 'force' => $force, 'wide' => $wide], self::HELM_TIMEOUT)['revision'];
    }

    public function dryRun(KubernetesCluster $cluster, array $manifests, bool $force = false): array
    {
        $answer = $this->cluster($cluster, 'POST', '/dry-run', ['manifests' => $manifests, 'force' => $force], self::APPLY_TIMEOUT);

        return array_map(Applied::fromArray(...), $answer);
    }

    public function apply(KubernetesCluster $cluster, array $manifests, bool $force = false): array
    {
        $answer = $this->cluster($cluster, 'POST', '/apply', ['manifests' => $manifests, 'force' => $force], self::APPLY_TIMEOUT);

        return array_map(Applied::fromArray(...), $answer);
    }

    public function act(KubernetesCluster $cluster, ObjectRef $object, string $uid, Action $action, ?string $resourceVersion = null): Receipt
    {
        return Receipt::fromArray($this->cluster($cluster, 'POST', '/act', [
            'target' => $object->toArray(), 'uid' => $uid, 'resource_version' => $resourceVersion, 'action' => $action->toArray(),
        ]));
    }

    public function usage(KubernetesCluster $cluster): Usage
    {
        return Usage::fromArray($this->cluster($cluster, 'GET', '/usage'));
    }

    public function logs(KubernetesCluster $cluster, Container $container, ?int $tail = null, ?string $after = null, bool $previous = false): LogPage
    {
        return LogPage::fromArray($this->cluster($cluster, 'POST', '/log', $container->toArray() + ['tail' => $tail, 'after' => $after, 'previous' => $previous]));
    }

    public function follow(KubernetesCluster $cluster, Container $container, ?int $tail = null, ?string $after = null): iterable
    {
        $query = $container->toArray() + ['tail' => $tail, 'after' => $after];
        $body = $this->connected($cluster, 'POST', '/log/follow', $query, self::FOLLOW_TIMEOUT, stream: true)->toPsrResponse()->getBody();

        return $this->lines($body);
    }

    /** @return iterable<LogLine> */
    private function lines(StreamInterface $body): iterable
    {
        $rest = '';
        try {
            while (! $body->eof()) {
                // A read of more than PHP has would wait until that much is written, and a quiet log would show nothing.
                $rest .= $body->read(max(1, min(8192, (int) $body->getMetadata('unread_bytes'))));
                $lines = explode("\n", $rest);
                $rest = (string) array_pop($lines);
                foreach ($lines as $line) {
                    yield LogLine::fromArray(json_decode($line, true, flags: JSON_THROW_ON_ERROR));
                }
            }
        } finally {
            $body->close();
        }
    }

    public function openExec(KubernetesCluster $cluster, Container $container, array $command): string
    {
        return $this->cluster($cluster, 'POST', '/exec', $container->toArray() + ['command' => $command])['ticket'];
    }

    public function run(KubernetesCluster $cluster, Container $container, array $command, string $input = '', ?int $seconds = null): CommandResult
    {
        return CommandResult::fromArray($this->cluster($cluster, 'POST', '/run', $container->toArray() + ['command' => $command, 'input' => base64_encode($input), 'seconds' => $seconds], $seconds === null ? self::RUN_TIMEOUT : $seconds + 40));
    }

    public function copyOut(KubernetesCluster $cluster, Container $container, array $command): iterable
    {
        $body = $this->connected($cluster, 'POST', '/copy/out', $container->toArray() + ['command' => $command], self::FOLLOW_TIMEOUT, stream: true)->toPsrResponse()->getBody();

        return $this->frames($body);
    }

    /** @return iterable<string> */
    private function frames(StreamInterface $body): iterable
    {
        try {
            while (($length = unpack('N', $this->exactly($body, 4))[1]) > 0) {
                yield $this->exactly($body, $length);
            }
        } finally {
            $body->close();
        }
    }

    private function exactly(StreamInterface $body, int $length): string
    {
        $data = '';
        while (strlen($data) < $length) {
            try {
                $part = $body->read($length - strlen($data));
            } catch (RuntimeException) {
                $part = '';
            }
            if ($part === '') {
                throw new KubernetesException(ErrorCode::Unreachable, 'The copy ended before its end.');
            }
            $data .= $part;
        }

        return $data;
    }

    public function copyIn(KubernetesCluster $cluster, Container $container, array $command, mixed $input): CommandResult
    {
        // The input can be read only once, so the cluster is connected before.
        $this->health($cluster);
        $request = $this->request(self::FOLLOW_TIMEOUT)
            ->withHeaders(['X-Kubelink-Request' => base64_encode(json_encode($container->toArray() + ['command' => $command], JSON_THROW_ON_ERROR))])
            ->withBody(Utils::streamFor($input), 'application/octet-stream');

        return CommandResult::fromArray($this->json($this->answer($request, 'POST', "/v1/clusters/{$cluster->uuid}/copy/in")));
    }

    private function cluster(KubernetesCluster $cluster, string $method, string $path, ?array $body = null, int $timeout = self::TIMEOUT): array
    {
        return $this->json($this->connected($cluster, $method, $path, $body, $timeout));
    }

    /** kubelink keeps no credentials on a disk: after its restart, the first request connects the cluster again. */
    private function connected(KubernetesCluster $cluster, string $method, string $path, ?array $body, int $timeout, bool $stream = false): Response
    {
        $send = fn (): Response => $this->send($method, "/v1/clusters/{$cluster->uuid}$path", $body, $timeout, $stream);
        try {
            return $send();
        } catch (KubernetesException $exception) {
            if ($exception->reason !== ErrorCode::UnknownCluster) {
                throw $exception;
            }
            $this->connect($cluster);

            return $send();
        }
    }

    private function send(string $method, string $path, ?array $body = null, int $timeout = self::TIMEOUT, bool $stream = false): Response
    {
        $request = $this->request($timeout)->withOptions(['stream' => $stream]);
        if ($body !== null) {
            $request->withBody(json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION), 'application/json');
        }

        return $this->answer($request, $method, $path);
    }

    private function request(int $timeout): PendingRequest
    {
        return Http::withToken(KubelinkRuntime::token())->acceptJson()->connectTimeout(5)->timeout($timeout);
    }

    private function answer(PendingRequest $request, string $method, string $path): Response
    {
        try {
            $response = $request->send($method, config('constants.kubelink.url').$path);
        } catch (ConnectionException) {
            throw new KubernetesException(ErrorCode::KubelinkDown, 'Kubelink, the connector to Kubernetes, does not answer.');
        }
        if ($response->failed()) {
            $error = $response->json('error');

            throw new KubernetesException(
                ErrorCode::tryFrom((string) ($error['code'] ?? '')) ?? ErrorCode::KubelinkDown,
                (string) ($error['message'] ?? "Kubelink failed ({$response->status()})."),
                $error['conflicts'] ?? [],
            );
        }

        return $response;
    }

    private function json(Response $response): array
    {
        return $response->json() ?? throw new KubernetesException(ErrorCode::KubelinkDown, 'The answer of kubelink is not valid.');
    }
}
