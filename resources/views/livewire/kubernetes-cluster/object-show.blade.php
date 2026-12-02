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
            <x-back-link :href="$cluster->link(currentTeam()->id)">{{ $cluster->name }}</x-back-link>
        @endif
        <div class="flex flex-wrap items-center gap-2">
            <h1 class="text-[24px]! leading-7! font-semibold! tracking-tight!">{{ $object->name }}</h1>
            @if ($object->trashed())
                <x-status-badge status="Gone" type="neutral" />
            @else
                <x-status-badge :status="$stale ? $object->statusLabel().' (last seen)' : $object->statusLabel()" :type="$stale ? 'neutral' : $object->health->badge()" />
            @endif
            <x-status-badge :status="$object->ownership->label()" :type="$object->ownership->badge()" />
            <span class="ml-auto"></span>
            @if ($canEdit)
                <a class="button" href="{{ route('kubernetes-cluster.edit', ['cluster_uuid' => $cluster->uuid, 'object_uid' => $object->uid]) }}" {{ wireNavigate() }}>Edit</a>
            @endif
            @if ($canAdopt)
                <a class="button" href="{{ route('kubernetes-cluster.adopt', ['cluster_uuid' => $cluster->uuid, 'object_uid' => $object->uid]) }}" {{ wireNavigate() }}>Adopt</a>
            @endif
            @if ($canOpenTerminal)
                <a class="button" href="{{ route('kubernetes-cluster.terminal', ['cluster_uuid' => $cluster->uuid, 'object_uid' => $object->uid]) }}" {{ wireNavigate() }}>Terminal</a>
                <a class="button" href="{{ route('kubernetes-cluster.files', ['cluster_uuid' => $cluster->uuid, 'object_uid' => $object->uid]) }}" {{ wireNavigate() }}>Files</a>
            @endif
            @if ($canReadLogs)
                <a class="button" href="{{ route('kubernetes-cluster.logs', ['cluster_uuid' => $cluster->uuid, 'object_uid' => $object->uid]) }}" {{ wireNavigate() }}>Logs</a>
            @endif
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
        @if ($actions !== [])
            <x-application.settings-section title="Actions">
                @if ($object->ownership === App\Services\Kubernetes\Ownership::Delegated)
                    <x-callout type="warning" title="Temporary change">{{ $object->ownerLabel() }} can undo what you change here. A lasting change is made there.</x-callout>
                @endif
                <div class="flex flex-wrap items-center gap-2">
                    @foreach (['restart' => 'Restart', 'pause' => 'Pause', 'resume' => 'Resume', 'evict' => 'Evict', 'cordon' => 'Take no new pods', 'uncordon' => 'Take new pods', 'drain' => 'Drain'] as $type => $label)
                        @if (in_array($type, $actions, true)
                            && ! ($type === 'cordon' && ($status['cordoned'] ?? false)) && ! ($type === 'uncordon' && ! ($status['cordoned'] ?? false)))
                            <x-forms.button type="button" wire:click="act('{{ $type }}')"
                                :wire:confirm="match ($type) { 'drain' => 'Move every pod from this server? Data that is kept only in a pod is lost.', 'evict' => 'Stop this pod? Its owner starts another one.', 'restart' => null, default => null }">{{ $label }}</x-forms.button>
                        @endif
                    @endforeach
                    @if (in_array('scale', $actions, true))
                        <form class="flex items-center gap-2" x-data="{ replicas: {{ (int) ($status['wanted'] ?? 1) }} }" x-on:submit.prevent="$wire.act('scale', { replicas })">
                            <input class="input w-24" type="number" min="0" max="{{ App\Actions\Kubernetes\ActOnObject::MOST_REPLICAS }}" x-model.number="replicas" aria-label="Replicas">
                            <x-forms.button type="submit">Scale</x-forms.button>
                        </form>
                    @endif
                    @if (in_array('delete', $actions, true))
                        <x-modal-confirmation title="Delete {{ $object->kind }}?" isErrorButton buttonTitle="Delete" submitAction="deleteObject"
                            :checkboxes="$children->isNotEmpty() ? [['id' => 'orphan', 'label' => 'Keep what it owns', 'default_warning' => 'What it owns is also deleted.']] : []"
                            :actions="['This is deleted from the cluster.']" confirmationText="{{ $object->name }}"
                            confirmationLabel="Please confirm by entering the name below" shortConfirmationLabel="Name" />
                    @endif
                </div>
            </x-application.settings-section>
        @endif
        @if ($operations->isNotEmpty())
            <x-application.settings-section title="Recent actions" flush>
                <div class="divide-y divide-neutral-200 dark:divide-white/[0.08]">
                    @foreach ($operations as $operation)
                        <div class="flex flex-wrap items-center gap-3 px-4 py-2 text-[13px]" wire:key="operation-{{ $operation->uuid }}">
                            <x-status-badge :status="ucfirst($operation->status)" :type="App\Models\KubernetesOperation::BADGES[$operation->status]" />
                            <span class="font-medium text-black dark:text-fg">{{ ucfirst($operation->action) }}</span>
                            <span class="min-w-0 flex-1 break-words">{{ $operation->message }}</span>
                            <span class="text-[12px] text-neutral-500 dark:text-fg-dim">{{ $operation->user?->name }} {{ $operation->created_at->diffForHumans() }}</span>
                            @if ($operation->isRunning() && in_array($operation->action, $actions, true))
                                <x-forms.button type="button" wire:click="cancel('{{ $operation->uuid }}')">Stop draining</x-forms.button>
                            @endif
                        </div>
                    @endforeach
                </div>
            </x-application.settings-section>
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
        @if (! $object->trashed() && (in_array('label', $actions, true) || ($object->labels ?? []) !== []))
            <x-application.settings-section title="Labels">
                <div class="flex flex-wrap gap-2 text-[12px]">
                    @foreach ($object->labels ?? [] as $key => $value)
                        <span class="inline-flex items-center gap-1 rounded border border-neutral-200 px-2 py-0.5 dark:border-white/[0.08]" wire:key="label-{{ $key }}">{{ $key }}{{ $value === '' ? '' : "=$value" }}
                            @if (in_array('label', $actions, true))
                                <button type="button" aria-label="Remove {{ $key }}" wire:click="act('label', { key: {{ Js::from($key) }}, value: null })">&times;</button>
                            @endif
                        </span>
                    @endforeach
                </div>
                @if (in_array('label', $actions, true))
                    <form class="flex flex-wrap items-end gap-2" wire:submit="setLabel">
                        <x-forms.input id="labelKey" label="Name" required />
                        <x-forms.input id="labelValue" label="Value" />
                        <x-forms.button type="submit">Set label</x-forms.button>
                    </form>
                @endif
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
