@php
    $status = $object->status;
    $text = fn (mixed $value): string => match (true) {
        is_bool($value) => $value ? 'Yes' : 'No',
        is_array($value) => collect($value)->map(fn ($item, $key) => is_int($key) ? $item : "$key: $item")->implode(', '),
        default => (string) $value,
    };
@endphp
<div class="w-full" wire:poll.10s.visible>
    <x-slot:title>{{ str($object->name)->limit(24) }} | {{ $object->kind }} | Coolify</x-slot>
    <header class="mb-5">
        @if ($object->kind === 'Pod')
            <x-back-link :href="route('kubernetes-cluster.pods', ['cluster_uuid' => $cluster->uuid])">All pods of {{ $cluster->name }}</x-back-link>
        @else
            <x-back-link :href="route('kubernetes-cluster.show', ['cluster_uuid' => $cluster->uuid])">{{ $cluster->name }}</x-back-link>
        @endif
        <div class="flex flex-wrap items-center gap-2">
            <h1 class="text-[24px]! leading-7! font-semibold! tracking-tight!">{{ $object->name }}</h1>
            @if ($object->trashed())
                <x-status-badge status="Gone" type="neutral" />
            @else
                <x-status-badge :status="$stale ? $object->statusLabel().' (last seen)' : $object->statusLabel()" :type="$stale ? 'neutral' : $object->health->badge()" />
            @endif
            <x-status-badge :status="$object->ownership->label()" :type="$object->ownership->badge()" />
        </div>
    </header>
    <div class="application-settings-form flex flex-col gap-6">
        @if ($object->trashed())
            <x-callout type="info" title="This is no longer in the cluster">It was last seen {{ $object->observed_at->diffForHumans() }}.</x-callout>
        @elseif ($stale)
            <x-callout type="warning" title="This can be out of date">{{ $stale }}</x-callout>
        @endif
        @if (filled($status['message'] ?? null) && in_array($object->health->badge(), ['error', 'warning'], true))
            <x-callout type="warning" :title="$object->statusLabel()">{{ $status['message'] }}</x-callout>
        @endif
        <x-application.settings-section title="Overview">
            <dl class="grid gap-4 text-[13px] sm:grid-cols-2 lg:grid-cols-4">
                @foreach (array_filter([
                    'Kind' => $object->kind, 'Namespace' => $object->namespace, 'Owner' => $object->ownerLabel(),
                    'Created' => $object->created_at?->diffForHumans(),
                ] + collect($status)->except(['containers', 'message', 'phase'])->mapWithKeys(fn ($value, $key) => [str($key)->headline()->replace('Ip', 'IP')->toString() => $text($value)])->all(), fn ($value) => filled($value)) as $label => $value)
                    <div class="min-w-0">
                        <dt class="text-neutral-500 dark:text-fg-dim">{{ $label }}</dt>
                        <dd class="truncate text-black dark:text-fg" title="{{ $value }}">{{ $value }}</dd>
                    </div>
                @endforeach
            </dl>
        </x-application.settings-section>
        @if (($status['containers'] ?? []) !== [])
            <x-application.settings-section title="Containers" flush>
                <div class="divide-y divide-neutral-200 dark:divide-white/[0.08]">
                    @foreach ($status['containers'] as $container)
                        <div class="flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-3 text-[13px]" wire:key="container-{{ $container['type'] }}-{{ $container['name'] }}">
                            <div class="min-w-0 flex-1">
                                <span class="font-medium text-black dark:text-fg">{{ $container['name'] }}</span>
                                @if ($container['type'] !== 'main')
                                    <span class="text-neutral-500 dark:text-fg-dim">{{ $container['type'] }}</span>
                                @endif
                                <div class="truncate text-[12px] text-neutral-500 dark:text-fg-dim" title="{{ $container['image'] ?? '' }}">{{ $container['image'] ?? '' }}</div>
                                @if (filled($container['message'] ?? null))
                                    <div class="text-[12px] text-neutral-500 dark:text-fg-dim">{{ $container['message'] }}</div>
                                @endif
                            </div>
                            @if (isset($container['requests']))
                                <span>Requests {{ $text($container['requests']) }}</span>
                            @endif
                            @if (isset($container['limits']))
                                <span>Limits {{ $text($container['limits']) }}</span>
                            @endif
                            <span>{{ $container['restarts'] }} {{ Str::plural('restart', $container['restarts']) }}@if (isset($container['last_reason'])), last: {{ $container['last_reason'] }}@endif</span>
                            <x-status-badge :status="$container['reason'] ?? ucfirst($container['state'])" :type="$container['ready'] ? 'success' : ($container['state'] === 'terminated' && ($container['exit_code'] ?? 0) === 0 ? 'neutral' : 'warning')" />
                        </div>
                    @endforeach
                </div>
            </x-application.settings-section>
        @endif
        @if ($owners !== [])
            <x-application.settings-section title="Owned by">
                <ul class="flex flex-col gap-1 text-[13px]">
                    @foreach ($owners as $owner)
                        <li>{{ $owner['kind'] }}
                            @if ($owner['object'])
                                <a class="font-medium text-black hover:underline dark:text-fg" href="{{ $owner['object']->link($cluster) }}" {{ wireNavigate() }}>{{ $owner['name'] }}</a>
                            @else
                                {{ $owner['name'] }} (not visible to Coolify)
                            @endif
                        </li>
                    @endforeach
                </ul>
            </x-application.settings-section>
        @endif
        @if ($children->isNotEmpty())
            <x-application.settings-section title="Owns" flush>
                <div class="divide-y divide-neutral-200 dark:divide-white/[0.08]">
                    @foreach ($children as $child)
                        <div class="flex items-center gap-3 px-4 py-2 text-[13px]" wire:key="child-{{ $child->uid }}">
                            <span class="w-40 shrink-0 text-neutral-500 dark:text-fg-dim">{{ $child->kind }}</span>
                            <a class="min-w-0 flex-1 truncate font-medium text-black hover:underline dark:text-fg" href="{{ $child->link($cluster) }}" {{ wireNavigate() }}>{{ $child->name }}</a>
                            <x-status-badge :status="$child->statusLabel()" :type="$stale ? 'neutral' : $child->health->badge()" />
                        </div>
                    @endforeach
                </div>
            </x-application.settings-section>
        @endif
        <x-application.settings-section title="Events" flush helper="The cluster keeps events for about an hour.">
            @forelse ($events as $event)
                <div class="flex flex-wrap items-baseline gap-3 border-t border-neutral-200 px-4 py-2 text-[13px] first:border-t-0 dark:border-white/[0.08]" wire:key="event-{{ $event->uid }}">
                    <x-status-badge :status="$event->reason ?? $event->type" :type="$event->type === 'Warning' ? 'warning' : 'neutral'" />
                    <span class="min-w-0 flex-1 break-words">{{ $event->message }}</span>
                    <span class="text-[12px] text-neutral-500 dark:text-fg-dim">@if ($event->count > 1){{ $event->count }} times, @endif{{ $event->last_at?->diffForHumans() }}</span>
                </div>
            @empty
                <p class="px-4 py-3 text-[13px] text-neutral-500 dark:text-fg-dim">No events.</p>
            @endforelse
        </x-application.settings-section>
    </div>
</div>
