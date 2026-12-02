<div class="w-full">
    <x-slot:title>Files of {{ str($object->name)->limit(24) }} | Coolify</x-slot>
    <header class="mb-5">
        <x-back-link :href="route('kubernetes-cluster.edit', ['cluster_uuid' => $cluster->uuid, 'object_uid' => $object->uid])">{{ $object->name }}</x-back-link>
        <div class="flex flex-wrap items-center gap-2">
            <h1 class="text-[24px]! leading-7! font-semibold! tracking-tight!">{{ $source['repository'] ?? $object->name }}</h1>
            @if ($source !== [])
                <x-status-badge :status="$source['controller'].' '.$source['name']" type="neutral" />
                <x-status-badge :status="$source['paused']" :type="$source['paused'] === 'Paused' ? 'warning' : 'success'" />
            @endif
            @if ($path !== '')
                <x-forms.button type="button" class="ml-auto" wire:click="open({{ Js::from($path) }})" wire:confirm="Forget what you changed here and show the file as it is now?">Reload</x-forms.button>
                <x-forms.button type="button" isHighlighted wire:click="show('review')">Review changes</x-forms.button>
            @endif
        </div>
    </header>
    <div class="application-settings-form flex flex-col gap-6">
        @if ($problem)
            <x-callout type="warning" title="This cannot be done">{{ $problem }}</x-callout>
        @endif
        @if ($pull)
            <x-callout type="success" title="The pull request is open">{{ $source['controller'] ?? 'The cluster' }} deploys it when it is merged.
                <div class="mt-3"><a class="button" href="{{ $pull }}" target="_blank" rel="noopener noreferrer">Open the pull request</a></div>
            </x-callout>
        @endif
        @if (count($locations) > 1)
            <nav class="flex flex-wrap gap-2" aria-label="Sources">
                @foreach ($locations as $at => [$name, $place])
                    <x-forms.button type="button" wire:key="location-{{ $at }}" wire:click="choose({{ $at }})" :disabled="$location === $at">{{ $name }} {{ $place }}</x-forms.button>
                @endforeach
            </nav>
        @endif
        @if ($files !== [])
            <x-application.settings-section title="File" helper="The first one describes {{ $object->name }}, when Coolify found it.">
                <div class="flex flex-wrap items-center gap-2">
                    <select class="select min-w-64 flex-1" aria-label="File" x-on:change="$wire.open($event.target.value)">
                        @foreach ($files as $file)
                            <option value="{{ $file }}" wire:key="file-{{ $file }}" @selected($file === $path)>{{ $file }}</option>
                        @endforeach
                    </select>
                    @isset($source['branch'])
                        <x-status-badge :status="$source['branch']" type="neutral" />
                    @endisset
                </div>
            </x-application.settings-section>
        @elseif ($source !== [] && $problem === null)
            <x-empty size="sm" title="No files" description="Its directory holds no YAML, JSON or templates." />
        @endif
        @if ($path !== '')
            <nav class="flex flex-wrap gap-1 border-b border-neutral-200 dark:border-white/[0.08]" aria-label="Edit">
                @foreach (['file' => 'Text', 'review' => 'Review'] as $name => $label)
                    <button type="button" wire:click="show('{{ $name }}')" @if ($tab === $name) aria-current="page" @endif
                        @class(['px-3 py-2 text-[13px]', 'border-b-2 border-coollabs font-medium text-black dark:border-warning dark:text-fg' => $tab === $name, 'text-neutral-500 dark:text-fg-dim' => $tab !== $name])>{{ $label }}</button>
                @endforeach
            </nav>
            @if ($tab === 'file')
                <x-application.settings-section :title="$path" helper="A change goes to a new branch, and from there to a pull request.">
                    <textarea class="input min-h-96 w-full font-mono text-[12px]" rows="28" wire:model="text" spellcheck="false" aria-label="Text of the file"></textarea>
                </x-application.settings-section>
            @elseif ($lines !== [])
                <x-application.settings-section title="Review changes" :helper="$path">
                    <pre class="overflow-auto rounded border border-neutral-200 p-3 text-[12px] dark:border-white/[0.08]">@foreach ($lines as [$sign, $line])
<span @class(['block', 'text-red-600 dark:text-error' => $sign === '-', 'text-green-700 dark:text-success' => $sign === '+'])>{{ $sign }} {{ $line }}</span>@endforeach</pre>
                    <label class="flex flex-col gap-1 text-[13px]"><span class="font-medium text-black dark:text-fg">Title of the pull request</span>
                        <input class="input" type="text" maxlength="200" wire:model="title" placeholder="Change {{ $object->kind }} {{ $object->name }}"></label>
                    <div><x-forms.button type="button" isHighlighted wire:click="propose">Open a pull request</x-forms.button></div>
                </x-application.settings-section>
            @endif
        @endif
        @if ($revisions->isNotEmpty())
            <x-application.settings-section title="Edits" flush helper="An undo closes an open pull request. After a merge, it opens one with the text from before.">
                @foreach ($revisions as $revision)
                    <div class="flex flex-wrap items-center gap-2 border-b border-neutral-200 px-4 py-2 text-[13px] last:border-0 dark:border-white/[0.08]" wire:key="revision-{{ $revision->uuid }}">
                        <x-status-badge :status="$revision->undone_at ? 'Undone' : ucfirst($revision->operation->status)" :type="$revision->undone_at ? 'neutral' : App\Models\KubernetesOperation::BADGES[$revision->operation->status]" />
                        <a class="min-w-0 flex-1 truncate underline" href="{{ $revision->operation->options['pull'] ?? '#' }}" target="_blank" rel="noopener noreferrer">{{ implode(', ', $revision->paths) }}</a>
                        <span class="text-neutral-500 dark:text-fg-dim">{{ $revision->operation->team_id === currentTeam()->id ? $revision->operation->user?->name : null }} {{ $revision->created_at->diffForHumans() }}</span>
                        @if ($revision->canUndo())
                            <x-forms.button type="button" wire:click="undo('{{ $revision->uuid }}')" wire:confirm="Close the pull request, or open one that takes it back when it was merged?">Undo</x-forms.button>
                        @endif
                    </div>
                @endforeach
            </x-application.settings-section>
        @endif
    </div>
</div>
