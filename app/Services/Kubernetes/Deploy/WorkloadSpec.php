<?php

namespace App\Services\Kubernetes\Deploy;

use App\Services\Kubernetes\Edit\PodSecurity;

/** Everything that decides which objects a workload is made of. The same spec always gives the same objects. */
final readonly class WorkloadSpec
{
    /**
     * @param  string  $key  Keeps the names of Secrets from telling what is in them.
     * @param  string  $environmentUuid  Workloads of one environment may call each other.
     * @param  list<int>  $ports
     * @param  array<string, string>  $environment
     * @param  array<string, string>  $files  Secret files, as /run/secrets/<name>.
     * @param  array<string, int>  $fileModes  Of the secret files that everyone in the pod must not read.
     * @param  list<Volume>  $volumes
     * @param  list<Route>  $routes
     * @param  list<string>  $command  It takes the place of the entrypoint of the image.
     * @param  list<string>  $arguments
     * @param  list<string>  $capabilities
     * @param  array<string, string>  $labels
     * @param  ?string  $pullConfig  The login of the registry, as a file of logins of Docker.
     * @param  list<File>  $mounts
     * @param  array<string, string>  $nodeSelector  Labels that a server needs to get a pod.
     * @param  ?string  $maintenance  The page that answers instead of the pods. It comes and goes without a deployment.
     * @param  array<int, int>  $published  A port of every server, and the port of the workload behind it.
     */
    public function __construct(
        public string $uuid,
        public string $key,
        public string $name,
        public string $namespace,
        public string $environmentUuid,
        public string $image,
        public int $replicas = 1,
        public ?int $maxReplicas = null,
        public int $cpuTarget = 80,
        public array $ports = [],
        public array $environment = [],
        public array $files = [],
        public array $volumes = [],
        public array $routes = [],
        public ?Ingress $ingress = null,
        public ?HealthCheck $healthCheck = null,
        public array $command = [],
        public array $arguments = [],
        public ?string $cpuRequest = '50m',
        public ?string $cpuLimit = null,
        public ?string $memoryRequest = '64Mi',
        public ?string $memoryLimit = '512Mi',
        public int $gpus = 0,
        public PodProfile $profile = PodProfile::Restricted,
        public ?int $runAsUser = null,
        public ?int $fsGroup = null,
        public array $capabilities = [],
        public bool $readOnlyRoot = false,
        public array $labels = [],
        public array $published = [],
        public ?string $pullConfig = null,
        public int $drainSeconds = 15,
        public int $stopSeconds = 30,
        public int $restarts = 0,
        public array $fileModes = [],
        public ?Adopted $adopted = null,
        public array $fileOwners = [],
        public array $mounts = [],
        public array $nodeSelector = [],
        public string $gpuResource = 'nvidia.com/gpu',
        public ?string $maintenance = null,
        public ?string $runtimeClassName = null,
        public ?string $externalSecretName = null,
        public ?string $topologySpreadKey = null,
    ) {}

    public function toArray(): array
    {
        $array = get_object_vars($this);

        return [...$array, 'profile' => $this->profile->value, 'volumes' => array_map(get_object_vars(...), $this->volumes), 'routes' => array_map(get_object_vars(...), $this->routes), 'mounts' => array_map(get_object_vars(...), $this->mounts),
            'ingress' => $this->ingress === null ? null : get_object_vars($this->ingress), 'healthCheck' => $this->healthCheck === null ? null : get_object_vars($this->healthCheck),
            'adopted' => $this->adopted === null ? null : get_object_vars($this->adopted)];
    }

    public static function fromArray(array $data): self
    {
        return new self(...[...$data,
            'profile' => PodProfile::from($data['profile']),
            'volumes' => array_map(fn (array $volume): Volume => new Volume(...$volume), $data['volumes']),
            'routes' => array_map(fn (array $route): Route => new Route(...$route), $data['routes']),
            'mounts' => array_map(fn (array $file): File => new File(...$file), $data['mounts'] ?? []),
            'ingress' => $data['ingress'] === null ? null : new Ingress(...$data['ingress']),
            'healthCheck' => $data['healthCheck'] === null ? null : new HealthCheck(...$data['healthCheck']),
            'adopted' => ($data['adopted'] ?? null) === null ? null : new Adopted(...$data['adopted']),
        ]);
    }

    /** It tells whether two specs differ, and nothing about the values in them. */
    public function hash(): string
    {
        return hash_hmac('sha256', json_encode(['maintenance' => null] + $this->toArray(), JSON_THROW_ON_ERROR), $this->key);
    }

    /** May an old and a new pod run at the same time? A volume that one server writes cannot have two writers. */
    public function canOverlap(): bool
    {
        return ! array_any($this->volumes, fn (Volume $volume): bool => ! $volume->isShared);
    }

    /** @return list<int> */
    public function allPorts(): array
    {
        $ports = array_unique([...$this->ports, ...array_values($this->published), ...array_map(fn (Route $route): int => $route->port, $this->routes)]);
        sort($ports);

        return $ports;
    }

    /** @return list<string> Why this cannot be deployed. */
    public function problems(): array
    {
        $isRestricted = $this->profile === PodProfile::Restricted;
        $paths = array_map(fn (Volume|File $mount): string => rtrim($mount->path, '/'), [...$this->volumes, ...$this->mounts]);
        $values = [...array_values($this->environment), ...array_values($this->files), ...array_map(fn (File $file): string => $file->content, $this->mounts)];
        $checks = [
            'A name in Kubernetes has at most 40 small letters, digits and dashes, and starts with a letter.' => preg_match('/\A[a-z]([-a-z0-9]{0,38}[a-z0-9])?\z/', $this->name) === 1 || $this->adopted !== null,
            'A port is a number from 1 to 65535.' => array_all(array_filter([...$this->allPorts(), $this->healthCheck?->port], is_int(...)), fn (int $port): bool => $port >= 1 && $port <= 65535),
            'A port of the servers is a number from 30000 to 32767.' => array_all(array_keys($this->published), fn (int $port): bool => $port >= 30000 && $port <= 32767),
            'The number of pods is from 0 to 1000.' => $this->replicas >= 0 && max($this->replicas, $this->maxReplicas ?? 0) <= 1000,
            'A volume that only one server can write allows one pod. Use shared storage for more.' => $this->canOverlap() || max($this->replicas, $this->maxReplicas ?? 0) <= 1,
            'Automatic scaling needs at least one pod, and a highest number that is not lower.' => $this->maxReplicas === null || ($this->replicas >= 1 && $this->maxReplicas >= $this->replicas),
            'Automatic scaling needs a CPU request to measure against.' => $this->maxReplicas === null || $this->cpuRequest !== null,
            'Choose how the cluster serves domains before you add one.' => $this->routes === [] || $this->ingress !== null,
            'Only Traefik can have basic auth, allowed addresses, headers and www redirects here.' => $this->routes === [] || $this->ingress === null || $this->ingress->isTraefik() || ! $this->ingress->needsTraefik(),
            'The health check needs a port.' => ! in_array($this->healthCheck?->type, ['http', 'tcp'], true) || $this->healthCheck->port !== null,
            'The name of a variable or secret file has only letters, digits, dots, dashes and underscores.' => array_all([...array_keys($this->environment), ...array_keys($this->files)], fn (int|string $key): bool => preg_match('/\A(?!\.{1,2}\z)[-._a-zA-Z0-9]{1,253}\z/', (string) $key) === 1),
            'A variable or secret file is not text.' => array_all($values, fn (string $value): bool => mb_check_encoding($value, 'UTF-8') && ! str_contains($value, "\0")),
            'The variables, the secret files and the files can each be 700 kB together.' => max(strlen(implode('', $this->environment)), strlen(implode('', $this->files)), array_sum(array_map(fn (File $file): int => strlen($file->content), $this->mounts))) <= 700_000,
            'A volume or file needs an absolute path that is not the root.' => array_all($paths, fn (string $path): bool => preg_match('#\A(/[^/:\0]+)+\z#', $path) === 1 && preg_match('#/\.{1,2}(/|\z)#', $path) === 0),
            'Two volumes or files have the same path.' => count(array_unique($paths)) === count($paths),
            'The restricted profile allows no other capability than NET_BIND_SERVICE.' => ! $isRestricted || array_diff($this->capabilities, ['NET_BIND_SERVICE']) === [],
            'The restricted profile does not allow the user root.' => ! $isRestricted || $this->runAsUser !== 0,
            'An adopted application has only the settings that Coolify took over.' => $this->adopted === null || $this->hasOnlyAdopted($this->adopted),
            'A variable that was adopted cannot be removed here. Give it another value.' => $this->adopted === null || ! $this->adopted->has('env') || array_diff($this->adopted->variables, array_map(strval(...), array_keys($this->environment))) === [],
            'Kubernetes cannot give a secret file an owner. Use the group of the volumes, and remove the owner of: '.implode(', ', $this->fileOwners).'.' => $this->fileOwners === [],
            'A label of a server needs a name and a value that Kubernetes allows.' => array_all($this->nodeSelector, fn (string $value, int|string $key): bool => preg_match('#\A([a-z0-9]([-a-z0-9.]{0,251}[a-z0-9])?/)?[A-Za-z0-9]([-A-Za-z0-9_.]{0,61}[A-Za-z0-9])?\z#', (string) $key) === 1 && preg_match('/\A([A-Za-z0-9]([-A-Za-z0-9_.]{0,61}[A-Za-z0-9])?)?\z/', $value) === 1),
            'A GPU has a name such as nvidia.com/gpu.' => preg_match('#\A[a-z0-9]([-a-z0-9.]*[a-z0-9])?/[A-Za-z0-9]([-A-Za-z0-9_.]*[A-Za-z0-9])?\z#', $this->gpuResource) === 1,
            'A capability reaches out of the pod.' => array_diff($this->capabilities, PodSecurity::CAPABILITIES) === [],
        ];

        return array_keys(array_filter($checks, fn (bool $isGood): bool => ! $isGood));
    }

    private function hasOnlyAdopted(Adopted $adopted): bool
    {
        $others = [$this->volumes, $this->routes, $this->published, $this->files, $this->command, $this->arguments, $this->capabilities, $this->labels, $this->mounts, $this->nodeSelector];

        return array_all($others, fn (array $other): bool => $other === [])
            && $this->healthCheck === null && $this->pullConfig === null && $this->maxReplicas === null && $this->gpus === 0
            && $this->runAsUser === null && $this->fsGroup === null && ! $this->readOnlyRoot
            && ($adopted->has('env') || $this->environment === []);
    }
}
