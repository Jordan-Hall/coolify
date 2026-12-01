<div class="w-full">
    <x-slot:title>Access | {{ str($cluster->name)->limit(24) }} | Coolify</x-slot>
    <header class="mb-5">
        <x-back-link :href="route('kubernetes-cluster.show', ['cluster_uuid' => $cluster->uuid])">{{ $cluster->name }}</x-back-link>
        <h1 class="text-[24px]! leading-7! font-semibold! tracking-tight!">Access</h1>
    </header>
    <div class="application-settings-form flex flex-col gap-6">
        @if ($manifest)
            <x-callout type="warning" title="The cluster does not allow this yet">
                An admin of the cluster applies this with <code>kubectl apply -f -</code>. Then allow it here again.
                A login that Coolify did not set up needs the same roles.
                <pre class="mt-3 max-h-80 overflow-auto rounded border border-neutral-200 p-3 text-[12px] dark:border-white/[0.08]">{{ $manifest }}</pre>
            </x-callout>
        @endif
        <x-application.settings-section title="Servers" helper="To stop new pods on a server, drain it or label it, the login of Coolify needs a role of its own.">
            <x-forms.button type="button" wire:click="checkServers">Check the login</x-forms.button>
        </x-application.settings-section>
        <x-application.settings-section title="Namespaces" flush
            helper="Without a permission here, Coolify only looks. Whoever can change a namespace can also read its Secrets. Applications also need Changes. Namespaces of the cluster itself cannot be changed.">
            <div class="divide-y divide-neutral-200 dark:divide-white/[0.08]">
                @foreach ($namespaces as $item)
                    @php($name = $item['name'])
                    @php($row = $item['row'])
                    <div class="flex flex-col gap-3 px-4 py-3 text-[13px]" wire:key="namespace-{{ $name }}">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="min-w-0 flex-1 truncate font-medium text-black dark:text-fg">{{ $name }}</span>
                            @if ($item['protected'])
                                <x-status-badge status="Protected" type="neutral" />
                            @else
                                @foreach (['write' => ['Changes', (bool) $row?->is_writable], 'terminal' => ['Terminals', (bool) $row?->is_terminal_enabled], 'deploy' => ['Applications', (bool) $row?->is_deployable]] as $ability => [$label, $allowed])
                                    <x-status-badge :status="$label.($allowed ? ' allowed' : ' off')" :type="$allowed ? 'success' : 'neutral'" />
                                    <x-forms.button type="button" wire:click="set({{ Js::from($name) }}, '{{ $ability }}', {{ $allowed ? 'false' : 'true' }})">{{ $allowed ? 'Turn off' : 'Allow' }}</x-forms.button>
                                @endforeach
                                <x-forms.button type="button" wire:click="checkHelm({{ Js::from($name) }})">Check Helm</x-forms.button>
                            @endif
                        </div>
                        @foreach ($row?->grants ?? [] as $grant)
                            <div class="flex items-center gap-2" wire:key="grant-{{ $grant->id }}">
                                <span class="min-w-0 flex-1 truncate">Team {{ $grant->team?->name }}: {{ implode(', ', ['look', ...$grant->abilities]) }}</span>
                                <x-forms.button type="button" wire:click="revoke({{ Js::from($name) }}, {{ $grant->team_id }})">Take back</x-forms.button>
                            </div>
                        @endforeach
                        @if (! $item['protected'] && $teams->isNotEmpty())
                            <details x-data="{ team: '', abilities: [] }">
                                <summary class="cursor-pointer text-neutral-500 dark:text-fg-dim">Give to another team</summary>
                                <form class="mt-2 flex flex-wrap items-center gap-3" x-on:submit.prevent="$wire.grant({{ Js::from($name) }}, Number(team), abilities)">
                                    <select class="select w-56" x-model="team" required aria-label="Team">
                                        <option value="">Team</option>
                                        @foreach ($teams as $team)
                                            <option value="{{ $team->id }}">{{ $team->name }}</option>
                                        @endforeach
                                    </select>
                                    @foreach (App\Models\KubernetesNamespaceGrant::ABILITIES as $ability)
                                        <label class="flex items-center gap-1.5"><input type="checkbox" value="{{ $ability }}" x-model="abilities"> {{ ucfirst($ability) }}</label>
                                    @endforeach
                                    <x-forms.button type="submit">Give access</x-forms.button>
                                </form>
                            </details>
                        @endif
                    </div>
                @endforeach
            </div>
        </x-application.settings-section>
    </div>
</div>
