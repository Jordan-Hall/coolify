<div class="w-full" wire:poll.10s.visible>
    <x-slot:title>Pods of {{ str($cluster->name)->limit(24) }} | Cluster | Coolify</x-slot>
    <header class="mb-5">
        <x-back-link :href="$cluster->team_id === currentTeam()->id ? $cluster->link($cluster->team_id) : route('server.index')">{{ $cluster->name }}</x-back-link>
        <h1 class="text-[24px]! leading-7! font-semibold! tracking-tight!">All pods</h1>
    </header>
    <div class="flex flex-col gap-4">
        @if ($stale)
            <x-callout type="warning" title="This list can be out of date">{{ $stale }}</x-callout>
        @endif
        <div class="min-w-0 overflow-hidden rounded-xl border border-neutral-200 bg-white shadow-sm dark:border-white/[0.08] dark:bg-white/[0.05]">
            <x-table.toolbar class="border-b border-neutral-200 p-3 dark:border-white/[0.08]">
                <x-slot:search>
                    <x-table.search placeholder="Search by name, IP or server" loading-target="search" wire:model.live.debounce.300ms="search" />
                </x-slot:search>
                <select class="select w-44" aria-label="Namespace" wire:model.live="namespace">
                    <option value="">All namespaces</option>
                    @foreach ($namespaces as $option)
                        <option value="{{ $option }}">{{ $option }}</option>
                    @endforeach
                </select>
                <select class="select w-36" aria-label="Status" wire:model.live="health">
                    <option value="">Every status</option>
                    @foreach (App\Services\Kubernetes\ObjectHealth::cases() as $option)
                        <option value="{{ $option->value }}">{{ ucfirst($option->value) }}</option>
                    @endforeach
                </select>
                <button type="button" class="button" wire:click="resetFilters">Reset</button>
            </x-table.toolbar>
            <div class="flex flex-wrap gap-1 border-b border-neutral-200 px-3 py-2 dark:border-white/[0.08]" role="tablist">
                @foreach (['' => 'All'] + collect(App\Services\Kubernetes\Ownership::cases())->mapWithKeys(fn ($case) => [$case->value => $case->label()])->all() as $value => $label)
                    <button type="button" role="tab" wire:key="ownership-{{ $value }}" wire:click="setOwnership('{{ $value }}')"
                        aria-selected="{{ $ownership === $value ? 'true' : 'false' }}"
                        @class(['button', 'button-highlighted' => $ownership === $value])>
                        {{ $label }} <span class="text-[11px] opacity-70">{{ $value === '' ? $total : $counts->get($value, 0) }}</span>
                    </button>
                @endforeach
            </div>
            <div class="relative overflow-x-auto">
                <x-table.loading target="search,namespace,health,setOwnership,resetFilters,previousPage,nextPage,gotoPage,perPage" />
                @if ($pods->isEmpty())
                    <x-empty title="No pods" :description="$cluster->inventory_at ? 'No pod matches the filters.' : 'Coolify has not read the pods of this cluster yet.'" icon-name="servers" size="sm" />
                @else
                    <table class="w-full min-w-[900px] text-left text-[13px]">
                        <thead class="text-[11px] text-neutral-500 dark:text-fg-dim">
                            <tr>
                                @foreach (['Pod', 'Namespace', 'Management', 'Owner', 'Ready', 'Restarts', 'Server', 'Status', ''] as $column)
                                    <th class="px-4 py-2 font-medium">{{ $column }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($pods as $pod)
                                <tr wire:key="pod-{{ $pod->uid }}" class="border-t border-neutral-200 dark:border-white/[0.08]">
                                    <td class="max-w-72 px-4 py-2">
                                        <a class="block truncate font-medium text-black hover:underline dark:text-fg" title="{{ $pod->name }}" href="{{ $pod->link($cluster) }}" {{ wireNavigate() }}>{{ $pod->name }}</a>
                                        <span class="text-[11px] text-neutral-500 dark:text-fg-dim">{{ $pod->status['ip'] ?? '' }}</span>
                                    </td>
                                    <td class="px-4 py-2">{{ $pod->namespace }}</td>
                                    <td class="px-4 py-2"><x-status-badge :status="$pod->ownership->label()" :type="$pod->ownership->badge()" /></td>
                                    <td class="px-4 py-2">{{ $pod->ownerLabel() }}</td>
                                    <td class="px-4 py-2">{{ $pod->status['ready'] ?? 0 }} / {{ $pod->status['wanted'] ?? 0 }}</td>
                                    <td class="px-4 py-2">{{ $pod->status['restarts'] ?? 0 }}</td>
                                    <td class="px-4 py-2">{{ $pod->status['node'] ?? '' }}</td>
                                    <td class="px-4 py-2"><x-status-badge :status="$stale ? $pod->statusLabel().' (last seen)' : $pod->statusLabel()" :type="$stale ? 'neutral' : $pod->health->badge()" /></td>
                                    <td class="px-4 py-2 text-right"><a class="button" href="{{ $pod->link($cluster) }}" {{ wireNavigate() }}>Open</a></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
            </div>
            @if ($pods->hasPages())
                <div class="border-t border-neutral-200 p-3 dark:border-white/[0.08]">{{ $pods->links() }}</div>
            @endif
        </div>
        <p class="text-[12px] text-neutral-500 dark:text-fg-dim">
            Managed: Coolify deployed it. Observed: found, editable. Delegated: another tool owns it, so edits go through that owner. Protected: admin approval needed.
        </p>
    </div>
</div>
