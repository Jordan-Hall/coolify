<?php

use App\Models\InstanceSettings;
use App\Models\User;
use App\Support\RootSetupWindow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('app.maintenance.store', 'array');

    InstanceSettings::query()->forceCreate([
        'id' => 0,
        'is_registration_enabled' => true,
    ]);
});

function registerRootAccount(): TestResponse
{
    return test()->post('/register', [
        'name' => 'Root User',
        'email' => 'root@example.com',
        'password' => 'Password1!@',
        'password_confirmation' => 'Password1!@',
    ]);
}

it('blocks the root registration when the setup window was never opened', function () {
    registerRootAccount()->assertSessionHasErrors('email');

    expect(User::count())->toBe(0);
});

it('blocks the root registration after the setup window ends', function () {
    RootSetupWindow::openIfNoUserExists();
    $this->travel(RootSetupWindow::MINUTES * 60 + 1)->seconds();

    registerRootAccount()->assertSessionHasErrors('email');

    expect(User::count())->toBe(0);
});

it('creates the root user during the setup window', function () {
    RootSetupWindow::openIfNoUserExists();
    $this->travel(RootSetupWindow::MINUTES - 1)->minutes();

    registerRootAccount()->assertSessionHasNoErrors();

    expect(User::find(0)?->email)->toBe('root@example.com');
});

it('shows how to open the setup window again when it is closed', function () {
    RootSetupWindow::openIfNoUserExists();
    $this->travel(RootSetupWindow::MINUTES * 60 + 1)->seconds();

    $this->get('/register')
        ->assertOk()
        ->assertSee('docker restart coolify')
        ->assertDontSee('Create account');
});

it('names the Kubernetes command when Coolify runs on Kubernetes', function (bool $opened) {
    config(['constants.kubernetes.enabled' => true, 'constants.kubernetes.namespace' => 'coolify-system', 'constants.kubernetes.release' => 'main']);
    if ($opened) {
        RootSetupWindow::openIfNoUserExists();
        $this->travel(RootSetupWindow::MINUTES + 1)->minutes();
    }
    $command = 'kubectl -n coolify-system rollout restart deployment -l app.kubernetes.io/instance=main,app.kubernetes.io/component=worker';

    $this->get('/register')->assertSee($command)->assertDontSee('docker restart');
    $message = collect(registerRootAccount()->getSession()->get('errors')->get('email'))->implode(' ');
    expect($message)->not->toContain('docker')->and(str_contains($message, $command))->toBe($opened);
})->with(['closed' => true, 'not started' => false]);

it('does not open the setup window when a user exists', function () {
    User::factory()->create(['id' => 0]);

    RootSetupWindow::openIfNoUserExists();

    expect(RootSetupWindow::isOpen())->toBeFalse();
});
