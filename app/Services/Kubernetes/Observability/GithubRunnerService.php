<?php

namespace App\Services\Kubernetes\Observability;

use App\Models\KubernetesCluster;
use App\Models\KubernetesGithubRunner;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\ObjectApplier;
use App\Services\Kubernetes\ObjectDeleter;
use Illuminate\Support\Str;

final class GithubRunnerService
{
    public const string DEFAULT_NAMESPACE = 'coolify-runners';

    public const string DEFAULT_IMAGE = 'ghcr.io/actions/actions-runner:2.321.0';

    /** @param array<string, mixed> $attributes */
    public static function launch(KubernetesCluster $cluster, array $attributes): KubernetesGithubRunner
    {
        $repo = trim((string) ($attributes['repository'] ?? ''));
        if ($repo === '' || ! preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repo)) {
            throw new KubernetesException(ErrorCode::Invalid, 'Repository must be in owner/repo format.');
        }
        $token = trim((string) ($attributes['runner_token'] ?? ''));
        if ($token === '') {
            throw new KubernetesException(ErrorCode::Invalid, 'A registration token is required for the ephemeral runner.');
        }

        $namespace = trim((string) ($attributes['namespace'] ?? self::DEFAULT_NAMESPACE));
        if (! preg_match('/^[a-z0-9]([-a-z0-9]{0,61}[a-z0-9])?$/', $namespace)) {
            throw new KubernetesException(ErrorCode::Invalid, 'Runner namespace must be a valid DNS label.');
        }
        if (KubernetesAccess::isProtected($cluster, $namespace)) {
            throw new KubernetesException(ErrorCode::Forbidden, "Cannot launch GitHub runners in protected namespace '{$namespace}'.");
        }
        if ($namespace !== self::DEFAULT_NAMESPACE && ! str_starts_with($namespace, self::DEFAULT_NAMESPACE.'-')) {
            throw new KubernetesException(ErrorCode::Refused, 'GitHub runners must use the dedicated coolify-runners namespace or a coolify-runners-* namespace.');
        }

        $labels = is_array($attributes['labels'] ?? null) ? array_values(array_map('strval', $attributes['labels'])) : ['self-hosted', 'kubernetes', 'ephemeral'];
        $jobName = 'coolify-runner-'.Str::lower(Str::random(10));
        $secretName = $jobName.'-token';

        $manifests = [
            [
                'apiVersion' => 'v1',
                'kind' => 'Namespace',
                'metadata' => [
                    'name' => $namespace,
                    'labels' => [
                        'app.kubernetes.io/managed-by' => 'coolify',
                        'pod-security.kubernetes.io/enforce' => 'restricted',
                    ],
                ],
            ],
            [
                'apiVersion' => 'v1',
                'kind' => 'ResourceQuota',
                'metadata' => ['name' => 'coolify-runners-quota', 'namespace' => $namespace],
                'spec' => ['hard' => ['pods' => '20', 'requests.cpu' => '8', 'requests.memory' => '16Gi']],
            ],
            [
                'apiVersion' => 'networking.k8s.io/v1',
                'kind' => 'NetworkPolicy',
                'metadata' => ['name' => 'coolify-runners-isolation', 'namespace' => $namespace],
                'spec' => [
                    'podSelector' => ['matchLabels' => ['coolify.io/role' => 'github-runner']],
                    'policyTypes' => ['Ingress'],
                    'ingress' => [],
                ],
            ],
            [
                'apiVersion' => 'v1',
                'kind' => 'Secret',
                'metadata' => ['name' => $secretName, 'namespace' => $namespace],
                'type' => 'Opaque',
                'stringData' => ['RUNNER_TOKEN' => $token],
            ],
            [
                'apiVersion' => 'batch/v1',
                'kind' => 'Job',
                'metadata' => [
                    'name' => $jobName,
                    'namespace' => $namespace,
                    'labels' => ['coolify.io/role' => 'github-runner', 'app.kubernetes.io/managed-by' => 'coolify'],
                ],
                'spec' => [
                    'backoffLimit' => 0,
                    'activeDeadlineSeconds' => max(300, (int) ($attributes['timeout'] ?? 3600)),
                    'ttlSecondsAfterFinished' => 300,
                    'template' => [
                        'metadata' => ['labels' => ['coolify.io/role' => 'github-runner']],
                        'spec' => [
                            'automountServiceAccountToken' => false,
                            'restartPolicy' => 'Never',
                            'securityContext' => [
                                'runAsNonRoot' => true,
                                'runAsUser' => 1001,
                                'seccompProfile' => ['type' => 'RuntimeDefault'],
                            ],
                            'containers' => [[
                                'name' => 'runner',
                                'image' => self::DEFAULT_IMAGE,
                                'command' => ['/bin/sh', '-ec'],
                                'args' => ['./config.sh --url "$REPO_URL" --token "$RUNNER_TOKEN" --labels "$LABELS" --name "$RUNNER_NAME" --ephemeral --unattended --replace && exec ./run.sh'],
                                'resources' => [
                                    'requests' => ['cpu' => '250m', 'memory' => '512Mi'],
                                    'limits' => ['cpu' => '2', 'memory' => '4Gi'],
                                ],
                                'env' => [
                                    ['name' => 'EPHEMERAL', 'value' => 'true'],
                                    ['name' => 'RUNNER_NAME', 'value' => $jobName],
                                    ['name' => 'REPO_URL', 'value' => "https://github.com/{$repo}"],
                                    ['name' => 'LABELS', 'value' => implode(',', $labels)],
                                    ['name' => 'RUNNER_TOKEN', 'valueFrom' => ['secretKeyRef' => ['name' => $secretName, 'key' => 'RUNNER_TOKEN']]],
                                ],
                                'securityContext' => ['allowPrivilegeEscalation' => false, 'runAsNonRoot' => true, 'capabilities' => ['drop' => ['ALL']]],
                            ]],
                        ],
                    ],
                ],
            ],
        ];

        ObjectApplier::applyOrFail($cluster, $manifests);

        return KubernetesGithubRunner::create([
            'team_id' => $cluster->team_id,
            'kubernetes_cluster_id' => $cluster->id,
            'namespace' => $namespace,
            'name' => trim((string) ($attributes['name'] ?? $jobName)),
            'repository' => $repo,
            'labels' => $labels,
            'job_name' => $jobName,
            'status' => 'running',
            'started_at' => now(),
        ]);
    }

    public static function cancel(KubernetesGithubRunner $runner): KubernetesGithubRunner
    {
        ObjectDeleter::deleteIfPresent($runner->cluster, new ObjectRef('batch/v1', 'Job', $runner->job_name, $runner->namespace));
        ObjectDeleter::deleteIfPresent($runner->cluster, new ObjectRef('v1', 'Secret', $runner->job_name.'-token', $runner->namespace));
        $runner->update(['status' => 'cancelled', 'finished_at' => now()]);

        return $runner->refresh();
    }
}
