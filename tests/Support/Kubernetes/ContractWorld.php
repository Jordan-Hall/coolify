<?php

namespace Tests\Support\Kubernetes;

use App\Models\KubernetesCluster;
use App\Services\Kubernetes\Data\Credential;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\Kubeconfig;
use App\Services\Kubernetes\KubelinkClient;
use App\Services\Kubernetes\KubernetesGateway;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Tests\TestCase;

/** A cluster for the contract suite: the fake one, or a real one that KUBERNETES_CONTRACT_KUBECONFIG names. */
class ContractWorld
{
    public const NAMESPACE_PREFIX = 'coolify-contract-';

    public string $namespace;

    public KubernetesCluster $cluster;

    private function __construct(public KubernetesGateway $gateway, public Credential $credential, private ?FakeCluster $fake)
    {
        $this->namespace = self::NAMESPACE_PREFIX.Str::lower(Str::random(8));
        $this->cluster = new KubernetesCluster(['uuid' => $this->namespace]);
        $this->cluster->setCredential($credential);
    }

    public static function open(string $kind, TestCase $test): self
    {
        if ($kind === 'fake') {
            $gateway = new FakeKubernetesGateway;
            $fake = $gateway->add();

            return new self($gateway, new Credential($fake->endpoint, token: $fake->token), $fake);
        }
        $file = getenv('KUBERNETES_CONTRACT_KUBECONFIG') ?: $test->markTestSkipped('scripts/kubernetes-e2e/contract.sh runs this with a real cluster.');
        config(['constants.kubelink.url' => getenv('KUBERNETES_CONTRACT_KUBELINK'), 'app.key' => getenv('KUBERNETES_CONTRACT_KEY')]);

        return new self(new KubelinkClient, Kubeconfig::credential(file_get_contents($file)), null);
    }

    public function isFake(): bool
    {
        return $this->fake !== null;
    }

    /** Writes something as another program than Coolify. */
    public function outside(array $manifest, string $manager = 'someone'): void
    {
        $this->fake
            ? $this->fake->put($manifest, $manager)
            : $this->kubectl(['apply', '--server-side', '--force-conflicts', "--field-manager=$manager", '-f', '-'], json_encode($manifest));
    }

    /** @param  list<array<string, mixed>>  $manifests */
    public function outsideAll(array $manifests): void
    {
        $this->fake
            ? array_map(fn (array $manifest) => $this->fake->put($manifest, 'someone'), $manifests)
            : $this->outside(['apiVersion' => 'v1', 'kind' => 'List', 'items' => $manifests]);
    }

    /** @param  list<string>  $names */
    public function removePods(array $names): void
    {
        $this->fake
            ? array_map(fn (string $name) => $this->fake->remove(new ObjectRef('v1', 'Pod', $name, $this->namespace)), $names)
            : $this->kubectl(['delete', 'pod', ...$names, '-n', $this->namespace, '--grace-period=0', '--force']);
    }

    /** @return array<string, string> The uid and the version of each pod by its name, as the API tells them. */
    public function pods(): array
    {
        $pods = $this->fake
            ? array_filter($this->fake->objects, fn (array $object): bool => $object['kind'] === 'Pod' && $object['metadata']['namespace'] === $this->namespace)
            : json_decode($this->kubectl(['get', 'pods', '-n', $this->namespace, '-o', 'json']), true)['items'];

        return collect($pods)->mapWithKeys(fn (array $pod): array => [$pod['metadata']['name'] => $pod['metadata']['uid'].' '.$pod['metadata']['resourceVersion']])->sortKeys()->all();
    }

    /** A running pod that writes the lines. */
    public function pod(string $name, array $lines, ?array $resources = null): void
    {
        if ($this->fake) {
            $this->fake->pod($this->namespace, $name, $lines, spec: $resources === null ? [] : ['containers' => [['name' => 'main', 'image' => 'busybox', 'resources' => $resources]]]);

            return;
        }
        $script = implode('', array_map(fn (string $line): string => 'echo '.escapeshellarg($line).'; ', $lines)).'exec sleep 3600';
        $this->outside(['apiVersion' => 'v1', 'kind' => 'Pod', 'metadata' => ['name' => $name, 'namespace' => $this->namespace], 'spec' => [
            'terminationGracePeriodSeconds' => 0,
            'containers' => [['name' => 'main', 'image' => 'busybox', 'command' => ['sh', '-c', $script]] + array_filter(['resources' => $resources])],
        ]]);
        $this->kubectl(['wait', '--for=condition=Ready', "pod/$name", '-n', $this->namespace, '--timeout=180s']);
    }

    /** What a terminal shows for the input, until the program in it ends. This is what the terminal server does. */
    public function terminal(string $ticket, string $input): string
    {
        ['host' => $host, 'port' => $port] = parse_url(config('constants.kubelink.url'));
        $socket = stream_socket_client("tcp://$host:$port", timeout: 10);
        stream_set_timeout($socket, 30);
        $send = function (int $type, string $data) use ($socket): void {
            $mask = random_bytes(4);
            fwrite($socket, chr(0x80 | $type).chr(0x80 | strlen($data)).$mask.($data ^ str_pad('', strlen($data), $mask)));
        };
        fwrite($socket, "GET /v1/exec/$ticket HTTP/1.1\r\nHost: $host\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Version: 13\r\nSec-WebSocket-Key: ".base64_encode(random_bytes(16))."\r\n\r\n");
        $status = fgets($socket);
        while (trim((string) fgets($socket)) !== '') {
        }
        if (! str_contains((string) $status, ' 101 ')) {
            return trim((string) $status);
        }
        $send(1, '{"resize":{"cols":100,"rows":30}}');
        $send(2, $input);
        $shown = '';
        while (($head = stream_get_contents($socket, 2)) !== '' && $head !== false) {
            $length = ord($head[1]) & 0x7F;
            $length = $length === 126 ? unpack('n', stream_get_contents($socket, 2))[1] : $length;
            $data = $length === 0 ? '' : stream_get_contents($socket, $length);
            if ((ord($head[0]) & 0xF) === 8) {
                break;
            }
            $shown .= $data;
        }

        return $shown;
    }

    public function close(): void
    {
        if (! $this->fake) {
            $this->gateway->disconnect($this->cluster);
            $this->kubectl(['delete', 'namespace', $this->namespace, '--ignore-not-found', '--wait=false']);
        }
    }

    /** Waits for something that the cluster does in its own time. */
    public function eventually(callable $check, int $seconds = 60): mixed
    {
        $end = microtime(true) + ($this->fake ? 0 : $seconds);
        while (! ($result = $check()) && microtime(true) < $end) {
            usleep(200_000);
        }

        return $result;
    }

    public function kubectl(array $command, string $input = ''): string
    {
        return Process::timeout(240)->input($input)->env(['KUBECONFIG' => getenv('KUBERNETES_CONTRACT_KUBECONFIG')])->run(['kubectl', ...$command])->throw()->output();
    }
}
