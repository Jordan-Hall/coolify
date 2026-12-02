<?php

use App\Actions\Kubernetes\AdoptWorkload;
use App\Actions\Kubernetes\DeployWorkload;
use App\Actions\Kubernetes\ReconcileKubernetesInventory;
use App\Enums\ApplicationDeploymentStatus as Status;
use App\Jobs\Kubernetes\DeleteKubernetesWorkloadJob;
use App\Livewire\Project\KubernetesApplication\Domains;
use App\Livewire\Project\KubernetesApplication\Files;
use App\Livewire\Project\KubernetesApplication\Logs;
use App\Livewire\Project\KubernetesApplication\Settings;
use App\Livewire\Project\KubernetesApplication\Show;
use App\Livewire\Project\KubernetesApplication\Storage;
use App\Livewire\Project\KubernetesApplication\Terminal;
use App\Livewire\Project\Shared\ConfigurationChecker;
use App\Livewire\Project\Shared\Danger;
use App\Livewire\Project\Shared\EnvironmentVariable\All;
use App\Livewire\Project\Shared\ScheduledTask\Add;
use App\Livewire\Project\Shared\Tags;
use App\Livewire\Project\Shared\Webhooks;
use App\Models\Environment;
use App\Models\InstanceSettings;
use App\Models\KubernetesWorkload;
use App\Models\Project;
use App\Models\RegistryCredential;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\Kubernetes\AccessWorld;
use Tests\Support\Kubernetes\DeployWorld;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::forceCreate(['id' => 0, 'is_kubernetes_enabled' => true]);
    $this->world = new DeployWorld(['name' => 'shopfront']);
    Queue::fake();
    $this->workload = $this->world->workload;
    $this->as = function ($user, ?Team $team = null) {
        app()->forgetScopedInstances();
        $this->be($user);
        session(['currentTeam' => $team ?? $this->world->team]);
    };
    ($this->as)($this->world->user);
    $this->to = fn (string $section = 'show', array $more = []) => route("project.kubernetes-application.$section", $more + [
        'project_uuid' => $this->world->environment->project->uuid, 'environment_uuid' => $this->world->environment->uuid, 'workload_uuid' => $this->workload->uuid,
    ]);
    $this->show = fn () => Livewire::test(Show::class, [
        'project_uuid' => $this->world->environment->project->uuid, 'environment_uuid' => $this->world->environment->uuid, 'workload_uuid' => $this->workload->uuid,
    ]);
    $this->card = fn (string $card) => Livewire::test(Settings::class, ['workload' => $this->workload->fresh(), 'card' => $card]);
    $this->deployed = fn () => $this->world->finish(DeployWorkload::deploy($this->workload->fresh(), $this->world->user));
    // Deploys, and gives the application a pod as the cluster would.
    $this->run = function (): void {
        ($this->deployed)();
        $of = $this->world->get('Deployment', 'web');
        $this->world->fake->pod('shop', 'web-1-a', ['hello there'], ['ownerReferences' => [['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'name' => 'web', 'uid' => $of['metadata']['uid'], 'controller' => true]]], 'app');
        ReconcileKubernetesInventory::run($this->world->cluster);
    };
    $this->scoped = fn (string $level) => AccessWorld::user($this->world->team, 'member', [['scope' => 'environment', 'uuid' => $this->world->environment->uuid, 'levels' => $level === 'read' ? ['read'] : ['read', $level]]]);
    $this->adopt = function (): void {
        $this->world->fake->put(['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'metadata' => ['name' => 'old', 'namespace' => 'shop'],
            'spec' => ['replicas' => 2, 'template' => ['spec' => ['containers' => [['name' => 'main', 'image' => 'shop:1']]]]]], 'kubectl');
        ReconcileKubernetesInventory::run($this->world->cluster);
        $object = $this->world->cluster->objects()->where(['name' => 'old', 'kind' => 'Deployment'])->firstOrFail();
        $this->workload = app(AdoptWorkload::class)->run($this->world->user, $this->world->team->id, $object, $this->world->environment, 'oldshop', 'main', ['image', 'replicas']);
    };
    $this->code = fn ($page, ...$call): int => (fn (): int => $this->lastState->getResponse()->getStatusCode())->call($page->call(...$call));
    $this->sections = ['show', ...array_values(array_diff(array_keys(Show::SECTIONS), ['general']))];
});

it('renders every section before and after a deployment', function () {
    $available = array_values(array_filter($this->sections, fn (string $section): bool => $section === 'show' || Show::sectionOf($this->workload, $section)));
    foreach ($available as $section) {
        expect([$section, $this->get(($this->to)($section))->status()])->toBe([$section, 200]);
    }
    expect($this->get(($this->to)('previews'))->status())->toBe(404);
    ($this->run)();
    foreach ($available as $section) {
        $this->get(($this->to)($section))->assertOk()->assertSee('shopfront');
    }
});

it('answers another team as if there is no such application, on every section', function () {
    $other = Team::factory()->create();
    ($this->as)(AccessWorld::user($other), $other);
    foreach ($this->sections as $section) {
        expect([$section, $this->get(($this->to)($section))->status()])->toBe([$section, 404]);
    }
    $this->get(($this->to)('deployment.show', ['deployment_uuid' => 'x']))->assertNotFound();
});

it('answers a page of the former team with not found on later calls', function () {
    ($this->run)();
    $open = fn () => [
        [($this->show)(), 'deploy'], [($this->card)('image'), 'save'],
        [Livewire::test(Domains::class, ['workload' => $this->workload->fresh()]), 'add'], [Livewire::test(Storage::class, ['workload' => $this->workload->fresh()]), 'addVolume'],
        [Livewire::test(Logs::class, ['workload' => $this->workload->fresh()]), 'getLogs'], [Livewire::test(Terminal::class, ['workload' => $this->workload->fresh()]), '$refresh'],
        [Livewire::test(Files::class, ['workload' => $this->workload->fresh()]), '$refresh'],
    ];
    $pages = $open();
    $other = Team::factory()->create();
    ($this->as)(AccessWorld::user($other), $other);
    foreach ($pages as [$page, $method]) {
        expect([$method, ($this->code)($page, $method)])->toBe([$method, 404]);
    }
    expect($this->workload->deployments()->count())->toBe(1);
});

it('is gone on later calls when Kubernetes is turned off', function () {
    $page = ($this->show)();
    InstanceSettings::query()->update(['is_kubernetes_enabled' => false]);
    instanceSettings()->refresh();
    $page->call('deploy')->assertNotFound();
    expect($this->workload->deployments()->count())->toBe(0);
});

it('needs the project and the environment of the application in the address', function () {
    $other = Environment::factory()->create(['project_id' => Project::factory()->create(['team_id' => $this->world->team->id])->id]);
    $this->get(($this->to)('show', ['environment_uuid' => $other->uuid]))->assertNotFound();
    $this->get(($this->to)('show', ['project_uuid' => $other->project->uuid]))->assertNotFound();
});

it('lets a person who may only read look and nothing else', function () {
    $deployment = ($this->deployed)();
    ($this->as)(($this->scoped)('read'));
    foreach (['show', 'domains', 'storage', 'scaling', 'deployments', 'maintenance', 'logs'] as $section) {
        expect([$section, $this->get(($this->to)($section))->status()])->toBe([$section, 200]);
    }
    foreach ([['deploy'], ['restart'], ['start'], ['stop'], ['rollback', $deployment->uuid], ['cancel', $deployment->uuid], ['toggleMaintenance'], ['saveMaintenancePage'], ['resize']] as $call) {
        expect([$call[0], ($this->code)(($this->show)(), ...$call)])->toBe([$call[0], 403]);
    }
    foreach ([['save']] as $call) {
        ($this->card)('image')->set('values.image', 'nginx:9')->call(...$call)->assertForbidden();
    }
    Livewire::test(Domains::class, ['workload' => $this->workload->fresh()])->set('new.host', 'a.example.com')->call('add')->assertForbidden();
    Livewire::test(Storage::class, ['workload' => $this->workload->fresh()])->set('newVolume.name', 'data')->call('addVolume')->assertForbidden();
    expect($this->workload->deployments()->count())->toBe(1)->and($this->workload->fresh()->image)->toBe('nginx:1');
});

it('lets a person who may deploy deploy, and not change a setting', function () {
    ($this->as)(($this->scoped)('deploy'));
    ($this->show)()->call('deploy')->assertRedirect();
    expect($this->workload->deployments()->count())->toBe(1);
    ($this->card)('image')->set('values.image', 'nginx:9')->call('save')->assertForbidden();
    ($this->show)()->call('toggleMaintenance')->assertForbidden();
});

it('lets a person of the environment read the logs, and never open a terminal or files', function () {
    ($this->run)();
    ($this->as)(($this->scoped)('write'));
    $page = Livewire::test(Logs::class, ['workload' => $this->workload->fresh()])->assertOk()->assertSet('container', 'app');
    expect($page->call('getLogs')->effects['returns'][0])->toContain('hello there');
    Livewire::test(Terminal::class, ['workload' => $this->workload->fresh()])->assertForbidden();
    Livewire::test(Files::class, ['workload' => $this->workload->fresh()])->assertForbidden();
    foreach (['terminal', 'files'] as $section) {
        expect($this->get(($this->to)($section))->status())->not->toBe(200);
    }
});

it('hides what may hold secrets from who may not see them', function () {
    $this->workload->update(['command' => ['run', 'tops3cret'], 'http_basic_auth_username' => 'tops3cret', 'custom_labels' => ['a' => 'tops3cret'], 'maintenance_page' => 'tops3cret',
        'health_check_enabled' => true, 'health_check_type' => 'cmd', 'health_check_command' => 'tops3cret', 'ingress_request_headers' => [['name' => 'X', 'value' => 'tops3cret']], 'pre_deployment_command' => 'tops3cret']);
    $this->workload->files()->create(['mount_path' => '/etc/a', 'content' => 'tops3cret', 'mode' => 0444]);
    $deployment = ($this->deployed)();
    $deployment->forceFill(['log' => [['at' => '2026-01-01T00:00:00Z', 'stage' => 'start', 'type' => 'stdout', 'text' => 'tops3cret']]])->save();
    ($this->as)(($this->scoped)('read'));
    foreach (array_diff($this->sections, ['terminal', 'files']) as $section) {
        expect([$section, str_contains($this->get(($this->to)($section))->getContent(), 'tops3cret')])->toBe([$section, false]);
    }
    $this->get(($this->to)('deployment.show', ['deployment_uuid' => $deployment->uuid]))->assertOk()->assertDontSee('tops3cret')->assertSee('only admins can view');
    foreach (array_keys(Settings::CARDS) as $card) {
        expect([$card, str_contains(json_encode(($this->card)($card)->snapshot), 'tops3cret')])->toBe([$card, false]);
    }
    $file = $this->workload->files()->first();
    Livewire::test(Storage::class, ['workload' => $this->workload->fresh()])->call('editFile', $file->id)->assertForbidden();
});

it('never gives the password of basic authentication to a page', function () {
    $this->workload->update(['is_http_basic_auth_enabled' => true, 'http_basic_auth_username' => 'u', 'http_basic_auth_password' => 'hunter2hunter2']);
    $page = ($this->card)('proxy');
    expect(json_encode($page->snapshot))->not->toContain('hunter2')->and($page->html())->not->toContain('hunter2');
    $page->set('values.is_gzip_enabled', false)->call('save');
    expect($this->workload->fresh()->http_basic_auth_password)->toBe('hunter2hunter2');
    ($this->card)('proxy')->set('values.http_basic_auth_password', 'another-one')->call('save');
    expect($this->workload->fresh()->http_basic_auth_password)->toBe('another-one');
});

it('saves every card', function () {
    $credential = RegistryCredential::query()->create(['team_id' => $this->world->team->id, 'name' => 'r', 'registry' => 'ghcr.io', 'username' => 'u', 'password' => 'p']);
    $cards = [
        'details' => [['name' => 'other', 'description' => 'hi'], ['name' => 'other', 'description' => 'hi']],
        'image' => [['image' => 'ghcr.io/o/a:2', 'registry_credential_uuid' => $credential->uuid], ['image' => 'ghcr.io/o/a:2', 'registry_credential_id' => $credential->id]],
        'source' => [['git_repository' => 'https://github.com/acme/app', 'git_branch' => 'main', 'is_git_submodules_enabled' => false], ['git_repository' => 'https://github.com/acme/app', 'git_branch' => 'main', 'is_git_submodules_enabled' => false]],
        'build' => [['build_pack' => 'dockerfile', 'base_directory' => '/app', 'disable_build_cache' => true], ['build_pack' => 'dockerfile', 'base_directory' => '/app', 'disable_build_cache' => true]],
        'container' => [['command' => "sh\n-c", 'arguments' => 'echo hi'], ['command' => ['sh', '-c'], 'arguments' => ['echo hi']]],
        'commands' => [['pre_deployment_command' => 'migrate', 'post_deployment_command' => 'warm', 'deployment_command_timeout' => '90'], ['pre_deployment_command' => 'migrate', 'post_deployment_command' => 'warm', 'deployment_command_timeout' => 90]],
        'ports' => [['ports' => "80\n8080", 'published_ports' => '30080=80'], ['ports' => [80, 8080], 'published_ports' => ['30080' => 80]]],
        'scaling' => [['replicas' => '2', 'max_replicas' => '5', 'cpu_target' => '70'], ['replicas' => 2, 'max_replicas' => 5, 'cpu_target' => 70]],
        'draining' => [['drain_seconds' => '7', 'stop_seconds' => '45'], ['drain_seconds' => 7, 'stop_seconds' => 45]],
        'limits' => [['cpu_request' => '50m', 'cpu_limit' => '2', 'memory_request' => '64Mi', 'memory_limit' => '1Gi'], ['cpu_request' => '50m', 'cpu_limit' => '2', 'memory_request' => '64Mi', 'memory_limit' => '1Gi']],
        'gpu' => [['gpus' => '1', 'node_selector' => 'disk=ssd'], ['gpus' => 1, 'node_selector' => ['disk' => 'ssd']]],
        'healthcheck' => [['health_check_enabled' => true, 'health_check_type' => 'http', 'health_check_path' => '/up', 'health_check_port' => '8080', 'health_check_interval' => '9'], ['health_check_enabled' => true, 'health_check_path' => '/up', 'health_check_port' => 8080, 'health_check_interval' => 9]],
        'expert' => [['run_as_user' => '1000', 'read_only_root' => true, 'custom_labels' => 'team=web'], ['run_as_user' => 1000, 'read_only_root' => true, 'custom_labels' => ['team' => 'web']]],
        'advanced' => [['is_auto_deploy_enabled' => false], ['is_auto_deploy_enabled' => false]],
        'redirects' => [['www_redirect' => 'www', 'force_https' => false], ['www_redirect' => 'www', 'force_https' => false]],
        'proxy' => [['ingress_allowed_ips' => "10.0.0.0/8\n192.0.2.1", 'ingress_request_headers' => "X-Team: web:1\nX-B: 2"], ['ingress_allowed_ips' => ['10.0.0.0/8', '192.0.2.1'], 'ingress_request_headers' => [['name' => 'X-Team', 'value' => 'web:1'], ['name' => 'X-B', 'value' => '2']]]],
    ];
    expect(array_keys($cards))->toBe(array_keys(Settings::CARDS));
    foreach ($cards as $name => [$set, $stored]) {
        $page = ($this->card)($name);
        foreach ($set as $field => $value) {
            $page->set("values.$field", $value);
        }
        $page->call('save')->assertDispatched('success');
        expect([$name, array_intersect_key($this->workload->fresh()->toArray() + ['published_ports' => $this->workload->fresh()->published_ports], $stored)])->toEqual([$name, $stored]);
        // The saved values show again, and saving them again changes nothing.
        $again = ($this->card)($name);
        foreach (array_diff_key($set, ['registry_credential_uuid' => 1]) as $field => $value) {
            expect([$field, $again->get('values')[$field]])->toBe([$field, $value]);
        }
    }
});

it('tells what is wrong with a value and saves nothing', function () {
    ($this->card)('scaling')->set('values.replicas', '2')->set('values.cpu_target', 'lots')->call('save')->assertHasErrors('values.cpu_target')->assertNotDispatched('success');
    ($this->card)('ports')->set('values.ports', 'http')->call('save')->assertHasErrors('values.ports')->assertNotDispatched('success');
    ($this->card)('ports')->set('values.published_ports', 'no pair')->call('save')->assertHasErrors('values.published_ports')->assertNotDispatched('success');
    expect($this->workload->fresh())->replicas->toBe(1)->ports->toBe([80]);
});

it('does not save a field that the card does not have, or a secret of who may not see it', function () {
    ($this->card)('details')->set('values.image', 'evil:1')->set('values.name', 'renamed')->call('save');
    expect($this->workload->fresh())->image->toBe('nginx:1')->name->toBe('renamed');
    ($this->as)(($this->scoped)('deploy'));
    ($this->card)('container')->assertDontSee('Entrypoint')->set('values.command', 'evil')->call('save');
    expect($this->workload->fresh()->command)->toBeEmpty();
});

it('keeps what another person saved meanwhile in a field that was not touched', function () {
    $page = ($this->card)('scaling');
    $this->workload->fresh()->update(['replicas' => 4]);
    $page->set('values.cpu_target', '65')->call('save');
    expect($this->workload->fresh())->replicas->toBe(4)->cpu_target->toBe(65);
});

it('adds, changes and removes domains', function () {
    $domains = fn () => Livewire::test(Domains::class, ['workload' => $this->workload->fresh()]);
    $domains()->set('new.host', 'a.example.com')->call('add')->assertDispatched('success')->assertSet('new.host', '');
    $domains()->set('new.host', 'b.example.com')->set('new.path', '/x')->set('new.port', '80')->call('add')->assertDispatched('success');
    expect($this->workload->fresh()->domain_routes)->toEqual([
        ['scheme' => 'https', 'host' => 'a.example.com', 'port' => 80, 'path' => '/', 'noindex' => false], ['scheme' => 'https', 'host' => 'b.example.com', 'port' => 80, 'path' => '/x', 'noindex' => false],
    ]);
    $domains()->set('routes.0.host', 'c.example.com')->set('routes.0.noindex', true)->call('save')->assertDispatched('success');
    $domains()->call('remove', 'b.example.com', '/x');
    expect($this->workload->fresh()->domain_routes)->toHaveCount(1)->and($this->workload->fresh()->domain_routes[0])->toMatchArray(['host' => 'c.example.com', 'noindex' => true]);
    $domains()->set('new.host', 'not a host')->call('add')->assertDispatched('error')->assertSet('new.host', 'not a host');
    $domains()->set('new.host', 'd.example.com')->set('new.port', '99999')->call('add')->assertDispatched('error');
});

it('refuses a domain of another team', function () {
    $other = Team::factory()->create();
    $environment = Environment::factory()->create(['project_id' => Project::factory()->create(['team_id' => $other->id])->id]);
    KubernetesWorkload::factory()->create(['environment_id' => $environment->id, 'kubernetes_cluster_id' => $this->world->cluster->id, 'namespace_uid' => $this->workload->namespace_uid, 'object_name' => 'theirs',
        'ports' => [80], 'domain_routes' => [['scheme' => 'https', 'host' => 'taken.example.com', 'port' => 80, 'path' => '/', 'noindex' => false]]]);
    Livewire::test(Domains::class, ['workload' => $this->workload->fresh()])->set('new.host', 'taken.example.com')->call('add')->assertDispatched('error');
    expect($this->workload->fresh()->domain_routes)->toBeEmpty();
});

it('adds, changes, detaches and deletes volumes', function () {
    $page = fn () => Livewire::test(Storage::class, ['workload' => $this->workload->fresh()]);
    $page()->set('newVolume.name', 'data')->set('newVolume.mount_path', '/data')->set('newVolume.size', '1Gi')->call('addVolume')->assertDispatched('success');
    $volume = $this->workload->volumes()->sole();
    $page()->call('editVolume', $volume->id)->assertSet('volumeId', $volume->id)->set('volume.size', '2Gi')->call('saveVolume')->assertDispatched('success')->assertSet('volumeId', null);
    expect($volume->fresh()->size)->toBe('2Gi');
    $page()->call('editVolume', $volume->id)->set('volume.size', '1Gi')->call('saveVolume')->assertDispatched('error');
    $page()->call('detachVolume', $volume->id)->assertSee('Detached');
    expect($volume->fresh()->detached_at)->not->toBeNull();
    $page()->call('attachVolume', $volume->id);
    expect($volume->fresh()->detached_at)->toBeNull();
    ($this->as)(($this->scoped)('write'));
    $page()->call('deleteVolume', $volume->id)->assertForbidden();
    expect($volume->fresh())->not->toBeNull();
    ($this->as)($this->world->user);
    $page()->call('deleteVolume', $volume->id)->assertDispatched('success');
    expect($volume->fresh())->toBeNull();
});

it('adds, changes and deletes files', function () {
    $page = fn () => Livewire::test(Storage::class, ['workload' => $this->workload->fresh()]);
    $page()->set('newFile.mount_path', '/etc/app.conf')->set('newFile.content', 'a=1')->call('addFile')->assertDispatched('success');
    $file = $this->workload->files()->sole();
    $page()->call('editFile', $file->id)->assertSet('file.content', 'a=1')->set('file.content', 'a=2')->set('file.mode', '0400')->call('saveFile')->assertDispatched('success');
    expect($file->fresh())->content->toBe('a=2')->mode->toBe(0400);
    ($this->as)(($this->scoped)('write'));
    $page()->call('editFile', $file->id)->assertSet('file.content', 'a=2')->set('file.mode', '0444')->call('saveFile')->assertDispatched('success');
    expect($file->fresh())->content->toBe('a=2')->mode->toBe(0444);
    $page()->call('deleteFile', $file->id)->assertDispatched('success');
    expect($file->fresh())->toBeNull();
});

it('reaches no volume or file of another application', function () {
    $other = KubernetesWorkload::factory()->create(['environment_id' => $this->world->environment->id, 'kubernetes_cluster_id' => $this->world->cluster->id, 'namespace_uid' => $this->workload->namespace_uid, 'object_name' => 'other']);
    $volume = $other->volumes()->create(['name' => 'data', 'mount_path' => '/data', 'size' => '1Gi']);
    $file = $other->files()->create(['mount_path' => '/a', 'content' => 'x', 'mode' => 0444]);
    foreach ([['editVolume', $volume->id], ['detachVolume', $volume->id], ['attachVolume', $volume->id], ['deleteVolume', $volume->id], ['editFile', $file->id], ['deleteFile', $file->id]] as $call) {
        expect([$call[0], ($this->code)(Livewire::test(Storage::class, ['workload' => $this->workload->fresh()]), ...$call)])->toBe([$call[0], 404]);
    }
});

it('deploys, shows the stages and stops', function () {
    ($this->show)()->call('deploy')->assertRedirect();
    $deployment = $this->workload->deployments()->sole();
    expect($deployment->user_id)->toBe($this->world->user->id);
    $address = ($this->to)('deployment.show', ['deployment_uuid' => $deployment->uuid]);
    $this->world->until($deployment, 'start');
    $this->get($address)->assertOk()->assertSee('aria-current="step"', false)->assertSee('Switch traffic')->assertSee('Old pods serving')->assertSee('New pods serving')->assertSee('wire:poll.2000ms', false);
    ($this->show)()->call('cancel', $deployment->uuid)->assertDispatched('success');
    $this->world->finish($deployment);
    expect($deployment->status)->toBe(Status::CANCELLED_BY_USER);
    $this->get($address)->assertOk()->assertDontSee('wire:poll.2000ms', false);
});

it('says why it cannot deploy', function () {
    $this->world->cluster->namespaces()->update(['is_deployable' => false]);
    ($this->show)()->call('deploy')->assertDispatched('error');
    expect($this->workload->deployments()->count())->toBe(0);
});

it('lists the deployments of a status, and rolls back to one', function () {
    $first = ($this->deployed)();
    $this->workload->fresh()->update(['image' => 'nginx:2']);
    $second = ($this->deployed)();
    $this->get(($this->to)('deployments'))->assertSee($first->uuid)->assertSee($second->uuid)->assertSee("rollback('{$first->uuid}')", false)->assertDontSee("rollback('{$second->uuid}')", false);
    $this->get(($this->to)('deployments').'?deploymentStatus=failed')->assertOk()->assertDontSee($first->uuid)->assertSee('No deployments');
    ($this->show)()->call('rollback', $first->uuid)->assertRedirect();
    expect($this->workload->deployments()->latest('id')->first())->rollback_of_id->toBe($first->id)->image->toBe($first->image);
});

it('reaches no deployment of another application', function () {
    $other = KubernetesWorkload::factory()->create(['environment_id' => $this->world->environment->id, 'kubernetes_cluster_id' => $this->world->cluster->id, 'namespace_uid' => $this->workload->namespace_uid, 'object_name' => 'other']);
    $deployment = DeployWorkload::deploy($other, $this->world->user);
    $this->get(($this->to)('deployment.show', ['deployment_uuid' => $deployment->uuid]))->assertNotFound();
    ($this->show)()->call('cancel', $deployment->uuid)->assertNotFound();
    ($this->show)()->call('rollback', $deployment->uuid)->assertNotFound();
    expect($deployment->fresh()->status)->toBe(Status::QUEUED);
});

it('stops, starts and restarts', function () {
    ($this->run)();
    ($this->show)()->call('restart')->assertRedirect();
    $this->world->finish($this->workload->deployments()->latest('id')->first());
    ($this->show)()->call('stop');
    $this->world->finish($this->workload->deployments()->latest('id')->first());
    expect($this->world->get('Deployment', 'web')['spec']['replicas'])->toBe(0);
    ($this->show)()->call('start');
    $this->world->finish($this->workload->deployments()->latest('id')->first());
    expect($this->world->get('Deployment', 'web')['spec']['replicas'])->toBe(1);
});

it('switches maintenance mode and keeps its page', function () {
    $this->workload->update(['domain_routes' => [['scheme' => 'https', 'host' => 'a.example.com', 'port' => 80, 'path' => '/', 'noindex' => false]]]);
    ($this->deployed)();
    ($this->show)()->set('maintenancePage', '<h1>Back soon</h1>')->call('saveMaintenancePage')->assertDispatched('success');
    ($this->show)()->assertSet('maintenancePage', '<h1>Back soon</h1>')->call('toggleMaintenance')->assertDispatched('success')->assertSee('Maintenance mode is on');
    expect($this->workload->fresh())->is_maintenance_enabled->toBeTrue()->maintenance_page->toBe('<h1>Back soon</h1>');
    ($this->show)()->call('toggleMaintenance');
    expect($this->workload->fresh())->is_maintenance_enabled->toBeFalse()->maintenance_page->toBe('<h1>Back soon</h1>');
});

it('resizes the pods that run', function () {
    $this->workload->update(['cpu_request' => '100m', 'cpu_limit' => '1', 'memory_request' => '128Mi', 'memory_limit' => '256Mi']);
    ($this->show)()->call('resize')->assertDispatched('error');
    ($this->run)();
    $this->get(($this->to)('resource-limits'))->assertSee('Resize now');
});

it('shows the pods and where they run', function () {
    ($this->run)();
    $this->get(($this->to)('servers'))->assertSee('web-1-a');
});

it('gives an adopted application only what Coolify took over', function () {
    ($this->adopt)();
    foreach (['domains', 'ports', 'storage', 'healthcheck', 'expert', 'maintenance'] as $section) {
        expect([$section, $this->get(($this->to)($section))->status()])->toBe([$section, 404]);
    }
    foreach (['show', 'environment-variables', 'logs', 'deployments', 'scaling', 'servers', 'resource-limits', 'danger'] as $section) {
        expect([$section, $this->get(($this->to)($section))->status()])->toBe([$section, 200]);
    }
    $this->get(($this->to)())->assertSee('Coolify adopted this application')->assertDontSee('Zero-downtime deployments');
    ($this->card)('scaling')->set('values.replicas', '3')->call('save')->assertDispatched('success');
    expect($this->workload->fresh()->replicas)->toBe(3)->and(Settings::isFor('container', $this->workload))->toBeFalse();
    ($this->card)('details')->set('values.name', 'renamed')->call('save')->assertDispatched('success');
});

it('releases an adopted application and leaves the cluster as it is', function () {
    ($this->adopt)();
    $before = $this->world->get('Deployment', 'old');
    Livewire::test(Danger::class, ['resource' => $this->workload])->assertSee('Release application')->call('delete', 'password')->assertRedirect();
    expect(KubernetesWorkload::query()->find($this->workload->id))->toBeNull()->and($this->world->get('Deployment', 'old')['spec'])->toBe($before['spec']);
});

it('deletes an application, with its volumes when asked', function () {
    $this->workload->volumes()->create(['name' => 'data', 'mount_path' => '/data', 'size' => '1Gi']);
    $danger = fn () => Livewire::test(Danger::class, ['resource' => $this->workload->fresh()]);
    $danger()->assertSee('Delete application')->assertSee('Permanently delete the volumes')->assertDontSee('Docker')->assertDontSee('from Coolify only');
    expect($danger()->call('delete', 'wrong')->effects['returns'][0])->toBe('The provided password is incorrect.');
    ($this->as)(($this->scoped)('write'));
    $danger()->call('delete', 'password');
    expect($this->workload->fresh()->deleting_at)->toBeNull();
    ($this->as)($this->world->user);
    $danger()->call('delete', 'password', ['delete_volumes'])->assertRedirect();
    Queue::assertPushed(DeleteKubernetesWorkloadJob::class);
    expect($this->workload->fresh())->deleting_at->not->toBeNull()->is_deleting_volumes->toBeTrue();
});

it('tells that settings wait for a deployment', function () {
    ($this->deployed)();
    Livewire::test(ConfigurationChecker::class, ['resource' => $this->workload->fresh()])->assertSet('isConfigurationChanged', false);
    $this->workload->fresh()->update(['replicas' => 3]);
    Livewire::test(ConfigurationChecker::class, ['resource' => $this->workload->fresh()])->assertSet('isConfigurationChanged', true);
});

it('keeps the environment settings on the application', function () {
    $page = fn () => Livewire::test(All::class, ['resource' => $this->workload->fresh()]);
    $page()->assertSet('is_env_sorting_enabled', false)->set('is_env_sorting_enabled', true)->call('instantSave');
    $page()->assertSet('is_env_sorting_enabled', true)->set('include_coolify_default_variables', false)->call('saveCoolifyDefaultVariables');
    expect($this->workload->fresh())->is_env_sorting_enabled->toBeTrue()->include_coolify_default_variables->toBeFalse();
    ($this->as)(($this->scoped)('read'));
    $page()->set('is_env_sorting_enabled', false)->call('instantSave');
    expect($this->workload->fresh()->is_env_sorting_enabled)->toBeTrue();
});

it('adds a scheduled task and opens it', function () {
    $add = fn (string $id) => Livewire::test(Add::class, ['id' => $id, 'type' => 'kubernetes-application', 'containerNames' => collect()]);
    $add((string) $this->workload->id)->set('name', 'nightly')->set('command', 'php -v')->set('frequency', '0 3 * * *')->set('timeout', 300)->call('submit')->assertDispatched('success');
    $task = $this->workload->scheduled_tasks()->sole();
    expect($task->kubernetes_workload_id)->toBe($this->workload->id);
    $this->get(($this->to)('scheduled-tasks').'?task_uuid='.$task->uuid)->assertOk()->assertSee('nightly');
    $other = Team::factory()->create();
    ($this->as)(AccessWorld::user($other), $other);
    expect(fn () => $add((string) $this->workload->id))->toThrow(Exception::class);
});

it('shows the deploy webhook and takes tags', function () {
    Livewire::test(Webhooks::class, ['resource' => $this->workload])->assertSet('isApplication', false)->assertSet('deploywebhook', fn ($url) => str_contains($url, $this->workload->uuid));
    Livewire::test(Tags::class, ['resource' => $this->workload])->set('newTags', 'blue')->call('submit');
    expect($this->workload->tags()->pluck('name')->all())->toBe(['blue']);
});
