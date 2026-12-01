<?php

namespace App\Models;

use App\Enums\KubernetesDeploymentStatus;
use App\Services\Kubernetes\Deploy\Adopted;
use App\Services\Kubernetes\Deploy\File;
use App\Services\Kubernetes\Deploy\HealthCheck;
use App\Services\Kubernetes\Deploy\Ingress;
use App\Services\Kubernetes\Deploy\PodProfile;
use App\Services\Kubernetes\Deploy\Route;
use App\Services\Kubernetes\Deploy\Volume;
use App\Services\Kubernetes\Deploy\WorkloadRenderer;
use App\Services\Kubernetes\Deploy\WorkloadSpec;
use App\Services\Kubernetes\ObjectHealth;
use App\Traits\ClearsGlobalSearchCache;
use App\Traits\HasStars;
use App\Traits\ScopedByAccessGrants;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/** An application that Coolify deploys to a Kubernetes cluster. */
class KubernetesWorkload extends BaseModel
{
    use ClearsGlobalSearchCache, HasFactory, HasStars, ScopedByAccessGrants;

    protected $guarded = [];

    protected $hidden = ['secret_key', 'http_basic_auth_password', 'http_basic_auth_password_hash'];

    protected $attributes = [
        'object_kind' => 'Deployment', 'desired_state' => 'running', 'restarts' => 0,
        'replicas' => 1, 'cpu_target' => 80, 'cpu_request' => '50m', 'memory_request' => '64Mi', 'memory_limit' => '512Mi', 'gpus' => 0, 'gpu_resource' => 'nvidia.com/gpu',
        'is_maintenance_enabled' => false, 'is_auto_cancel_enabled' => false, 'is_auto_deploy_enabled' => true,
        'pod_profile' => 'restricted', 'read_only_root' => false, 'drain_seconds' => 15, 'stop_seconds' => 30,
        'health_check_enabled' => false, 'health_check_type' => 'http', 'health_check_path' => '/', 'health_check_scheme' => 'http',
        'health_check_interval' => 5, 'health_check_timeout' => 5, 'health_check_retries' => 10, 'health_check_start_period' => 5,
        'deployment_command_timeout' => 3600,
        'www_redirect' => 'both', 'force_https' => true, 'permanent_redirect' => true, 'is_http_basic_auth_enabled' => false,
        'is_gzip_enabled' => true, 'is_stripprefix_enabled' => true,
        'is_env_sorting_enabled' => false, 'include_coolify_default_variables' => true, 'redact_all_env_values_in_logs' => false,
    ];

    protected function casts(): array
    {
        return [
            ...array_fill_keys(['adopted', 'ports', 'published_ports', 'domain_routes', 'capabilities', 'command', 'arguments', 'custom_labels', 'node_selector', 'ingress_allowed_ips', 'ingress_request_headers', 'ingress_response_headers'], 'array'),
            ...array_fill_keys(['secret_key', 'http_basic_auth_password', 'http_basic_auth_password_hash'], 'encrypted'),
            ...array_fill_keys(['is_deleting_volumes', 'is_maintenance_enabled', 'is_auto_cancel_enabled', 'is_auto_deploy_enabled', 'read_only_root', 'health_check_enabled', 'force_https', 'permanent_redirect', 'is_http_basic_auth_enabled', 'is_gzip_enabled', 'is_stripprefix_enabled', 'is_env_sorting_enabled', 'include_coolify_default_variables', 'redact_all_env_values_in_logs'], 'boolean'),
            ...array_fill_keys(['replicas', 'max_replicas', 'cpu_target', 'gpus', 'run_as_user', 'fs_group', 'drain_seconds', 'stop_seconds', 'restarts', 'health_check_port', 'health_check_interval', 'health_check_timeout', 'health_check_retries', 'health_check_start_period', 'deployment_command_timeout'], 'integer'),
            'pod_profile' => PodProfile::class,
            'deleting_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $workload): void {
            $workload->uuid ??= (string) Str::uuid();
            $workload->secret_key ??= Str::random(40);
        });
        // The ingress is given the hash, and it stays the same until the password is another one.
        static::saving(function (self $workload): void {
            $password = $workload->http_basic_auth_password;
            if (blank($password)) {
                $workload->http_basic_auth_password_hash = null;
            } elseif (blank($workload->http_basic_auth_password_hash) || $workload->isDirty('http_basic_auth_password')) {
                $workload->http_basic_auth_password_hash = password_hash($password, PASSWORD_BCRYPT);
            }
        });
        static::deleted(function (self $workload): void {
            $workload->tags()->detach();
            EnvironmentVariable::query()->where(['resourceable_type' => self::class, 'resourceable_id' => $workload->id])->get()->each->delete();
        });
    }

    public function team(): ?Team
    {
        return Team::query()->find($this->team_id);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function environment(): BelongsTo
    {
        return $this->belongsTo(Environment::class);
    }

    public function cluster(): BelongsTo
    {
        return $this->belongsTo(KubernetesCluster::class, 'kubernetes_cluster_id');
    }

    public function registryCredential(): BelongsTo
    {
        return $this->belongsTo(RegistryCredential::class);
    }

    public function volumes(): HasMany
    {
        return $this->hasMany(KubernetesVolume::class);
    }

    public function files(): HasMany
    {
        return $this->hasMany(KubernetesFile::class)->orderBy('mount_path');
    }

    /** @return list<string> */
    public function urls(): array
    {
        return array_values(array_map(fn (array $route): string => "{$route['scheme']}://{$route['host']}".($route['path'] === '/' ? '' : $route['path']), $this->domain_routes ?? []));
    }

    public function tags(): MorphToMany
    {
        return $this->morphToMany(Tag::class, 'taggable');
    }

    public function deployments(): HasMany
    {
        return $this->hasMany(KubernetesDeployment::class);
    }

    public function environment_variables(): MorphMany
    {
        return $this->morphMany(EnvironmentVariable::class, 'resourceable')->where('is_preview', false);
    }

    public function scheduled_tasks(): HasMany
    {
        return $this->hasMany(ScheduledTask::class)->orderBy('name');
    }

    public function type(): string
    {
        return 'kubernetes-application';
    }

    public function isDatabase(): bool
    {
        return false;
    }

    public function isAdopted(): bool
    {
        return $this->adopted !== null;
    }

    public function link(): ?string
    {
        return $this->project === null || $this->environment === null ? null : route('project.kubernetes-application.show', [
            'project_uuid' => $this->project->uuid, 'environment_uuid' => $this->environment->uuid, 'workload_uuid' => $this->uuid,
        ]);
    }

    public function redactsAllEnvValuesInLogs(): bool
    {
        return $this->redact_all_env_values_in_logs;
    }

    /** What runs now, or last ran. */
    public function deployed(): ?KubernetesDeployment
    {
        return $this->deployments()->where('status', KubernetesDeploymentStatus::Finished)->latest('id')->first();
    }

    public function active(): ?KubernetesDeployment
    {
        return $this->deployments()->active()->first();
    }

    /** What runs the pods, as the cluster was last seen. A foreign object of the same name is not it. */
    public function object(): ?KubernetesObject
    {
        $object = $this->cluster->objects()->where(['api_version' => 'apps/v1', 'kind' => $this->object_kind, 'namespace' => $this->namespace, 'name' => $this->object_name])->first();
        $isOurs = $object !== null && ($object->labels[WorkloadRenderer::WORKLOAD] ?? null) === $this->uuid
            && (! $this->isAdopted() || $this->adopted['uid'] === $object->uid);

        return $isOurs ? $object : null;
    }

    /** In the words of every other application. What nobody sees now is unknown, and never stopped. */
    public function status(): string
    {
        if ($this->cluster->is_connected === false) {
            return 'unknown';
        }
        $object = $this->object();

        return match ($object?->health) {
            null => ! $this->isAdopted() && $this->deployed() === null ? 'not deployed' : 'exited',
            ObjectHealth::Healthy => $this->health_check_enabled ? 'running:healthy' : 'running:unknown',
            ObjectHealth::Progressing => 'starting',
            ObjectHealth::Degraded, ObjectHealth::Failed => 'degraded:unhealthy',
            ObjectHealth::Completed, ObjectHealth::Stopped => 'exited',
            ObjectHealth::Unknown => 'unknown',
        };
    }

    public function isConfigurationChanged(): bool
    {
        $deployed = $this->deployed();

        return $deployed !== null && ! hash_equals($deployed->spec_hash, $this->spec($deployed->image)->hash());
    }

    public function healthCheck(): ?HealthCheck
    {
        return ! $this->health_check_enabled ? null : new HealthCheck(
            $this->health_check_type,
            $this->health_check_port ?? $this->ports[0] ?? $this->domain_routes[0]['port'] ?? null,
            $this->health_check_type === 'cmd' ? (string) $this->health_check_command : $this->health_check_path,
            $this->health_check_scheme, $this->health_check_host,
            $this->health_check_interval, $this->health_check_timeout, $this->health_check_retries, $this->health_check_start_period,
        );
    }

    /** Everything that the next deployment deploys. */
    public function spec(?string $image = null): WorkloadSpec
    {
        $variables = $this->environment_variables()->where('is_runtime', true)->get();
        [$files, $environment] = $variables->partition(fn (EnvironmentVariable $variable): bool => (bool) $variable->is_file_secret);
        $entries = $files->mapWithKeys(fn (EnvironmentVariable $file): array => [$file->key => $file->secretFileEntry($this->value($file))]);

        return new WorkloadSpec(
            uuid: $this->uuid, key: $this->secret_key, name: $this->object_name, namespace: $this->namespace,
            environmentUuid: $this->environment->uuid, image: $image ?? $this->image,
            replicas: $this->desired_state === 'stopped' ? 0 : $this->replicas,
            maxReplicas: $this->desired_state === 'stopped' ? null : $this->max_replicas,
            cpuTarget: $this->cpu_target, ports: $this->ports ?? [],
            environment: $this->variables($environment),
            files: $entries->map(fn (string|array $entry): string => is_array($entry) ? $entry['value'] : $entry)->sortKeys()->all(),
            fileModes: $entries->filter(fn (string|array $entry): bool => isset($entry['mode']))->map(fn (array $entry): int => $entry['mode'])->sortKeys()->all(),
            volumes: $this->volumes()->attached()->orderBy('name')->get()->map(fn (KubernetesVolume $volume): Volume => $volume->toSpec())->all(),
            routes: array_map(fn (array $route): Route => new Route($route['host'], (int) $route['port'], $route['path'] ?? '/', (bool) ($route['noindex'] ?? false), ($route['scheme'] ?? 'https') === 'https'), $this->domain_routes ?? []),
            ingress: $this->ingress(), healthCheck: $this->healthCheck(),
            command: $this->command ?? [], arguments: $this->arguments ?? [],
            cpuRequest: $this->cpu_request, cpuLimit: $this->cpu_limit, memoryRequest: $this->memory_request, memoryLimit: $this->memory_limit, gpus: $this->gpus,
            profile: $this->pod_profile, runAsUser: $this->run_as_user, fsGroup: $this->fs_group, capabilities: $this->capabilities ?? [],
            readOnlyRoot: $this->read_only_root, labels: $this->custom_labels ?? [], published: $this->published_ports ?? [],
            pullConfig: $this->pullConfig(), drainSeconds: $this->drain_seconds, stopSeconds: $this->stop_seconds, restarts: $this->restarts,
            adopted: $this->adoption(),
            mounts: $this->files()->get()->map(fn (KubernetesFile $file): File => $file->toSpec())->all(),
            nodeSelector: $this->node_selector ?? [], gpuResource: $this->gpu_resource, maintenance: $this->maintenance(),
            fileOwners: $entries->filter(fn (string|array $entry): bool => isset($entry['uid']) || isset($entry['gid']))->keys()->sort()->values()->all(),
        );
    }

    /** The page that answers now, or null when the pods do. */
    public function maintenance(): ?string
    {
        return $this->is_maintenance_enabled ? $this->maintenancePage() : null;
    }

    public function maintenancePage(): string
    {
        return filled($this->maintenance_page) ? $this->maintenance_page : view('proxy.maintenance-page')->render();
    }

    public function adoption(): ?Adopted
    {
        return $this->adopted === null ? null : new Adopted($this->object_kind, $this->adopted['uid'], $this->adopted['container'], $this->adopted['fields'], $this->adopted['variables'] ?? []);
    }

    private function ingress(): ?Ingress
    {
        $cluster = $this->cluster;
        $headers = fn (?array $list): array => collect($list ?? [])->mapWithKeys(fn (array $header): array => [(string) $header['name'] => (string) $header['value']])->all();

        return $cluster->ingress_class === null ? null : new Ingress(
            $cluster->ingress_class, $cluster->ingress_namespace ?? 'kube-system', $cluster->cluster_issuer,
            $this->force_https, $this->permanent_redirect, $this->www_redirect,
            $this->is_http_basic_auth_enabled ? "{$this->http_basic_auth_username}:{$this->http_basic_auth_password_hash}" : null,
            $this->ingress_allowed_ips ?? [], $headers($this->ingress_request_headers), $headers($this->ingress_response_headers),
            $this->is_gzip_enabled, $this->is_stripprefix_enabled,
        );
    }

    /** @return array{username: string, password: string}|null */
    public function registryLogin(string $image): ?array
    {
        $credential = $this->registryCredential;

        return $credential === null || $credential->team_id !== $this->team_id || ! $credential->matchesImage($image) ? null : ['username' => $credential->username, 'password' => $credential->password];
    }

    /** The login of the registry, in the form that Kubernetes reads. */
    private function pullConfig(): ?string
    {
        $credential = $this->registryCredential;

        return $credential === null || $credential->team_id !== $this->team_id ? null : json_encode(['auths' => [
            // Docker Hub has this name in a file of logins.
            in_array($credential->registry, ['docker.io', 'index.docker.io', 'registry-1.docker.io'], true) ? 'https://index.docker.io/v1/' : $credential->registry => [
                'username' => $credential->username, 'password' => $credential->password, 'auth' => base64_encode("{$credential->username}:{$credential->password}"),
            ],
        ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param  Collection<int, EnvironmentVariable>  $variables
     * @return array<string, string>
     */
    private function variables(Collection $variables): array
    {
        $values = $variables->mapWithKeys(fn (EnvironmentVariable $variable): array => [$variable->key => $this->value($variable)])->all();
        if ($this->include_coolify_default_variables) {
            $values += ['COOLIFY_APP_NAME' => $this->name, 'COOLIFY_PROJECT_NAME' => (string) $this->project?->name, 'COOLIFY_ENVIRONMENT_NAME' => (string) $this->environment?->name];
        }
        ksort($values);

        return $values;
    }

    private function value(EnvironmentVariable $variable): string
    {
        return (string) $variable->get_real_environment_variables_with_server($variable->value, $this);
    }
}
