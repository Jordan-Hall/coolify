@props(['section', 'parameters', 'workload'])

@php
    $canAccessTerminal = auth()->user()?->can('canAccessTerminal') ?? false;
    $isOurs = ! $workload->isAdopted();
    $menuGroups = [
        'Settings' => [
            ['key' => 'general', 'label' => 'General', 'icon' => 'settings'],
            ['key' => 'domains', 'label' => 'Domains', 'icon' => 'globe', 'visible' => $isOurs],
            ['key' => 'ports', 'label' => 'Published Ports', 'icon' => 'network', 'visible' => $isOurs],
            ['key' => 'environment-variables', 'label' => 'Environment Variables', 'icon' => 'variables'],
            ['key' => 'storage', 'label' => 'Persistent Storage', 'icon' => 'storages', 'visible' => $isOurs],
            ['key' => 'advanced', 'label' => 'Advanced', 'icon' => 'grid'],
            ['key' => 'healthcheck', 'label' => 'Healthcheck', 'icon' => 'feedback', 'visible' => $isOurs],
            ['key' => 'expert', 'label' => 'Expert', 'icon' => 'shield-alert', 'visible' => $isOurs],
        ],
        'Observe & troubleshoot' => [
            ['key' => 'logs', 'label' => 'Runtime Logs', 'icon' => 'unordered-list'],
            ['key' => 'deployments', 'label' => 'Deployment Logs', 'icon' => 'time-back'],
            ['key' => 'terminal', 'label' => 'Terminal', 'icon' => 'browser-terminal', 'visible' => $canAccessTerminal],
            ['key' => 'files', 'label' => 'Files', 'icon' => 'folder', 'visible' => $canAccessTerminal],
        ],
        'Deploy' => [
            ['key' => 'scaling', 'label' => 'Scaling', 'icon' => 'graph'],
            ['key' => 'servers', 'label' => 'Servers', 'icon' => 'servers'],
            ['key' => 'previews', 'label' => 'Previews', 'icon' => 'git-pull-request', 'visible' => $workload->canHavePreviews()],
        ],
        'Automation' => [
            ['key' => 'scheduled-tasks', 'label' => 'Scheduled Tasks', 'icon' => 'calendar'],
            ['key' => 'webhooks', 'label' => 'Webhooks', 'icon' => 'webhook'],
        ],
        'Operations' => [
            ['key' => 'maintenance', 'label' => 'Maintenance Mode', 'icon' => 'bandage', 'visible' => $isOurs],
            ['key' => 'resource-limits', 'label' => 'Resource Limits', 'icon' => 'cpu'],
            ['key' => 'resource-operations', 'label' => 'Resource Operations', 'icon' => 'server-update'],
            ['key' => 'tags', 'label' => 'Tags', 'icon' => 'tags'],
        ],
        'Danger Zone' => [
            ['key' => 'danger', 'label' => 'Danger Zone', 'icon' => 'danger'],
        ],
    ];
@endphp

@php
    $groups = collect($menuGroups)->map(fn (array $items) => collect($items)
        ->filter(fn (array $item): bool => $item['visible'] ?? true)
        ->map(fn (array $item): array => [...$item, 'route' => 'project.kubernetes-application.'.($item['key'] === 'general' ? 'show' : $item['key'])])->values());
@endphp
<x-main-nav-menu :depth="0" back-label="Dashboard" back-title="Back to the main menu" :name="$workload->name">
    <nav aria-label="Application sections" class="grid grid-cols-1 gap-0.5">
        <div hidden data-settings-search-items="{{ json_encode(settingsSearchItems($groups, $parameters, [])) }}"></div>
        @foreach ($groups as $items)
            @unless ($loop->first)
                <div class="my-2 border-t border-neutral-200 dark:border-white/[0.06]" aria-hidden="true"></div>
            @endunless
            @foreach ($items as $item)
                <a @class(['menu-item', 'menu-item-active' => $item['key'] === $section]) @if ($item['key'] === $section) aria-current="page" @endif
                    {{ wireNavigate() }} href="{{ route($item['route'], $parameters) }}">
                    <x-reicon :name="$item['icon']" class="menu-item-icon" />
                    <span class="menu-item-label">{{ $item['label'] }}</span>
                </a>
            @endforeach
        @endforeach
    </nav>
</x-main-nav-menu>
