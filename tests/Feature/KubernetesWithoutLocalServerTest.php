<?php

use App\Livewire\Boarding\Index as Boarding;
use App\Livewire\Settings\Index as Settings;
use App\Livewire\Settings\Updates;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\Server;
use App\Models\StandaloneDocker;
use App\Models\Team;
use App\Models\User;
use Database\Seeders\ProductionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Once;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['constants.kubernetes.enabled' => true, 'constants.coolify.self_hosted' => true]);
    Once::flush();
    Http::fake();
    Process::fake();
    Queue::fake();
    Storage::fake('ssh-keys');
    Storage::fake('ssh-mux');
});

function signInAsRootAdmin(): void
{
    InstanceSettings::forceCreate(['id' => 0]);
    $team = Team::find(0) ?? Team::forceCreate(['id' => 0, 'name' => 'Root Team', 'personal_team' => true, 'show_boarding' => true]);
    $user = User::factory()->create();
    $user->teams()->syncWithoutDetaching([$team->id => ['role' => 'owner']]);
    test()->actingAs($user);
    session(['currentTeam' => $team]);
}

it('has a local server only where Docker runs Coolify', function (bool $kubernetes, bool $selfHosted, bool $expected) {
    config(['constants.kubernetes.enabled' => $kubernetes, 'constants.coolify.self_hosted' => $selfHosted]);

    expect(hasLocalServer())->toBe($expected);
})->with([[false, true, true], [true, true, false], [false, false, false], [true, false, false]]);

it('seeds an instance without a localhost server', function () {
    $this->seed(ProductionSeeder::class);
    $this->seed(ProductionSeeder::class);

    expect(Server::count())->toBe(0)
        ->and(StandaloneDocker::count())->toBe(0)
        ->and(PrivateKey::count())->toBe(0)
        ->and(Team::find(0))->not->toBeNull()
        ->and(InstanceSettings::find(0)->flux_internal_token)->not->toBeEmpty();
    Queue::assertNothingPushed();
});

it('keeps the Flux secrets when it seeds again', function () {
    $this->seed(ProductionSeeder::class);
    $token = InstanceSettings::find(0)->flux_internal_token;
    $this->seed(ProductionSeeder::class);

    expect(InstanceSettings::find(0)->flux_internal_token)->toBe($token);
});

it('opens the settings without a localhost server', function (string $component) {
    signInAsRootAdmin();

    Livewire::test($component)->assertOk()->assertSet('server', null);
})->with(['settings' => [Settings::class], 'updates' => [Updates::class]]);

it('saves the settings without a localhost server', function () {
    signInAsRootAdmin();

    Livewire::test(Settings::class)->set('instance_name', 'On Kubernetes')->call('submit')->assertHasNoErrors()->assertNotDispatched('error');
    Livewire::test(Updates::class)->set('update_check_frequency', '0 * * * *')->call('submit')->assertHasNoErrors()->assertNotDispatched('error');

    expect(InstanceSettings::find(0)->instance_name)->toBe('On Kubernetes');
    Process::assertNothingRan();
});

it('does not offer this machine during onboarding', function () {
    signInAsRootAdmin();

    Livewire::test(Boarding::class)
        ->call('explanation')
        ->assertSet('selectedServerType', 'remote')
        ->set('currentState', 'select-server-type')
        ->assertDontSee('This machine')
        ->assertSee('IP address or domain');
});

it('offers this machine during onboarding on Docker', function () {
    config(['constants.kubernetes.enabled' => false]);
    signInAsRootAdmin();

    Livewire::test(Boarding::class)->call('explanation')->assertSet('currentState', 'select-server-type')->assertSee('This machine');
});
