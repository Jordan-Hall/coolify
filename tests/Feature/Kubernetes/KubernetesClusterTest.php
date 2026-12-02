<?php

use App\Actions\Kubernetes\ConnectKubernetesCluster;
use App\Actions\Kubernetes\ProbeKubernetesCluster;
use App\Actions\Kubernetes\RefreshKubernetesCluster;
use App\Actions\Kubernetes\UpdateKubernetesClusterCredential;
use App\Jobs\Kubernetes\RefreshKubernetesClusterJob;
use App\Models\AuditEvent;
use App\Models\InstanceSettings;
use App\Models\KubernetesCluster;
use App\Models\Team;
use App\Models\User;
use App\Rules\SafeWebhookUrl;
use App\Services\Kubernetes\Data\Credential;
use App\Services\Kubernetes\KubernetesException;
use App\Services\Kubernetes\KubernetesGateway;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\Support\Kubernetes\FakeCluster;
use Tests\Support\Kubernetes\FakeKubernetesGateway;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::forceCreate(['id' => 0]);
    SafeWebhookUrl::resolveHostsUsing(fn () => ['10.0.0.1']);
    app()->instance(KubernetesGateway::class, $this->gateway = new FakeKubernetesGateway);
    $this->fake = $this->gateway->add();
    $this->credential = new Credential('https://cluster.test:6443', 'ca', token: 'test-token');
    $this->team = Team::factory()->create();
});

afterEach(fn () => SafeWebhookUrl::resolveHostsUsing(null));

function signIn(Team $team, string $role): User
{
    $user = User::factory()->create();
    $team->members()->attach($user, ['role' => $role]);
    test()->actingAs($user);
    session(['currentTeam' => $team]);

    return $user;
}

it('connects a cluster without a change in it', function () {
    $before = $this->fake->objects;
    $cluster = ConnectKubernetesCluster::run($this->team, ' production ', $this->credential, 'Main')->fresh();

    expect($cluster)->name->toBe('production')->description->toBe('Main')->team_id->toBe($this->team->id)
        ->cluster_uid->toBe($this->fake->uid)->version->toBe('v1.37.2+k3s1')->is_connected->toBeTrue()
        ->and($cluster->credential())->toEqual($this->credential)
        ->and($this->gateway->connected)->toHaveKey($cluster->uuid)
        ->and($this->fake->objects)->toBe($before)
        ->and($this->gateway->sent)->toBe([]);
});

it('stores the login encrypted and shows it nowhere', function () {
    signIn($this->team, 'owner');
    $cluster = ConnectKubernetesCluster::run($this->team, 'production', $this->credential);
    UpdateKubernetesClusterCredential::run($cluster, $this->credential);

    expect(DB::table('kubernetes_clusters')->value('credentials'))->not->toContain('test-token')
        ->and($cluster->toJson())->not->toContain('test-token')
        ->and(AuditEvent::query()->count())->toBeGreaterThan(0)
        ->and(AuditEvent::all()->toJson())->not->toContain('test-token');
});

it('refuses an address that Coolify must not reach', function (string $server) {
    expect(fn () => ProbeKubernetesCluster::run(new Credential($server, token: 'x')))->toThrow(ValidationException::class);
})->with(['http://cluster.test:6443', 'https://127.0.0.1:6443', 'https://localhost:6443', 'https://169.254.169.254', 'https://[::1]:6443', 'https://0.0.0.0', 'ftp://cluster.test', 'cluster.test', '']);

it('allows a private address, except in the cloud', function () {
    $this->gateway->add(new FakeCluster('https://10.1.2.3:6443'));
    expect(ProbeKubernetesCluster::run(new Credential('https://10.1.2.3:6443', token: 'test-token'))->version)->toStartWith('v1.');

    config(['constants.coolify.self_hosted' => false]);
    expect(fn () => ProbeKubernetesCluster::run(new Credential('https://10.1.2.3:6443', token: 'test-token')))->toThrow(ValidationException::class);
});

it('stores nothing when the cluster cannot be used', function (callable $break) {
    $break($this);
    expect(fn () => ConnectKubernetesCluster::run($this->team, 'production', $this->credential))->toThrow(KubernetesException::class)
        ->and(KubernetesCluster::count())->toBe(0);
})->with([
    'wrong login' => [fn ($test) => $test->fake->token = 'other'],
    'not reachable' => [fn ($test) => $test->fake->online = false],
    'kubelink is down' => [fn ($test) => $test->gateway->down = true],
]);

it('stores nothing when kubelink stops between the check and the connection', function () {
    app()->instance(KubernetesGateway::class, new class($this->fake) extends FakeKubernetesGateway
    {
        public function __construct(FakeCluster $fake)
        {
            $this->add($fake);
        }

        public function connect(KubernetesCluster $cluster): void
        {
            $this->down = true;
            parent::connect($cluster);
        }
    });
    expect(fn () => ConnectKubernetesCluster::run($this->team, 'production', $this->credential))->toThrow(KubernetesException::class)
        ->and(KubernetesCluster::count())->toBe(0);
});

it('connects the same cluster only once for a team', function () {
    ConnectKubernetesCluster::run($this->team, 'production', $this->credential);
    expect(fn () => ConnectKubernetesCluster::run($this->team, 'second', $this->credential))->toThrow(ValidationException::class, 'already connected as production')
        ->and(fn () => ConnectKubernetesCluster::run($this->team, 'production', $this->credential))->toThrow(ValidationException::class)
        ->and(ConnectKubernetesCluster::run(Team::factory()->create(), 'production', $this->credential)->exists)->toBeTrue();
});

it('needs a name', function () {
    ConnectKubernetesCluster::run($this->team, ' ', $this->credential);
})->throws(ValidationException::class);

it('changes the login of the same cluster', function () {
    $cluster = ConnectKubernetesCluster::run($this->team, 'production', $this->credential);
    $this->fake->token = 'new-token';
    UpdateKubernetesClusterCredential::run($cluster, new Credential('https://cluster.test:6443', token: 'new-token'));

    expect($cluster->fresh()->credential()->token)->toBe('new-token');
});

it('keeps the old login when the new one does not work, or is for another cluster', function (Credential $new, string $exception) {
    $this->gateway->add(new FakeCluster('https://other.test:6443'));
    $cluster = ConnectKubernetesCluster::run($this->team, 'production', $this->credential);

    expect(fn () => UpdateKubernetesClusterCredential::run($cluster, $new))->toThrow($exception)
        ->and($cluster->fresh()->credential())->toEqual($this->credential);
})->with([
    [fn () => new Credential('https://cluster.test:6443', token: 'wrong'), KubernetesException::class],
    [fn () => new Credential('https://other.test:6443', token: 'test-token'), ValidationException::class],
]);

it('keeps what is known about a cluster that does not answer', function () {
    $cluster = ConnectKubernetesCluster::run($this->team, 'production', $this->credential);
    $seen = $cluster->fresh()->last_seen_at;
    $this->travel(5)->minutes();
    $this->fake->online = false;
    RefreshKubernetesCluster::run($cluster);

    expect($cluster->fresh())->is_connected->toBeFalse()->last_error->toBe('The cluster does not answer.')
        ->version->toBe('v1.37.2+k3s1')
        ->and($cluster->fresh()->last_seen_at->equalTo($seen))->toBeTrue();

    $this->fake->online = true;
    $this->fake->kubernetes = 'v1.38.0';
    (new RefreshKubernetesClusterJob($cluster))->handle();
    expect($cluster->fresh())->is_connected->toBeTrue()->last_error->toBeNull()->version->toBe('v1.38.0')
        ->and($cluster->fresh()->last_seen_at->gt($seen))->toBeTrue();
});

it('reports a kubelink that does not answer', function () {
    $cluster = ConnectKubernetesCluster::run($this->team, 'production', $this->credential);
    $this->gateway->down = true;
    RefreshKubernetesCluster::run($cluster);

    expect($cluster->fresh())->is_connected->toBeFalse()->last_error->toContain('Kubelink');
});

it('stops to watch a cluster that is removed, and leaves the cluster as it is', function (callable $remove) {
    $cluster = ConnectKubernetesCluster::run($this->team, 'production', $this->credential);
    $before = $this->fake->objects;
    $remove($cluster, $this);

    expect($this->gateway->connected)->toBe([])
        ->and($this->fake->objects)->toBe($before)
        ->and(KubernetesCluster::count())->toBe(0);
})->with([
    'removed' => [fn (KubernetesCluster $cluster) => $cluster->delete()],
    'with its team' => [fn (KubernetesCluster $cluster) => $cluster->team->delete()],
]);

it('is removed also when kubelink does not answer', function () {
    $cluster = ConnectKubernetesCluster::run($this->team, 'production', $this->credential);
    $this->gateway->down = true;
    $cluster->delete();

    expect(KubernetesCluster::count())->toBe(0);
});

it('can be changed only by an admin of its team', function (string $role, bool $change) {
    $user = signIn($this->team, $role);
    $cluster = KubernetesCluster::factory()->for($this->team)->create();

    expect($user->can('view', $cluster))->toBeTrue()
        ->and($user->can('create', KubernetesCluster::class))->toBe($change)
        ->and($user->can('update', $cluster))->toBe($change)
        ->and($user->can('delete', $cluster))->toBe($change);
})->with([['owner', true], ['admin', true], ['member', false]]);

it('does not exist for another team', function () {
    $user = signIn(Team::factory()->create(), 'owner');
    $cluster = KubernetesCluster::factory()->for($this->team)->create();

    expect($user->can('view', $cluster))->toBeFalse()
        ->and($user->can('update', $cluster))->toBeFalse()
        ->and($user->can('delete', $cluster))->toBeFalse()
        ->and(KubernetesCluster::ownedByCurrentTeam()->count())->toBe(0);
});

it('is refreshed each minute, and only while Kubernetes is on', function () {
    Queue::fake();
    $cluster = KubernetesCluster::factory()->create();
    $run = fn () => collect(app(Schedule::class)->events())->first(fn ($event) => $event->description === 'kubernetes:refresh-clusters');
    config(['constants.kubernetes.enabled' => false]);
    expect($run()->expression)->toBe('* * * * *')->and($run()->filtersPass(app()))->toBeFalse();
    instanceSettings()->update(['is_kubernetes_enabled' => true]);
    expect($run()->filtersPass(app()))->toBeTrue();
    $run()->run(app());

    Queue::assertPushed(RefreshKubernetesClusterJob::class, fn ($job) => $job->cluster->is($cluster));
});
