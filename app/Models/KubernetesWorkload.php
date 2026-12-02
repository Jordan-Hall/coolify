<?php

namespace App\Models;

use App\Enums\ApplicationDeploymentStatus;
use App\Services\Kubernetes\Build\BuildPack;
use App\Services\Kubernetes\Build\BuildSpec;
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
use App\Traits\HasSecretManager;
use App\Traits\HasStars;
use App\Traits\ReleasesManagedDnsRecords;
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
    use ClearsGlobalSearchCache, HasFactory, HasSecretManager, HasStars, ReleasesManagedDnsRecords, ScopedByAccessGrants;

    public const string DEFAULT_PREVIEW_URL_TEMPLATE = '{{pr_id}}.{{domain}}';

    protected $guarded = [];

    protected $hidden = ['manual_webhook_secret_github', 'manual_webhook_secret_gitlab', 'manual_webhook_secret_bitbucket', 'manual_webhook_secret_gitea', 'secret_key', 'http_basic_auth_password', 'http_basic_auth_password_hash'];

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
        'is_spa' => false, 'is_git_submodules_enabled' => true, 'is_git_lfs_enabled' => true, 'is_git_shallow_clone_enabled' => true,
        'use_build_secrets' => false, 'inject_build_args_to_dockerfile' => true, 'include_source_commit_in_build' => false, 'disable_build_cache' => false, 'is_pull_request_from_fork' => false,
        'is_preview_deployments_enabled' => false, 'is_pr_deployments_public_enabled' => false, 'use_production_values_in_previews' => true, 'preview_url_template' => self::DEFAULT_PREVIEW_URL_TEMPLATE, 'preview_ttl_hours' => 168,
        'is_env_sorting_enabled' => false, 'include_coolify_default_variables' => true, 'redact_all_env_values_in_logs' => false,
    ];

    protected function casts(): array
    {
        return [
            ...array_fill_keys(['adopted', 'ports', 'published_ports', 'domain_routes', 'capabilities', 'command', 'arguments', 'custom_labels', 'node_selector', 'ingress_allowed_ips', 'ingress_request_headers', 'ingress_response_headers', 'failover_config'], 'array'),
            ...array_fill_keys(['manual_webhook_secret_github', 'manual_webhook_secret_gitlab', 'manual_webhook_secret_bitbucket', 'manual_webhook_secret_gitea', 'secret_key', 'http_basic_auth_password', 'http_basic_auth_password_hash'], 'encrypted'),
            ...array_fill_keys(['is_spa', 'is_git_submodules_enabled', 'is_git_lfs_enabled', 'is_git_shallow_clone_enabled', 'use_build_secrets', 'inject_build_args_to_dockerfile', 'include_source_commit_in_build', 'disable_build_cache', 'is_pull_request_from_fork', 'is_preview_deployments_enabled', 'is_pr_deployments_public_enabled', 'use_production_values_in_previews', 'is_deleting_volumes', 'is_maintenance_enabled', 'is_auto_cancel_enabled', 'is_auto_deploy_enabled', 'read_only_root', 'health_check_enabled', 'force_https', 'permanent_redirect', 'is_http_basic_auth_enabled', 'is_gzip_enabled', 'is_stripprefix_enabled', 'is_env_sorting_enabled', 'include_coolify_default_variables', 'redact_all_env_values_in_logs'], 'boolean'),
            ...array_fill_keys(['replicas', 'max_replicas', 'cpu_target', 'gpus', 'run_as_user', 'fs_group', 'drain_seconds', 'stop_seconds', 'restarts', 'health_check_port', 'health_check_interval', 'health_check_timeout', 'health_check_retries', 'health_check_start_period', 'deployment_command_timeout', 'pull_request_id', 'preview_ttl_hours'], 'integer'),
            'build_pack' => BuildPack::class,
            'pod_profile' => PodProfile::class,
            'deleting_at' => 'datetime',
            'preview_expires_at' => 'immutable_datetime',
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

    public function stack(): BelongsTo
    {
        return $this->belongsTo(KubernetesStack::class, 'kubernetes_stack_id');
    }

    public function isStackService(): bool
    {
        return $this->kubernetes_stack_id !== null;
    }

    public function registryCredential(): BelongsTo
    {
        return $this->belongsTo(RegistryCredential::class);
    }

    public function githubApp(): BelongsTo
    {
        return $this->belongsTo(GithubApp::class);
    }

    public function privateKey(): BelongsTo
    {
        return $this->belongsTo(PrivateKey::class);
    }

    public function previewOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'preview_of_id');
    }

    public function previews(): HasMany
    {
        return $this->hasMany(self::class, 'preview_of_id')->orderBy('pull_request_id');
    }

    public function preview_environment_variables(): MorphMany
    {
        return $this->morphMany(EnvironmentVariable::class, 'resourceable')->where('is_preview', true);
    }

    public function buildsFromSource(): bool
    {
        return $this->build_pack !== null;
    }

    public function buildsFromGit(): bool
    {
        return $this->build_pack?->hasRepository() ?? false;
    }

    public function isPreview(): bool
    {
        return $this->preview_of_id !== null;
    }

    public function canHavePreviews(): bool
    {
        return ! $this->isPreview() && ! $this->isAdopted() && $this->buildsFromGit();
    }

    /**
     * Variables a preview gets when deployed. Pull requests from forks never receive production
     * values, only variables explicitly scoped to previews.
     *
     * @return Collection<string, EnvironmentVariable>
     */
    public function resolvedPreviewVariables(bool $fromFork): Collection
    {
        $preview = $this->preview_environment_variables()->get()->toBase()->keyBy('key');
        if ($fromFork || ! $this->use_production_values_in_previews) {
            return $preview;
        }

        return $this->environment_variables()->get()->toBase()->keyBy('key')->merge($preview);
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

    public function backups(): MorphMany
    {
        return $this->morphMany(ScheduledDatabaseBackup::class, 'database')->orderBy('id');
    }

    public function external_secrets(): MorphMany
    {
        return $this->morphMany(KubernetesExternalSecret::class, 'resourceable')->orderBy('id');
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
        return $this->deployments()->where('status', ApplicationDeploymentStatus::FINISHED)->latest('id')->first();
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

        if ($deployed === null) {
            return false;
        }

        // Also when it makes no image of its own any more, or makes one now.
        return ! hash_equals($deployed->spec_hash, $this->spec($deployed->image)->hash())
            || (string) $deployed->build_hash !== (string) $this->buildSpec()?->hash($this->secret_key);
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
            environmentUuid: $this->environment->uuid, image: $image ?? $this->imageName(),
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
            runtimeClassName: filled($this->runtime_class_name) ? $this->runtime_class_name : null,
            externalSecretName: $this->external_secrets()->where('provider', KubernetesExternalSecret::PROVIDER_ESO)->where('enabled', true)->exists() ? $this->object_name.'-external-secrets' : null,
            topologySpreadKey: is_array($this->failover_config) && filled($this->failover_config['topology_spread_key'] ?? null) ? (string) $this->failover_config['topology_spread_key'] : null,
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

        if ($credential !== null && $credential->team_id === $this->team_id && $credential->matchesImage($image)) {
            return ['username' => $credential->username, 'password' => $credential->password];
        }
        $build = $this->buildCredential();

        return $build === null || ! $build->matchesImage($image) ? null : ['username' => $build->username, 'password' => $build->password];
    }

    /** What an application runs before its image is made is never pulled. */
    private function imageName(): string
    {
        return $this->build_pack === null || ($name = $this->buildRepository()) === null ? $this->image : "$name:{$this->uuid}";
    }

    /** Where its images go, without a tag. The registry of a cluster is for the team of the cluster only. */
    public function buildRepository(): ?string
    {
        return $this->build_repository ?? ($this->cluster->team_id === $this->team_id ? $this->cluster->build_repository : null);
    }

    private function buildCredential(): ?RegistryCredential
    {
        if ($this->build_pack === null) {
            return null;
        }
        $credential = $this->build_repository !== null ? $this->registryCredential : ($this->cluster->team_id === $this->team_id ? $this->cluster->buildRegistryCredential : null);

        return $credential?->team_id === $this->team_id ? $credential : null;
    }

    /** The logins of a build: the one that the application pulls with, and the one of where the image goes. */
    public function buildLogin(string $image): ?string
    {
        $store = $this->buildCredential();

        return self::logins([$this->registryCredential?->team_id === $this->team_id ? $this->registryCredential : null, $store?->matchesImage($image) ? $store : null]);
    }

    /** What the next deployment makes. Null for an application that runs an image that is there. */
    public function buildSpec(): ?BuildSpec
    {
        $pack = $this->build_pack;
        $image = $this->buildRepository();
        if ($pack === null || $image === null) {
            return null;
        }
        $values = $this->environment_variables()->where('is_buildtime', true)->get()->mapWithKeys(fn (EnvironmentVariable $variable): array => [$variable->key => (string) $this->value($variable)])->all();
        if ($this->include_coolify_default_variables) {
            $values += array_filter(['COOLIFY_APP_NAME' => $this->name, 'COOLIFY_PROJECT_NAME' => $this->project?->name, 'COOLIFY_ENVIRONMENT_NAME' => $this->environment?->name, 'COOLIFY_BRANCH' => $this->git_branch], filled(...));
        }
        ksort($values);
        $isSecret = $this->use_build_secrets || ! $pack->isDockerfile();

        return new BuildSpec(
            pack: $pack, image: $image,
            repository: $pack->hasRepository() ? $this->git_repository : null, ref: $pack->hasRepository() ? ($this->isPreview() && filled($this->pull_request_ref) ? $this->pull_request_ref : $this->git_branch) : null,
            commit: $pack->hasRepository() && $this->git_commit_sha !== 'HEAD' ? $this->git_commit_sha : null,
            baseDirectory: (string) $this->base_directory, dockerfileLocation: $this->dockerfile_location,
            dockerfile: $pack === BuildPack::Inline ? $this->dockerfile : null,
            publishDirectory: $this->publish_directory, target: $this->build_target,
            installCommand: $this->install_command, buildCommand: $this->build_command, startCommand: $this->build_start_command,
            staticImage: $this->static_image, nginxConfiguration: $pack->isServed($this->publish_directory) ? $this->nginxConfiguration() : null,
            hasSubmodules: $this->is_git_submodules_enabled, hasLfs: $this->is_git_lfs_enabled, isShallow: $this->is_git_shallow_clone_enabled,
            arguments: $isSecret ? [] : $values, secrets: $isSecret ? $values : [],
            injectsArguments: $this->inject_build_args_to_dockerfile, hasSourceCommit: $this->include_source_commit_in_build,
            isCacheDisabled: $this->disable_build_cache, isUntrusted: $this->is_pull_request_from_fork,
            isRegistryInsecure: $this->build_repository === null && $this->cluster->is_build_registry_insecure,
            githubAppId: $this->github_app_id, privateKeyId: $this->private_key_id,
        );
    }

    /** The web server does not run as root, so it cannot listen on port 80. */
    private function nginxConfiguration(): string
    {
        return filled($this->custom_nginx_configuration) ? $this->custom_nginx_configuration
            : preg_replace('/\Aserver\s*\{/', 'server { listen '.($this->ports[0] ?? 8080).';', ltrim(defaultNginxConfiguration($this->is_spa ? 'spa' : 'static')));
    }

    /** The login of the registry, in the form that Kubernetes reads. */
    private function pullConfig(): ?string
    {
        return self::logins([$this->registryCredential?->team_id === $this->team_id ? $this->registryCredential : null, $this->buildCredential()]);
    }

    /** @param list<?RegistryCredential> $credentials The later one is taken when two are for one registry. */
    private static function logins(array $credentials): ?string
    {
        $auths = [];
        foreach (array_filter($credentials) as $credential) {
            // Docker Hub has this name in a file of logins.
            $registry = in_array($credential->registry, ['docker.io', 'index.docker.io', 'registry-1.docker.io'], true) ? 'https://index.docker.io/v1/' : $credential->registry;
            $auths[$registry] = ['username' => $credential->username, 'password' => $credential->password, 'auth' => base64_encode("{$credential->username}:{$credential->password}")];
        }

        return $auths === [] ? null : json_encode(['auths' => $auths], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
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
        $resolved = $this->environmentVariableUsesSecretManager($variable)
            ? $this->resolveSecretManagerEnvironmentVariableValue($variable)
            : $variable->value;

        return (string) $variable->get_real_environment_variables_with_server($resolved, $this);
    }
}
