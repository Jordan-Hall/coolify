<header class="mb-4 min-w-0">
    @unless ($this->isEmbedded())
        <x-back-link :href="$resource->link($cluster)">{{ $resource->name }}</x-back-link>
    <h1 class="text-[24px]! leading-7! font-semibold! tracking-tight!">Files</h1>
        @endunless
    @if ($containerRunning && $filesLoaded)
        <p class="mt-1 text-[13px] text-neutral-500 dark:text-fg-dim">
            {{ $this->readOnly() === null ? 'Changes outside a volume are lost when the container restarts.' : 'You can read these files, but not change them. '.$this->readOnly() }}
        </p>
    @endif
</header>
