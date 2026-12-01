<header class="mb-4 flex flex-wrap items-end gap-4">
    <div class="min-w-0 flex-1">
        @unless ($this->isEmbedded())
        <x-back-link :href="$resource->link($cluster)">{{ $resource->name }}</x-back-link>
        <h1 class="text-[24px]! leading-7! font-semibold! tracking-tight!">Terminal</h1>
        @endunless
    </div>
    @if ($debug !== null)
        <div class="text-[13px] text-neutral-500 dark:text-fg-dim" wire:poll.2s="checkDebug">The debug container starts.</div>
    @elseif ($containersLoaded && $containerOptions !== [] && $this->canDebug())
        <form class="flex items-center gap-2" wire:submit="startDebug">
            <select class="select w-64" aria-label="Container for tools" wire:model="debugTarget">
                <option value="">No shell in a container?</option>
                @foreach ($containerOptions as $option)
                    <option value="{{ $option['value'] }}">{{ $option['label'] }}</option>
                @endforeach
            </select>
            <x-forms.button type="submit" title="Adds a container with tools to the pod. It stays until the pod ends.">Add debug container</x-forms.button>
        </form>
    @endif
</header>
