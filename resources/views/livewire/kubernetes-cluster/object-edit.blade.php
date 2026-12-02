<div class="w-full">
    <x-slot:title>Edit {{ str($object->name)->limit(24) }} | {{ $object->kind }} | Coolify</x-slot>
    <header class="mb-5">
        <x-back-link :href="$object->link($cluster)">{{ $object->name }}</x-back-link>
        <div class="flex flex-wrap items-center gap-2">
            <h1 class="text-[24px]! leading-7! font-semibold! tracking-tight!">{{ $target?->object->name ?? $object->name }}</h1>
            <x-status-badge :status="($target?->object ?? $object)->statusLabel()" :type="($target?->object ?? $object)->health->badge()" />
            <span class="ml-auto"></span>
            @if ($canAdopt)
                <a class="button" href="{{ route('kubernetes-cluster.adopt', ['cluster_uuid' => $cluster->uuid, 'object_uid' => $target->object->uid]) }}" {{ wireNavigate() }}>Adopt</a>
            @endif
            @if ($version !== '')
                <x-forms.button type="button" wire:click="reload" wire:confirm="Forget what you changed here and show the object as it is now?">Reload</x-forms.button>
                <x-forms.button type="button" isHighlighted wire:click="open('review')">Review changes</x-forms.button>
            @endif
        </div>
    </header>
    <div class="application-settings-form flex flex-col gap-6">
        @if ($target)
            <x-callout :type="$target->route->isTemporary() ? 'warning' : 'info'" :title="$target->object->kind.' '.$target->object->name">{{ $target->note() }}
                @if ($target->route === App\Services\Kubernetes\Edit\EditRoute::Helm && $cluster->team_id === currentTeam()->id)
                    <div class="mt-3"><a class="button" href="{{ route('kubernetes-cluster.values', ['cluster_uuid' => $cluster->uuid, 'object_uid' => $object->uid]) }}" {{ wireNavigate() }}>Edit values</a></div>
                @elseif ($target->route === App\Services\Kubernetes\Edit\EditRoute::Git && $cluster->team_id === currentTeam()->id)
                    <div class="mt-3"><a class="button" href="{{ route('kubernetes-cluster.git', ['cluster_uuid' => $cluster->uuid, 'object_uid' => $object->uid]) }}" {{ wireNavigate() }}>Edit in Git</a></div>
                @endif
            </x-callout>
        @endif
        @if ($problem)
            <x-callout type="warning" title="This cannot be done">{{ $problem }}</x-callout>
        @endif
        @if ($version !== '')
            <nav class="flex flex-wrap gap-1 border-b border-neutral-200 dark:border-white/[0.08]" aria-label="Edit">
                @foreach (['form' => 'Form', 'yaml' => 'Expert YAML', 'events' => 'Events', 'review' => 'Review'] as $name => $label)
                    <button type="button" wire:click="open('{{ $name }}')" @if ($tab === $name) aria-current="page" @endif
                        @class(['px-3 py-2 text-[13px]', 'border-b-2 border-coollabs font-medium text-black dark:border-warning dark:text-fg' => $tab === $name, 'text-neutral-500 dark:text-fg-dim' => $tab !== $name])>{{ $label }}</button>
                @endforeach
            </nav>
            @if ($tab === 'form')
                @forelse (collect($fields)->groupBy('group', true) as $group => $items)
                    <x-application.settings-section :title="$group === '' ? 'General' : $group">
                        <div class="grid gap-4 sm:grid-cols-2">
                            @foreach ($items as $id => $field)
                                @if ($field->type === 'toggle')
                                    <x-forms.checkbox wire:key="{{ $id }}" id="form.{{ $id }}" :label="$field->label" :helper="$field->help" />
                                @else
                                    <label wire:key="{{ $id }}" @class(['flex flex-col gap-1 text-[13px]', 'sm:col-span-2' => $field->type === 'area'])>
                                        <span class="font-medium text-black dark:text-fg">{{ $field->label }}</span>
                                        @if ($field->type === 'area')
                                            <textarea class="input font-mono" rows="{{ min(12, 1 + substr_count((string) $field->value, "\n")) }}" wire:model="form.{{ $id }}" spellcheck="false"></textarea>
                                        @elseif ($field->type === 'select')
                                            <select class="select" wire:model="form.{{ $id }}">
                                                <option value="">Not set</option>
                                                @foreach ($field->options as $option)
                                                    <option value="{{ $option }}">{{ $option }}</option>
                                                @endforeach
                                            </select>
                                        @else
                                            <input class="input" type="{{ ['number' => 'number', 'decimal' => 'number', 'secret' => 'password'][$field->type] ?? 'text' }}" @if ($field->type === 'decimal') step="any" @endif
                                                wire:model="form.{{ $id }}" autocomplete="{{ $field->type === 'secret' ? 'new-password' : 'off' }}">
                                        @endif
                                        @if ($field->help)
                                            <span class="text-neutral-500 dark:text-fg-dim">{{ $field->help }}</span>
                                        @endif
                                    </label>
                                @endif
                            @endforeach
                        </div>
                    </x-application.settings-section>
                @empty
                    <x-empty size="sm" title="No form for this kind" description="Use the YAML." />
                @endforelse
            @elseif ($tab === 'yaml')
                <x-application.settings-section title="Expert YAML" helper="Coolify checks the whole object with the cluster before anything changes.">
                    <textarea class="input min-h-96 w-full font-mono text-[12px]" rows="28" wire:model="yaml" spellcheck="false" aria-label="YAML"></textarea>
                </x-application.settings-section>
            @elseif ($tab === 'events')
                <x-application.settings-section title="Events" flush helper="The cluster keeps events for about an hour.">
                    @forelse ($events as $event)
                        <div class="flex gap-3 border-b border-neutral-200 px-4 py-2 text-[13px] last:border-0 dark:border-white/[0.08]" wire:key="event-{{ $event->id }}">
                            <span class="w-28 shrink-0 text-neutral-500 dark:text-fg-dim">{{ $event->last_at?->diffForHumans(short: true) }}</span>
                            <span class="w-40 shrink-0 truncate font-medium text-black dark:text-fg">{{ $event->reason }}</span>
                            <span class="min-w-0 flex-1 break-words">{{ $event->message }}</span>
                        </div>
                    @empty
                        <p class="px-4 py-3 text-[13px] text-neutral-500 dark:text-fg-dim">No events.</p>
                    @endforelse
                </x-application.settings-section>
            @elseif ($review)
                <x-application.settings-section :title="$undo ? 'Undo' : 'Review changes'" helper="Server dry-run passed">
                    @forelse ($review->changes as $change)
                        <div wire:key="change-{{ $loop->index }}">
                            <p class="text-[12px] text-neutral-500 dark:text-fg-dim">{{ $change->name() }}</p>
                            <pre class="overflow-auto rounded border border-neutral-200 p-3 text-[12px] dark:border-white/[0.08]">@foreach ($change->lines() as [$sign, $line])
<span @class(['block', 'text-red-600 dark:text-error' => $sign === '-', 'text-green-700 dark:text-success' => $sign === '+'])>{{ $sign }} {{ $line }}</span>@endforeach</pre>
                        </div>
                    @empty
                        <p class="text-[13px]">Nothing is different.</p>
                    @endforelse
                    @if ($review->changes !== [])
                        @if ($review->warnings === [])
                            <x-callout type="success" title="Ready">{{ $review->summary }}</x-callout>
                        @else
                            <x-callout type="warning" title="Before you apply this">
                                <ul class="list-disc pl-5">
                                    @foreach ($review->warnings as $warning)
                                        <li>{{ $warning }}</li>
                                    @endforeach
                                </ul>
                                <label class="mt-3 flex items-center gap-2" wire:key="consent-{{ $review->consent() }}">
                                    <input type="checkbox" value="{{ $review->consent() }}" x-on:change="$wire.set('consent', $event.target.checked ? $event.target.value : '')" @checked(hash_equals($review->consent(), $consent))>
                                    I understand this
                                </label>
                            </x-callout>
                        @endif
                        <div>
                            <x-forms.button type="button" isHighlighted wire:click="{{ $undo ? 'applyUndo' : 'apply' }}" :disabled="! hash_equals($review->consent(), $consent)">{{ $undo ? 'Undo safely' : 'Apply safely' }}</x-forms.button>
                        </div>
                    @endif
                </x-application.settings-section>
            @endif
            @if ($revisions->isNotEmpty())
                <x-application.settings-section title="Edits" flush helper="An undo takes back only what that edit changed.">
                    @foreach ($revisions as $revision)
                        <div class="flex flex-wrap items-center gap-2 border-b border-neutral-200 px-4 py-2 text-[13px] last:border-0 dark:border-white/[0.08]" wire:key="revision-{{ $revision->uuid }}">
                            <x-status-badge :status="$revision->undone_at ? 'Undone' : ucfirst($revision->operation->status)" :type="$revision->undone_at ? 'neutral' : App\Models\KubernetesOperation::BADGES[$revision->operation->status]" />
                            <span class="min-w-0 flex-1 truncate">{{ implode(', ', $revision->paths) }}</span>
                            <span class="text-neutral-500 dark:text-fg-dim">{{ $revision->operation->team_id === currentTeam()->id ? $revision->operation->user?->name : null }} {{ $revision->created_at->diffForHumans() }}</span>
                            @if ($revision->canUndo())
                                <x-forms.button type="button" wire:click="reviewUndo('{{ $revision->uuid }}')">Undo</x-forms.button>
                            @endif
                        </div>
                    @endforeach
                </x-application.settings-section>
            @endif
        @endif
    </div>
</div>
