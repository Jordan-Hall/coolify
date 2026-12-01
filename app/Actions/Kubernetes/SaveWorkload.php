<?php

namespace App\Actions\Kubernetes;

use App\Actions\Node\Build\IssueNodeGitCredential;
use App\Actions\Node\CreateClusterDockerImageWorkload;
use App\Actions\Node\UpdateNodeWorkloadDomains;
use App\Actions\Node\UpdateNodeWorkloadProxyOptions;
use App\Actions\Node\UpdateNodeWorkloadSettings;
use App\Models\KubernetesWorkload;
use App\Models\RegistryCredential;
use App\Models\User;
use App\Rules\ManualWebhookSecret;
use App\Rules\ValidGitBranch;
use App\Rules\ValidGitRepositoryUrl;
use App\Services\Kubernetes\Build\BuildPack;
use App\Services\Kubernetes\Deploy\PodProfile;
use App\Services\Kubernetes\Deploy\Quantity;
use App\Services\Kubernetes\Deploy\TakenDomains;
use App\Support\ValidationPatterns;
use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\MessageBag;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Saves settings of an application. The next deployment uses them.
 *
 * Screens, API and MCP all come here, so one set of rules holds. Only what is given is changed.
 */
final class SaveWorkload
{
    private const array PROXY = ['is_http_basic_auth_enabled', 'http_basic_auth_username', 'http_basic_auth_password', 'ingress_allowed_ips', 'ingress_request_headers', 'ingress_response_headers', 'is_gzip_enabled', 'is_stripprefix_enabled'];

    private const array REDIRECTS = ['www_redirect', 'force_https', 'permanent_redirect'];

    private const array WEBHOOK_SECRETS = ['manual_webhook_secret_github', 'manual_webhook_secret_gitlab', 'manual_webhook_secret_bitbucket', 'manual_webhook_secret_gitea'];

    private const array PATH_RULES = ['nullable', 'string', 'max:512', 'regex:/^\/?[A-Za-z0-9._\/-]*$/', 'not_regex:/(^|\/)\.\.(\/|$)/'];

    /** What an adopted application may change, in addition to what does not reach the cluster. */
    private const array ADOPTED = ['image' => ['image'], 'replicas' => ['replicas'], 'resources' => ['cpu_request', 'cpu_limit', 'memory_request', 'memory_limit'], 'env' => []];

    private const array LOCAL = ['name', 'description', 'is_auto_cancel_enabled', 'is_env_sorting_enabled', 'redact_all_env_values_in_logs'];

    private const array PROTECTED_LABELS = ['app.kubernetes.io', 'coolify.io', 'kubernetes.io', 'k8s.io'];

    private const string CPU = '/\A([1-9]\d{0,6}m|(?=.*[1-9])\d{1,4}(\.\d{1,3})?)\z/';

    private const string MEMORY = '/\A(?=.*[1-9])\d{1,12}(\.\d{1,3})?(Ki|Mi|Gi|Ti|k|M|G|T)?\z/';

    /** @return list<string> The settings of an adopted application that Coolify took over. */
    public static function adoptedSettings(KubernetesWorkload $workload): array
    {
        return [...self::LOCAL, ...array_merge(...array_map(fn (string $field): array => self::ADOPTED[$field], $workload->adoption()?->fields ?? []))];
    }

    /** @return list<string> The settings that run() accepts. */
    public static function settings(): array
    {
        return [...array_filter(array_keys(self::rules()), fn (string $key): bool => ! str_contains($key, '*')), 'start_command', ...self::PROXY, ...self::REDIRECTS, ...self::WEBHOOK_SECRETS, 'domain_routes', 'registry_credential_uuid', 'github_app_uuid', 'private_key_uuid'];
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    public static function run(KubernetesWorkload $workload, array $data, User $user): KubernetesWorkload
    {
        Gate::forUser($user)->authorize('update', $workload);
        $data = Arr::only($data, self::settings());
        self::refuseForeign($workload, $data);
        $values = [
            ...self::plain($data),
            ...self::startCommand($data),
            ...self::credential($workload, $data, $user),
            ...self::gitCredentials($workload, $data, $user),
            ...self::webhookSecrets($workload, $data),
        ];
        if (($proxy = Arr::only($data, self::PROXY)) !== []) {
            $values = [...$values, ...UpdateNodeWorkloadProxyOptions::validated($workload, $proxy, $user)];
        }
        $routing = null;
        if (array_key_exists('domain_routes', $data) || Arr::hasAny($data, self::REDIRECTS)) {
            $routes = $data['domain_routes'] ?? ($workload->domain_routes ?? []);
            is_array($routes) && array_all($routes, fn (mixed $route): bool => is_array($route)) || throw ValidationException::withMessages(['routes' => 'Give a list of domains.']);
            $routing = app(UpdateNodeWorkloadDomains::class)->validated($workload, array_map(self::routable(...), array_values($routes)), $user, Arr::only($data, self::REDIRECTS));
            $values = [...$values, 'domain_routes' => array_map(fn (array $route): array => ['path' => $route['path'] === '' ? '/' : $route['path']] + $route, $routing['routes']), ...$routing['redirects']];
        }

        $save = function () use ($workload, $values, $routing, $user): array {
            return DB::transaction(function () use ($workload, $values, $routing, $user): array {
                $now = KubernetesWorkload::withoutGlobalScopes()->lockForUpdate()->findOrFail($workload->id);
                $before = $now->spec()->problems();
                $now->fill($values);
                $routing !== null && self::refuseTaken($now, $routing['domains'], $user);
                self::refuseUnequal($now);
                if ($now->health_check_type === 'cmd' && blank($now->health_check_command)) {
                    throw ValidationException::withMessages(['health_check_command' => 'Enter the command of the health check.']);
                }
                // What is wrong already must not stop a person from changing something else.
                $problems = array_diff($now->spec()->problems(), $before);
                $problems === [] || throw ValidationException::withMessages(['settings' => array_values($problems)]);
                $changed = array_keys($now->getDirty());
                $now->save();

                return $changed;
            });
        };
        $changed = $routing === null ? $save() : UpdateNodeWorkloadDomains::withLock($save);
        if ($changed !== []) {
            // Names only. A value may be a secret.
            auditLog('kubernetes.workload.updated', [
                'resource' => 'kubernetes_workload', 'team_id' => $workload->team_id, 'workload_uuid' => $workload->uuid, 'fields' => array_values(array_diff($changed, ['updated_at'])),
                'audit_description' => "Settings of {$workload->name} changed",
            ]);
        }

        return $workload->refresh();
    }

    /** @return array<string, list<mixed>> */
    private static function rules(): array
    {
        $seconds = ['integer', 'between:0,3600'];
        $quantity = fn (string $pattern): array => ['nullable', 'string', "regex:$pattern"];
        $name = fn (string $attribute, mixed $value, Closure $fail) => str_contains((string) $value, "\0") && $fail('This text is not allowed.');

        return [
            'name' => ValidationPatterns::nameRules(),
            'description' => ValidationPatterns::descriptionRules(),
            'image' => ['string', 'max:1000', self::imageRule()],
            'ports' => ['array', 'max:20'], 'ports.*' => ['integer', 'distinct', 'between:1,65535'],
            'published_ports' => ['array', 'max:20'], 'published_ports.*' => ['integer', 'between:1,65535'],
            'replicas' => ['integer', 'between:0,1000'],
            'max_replicas' => ['nullable', 'integer', 'between:1,1000'],
            'cpu_target' => ['integer', 'between:1,100'],
            'cpu_request' => $quantity(self::CPU), 'cpu_limit' => $quantity(self::CPU),
            'memory_request' => $quantity(self::MEMORY), 'memory_limit' => $quantity(self::MEMORY),
            'gpus' => ['integer', 'between:0,64'],
            'gpu_resource' => ['string', 'max:253'],
            'node_selector' => ['array', 'max:20'], 'node_selector.*' => ['string', 'max:63'],
            'pod_profile' => ['string', Rule::enum(PodProfile::class)],
            'run_as_user' => ['nullable', 'integer', 'between:0,2147483647'],
            'fs_group' => ['nullable', 'integer', 'between:0,2147483647'],
            'capabilities' => ['array', 'max:20'], 'capabilities.*' => ['string', 'distinct', 'max:40'],
            'read_only_root' => ['boolean'],
            'command' => ['array', 'max:64'], 'command.*' => ['string', 'max:4096', $name],
            'arguments' => ['array', 'max:64'], 'arguments.*' => ['string', 'max:4096', $name],
            'custom_labels' => ['array', 'max:50', self::labelsRule()], 'custom_labels.*' => ['present', 'string', 'regex:/\A([A-Za-z0-9]([-A-Za-z0-9_.]{0,61}[A-Za-z0-9])?)?\z/'],
            'drain_seconds' => $seconds, 'stop_seconds' => $seconds,
            'health_check_enabled' => ['boolean'],
            'health_check_type' => ['in:http,tcp,cmd'],
            'health_check_command' => ['nullable', 'string', 'max:4096', $name],
            'health_check_path' => ['string', 'max:1024', 'regex:#\A/[\x21-\x7e]*\z#'],
            'health_check_port' => ['nullable', 'integer', 'between:1,65535'],
            'health_check_host' => ['nullable', 'string', 'max:253', 'regex:/\A[A-Za-z0-9.:\[\]-]+\z/'],
            'health_check_scheme' => ['in:http,https'],
            'health_check_interval' => ['integer', 'between:1,3600'], 'health_check_timeout' => ['integer', 'between:1,3600'],
            'health_check_retries' => ['integer', 'between:1,1000'], 'health_check_start_period' => ['integer', 'between:0,3600'],
            'pre_deployment_command' => ['nullable', 'string', 'max:10000', $name], 'post_deployment_command' => ['nullable', 'string', 'max:10000', $name],
            'deployment_command_timeout' => ['integer', 'between:1,86400'],
            'build_pack' => ['nullable', 'string', Rule::enum(BuildPack::class)],
            'git_repository' => ['nullable', 'string', 'max:2048', new ValidGitRepositoryUrl],
            'git_branch' => ['nullable', 'string', 'max:255', new ValidGitBranch],
            'git_commit_sha' => ['nullable', 'string', 'max:64', 'regex:/\A(HEAD|[0-9a-f]{40}|[0-9a-f]{64})\z/'],
            'base_directory' => self::PATH_RULES,
            'dockerfile_location' => self::PATH_RULES,
            'publish_directory' => self::PATH_RULES,
            'dockerfile' => ['nullable', 'string', 'max:100000', $name],
            'build_target' => ValidationPatterns::dockerTargetRules(),
            'install_command' => ['nullable', 'string', 'max:10000', $name],
            'build_command' => ['nullable', 'string', 'max:10000', $name],
            'build_start_command' => ['nullable', 'string', 'max:10000', $name],
            'static_image' => ['nullable', 'string', 'max:1000', self::imageRule(nullable: true)],
            'custom_nginx_configuration' => ['nullable', 'string', 'max:100000', $name],
            'watch_paths' => ['nullable', 'string', 'max:10000', $name],
            'build_repository' => ['nullable', 'string', 'max:255', 'regex:'.ValidationPatterns::DOCKER_IMAGE_NAME_PATTERN, 'not_regex:/@/', 'not_regex:/^localhost\//'],
            'preview_url_template' => ['string', 'max:255', 'regex:/\A[a-z0-9.{}_-]+\z/i', 'regex:/\{\{domain\}\}/', 'regex:/\{\{(pr_id|random)\}\}/'],
            'preview_ttl_hours' => ['nullable', 'integer', 'between:1,8760'],
            ...array_fill_keys(['is_auto_cancel_enabled', 'is_auto_deploy_enabled', 'is_env_sorting_enabled', 'include_coolify_default_variables', 'redact_all_env_values_in_logs',
                'is_spa', 'is_git_submodules_enabled', 'is_git_lfs_enabled', 'is_git_shallow_clone_enabled', 'use_build_secrets', 'inject_build_args_to_dockerfile', 'include_source_commit_in_build', 'disable_build_cache',
                'is_preview_deployments_enabled', 'is_pr_deployments_public_enabled', 'use_production_values_in_previews'], ['boolean']),
        ];
    }

    private static function plain(array $data): array
    {
        $rules = array_filter(self::rules(), fn (string $key): bool => array_key_exists(explode('.', $key)[0], $data), ARRAY_FILTER_USE_KEY);
        foreach ($rules as $key => $rule) {
            // A column that has a default has no "nothing".
            if (! str_contains($key, '*') && ! in_array('nullable', $rule, true)) {
                $rules[$key] = ['required', ...array_filter($rule, fn (mixed $one): bool => $one !== 'required')];
                in_array('array', $rule, true) && $rules[$key] = ['present', ...$rule];
            }
        }
        $values = Validator::make($data, $rules, [
            ...ValidationPatterns::nameMessages(),
            'cpu_request.regex' => 'A CPU amount is a number of cores such as 0.5, or of thousandths such as 500m.', 'cpu_limit.regex' => 'A CPU amount is a number of cores such as 0.5, or of thousandths such as 500m.',
            'memory_request.regex' => 'A memory amount has a unit, such as 512Mi or 2Gi.', 'memory_limit.regex' => 'A memory amount has a unit, such as 512Mi or 2Gi.',
            'health_check_path.regex' => 'The path of the health check starts with a / and has no spaces.',
            'build_repository.regex' => 'Enter an image repository without a tag, for example ghcr.io/acme/api.',
            'build_repository.not_regex' => 'Enter an image repository in a registry, without a digest.',
            'git_commit_sha.regex' => 'Enter HEAD or a full commit SHA.',
        ])->validate();
        foreach ($values as $key => $value) {
            $values[$key] = match (true) {
                in_array('integer', $rules[$key], true) && $value !== null => (int) $value,
                in_array($key, ['ports', 'published_ports'], true) => array_map(intval(...), $value),
                in_array($key, ['image', 'static_image', 'build_repository', 'git_repository', 'git_branch', 'git_commit_sha', 'build_target'], true) && is_string($value) => trim($value) === '' ? null : trim($value),
                default => $value,
            };
        }

        return $values;
    }

    private static function startCommand(array $data): array
    {
        if (! array_key_exists('start_command', $data)) {
            return [];
        }
        is_string($data['start_command'] ?? '') || throw ValidationException::withMessages(['start_command' => 'The start command is text.']);
        $errors = new MessageBag;
        $arguments = UpdateNodeWorkloadSettings::parseStartCommand((string) $data['start_command'], $errors);
        $errors->isEmpty() || throw ValidationException::withMessages($errors->messages());

        return ['arguments' => $arguments];
    }

    private static function credential(KubernetesWorkload $workload, array $data, User $user): array
    {
        $pack = array_key_exists('build_pack', $data) ? BuildPack::tryFrom((string) $data['build_pack']) : $workload->build_pack;
        $target = $pack === null
            ? (string) ($data['image'] ?? $workload->image)
            : (array_key_exists('build_repository', $data) ? (string) ($data['build_repository'] ?? '') : (string) ($workload->build_repository ?? ''));
        if (! array_key_exists('registry_credential_uuid', $data)) {
            $kept = $workload->registryCredential;

            // It stays out of the cluster when it is for another registry.
            return $kept !== null && $target !== '' && ! $kept->matchesImage($target) ? ['registry_credential_id' => null] : [];
        }
        if (blank($data['registry_credential_uuid'])) {
            return ['registry_credential_id' => null];
        }
        $credential = is_string($data['registry_credential_uuid']) ? RegistryCredential::query()->where(['team_id' => $workload->team_id, 'uuid' => $data['registry_credential_uuid']])->first() : null;
        if ($credential === null) {
            throw ValidationException::withMessages(['registry_credential_uuid' => 'Select a registry credential of this team.']);
        }
        if ($target !== '' && ! $credential->matchesImage($target)) {
            throw ValidationException::withMessages(['registry_credential_uuid' => "This credential is for {$credential->registry}, but the image is in another registry."]);
        }
        if ($credential->id !== $workload->registry_credential_id) {
            Gate::forUser($user)->authorize('useTeamCredentials', $workload);
        }

        return ['registry_credential_id' => $credential->id];
    }

    /** @return array<string, ?int> */
    private static function gitCredentials(KubernetesWorkload $workload, array $data, User $user): array
    {
        $updates = [];
        if (array_key_exists('github_app_uuid', $data)) {
            if (blank($data['github_app_uuid'])) {
                $updates['github_app_id'] = null;
            } else {
                $app = is_string($data['github_app_uuid']) ? IssueNodeGitCredential::githubApps($workload->team_id)->where('uuid', $data['github_app_uuid'])->first() : null;
                if ($app === null) {
                    throw ValidationException::withMessages(['github_app_uuid' => 'Select an installed GitHub App of this team.']);
                }
                if ($app->id !== $workload->github_app_id) {
                    Gate::forUser($user)->authorize('useTeamCredentials', $workload);
                }
                $updates['github_app_id'] = $app->id;
            }
        }
        if (array_key_exists('private_key_uuid', $data)) {
            if (blank($data['private_key_uuid'])) {
                $updates['private_key_id'] = null;
            } else {
                $key = is_string($data['private_key_uuid']) ? IssueNodeGitCredential::privateKeys($workload->team_id)->where('uuid', $data['private_key_uuid'])->first() : null;
                if ($key === null) {
                    throw ValidationException::withMessages(['private_key_uuid' => 'Select a deploy key of this team.']);
                }
                if ($key->id !== $workload->private_key_id) {
                    Gate::forUser($user)->authorize('useTeamCredentials', $workload);
                }
                $updates['private_key_id'] = $key->id;
            }
        }
        $appId = array_key_exists('github_app_id', $updates) ? $updates['github_app_id'] : $workload->github_app_id;
        $keyId = array_key_exists('private_key_id', $updates) ? $updates['private_key_id'] : $workload->private_key_id;
        if ($appId !== null && $keyId !== null) {
            throw ValidationException::withMessages(['github_app_uuid' => 'Use a GitHub App or a deploy key, not both.']);
        }

        return $updates;
    }

    /** @return array<string, ?string> */
    private static function webhookSecrets(KubernetesWorkload $workload, array $data): array
    {
        $subset = Arr::only($data, self::WEBHOOK_SECRETS);
        if ($subset === []) {
            return [];
        }
        $rules = [];
        foreach (array_keys($subset) as $field) {
            $rules[$field] = ['nullable', 'string', 'max:255', new ManualWebhookSecret($workload->{$field})];
        }
        $validated = Validator::make($subset, $rules)->validate();

        return array_map(fn (?string $value): ?string => $value === '' ? null : $value, $validated);
    }

    private static function refuseForeign(KubernetesWorkload $workload, array $data): void
    {
        $adopted = $workload->adoption();
        if ($adopted === null) {
            return;
        }
        $mine = self::adoptedSettings($workload);
        // A form sends everything. Only a change of something that Coolify does not own is refused.
        $foreign = array_filter(array_diff(array_keys($data), $mine), fn (string $key): bool => ! self::isSame($workload, $key, $data[$key]));
        if ($foreign !== []) {
            throw ValidationException::withMessages(array_fill_keys($foreign, 'Coolify did not take this over. Change it where the application comes from.'));
        }
    }

    private static function isSame(KubernetesWorkload $workload, string $key, mixed $value): bool
    {
        $now = match ($key) {
            'start_command' => $workload->arguments ?? [],
            'registry_credential_uuid' => $workload->registryCredential?->uuid,
            'github_app_uuid' => $workload->githubApp?->uuid,
            'private_key_uuid' => $workload->privateKey?->uuid,
            'build_pack' => $workload->build_pack?->value,
            'pod_profile' => $workload->pod_profile->value,
            default => $workload->{$key},
        };

        return $now == $value || (blank($now) && blank($value));
    }

    /** @param list<string> $hosts */
    private static function refuseTaken(KubernetesWorkload $workload, array $hosts, User $user): void
    {
        if ($hosts === []) {
            return;
        }
        $taken = TakenDomains::of($workload, TakenDomains::saved($workload));
        $message = $taken === [] ? null : $taken[0].' is already used by another application of the cluster.';
        $message ??= array_first(array_map(fn (array $conflict): string => $conflict['message'], clusterApplicationDomainConflicts(collect($hosts), $workload->team_id)))
            ?? legacyResourceDomainConflict($hosts, $workload->team_id, $user);
        $message === null || throw ValidationException::withMessages(['routes' => $message]);
    }

    /** Kubernetes refuses a request above its limit, only later. */
    private static function refuseUnequal(KubernetesWorkload $workload): void
    {
        foreach (['cpu', 'memory'] as $kind) {
            [$request, $limit] = [Quantity::of($workload->{"{$kind}_request"}), Quantity::of($workload->{"{$kind}_limit"})];
            if ($request !== null && $limit !== null && $request > $limit && $workload->isDirty(["{$kind}_request", "{$kind}_limit"])) {
                throw ValidationException::withMessages(["{$kind}_limit" => 'The limit is lower than the request.']);
            }
        }
    }

    /** The whole domain has the path / here, and none at Node clusters. */
    private static function routable(array $route): array
    {
        foreach (['scheme', 'host', 'port', 'path'] as $key) {
            is_scalar($route[$key] ?? '') || throw ValidationException::withMessages(['routes' => 'Give a list of domains.']);
        }

        return $route;
    }

    private static function imageRule(bool $nullable = false): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($nullable): void {
            if ($nullable && ($value === null || $value === '')) {
                return;
            }
            $image = is_string($value) ? trim($value) : '';
            [$rest, $digest] = str_contains($image, '@') ? explode('@', $image, 2) : [$image, null];
            $tag = preg_match('/:([^:\/]+)\z/', $rest, $match) === 1 ? $match[1] : null;
            $name = $tag === null ? $rest : substr($rest, 0, -strlen($tag) - 1);
            $isGood = preg_match(ValidationPatterns::DOCKER_IMAGE_NAME_PATTERN, $name) === 1
                && ($tag === null || preg_match('/\A\w[\w.-]{0,127}\z/', $tag) === 1)
                && ($digest === null || preg_match('/\Asha256:[a-f0-9]{64}\z/', $digest) === 1)
                && preg_match('/\A[\x21-\x7e]+\z/', CreateClusterDockerImageWorkload::qualifiedImage($image)) === 1;
            $isGood || $fail('Enter an image such as nginx:1.29 or ghcr.io/owner/app:1.2.');
        };
    }

    private static function labelsRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            foreach (is_array($value) ? array_keys($value) : [] as $key) {
                $prefix = str_contains((string) $key, '/') ? explode('/', (string) $key)[0] : '';
                if (preg_match('#\A([a-z0-9]([-a-z0-9.]{0,251}[a-z0-9])?/)?[A-Za-z0-9]([-A-Za-z0-9_.]{0,61}[A-Za-z0-9])?\z#', (string) $key) !== 1) {
                    $fail('A label has a name such as team or example.com/team.');
                } elseif (array_any(self::PROTECTED_LABELS, fn (string $domain): bool => $prefix === $domain || str_ends_with($prefix, ".$domain"))) {
                    $fail("Labels of $prefix are for Kubernetes and Coolify.");
                }
            }
        };
    }
}
