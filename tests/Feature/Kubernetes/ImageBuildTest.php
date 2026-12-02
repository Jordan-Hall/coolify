<?php

use App\Actions\Kubernetes\CloneWorkload;
use App\Actions\Kubernetes\DeployWorkload;
use App\Actions\Node\Build\ResolveGitCommit;
use App\Enums\ApplicationDeploymentStatus as Status;
use App\Models\EnvironmentVariable;
use App\Models\GithubApp;
use App\Models\KubernetesCluster;
use App\Models\KubernetesDeployment;
use App\Models\PrivateKey;
use App\Models\RegistryCredential;
use App\Models\Team;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\Data\Credential;
use App\Services\Kubernetes\Data\ObjectRef;
use App\Services\Kubernetes\ErrorCode;
use App\Services\Kubernetes\KubernetesException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Kubernetes\DeployWorld;

uses(RefreshDatabase::class);

const COMMIT = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

beforeEach(function () {
    $this->digest = 'sha256:'.str_repeat('b', 64);
    app()->instance(ResolveGitCommit::class, $this->git = new class extends ResolveGitCommit
    {
        public string $answer = COMMIT;

        public array $asked = [];

        public function handle(string $repository, string $ref, array $credential = []): string
        {
            $this->asked[] = [$repository, $ref, $credential];

            return $this->answer;
        }
    });
    $this->make = function (array $settings = [], array $cluster = []): DeployWorld {
        $world = new DeployWorld($settings + ['build_pack' => 'dockerfile', 'git_repository' => 'https://example.com/shop.git', 'git_branch' => 'main', 'image' => 'new']);
        $namespace = $world->fake->put(['apiVersion' => 'v1', 'kind' => 'Namespace', 'metadata' => ['name' => 'builds']]);
        $world->cluster->forceFill($cluster + ['build_namespace' => 'builds', 'build_namespace_uid' => $world->get('Namespace', 'builds')['metadata']['uid'], 'build_repository' => 'registry.example.com/apps/shop'])->save();

        return $this->world = $world;
    };
    $this->deploy = fn (...$more): KubernetesDeployment => DeployWorkload::deploy($this->world->workload->refresh(), $this->world->user, ...$more);
    $this->job = fn (KubernetesDeployment $deployment): ?array => array_find($this->world->fake->objects, fn (array $object): bool => $object['kind'] === 'Job' && ($object['metadata']['labels']['coolify.io/build'] ?? null) === $deployment->uuid);
    $this->secret = fn (KubernetesDeployment $deployment, string $name): array => array_map(base64_decode(...), (array) ($this->world->get('Secret', ($this->job)($deployment)['metadata']['name']."-$name")['data'] ?? []));
    $this->environment = fn (KubernetesDeployment $deployment): array => array_column(($this->job)($deployment)['spec']['template']['spec']['initContainers'][0]['env'], 'value', 'name');
    /** What the cluster does with the Job. */
    $this->pod = function (KubernetesDeployment $deployment, array $status, array $lines = []): array {
        $job = ($this->job)($deployment);
        $pod = $this->world->get('Pod', 'pod-'.$job['metadata']['name']) ?? $this->world->fake->pod('builds', 'pod-'.$job['metadata']['name'], [], [
            'labels' => $job['spec']['template']['metadata']['labels'],
            'ownerReferences' => [['apiVersion' => 'batch/v1', 'kind' => 'Job', 'name' => $job['metadata']['name'], 'uid' => $job['metadata']['uid'], 'controller' => true]],
        ], 'build');
        foreach ($lines as $container => $texts) {
            $this->world->fake->lines["{$pod['metadata']['uid']}/$container"] = $texts;
        }
        $this->world->fake->change(ObjectRef::of($pod), fn (array $live): array => ['status' => $status] + $live);

        return $pod;
    };
    $this->ended = fn (array $terminated): array => ['phase' => 'Succeeded', 'containerStatuses' => [['name' => 'build', 'state' => ['terminated' => $terminated]]]];
    $this->close = function (KubernetesDeployment $deployment, array $condition = ['type' => 'Complete', 'status' => 'True']): void {
        $this->world->fake->change(ObjectRef::of(($this->job)($deployment)), fn (array $live): array => ['status' => ['conditions' => [$condition]]] + $live);
    };
    $this->built = function (KubernetesDeployment $deployment, ?string $digest = null): void {
        ($this->pod)($deployment, ($this->ended)(['exitCode' => 0, 'message' => $digest ?? $this->digest]));
        ($this->close)($deployment);
    };
    $this->full = function (...$more): KubernetesDeployment {
        $deployment = ($this->deploy)(...$more);
        $this->world->step($deployment);
        $this->world->step($deployment);
        ($this->built)($deployment);

        return $this->world->finish($deployment);
    };
    $this->text = fn (KubernetesDeployment $deployment): string => json_encode($deployment->refresh()->log, JSON_UNESCAPED_SLASHES);
});

it('makes an image in the cluster and starts the pods from its digest', function () {
    $world = ($this->make)();
    $deployment = ($this->deploy)();
    $world->step($deployment);
    expect($deployment->stage->value)->toBe('build')->and($deployment->commit)->toBe(COMMIT)
        ->and(($this->job)($deployment)['metadata']['namespace'])->toBe('builds')
        ->and(($this->environment)($deployment))->toMatchArray(['COMMIT' => COMMIT, 'REPOSITORY' => 'https://example.com/shop.git', 'BUILD_PACK' => 'dockerfile'])
        ->and($world->has('Deployment', 'web'))->toBeFalse();
    ($this->built)($deployment);
    $world->finish($deployment);
    expect($deployment->status)->toBe(Status::FINISHED)
        ->and($deployment->image)->toStartWith('registry.example.com/apps/shop:')->toEndWith("@{$this->digest}")
        ->and($world->get('Deployment', 'web')['spec']['template']['spec']['containers'][0]['image'])->toBe($deployment->image)
        ->and(($this->job)($deployment))->toBeNull()->and($deployment->build_cluster_id)->toBeNull()
        ->and($world->workload->refresh()->isConfigurationChanged())->toBeFalse();
});

it('gives every container of a build no token, and only what that step needs', function () {
    $world = ($this->make)(['use_build_secrets' => true]);
    $world->step($deployment = ($this->deploy)());
    $pod = ($this->job)($deployment)['spec']['template']['spec'];
    $mounts = [];
    foreach ([...$pod['initContainers'], ...$pod['containers']] as $container) {
        $mounts[$container['name']] = array_values(array_intersect(array_column($container['volumeMounts'], 'name'), ['credentials', 'arguments', 'secrets', 'inline', 'login']));
        sort($mounts[$container['name']]);
        $container['name'] === 'buildkitd' || expect($container['securityContext']['allowPrivilegeEscalation'])->toBeFalse();
    }
    expect($pod['automountServiceAccountToken'])->toBeFalse()
        ->and($mounts)->toBe(['source' => ['credentials'], 'plan' => ['arguments', 'inline', 'secrets'], 'buildkitd' => [], 'build' => ['arguments', 'login', 'secrets']])
        ->and(json_encode($pod))->not->toContain('privileged":true')->not->toContain('hostPath');
    $policy = $world->get('NetworkPolicy', ($this->job)($deployment)['metadata']['name']);
    expect($policy['spec']['egress'][1]['to'][0]['ipBlock']['except'])->toContain('169.254.0.0/16')
        ->and($policy['metadata']['ownerReferences'][0]['uid'])->toBe(($this->job)($deployment)['metadata']['uid']);
});

it('gives a build of somebody outside the team no private network', function () {
    $world = ($this->make)(['is_pull_request_from_fork' => true], ['build_networks' => ['10.9.0.0/24']]);
    $world->step($deployment = ($this->deploy)());
    $to = $world->get('NetworkPolicy', ($this->job)($deployment)['metadata']['name'])['spec']['egress'][1]['to'];
    expect($to[0]['ipBlock']['except'])->toContain('10.0.0.0/8', '192.168.0.0/16')
        ->and(array_column(array_column($to, 'ipBlock'), 'cidr'))->toContain('10.9.0.0/24')
        ->and(json_encode($to))->not->toContain('namespaceSelector')
        ->and(($this->environment)($deployment)['UNTRUSTED'])->toBe('1');
});

it('gives a variable of the build to the build, and hides it in the log', function (array $settings, string $in, string $notIn) {
    $world = ($this->make)($settings);
    EnvironmentVariable::create(['key' => 'TOKEN', 'value' => 'verysecretvalue', 'is_buildtime' => true, 'is_runtime' => false, 'resourceable_type' => $world->workload->getMorphClass(), 'resourceable_id' => $world->workload->id]);
    EnvironmentVariable::create(['key' => 'LATER', 'value' => 'onlyatruntime', 'is_buildtime' => false, 'resourceable_type' => $world->workload->getMorphClass(), 'resourceable_id' => $world->workload->id]);
    $world->step($deployment = ($this->deploy)());
    expect(($this->secret)($deployment, $in))->toHaveKey('TOKEN', 'verysecretvalue')->not->toHaveKey('LATER')
        ->and(($this->secret)($deployment, $notIn))->toBe([])
        ->and(json_encode(($this->job)($deployment)))->not->toContain('verysecretvalue');
    ($this->pod)($deployment, ['containerStatuses' => [['name' => 'build', 'state' => ['running' => []]]]], ['build' => ['the value is verysecretvalue']]);
    $world->step($deployment);
    expect(($this->text)($deployment))->toContain('the value is (hidden)')->not->toContain('verysecretvalue')
        ->and($deployment->toArray())->not->toHaveKeys(['build', 'build_state']);
})->with([
    'argument' => [['include_coolify_default_variables' => false], 'arguments', 'secrets'],
    'secret' => [['include_coolify_default_variables' => false, 'use_build_secrets' => true], 'secrets', 'arguments'],
    'nixpacks' => [['include_coolify_default_variables' => false, 'build_pack' => 'nixpacks'], 'secrets', 'arguments'],
    'railpack' => [['include_coolify_default_variables' => false, 'build_pack' => 'railpack'], 'secrets', 'arguments'],
]);

it('takes a Dockerfile that is a setting, without a repository', function () {
    $world = ($this->make)(['build_pack' => 'inline', 'dockerfile' => "FROM nginx:1\n", 'git_repository' => null, 'git_branch' => null]);
    $world->step($deployment = ($this->deploy)());
    expect(($this->secret)($deployment, 'inline'))->toBe(['Dockerfile' => "FROM nginx:1\n"])
        ->and($this->git->asked)->toBe([])->and(($this->environment)($deployment))->not->toHaveKey('REPOSITORY');
});

it('serves files with a web server that listens where the application does', function (array $settings, array $contains) {
    $world = ($this->make)(['ports' => [8080]] + $settings);
    $world->step($deployment = ($this->deploy)());
    foreach ($contains as $text) {
        expect(($this->secret)($deployment, 'inline')['nginx.conf'])->toContain($text);
    }
})->with([
    'static' => [['build_pack' => 'static', 'static_image' => 'nginxinc/nginx-unprivileged:alpine'], ['listen 8080;', '$uri.html']],
    'single page' => [['build_pack' => 'static', 'is_spa' => true], ['listen 8080;', '/index.html;']],
    'nixpacks' => [['build_pack' => 'nixpacks', 'publish_directory' => '/dist'], ['listen 8080;']],
    'own' => [['build_pack' => 'static', 'custom_nginx_configuration' => 'server { listen 9; }'], ['server { listen 9; }']],
]);

it('shows what the build writes, once, and not what the daemon writes', function () {
    $world = ($this->make)();
    $world->step($deployment = ($this->deploy)());
    $running = ['initContainerStatuses' => [['name' => 'source', 'state' => ['terminated' => ['exitCode' => 0]]], ['name' => 'buildkitd', 'state' => ['running' => []]]], 'containerStatuses' => [['name' => 'build', 'state' => ['running' => []]]]];
    ($this->pod)($deployment, $running, ['source' => ['fetched'], 'buildkitd' => ['a daemon'], 'build' => ['step one']]);
    $world->step($deployment);
    ($this->pod)($deployment, $running, ['build' => ['step one', 'step two']]);
    $world->step($deployment);
    $text = ($this->text)($deployment);
    expect(substr_count($text, 'fetched'))->toBe(1)->and(substr_count($text, 'step one'))->toBe(1)->and(substr_count($text, 'step two'))->toBe(1)
        ->and($text)->not->toContain('a daemon');
});

it('fails with what went wrong, and leaves the running version alone', function (array $terminated, array $condition, string $message) {
    $world = ($this->make)();
    ($this->full)();
    $image = $world->get('Deployment', 'web')['spec']['template']['spec']['containers'][0]['image'];
    $world->step($deployment = ($this->deploy)());
    ($this->pod)($deployment, ($this->ended)($terminated));
    ($this->close)($deployment, $condition + ['status' => 'True']);
    $world->finish($deployment);
    expect($deployment->status)->toBe(Status::FAILED)->and($deployment->message)->toContain($message)
        ->and($world->get('Deployment', 'web')['spec']['template']['spec']['containers'][0]['image'])->toBe($image)
        ->and(($this->job)($deployment))->toBeNull();
})->with([
    'code' => [['exitCode' => 3], ['type' => 'Failed'], 'The step build ended with 3.'],
    'memory' => [['exitCode' => 137, 'reason' => 'OOMKilled'], ['type' => 'Failed'], 'more memory'],
    'time' => [['exitCode' => 137], ['type' => 'Failed', 'reason' => 'DeadlineExceeded'], 'did not end in 1800 seconds'],
    'no digest' => [['exitCode' => 0, 'message' => 'latest'], ['type' => 'Complete'], 'did not tell what it made'],
    'two digests' => [['exitCode' => 0, 'message' => 'sha256:'.str_repeat('b', 64)."\nsha256:".str_repeat('c', 64)], ['type' => 'Complete'], 'did not tell what it made'],
]);

it('tells why a build does not start', function (array $status, string $message) {
    $world = ($this->make)();
    $world->step($deployment = ($this->deploy)());
    ($this->pod)($deployment, $status);
    $world->step($deployment);
    $world->step($deployment);
    expect(substr_count(($this->text)($deployment), $message))->toBe(1);
})->with([
    'image' => [['initContainerStatuses' => [['name' => 'source', 'state' => ['waiting' => ['reason' => 'ImagePullBackOff', 'message' => 'no such image']]]]], 'source: ImagePullBackOff no such image'],
    'place' => [['conditions' => [['type' => 'PodScheduled', 'status' => 'False', 'message' => '0/1 nodes are available']]], '0/1 nodes are available'],
]);

it('waits for a build that runs already', function () {
    $world = ($this->make)([], ['concurrent_builds' => 1]);
    $other = $world->workload->replicate()->fill(['object_name' => 'other', 'name' => 'other']);
    $other->uuid = 'otherworkload';
    $other->save();
    $world->step($first = ($this->deploy)());
    $world->step($second = DeployWorkload::deploy($other, $world->user));
    $world->step($second);
    expect(($this->job)($second))->toBeNull()->and(substr_count(($this->text)($second), 'Waits for a build'))->toBe(1);
    ($this->built)($first);
    $world->step($first);
    $world->step($second);
    expect(($this->job)($second))->not->toBeNull();
});

it('removes a build that somebody cancels', function () {
    $world = ($this->make)();
    $world->step($deployment = ($this->deploy)());
    expect(($this->job)($deployment))->not->toBeNull();
    DeployWorkload::cancel($deployment->refresh());
    $world->step($deployment);
    expect($deployment->status)->toBe(Status::CANCELLED_BY_USER)->and(($this->job)($deployment))->toBeNull();
});

it('tries again to remove a cancelled build while the cluster does not answer', function () {
    $world = ($this->make)();
    $world->step($deployment = ($this->deploy)());
    DeployWorkload::cancel($deployment->refresh());
    $world->gateway->refuseAct = fn (): KubernetesException => new KubernetesException(ErrorCode::Unreachable, 'No answer.');
    $world->step($deployment);
    expect($deployment->status->isActive())->toBeTrue();
    $world->gateway->refuseAct = null;
    $world->step($deployment);
    expect($deployment->status)->toBe(Status::CANCELLED_BY_USER)->and(($this->job)($deployment))->toBeNull();
});

it('does not touch a job of the same name that is not from the deployment', function () {
    $world = ($this->make)();
    $deployment = ($this->deploy)();
    $world->fake->put(['apiVersion' => 'batch/v1', 'kind' => 'Job', 'metadata' => ['name' => 'build-'.substr(hash('sha256', $deployment->uuid), 0, 20), 'namespace' => 'builds']]);
    $world->finish($deployment);
    expect($deployment->status)->toBe(Status::FAILED)->and($deployment->message)->toContain('is not from this deployment')
        ->and($world->get('Job', 'build-'.substr(hash('sha256', $deployment->uuid), 0, 20)))->not->toBeNull();
});

it('does not make an image twice when its job goes', function () {
    $world = ($this->make)();
    $world->step($deployment = ($this->deploy)());
    $world->fake->remove(ObjectRef::of(($this->job)($deployment)));
    $world->step($deployment);
    $world->step($deployment);
    expect($deployment->status)->toBe(Status::FAILED)->and($deployment->message)->toContain('was removed from the cluster')->and(($this->job)($deployment))->toBeNull();
});

it('builds in no namespace that has only the name of the one that was chosen', function () {
    $world = ($this->make)([], ['build_namespace_uid' => 'another']);
    $world->finish($deployment = ($this->deploy)());
    expect($deployment->status)->toBe(Status::FAILED)->and($deployment->message)->toContain('is another one than the one that was chosen')->and(($this->job)($deployment))->toBeNull();
});

it('refuses to deploy when something to build is missing', function (array $settings, array $cluster, string $message, array $more = []) {
    ($this->make)($settings, $cluster);
    expect(fn () => ($this->deploy)(...$more))->toThrow(KubernetesException::class, $message);
})->with([
    'registry' => [[], ['build_repository' => null], 'Choose where the images of this application are stored.'],
    'namespace' => [[], ['build_namespace' => null], 'builds images, in its settings'],
    'repository' => [['git_repository' => null], [], 'Choose the repository'],
    'Dockerfile' => [['build_pack' => 'inline'], [], 'Enter the Dockerfile'],
    'part of a commit' => [[], [], 'Give the whole commit.', ['commit' => 'abc123']],
    'an option of git' => [[], [], 'Give the whole commit.', ['commit' => '--upload-pack=x']],
]);

it('builds the commit that somebody gives, or the one of its settings', function (array $settings, array $more, string $commit) {
    $world = ($this->make)($settings);
    $world->step($deployment = ($this->deploy)(...$more));
    expect($deployment->commit)->toBe($commit)->and($this->git->asked)->toHaveCount($commit === COMMIT ? 1 : 0);
})->with([
    'given' => [[], ['commit' => str_repeat('c', 40)], str_repeat('c', 40)],
    'set' => [['git_commit_sha' => str_repeat('d', 40)], [], str_repeat('d', 40)],
    'newest' => [['git_commit_sha' => 'HEAD'], [], COMMIT],
]);

it('uses no cache when the deployment is forced', function () {
    $world = ($this->make)();
    $world->step($deployment = ($this->deploy)(force: true));
    expect(($this->environment)($deployment)['NO_CACHE'])->toBe('1');
});

it('makes no image for a restart, a stop and start, or a rollback', function () {
    $world = ($this->make)();
    $first = ($this->full)();
    $this->digest = 'sha256:'.str_repeat('d', 64);
    $second = ($this->full)();
    expect($second->image)->not->toBe($first->image);
    foreach ([fn () => DeployWorkload::restart($world->workload->refresh(), $world->user), fn () => DeployWorkload::rollback($world->workload->refresh(), $world->user, $first)] as $act) {
        $deployment = $act();
        expect($deployment->build)->toBeNull()->and($deployment->build_hash)->toBe($first->build_hash);
        $world->finish($deployment);
        expect($deployment->status)->toBe(Status::FINISHED)->and($world->workload->refresh()->isConfigurationChanged())->toBeFalse();
    }
    expect($deployment->image)->toBe($first->image);
    $world->workload->update(['build_target' => 'other']);
    expect($world->workload->refresh()->isConfigurationChanged())->toBeTrue();
});

it('logs in where the image goes, and the pods log in there too', function () {
    $world = ($this->make)();
    $login = RegistryCredential::create(['team_id' => $world->team->id, 'name' => 'r', 'registry' => 'registry.example.com', 'username' => 'builder', 'password' => 'push it']);
    $world->cluster->forceFill(['build_registry_credential_id' => $login->id])->save();
    $deployment = ($this->deploy)();
    $world->step($deployment);
    expect(json_decode(($this->secret)($deployment, 'login')['config.json'], true)['auths']['registry.example.com']['username'])->toBe('builder');
    ($this->built)($deployment);
    $world->finish($deployment);
    $pull = array_find($world->fake->objects, fn (array $object): bool => $object['kind'] === 'Secret' && ($object['type'] ?? '') === 'kubernetes.io/dockerconfigjson' && $object['metadata']['namespace'] === 'shop');
    expect($pull)->not->toBeNull()->and($login->refresh()->deletionBlocker())->not->toBeNull();
});

it('never uses the registry of a cluster for another team', function () {
    $world = ($this->make)();
    $login = RegistryCredential::create(['team_id' => $world->team->id, 'name' => 'r', 'registry' => 'registry.example.com', 'username' => 'builder', 'password' => 'push it']);
    $world->cluster->forceFill(['build_registry_credential_id' => $login->id])->save();
    $world->workload->forceFill(['team_id' => Team::factory()->create()->id])->save();
    $workload = $world->workload->refresh();
    expect($workload->buildRepository())->toBeNull()->and($workload->buildSpec())->toBeNull()
        ->and($workload->buildLogin('registry.example.com/apps/shop'))->toBeNull()
        ->and($workload->registryLogin('registry.example.com/apps/shop:1'))->toBeNull();
});

it('never sends a login to a registry that it is not for', function () {
    $world = ($this->make)();
    $login = RegistryCredential::create(['team_id' => $world->team->id, 'name' => 'r', 'registry' => 'registry.example.com', 'username' => 'builder', 'password' => 'push it']);
    $world->cluster->forceFill(['build_registry_credential_id' => $login->id])->save();
    expect($world->workload->refresh()->buildLogin('evil.example.com/shop'))->toBeNull();
});

it('trusts a plain registry only when that is the one of the cluster', function () {
    $world = ($this->make)([], ['is_build_registry_insecure' => true]);
    expect($world->workload->refresh()->buildSpec()->isRegistryInsecure)->toBeTrue();
    $world->workload->update(['build_repository' => 'other.example.com/shop']);
    expect($world->workload->refresh()->buildSpec()->isRegistryInsecure)->toBeFalse()->and($world->workload->buildSpec()->image)->toBe('other.example.com/shop');
});

it('uses the credential that was there when the deployment was asked for', function () {
    $world = ($this->make)(['git_repository' => 'git@example.com:shop.git']);
    $key = PrivateKey::factory()->create(['team_id' => $world->team->id]);
    $world->workload->forceFill(['private_key_id' => $key->id])->save();
    $deployment = ($this->deploy)();
    $world->workload->forceFill(['private_key_id' => null])->save();
    $world->step($deployment);
    expect($this->git->asked[0][2]['git_ssh_private_key'] ?? null)->toBe($key->private_key)
        ->and(($this->secret)($deployment, 'credentials')['key'])->toBe($key->private_key);
});

it('uses no credential of another team', function (string $column) {
    $world = ($this->make)(['git_repository' => 'git@example.com:shop.git']);
    $foreign = $column === 'private_key_id' ? PrivateKey::factory()->create(['team_id' => Team::factory()->create()->id])
        : GithubApp::create(['name' => 'a', 'api_url' => 'https://api.github.com', 'html_url' => 'https://github.com', 'app_id' => 1, 'installation_id' => 2, 'client_id' => 'c', 'client_secret' => 's', 'webhook_secret' => 'w', 'team_id' => Team::factory()->create()->id, 'private_key_id' => PrivateKey::factory()->create()->id]);
    $world->workload->forceFill([$column => $foreign->id])->save();
    $world->finish($deployment = ($this->deploy)());
    expect($deployment->status)->toBe(Status::FAILED)->and($this->git->asked)->toBe([])->and(($this->job)($deployment))->toBeNull();
})->with(['private_key_id', 'github_app_id']);

it('builds on the cluster that was chosen for it, and only when the same team has it', function () {
    $world = ($this->make)();
    $builder = KubernetesCluster::factory()->for($world->team)->make();
    $fake = $world->gateway->add();
    $builder->setCredential(new Credential($fake->endpoint, token: $fake->token))->save();
    $world->cluster->forceFill(['build_cluster_id' => $builder->id])->save();
    expect($world->cluster->refresh()->buildsOn()->is($builder))->toBeTrue();
    $builder->forceFill(['team_id' => Team::factory()->create()->id])->save();
    expect($world->cluster->refresh()->buildsOn()->is($world->cluster))->toBeTrue();
});

it('lets no application run where images are made', function () {
    $world = ($this->make)([], ['build_namespace' => 'shop']);
    expect(app(KubernetesAccess::class)->deployable($world->team->id, $world->cluster->refresh(), 'shop'))->toBeNull()
        ->and($world->cluster->systemNamespaces())->toContain('shop');
});

it('gives a copy no secret of a webhook, and no image of the one it is from', function () {
    $world = ($this->make)(['manual_webhook_secret_github' => 'hush hush hush']);
    ($this->full)();
    $copy = CloneWorkload::run($world->user, $world->workload->refresh(), $world->environment, $world->cluster, 'shop', 'copy');
    expect($copy->manual_webhook_secret_github)->not->toBe('hush hush hush')->and($copy->image)->toBe('new')->and($copy->build_pack->value)->toBe('dockerfile');
});

it('deploys an image that somebody names without a build', function () {
    $world = ($this->make)();
    $deployment = ($this->deploy)(image: 'nginx:1');
    expect($deployment->build)->toBeNull();
    $world->finish($deployment);
    expect($deployment->status)->toBe(Status::FINISHED)->and($deployment->image)->toStartWith('nginx:1');
});
