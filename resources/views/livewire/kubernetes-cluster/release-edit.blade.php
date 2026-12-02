<div class="w-full" @if ($operation) wire:poll.3s="poll" @endif>
    <x-slot:title>Values of {{ str($object->name)->limit(24) }} | Coolify</x-slot>
    <header class="mb-5">
        <x-back-link :href="route('kubernetes-cluster.edit', ['cluster_uuid' => $cluster->uuid, 'object_uid' => $object->uid])">{{ $object->name }}</x-back-link>
        <div class="flex flex-wrap items-center gap-2">
            <h1 class="text-[24px]! leading-7! font-semibold! tracking-tight!">{{ $release['name'] ?? $object->name }}</h1>
            @if ($revision > 0)
                <x-status-badge :status="$release['chart']" type="neutral" />
                <x-status-badge :status="ucfirst($release['status']).', revision '.$revision" :type="$release['status'] === 'deployed' ? 'success' : 'warning'" />
                <x-forms.button type="button" class="ml-auto" wire:click="reload" wire:confirm="Forget what you changed here and show the values as they are now?">Reload</x-forms.button>
                <x-forms.button type="button" isHighlighted wire:click="open('review')">Review changes</x-forms.button>
            @endif
        </div>
    </header>
    <div class="application-settings-form flex flex-col gap-6">
        @if ($operation)
            <x-callout type="info" title="Helm is at work">It waits until the pods are ready. You can leave this page.</x-callout>
        @endif
        @if ($problem)
            <x-callout type="warning" title="This cannot be done">{{ $problem }}</x-callout>
        @endif
        @if ($revision > 0)
            <nav class="flex flex-wrap gap-1 border-b border-neutral-200 dark:border-white/[0.08]" aria-label="Edit">
                @foreach (['values' => 'Values', 'defaults' => 'Defaults of the chart', 'chart' => 'Chart', 'review' => 'Review'] as $name => $label)
                    <button type="button" wire:click="open('{{ $name }}')" @if ($tab === $name) aria-current="page" @endif
                        @class(['px-3 py-2 text-[13px]', 'border-b-2 border-coollabs font-medium text-black dark:border-warning dark:text-fg' => $tab === $name, 'text-neutral-500 dark:text-fg-dim' => $tab !== $name])>{{ $label }}</button>
                @endforeach
            </nav>
            @if ($tab === 'values')
                <x-application.settings-section title="Values" helper="What is given to the chart. Everything that is not here has its default.">
                    <textarea class="input min-h-96 w-full font-mono text-[12px]" rows="28" wire:model="values" spellcheck="false" aria-label="Values"></textarea>
                </x-application.settings-section>
            @elseif ($tab === 'defaults')
                <x-application.settings-section title="Defaults of the chart">
                    <pre class="overflow-auto text-[12px]">{{ $defaults === '' ? 'None.' : $defaults }}</pre>
                </x-application.settings-section>
            @elseif ($tab === 'chart')
                <x-application.settings-section title="Package of the chart" helper="Helm keeps most charts in the cluster. One that consists of several charts needs its package again, of the same version.">
                    @if ($package)
                        <x-callout type="success" title="Coolify has the package">It uses it for this change. SHA-256 {{ substr($package, 0, 12) }}</x-callout>
                    @elseif (! $release['complete'])
                        <x-callout type="warning" title="Helm needs the package">The cluster does not hold all of {{ $release['chart'] }}.</x-callout>
                    @endif
                    <form class="grid gap-4 sm:grid-cols-2" wire:submit="fetch">
                        <label class="flex flex-col gap-1 text-[13px] sm:col-span-2"><span class="font-medium text-black dark:text-fg">Repository or registry</span>
                            <input class="input" type="text" wire:model="source" required placeholder="https://charts.example.com or oci://registry.example.com/charts"></label>
                        <label class="flex flex-col gap-1 text-[13px]"><span class="font-medium text-black dark:text-fg">User</span>
                            <input class="input" type="text" wire:model="username" autocomplete="off"></label>
                        <label class="flex flex-col gap-1 text-[13px]"><span class="font-medium text-black dark:text-fg">Password</span>
                            <input class="input" type="password" wire:model="password" autocomplete="new-password"></label>
                        <div><x-forms.button type="submit">Get the package</x-forms.button></div>
                    </form>
                    <label class="flex flex-col gap-1 text-[13px]"><span class="font-medium text-black dark:text-fg">Or upload it</span>
                        <input class="input" type="file" accept=".tgz,.tar.gz,application/gzip" wire:model="upload"></label>
                    @error('upload')
                        <p class="text-[13px] text-red-600 dark:text-error">{{ $message }}</p>
                    @enderror
                </x-application.settings-section>
            @elseif ($review)
                <x-application.settings-section :title="$undo ? 'Undo' : 'Review changes'" helper="Helm and server dry-run passed">
                    @forelse ($review->changes as $object_change)
                        <div wire:key="change-{{ $loop->index }}">
                            <p class="text-[13px] font-medium text-black dark:text-fg">{{ $object_change->label }} @if ($object_change->does !== 'values') <span class="font-normal text-neutral-500 dark:text-fg-dim">{{ $object_change->does }}</span> @endif</p>
                            @foreach ($object_change->changes as $change)
                                <p class="text-[12px] text-neutral-500 dark:text-fg-dim">{{ $change->name() }}</p>
                                <pre class="overflow-auto rounded border border-neutral-200 p-3 text-[12px] dark:border-white/[0.08]">@foreach ($change->lines() as [$sign, $line])
<span @class(['block', 'text-red-600 dark:text-error' => $sign === '-', 'text-green-700 dark:text-success' => $sign === '+'])>{{ $sign }} {{ $line }}</span>@endforeach</pre>
                            @endforeach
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
                <x-application.settings-section title="Edits" flush helper="An undo goes back to the revision before the edit, while nothing changed the release since.">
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
