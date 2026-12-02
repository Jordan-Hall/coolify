<?php

namespace App\Actions\Kubernetes;

use App\Actions\Node\DeployNodePreview;
use App\Actions\Node\UpdateNodeWorkloadDomains;
use App\Enums\CancelPreviousDeployments;
use App\Models\EnvironmentVariable;
use App\Models\KubernetesCluster;
use App\Models\KubernetesDeployment;
use App\Models\KubernetesNamespace;
use App\Models\KubernetesObject;
use App\Models\KubernetesWorkload;
use App\Models\User;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\Data\Outcome;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;
use App\Services\Kubernetes\ObjectHealth;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Deploys a pull request of a Git Kubernetes application into an isolated preview namespace
 * with a ResourceQuota, LimitRange, generated preview domain, and expiry timestamp.
 */
final class DeployPreview
{
    public const string PREVIEW_LABEL = 'coolify.io/preview';

    public const string PARENT_LABEL = 'coolify.io/preview-of';

    /** Settings a preview inherits from its parent at each deployment. */
    private const array COPIED_COLUMNS = [
        'team_id', 'project_id', 'environment_id', 'kubernetes_cluster_id',
        'build_pack', 'git_repository', 'git_branch', 'github_app_id', 'private_key_id',
        'base_directory', 'dockerfile_location', 'publish_directory', 'build_target',
        'install_command', 'build_command', 'build_start_command', 'static_image', 'custom_nginx_configuration', 'is_spa',
        'is_git_submodules_enabled', 'is_git_lfs_enabled', 'is_git_shallow_clone_enabled',
        'use_build_secrets', 'inject_build_args_to_dockerfile', 'include_source_commit_in_build', 'disable_build_cache',
        'build_repository', 'registry_credential_id',
        'ports', 'command', 'arguments', 'cpu_request', 'cpu_limit', 'memory_request', 'memory_limit',
        'pod_profile', 'run_as_user', 'fs_group', 'capabilities', 'read_only_root', 'node_selector',
        'drain_seconds', 'stop_seconds',
        'health_check_enabled', 'health_check_type', 'health_check_command', 'health_check_path',
        'health_check_port', 'health_check_host', 'health_check_scheme', 'health_check_interval',
        'health_check_timeout', 'health_check_retries', 'health_check_start_period',
        'pre_deployment_command', 'post_deployment_command', 'deployment_command_timeout',
        'www_redirect', 'force_https', 'permanent_redirect',
        'is_http_basic_auth_enabled', 'http_basic_auth_username', 'http_basic_auth_password', 'http_basic_auth_password_hash',
        'ingress_allowed_ips', 'ingress_request_headers', 'ingress_response_headers', 'is_gzip_enabled', 'is_stripprefix_enabled',
        'include_coolify_default_variables', 'redact_all_env_values_in_logs', 'is_env_sorting_enabled',
    ];

    private const array VARIABLE_COLUMNS = [
        'value', 'comment', 'order', 'is_multiline', 'is_literal', 'is_runtime', 'is_buildtime',
        'is_shown_once', 'is_required', 'is_file_secret', 'secret_file_uid', 'secret_file_gid', 'secret_file_mode',
        'uses_legacy_escaping', 'preserve_compose_null',
    ];

    /**
     * @return array{preview: KubernetesWorkload, deployment: KubernetesDeployment, domain_error: ?string}
     */
    public static function run(
        KubernetesWorkload $parent,
        int $pullRequestId,
        ?string $commitSha,
        string $ref,
        ?string $url = null,
        bool $fromFork = false,
        ?User $requestedBy = null,
    ): array {
        if (! kubernetesEnabled()) {
            throw new KubernetesException(ErrorCode::Refused, 'Kubernetes is switched off.');
        }
        $existing = KubernetesWorkload::withoutGlobalScopes()
            ->where('preview_of_id', $parent->id)
            ->where('pull_request_id', $pullRequestId)
            ->exists();
        if ($requestedBy !== null) {
            Gate::forUser($requestedBy)->authorize($existing ? 'deploy' : 'update', $parent);
        }
        $parent = KubernetesWorkload::withoutGlobalScopes()->findOrFail($parent->id);
        self::ensureDeployable($parent, $pullRequestId, $commitSha, $ref, $fromFork);

        // Parent's namespace must still be deployable by the team.
        $parentAllowed = app(KubernetesAccess::class)->deployable($parent->team_id, $parent->cluster, $parent->namespace);
        if ($parentAllowed === null || $parentAllowed->uid !== $parent->namespace_uid) {
            throw new KubernetesException(ErrorCode::Refused, "Applications of this team may not run in the namespace {$parent->namespace}.");
        }

        $previewNamespace = self::namespaceName($parent, $pullRequestId);
        $expiresAt = $parent->preview_ttl_hours !== null ? now()->addHours((int) $parent->preview_ttl_hours) : null;

        [$preview, $created] = DB::transaction(function () use ($parent, $pullRequestId, $ref, $url, $fromFork, $previewNamespace, $expiresAt, $existing, $requestedBy): array {
            KubernetesWorkload::withoutGlobalScopes()->lockForUpdate()->findOrFail($parent->id);
            $preview = KubernetesWorkload::withoutGlobalScopes()
                ->where('preview_of_id', $parent->id)
                ->where('pull_request_id', $pullRequestId)
                ->lockForUpdate()
                ->first();
            if ($preview?->deleting_at !== null) {
                throw new RuntimeException("The preview of pull request #{$pullRequestId} is being removed. Deploy it again when the removal finishes.");
            }
            $values = [
                ...$parent->only(self::COPIED_COLUMNS),
                'replicas' => 1,
                'max_replicas' => null,
                'pull_request_html_url' => $url ?? $preview?->pull_request_html_url,
                'pull_request_ref' => $ref,
                'is_pull_request_from_fork' => $fromFork,
                'preview_expires_at' => $expiresAt,
            ];
            $created = $preview === null;
            if ($created && $existing && $requestedBy !== null) {
                Gate::forUser($requestedBy)->authorize('update', $parent);
            }
            if ($created) {
                $preview = KubernetesWorkload::create([
                    ...$values,
                    'preview_of_id' => $parent->id,
                    'pull_request_id' => $pullRequestId,
                    'name' => Str::limit($parent->name, 220, '')."-pr-{$pullRequestId}",
                    'object_name' => Str::limit($parent->object_name, 30, '')."-pr-{$pullRequestId}",
                    'namespace' => $previewNamespace,
                    'preview_namespace' => $previewNamespace,
                    'namespace_uid' => '',
                    'image' => 'new',
                ]);
            } else {
                $preview->update($values);
            }
            self::syncVolumes($parent, $preview);
            self::writeVariables($preview, $parent->resolvedPreviewVariables($fromFork));

            return [$preview->refresh(), $created];
        });

        // Provision isolated namespace with ResourceQuota and LimitRange before deploying.
        $nsUid = self::ensureNamespace($parent->cluster, $parent, $preview, $previewNamespace);
        if ($preview->namespace_uid !== $nsUid || $preview->namespace !== $previewNamespace) {
            $preview->update(['namespace' => $previewNamespace, 'preview_namespace' => $previewNamespace, 'namespace_uid' => $nsUid]);
            $preview->refresh();
        }

        $domainError = $created ? self::applyDomains($parent, $preview, $requestedBy) : null;
        $deployment = DeployWorkload::deploy(
            $preview->refresh(),
            $requestedBy,
            $requestedBy === null ? 'webhook' : 'manual',
            commit: $commitSha,
            cancelPrevious: CancelPreviousDeployments::BUILDING,
        );

        return ['preview' => $preview->refresh(), 'deployment' => $deployment, 'domain_error' => $domainError];
    }

    /** The ref of a pull request for a manual or API deploy. */
    public static function manualRef(KubernetesWorkload $parent, int $number): string
    {
        $host = strtolower((string) (parse_url((string) preg_replace('#\A[^@/]+@([^:/]+):#', 'ssh://$1/', (string) $parent->git_repository), PHP_URL_HOST) ?? ''));

        return match (true) {
            str_contains($host, 'bitbucket') => throw new RuntimeException('Bitbucket has no ref of a pull request. Its previews deploy from the pull request webhook.'),
            str_contains($host, 'gitlab') => "refs/merge-requests/{$number}/head",
            default => "refs/pull/{$number}/head",
        };
    }

    /** DNS-1123 valid preview namespace name (at most 63 chars). */
    public static function namespaceName(KubernetesWorkload $parent, int $pullRequestId): string
    {
        $slug = trim(preg_replace('/[^a-z0-9-]+/', '-', strtolower($parent->object_name)), '-');
        $hash = substr(hash('sha256', $parent->uuid), 0, 8);
        $suffix = "-pr-{$pullRequestId}";
        $maxBase = max(4, 63 - strlen('pr-') - strlen($hash) - 1 - strlen($suffix));
        $base = substr($slug ?: 'app', 0, $maxBase);

        return trim("pr-{$base}-{$hash}{$suffix}", '-');
    }

    /** @return list<array{scheme: string, host: string, port: int, path: string, noindex: bool}> */
    public static function previewRoutes(KubernetesWorkload $parent, int $pullRequestId): array
    {
        $routes = $parent->domain_routes ?? [];
        if ($routes === []) {
            return [];
        }
        $template = filled($parent->preview_url_template) ? $parent->preview_url_template : KubernetesWorkload::DEFAULT_PREVIEW_URL_TEMPLATE;
        $random = Str::lower(Str::random(8));
        $host = fn (string $domain): string => str_replace(['{{domain}}', '{{pr_id}}', '{{random}}'], [$domain, (string) $pullRequestId, $random], $template);

        return array_map(fn (array $route): array => [
            'scheme' => (string) ($route['scheme'] ?? 'https'),
            'host' => strtolower($host((string) $route['host'])),
            'port' => (int) ($route['port'] ?? 80),
            'path' => (string) ($route['path'] ?? '/'),
            'noindex' => true,
        ], $routes);
    }

    /** Creates or updates the isolated preview namespace, ResourceQuota and LimitRange. */
    private static function ensureNamespace(KubernetesCluster $cluster, KubernetesWorkload $parent, KubernetesWorkload $preview, string $name): string
    {
        $gateway = app(KubernetesGateway::class);
        $labels = [
            'app.kubernetes.io/managed-by' => 'coolify',
            self::PREVIEW_LABEL => $preview->uuid,
            self::PARENT_LABEL => $parent->uuid,
            'pod-security.kubernetes.io/enforce' => 'restricted',
        ];
        $manifests = [
            ['apiVersion' => 'v1', 'kind' => 'Namespace', 'metadata' => ['name' => $name, 'labels' => $labels]],
            [
                'apiVersion' => 'v1', 'kind' => 'ResourceQuota',
                'metadata' => ['name' => 'coolify-preview-quota', 'namespace' => $name, 'labels' => $labels],
                'spec' => ['hard' => array_filter([
                    'limits.cpu' => $cluster->preview_cpu_quota ?: '2',
                    'limits.memory' => $cluster->preview_memory_quota ?: '2Gi',
                    'pods' => (string) ($cluster->preview_pod_quota ?: 10),
                ], filled(...))],
            ],
            [
                'apiVersion' => 'v1', 'kind' => 'LimitRange',
                'metadata' => ['name' => 'coolify-preview-limits', 'namespace' => $name, 'labels' => $labels],
                'spec' => ['limits' => [[
                    'type' => 'Container',
                    'default' => ['cpu' => '500m', 'memory' => '512Mi'],
                    'defaultRequest' => ['cpu' => '50m', 'memory' => '64Mi'],
                ]]],
            ],
        ];
        foreach ($gateway->apply($cluster, $manifests) as $result) {
            if ($result->outcome === Outcome::Failed) {
                throw new KubernetesException($result->code ?? ErrorCode::Invalid, "{$result->object->kind} {$result->object->name}: {$result->error}", $result->conflicts);
            }
        }
        $live = $gateway->read($cluster, new ObjectRef('v1', 'Namespace', $name));
        $uid = (string) ($live['metadata']['uid'] ?? '');
        if ($uid === '') {
            throw new KubernetesException(ErrorCode::Invalid, "Namespace $name has no UID.");
        }
        // Reconcile inventory so the new namespace exists in kubernetes_objects and DeployWorkload authorises it immediately.
        ReconcileKubernetesInventory::run($cluster);
        $ns = $cluster->namespaces()->updateOrCreate(
            ['name' => $name],
            ['uid' => $uid, 'is_deployable' => true, 'is_writable' => true, 'is_terminal_enabled' => false],
        );
        if ($parent->team_id !== $cluster->team_id) {
            $ns->grants()->updateOrCreate(['team_id' => $parent->team_id], ['abilities' => ['deploy']]);
        }

        return $uid;
    }

    private static function ensureDeployable(KubernetesWorkload $parent, int $pullRequestId, ?string $commitSha, string $ref, bool $fromFork): void
    {
        $error = match (true) {
            ! $parent->canHavePreviews() => 'Only a Git application can have previews.',
            $parent->deleting_at !== null => 'The application is being deleted.',
            ! $parent->is_preview_deployments_enabled => 'Preview deployments are off for this application.',
            $fromFork && ! $parent->is_pr_deployments_public_enabled => 'Preview deployments of pull requests from forks are off for this application.',
            $pullRequestId < 1 => 'The pull request number must be 1 or more.',
            blank($ref) || str_contains($ref, '..') || preg_match('/[\s\x00-\x1f~^:?*\[\\\\]/', $ref) === 1 => 'The ref of the pull request is not valid.',
            $commitSha !== null && preg_match('/\A([0-9a-f]{40}|[0-9a-f]{64})\z/', $commitSha) !== 1 => 'The commit must be a full SHA.',
            default => null,
        };
        if ($error !== null) {
            throw new RuntimeException($error);
        }
    }

    private static function syncVolumes(KubernetesWorkload $parent, KubernetesWorkload $preview): void
    {
        $existing = $preview->volumes()->pluck('mount_path')->all();
        foreach ($parent->volumes()->attached()->orderBy('id')->get() as $volume) {
            if (! in_array($volume->mount_path, $existing, true)) {
                $preview->volumes()->create($volume->only(['name', 'mount_path', 'size', 'storage_class', 'is_shared', 'is_read_only']));
            }
        }
    }

    /** @param Collection<string, EnvironmentVariable> $resolved */
    private static function writeVariables(KubernetesWorkload $preview, Collection $resolved): void
    {
        $preview->environment_variables()->whereNotIn('key', $resolved->keys()->all())->get()
            ->each(fn (EnvironmentVariable $variable) => $variable->withoutAuditLogging(fn () => $variable->delete()));
        $existing = $preview->environment_variables()->get()->keyBy('key');
        foreach ($resolved as $key => $source) {
            $variable = $existing->get($key) ?? (new EnvironmentVariable)->forceFill([
                'key' => $key, 'resourceable_type' => $preview->getMorphClass(), 'resourceable_id' => $preview->id, 'is_preview' => false,
            ]);
            $variable->forceFill($source->only(self::VARIABLE_COLUMNS));
            if ($variable->isDirty()) {
                $variable->withoutAuditLogging(fn () => $variable->save());
            }
        }
    }

    private static function applyDomains(KubernetesWorkload $parent, KubernetesWorkload $preview, ?User $requestedBy): ?string
    {
        $routes = self::previewRoutes($parent, (int) $preview->pull_request_id);
        if ($routes === []) {
            return 'The preview has no domain because the parent application has no domain.';
        }
        try {
            $actor = DeployNodePreview::actor($preview->team_id, $requestedBy);
            SaveWorkload::run($preview, ['domain_routes' => $routes], $actor);
        } catch (ValidationException $exception) {
            return 'The preview has no domain: '.collect($exception->errors())->flatten()->first();
        } catch (RuntimeException $exception) {
            return $exception->getMessage();
        }

        return null;
    }
}
