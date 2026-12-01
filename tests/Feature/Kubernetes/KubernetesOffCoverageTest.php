<?php

use App\Models\InstanceSettings;
use App\Models\KubernetesCluster;
use App\Models\Team;
use App\Models\User;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

it('closes every Kubernetes page and API while Kubernetes is off', function () {
    InstanceSettings::forceCreate(['id' => 0, 'is_kubernetes_enabled' => true, 'is_api_enabled' => true]);
    config(['constants.kubernetes.enabled' => false, 'api.rate_limit' => 10000, 'api.failed_request_rate_limit' => 10000]);
    $team = Team::factory()->create();
    $user = User::factory()->create();
    $team->members()->attach($user, ['role' => 'owner']);
    $this->actingAs($user);
    session(['currentTeam' => $team]);
    $cluster = KubernetesCluster::factory()->for($team)->create();
    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $route): bool => preg_match('/kubernetes/i', $route->uri().' '.$route->getName().' '.$route->getActionName()) === 1);
    expect($routes->count())->toBeGreaterThan(3);
    instanceSettings()->update(['is_kubernetes_enabled' => false]);

    $open = $routes->flatMap(fn (RoutingRoute $route) => collect($route->methods())->reject(fn ($method) => $method === 'HEAD')->map(fn (string $method): string => $method.' '
        .preg_replace('/\{[^}]+\}/', 'x', str_replace('{cluster_uuid}', $cluster->uuid, $route->uri()))))
        ->reject(fn (string $call): bool => $this->call(...explode(' ', $call))->status() === 404)->values()->all();
    expect($open)->toBe([]);
});

it('runs no Kubernetes job while Kubernetes is off', function () {
    InstanceSettings::forceCreate(['id' => 0, 'is_kubernetes_enabled' => false]);
    config(['constants.kubernetes.enabled' => false]);
    $events = collect(app(Schedule::class)->events())->filter(fn (Event $event): bool => str_contains(strtolower((string) ($event->description ?: $event->command)), 'kubernetes'));
    expect($events->count())->toBeGreaterThan(1)->and($events->filter(fn (Event $event): bool => $event->filtersPass(app()))->pluck('description')->all())->toBe([]);
});
