@php([$status, $statusType] = $cluster->statusBadge())
<div class="w-full">
    <x-slot:title>{{ str($cluster->name)->limit(24) }} | Cluster | Coolify</x-slot>
    <header class="mb-5">
        <x-back-link :href="route('server.index')">Servers & Clusters</x-back-link>
        <div class="flex flex-wrap items-center gap-2">
            <h1 class="text-[24px]! leading-7! font-semibold! tracking-tight!">{{ $cluster->name }}</h1>
            <span wire:poll.30s="$refresh"><x-status-badge :status="$status" :type="$statusType" /></span>
        </div>
    </header>

    <div class="application-settings-form flex flex-col gap-6">
        @if ($cluster->is_connected === false)
            <x-callout type="warning" title="Coolify cannot reach the cluster">
                {{ $cluster->last_error }} What runs in the cluster is not affected.
            </x-callout>
        @endif
        <x-application.settings-section title="Cluster">
            <x-slot:actions>
                <x-forms.button type="button" wire:click="refreshStatus">Check now</x-forms.button>
            </x-slot:actions>
            <dl class="grid gap-4 text-[13px] sm:grid-cols-2 lg:grid-cols-4">
                @foreach (['Kubernetes' => $cluster->version, 'Platform' => $cluster->platform, 'API endpoint' => $cluster->endpoint, 'Last seen' => $cluster->last_seen_at?->diffForHumans()] as $label => $value)
                    <div class="min-w-0">
                        <dt class="text-neutral-500 dark:text-fg-dim">{{ $label }}</dt>
                        <dd class="truncate text-black dark:text-fg">{{ $value ?? 'Unknown' }}</dd>
                    </div>
                @endforeach
            </dl>
        </x-application.settings-section>

        @can('update', $cluster)
            <form wire:submit="save">
                <x-application.settings-section title="General">
                    <x-slot:actions><x-forms.button type="submit">Save</x-forms.button></x-slot:actions>
                    <div class="flex flex-col gap-4">
                        <x-forms.input id="name" label="Name" required />
                        <x-forms.input id="description" label="Description" />
                    </div>
                </x-application.settings-section>
            </form>
            <form wire:submit="changeCredential">
                <x-application.settings-section title="Access" collapsible
                    helper="Another address or login for this cluster. The current one stays until the new one works.">
                    <div class="flex flex-col gap-4">
                        @include('livewire.kubernetes-cluster.partials.credential')
                        <div class="flex justify-end"><x-forms.button type="submit" isHighlighted>Change access</x-forms.button></div>
                    </div>
                </x-application.settings-section>
            </form>
        @endcan
        @can('delete', $cluster)
            <x-application.settings-section id="kubernetes-cluster-danger-section" title="Disconnect cluster">
                <x-danger-zone title="Coolify forgets this cluster">
                    <p>Nothing in the cluster changes: everything that runs there continues to run.</p>
                    <x-slot:action>
                        <x-modal-confirmation title="Disconnect this cluster?" isErrorButton buttonTitle="Disconnect cluster"
                            submitAction="disconnect" :actions="['Coolify forgets this cluster and its login.', 'Nothing in the cluster changes.']"
                            confirmationText="{{ $cluster->name }}"
                            confirmationLabel="Please confirm by entering the Cluster Name below"
                            shortConfirmationLabel="Cluster Name" />
                    </x-slot:action>
                </x-danger-zone>
            </x-application.settings-section>
        @endcan
    </div>
</div>
