@props(['workload'])

@if (($workload->domain_routes ?? []) !== [])
    <div class="relative" x-data="{ open: false }" x-effect="$dispatch('resource-actions-toggled', { open })" @keydown.escape.window="open = false">
        <button type="button" class="app-tab shrink-0 gap-1" @click="open = !open" @click.outside="open = false" :aria-expanded="open">
            <x-reicon name="external-link" class="size-3.5 shrink-0 opacity-70" />
            Links
            <x-reicon name="chevron-down" class="size-3 opacity-55" />
        </button>
        <div x-show="open" x-cloak role="menu" class="listbox-panel top-full! right-0! left-auto! mt-1! min-w-72! max-w-96!">
            @foreach ($workload->domain_routes as $route)
                @php $url = $route['scheme'].'://'.$route['host'].$route['path']; @endphp
                <a class="listbox-option justify-start! gap-2.5!" role="menuitem" target="_blank" rel="noopener noreferrer" href="{{ $url }}"><span class="min-w-0 truncate">{{ $url }}</span></a>
            @endforeach
        </div>
    </div>
@endif
