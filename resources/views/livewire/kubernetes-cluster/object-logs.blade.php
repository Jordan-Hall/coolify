<div class="w-full">
    @unless ($isEmbedded)
    <x-slot:title>Logs of {{ str($object->name)->limit(24) }} | Coolify</x-slot>
    <header class="mb-5">
        <x-back-link :href="$object->link($cluster)">{{ $object->name }}</x-back-link>
        <h1 class="text-[24px]! leading-7! font-semibold! tracking-tight!">Logs</h1>
    </header>
    @endunless
    @if ($canReadLogs && $containers !== [])
        <div class="mb-4 flex flex-wrap items-end gap-4">
                <select class="select w-64" aria-label="Container" wire:model.live="container">
                    @foreach ($containers as $name)
                        <option value="{{ $name }}">{{ $name }}</option>
                    @endforeach
                </select>
            @if ($restarted)
                <x-forms.checkbox id="previous" wire:model.live="previous" label="Before the last restart" />
            @endif
            @if ($podCount === App\Actions\Kubernetes\ReadObjectLogs::MOST_PODS)
                <p class="text-[13px] text-neutral-500 dark:text-fg-dim">Shows the {{ $podCount }} newest pods.</p>
            @endif
        </div>
    @endif
    <div wire:key="logs-{{ $container }}-{{ $previous ? 'previous' : 'now' }}">
        @include('livewire.project.shared.get-logs', ['collapsible' => false, 'expandByDefault' => true, 'fill' => false, 'server' => null, 'resource' => null, 'displayName' => null, 'pull_request' => null])
    </div>
</div>
