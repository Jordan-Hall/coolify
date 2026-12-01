<?php

use App\Actions\Kubernetes\CleanupExpiredPreviews;
use App\Actions\Kubernetes\DeployPreview;
use App\Actions\Kubernetes\RemovePreview;
use App\Livewire\Project\KubernetesApplication\Previews;
use App\Livewire\Project\KubernetesApplication\Show;
use App\Models\GithubApp;
use App\Models\InstanceSettings;
use App\Models\KubernetesDeployment;
use App\Models\KubernetesWorkload;
use App\Models\PrivateKey;
use App\Models\Team;
use App\Services\Kubernetes\Deploy\Removal;
use App\Services\Kubernetes\KubernetesGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\Kubernetes\AccessWorld;
use Tests\Support\Kubernetes\DeployWorld;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::forceCreate(['id' => 0, 'is_kubernetes_enabled' => true, 'is_api_enabled' => true, 'is_mcp_server_enabled' => true]);
    $this->world = new DeployWorld([
        'name' => 'shopfront',
        'build_pack' => 'dockerfile',
        'git_repository' => 'https://github.com/acme/shop',
        'git_branch' => 'main',
        'image' => 'new',
        'ports' => [8080],
        'domain_routes' => [['scheme' => 'https', 'host' => 'shop.example.com', 'port' => 8080, 'path' => '/', 'noindex' => false]],
        'is_preview_deployments_enabled' => true,
        'manual_webhook_secret_github' => 'github-secret-1234567890',
        'manual_webhook_secret_gitlab' => 'gitlab-secret-1234567890',
        'manual_webhook_secret_gitea' => 'gitea-secret-1234567890',
        'manual_webhook_secret_bitbucket' => 'bitbucket-secret-1234567890',
    ]);
    $buildsNs = $this->world->fake->put(['apiVersion' => 'v1', 'kind' => 'Namespace', 'metadata' => ['name' => 'builds']]);
    $this->world->cluster->forceFill([
        'build_namespace' => 'builds',
        'build_namespace_uid' => $buildsNs['metadata']['uid'],
        'build_repository' => 'registry.example.com/apps/shop',
        'preview_cpu_quota' => '1500m',
        'preview_memory_quota' => '1Gi',
        'preview_pod_quota' => 5,
    ])->save();
    $this->parent = $this->world->workload->refresh();
    Queue::fake();

    $this->as = function ($user, ?Team $team = null): void {
        app()->forgetScopedInstances();
        $this->be($user);
        session(['currentTeam' => $team ?? $this->world->team]);
    };
    ($this->as)($this->world->user);

    $this->api = function (string $method, string $path, array $data = [], ?Team $team = null, string $role = 'owner', array $abilities = ['*']) {
        $team ??= $this->world->team;
        $user = AccessWorld::user($team, $role);
        session(['currentTeam' => $team]);
        $token = $user->createToken('t', $abilities)->plainTextToken;
        app('auth')->forgetGuards();
        app()->forgetScopedInstances();

        return $this->withToken($token)->json($method, $path, $data);
    };
});

it('provisions a preview namespace with ResourceQuota, LimitRange, preview domain and expiry, and tears it down on removal', function () {
    $this->parent->environment_variables()->create(['key' => 'PROD_KEY', 'value' => 'prod-secret', 'is_preview' => false, 'is_runtime' => true, 'is_buildtime' => false]);
    $this->parent->environment_variables()->create(['key' => 'SHARED_KEY', 'value' => 'prod-val', 'is_preview' => false, 'is_runtime' => true, 'is_buildtime' => false]);
    $this->parent->preview_environment_variables()->create(['key' => 'SHARED_KEY', 'value' => 'preview-val', 'is_preview' => true, 'is_runtime' => true, 'is_buildtime' => false]);
    $this->parent->preview_environment_variables()->create(['key' => 'PREVIEW_ONLY', 'value' => 'yes', 'is_preview' => true, 'is_runtime' => true, 'is_buildtime' => false]);

    $commit = str_repeat('a', 40);
    ['preview' => $preview, 'deployment' => $deployment, 'domain_error' => $domainError] = DeployPreview::run(
        $this->parent, 42, $commit, 'refs/pull/42/head', 'https://github.com/acme/shop/pull/42', false, $this->world->user,
    );

    expect($domainError)->toBeNull()
        ->and($preview->isPreview())->toBeTrue()
        ->and($preview->pull_request_id)->toBe(42)
        ->and($preview->pull_request_ref)->toBe('refs/pull/42/head')
        ->and($preview->namespace)->toStartWith('pr-')
        ->and($preview->preview_expires_at)->not->toBeNull()
        ->and($preview->urls())->toBe(['https://42.shop.example.com'])
        ->and($preview->domain_routes[0]['noindex'])->toBeTrue()
        ->and($deployment->commit)->toBe($commit)
        ->and($deployment->build['ref'])->toBe('refs/pull/42/head')
        ->and($deployment->build['isUntrusted'])->toBeFalse();

    // Isolated Namespace, ResourceQuota and LimitRange were applied in the cluster.
    $ns = $this->world->get('Namespace', $preview->namespace);
    $quota = $this->world->get('ResourceQuota', 'coolify-preview-quota');
    $limits = $this->world->get('LimitRange', 'coolify-preview-limits');
    expect($ns)->not->toBeNull()
        ->and($ns['metadata']['labels']['coolify.io/preview'])->toBe($preview->uuid)
        ->and($ns['metadata']['labels']['pod-security.kubernetes.io/enforce'])->toBe('restricted')
        ->and($quota['spec']['hard'])->toBe(['limits.cpu' => '1500m', 'limits.memory' => '1Gi', 'pods' => '5'])
        ->and($limits)->not->toBeNull();

    // Same-repo preview inherits production vars and overrides with preview vars.
    $vars = $preview->environment_variables()->pluck('value', 'key')->all();
    expect($vars)->toBe(['PROD_KEY' => 'prod-secret', 'SHARED_KEY' => 'preview-val', 'PREVIEW_ONLY' => 'yes']);

    // Expired preview cleanup ignores non-expired previews and removes expired ones.
    expect(CleanupExpiredPreviews::run())->toBe(0);
    $preview->update(['preview_expires_at' => now()->subMinute()]);
    expect(CleanupExpiredPreviews::run())->toBe(1);
    expect($preview->fresh()->deleting_at)->not->toBeNull();

    // Running Removal tears down the dedicated preview namespace.
    (new Removal(app(KubernetesGateway::class), $preview->fresh()))->run();
    expect($this->world->get('Namespace', $preview->namespace))->toBeNull();
});

it('handles GitHub App, Gitea and Bitbucket webhooks and keeps preview namespaces out of creation destinations', function () {
    $key = PrivateKey::factory()->create(['team_id' => $this->world->team->id, 'private_key' => generateSSHKey('rsa')['private']]);
    $app = GithubApp::create([
        'name' => 'Shop Bot', 'team_id' => $this->world->team->id, 'is_public' => false, 'is_system_wide' => false,
        'api_url' => 'https://api.github.com', 'html_url' => 'https://github.com',
        'app_id' => 55, 'installation_id' => 77, 'private_key_id' => $key->id,
        'webhook_secret' => 'gh-app-webhook-secret-1234',
    ]);
    $this->parent->update(['github_app_id' => $app->id]);

    // GitHub App push webhook queues a deployment.
    $appSha = str_repeat('f', 40);
    $appPush = json_encode([
        'ref' => 'refs/heads/main',
        'before' => str_repeat('1', 40),
        'after' => $appSha,
        'repository' => ['id' => 10, 'full_name' => 'acme/shop'],
        'commits' => [['id' => $appSha, 'message' => 'app push']],
    ]);
    $this->call('POST', '/webhooks/source/github/events', [], [], [], [
        'HTTP_X_GITHUB_EVENT' => 'push',
        'HTTP_X_GITHUB_HOOK_INSTALLATION_TARGET_ID' => '55',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $appPush, 'gh-app-webhook-secret-1234'),
        'CONTENT_TYPE' => 'application/json',
    ], $appPush)->assertOk();
    expect(KubernetesDeployment::query()->where('commit', $appSha)->exists())->toBeTrue();

    // Gitea manual push webhook queues a deployment.
    $giteaSha = str_repeat('2', 40);
    $giteaBody = json_encode([
        'ref' => 'refs/heads/main',
        'before' => str_repeat('1', 40),
        'after' => $giteaSha,
        'repository' => ['full_name' => 'acme/shop'],
        'total_commits' => 1,
        'commits' => [['id' => $giteaSha, 'message' => 'gitea push', 'added' => ['a.txt'], 'modified' => [], 'removed' => []]],
    ]);
    $this->call('POST', '/webhooks/source/gitea/events/manual', [], [], [], [
        'HTTP_X_GITEA_EVENT' => 'push',
        'HTTP_X_HUB_SIGNATURE_256' => hash_hmac('sha256', $giteaBody, 'gitea-secret-1234567890'),
        'CONTENT_TYPE' => 'application/json',
    ], $giteaBody)->assertOk();
    expect(KubernetesDeployment::query()->where('commit', $giteaSha)->exists())->toBeTrue();

    // Bitbucket manual push webhook queues a deployment.
    $bbSha = str_repeat('3', 40);
    $bbBody = json_encode([
        'repository' => ['full_name' => 'acme/shop'],
        'push' => ['changes' => [['new' => ['type' => 'branch', 'name' => 'main', 'target' => ['hash' => $bbSha, 'message' => 'bb push']], 'commits' => [['hash' => $bbSha, 'message' => 'bb push']]]]],
    ]);
    $this->call('POST', '/webhooks/source/bitbucket/events/manual', [], [], [], [
        'HTTP_X_EVENT_KEY' => 'repo:push',
        'HTTP_X_HUB_SIGNATURE' => 'sha256='.hash_hmac('sha256', $bbBody, 'bitbucket-secret-1234567890'),
        'CONTENT_TYPE' => 'application/json',
    ], $bbBody)->assertOk();
    expect(KubernetesDeployment::query()->where('commit', $bbSha)->exists())->toBeTrue();

    // Preview namespace does not leak into the team's creation destinations.
    ['preview' => $preview] = DeployPreview::run($this->parent, 88, $appSha, 'refs/pull/88/head', requestedBy: $this->world->user);
    $destinations = app(\App\Services\Kubernetes\Access\KubernetesAccess::class)->destinations($this->world->user, $this->world->team->id)->pluck('name')->all();
    expect($destinations)->toContain('shop')->not->toContain($preview->namespace);
});

it('isolates fork pull request previews from production variables and private build networks', function () {
    $this->parent->environment_variables()->create(['key' => 'DB_PASSWORD', 'value' => 'top-secret', 'is_preview' => false, 'is_runtime' => true, 'is_buildtime' => true]);
    $this->parent->preview_environment_variables()->create(['key' => 'PUBLIC_FLAG', 'value' => '1', 'is_preview' => true, 'is_runtime' => true, 'is_buildtime' => true]);

    // Refused when fork previews are off.
    expect(fn () => DeployPreview::run($this->parent, 7, str_repeat('c', 40), 'refs/pull/7/head', fromFork: true))
        ->toThrow(RuntimeException::class, 'forks are off');

    // Allowed when fork previews are enabled, with strict isolation.
    $this->parent->update(['is_pr_deployments_public_enabled' => true]);
    ['preview' => $preview, 'deployment' => $deployment] = DeployPreview::run($this->parent, 7, str_repeat('c', 40), 'refs/pull/7/head', fromFork: true);

    expect($preview->is_pull_request_from_fork)->toBeTrue()
        ->and($deployment->build['isUntrusted'])->toBeTrue()
        ->and($preview->environment_variables()->pluck('value', 'key')->all())->toBe(['PUBLIC_FLAG' => '1']);
});

it('manages previews via the Livewire Previews tab, REST API and MCP', function () {
    // Previews tab is visible on Git workloads.
    Livewire::test(Show::class, [
        'project_uuid' => $this->world->environment->project->uuid,
        'environment_uuid' => $this->world->environment->uuid,
        'workload_uuid' => $this->parent->uuid,
    ])->assertSee('Previews');

    $page = Livewire::test(Previews::class, ['workload' => $this->parent])
        ->set('previewUrlTemplate', 'pr-{{pr_id}}-{{domain}}')
        ->call('saveUrlTemplate')
        ->assertHasNoErrors()
        ->set('pullRequestNumber', '15')
        ->call('deployPullRequest')
        ->assertHasNoErrors()
        ->assertDispatched('success');

    $preview = $this->parent->previews()->where('pull_request_id', 15)->firstOrFail();
    expect($preview->urls())->toBe(['https://pr-15-shop.example.com']);

    // Update preview domains via UI.
    $page->set("previewDomains.{$preview->uuid}", 'https://custom-pr15.example.com:8080')
        ->call('saveDomains', $preview->uuid)
        ->assertDispatched('success');
    expect($preview->fresh()->urls())->toBe(['https://custom-pr15.example.com']);

    // REST API: list, show, update, delete.
    ($this->api)('GET', "/api/v1/kubernetes/applications/{$this->parent->uuid}/previews")
        ->assertOk()
        ->assertJsonCount(1)
        ->assertJsonPath('0.pull_request_id', 15);
    ($this->api)('GET', "/api/v1/kubernetes/applications/{$this->parent->uuid}/previews/15")
        ->assertOk()
        ->assertJsonPath('namespace', $preview->namespace);
    ($this->api)('PATCH', "/api/v1/kubernetes/applications/{$this->parent->uuid}/previews/15", ['domains' => ['https://api-pr15.example.com:8080']])
        ->assertOk()
        ->assertJsonPath('domains.0', 'https://api-pr15.example.com');

    // MCP: list previews and deploy a new preview #16.
    $mcp = fn (array $arguments): string => (string) ($this->api)('POST', '/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'manage_kubernetes_application', 'arguments' => $arguments + ['uuid' => $this->parent->uuid]],
    ])->getContent();
    expect($mcp(['action' => 'deploy_preview', 'data' => ['pull_request_id' => 16]]))->toContain('pr-16-shop.example.com')
        ->and($mcp(['action' => 'previews']))->toContain('api-pr15.example.com');

    // Delete preview #15 via API.
    ($this->api)('DELETE', "/api/v1/kubernetes/applications/{$this->parent->uuid}/previews/15")->assertAccepted();
    expect($preview->fresh()->deleting_at)->not->toBeNull();
});

it('triggers Kubernetes builds and preview deployments from GitHub, GitLab and Gitea webhooks with watch_paths and secret verification', function () {
    $sha = str_repeat('d', 40);
    $pushBody = json_encode([
        'ref' => 'refs/heads/main',
        'before' => str_repeat('1', 40),
        'after' => $sha,
        'repository' => ['full_name' => 'acme/shop'],
        'commits' => [['id' => $sha, 'message' => 'feat: update web', 'added' => ['web/index.ts'], 'modified' => [], 'removed' => []]],
    ]);
    $sig = 'sha256='.hash_hmac('sha256', $pushBody, 'github-secret-1234567890');

    // Bad signature is rejected (anti-enumeration failure payload, no deployment queued).
    $this->call('POST', '/webhooks/source/github/events/manual', [], [], [], [
        'HTTP_X_GITHUB_EVENT' => 'push', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256=bad', 'CONTENT_TYPE' => 'application/json',
    ], $pushBody)->assertOk()->assertJsonPath('0.status', 'failed');
    expect(KubernetesDeployment::query()->count())->toBe(0);

    // Watch paths mismatch skips deployment.
    $this->parent->update(['watch_paths' => 'api/**']);
    $this->call('POST', '/webhooks/source/github/events/manual', [], [], [], [
        'HTTP_X_GITHUB_EVENT' => 'push', 'HTTP_X_HUB_SIGNATURE_256' => $sig, 'CONTENT_TYPE' => 'application/json',
    ], $pushBody)->assertOk();
    expect(KubernetesDeployment::query()->count())->toBe(0);

    // Watch paths match queues deployment with the pushed commit.
    $this->parent->update(['watch_paths' => 'web/**']);
    $this->call('POST', '/webhooks/source/github/events/manual', [], [], [], [
        'HTTP_X_GITHUB_EVENT' => 'push', 'HTTP_X_HUB_SIGNATURE_256' => $sig, 'CONTENT_TYPE' => 'application/json',
    ], $pushBody)->assertOk();
    $deployment = KubernetesDeployment::query()->latest('id')->first();
    expect($deployment)->not->toBeNull()->trigger->toBe('webhook')->commit->toBe($sha);

    // GitLab manual push webhook also queues a build.
    $gitlabSha = str_repeat('e', 40);
    $gitlabBody = json_encode([
        'object_kind' => 'push',
        'ref' => 'refs/heads/main',
        'before' => str_repeat('1', 40),
        'after' => $gitlabSha,
        'project' => ['path_with_namespace' => 'acme/shop'],
        'total_commits_count' => 1,
        'commits' => [['id' => $gitlabSha, 'message' => 'update', 'added' => ['web/app.ts'], 'modified' => [], 'removed' => []]],
    ]);
    $this->call('POST', '/webhooks/source/gitlab/events/manual', [], [], [], [
        'HTTP_X_GITLAB_EVENT' => 'Push Hook', 'HTTP_X_GITLAB_TOKEN' => 'gitlab-secret-1234567890', 'CONTENT_TYPE' => 'application/json',
    ], $gitlabBody)->assertOk();
    expect(KubernetesDeployment::query()->where('commit', $gitlabSha)->exists())->toBeTrue();

    // GitHub PR opened webhook deploys preview; PR closed webhook removes it.
    $this->parent->update(['watch_paths' => null]);
    $prOpenBody = json_encode([
        'action' => 'opened',
        'number' => 99,
        'repository' => ['id' => 10, 'full_name' => 'acme/shop'],
        'pull_request' => [
            'number' => 99,
            'title' => 'Add checkout',
            'html_url' => 'https://github.com/acme/shop/pull/99',
            'base' => ['ref' => 'main', 'repo' => ['id' => 10, 'full_name' => 'acme/shop']],
            'head' => ['sha' => $sha, 'ref' => 'feat/checkout', 'repo' => ['id' => 10, 'full_name' => 'acme/shop']],
        ],
    ]);
    $this->call('POST', '/webhooks/source/github/events/manual', [], [], [], [
        'HTTP_X_GITHUB_EVENT' => 'pull_request',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $prOpenBody, 'github-secret-1234567890'),
        'CONTENT_TYPE' => 'application/json',
    ], $prOpenBody)->assertOk();
    $preview = $this->parent->previews()->where('pull_request_id', 99)->first();
    expect($preview)->not->toBeNull()->and($preview->urls())->toBe(['https://99.shop.example.com']);

    $prCloseBody = json_encode([
        'action' => 'closed',
        'number' => 99,
        'repository' => ['id' => 10, 'full_name' => 'acme/shop'],
        'pull_request' => [
            'number' => 99,
            'title' => 'Add checkout',
            'html_url' => 'https://github.com/acme/shop/pull/99',
            'base' => ['ref' => 'main', 'repo' => ['id' => 10, 'full_name' => 'acme/shop']],
            'head' => ['sha' => $sha, 'ref' => 'feat/checkout', 'repo' => ['id' => 10, 'full_name' => 'acme/shop']],
        ],
    ]);
    $this->call('POST', '/webhooks/source/github/events/manual', [], [], [], [
        'HTTP_X_GITHUB_EVENT' => 'pull_request',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $prCloseBody, 'github-secret-1234567890'),
        'CONTENT_TYPE' => 'application/json',
    ], $prCloseBody)->assertOk();
    expect($preview->fresh()->deleting_at)->not->toBeNull();
});
