<?php

use App\Actions\Kubernetes\ChangeNamespaceAccess;
use App\Models\KubernetesCluster;
use App\Models\KubernetesNamespace;
use App\Models\KubernetesObject;
use App\Models\Team;
use App\Models\User;
use App\Services\Kubernetes\Access\Ability;
use App\Services\Kubernetes\Access\KubernetesAccess;
use App\Services\Kubernetes\Access\Refusal;
use App\Services\Kubernetes\Ownership;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Kubernetes\AccessWorld;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->team = Team::factory()->create();
    $this->cluster = KubernetesCluster::factory()->for($this->team)->create();
    $this->access = app(KubernetesAccess::class);
});

/** @return list<string> What the user may do. */
function abilities(User $user, Team $team, KubernetesObject $object): array
{
    return collect(Ability::cases())->filter(fn (Ability $ability) => app(KubernetesAccess::class)->allows($user, $team->id, $object, $ability))->map->value->values()->all();
}

it('gives each role what it has for servers', function (string $role, ?array $access, array $expected) {
    AccessWorld::open($this->cluster);
    expect(abilities(AccessWorld::user($this->team, $role, $access), $this->team, AccessWorld::object($this->cluster)))->toBe($expected);
})->with([
    'owner' => ['owner', null, ['view', 'logs', 'operate', 'change', 'delete', 'terminal', 'deploy']],
    'admin' => ['admin', null, ['view', 'logs', 'operate', 'change', 'delete', 'terminal', 'deploy']],
    'member' => ['member', null, ['view', 'logs']],
    'member who deploys' => ['member', [['scope' => 'team', 'levels' => ['deploy']]], ['view', 'logs', 'operate', 'deploy']],
    'member who writes' => ['member', [['scope' => 'team', 'levels' => ['write']]], ['view', 'logs', 'operate', 'change', 'deploy']],
    'member who deletes' => ['member', [['scope' => 'team', 'levels' => ['delete']]], ['view', 'logs', 'delete']],
    'member of one project' => ['member', [['scope' => 'project', 'uuid' => 'x', 'levels' => ['write']]], []],
]);

it('lets nobody write or open a terminal until an admin allows it in the namespace', function (array $settings, array $expected) {
    AccessWorld::namespace($this->cluster, 'shop', $settings);
    expect(abilities(AccessWorld::user($this->team), $this->team, AccessWorld::object($this->cluster)))->toBe($expected);
})->with([
    'nothing' => [[], ['view', 'logs']],
    'write' => [['is_writable' => true], ['view', 'logs', 'operate', 'change', 'delete']],
    'terminal' => [['is_terminal_enabled' => true], ['view', 'logs', 'terminal']],
    'applications without changes' => [['is_deployable' => true], ['view', 'logs']],
    'applications' => [['is_writable' => true, 'is_deployable' => true], ['view', 'logs', 'operate', 'change', 'delete', 'deploy']],
]);

it('only looks in a namespace that nobody decided about', function () {
    $owner = AccessWorld::user($this->team);
    $object = AccessWorld::object($this->cluster);
    expect(abilities($owner, $this->team, $object))->toBe(['view', 'logs'])
        ->and($this->access->refusal($owner, $this->team->id, $object, Ability::Change))->toBe(Refusal::ReadOnly)
        ->and($this->access->refusal($owner, $this->team->id, $object, Ability::Terminal))->toBe(Refusal::TerminalOff);
});

it('protects what the cluster needs also from an owner', function (?string $namespace, array $attributes) {
    if ($namespace !== null) {
        AccessWorld::open($this->cluster, $namespace);
    }
    $owner = AccessWorld::user($this->team);
    $object = AccessWorld::object($this->cluster, $namespace, $attributes);
    expect(abilities($owner, $this->team, $object))->toBe(['view', 'logs']);
    foreach ([Ability::Operate, Ability::Change, Ability::Delete, Ability::Terminal] as $ability) {
        expect($this->access->refusal($owner, $this->team->id, $object, $ability))->toBe(Refusal::Protected);
    }
})->with([
    ['kube-system', []], ['kube-public', []], ['kube-node-lease', []], ['coolify', []], ['coolify-system', []], ['coolify-access', []],
    'a pod of the kubelet' => ['shop', ['ownership' => Ownership::Protected]],
    'in no namespace' => [null, ['kind' => 'PersistentVolume', 'plural' => 'persistentvolumes']],
]);

it('lets only admins of the cluster work with its servers', function () {
    $node = AccessWorld::object($this->cluster, null, ['kind' => 'Node', 'plural' => 'nodes', 'ownership' => Ownership::Protected]);
    $member = AccessWorld::user($this->team, 'member', [['scope' => 'team', 'levels' => ['root']]]);
    expect(abilities(AccessWorld::user($this->team, 'admin'), $this->team, $node))->toBe(['view', 'logs', 'operate', 'change'])
        ->and(abilities($member, $this->team, $node))->toBe(['view', 'logs']);
});

it('shows another team nothing without a grant', function () {
    $other = Team::factory()->create();
    $owner = AccessWorld::user($other);
    AccessWorld::open($this->cluster);
    $object = AccessWorld::object($this->cluster);
    foreach (Ability::cases() as $ability) {
        expect($this->access->refusal($owner, $other->id, $object, $ability))->toBe(Refusal::Hidden);
        // Also when the user names the team of the cluster, without being in it.
        expect($this->access->refusal($owner, $this->team->id, $object, $ability))->toBe(Refusal::Hidden);
    }
    expect($this->access->sees($owner, $other->id, $this->cluster))->toBeFalse()
        ->and($this->access->sees($owner, $this->team->id, $this->cluster))->toBeFalse()
        ->and($this->access->clusters($other->id)->count())->toBe(0)
        ->and($this->access->namespaces($other->id, $this->cluster))->toBe([])
        ->and($this->access->scope(KubernetesObject::query(), $other->id, $this->cluster)->count())->toBe(0);
});

it('gives another team what was granted to it, in that namespace only', function (array $granted, array $expected) {
    $other = Team::factory()->create();
    $third = Team::factory()->create();
    $owner = AccessWorld::user($other);
    AccessWorld::open($this->cluster)->grants()->create(['team_id' => $other->id, 'abilities' => $granted]);
    AccessWorld::open($this->cluster, 'bank')->grants()->create(['team_id' => $third->id, 'abilities' => ['logs', 'write', 'terminal']]);
    $foreign = KubernetesCluster::factory()->for($this->team)->create();
    $shop = AccessWorld::object($this->cluster);
    $hidden = [AccessWorld::object($this->cluster, 'bank'), AccessWorld::object($foreign), AccessWorld::object($this->cluster, null, ['kind' => 'Node', 'plural' => 'nodes'])];
    expect(abilities($owner, $other, $shop))->toBe($expected);
    foreach ($hidden as $object) {
        expect(abilities($owner, $other, $object))->toBe([]);
    }
    expect($this->access->sees($owner, $other->id, $this->cluster))->toBeTrue()
        ->and($this->access->sees($owner, $other->id, $foreign))->toBeFalse()
        ->and($this->access->clusters($other->id)->pluck('id')->all())->toBe([$this->cluster->id])
        ->and($this->access->namespaces($other->id, $this->cluster))->toBe(['shop'])
        ->and($this->access->scope(KubernetesObject::query(), $other->id, $this->cluster)->pluck('id')->all())->toBe([$shop->id])
        ->and(abilities(AccessWorld::user($other, 'member'), $other, $shop))->toBe(array_values(array_intersect($expected, ['view', 'logs'])));
})->with([
    'look' => [[], ['view']],
    'logs' => [['logs'], ['view', 'logs']],
    'write' => [['write'], ['view', 'operate', 'change', 'delete']],
    'terminal' => [['terminal'], ['view', 'terminal']],
    'deploy' => [['deploy'], ['view', 'deploy']],
    'all but applications' => [['logs', 'write', 'terminal'], ['view', 'logs', 'operate', 'change', 'delete', 'terminal']],
]);

it('does not let a grant open what the namespace keeps closed', function () {
    $other = Team::factory()->create();
    AccessWorld::namespace($this->cluster, 'shop')->grants()->create(['team_id' => $other->id, 'abilities' => ['logs', 'write', 'terminal']]);
    expect(abilities(AccessWorld::user($other), $other, AccessWorld::object($this->cluster)))->toBe(['view', 'logs']);
});

it('limits a token to what it was made for', function (array $levels, array $expected) {
    $owner = AccessWorld::user($this->team);
    AccessWorld::open($this->cluster);
    $token = $owner->tokens()->create(['name' => 't', 'token' => hash('sha256', 'x'), 'abilities' => $levels, 'team_id' => $this->team->id, 'scopes' => [['scope' => 'team', 'uuid' => null, 'levels' => $levels]]]);
    $owner->withAccessToken($token->fresh());
    $this->actingAs($owner);
    expect(abilities($owner, $this->team, AccessWorld::object($this->cluster)))->toBe($expected);
})->with([
    'read' => [['read'], ['view', 'logs']],
    'deploy' => [['deploy'], ['view', 'logs', 'operate', 'deploy']],
]);

it('asks for two-factor authentication before a terminal when the team wants it', function () {
    $owner = AccessWorld::user($this->team);
    AccessWorld::open($this->cluster);
    $this->team->forceFill(['is_two_factor_required' => true])->save();
    $object = AccessWorld::object($this->cluster);
    expect($this->access->allows($owner, $this->team->id, $object, Ability::Terminal))->toBeFalse();
    $owner->forceFill(['two_factor_confirmed_at' => now()])->save();
    expect($this->access->allows($owner, $this->team->id, $object, Ability::Terminal))->toBeTrue();
});

it('forgets its settings with the cluster and its grants with the team', function () {
    $other = Team::factory()->create();
    $namespace = AccessWorld::open($this->cluster);
    $namespace->grants()->create(['team_id' => $other->id, 'abilities' => ['logs']]);
    $other->delete();
    expect($namespace->grants()->count())->toBe(0);
    $this->cluster->delete();
    expect(KubernetesNamespace::count())->toBe(0);
});

it('gives nothing in a namespace that came after the one an admin decided about', function (string $case) {
    $guest = Team::factory()->create();
    AccessWorld::open($this->cluster)->grants()->create(['team_id' => $guest->id, 'abilities' => ['logs', 'write', 'terminal']]);
    $pod = AccessWorld::object($this->cluster);
    $user = AccessWorld::user($guest);
    expect(abilities($user, $guest, $pod))->not->toBe([]);
    $seen = $this->cluster->objects()->where('kind', 'Namespace');
    match ($case) {
        'another uid' => $seen->update(['uid' => 'later']),
        'both for a moment' => AccessWorld::object($this->cluster, null, ['kind' => 'Namespace', 'plural' => 'namespaces', 'name' => 'shop']),
        'gone' => $seen->update(['deleted_at' => now()]),
        'never seen' => $this->cluster->namespaces()->update(['uid' => null]),
    };
    $access = app(KubernetesAccess::class);
    expect(abilities($user, $guest, $pod))->toBe([])
        ->and($access->clusters($guest->id)->count())->toBe(0)
        ->and($access->sees($user, $guest->id, $this->cluster))->toBeFalse()
        ->and(abilities(AccessWorld::user($this->team), $this->team, $pod))->toBe(['view', 'logs']);
})->with(['another uid', 'both for a moment', 'gone', 'never seen']);

it('forgets what was decided about the earlier namespace when an admin decides again', function () {
    AccessWorld::open($this->cluster)->grants()->create(['team_id' => Team::factory()->create()->id, 'abilities' => ['write']]);
    $this->cluster->objects()->where('kind', 'Namespace')->update(['uid' => 'later']);
    ChangeNamespaceAccess::set($this->cluster, 'shop', 'terminal', true);
    expect($this->cluster->namespaces()->sole())->uid->toBe('later')->is_writable->toBeFalse()->is_terminal_enabled->toBeTrue()
        ->and($this->cluster->namespaces()->sole()->grants()->count())->toBe(0);
});
